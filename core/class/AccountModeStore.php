<?php

namespace BankImport;

use BankImport\Reconcile\AccountModePolicy;

require_once __DIR__ . '/Reconcile/AccountModePolicy.php';

/**
 * Where the mode of each bank account lives (docs/specs/tryb-uzgadniaj.md §4, §11; K1 §2.2):
 * llx_bankimport_account_mode holds the current mode, llx_bankimport_mode_log every change.
 *
 * Reading is fail-closed. read() answers with a MODE_* constant or with one of the two problem
 * states below; neither problem state is a known mode, so AccountModePolicy treats it like `unset`
 * and allows nothing. Accounts are visible only inside the current entity
 * (`getEntity('bank_account')`, as the core bank list does), so an account of another entity reads
 * as ACCOUNT_UNAVAILABLE and cannot be changed by naming its id (UZG-05).
 *
 * The rules of a change belong to AccountModePolicy::changeRefusal(); this class only gathers its
 * inputs from the database and writes the result together with its history row.
 */
final class AccountModeStore
{
    /** Table names without prefix; the mode table is public (K1). */
    public const TABLE = 'bankimport_account_mode';
    public const LOG_TABLE = 'bankimport_mode_log';

    /**
     * read() and change(): the mode cannot be read or saved (a query failed, e.g. the table is
     * missing because the module was not reactivated after an update).
     */
    public const UNREADABLE = 'unreadable';
    /** read() and change(): no such account in the current entity. */
    public const ACCOUNT_UNAVAILABLE = 'account_unavailable';

    /** importState(): the account is closed in Dolibarr. */
    public const CLOSED = 'closed';

    /** Language key prefixes: refusal of a change (+ change() result) and label of a mode (+ MODE_*). */
    public const MODE_REFUSED_KEY = 'BANKIMPORT_ModeRefused_';
    public const MODE_LABEL_KEY = 'BANKIMPORT_Mode_';

    /** @var \DoliDB */
    private $db;

    /** @param \DoliDB $db */
    public function __construct($db)
    {
        $this->db = $db;
    }

    /**
     * @return string a MODE_* constant (an unknown stored value is normalised to `unset`),
     *                or UNREADABLE, or ACCOUNT_UNAVAILABLE
     */
    public function read(int $accountId): string
    {
        $entity = $this->visibleEntity($accountId);
        if (!is_int($entity)) {
            return $entity;
        }
        $stored = $this->storedMode($accountId);
        return $stored === false ? self::UNREADABLE : AccountModePolicy::normalize((string) $stored);
    }

    /**
     * What decides whether the import may write: read(), and CLOSED for an account in import mode that is
     * closed in Dolibarr (it takes no new lines there either).
     */
    public function importState(int $accountId): string
    {
        $mode = $this->read($accountId);
        if (!AccountModePolicy::allowsWrite($mode)) {
            return $mode;
        }
        require_once DOL_DOCUMENT_ROOT . '/compta/bank/class/account.class.php';
        $resql = $this->db->query('SELECT clos FROM ' . MAIN_DB_PREFIX . 'bank_account WHERE rowid = ' . $accountId);
        $obj = $resql ? $this->db->fetch_object($resql) : null;
        if (!$obj) {
            dol_syslog(__METHOD__ . ' ' . $this->db->lasterror(), LOG_ERR);
            return self::UNREADABLE;
        }
        return (int) $obj->clos === \Account::STATUS_OPEN ? $mode : self::CLOSED;
    }

    /**
     * Entity of the account when it is visible in the current entity: the one definition of
     * "this account exists for this request" (UZG-05), also behind BankImport::accountExists().
     *
     * @return int|string the entity, or ACCOUNT_UNAVAILABLE / UNREADABLE
     */
    public function visibleEntity(int $accountId)
    {
        return $this->accountEntity($accountId, false);
    }

    /**
     * Accounts of the current entity with what the setup page needs to offer a change.
     *
     * @return list<array{id: int, ref: string, label: string, mode: string, targets: list<string>}>|null
     *         null when the mode cannot be read; `targets` are the modes a change may go to now
     */
    public function accounts(): ?array
    {
        $rows = $this->rows();
        if ($rows === null) {
            return null;
        }
        $accounts = array();
        foreach ($rows as $account) {
            $everReconcile = $this->everReconcile($account['id']);
            if ($everReconcile === null) {
                return null;
            }
            $targets = array();
            foreach (AccountModePolicy::modes() as $target) {
                if ($target !== $account['mode'] && $this->changeRefusal($account['id'], $account['mode'], $target, $everReconcile) === null) {
                    $targets[] = $target;
                }
            }
            $accounts[] = $account + array('targets' => $targets);
        }
        return $accounts;
    }

    /**
     * Accounts of the current entity in one mode: the one rule for "the accounts a user can reconcile" of
     * the result screen and the read facade (§36, H2b-9). Without the change targets of accounts(), which
     * only the setup page needs.
     *
     * @return list<array{id: int, ref: string, label: string, mode: string}>|null null when the mode cannot be read
     */
    public function inMode(string $mode): ?array
    {
        $rows = $this->rows();
        return $rows === null ? null : array_values(array_filter($rows, static fn(array $a): bool => $a['mode'] === $mode));
    }

    /**
     * Accounts of the current entity with their normalized mode, ordered by ref.
     *
     * @return list<array{id: int, ref: string, label: string, mode: string}>|null
     */
    private function rows(): ?array
    {
        $sql = 'SELECT a.rowid, a.ref, a.label, m.mode FROM ' . MAIN_DB_PREFIX . 'bank_account AS a'
            . ' LEFT JOIN ' . MAIN_DB_PREFIX . self::TABLE . ' AS m ON m.fk_account = a.rowid'
            . ' WHERE ' . $this->inCurrentEntity('a.entity')
            . ' ORDER BY a.ref';
        $resql = $this->db->query($sql);
        if (!$resql) {
            dol_syslog(__METHOD__ . ' ' . $this->db->lasterror(), LOG_ERR);
            return null;
        }
        $rows = array();
        while ($obj = $this->db->fetch_object($resql)) {
            $rows[] = array('id' => (int) $obj->rowid, 'ref' => (string) $obj->ref, 'label' => (string) $obj->label,
                'mode' => AccountModePolicy::normalize((string) $obj->mode));
        }
        return $rows;
    }

    /**
     * Change the mode of one account and append the history row, atomically.
     *
     * The account row is locked first, so two concurrent changes of the same account run one after
     * the other and each history row names the mode it really replaced. Meant to be called outside
     * any open transaction: inside one, Dolibarr's nested rollback would not undo the mode row.
     *
     * @return string|null null on success (also when the mode is already $to: nothing is written),
     *                     else ACCOUNT_UNAVAILABLE, UNREADABLE or an AccountModePolicy::REFUSE_* code
     */
    public function change(int $accountId, string $to, \User $user): ?string
    {
        $this->db->begin();

        $entity = $this->accountEntity($accountId, true);
        $stored = is_int($entity) ? $this->storedMode($accountId) : false;
        if (!is_int($entity) || $stored === false) {
            $this->db->rollback();
            return is_int($entity) ? self::UNREADABLE : $entity;
        }
        $from = AccountModePolicy::normalize((string) $stored);
        if ($from === $to) {
            $this->db->commit();
            return null;
        }

        $everReconcile = $this->everReconcile($accountId);
        $refusal = ($everReconcile === null) ? self::UNREADABLE : $this->changeRefusal($accountId, $from, $to, $everReconcile);
        if ($refusal !== null) {
            $this->db->rollback();
            return $refusal;
        }

        $now = "'" . $this->db->idate(dol_now()) . "'";
        $modeTo = "'" . $this->db->escape($to) . "'";
        $userId = (int) $user->id;
        $table = MAIN_DB_PREFIX . self::TABLE;
        $write = ($stored === null)
            ? "INSERT INTO " . $table . " (fk_account, entity, mode, fk_user_modif) VALUES ("
                . $accountId . ", " . $entity . ", " . $modeTo . ", " . $userId . ")"
            : "UPDATE " . $table . " SET mode = " . $modeTo . ", entity = " . $entity
                . ", fk_user_modif = " . $userId . " WHERE fk_account = " . $accountId;
        $log = "INSERT INTO " . MAIN_DB_PREFIX . self::LOG_TABLE
            . " (fk_account, entity, mode_from, mode_to, fk_user, date_change) VALUES ("
            . $accountId . ", " . $entity . ", '" . $this->db->escape($from) . "', " . $modeTo . ", "
            . $userId . ", " . $now . ")";

        if (!$this->db->query($write) || !$this->db->query($log)) {
            dol_syslog(__METHOD__ . ' ' . $this->db->lasterror(), LOG_ERR);
            $this->db->rollback();
            return self::UNREADABLE;
        }
        if (!$this->db->commit()) {
            dol_syslog(__METHOD__ . ' commit ' . $this->db->lasterror(), LOG_ERR);
            return self::UNREADABLE;
        }
        return null;
    }

    /**
     * Entity of the account when it is visible in the current entity.
     *
     * @return int|string the entity, or ACCOUNT_UNAVAILABLE / UNREADABLE
     */
    private function accountEntity(int $accountId, bool $lock)
    {
        if ($accountId <= 0) {
            return self::ACCOUNT_UNAVAILABLE;
        }
        $sql = 'SELECT entity FROM ' . MAIN_DB_PREFIX . 'bank_account'
            . ' WHERE rowid = ' . $accountId . ' AND ' . $this->inCurrentEntity('entity')
            . ($lock ? ' FOR UPDATE' : '');
        $resql = $this->db->query($sql);
        if (!$resql) {
            dol_syslog(__METHOD__ . ' ' . $this->db->lasterror(), LOG_ERR);
            return self::UNREADABLE;
        }
        $obj = $this->db->fetch_object($resql);
        return $obj ? (int) $obj->entity : self::ACCOUNT_UNAVAILABLE;
    }

    /** Accounts visible in the current entity, as the core bank list filters them (§4.2). */
    private function inCurrentEntity(string $column): string
    {
        return $column . ' IN (' . getEntity('bank_account') . ')';
    }

    /**
     * @return string|null|false the stored value, null when the account has no row, false on error
     */
    private function storedMode(int $accountId)
    {
        $resql = $this->db->query('SELECT mode FROM ' . MAIN_DB_PREFIX . self::TABLE . ' WHERE fk_account = ' . $accountId);
        if (!$resql) {
            dol_syslog(__METHOD__ . ' ' . $this->db->lasterror(), LOG_ERR);
            return false;
        }
        $obj = $this->db->fetch_object($resql);
        return $obj ? (string) $obj->mode : null;
    }

    /**
     * Whether the account has ever been in reconcile mode (P2); null on error. Leaving reconcile
     * counts too (`mode_from`), so a reconcile row written outside change() cannot be laundered
     * through unset into import.
     */
    private function everReconcile(int $accountId): ?bool
    {
        $reconcile = "'" . $this->db->escape(AccountModePolicy::MODE_RECONCILE) . "'";
        $resql = $this->db->query('SELECT COUNT(*) AS n FROM ' . MAIN_DB_PREFIX . self::LOG_TABLE
            . ' WHERE fk_account = ' . $accountId
            . ' AND (mode_to = ' . $reconcile . ' OR mode_from = ' . $reconcile . ')');
        if (!$resql) {
            dol_syslog(__METHOD__ . ' ' . $this->db->lasterror(), LOG_ERR);
            return null;
        }
        $obj = $this->db->fetch_object($resql);
        return ((int) $obj->n) > 0;
    }

    /** The policy, fed with Dolibarr's own answer to "may this account be reconciled". */
    private function changeRefusal(int $accountId, string $from, string $to, bool $everReconcile): ?string
    {
        $conciliable = false;
        if ($to === AccountModePolicy::MODE_RECONCILE) {
            // Read-only: fetch() and canBeConciliated() write nothing (WritePathChokePointTest lists it).
            require_once DOL_DOCUMENT_ROOT . '/compta/bank/class/account.class.php';
            $account = new \Account($this->db);
            $conciliable = $account->fetch($accountId) > 0 && $account->canBeConciliated() > 0;
        }
        return AccountModePolicy::changeRefusal($from, $to, $conciliable, $everReconcile);
    }
}
