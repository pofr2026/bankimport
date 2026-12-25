<?php

namespace BankImport\Tests\Integration;

use BankImport\Tests\Support\Integration\HarnessFixtures;
use BankImport\Tests\Support\Integration\HttpSession;
use BankImport\Tests\Support\Integration\SetupPage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../core/modules/modBankImport.class.php';

/**
 * Who may open the module's pages (docs/specs/obrona-stron.md §2): only a user of the company who was
 * given the right, never an account linked to a third party.
 */
final class PageAccessTest extends TestCase
{
    private const IMPORT_PAGE = '/custom/bankimport/import.php';
    private const RECONCILE_PAGE = '/custom/bankimport/reconcile.php';

    public function test_a_new_user_gets_no_right_of_the_module(): void
    {
        global $db, $user;
        $http = HarnessFixtures::memberSession($db, $user, []);

        foreach ([self::IMPORT_PAGE, self::RECONCILE_PAGE] as $page) {
            $this->assertTrue(SetupPage::isAccessForbidden($http->get($page)), $page);
        }
    }

    #[DataProvider('pagesByRight')]
    public function test_the_right_opens_the_page_only_for_a_user_of_the_company(string $right, string $page): void
    {
        global $db, $user;

        $this->assertFalse(SetupPage::isAccessForbidden(HarnessFixtures::memberSession($db, $user, [$right])->get($page)), 'user of the company');
        $this->assertTrue(SetupPage::isAccessForbidden(HarnessFixtures::memberSession($db, $user, [$right], true)->get($page)), 'account of a third party');
    }

    public static function pagesByRight(): array
    {
        return ['import' => ['import', self::IMPORT_PAGE], 'reconcile' => ['reconcile', self::RECONCILE_PAGE]];
    }

    /** Dolibarr's user card saves both: an administrator who is also linked to a third party. */
    public function test_an_external_administrator_does_not_open_the_setup_page(): void
    {
        global $db, $user;
        [$id, $login, $password] = HarnessFixtures::createNonAdminUser($db, $user);
        $db->query('UPDATE ' . MAIN_DB_PREFIX . 'user SET admin = 1 WHERE rowid = ' . $id);
        $http = HttpSession::loginAs($login, $password);
        $this->assertFalse(SetupPage::isAccessForbidden($http->get(SetupPage::PATH)), 'control: an administrator opens it');

        HarnessFixtures::makeExternal($db, $id);

        $this->assertTrue(SetupPage::isAccessForbidden(HttpSession::loginAs($login, $password)->get(SetupPage::PATH)));
    }

    /** An installation made from a clone also holds the test scripts, within reach of a browser. */
    #[DataProvider('scripts')]
    public function test_a_script_for_the_command_line_does_nothing_over_http(string $script): void
    {
        $http = HttpSession::loginAsHarnessAdmin();

        $this->assertSame('', $http->get('/custom/bankimport/' . $script));
        $this->assertSame(403, $http->lastStatus);
    }

    public static function scripts(): array
    {
        return [
            ['tests/harness/install-module.php'],
            ['tests/harness/dolibarr.php'],
            ['docs/spikes/spike1_commit.php'],
        ];
    }
}
