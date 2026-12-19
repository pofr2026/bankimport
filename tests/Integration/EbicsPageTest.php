<?php

namespace BankImport\Tests\Integration;

use BankImport\EbicsInbox;
use BankImport\ReconcileScreen;
use BankImport\Reconcile\AccountModePolicy;
use BankImport\Reconcile\PackageCheck;
use BankImport\Tests\Support\CamtFixtureBuilder;
use BankImport\Tests\Support\Integration\AccountModeFixture;
use BankImport\Tests\Support\Integration\EbicsSpool;
use BankImport\Tests\Support\Integration\FinancialSnapshot;
use BankImport\Tests\Support\Integration\HarnessFixtures;
use BankImport\Tests\Support\Integration\HttpSession;
use BankImport\Tests\Support\Integration\InstanceSnapshot;
use BankImport\Tests\Support\Integration\LedgerFixture;
use BankImport\Tests\Support\Integration\ReconcilePage;
use BankImport\Tests\Support\Integration\SetupPage;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../core/class/EbicsInbox.php';
require_once __DIR__ . '/../../core/class/ReconcileScreen.php';
require_once __DIR__ . '/../../core/modules/modBankImport.class.php';

/**
 * The "EBICS receipt" section of reconcile.php over HTTP, as a person uses it (docs/specs/odbior-ebics.md
 * §11, §21; EB-12, EB-22…EB-25): rights and token of every action, "Fetch" writing only a request,
 * processing and reprocessing, the file for the ordinary import, every state with its text, no account
 * number on the page. Everything fictitious.
 */
final class EbicsPageTest extends TestCase
{
    /** CSRF level of the instance; the token test sets the weakest one, as 2E-4 does. */
    private const CSRF_SETTING = 'MAIN_SECURITY_CSRF_WITH_TOKEN';

    /** A reconcile-mode (or $mode) account with a fictitious IBAN unique to the run. */
    private static function account(string $mode = AccountModePolicy::MODE_RECONCILE): array
    {
        global $db, $user;
        $iban = CamtFixtureBuilder::fictionalIban();
        $id = LedgerFixture::account($db, $user, $iban);
        AccountModeFixture::set($db, $id, $mode);
        return [$id, $iban, LedgerFixture::currency($db, $id)];
    }

    private static function file(string $iban, string $currency, array $overrides = []): string
    {
        return (new CamtFixtureBuilder())->messageId('MSG-D63E-' . bin2hex(random_bytes(4)))->statement($overrides + [
            'id' => 'STMT-D63E-' . bin2hex(random_bytes(4)), 'seq' => '3', 'iban' => $iban, 'currency' => $currency,
            'from' => '2026-07-01', 'to' => '2026-07-31', 'opening' => '300.00',
            'entries' => [['amount' => '12.00', 'cd' => 'DBIT', 'ref' => 'D63E-' . bin2hex(random_bytes(4)), 'bookingDate' => '2026-07-02']],
        ])->toXml();
    }

    /** A user who may log in, with the given rights of the module (by offset from its number). */
    private static function user(array $offsets): HttpSession
    {
        global $db, $user;
        [$id, $login, $password] = HarnessFixtures::createNonAdminUser($db, $user);
        $member = new \User($db);
        self::assertGreaterThan(0, $member->fetch($id));
        $module = new \modBankImport($db);
        foreach ($module->rights as $right) {
            // A new user gets the rights granted by default (import); only $offsets are kept.
            if (!in_array($right[0] - $module->numero, $offsets, true)) {
                self::assertGreaterThanOrEqual(0, $member->delrights($right[0]));
            }
        }
        foreach ($offsets as $offset) {
            self::assertGreaterThan(0, $member->addrights($module->numero + $offset));
        }
        return HttpSession::loginAs($login, $password);
    }

    private static function state(string $sha): ?string
    {
        global $db;
        $resql = $db->query('SELECT state FROM ' . MAIN_DB_PREFIX . EbicsInbox::PACKAGE_TABLE . " WHERE sha256 = '" . $sha . "'");
        $row = $resql ? $db->fetch_object($resql) : null;
        return $row ? (string) $row->state : null;
    }

    /** @return array<string, string> checksums of the package tables */
    private static function packageTables(): array
    {
        global $db;
        return FinancialSnapshot::tableChecksums($db, EbicsInbox::TABLES);
    }

    private static function assertNoRawKey(string $page): void
    {
        // Language keys are mixed case (BANKIMPORT_Ebics_…); setting names in the texts are upper case.
        self::assertSame(0, preg_match('/BANKIMPORT_[A-Z][a-z]\w*/', $page, $m), 'untranslated key ' . ($m[0] ?? ''));
    }

    /** EB-24: without the fetch right every EBICS action is refused by the server and writes nothing. */
    public function test_d63_8_without_the_fetch_right_every_action_is_forbidden(): void
    {
        [$account, $iban, $currency] = self::account();
        $spool = new EbicsSpool();
        $sha = $spool->put(['f.xml' => self::file($iban, $currency)]);
        $readOnly = self::user([ReconcileScreen::RIGHT_OFFSET, 0]);
        $noImport = self::user([ReconcileScreen::RIGHT_OFFSET, EbicsInbox::RIGHT_OFFSET]);
        $before = self::packageTables();

        $spool->with([$account], function () use ($readOnly, $noImport, $account, $sha, &$pages, &$view): void {
            $view = ReconcilePage::view($readOnly, $account);
            $pages = [
                'fetch'     => ReconcilePage::act($readOnly, 'ebicsfetch', $account),
                'process'   => ReconcilePage::act($readOnly, 'ebicsprocess', $account),
                'reprocess' => ReconcilePage::act($readOnly, 'ebicsreprocess', $account, ['package' => $sha]),
                'download'  => ReconcilePage::act($readOnly, 'ebicsdownload', $account, ['package' => $sha, 'entry' => '0']),
                'download without the import right' => ReconcilePage::act($noImport, 'ebicsdownload', $account, ['package' => $sha, 'entry' => '0']),
            ];
        });

        $this->assertStringContainsString(ReconcilePage::text('BANKIMPORT_Ebics_Title'), $view, 'the section is visible with the page right');
        $this->assertStringNotContainsString('value="ebicsfetch"', $view, 'no fetch button without the right');
        $this->assertStringNotContainsString('value="ebicsprocess"', $view);
        foreach ($pages as $action => $page) {
            $this->assertTrue(SetupPage::isAccessForbidden($page), $action . ' refused by the right');
        }
        $this->assertSame([], $spool->requestFiles());
        $this->assertSame($before, self::packageTables());
        $this->assertNull(self::state($sha));
    }

    /** EB-24: without a valid token nothing is written; with it "Fetch" writes only the request file. */
    public function test_d63_8_token_is_required_and_fetch_writes_only_a_request(): void
    {
        global $db, $conf;
        require_once DOL_DOCUMENT_ROOT . '/core/lib/admin.lib.php';
        [$account, $iban, $currency] = self::account();
        $spool = new EbicsSpool();
        $sha = $spool->put(['t.xml' => self::file($iban, $currency)]);
        $http = HttpSession::loginAsHarnessAdmin();
        $setting = getDolGlobalString(self::CSRF_SETTING);
        $before = self::packageTables();

        $spool->with([$account], function () use ($http, $account, $sha, $db, $conf, $setting, &$refusals, &$fetched, &$instance, &$after): void {
            dolibarr_set_const($db, self::CSRF_SETTING, '0', 'chaine', 0, '', $conf->entity);
            try {
                foreach ([ReconcilePage::NO_TOKEN, ReconcilePage::WRONG_TOKEN] as $token) {
                    foreach (['ebicsfetch' => [], 'ebicsprocess' => [], 'ebicsreprocess' => ['package' => $sha]] as $action => $fields) {
                        $refusals[$action . ' ' . var_export($token, true)] = ReconcilePage::act($http, $action, $account, $fields, $token);
                    }
                }
            } finally {
                dolibarr_set_const($db, self::CSRF_SETTING, $setting, 'chaine', 0, '', $conf->entity);
            }
            $instance = InstanceSnapshot::capture($db);
            $fetched = ReconcilePage::act($http, 'ebicsfetch', $account);
            $after = InstanceSnapshot::capture($db);
        });

        foreach ($refusals as $case => $page) {
            $this->assertTrue(ReconcilePage::isTokenRefusal($page), $case);
        }
        $this->assertSame($before, self::packageTables());
        $this->assertNull(self::state($sha), 'nothing processed without a token');
        $this->assertStringContainsString(ReconcilePage::text('BANKIMPORT_Ebics_FetchRequested'), $fetched);
        $this->assertCount(1, $spool->requestFiles(), 'one request file');
        $this->assertSame([], $instance->changesOutsideTheModule($after), 'the web process wrote nothing else');
        $this->assertSame([], $instance->changesInsideTheModule($after), 'and no module table');
    }

    /** EB-22, EB-25, D63-13: processing over HTTP; every state with its text; receiver state from the journal; no account number. */
    public function test_d63_6_d63_9_processing_over_http_shows_every_state(): void
    {
        global $db;
        [$account, $iban, $currency] = self::account();
        $spool = new EbicsSpool();
        $complete = $spool->put(['ok.xml' => self::file($iban, $currency)]);
        $incomplete = $spool->put(['unknown.xml' => self::file(CamtFixtureBuilder::fictionalIban(), $currency)]);
        $broken = $spool->put(['broken.xml' => '<?xml version="1.0"?><Document><Nothing/><!-- ' . bin2hex(random_bytes(6)) . ' --></Document>']);
        $rejected = $spool->put(['../evil.xml' => self::file($iban, $currency)]);
        file_put_contents($spool->journal, json_encode(['time' => '2026-07-02T06:00:00+02:00', 'run' => 'r', 'event' => 'ack_uncertain', 'sha256' => $complete]) . "\n"
            . json_encode(['time' => '2026-07-02T06:00:01+02:00', 'run' => 'r', 'event' => 'transport_failed', 'exception' => 'X', 'reason' => 'bank_key_mismatch']) . "\n"
            . json_encode(['time' => '2026-07-02T06:00:02+02:00', 'run' => 'r', 'event' => 'run_finished', 'stored' => 1, 'uncertain' => true, 'failed' => true]) . "\n");
        $http = HttpSession::loginAsHarnessAdmin();
        $financial = FinancialSnapshot::capture($db);

        $spool->with([$account], function () use ($http, $account, $db, &$before, &$after, &$offered, &$processed, &$view): void {
            $offered = ReconcilePage::view($http, $account);
            $before = InstanceSnapshot::capture($db);
            $processed = ReconcilePage::act($http, 'ebicsprocess', $account);
            $view = ReconcilePage::view($http, $account);
            $after = InstanceSnapshot::capture($db);
        });

        $this->assertStringContainsString(ReconcilePage::text('BANKIMPORT_Ebics_NewPackages', 4), $offered);
        $this->assertStringContainsString('value="ebicsprocess"', $offered);
        $this->assertStringContainsString(ReconcilePage::text('BANKIMPORT_Ebics_Processed', 4, 1), $processed);
        $this->assertSame([PackageCheck::STATE_COMPLETE, PackageCheck::STATE_INCOMPLETE, PackageCheck::STATE_PARSE_FAILED, EbicsInbox::STATE_REJECTED],
            [self::state($complete), self::state($incomplete), self::state($broken), self::state($rejected)]);
        foreach ([PackageCheck::STATE_COMPLETE, PackageCheck::STATE_INCOMPLETE, PackageCheck::STATE_PARSE_FAILED, EbicsInbox::STATE_REJECTED] as $state) {
            $this->assertStringContainsString(htmlspecialchars(ReconcilePage::text(ReconcileScreen::KEY_EBICS_STATE . $state), ENT_QUOTES), $view, $state);
        }
        foreach ([PackageCheck::ACCOUNT_UNKNOWN, PackageCheck::PARSE_FAILED, 'entry_name_unsafe'] as $reason) {
            $this->assertStringContainsString(htmlspecialchars(ReconcilePage::text(ReconcileScreen::KEY_EBICS_REASON . $reason), ENT_QUOTES), $view, $reason);
        }
        $this->assertStringContainsString(htmlspecialchars(ReconcilePage::text(ReconcileScreen::KEY_EBICS_RECEIPT . 'ack_uncertain'), ENT_QUOTES), $view, 'EB-05: ack_uncertain visible');
        $this->assertStringContainsString(htmlspecialchars(ReconcilePage::text(ReconcileScreen::KEY_EBICS_REASON . 'bank_key_mismatch'), ENT_QUOTES), $view, 'last failure with the text of its reason');
        foreach ([$incomplete => true, $broken => true, $rejected => true, $complete => false] as $sha => $offeredAgain) {
            $this->assertSame($offeredAgain, strpos($view, 'value="ebicsreprocess"><input type="hidden" name="package" value="' . $sha . '"') !== false, 'reprocess offered only when not complete');
        }
        self::assertNoRawKey($view);
        foreach ([$iban, CamtFixtureBuilder::compact($iban), substr($iban, 4)] as $form) {
            $this->assertStringNotContainsString($form, $view . $processed);
        }
        $this->assertSame([], $before->changesOutsideTheModule($after), 'EB-22: only module tables and directory');
        $this->assertNotSame([], $before->changesInsideTheModule($after));
        $this->assertSame([], $financial->diff(FinancialSnapshot::capture($db)));
    }

    /** EB-12: "Process again" over HTTP reads the local copy; once the account is assigned the package is complete. */
    public function test_d63_3_reprocess_over_http(): void
    {
        [$account, $iban, $currency] = self::account();
        [$later, $laterIban] = self::account();
        $spool = new EbicsSpool();
        $sha = $spool->put(['later.xml' => self::file($laterIban, $currency)]);
        $http = HttpSession::loginAsHarnessAdmin();
        $spool->with([$account], function () use ($http, $account): void {
            ReconcilePage::act($http, 'ebicsprocess', $account);
        });
        $this->assertSame(PackageCheck::STATE_INCOMPLETE, self::state($sha));

        $spool->with([$account, $later], function () use ($http, $account, $sha, &$page, &$again): void {
            $page = ReconcilePage::act($http, 'ebicsreprocess', $account, ['package' => $sha]);
            $again = ReconcilePage::act($http, 'ebicsreprocess', $account, ['package' => $sha]);
        });

        $this->assertSame(PackageCheck::STATE_COMPLETE, self::state($sha));
        $this->assertStringContainsString(htmlspecialchars(ReconcilePage::text('BANKIMPORT_Ebics_Reprocessed', ReconcilePage::text(ReconcileScreen::KEY_EBICS_STATE . PackageCheck::STATE_COMPLETE)), ENT_QUOTES), $page);
        $this->assertStringContainsString(htmlspecialchars(ReconcilePage::text(ReconcileScreen::KEY_EBICS_REASON . EbicsInbox::REFUSED_NOT_REPROCESSABLE), ENT_QUOTES), $again);
        $this->assertSame([], $spool->requestFiles(), 'the bank is never asked');
    }

    /** EB-16 on the result screen: a break between an uploaded statement and one from a package is shown as a continuity check. */
    public function test_d63_4_continuity_break_is_on_the_result_screen(): void
    {
        [$account, $iban, $currency] = self::account();
        $http = HttpSession::loginAsHarnessAdmin();
        ReconcilePage::upload($http, $account, self::file($iban, $currency, ['seq' => '1', 'from' => '2026-08-01', 'to' => '2026-08-01', 'opening' => '100.00',
            'entries' => [['amount' => '10.00', 'cd' => 'CRDT', 'ref' => 'GAP-E-1-' . $account, 'bookingDate' => '2026-08-01']]]));
        $spool = new EbicsSpool();
        $spool->put(['third.xml' => self::file($iban, $currency, ['seq' => '3', 'from' => '2026-08-03', 'to' => '2026-08-03', 'opening' => '150.00',
            'entries' => [['amount' => '5.00', 'cd' => 'CRDT', 'ref' => 'GAP-E-3-' . $account, 'bookingDate' => '2026-08-03']]])]);

        $spool->with([$account], function () use ($http, $account, &$view): void {
            ReconcilePage::act($http, 'ebicsprocess', $account);
            $view = ReconcilePage::view($http, $account);
        });

        $this->assertStringContainsString(ReconcilePage::text(ReconcileScreen::KEY_CHECK . 'continuity'), $view);
        $this->assertMatchesRegularExpression('/' . preg_quote(ReconcilePage::text(ReconcileScreen::KEY_CHECK . 'continuity'), '/') . '<\/td><td>' . preg_quote(ReconcilePage::text(ReconcileScreen::KEY_STATUS . 'mismatch'), '/') . '/', $view, 'the break is a mismatch on the screen');
    }

    /** EB-23: import-mode account — the file is downloaded byte for byte for the ordinary import; nothing is written. */
    public function test_d63_7_file_for_the_ordinary_import_over_http(): void
    {
        global $db;
        [$account, $iban, $currency] = self::account(AccountModePolicy::MODE_IMPORT);
        [$reconcile] = self::account();
        $spool = new EbicsSpool();
        $file = self::file($iban, $currency);
        $sha = $spool->put(['import.xml' => $file]);
        $http = HttpSession::loginAsHarnessAdmin();
        $financial = FinancialSnapshot::capture($db);

        $spool->with([$account], function () use ($http, $reconcile, $sha, &$view, &$download): void {
            ReconcilePage::act($http, 'ebicsprocess', $reconcile);
            $view = ReconcilePage::view($http, $reconcile);
            $download = ReconcilePage::act($http, 'ebicsdownload', $reconcile, ['package' => $sha, 'entry' => '0']);
        });

        $this->assertStringContainsString('value="ebicsdownload"', $view);
        $this->assertStringContainsString(ReconcilePage::text('BANKIMPORT_Ebics_ImportHint'), $view);
        $this->assertSame($file, $download, 'the file of the container, byte for byte');
        $this->assertSame('attachment; filename="' . ReconcileScreen::importFileName(hash('sha256', $file)) . '"', $http->lastHeaders['content-disposition'] ?? null, 'named by its hash, never by the bank');
        $this->assertSame('nosniff', $http->lastHeaders['x-content-type-options'] ?? null);
        $this->assertStringNotContainsString('import.xml', (string) ($http->lastHeaders['content-disposition'] ?? ''));
        $this->assertSame([], $financial->diff(FinancialSnapshot::capture($db)), 'no automatic import (§9)');
    }
}
