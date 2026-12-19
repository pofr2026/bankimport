<?php

namespace BankImport\Tests\Support\Integration;

use BankImport\AccountModeStore;

/**
 * Fictional Dolibarr objects for integration tests. Every name, IBAN and amount is invented
 * (AGENTS.md: no real data); each call creates a fresh bank account so tests never share state.
 */
final class HarnessFixtures
{
    /**
     * The module's own tables (sql/); activation must create them. The register's tables are written
     * out, not taken from EvidenceRegistry: upgrade-seed.php reads this list next to an older tree,
     * whose classes would clash with the ones EvidenceRegistry loads (RegisterSchemaTest checks the
     * names against the constants).
     */
    public const MODULE_TABLES = [
        'bankimport_statement', 'bankimport_line_ref', AccountModeStore::TABLE, AccountModeStore::LOG_TABLE,
        'bankimport_evidence', 'bankimport_stmt_source', 'bankimport_stmt_header',
        'bankimport_decision', 'bankimport_decision_bank', 'bankimport_decision_line',
        'bankimport_package', 'bankimport_package_entry',
    ];

    /** Entity id no harness object uses: an account there stands for "another company" (UZG-05). */
    public const FOREIGN_ENTITY = 2;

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

    /**
     * An account of another entity (UZG-05). Without the multicompany module the current entity is
     * the only one visible, so moving the row is enough to put the account out of reach.
     *
     * @param \DoliDB $db
     */
    public static function createForeignBankAccount($db, \User $user): int
    {
        $id = self::createBankAccount($db, $user);
        if (!$db->query('UPDATE ' . MAIN_DB_PREFIX . 'bank_account SET entity = ' . self::FOREIGN_ENTITY . ' WHERE rowid = ' . $id)) {
            throw new \RuntimeException('Fixture account not moved: ' . $db->lasterror());
        }
        return $id;
    }

    /**
     * An account Dolibarr does not let reconcile (`rappro = 0`, canBeConciliated() < 0).
     *
     * @param \DoliDB $db
     */
    public static function createNonReconcilableBankAccount($db, \User $user): int
    {
        $id = self::createBankAccount($db, $user);
        if (!$db->query('UPDATE ' . MAIN_DB_PREFIX . 'bank_account SET rappro = 0 WHERE rowid = ' . $id)) {
            throw new \RuntimeException('Fixture account not changed: ' . $db->lasterror());
        }
        return $id;
    }

    /**
     * Deactivate and activate the module, as an administrator does on the Modules page after
     * updating its files. activateModule() alone does nothing for a module that is already active
     * (it returns before init() when MAIN_MODULE_BANKIMPORT is set), so it would never create a new
     * table. Deactivation keeps the module's tables (modBankImport::remove()).
     *
     * @return list<string> errors of both steps
     */
    public static function reactivateModule(): array
    {
        require_once DOL_DOCUMENT_ROOT . '/core/lib/admin.lib.php';
        global $conf, $db;
        $off = unActivateModule('modBankImport');
        $errors = is_string($off) && $off !== '' ? [$off] : [];
        // Both steps write llx_const directly, behind $conf: reload after each, otherwise
        // activateModule() still sees the old constant and returns without enabling anything.
        $conf->setValues($db);
        $on = activateModule('modBankImport');
        $conf->setValues($db);
        return array_merge($errors, $on['errors'] ?? []);
    }

    /**
     * A user who may log in but is not an administrator. The password is test-only, generated per
     * call; the harness database is disposable.
     *
     * @param \DoliDB $db
     * @return array{int, string, string} id, login, password
     */
    public static function createNonAdminUser($db, \User $creator): array
    {
        $login = 'u' . bin2hex(random_bytes(5));
        $password = bin2hex(random_bytes(12));
        $nonAdmin = new \User($db);
        $nonAdmin->login = $login;
        $nonAdmin->lastname = $login;
        $nonAdmin->admin = 0;
        $id = $nonAdmin->create($creator);
        if ($id <= 0 || $nonAdmin->setPassword($creator, $password) === -1) {
            throw new \RuntimeException('Fixture user not created: ' . $nonAdmin->error);
        }
        return [(int) $id, $login, $password];
    }

    /**
     * Rights of the module in Dolibarr (`perms`), in the order of their ids (upgrade scenario: 2E, D6-3).
     *
     * @param \DoliDB $db
     * @return list<string>
     */
    public static function moduleRights($db): array
    {
        $resql = $db->query('SELECT perms FROM ' . MAIN_DB_PREFIX . "rights_def WHERE module = 'bankimport' ORDER BY id");
        if (!$resql) {
            throw new \RuntimeException('Rights not read: ' . $db->lasterror());
        }
        $rights = [];
        while ($row = $db->fetch_object($resql)) {
            $rights[] = (string) $row->perms;
        }
        return $rights;
    }

    /** @param \DoliDB $db */
    public static function accountRef($db, int $accountId): string
    {
        $resql = $db->query('SELECT ref FROM ' . MAIN_DB_PREFIX . 'bank_account WHERE rowid = ' . $accountId);
        $row = $resql ? $db->fetch_row($resql) : null;
        if (!$row) {
            throw new \RuntimeException('No bank account ' . $accountId);
        }
        return (string) $row[0];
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

    /**
     * Runs $run with Dolibarr constants of the current entity set in the database (so web requests
     * see them too), then puts back each previous value, or removes a constant that was not set.
     *
     * @param array<string, string> $settings
     */
    public static function withConstants(array $settings, callable $run): void
    {
        global $db, $conf;
        require_once DOL_DOCUMENT_ROOT . '/core/lib/admin.lib.php';
        $previous = [];
        foreach ($settings as $name => $value) {
            $previous[$name] = getDolGlobalString($name);
            dolibarr_set_const($db, $name, $value, 'chaine', 0, '', $conf->entity);
        }
        try {
            $run();
        } finally {
            foreach ($previous as $name => $value) {
                $value === ''
                    ? dolibarr_del_const($db, $name, $conf->entity)
                    : dolibarr_set_const($db, $name, $value, 'chaine', 0, '', $conf->entity);
            }
        }
    }
}
