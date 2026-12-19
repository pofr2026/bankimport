<?php

namespace BankImport\Tests\Integration;

use BankImport\Reconcile\AccountModePolicy;
use BankImport\Tests\Support\Integration\AccountModeFixture;
use BankImport\Tests\Support\Integration\FinancialSnapshot;
use BankImport\Tests\Support\Integration\HarnessFixtures;
use BankImport\Tests\Support\Integration\HttpSession;
use BankImport\Tests\Support\Integration\ImportPage;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use PHPUnit\Framework\TestCase;

/**
 * D4 / R2-B4 (a)(b) (docs/specs/tryb-uzgadniaj.md §4.2 pkt 3, §15, §23): import.php over HTTP, as
 * a logged-in administrator with valid CSRF tokens. The account id rides in a hidden field between
 * preview and commit (import.php), so a forged commit can name an account that is not in import
 * mode. The server must refuse from the stored mode, not from the form.
 *
 * Prepared Red of group "pending-d3-part2" until increment 2A, see ReconcileModeNoFinancialWritesTest.
 * The positive control (a genuine commit on an import account writes) is ImportModeWritesTest.
 */
final class ImportPageRefusesNonImportAccountTest extends TestCase
{
    #[DataProviderExternal(AccountModeFixture::class, 'blockedModes')]
    public function test_upload_on_blocked_account_builds_no_preview_and_writes_nothing(string $mode): void
    {
        global $db, $user;
        $blocked = HarnessFixtures::createBankAccount($db, $user);
        AccountModeFixture::set($db, $blocked, $mode);
        $http = HttpSession::loginAsHarnessAdmin();
        $before = FinancialSnapshot::capture($db);

        $page = ImportPage::upload($http, $blocked);

        $this->assertFalse(HttpSession::hasHiddenField($page, 'tokenfile'), 'no preview may be parked for commit');
        $this->assertSame([], $before->diff(FinancialSnapshot::capture($db)));
        // R2-B4: the user is told why (G2-6, §23.4).
        $this->assertTrue(ImportPage::showsMessage($page, ImportPage::refusalText($mode)), 'refusal message shown');
    }

    #[DataProviderExternal(AccountModeFixture::class, 'blockedModes')]
    public function test_forged_commit_naming_a_blocked_account_writes_nothing(string $mode): void
    {
        global $db, $user;
        $importAccount = HarnessFixtures::createBankAccount($db, $user);
        AccountModeFixture::set($db, $importAccount, AccountModePolicy::MODE_IMPORT);
        $blocked = HarnessFixtures::createBankAccount($db, $user);
        AccountModeFixture::set($db, $blocked, $mode);
        $http = HttpSession::loginAsHarnessAdmin();

        // A legitimate preview on the import account parks the file...
        $preview = ImportPage::upload($http, $importAccount);
        $before = FinancialSnapshot::capture($db);

        // ...and the commit is replayed with the hidden account id swapped.
        $page = ImportPage::commit($http, $preview, $blocked);

        $this->assertSame([], $before->diff(FinancialSnapshot::capture($db)));
        // R2-B4 (a)(b): the refusal is told also on the forged commit (2G-3, §33).
        $this->assertTrue(ImportPage::showsMessage($page, ImportPage::refusalText($mode)), 'refusal message shown');
    }
}
