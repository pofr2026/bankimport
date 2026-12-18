<?php

namespace BankImport\Tests\Support\Integration;

/**
 * Fictional Dolibarr objects for integration tests. Every name, IBAN and amount is invented
 * (AGENTS.md: no real data); each call creates a fresh bank account so tests never share state.
 */
final class HarnessFixtures
{
    /** The module's own tables (sql/); activation must create them. */
    public const MODULE_TABLES = ['bankimport_statement', 'bankimport_line_ref'];

    /** Fixture files used by the D4 tests, relative to tests/fixtures. */
    public const CAMT053_FILE = 'note-iban/camt053_note.xml';
    public const CSV_FILE = 'note-iban/statement.csv';
    public const BROKEN_FILE = 'reconcile/broken.xml';

    /** @param \DoliDB $db */
    public static function createBankAccount($db, \User $user): int
    {
        global $mysoc, $conf;

        if (empty($mysoc->country_id)) {
            throw new \RuntimeException('Harness company has no country (BI_HARNESS_COUNTRY_CODE in harness.env).');
        }

        $account = new \Account($db);
        // Dolibarr requires a unique ref and label; the harness database outlives a single run.
        $account->ref = 'T' . bin2hex(random_bytes(5));
        $account->label = $account->ref;
        $account->type = \Account::TYPE_CURRENT;
        $account->currency_code = $conf->currency;
        $account->country_id = $mysoc->country_id;
        $account->date_solde = dol_now();
        $account->rappro = 1;
        $id = $account->create($user);
        if ($id <= 0) {
            throw new \RuntimeException('Fixture bank account not created: ' . $account->error);
        }
        return (int) $id;
    }

    public static function fixturePath(string $relative): string
    {
        return dirname(__DIR__, 2) . '/fixtures/' . $relative;
    }

    /**
     * Copy a fixture to a scratch file: import.php deletes the processed file, and the module
     * mount is read-only, so tests always hand the code under test a disposable copy.
     */
    public static function scratchCopy(string $relative): string
    {
        $target = tempnam(sys_get_temp_dir(), 'bi-d4-');
        if ($target === false || !copy(self::fixturePath($relative), $target)) {
            throw new \RuntimeException('Cannot copy fixture ' . $relative);
        }
        return $target;
    }
}
