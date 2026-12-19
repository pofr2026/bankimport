<?php

namespace BankImport\Tests\Integration;

use BankImport\AccountModeStore;
use BankImport\Reconcile\AccountModePolicy;
use BankImport\Tests\Support\Integration\AccountModeFixture;
use BankImport\Tests\Support\Integration\FinancialSnapshot;
use BankImport\Tests\Support\Integration\HarnessFixtures;
use BankImport\Tests\Support\Integration\ImportPage;
use BankImport\Tests\Support\Integration\ImportRunner;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * 2A-7 (docs/specs/tryb-uzgadniaj.md §25.4, §27; W-3): update from an older tree with imported
 * lines. Runs only through tests/harness/upgrade.sh, which seeds the older module and copies the
 * new files without reactivating; one test, because the steps happen in this order on one instance.
 */
#[Group('upgrade')]
final class UpgradeTest extends TestCase
{
    public function test_2a7_update_keeps_existing_rows_and_starts_every_account_unset(): void
    {
        global $db, $user;
        $state = json_decode((string) file_get_contents((string) getenv('BI_HARNESS_UPGRADE_STATE')), true);
        $this->assertIsArray($state, 'run through tests/harness/upgrade.sh');
        $seeded = FinancialSnapshot::fromArray($state['snapshot']);
        $accounts = $state['accounts'];
        $this->assertNotEmpty($accounts);

        // New files, module not reactivated yet: no mode table, so the import refuses (2A-4).
        foreach ($accounts as $id => $seed) {
            $result = ImportRunner::processFixture($db, (int) $id, $seed['fixture']);
            $this->assertSame([ImportPage::refusalText(AccountModeStore::UNREADABLE)], $result['errors'], 'before reactivation');
        }
        $this->assertSame([], $seeded->diff(FinancialSnapshot::capture($db)), 'before reactivation');

        $this->assertSame([], HarnessFixtures::reactivateModule());

        // Nothing that existed changes; the new tables exist.
        $this->assertSame([], $seeded->diff(FinancialSnapshot::capture($db)), 'after reactivation');
        $tables = FinancialSnapshot::tableChecksums($db, HarnessFixtures::MODULE_TABLES);
        foreach ($state['module_tables'] as $table => $before) {
            $this->assertSame($before, $tables[$table] ?? null, $table . ' unchanged');
        }
        $this->assertSame(HarnessFixtures::MODULE_TABLES, array_keys($tables), 'every module table exists');

        // W-3: every account starts unset, with no migrated mode and no history.
        $store = new AccountModeStore($db);
        foreach ($store->accounts() as $account) {
            $this->assertSame(AccountModePolicy::MODE_UNSET, $account['mode'], 'listed account ' . $account['id']);
            $this->assertSame(AccountModePolicy::MODE_UNSET, $store->read($account['id']), 'read account ' . $account['id']);
        }
        foreach ($accounts as $id => $seed) {
            $refusal = ImportRunner::processFixture($db, (int) $id, $seed['fixture'])['errors'];
            $this->assertSame([ImportPage::refusalText(AccountModePolicy::MODE_UNSET)], $refusal, 'unset refuses until a mode is chosen');
        }
        $this->assertSame(['n' => '0'], array_intersect_key($tables[AccountModeStore::TABLE], ['n' => 0]));
        $this->assertSame(['n' => '0'], array_intersect_key($tables[AccountModeStore::LOG_TABLE], ['n' => 0]));

        // After choosing import, the same files give only skips: the import keys did not change.
        foreach ($accounts as $id => $seed) {
            AccountModeFixture::set($db, (int) $id, AccountModePolicy::MODE_IMPORT);
            $result = ImportRunner::processFixture($db, (int) $id, $seed['fixture']);
            $this->assertSame([], $result['errors'], $seed['fixture']);
            $this->assertSame(0, $result['success'], $seed['fixture']);
            $this->assertSame($seed['imported'], $result['skipped'], $seed['fixture']);
        }
        $this->assertSame([], $seeded->diff(FinancialSnapshot::capture($db)), 'after re-import');
    }
}
