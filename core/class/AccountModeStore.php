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

    /** read(): the mode cannot be read (query failed, e.g. the table is missing before reactivation). */
    public const UNREADABLE = 'unreadable';
    /** read() and change(): no such account in the current entity. */
    public const ACCOUNT_UNAVAILABLE = 'account_unavailable';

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
        $entity = $this->accountEntity($accountId, false);
        if (!is_int($entity)) {
            return $entity;
        }
        $stored = $this->storedMode($accountId);
        return $stored === false ? self::UNREADABLE : AccountModePolicy::normalize((string) $stored);
    }

    /**
     * Accounts of the current entity with what the setup page needs to offer a change.
     *
     * @return list<array{id: int, ref: string, label: string, mode: string, targets: list<string>}>|null
     *         null when the mode cannot be read; `targets` are the modes a change may go to now
     */
    public function accounts(): ?array
    {
        $sql = 'SELECT a.rowid, a.ref, a.label, m.mode FROM ' . MAIN_DB_PREFIX . 'bank_account AS a'
            . ' LEFT JOIN ' . MAIN_DB_PREFIX . self::TABLE . ' AS m ON m.fk_account = a.rowid'
            . ' WHERE a.entity IN (' . getEntity('bank_account') . ')'
            . ' ORDER BY a.ref';
        $resql = $this->db->query($sql);
        if (!$resql) {
            dol_syslog(__METHOD__ . ' ' . $this->db->lasterror(), LOG_ERR);
            return null;
        }
        $rows = array();
        while ($obj = $this->db->fetch_object($resql)) {
            $rows[] = $obj;
        }

        $accounts = array();
        foreach ($rows as $obj) {
            $id = (int) $obj->rowid;
            $mode = AccountModePolicy::normalize((string) $obj->mode);
            $everReconcile = $this->everReconcile($id);
            if ($everReconcile === null) {
                return null;
            }
            $targets = array();
            foreach (AccountModePolicy::modes() as $target) {
                if ($target !== $mode && $this->changeRefusal($id, $mode, $target, $everReconcile) === null) {
                    $targets[] = $target;
                }
            }
            $accounts[] = array('id' => $id, 'ref' => (string) $obj->ref, 'label' => (string) $obj->label, 'mode' => $mode, 'targets' => $targets);
        }
        return $accounts;
    }

    /**
     * Change the mode of one account and append the history row, atomically.
     *
     * The account row is locked first, so two concurrent changes of the same account run one after
     * the other and each history row names the mode it really replaced.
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
        $this->db->commit();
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
            . ' WHERE rowid = ' . $accountId . ' AND entity IN (' . getEntity('bank_account') . ')'
            . ($lock ? ' FOR UPDATE' : '');
        $resql = $this->db->query($sql);
        if (!$resql) {
            dol_syslog(__METHOD__ . ' ' . $this->db->lasterror(), LOG_ERR);
            return self::UNREADABLE;
        }
        $obj = $this->db->fetch_object($resql);
        return $obj ? (int) $obj->entity : self::ACCOUNT_UNAVAILABLE;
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

    /** Whether the account has ever been switched to reconcile (P2); null on error. */
    private function everReconcile(int $accountId): ?bool
    {
        $resql = $this->db->query('SELECT COUNT(*) AS n FROM ' . MAIN_DB_PREFIX . self::LOG_TABLE
            . ' WHERE fk_account = ' . $accountId
            . " AND mode_to = '" . $this->db->escape(AccountModePolicy::MODE_RECONCILE) . "'");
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
