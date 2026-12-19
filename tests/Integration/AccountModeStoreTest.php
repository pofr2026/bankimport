<?php

namespace BankImport\Tests\Integration;

use BankImport\AccountModeStore;
use BankImport\Reconcile\AccountModePolicy;
use BankImport\Tests\Support\Integration\AccountModeFixture;
use BankImport\Tests\Support\Integration\HarnessFixtures;
use PHPUnit\Framework\TestCase;

/**
 * The mode store on a real Dolibarr (docs/specs/tryb-uzgadniaj.md §4.1, §11, §27; K1 §2.2):
 * 2A-1 (tables, public columns and values, reactivation), UZG-04 (change rules and history),
 * UZG-05 (another entity).
 */
final class AccountModeStoreTest extends TestCase
{
    public function test_2a1_tables_exist_with_the_public_k1_columns(): void
    {
        global $db;
        foreach ([AccountModeStore::TABLE => ['fk_account', 'entity', 'mode'], AccountModeStore::LOG_TABLE => ['fk_account', 'entity', 'mode_from', 'mode_to', 'fk_user', 'date_change']] as $table => $columns) {
            $resql = $db->query('SHOW COLUMNS FROM ' . MAIN_DB_PREFIX . $table);
            $this->assertNotFalse($resql, $table);
            $found = [];
            while ($obj = $db->fetch_object($resql)) {
                $found[] = $obj->Field;
            }
            $this->assertSame([], array_diff($columns, $found), $table);
        }
    }

    /** K1: another module reads `mode` with a SELECT and compares it with these exact values. */
    public function test_2a1_stored_values_are_the_policy_constants(): void
    {
        global $db, $user;
        $accountId = HarnessFixtures::createBankAccount($db, $user);
        foreach ([AccountModePolicy::MODE_IMPORT, AccountModePolicy::MODE_RECONCILE, AccountModePolicy::MODE_UNSET] as $mode) {
            AccountModeFixture::set($db, $accountId, $mode);
            $this->assertSame($mode, AccountModeFixture::storedMode($db, $accountId));
        }
        $resql = $db->query('SELECT entity FROM ' . MAIN_DB_PREFIX . AccountModeStore::TABLE . ' WHERE fk_account = ' . $accountId);
        $this->assertSame((string) $GLOBALS['conf']->entity, (string) $db->fetch_row($resql)[0]);
    }

    public function test_2a1_reactivation_is_safe_and_keeps_modes(): void
    {
        global $db, $user;
        $accountId = HarnessFixtures::createBankAccount($db, $user);
        AccountModeFixture::set($db, $accountId, AccountModePolicy::MODE_IMPORT);
        $logRows = count(AccountModeFixture::history($db, $accountId));

        $this->assertSame([], HarnessFixtures::reactivateModule());
        $this->assertTrue(isModEnabled('bankimport'), 'module active again');
        $this->assertSame(AccountModePolicy::MODE_IMPORT, (new AccountModeStore($db))->read($accountId));
        $this->assertSame($logRows, count(AccountModeFixture::history($db, $accountId)));
    }

    public function test_an_account_without_a_row_is_unset(): void
    {
        global $db, $user;
        $accountId = HarnessFixtures::createBankAccount($db, $user);
        $this->assertSame(AccountModePolicy::MODE_UNSET, (new AccountModeStore($db))->read($accountId));
        $this->assertNull(AccountModeFixture::storedMode($db, $accountId));
    }

    public function test_uzg04_every_change_appends_one_history_row_and_a_repeat_none(): void
    {
        global $db, $user;
        $accountId = HarnessFixtures::createBankAccount($db, $user);
        $store = new AccountModeStore($db);

        $this->assertNull($store->change($accountId, AccountModePolicy::MODE_IMPORT, $user));
        $this->assertNull($store->change($accountId, AccountModePolicy::MODE_IMPORT, $user));
        $this->assertNull($store->change($accountId, AccountModePolicy::MODE_RECONCILE, $user));

        $this->assertSame([
            [AccountModePolicy::MODE_UNSET, AccountModePolicy::MODE_IMPORT, (int) $user->id],
            [AccountModePolicy::MODE_IMPORT, AccountModePolicy::MODE_RECONCILE, (int) $user->id],
        ], AccountModeFixture::history($db, $accountId));
    }

    /** P2 (§16a): reconcile never goes back to import, not even through unset (K1 §2.2 allows unset). */
    public function test_uzg04_reconcile_never_returns_to_import(): void
    {
        global $db, $user;
        $accountId = HarnessFixtures::createBankAccount($db, $user);
        $store = new AccountModeStore($db);
        AccountModeFixture::set($db, $accountId, AccountModePolicy::MODE_RECONCILE);

        $this->assertSame(AccountModePolicy::REFUSE_RECONCILE_TO_IMPORT, $store->change($accountId, AccountModePolicy::MODE_IMPORT, $user));
        $this->assertNull($store->change($accountId, AccountModePolicy::MODE_UNSET, $user));
        $this->assertSame(AccountModePolicy::REFUSE_RECONCILE_TO_IMPORT, $store->change($accountId, AccountModePolicy::MODE_IMPORT, $user));
        $this->assertSame(AccountModePolicy::MODE_UNSET, $store->read($accountId));
        $this->assertCount(2, AccountModeFixture::history($db, $accountId), 'refusals leave no history row');
    }

    /**
     * P2 fail-closed (gate 2, G2A-2): a reconcile mode that reached the table without a history row
     * (manual SQL, another module) still counts once it is left through change().
     */
    public function test_uzg04_reconcile_written_outside_the_store_still_blocks_import(): void
    {
        global $db, $user;
        $accountId = HarnessFixtures::createBankAccount($db, $user);
        $this->assertNotFalse($db->query('INSERT INTO ' . MAIN_DB_PREFIX . AccountModeStore::TABLE
            . " (fk_account, entity, mode) VALUES (" . $accountId . ", " . (int) $GLOBALS['conf']->entity . ", '" . AccountModePolicy::MODE_RECONCILE . "')"));
        $store = new AccountModeStore($db);

        $this->assertNull($store->change($accountId, AccountModePolicy::MODE_UNSET, $user));
        $this->assertSame(AccountModePolicy::REFUSE_RECONCILE_TO_IMPORT, $store->change($accountId, AccountModePolicy::MODE_IMPORT, $user));
    }

    public function test_uzg04_reconcile_only_for_an_account_dolibarr_lets_reconcile(): void
    {
        global $db, $user;
        $accountId = HarnessFixtures::createNonReconcilableBankAccount($db, $user);
        $store = new AccountModeStore($db);

        $this->assertSame(AccountModePolicy::REFUSE_NOT_CONCILIABLE, $store->change($accountId, AccountModePolicy::MODE_RECONCILE, $user));
        $this->assertNull($store->change($accountId, AccountModePolicy::MODE_IMPORT, $user));
        $this->assertSame(AccountModePolicy::MODE_IMPORT, $store->read($accountId));
    }

    public function test_an_unknown_target_mode_is_refused(): void
    {
        global $db, $user;
        $accountId = HarnessFixtures::createBankAccount($db, $user);
        $this->assertSame(AccountModePolicy::REFUSE_UNKNOWN_MODE, (new AccountModeStore($db))->change($accountId, 'IMPORT', $user));
        $this->assertNull(AccountModeFixture::storedMode($db, $accountId));
    }

    /** UZG-05: an account of another entity is neither listed, nor readable, nor changeable by id. */
    public function test_uzg05_an_account_of_another_entity_is_out_of_reach(): void
    {
        global $db, $user;
        $foreign = HarnessFixtures::createForeignBankAccount($db, $user);
        $own = HarnessFixtures::createBankAccount($db, $user);
        $store = new AccountModeStore($db);

        $this->assertSame(AccountModeStore::ACCOUNT_UNAVAILABLE, $store->read($foreign));
        $this->assertSame(AccountModeStore::ACCOUNT_UNAVAILABLE, $store->change($foreign, AccountModePolicy::MODE_IMPORT, $user));
        $this->assertNull(AccountModeFixture::storedMode($db, $foreign));
        $this->assertSame([], AccountModeFixture::history($db, $foreign));

        $listed = array_column($store->accounts(), 'id');
        $this->assertContains($own, $listed);
        $this->assertNotContains($foreign, $listed);
    }

    /** The setup page offers exactly the changes the policy allows. */
    public function test_accounts_list_offers_the_allowed_targets(): void
    {
        global $db, $user;
        $fresh = HarnessFixtures::createBankAccount($db, $user);
        $reconciled = HarnessFixtures::createBankAccount($db, $user);
        AccountModeFixture::set($db, $reconciled, AccountModePolicy::MODE_RECONCILE);
        $cash = HarnessFixtures::createNonReconcilableBankAccount($db, $user);

        $byId = array_column((new AccountModeStore($db))->accounts(), null, 'id');

        $this->assertSame(AccountModePolicy::MODE_UNSET, $byId[$fresh]['mode']);
        $this->assertSame([AccountModePolicy::MODE_IMPORT, AccountModePolicy::MODE_RECONCILE], $byId[$fresh]['targets']);
        $this->assertSame([AccountModePolicy::MODE_UNSET], $byId[$reconciled]['targets']);
        $this->assertSame([AccountModePolicy::MODE_IMPORT], $byId[$cash]['targets']);
    }
}
