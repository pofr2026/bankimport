<?php

namespace BankImport;

use BankImport\Reconcile\AccountModePolicy;
use BankImport\Reconcile\CalendarDate;
use BankImport\Reconcile\LedgerAccount;
use BankImport\Reconcile\LedgerLine;
use BankImport\Reconcile\LedgerSource;
use BankImport\Reconcile\MatchRules;
use BankImport\Reconcile\Money;
use BankImport\Reconcile\ReconcileOutcome;
use BankImport\Reconcile\ReconcileService;
use BankImport\Reconcile\RecordedDecision;

require_once DOL_DOCUMENT_ROOT . '/compta/bank/class/account.class.php';
require_once __DIR__ . '/AccountModeStore.php';
require_once __DIR__ . '/Reconcile/CalendarDate.php';
require_once __DIR__ . '/Reconcile/LedgerAccount.php';
require_once __DIR__ . '/Reconcile/LedgerLine.php';
require_once __DIR__ . '/Reconcile/LedgerSource.php';
require_once __DIR__ . '/Reconcile/MatchRules.php';
require_once __DIR__ . '/Reconcile/Money.php';
require_once __DIR__ . '/Reconcile/ReconcileOutcome.php';
require_once __DIR__ . '/Reconcile/ReconcileService.php';
require_once __DIR__ . '/Reconcile/RecordedDecision.php';

/**
 * Strona Dolibarra trybu „uzgadniaj” (docs/specs/tryb-uzgadniaj.md §7.1, §8, §12.1, §28): klej
 * tylko do odczytu między bazą a czystym ReconcileService.
 *
 * - Rachunek wyłącznie z bieżącego podmiotu (AccountModeStore i Account::fetch() filtrują
 *   `getEntity('bank_account')`) i wyłącznie w trybie `reconcile` (§4.1: `unset` i `import`
 *   nie pozwalają uzgadniać).
 * - Linie `llx_bank` tylko tego rachunku, czytane przy każdym przeliczeniu (bez bufora, §7.5);
 *   podmiot i waluta linii to podmiot i waluta rachunku (`llx_bank` nie ma tych kolumn).
 * - Kwoty (`double` w bazie) zaokrąglane funkcją Dolibarra price2num() do wykładnika waluty
 *   i zamieniane na jednostki minimalne tekstowo (Money); saldo z Account::solde().
 *
 * Niczego nie zapisuje (WritePathChokePointTest, UZG-03). Logowany jest tylko błąd bazy, nigdy
 * numer rachunku.
 */
final class DolibarrLedger implements LedgerSource
{
    /** Rachunek nie jest w trybie `reconcile` (także `unset` i `import`, §4.1). */
    public const REFUSED_NOT_RECONCILE_MODE = AccountModePolicy::NOT_RECONCILE_MODE;

    /**
     * Godzina, którą dzień RRRR-MM-DD staje się chwilą dla funkcji dat Dolibarra: południe
     * w strefie serwera zapisuje się przez idate() jako ten sam dzień, więc porównanie z `dateo`
     * (kolumna typu data) obejmuje cały dzień i żadnego następnego.
     */
    public const DAY_ANCHOR_HOUR = 12;

    /** @var \DoliDB */
    private $db;
    /** @var \Account */
    private $account;
    private LedgerAccount $ledgerAccount;

    /** @param \DoliDB $db */
    private function __construct($db, \Account $account, LedgerAccount $ledgerAccount)
    {
        $this->db = $db;
        $this->account = $account;
        $this->ledgerAccount = $ledgerAccount;
    }

    /**
     * Jedno przeliczenie dla rachunku z treści plików camt.053 i camt.054; reguły ze stałych
     * modułu (MatchRules::SETTINGS).
     *
     * @param \DoliDB      $db
     * @param list<string> $contents
     */
    public static function reconcile($db, int $accountId, array $contents): ReconcileOutcome
    {
        $ledger = self::open($db, $accountId);
        if (!$ledger instanceof self) {
            return ReconcileOutcome::refused($ledger);
        }
        return $ledger->run($contents);
    }

    /**
     * Jedno przeliczenie tego rachunku z obowiązującymi decyzjami (§30.2); reguły ze stałych modułu.
     *
     * @param array<int, string>     $contents  treści plików według klucza pliku (ReconcileService::run())
     * @param list<RecordedDecision> $decisions
     */
    public function run(array $contents, array $decisions = array()): ReconcileOutcome
    {
        return ReconcileService::run($this->ledgerAccount, $this, $contents, self::settings(MatchRules::SETTINGS), $decisions);
    }

    /**
     * Surowe teksty stałych Dolibarra o nazwach $names (brak = pusty tekst), dla czystych klas, które
     * same rozstrzygają wartości domyślne (MatchRules, NativeConfirmation).
     *
     * @param list<string> $names
     * @return array<string, string>
     */
    public static function settings(array $names): array
    {
        $settings = array();
        foreach ($names as $name) {
            $settings[$name] = getDolGlobalString($name);
        }
        return $settings;
    }

    /**
     * Strona Dolibarra rachunku albo powód odmowy.
     *
     * @param \DoliDB $db
     * @return self|string AccountModeStore::ACCOUNT_UNAVAILABLE, AccountModeStore::UNREADABLE
     *                     albo REFUSED_NOT_RECONCILE_MODE
     */
    public static function open($db, int $accountId)
    {
        $mode = (new AccountModeStore($db))->read($accountId);
        if ($mode === AccountModeStore::ACCOUNT_UNAVAILABLE || $mode === AccountModeStore::UNREADABLE) {
            return $mode;
        }
        if (!AccountModePolicy::allowsReconcile($mode)) {
            return self::REFUSED_NOT_RECONCILE_MODE;
        }
        $account = self::fetch($db, $accountId);
        return is_string($account) ? $account : new self($db, $account, self::ledgerAccount($account));
    }

    /**
     * Rachunek bieżącego podmiotu w dowolnym trybie, z numerami tylko w pamięci: dla przypisania wyciągów
     * paczki EBICS do rachunków użytkownika EBICS (docs/specs/odbior-ebics.md §7.2) i dla ostrzeżeń
     * podglądu importu (poprawki-importu.md §7), także w trybie
     * `import` i `unset`, które nie pozwalają uzgadniać.
     *
     * @param \DoliDB $db
     * @return array{account: LedgerAccount, mode: string}|string AccountModeStore::ACCOUNT_UNAVAILABLE albo UNREADABLE
     */
    public static function assigned($db, int $accountId)
    {
        $mode = (new AccountModeStore($db))->read($accountId);
        if ($mode === AccountModeStore::ACCOUNT_UNAVAILABLE || $mode === AccountModeStore::UNREADABLE) {
            return $mode;
        }
        $account = self::fetch($db, $accountId);
        return is_string($account) ? $account : array('account' => self::ledgerAccount($account), 'mode' => $mode);
    }

    /**
     * @param \DoliDB $db
     * @return \Account|string
     */
    private static function fetch($db, int $accountId)
    {
        // Tylko odczyt: fetch() i solde() niczego nie zapisują (WritePathChokePointTest).
        $account = new \Account($db);
        $found = $account->fetch($accountId);
        if ($found <= 0) {
            return $found < 0 ? AccountModeStore::UNREADABLE : AccountModeStore::ACCOUNT_UNAVAILABLE;
        }
        return $account;
    }

    private static function ledgerAccount(\Account $account): LedgerAccount
    {
        return new LedgerAccount(
            (int) $account->entity,
            (int) $account->id,
            (string) $account->currency_code,
            self::nonEmpty($account->iban),
            self::nonEmpty($account->number)
        );
    }

    /** Rachunek, dla którego otwarto stronę Dolibarra (numery tylko w pamięci). */
    public function account(): LedgerAccount
    {
        return $this->ledgerAccount;
    }

    /**
     * Kwota z bazy (`double`) w jednostkach minimalnych: zaokrąglenie Dolibarra price2num() do
     * wykładnika waluty, potem zamiana tekstu bez liczb zmiennoprzecinkowych (2B-2, D25). Jedna
     * definicja dla linii, salda i kwot z tabel modułu zapisanych jako `double`.
     *
     * @param mixed $amount
     * @throws \InvalidArgumentException kwota poza zakresem Money albo waluta nieznana
     */
    public static function amountToMinor($amount, string $currency): int
    {
        return Money::toMinorSigned((string) price2num($amount, Money::exponent($currency)), $currency);
    }

    public function lines(string $from, string $to): array
    {
        return $this->select("dateo >= '" . $this->db->escape($from) . "' AND dateo <= '" . $this->db->escape($to) . "'");
    }

    public function linesById(array $ids): array
    {
        $condition = self::idCondition($ids);
        return $condition === null ? array() : $this->select($condition);
    }

    /**
     * Etykiety linii tego rachunku do ekranu wyniku (§31); linie innego rachunku pomijane.
     *
     * @param list<int> $ids
     * @return array<int, string> etykieta po identyfikatorze linii
     */
    public function labels(array $ids): array
    {
        $condition = self::idCondition($ids);
        if ($condition === null) {
            return array();
        }
        $resql = $this->db->query('SELECT rowid, label FROM ' . MAIN_DB_PREFIX . 'bank WHERE ' . $this->accountCondition() . ' AND ' . $condition);
        if (!$resql) {
            $this->fail('labels ' . $this->db->lasterror());
        }
        $labels = array();
        while ($obj = $this->db->fetch_object($resql)) {
            $labels[(int) $obj->rowid] = (string) $obj->label;
        }
        return $labels;
    }

    /**
     * Linie tylko tego rachunku (warunek `fk_account` zawsze, także dla odczytu po identyfikatorze:
     * linia przeniesiona na inny rachunek przestaje należeć do decyzji tego rachunku).
     *
     * @return list<LedgerLine>
     */
    private function select(string $condition): array
    {
        $sql = 'SELECT rowid, amount, dateo, rappro, num_releve FROM ' . MAIN_DB_PREFIX . 'bank'
            . ' WHERE ' . $this->accountCondition() . ' AND ' . $condition
            . ' ORDER BY rowid';
        $resql = $this->db->query($sql);
        if (!$resql) {
            $this->fail('lines ' . $this->db->lasterror());
        }
        $lines = array();
        while ($obj = $this->db->fetch_object($resql)) {
            $date = substr((string) $obj->dateo, 0, 10);
            if (!CalendarDate::isValid($date)) {
                $this->fail('line ' . (int) $obj->rowid . ' without operation date');
            }
            $lines[] = new LedgerLine(
                (int) $obj->rowid,
                $this->ledgerAccount->entity,
                $this->ledgerAccount->accountId,
                $this->ledgerAccount->currency,
                $this->minor($obj->amount, 'line ' . (int) $obj->rowid),
                $date,
                (int) $obj->rappro === 1,
                self::nonEmpty($obj->num_releve)
            );
        }
        return $lines;
    }

    public function balanceAt(string $date): int
    {
        try {
            [$year, $month, $day] = CalendarDate::parts($date);
        } catch (\InvalidArgumentException $e) {
            $this->fail('balance date');
        }
        // solde(1, t) sumuje linie z dateo <= idate(t); t to DAY_ANCHOR_HOUR dnia w strefie serwera.
        $this->account->errors = array();
        $balance = $this->account->solde(1, dol_mktime(self::DAY_ANCHOR_HOUR, 0, 0, $month, $day, $year, 'tzserver'));
        if (!empty($this->account->errors)) {
            $this->fail('balance ' . implode(' ', $this->account->errors));
        }
        return $this->minor($balance, 'balance');
    }

    /**
     * Kwota z bazy w jednostkach minimalnych (amountToMinor()); błąd przerywa przeliczenie.
     *
     * @param mixed $amount
     */
    private function minor($amount, string $what): int
    {
        try {
            return self::amountToMinor($amount, $this->ledgerAccount->currency);
        } catch (\InvalidArgumentException $e) {
            $this->fail($what . ' ' . $e->getMessage());
        }
    }

    /**
     * Zrzut obiektu bez rachunku rdzenia, który niesie IBAN i numer (UZG-63).
     *
     * @return array{account: LedgerAccount}
     */
    public function __debugInfo(): array
    {
        return array('account' => $this->ledgerAccount);
    }

    /** @return never */
    private function fail(string $reason): void
    {
        dol_syslog(__CLASS__ . ' account ' . $this->ledgerAccount->accountId . ': ' . $reason, LOG_ERR);
        throw new \RuntimeException(LedgerSource::UNREADABLE);
    }

    /** Lines of this account only (always; also for reads by id, a moved line leaves the account). */
    private function accountCondition(): string
    {
        return 'fk_account = ' . $this->ledgerAccount->accountId;
    }

    /**
     * @param list<int> $ids
     * @return string|null condition on `rowid`; null for no id
     */
    private static function idCondition(array $ids): ?string
    {
        $ids = array_map('intval', $ids);
        return $ids === array() ? null : 'rowid IN (' . implode(', ', $ids) . ')';
    }

    /** @param mixed $value */
    private static function nonEmpty($value): ?string
    {
        $text = trim((string) $value);
        return $text === '' ? null : $text;
    }
}
