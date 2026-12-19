<?php

namespace BankImport\Tests\Support\Integration;

use BankImport\DolibarrLedger;
use BankImport\Reconcile\AccountModePolicy;
use BankImport\Reconcile\CalendarDate;
use BankImport\Tests\Support\CamtFixtureBuilder;

/**
 * Strona Dolibarra scenariuszy 2B (docs/specs/tryb-uzgadniaj.md §25.6 `LedgerFixture`, §28):
 * rachunek w trybie `reconcile` z fikcyjnym IBAN pliku i linie bankowe tworzone API Dolibarra
 * (Account::addline). Wszystko fikcyjne.
 */
final class LedgerFixture
{
    /**
     * Rachunek bieżącego podmiotu w trybie `reconcile`, opisany fikcyjnym IBAN fikstur camt.
     *
     * @param \DoliDB $db
     */
    public static function reconcileAccount($db, \User $user, string $iban = CamtFixtureBuilder::IBAN): int
    {
        $id = self::account($db, $user, $iban);
        AccountModeFixture::set($db, $id, AccountModePolicy::MODE_RECONCILE);
        return $id;
    }

    /**
     * Rachunek bieżącego podmiotu opisany fikcyjnym IBAN, bez wybranego trybu (`unset`): tryb ustawia
     * potem test, np. stroną ustawień jak administrator (2G, §33).
     *
     * @param \DoliDB $db
     */
    public static function account($db, \User $user, string $iban = CamtFixtureBuilder::IBAN): int
    {
        $id = HarnessFixtures::createBankAccount($db, $user);
        if (!$db->query('UPDATE ' . MAIN_DB_PREFIX . "bank_account SET iban_prefix = '" . $db->escape($iban) . "' WHERE rowid = " . $id)) {
            throw new \RuntimeException('Fixture IBAN not set: ' . $db->lasterror());
        }
        return $id;
    }

    /**
     * Linia bankowa z datą operacji $date (RRRR-MM-DD) i kwotą ze znakiem ("−45.50" jako "-45.50").
     * Data w godzinie DolibarrLedger::DAY_ANCHOR_HOUR, żeby strefa serwera nie przesunęła dnia.
     *
     * @param \DoliDB $db
     */
    public static function line($db, \User $user, int $accountId, string $date, string $amount): int
    {
        $account = self::fetchAccount($db, $accountId);
        [$year, $month, $day] = CalendarDate::parts($date);
        $id = $account->addline(dol_mktime(DolibarrLedger::DAY_ANCHOR_HOUR, 0, 0, $month, $day, $year, 'tzserver'), 'VIR', 'Fikcyjna linia ' . $date, $amount, '', 0, $user);
        if ($id <= 0) {
            throw new \RuntimeException('Fixture line not created: ' . $account->error);
        }
        return (int) $id;
    }

    /**
     * Kwota linii zapisana wprost, tak jak rdzeń zmienia linię na ekranie linii (bez API),
     * albo wartość, której API by nie przyjęło (poza zakresem). Tylko dane testowe.
     *
     * @param \DoliDB $db
     */
    public static function setAmount($db, int $lineId, string $amount): void
    {
        if (!$db->query('UPDATE ' . MAIN_DB_PREFIX . 'bank SET amount = ' . $amount . ' WHERE rowid = ' . $lineId)) {
            throw new \RuntimeException('Fixture amount not set: ' . $db->lasterror());
        }
    }

    /**
     * Linia uzgodniona z numerem wyciągu wpisanym wprost (dowolny tekst, jak go zapisałby ktoś w rdzeniu
     * z wolnymi numerami). Tylko dane testowe.
     *
     * @param \DoliDB $db
     */
    public static function setStatementNumber($db, int $lineId, string $number): void
    {
        if (!$db->query('UPDATE ' . MAIN_DB_PREFIX . "bank SET rappro = 1, num_releve = '" . $db->escape($number) . "' WHERE rowid = " . $lineId)) {
            throw new \RuntimeException('Fixture statement number not set: ' . $db->lasterror());
        }
    }

    /**
     * Reconcile flags of the lines, as Dolibarr's own "Reconcile" sets them (2F-5, R2-B4 (e)).
     *
     * @param \DoliDB $db
     * @param array<int> $lineIds
     * @return array<int, array{rappro: int, num_releve: ?string}> by line id, ascending
     */
    public static function reconcileFlags($db, array $lineIds): array
    {
        $resql = $db->query('SELECT rowid, rappro, num_releve FROM ' . MAIN_DB_PREFIX . 'bank WHERE rowid IN (' . implode(',', array_map('intval', $lineIds)) . ') ORDER BY rowid');
        if (!$resql) {
            throw new \RuntimeException('Flags not read: ' . $db->lasterror());
        }
        $flags = [];
        while ($row = $db->fetch_array($resql)) {
            $flags[(int) $row['rowid']] = ['rappro' => (int) $row['rappro'], 'num_releve' => $row['num_releve']];
        }
        return $flags;
    }

    /** @param \DoliDB $db */
    public static function currency($db, int $accountId): string
    {
        return (string) self::fetchAccount($db, $accountId)->currency_code;
    }

    /** @param \DoliDB $db */
    private static function fetchAccount($db, int $accountId): \Account
    {
        $account = new \Account($db);
        if ($account->fetch($accountId) <= 0) {
            throw new \RuntimeException('No bank account ' . $accountId);
        }
        return $account;
    }

    /**
     * Uruchamia $run z logiem Dolibarra na poziomie debug do osobnego pliku i zwraca treść logu.
     * Moduł syslog jest w harnessie wyłączony; tu włączany tylko w pamięci, na czas wywołania.
     */
    public static function debugLog(callable $run): string
    {
        global $conf;
        require_once DOL_DOCUMENT_ROOT . '/core/modules/syslog/mod_syslog_file.php';
        $file = DOL_DATA_ROOT . '/bankimport-2b-' . bin2hex(random_bytes(4)) . '.log';
        $saved = [$conf->modules, $conf->loghandlers, $conf->global->SYSLOG_FILE ?? null, $conf->global->SYSLOG_LEVEL ?? null];
        $conf->modules['syslog'] = 'syslog';
        $conf->loghandlers = ['mod_syslog_file' => new \mod_syslog_file()];
        $conf->global->SYSLOG_FILE = $file;
        $conf->global->SYSLOG_LEVEL = LOG_DEBUG;
        try {
            $run();
        } finally {
            [$conf->modules, $conf->loghandlers, $conf->global->SYSLOG_FILE, $conf->global->SYSLOG_LEVEL] = $saved;
        }
        return HttpDebugLog::take($file);
    }
}
