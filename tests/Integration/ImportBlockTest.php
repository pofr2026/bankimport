<?php

namespace BankImport\Tests\Integration;

use BankImport\AccountModeStore;
use BankImport\Reconcile\AccountModePolicy;
use BankImport\Tests\Support\Integration\AccountModeFixture;
use BankImport\Tests\Support\Integration\FinancialSnapshot;
use BankImport\Tests\Support\Integration\HarnessFixtures;
use BankImport\Tests\Support\Integration\HttpSession;
use BankImport\Tests\Support\Integration\ImportPage;
use BankImport\Tests\Support\Integration\ImportRunner;
use PHPUnit\Framework\TestCase;

/**
 * The import block beyond the D4 tests (docs/specs/tryb-uzgadniaj.md §4.2, §27): an unreadable
 * mode refuses (2A-4, UZG-06), an account of another entity refuses (2A-6, UZG-05), and the mode
 * is read once per request and account, not per entry (2A-8).
 */
final class ImportBlockTest extends TestCase
{
    private const HIDDEN_SUFFIX = '_hidden_by_test';

    /** 2A-4: without the mode table (files updated, module not yet reactivated) nothing is imported. */
    public function test_2a4_unreadable_mode_refuses_import_and_preview_and_names_reactivation(): void
    {
        global $db, $user;
        $accountId = HarnessFixtures::createBankAccount($db, $user);
        AccountModeFixture::set($db, $accountId, AccountModePolicy::MODE_IMPORT);
        $http = HttpSession::loginAsHarnessAdmin();
        $before = FinancialSnapshot::capture($db);
        $expected = ImportPage::refusalText(AccountModeStore::UNREADABLE);

        $this->withModeTableHidden(function () use ($db, $accountId, $http, $expected, &$result, &$page) {
            $result = ImportRunner::processFixture($db, $accountId, HarnessFixtures::CAMT053_FILE);
            $page = ImportPage::upload($http, $accountId);
        });

        $this->assertSame(0, $result['success']);
        $this->assertSame([$expected], $result['errors']);
        $this->assertFalse(HttpSession::hasHiddenField($page, 'tokenfile'));
        $this->assertTrue(ImportPage::showsMessage($page, $expected));
        $this->assertSame([], $before->diff(FinancialSnapshot::capture($db)));
    }

    /** 2A-6 / UZG-05: importing into an account of another entity, named by id, is refused. */
    public function test_2a6_import_into_an_account_of_another_entity_is_refused(): void
    {
        global $db, $user;
        $foreign = HarnessFixtures::createForeignBankAccount($db, $user);
        $before = FinancialSnapshot::capture($db);

        $result = ImportRunner::processFixture($db, $foreign, HarnessFixtures::CAMT053_FILE);

        $this->assertSame(0, $result['success']);
        $this->assertSame([ImportPage::refusalText(AccountModeStore::ACCOUNT_UNAVAILABLE)], $result['errors']);
        $this->assertSame([], $before->diff(FinancialSnapshot::capture($db)));
    }

    /**
     * 2A-8: one read per request and account. After the first read the table can disappear and
     * the same importer keeps importing into that account; a different account is read anew.
     */
    public function test_2a8_mode_is_read_once_per_request_and_account(): void
    {
        global $db, $user;
        $first = HarnessFixtures::createBankAccount($db, $user);
        $second = HarnessFixtures::createBankAccount($db, $user);
        AccountModeFixture::set($db, $first, AccountModePolicy::MODE_IMPORT);
        AccountModeFixture::set($db, $second, AccountModePolicy::MODE_IMPORT);
        $import = ImportRunner::importer($db, $first);
        $this->assertNull($import->importRefusal());

        $this->withModeTableHidden(function () use ($import, $second, &$result, &$refusal) {
            $result = ImportRunner::processWith($import, HarnessFixtures::CAMT053_FILE);
            $import->setAccountId($second);
            $refusal = $import->importRefusal();
        });

        $this->assertSame([], $result['errors']);
        $this->assertGreaterThan(0, $result['success'], 'entries imported without reading the mode again');
        $this->assertSame(ImportPage::refusalText(AccountModeStore::UNREADABLE), $refusal);
    }

    /** Each blocked mode has its own readable refusal (R2-B4). */
    public function test_each_refusal_has_its_own_text(): void
    {
        $states = [AccountModePolicy::MODE_UNSET, AccountModePolicy::MODE_RECONCILE, AccountModeStore::UNREADABLE, AccountModeStore::ACCOUNT_UNAVAILABLE];
        $texts = array_map([ImportPage::class, 'refusalText'], $states);
        foreach ($states as $i => $state) {
            $this->assertStringStartsNotWith('BANKIMPORT_', $texts[$i], $state . ' has a translation');
        }
        $this->assertCount(count($states), array_unique($texts));
    }

    /** Hide the mode table for the duration of $body, as an upgrade without reactivation would. */
    private function withModeTableHidden(callable $body): void
    {
        global $db;
        $table = MAIN_DB_PREFIX . AccountModeStore::TABLE;
        $this->assertNotFalse($db->query('RENAME TABLE ' . $table . ' TO ' . $table . self::HIDDEN_SUFFIX));
        try {
            $body();
        } finally {
            if (!$db->query('RENAME TABLE ' . $table . self::HIDDEN_SUFFIX . ' TO ' . $table)) {
                throw new \RuntimeException('Mode table not restored, later tests would fail: ' . $db->lasterror());
            }
        }
    }
}
