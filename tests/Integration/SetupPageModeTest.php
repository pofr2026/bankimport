<?php

namespace BankImport\Tests\Integration;

use BankImport\AccountModeStore;
use BankImport\Reconcile\AccountModePolicy;
use BankImport\Tests\Support\Integration\AccountModeFixture;
use BankImport\Tests\Support\Integration\HarnessFixtures;
use BankImport\Tests\Support\Integration\HttpSession;
use BankImport\Tests\Support\Integration\ImportPage;
use BankImport\Tests\Support\Integration\SetupPage;
use PHPUnit\Framework\TestCase;

/**
 * Choosing the mode on the setup page over HTTP (docs/specs/tryb-uzgadniaj.md §4.1, §4.3, §27):
 * 2A-5 / UZG-04 (administrator, token, history, P2) and 2A-6 / UZG-05 (another entity).
 */
final class SetupPageModeTest extends TestCase
{
    public function test_2a5_administrator_with_token_changes_the_mode_and_leaves_history(): void
    {
        global $db, $user;
        $accountId = HarnessFixtures::createBankAccount($db, $user);
        $http = HttpSession::loginAsHarnessAdmin();

        $this->assertStringContainsString(dol_escape_htmltag(HarnessFixtures::accountRef($db, $accountId)), $http->get(SetupPage::PATH), 'account listed');
        SetupPage::changeMode($http, $accountId, AccountModePolicy::MODE_IMPORT);

        $this->assertSame(AccountModePolicy::MODE_IMPORT, (new AccountModeStore($db))->read($accountId));
        $this->assertSame(1, count(AccountModeFixture::history($db, $accountId)));
    }

    public function test_2a5_a_request_without_token_changes_nothing(): void
    {
        global $db, $user;
        $accountId = HarnessFixtures::createBankAccount($db, $user);
        $http = HttpSession::loginAsHarnessAdmin();

        SetupPage::changeMode($http, $accountId, AccountModePolicy::MODE_IMPORT, null);
        SetupPage::changeMode($http, $accountId, AccountModePolicy::MODE_IMPORT, 'not-the-session-token');

        $this->assertSame(AccountModePolicy::MODE_UNSET, (new AccountModeStore($db))->read($accountId));
        $this->assertSame(0, count(AccountModeFixture::history($db, $accountId)));
    }

    public function test_2a5_a_user_who_is_not_administrator_changes_nothing(): void
    {
        global $db, $user;
        $accountId = HarnessFixtures::createBankAccount($db, $user);
        [, $login, $password] = HarnessFixtures::createNonAdminUser($db, $user);
        $http = HttpSession::loginAs($login, $password);
        $admin = HttpSession::loginAsHarnessAdmin();

        // The token of a page the non-administrator can open, so only the right is missing.
        $page = SetupPage::changeMode($http, $accountId, AccountModePolicy::MODE_IMPORT, HttpSession::metaToken($http->get('/index.php')));

        $this->assertTrue(SetupPage::isAccessForbidden($page), 'refused by the administrator check');
        $this->assertFalse(SetupPage::isCsrfRefusal($page), 'not by the token check');

        $this->assertSame(AccountModePolicy::MODE_UNSET, (new AccountModeStore($db))->read($accountId));
        $this->assertSame(0, count(AccountModeFixture::history($db, $accountId)));
        $this->assertStringContainsString(dol_escape_htmltag(HarnessFixtures::accountRef($db, $accountId)), $admin->get(SetupPage::PATH), 'control: the page works for the administrator');
    }

    /** P2 over HTTP: the refusal is shown and nothing changes. */
    public function test_2a5_reconcile_to_import_is_refused_with_a_message(): void
    {
        global $db, $user, $langs;
        $accountId = HarnessFixtures::createBankAccount($db, $user);
        AccountModeFixture::set($db, $accountId, AccountModePolicy::MODE_RECONCILE);
        $http = HttpSession::loginAsHarnessAdmin();

        $page = SetupPage::changeMode($http, $accountId, AccountModePolicy::MODE_IMPORT);

        $langs->load('bankimport@bankimport');
        $this->assertTrue(ImportPage::showsMessage($page, $langs->trans(AccountModeStore::MODE_REFUSED_KEY . AccountModePolicy::REFUSE_RECONCILE_TO_IMPORT)));
        $this->assertSame(AccountModePolicy::MODE_RECONCILE, (new AccountModeStore($db))->read($accountId));
        $this->assertSame(1, count(AccountModeFixture::history($db, $accountId)));
    }

    /** 2A-6 / UZG-05 over HTTP: not listed, and its id named directly changes nothing. */
    public function test_2a6_an_account_of_another_entity_is_neither_listed_nor_changeable(): void
    {
        global $db, $user;
        $foreign = HarnessFixtures::createForeignBankAccount($db, $user);
        $http = HttpSession::loginAsHarnessAdmin();

        $this->assertStringNotContainsString(dol_escape_htmltag(HarnessFixtures::accountRef($db, $foreign)), $http->get(SetupPage::PATH));
        $page = SetupPage::changeMode($http, $foreign, AccountModePolicy::MODE_IMPORT);

        $this->assertTrue(ImportPage::showsMessage($page, ImportPage::refusalText(AccountModeStore::ACCOUNT_UNAVAILABLE)), 'the request reached the action and was refused');
        $this->assertSame([], AccountModeFixture::history($db, $foreign));
        $this->assertNull(AccountModeFixture::storedMode($db, $foreign));
    }
}
