<?php

namespace BankImport\Tests\Support\Integration;

use BankImport\Reconcile\AccountModePolicy;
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
        $id = HarnessFixtures::createBankAccount($db, $user);
        if (!$db->query('UPDATE ' . MAIN_DB_PREFIX . "bank_account SET iban_prefix = '" . $db->escape($iban) . "' WHERE rowid = " . $id)) {
            throw new \RuntimeException('Fixture IBAN not set: ' . $db->lasterror());
        }
        AccountModeFixture::set($db, $id, AccountModePolicy::MODE_RECONCILE);
        return $id;
    }

    /**
     * Linia bankowa z datą operacji $date (RRRR-MM-DD) i kwotą ze znakiem ("−45.50" jako "-45.50").
     * Data w południe, żeby strefa serwera nie przesunęła dnia.
     *
     * @param \DoliDB $db
     */
    public static function line($db, \User $user, int $accountId, string $date, string $amount): int
    {
        $account = new \Account($db);
        if ($account->fetch($accountId) <= 0) {
            throw new \RuntimeException('No bank account ' . $accountId);
        }
        [$year, $month, $day] = array_map('intval', explode('-', $date));
        $id = $account->addline(dol_mktime(12, 0, 0, $month, $day, $year), 'VIR', 'Fikcyjna linia ' . $date, $amount, '', 0, $user);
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

    /** @param \DoliDB $db */
    public static function currency($db, int $accountId): string
    {
        $account = new \Account($db);
        if ($account->fetch($accountId) <= 0) {
            throw new \RuntimeException('No bank account ' . $accountId);
        }
        return (string) $account->currency_code;
    }

    /**
     * Sumy kontrolne własnych tabel modułu: przeliczenie trybu „uzgadniaj” w 2B nie pisze nawet tam.
     *
     * @param \DoliDB $db
     * @return array<string, string>
     */
    public static function moduleTableChecksums($db): array
    {
        $sums = [];
        foreach (HarnessFixtures::MODULE_TABLES as $table) {
            $resql = $db->query('CHECKSUM TABLE ' . MAIN_DB_PREFIX . $table);
            $row = $resql ? $db->fetch_row($resql) : null;
            if (!$row) {
                throw new \RuntimeException('No checksum for ' . $table . ': ' . $db->lasterror());
            }
            $sums[$table] = (string) $row[1];
        }
        return $sums;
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
        $log = is_file($file) ? (string) file_get_contents($file) : '';
        @unlink($file);
        if ($log === '') {
            throw new \RuntimeException('Debug log stayed empty: the capture does not work.');
        }
        return $log;
    }
}
