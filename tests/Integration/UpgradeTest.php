<?php

namespace BankImport\Tests\Integration;

use BankImport\AccountModeStore;
use BankImport\DecisionRegister;
use BankImport\EbicsInbox;
use BankImport\EvidenceRegistry;
use BankImport\Reconcile\PackageCheck;
use BankImport\Tests\Support\Integration\EbicsSpool;
use BankImport\ReconcileScreen;
use BankImport\Reconcile\AccountModePolicy;
use BankImport\Tests\Support\CamtFixtureBuilder;
use BankImport\Tests\Support\Integration\AccountModeFixture;
use BankImport\Tests\Support\Integration\FinancialSnapshot;
use BankImport\Tests\Support\Integration\HarnessFixtures;
use BankImport\Tests\Support\Integration\ImportPage;
use BankImport\Tests\Support\Integration\ImportRunner;
use BankImport\Tests\Support\Integration\HttpSession;
use BankImport\Tests\Support\Integration\LedgerFixture;
use BankImport\Tests\Support\Integration\ReconcilePage;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * 2A-7, 2C, 2D and 2E (docs/specs/tryb-uzgadniaj.md §25.4, §27, §29–§31; W-3): update from an older tree with imported
 * lines. Runs only through tests/harness/upgrade.sh, which seeds the older module and copies the
 * new files without reactivating; one test, because the steps happen in this order on one instance.
 */
#[Group('upgrade')]
final class UpgradeTest extends TestCase
{
    public function test_2a7_2c_update_keeps_existing_rows_and_adds_the_new_tables(): void
    {
        global $db, $user;
        $state = json_decode((string) file_get_contents((string) getenv('BI_HARNESS_UPGRADE_STATE')), true);
        $this->assertIsArray($state, 'run through tests/harness/upgrade.sh');
        $seeded = FinancialSnapshot::fromArray($state['snapshot']);
        $accounts = $state['accounts'];
        $this->assertNotEmpty($accounts);
        // A tree from 2A on (e.g. 7b43f98) already has account modes; v0.0.18 has none (W-3).
        $hadModes = isset($state['module_tables'][AccountModeStore::TABLE]);

        // New files, module not reactivated yet. Without the mode table the import refuses (2A-4);
        // with it, the accounts keep `import` and the same files give only skips.
        foreach ($accounts as $id => $seed) {
            $result = ImportRunner::processFixture($db, (int) $id, $seed['fixture'], $seed['split_fees']);
            if ($hadModes) {
                $this->assertSame([[], 0, $seed['imported']], [$result['errors'], $result['success'], $result['skipped']], 'before reactivation');
            } else {
                $this->assertSame([ImportPage::refusalText(AccountModeStore::UNREADABLE)], $result['errors'], 'before reactivation');
            }
        }
        $this->assertSame([], $seeded->diff(FinancialSnapshot::capture($db)), 'before reactivation');

        // 2E, D6-3: the reconcile and EBICS rights (and the screen's menu) come with the activation of the
        // new descriptor; before it only the older tree's rights exist.
        $hadScreen = in_array(ReconcileScreen::RIGHT, $state['rights'], true);
        $this->assertSame($hadScreen ? [1, 1] : [0, 0], self::rightAndMenu(), 'reconcile right and menu before reactivation: as the older tree');
        $this->assertSame($state['rights'], HarnessFixtures::moduleRights($db), 'rights before reactivation: as the older tree');

        $this->assertSame([], HarnessFixtures::reactivateModule());
        $this->assertSame([1, 1], self::rightAndMenu(), '2E: right and menu after reactivation');
        $this->assertSame(['import', ReconcileScreen::RIGHT, EbicsInbox::RIGHT], HarnessFixtures::moduleRights($db), 'D6-3: EBICS right after reactivation');

        // A right given earlier stays; a user created from now on gets none until an administrator grants it.
        $this->assertSame($state['member_rights'], HarnessFixtures::grantedRights($db, $state['member']), 'rights of an existing user');
        $this->assertSame([], HarnessFixtures::grantedRights($db, HarnessFixtures::createNonAdminUser($db, $user)[0]), 'rights of a new user');

        // Nothing that existed changes; every module table exists, the new ones empty.
        $this->assertSame([], $seeded->diff(FinancialSnapshot::capture($db)), 'after reactivation');
        $tables = FinancialSnapshot::tableChecksums($db, HarnessFixtures::MODULE_TABLES);
        foreach ($state['module_tables'] as $table => $before) {
            $this->assertSame($before, $tables[$table] ?? null, $table . ' unchanged');
        }
        $this->assertSame(HarnessFixtures::MODULE_TABLES, array_keys($tables), 'every module table exists');
        foreach (array_diff_key($tables, $state['module_tables']) as $table => $new) {
            $this->assertSame('0', $new['n'], $table . ' new and empty');
        }
        $this->assertDirectoryExists((new EvidenceRegistry($db))->archiveDirectory(), '2C: archive directory created on activation');

        // W-3: from a tree without modes every account starts unset; from a later tree it keeps its mode.
        $store = new AccountModeStore($db);
        $expected = $hadModes ? AccountModePolicy::MODE_IMPORT : AccountModePolicy::MODE_UNSET;
        foreach ($accounts as $id => $seed) {
            $this->assertSame($expected, $store->read((int) $id), 'read account ' . $id);
        }
        if (!$hadModes) {
            foreach ($store->accounts() as $account) {
                $this->assertSame(AccountModePolicy::MODE_UNSET, $account['mode'], 'listed account ' . $account['id']);
            }
            foreach ($accounts as $id => $seed) {
                $refusal = ImportRunner::processFixture($db, (int) $id, $seed['fixture'], $seed['split_fees'])['errors'];
                $this->assertSame([ImportPage::refusalText(AccountModePolicy::MODE_UNSET)], $refusal, 'unset refuses until a mode is chosen');
            }
            $this->assertSame('0', $tables[AccountModeStore::TABLE]['n']);
            $this->assertSame('0', $tables[AccountModeStore::LOG_TABLE]['n']);
        }

        // After choosing import, the same files give only skips: the import keys did not change.
        foreach ($accounts as $id => $seed) {
            AccountModeFixture::set($db, (int) $id, AccountModePolicy::MODE_IMPORT);
            $result = ImportRunner::processFixture($db, (int) $id, $seed['fixture'], $seed['split_fees']);
            $this->assertSame([], $result['errors'], $seed['fixture']);
            $this->assertSame(0, $result['success'], $seed['fixture']);
            // An entry taken for another party's is not among them: the older version stored other names from version .08
            // (docs/specs/poprawki-importu.md §11).
            $this->assertSame($seed['imported'], $result['skipped'], $seed['fixture']);
            // Also with the other setting for fees (docs/specs/poprawki-importu.md §10).
            $other = ImportRunner::processFixture($db, (int) $id, $seed['fixture'], !$seed['split_fees']);
            $this->assertSame([[], 0, $seed['imported']], [$other['errors'], $other['success'], $other['skipped']], $seed['fixture']);
        }
        $this->assertSame([], $seeded->diff(FinancialSnapshot::capture($db)), 'after re-import');

        // 2C after the update: a new account in reconcile mode archives and registers a file once.
        $account = LedgerFixture::reconcileAccount($db, $user);
        $content = (new CamtFixtureBuilder())->messageId('MSG-UPGRADE-2C')->statement([
            'id' => 'STMT-UPGRADE', 'seq' => '1', 'from' => '2026-01-01', 'to' => '2026-01-31',
            'currency' => LedgerFixture::currency($db, $account), 'opening' => '10.00',
            'entries' => [['amount' => '1.00', 'cd' => 'CRDT', 'ref' => 'UPG-1', 'bookingDate' => '2026-01-05']],
        ])->toXml();
        $beforeLoad = FinancialSnapshot::capture($db); // after the fixture account (Dolibarr adds its opening line)
        $registry = new EvidenceRegistry($db);
        $this->assertNull($registry->ingest($account, $content, EvidenceRegistry::CHANNEL_UPLOAD, $user)['refusal']);
        $this->assertSame($content, file_get_contents($registry->archiveDirectory() . '/' . hash('sha256', $content)));
        $this->assertSame([false], array_column($registry->ingest($account, $content, EvidenceRegistry::CHANNEL_UPLOAD, $user)['statements'], 'registered'));
        $this->assertSame([], $beforeLoad->diff(FinancialSnapshot::capture($db)), 'after 2C load');

        // 2D after the update: an explained bank position is recorded, read back and revoked.
        $evidence = $registry->ingest($account, $content, EvidenceRegistry::CHANNEL_UPLOAD, $user)['evidence'];
        $decisions = new DecisionRegister($db);
        $identity = $decisions->result($account, [$evidence])->match->missingInLedger[0]['bankIdentity'];
        $recorded = $decisions->record($account, [$evidence], 'explained', [$identity], [], 'do wyjaśnienia', $user);
        $this->assertNull($recorded['refusal'], 'decision after the update');
        $this->assertSame([$recorded['decision']], array_map(static fn($d): int => $d->decisionId, $decisions->effective($account)));
        $this->assertNull($decisions->revoke($account, $recorded['decision'], '', $user)['refusal']);
        $this->assertSame([], $beforeLoad->diff(FinancialSnapshot::capture($db)), 'after 2D decisions');

        // 2E after the update: the administrator (granted the new right on activation) opens the screen.
        $page = ReconcilePage::view(HttpSession::loginAsHarnessAdmin(), $account);
        $this->assertStringContainsString(ReconcilePage::text('BANKIMPORT_Reconcile_Pairs'), $page, '2E screen after the update');
        $this->assertSame([], $beforeLoad->diff(FinancialSnapshot::capture($db)), 'after 2E screen');

        // D6-3 after the update: a package handed over by the receiver is processed and registered once.
        $spool = new EbicsSpool();
        $file = str_replace(['MSG-UPGRADE-2C', 'STMT-UPGRADE', 'UPG-1'], ['MSG-UPGRADE-D63', 'STMT-UPGRADE-D63', 'UPG-D63'], $content);
        $sha = $spool->put(['upgrade.xml' => $file]);
        $spool->with([$account], function () use ($db, $user, &$processed): void {
            $processed = (new EbicsInbox($db))->processNew($user);
        });
        $this->assertSame([['sha256' => $sha, 'state' => PackageCheck::STATE_COMPLETE, 'reason' => null]], $processed['processed'], 'D6-3 after the update');
        $this->assertSame([], $beforeLoad->diff(FinancialSnapshot::capture($db)), 'after D6-3 processing');
    }


    /** @return array{0: int, 1: int} rows of the reconcile right and of its menu entry */
    private static function rightAndMenu(): array
    {
        global $db;
        $count = static function (string $sql) use ($db): int {
            $resql = $db->query($sql);
            return $resql ? (int) $db->fetch_object($resql)->n : -1;
        };
        return [
            $count('SELECT COUNT(*) AS n FROM ' . MAIN_DB_PREFIX . "rights_def WHERE module = 'bankimport' AND perms = '" . ReconcileScreen::RIGHT . "'"),
            $count('SELECT COUNT(*) AS n FROM ' . MAIN_DB_PREFIX . "menu WHERE module = 'bankimport' AND url = '" . $db->escape(ReconcileScreen::PAGE) . "'"),
        ];
    }
}
