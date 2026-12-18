<?php

namespace BankImport\Tests\Integration;

use BankImport\Tests\Support\Integration\FinancialSnapshot;
use BankImport\Tests\Support\Integration\HarnessFixtures;
use PHPUnit\Framework\TestCase;

/**
 * The harness itself: the module is active on a real Dolibarr, and FinancialSnapshot sees every
 * kind of change the D4 tests rely on (a new bank line, an UPDATE that keeps counts and sums).
 * Without these the "nothing changed" assertions of the D4 tests could pass vacuously.
 */
final class HarnessTest extends TestCase
{
    public function test_module_is_active_and_its_tables_exist(): void
    {
        global $conf, $db;
        $this->assertTrue(isModEnabled('bankimport'));
        foreach (HarnessFixtures::MODULE_TABLES as $table) {
            $resql = $db->query("SHOW TABLES LIKE '" . MAIN_DB_PREFIX . $table . "'");
            $this->assertSame(1, $db->num_rows($resql), $table);
        }
        $this->assertNotEmpty($conf->currency);
    }

    public function test_snapshot_is_stable_when_nothing_happens(): void
    {
        global $db;
        $before = FinancialSnapshot::capture($db);
        $this->assertSame([], $before->diff(FinancialSnapshot::capture($db)));
    }

    public function test_snapshot_detects_a_new_bank_line(): void
    {
        global $db, $user;
        $accountId = HarnessFixtures::createBankAccount($db, $user);
        $before = FinancialSnapshot::capture($db);

        $account = new \Account($db);
        $account->fetch($accountId);
        $this->assertGreaterThan(0, $account->addline(dol_now(), 'VIR', 'Fictional line', 12.34, '', null, $user));

        $diff = $before->diff(FinancialSnapshot::capture($db));
        $this->assertNotSame([], $diff);
        $this->assertStringContainsString('"n":"' . ((int) $before->toArray()['bank']['n'] + 1) . '"', implode("\n", $diff));
    }

    public function test_snapshot_detects_an_update_that_keeps_counts_and_sums(): void
    {
        global $db, $user;
        $accountId = HarnessFixtures::createBankAccount($db, $user);
        $account = new \Account($db);
        $account->fetch($accountId);
        $lineId = $account->addline(dol_now(), 'VIR', 'Fictional line', 5, '', null, $user);
        $before = FinancialSnapshot::capture($db);

        $this->assertTrue((bool) $db->query('UPDATE ' . MAIN_DB_PREFIX . "bank SET import_key = 'harness' WHERE rowid = " . (int) $lineId));

        $diff = $before->diff(FinancialSnapshot::capture($db));
        $this->assertCount(1, $diff, implode("\n", $diff));
        $this->assertStringStartsWith('bank: ', $diff[0]);
        $this->assertStringContainsString('checksum', $diff[0]);
    }
}
