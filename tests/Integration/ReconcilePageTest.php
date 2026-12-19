<?php

namespace BankImport\Tests\Integration;

use BankImport\DecisionRegister;
use BankImport\EvidenceRegistry;
use BankImport\ReconcileScreen;
use BankImport\Reconcile\AccountModePolicy;
use BankImport\Reconcile\PriorAssignment;
use BankImport\Reconcile\ReconcileEngine;
use BankImport\Reconcile\ReconcileOutcome;
use BankImport\Reconcile\StatementFingerprint;
use BankImport\Tests\Support\CamtFixtureBuilder;
use BankImport\Tests\Support\Integration\AccountModeFixture;
use BankImport\Tests\Support\Integration\FinancialSnapshot;
use BankImport\Tests\Support\Integration\HarnessFixtures;
use BankImport\Tests\Support\Integration\HttpDebugLog;
use BankImport\Tests\Support\Integration\HttpSession;
use BankImport\Tests\Support\Integration\ImportPage;
use BankImport\Tests\Support\Integration\LedgerFixture;
use BankImport\Tests\Support\Integration\ReconcilePage;
use BankImport\Tests\Support\Integration\SetupPage;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../core/class/ReconcileScreen.php';
require_once __DIR__ . '/../../core/modules/modBankImport.class.php';

/**
 * Przyrost 2E przez HTTP na jednorazowym Dolibarrze (docs/specs/tryb-uzgadniaj.md §31; UZG-64,
 * R2-B4 (c)(d), 2D-6 uprawnienie i token, D2C-o, UZG-63 dla ekranu). Wszystkie rachunki, numery,
 * nazwy i kwoty fikcyjne.
 */
final class ReconcilePageTest extends TestCase
{
    /** Numery rachunku, których nie może być na stronie ani w logu (w zapisie zwartym i grupami). */
    private const ACCOUNT_NUMBERS = [
        CamtFixtureBuilder::IBAN, 'CH42 9999 9000 0000 0000 1', '99999000000000001',
        CamtFixtureBuilder::OTHER_IBAN, 'CH15 9999 9000 0000 0000 2', '99999000000000002',
    ];

    /** Poziom ochrony CSRF instancji (Dolibarr); test 2E-4 ustawia go na najsłabszy. */
    private const CSRF_SETTING = 'MAIN_SECURITY_CSRF_WITH_TOKEN';

    /** Tabele, których żadna odmowa nie może zmienić. */
    private const REGISTER_TABLES = [
        DecisionRegister::DECISION_TABLE, DecisionRegister::BANK_TABLE, DecisionRegister::LINE_TABLE,
        EvidenceRegistry::EVIDENCE_TABLE, EvidenceRegistry::SOURCE_TABLE, EvidenceRegistry::HEADER_TABLE,
    ];

    /**
     * Fikcyjny miesiąc (jak 2B-1) z opisami: para z nazwą i tytułem kontrahenta (tytuł z IBAN
     * kontrahenta), opłata z IBAN rachunku w tekście wpisu, paczki, grupa niejednoznaczna, braki po
     * obu stronach, pozycja w drodze; identyfikator wyciągu z IBAN rachunku.
     *
     * @return array{account: int, evidence: int, lines: array<string, int>, content: string}
     */
    private static function month(bool $ingest = true): array
    {
        global $db, $user;
        $account = LedgerFixture::reconcileAccount($db, $user);
        $l = static fn(string $date, string $amount): int => LedgerFixture::line($db, $user, $account, $date, $amount);
        $lines = [
            'L1' => $l('2026-01-08', '120.00'), 'L2' => $l('2026-01-12', '-45.50'), 'L3' => $l('2026-01-15', '200.00'),
            'L4' => $l('2026-01-15', '100.00'), 'L5' => $l('2026-01-20', '50.00'), 'L6' => $l('2026-01-18', '70.00'),
            'L7' => $l('2026-01-18', '70.00'), 'L8' => $l('2026-01-05', '-60.00'), 'L9' => $l('2026-01-30', '-200.00'),
        ];
        $content = (new CamtFixtureBuilder())->messageId('MSG-2E-' . $account)->statement([
            'id' => CamtFixtureBuilder::IBAN . '-2026-01', 'seq' => '1', 'from' => '2026-01-01', 'to' => '2026-01-31',
            'currency' => LedgerFixture::currency($db, $account), 'entries' => [
                ['cd' => 'CRDT', 'amount' => '120.00', 'bookingDate' => '2026-01-10', 'ref' => 'E2E-' . $account . '-1', 'details' => [[
                    'amount' => '120.00', 'cd' => 'CRDT', 'debtor' => 'Fikcja Kunde AG', 'debtorIban' => CamtFixtureBuilder::OTHER_IBAN,
                    'rmtInf' => '<Ustrd>Rechnung FA-0301 von CH15 9999 9000 0000 0000 2</Ustrd>',
                ]]],
                ['cd' => 'DBIT', 'amount' => '45.50', 'bookingDate' => '2026-01-12', 'additionalInfo' => 'Fikcja Dauerauftrag ' . CamtFixtureBuilder::IBAN],
                ['cd' => 'CRDT', 'amount' => '300.00', 'bookingDate' => '2026-01-15', 'ref' => 'BANK-2E-' . $account . '-B1', 'batch' => '2', 'details' => [
                    ['amount' => '200.00', 'cd' => 'CRDT', 'e2e' => 'E2E-B1-1', 'debtor' => 'Fikcja Paket Eins'], ['amount' => '100.00', 'cd' => 'CRDT', 'e2e' => 'E2E-B1-2'],
                ]],
                ['cd' => 'CRDT', 'amount' => '80.00', 'bookingDate' => '2026-01-20', 'ref' => 'BANK-2E-' . $account . '-B2', 'batch' => '2', 'details' => [
                    ['amount' => '50.00', 'cd' => 'CRDT', 'e2e' => 'E2E-B2-1'], ['amount' => '30.00', 'cd' => 'CRDT', 'e2e' => 'E2E-B2-2'],
                ]],
                ['cd' => 'DBIT', 'amount' => '5.00', 'bookingDate' => '2026-01-25', 'additionalInfo' => 'Fikcja Kontogebühr'],
                ['cd' => 'CRDT', 'amount' => '70.00', 'bookingDate' => '2026-01-18'],
                ['cd' => 'CRDT', 'amount' => '70.00', 'bookingDate' => '2026-01-18'],
            ],
        ])->toXml();
        $evidence = 0;
        if ($ingest) {
            $result = (new EvidenceRegistry($db))->ingest($account, $content, EvidenceRegistry::CHANNEL_UPLOAD, $user);
            self::assertNull($result['refusal']);
            $evidence = (int) $result['evidence'];
        }
        return ['account' => $account, 'evidence' => $evidence, 'lines' => $lines, 'content' => $content];
    }

    private static function outcome(array $m): ReconcileOutcome
    {
        global $db;
        $outcome = (new DecisionRegister($db))->result($m['account'], [$m['evidence']]);
        self::assertSame(ReconcileOutcome::STATUS_COMPUTED, $outcome->status, (string) $outcome->refusal);
        return $outcome;
    }

    /** Pozycja banku pary z linią $lineId. */
    private static function pairedIdentity(ReconcileOutcome $outcome, int $lineId): string
    {
        foreach ($outcome->match->pairs as $pair) {
            if ($pair['ledgerLineId'] === $lineId) {
                return $pair['bankIdentity'];
            }
        }
        self::fail('no pair with line ' . $lineId);
    }

    /** @return list<array<string, string|null>> */
    private static function decisions(int $accountId): array
    {
        global $db;
        $resql = $db->query('SELECT decision_type, fk_decision_revoked, note FROM ' . MAIN_DB_PREFIX . DecisionRegister::DECISION_TABLE . ' WHERE fk_account = ' . $accountId . ' ORDER BY rowid');
        self::assertNotFalse($resql);
        $rows = [];
        while ($row = $db->fetch_array($resql)) {
            $rows[] = ['type' => $row['decision_type'], 'target' => $row['fk_decision_revoked'], 'note' => $row['note']];
        }
        return $rows;
    }

    /** @return array<string, string> */
    private static function registerChecksums(): array
    {
        global $db;
        return FinancialSnapshot::tableChecksums($db, self::REGISTER_TABLES);
    }

    private static function reconcileRightId(): int
    {
        global $db;
        return (new \modBankImport($db))->numero + ReconcileScreen::RIGHT_OFFSET;
    }

    /** A non-administrator, with or without the reconcile right. */
    private static function user(bool $withRight): HttpSession
    {
        global $db, $user;
        [$id, $login, $password] = HarnessFixtures::createNonAdminUser($db, $user);
        if ($withRight) {
            $member = new \User($db);
            self::assertGreaterThan(0, $member->fetch($id));
            self::assertGreaterThan(0, $member->addrights(self::reconcileRightId()));
        }
        return HttpSession::loginAs($login, $password);
    }

    private static function assertNoRawKey(string $page): void
    {
        self::assertSame(0, preg_match('/BANKIMPORT_\w+/', $page, $m), 'untranslated key ' . ($m[0] ?? ''));
    }

    /** 2E-1: uprawnienie i menu w deskryptorze i po aktywacji w bazie. */
    public function test_2e1_descriptor_declares_the_right_and_the_menu(): void
    {
        global $db;
        $descriptor = new \modBankImport($db);
        $rights = array_values(array_filter($descriptor->rights, static fn(array $r): bool => $r[4] === ReconcileScreen::RIGHT));
        $this->assertCount(1, $rights);
        $this->assertSame(self::reconcileRightId(), $rights[0][0]);
        $this->assertSame(0, $rights[0][3], 'not granted by default (D2E-a)');
        $menu = array_values(array_filter($descriptor->menu, static fn(array $m): bool => $m['url'] === ReconcileScreen::PAGE));
        $this->assertCount(1, $menu);
        $this->assertStringContainsString("hasRight('bankimport', '" . ReconcileScreen::RIGHT . "')", $menu[0]['perms']);

        $resql = $db->query('SELECT module, perms FROM ' . MAIN_DB_PREFIX . 'rights_def WHERE id = ' . self::reconcileRightId());
        $row = $resql ? $db->fetch_object($resql) : null;
        $this->assertNotNull($row, 'right inserted on activation');
        $this->assertSame(['bankimport', ReconcileScreen::RIGHT], [$row->module, $row->perms]);
        $resql = $db->query('SELECT COUNT(*) AS n FROM ' . MAIN_DB_PREFIX . "menu WHERE module = 'bankimport' AND url = '" . $db->escape(ReconcileScreen::PAGE) . "'");
        $this->assertSame(1, (int) $db->fetch_object($resql)->n, 'menu entry inserted on activation');
    }

    /** 2E-2, R2-B4 (c): bez uprawnienia odmowa przy widoku i każdej akcji; nic nie zapisane. */
    public function test_2e2_user_without_the_right_is_refused_on_view_and_on_every_action(): void
    {
        $m = self::month();
        $http = self::user(false);
        $before = self::registerChecksums();

        $this->assertTrue(SetupPage::isAccessForbidden(ReconcilePage::view($http, $m['account'])), 'view');
        $this->assertTrue(SetupPage::isAccessForbidden($http->get(ReconcilePage::PATH)), 'page without account');
        $outcome = self::outcome($m);
        $identity = self::pairedIdentity($outcome, $m['lines']['L1']);
        $pages = [
            'upload'    => ReconcilePage::upload($http, $m['account'], $m['content']),
            'decide'    => ReconcilePage::decide($http, $m['account'], PriorAssignment::TYPE_ACCEPT, [$identity], [$m['lines']['L1']], '', [$m['evidence']]),
            'acceptall' => ReconcilePage::act($http, 'acceptall', $m['account'], ['evidence' => [$m['evidence']]]),
            'revoke'    => ReconcilePage::act($http, 'revoke', $m['account'], ['decision' => '1']),
            'rebuild'   => ReconcilePage::act($http, 'rebuild', $m['account']),
        ];
        foreach ($pages as $action => $page) {
            $this->assertTrue(SetupPage::isAccessForbidden($page), $action . ' refused by the right');
            $this->assertFalse(SetupPage::isCsrfRefusal($page), $action . ' not by the token');
        }
        $this->assertSame($before, self::registerChecksums());
    }

    /** 2E-2: użytkownik bez administratora z uprawnieniem `reconcile` widzi wynik. */
    public function test_2e2_user_with_the_right_sees_the_result(): void
    {
        $m = self::month();
        $page = ReconcilePage::view(self::user(true), $m['account']);

        $this->assertFalse(SetupPage::isAccessForbidden($page));
        $this->assertStringContainsString(ReconcilePage::text('BANKIMPORT_Reconcile_Pairs'), $page);
        $this->assertStringContainsString('Fikcja Kunde AG', $page);
    }

    /** 2E-3, R2-B4 (d): rachunek innego podmiotu i rachunek nie w trybie `reconcile`. */
    public function test_2e3_account_out_of_reach_is_refused_and_nothing_is_written(): void
    {
        global $db, $user;
        $foreign = HarnessFixtures::createForeignBankAccount($db, $user);
        $import = HarnessFixtures::createBankAccount($db, $user);
        AccountModeFixture::set($db, $import, AccountModePolicy::MODE_IMPORT);
        $m = self::month();
        $http = HttpSession::loginAsHarnessAdmin();
        $before = self::registerChecksums();

        foreach ([$foreign => 'account_unavailable', $import => 'not_reconcile_mode'] as $accountId => $code) {
            $page = ReconcilePage::view($http, $accountId);
            $this->assertTrue(ImportPage::showsMessage($page, ReconcilePage::text(ReconcileScreen::KEY_REFUSED . $code)), $code);
            $this->assertStringNotContainsString(ReconcilePage::text('BANKIMPORT_Reconcile_Pairs'), $page, $code . ': no result');
            $page = ReconcilePage::upload($http, $accountId, $m['content']);
            $this->assertTrue(ImportPage::showsMessage($page, ReconcilePage::text(ReconcileScreen::KEY_REFUSED . $code)), $code . ' upload');
            ReconcilePage::decide($http, $accountId, PriorAssignment::TYPE_EXPLAINED, [], [], 'Fikcja', [$m['evidence']]);
            ReconcilePage::act($http, 'rebuild', $accountId);
        }
        $this->assertSame($before, self::registerChecksums());
    }

    /**
     * 2E-4: każda akcja bez tokenu albo ze złym tokenem nic nie zapisuje — także na instancji, która
     * sama tokenu nie wymaga (MAIN_SECURITY_CSRF_WITH_TOKEN = 0): stronę chroni CSRFCHECK_WITH_TOKEN.
     */
    public function test_2e4_actions_without_a_valid_token_write_nothing(): void
    {
        global $db, $conf;
        require_once DOL_DOCUMENT_ROOT . '/core/lib/admin.lib.php';
        $m = self::month();
        $http = HttpSession::loginAsHarnessAdmin();
        $identity = self::pairedIdentity(self::outcome($m), $m['lines']['L1']);
        $before = self::registerChecksums();
        $setting = getDolGlobalString(self::CSRF_SETTING);
        dolibarr_set_const($db, self::CSRF_SETTING, '0', 'chaine', 0, '', $conf->entity);
        try {
            foreach ([ReconcilePage::NO_TOKEN, ReconcilePage::WRONG_TOKEN] as $token) {
                $pages = [
                    ReconcilePage::upload($http, $m['account'], str_replace('MSG-2E-', 'MSG-2E-CSRF-', $m['content']), $token),
                    ReconcilePage::decide($http, $m['account'], PriorAssignment::TYPE_ACCEPT, [$identity], [$m['lines']['L1']], '', [$m['evidence']], $token),
                    ReconcilePage::act($http, 'acceptall', $m['account'], ['evidence' => [$m['evidence']]], $token),
                    ReconcilePage::act($http, 'revoke', $m['account'], ['decision' => '1'], $token),
                    ReconcilePage::act($http, 'rebuild', $m['account'], [], $token),
                ];
                foreach ($pages as $page) {
                    $this->assertTrue(ReconcilePage::isTokenRefusal($page), 'refused by the token check');
                }
            }
        } finally {
            dolibarr_set_const($db, self::CSRF_SETTING, $setting, 'chaine', 0, '', $conf->entity);
        }
        $this->assertSame($before, self::registerChecksums());
    }

    /** 2E-5, UZG-64: wszystkie części wyniku, opisy i kwoty, bez nieprzetłumaczonych kluczy. */
    public function test_2e5_the_result_shows_every_section(): void
    {
        global $db, $langs;
        $m = self::month();
        $page = ReconcilePage::view(HttpSession::loginAsHarnessAdmin(), $m['account']);

        foreach (['Checks', 'Pairs', 'Ambiguous', 'Conflicts', 'MissingInLedger', 'MissingInStatement', 'InTransit', 'Batches', 'Bridge', 'Decisions', 'Evidence', 'Rules'] as $section) {
            $this->assertStringContainsString(ReconcilePage::text('BANKIMPORT_Reconcile_' . $section), $page, $section);
        }
        foreach (['Fikcja Kunde AG', 'Rechnung FA-0301', 'Fikcja Dauerauftrag', 'Fikcja Kontogebühr', 'Fikcja Paket Eins'] as $text) {
            $this->assertStringContainsString(dol_escape_htmltag($text), $page, $text);
        }
        $currency = LedgerFixture::currency($db, $m['account']);
        foreach (['120.00', '-45.50', '30.00', '-5.00', '-60.00', '-200.00', '0.00'] as $amount) {
            $this->assertStringContainsString(price($amount, 0, $langs, 1, -1, -1, $currency), $page, $amount);
        }
        foreach ([ReconcileEngine::BATCH_COMPLETE, ReconcileEngine::BATCH_PARTIAL] as $batch) {
            $this->assertStringContainsString(ReconcilePage::text(ReconcileScreen::KEY_BATCH . $batch), $page);
        }
        $this->assertStringContainsString(ReconcilePage::text(ReconcileScreen::KEY_BRIDGE . 'differenceMinor'), $page);
        $this->assertStringContainsString(ReconcilePage::text(ReconcileScreen::KEY_STATE . ReconcileEngine::STATE_PROPOSED), $page);
        self::assertNoRawKey($page);
    }

    /** 2E-6, 2E-11: decyzje przez HTTP; odmowy z komunikatem bez zapisu; tabele finansowe bez zmian. */
    public function test_2e6_decisions_over_http(): void
    {
        global $db;
        $m = self::month();
        $http = HttpSession::loginAsHarnessAdmin();
        $before = FinancialSnapshot::capture($db);
        $outcome = self::outcome($m);
        $scope = [$m['evidence']];
        $l1 = self::pairedIdentity($outcome, $m['lines']['L1']);
        [$group] = $outcome->match->ambiguous;
        $fee = array_values(array_filter($outcome->match->missingInLedger, static fn(array $i): bool => $i['amountMinor'] === -500))[0]['bankIdentity'];

        $page = ReconcilePage::decide($http, $m['account'], PriorAssignment::TYPE_ACCEPT, [$l1], [$m['lines']['L1']], '', $scope);
        $this->assertTrue(ImportPage::showsMessage($page, ReconcilePage::text('BANKIMPORT_Reconcile_DecisionSaved')));
        $page = ReconcilePage::decide($http, $m['account'], PriorAssignment::TYPE_EXPLAINED, [$fee], [], '', $scope);
        $this->assertTrue(ImportPage::showsMessage($page, ReconcilePage::text(ReconcileScreen::KEY_REFUSED . DecisionRegister::REFUSED_NOTE_REQUIRED)), 'note required');
        $page = ReconcilePage::decide($http, $m['account'], PriorAssignment::TYPE_MANUAL_PAIR, [$fee], [$m['lines']['L8']], '', $scope);
        $this->assertTrue(ImportPage::showsMessage($page, ReconcilePage::text(ReconcileScreen::KEY_REFUSED . 'amount_mismatch')), 'validator error shown');
        $this->assertSame([['type' => 'accept', 'target' => null, 'note' => null]], self::decisions($m['account']), 'refusals write nothing');

        ReconcilePage::decide($http, $m['account'], PriorAssignment::TYPE_EXPLAINED, [$fee], [], 'Fikcja Gebühr, Bank fragen', $scope);
        ReconcilePage::decide($http, $m['account'], PriorAssignment::TYPE_REJECT, [$group['bankIdentities'][0]], [$group['ledgerLineIds'][0]], '', $scope);
        $page = ReconcilePage::act($http, 'acceptall', $m['account'], ['evidence' => $scope]);
        $this->assertTrue(ImportPage::showsMessage($page, ReconcilePage::text('BANKIMPORT_Reconcile_AcceptedAll', 4, 0)), 'four proposed pairs left');
        $states = array_unique(array_column(self::outcome($m)->match->pairs, 'state'));
        $this->assertSame([ReconcileEngine::STATE_CONFIRMED], array_values($states));

        $accept = (new DecisionRegister($db))->history($m['account'])[0]['id'];
        $page = ReconcilePage::act($http, 'revoke', $m['account'], ['decision' => (string) $accept, 'note' => 'Fikcja falsch', 'evidence' => $scope]);
        $this->assertTrue(ImportPage::showsMessage($page, ReconcilePage::text('BANKIMPORT_Reconcile_DecisionRevoked')));
        $types = array_column(self::decisions($m['account']), 'type');
        $this->assertSame(['accept', 'explained', 'reject', 'accept', 'accept', 'accept', 'accept', 'revoke'], $types);
        $this->assertStringContainsString(dol_escape_htmltag('Fikcja Gebühr, Bank fragen'), ReconcilePage::view($http, $m['account']), 'decision note listed');
        $this->assertSame([], $before->diff(FinancialSnapshot::capture($db)));
    }

    /** 2E-8, UZG-63: numer rachunku ani IBAN kontrahenta nie trafiają na stronę ani do logu debug. */
    public function test_2e8_no_account_number_on_the_page_or_in_the_debug_log(): void
    {
        $m = self::month(false);
        $http = HttpSession::loginAsHarnessAdmin();
        $pages = [];
        $log = HttpDebugLog::capture(static function () use ($http, $m, &$pages): void {
            $pages[] = ReconcilePage::upload($http, $m['account'], $m['content']);
            $pages[] = ReconcilePage::view($http, $m['account']);
            $pages[] = ReconcilePage::act($http, 'acceptall', $m['account']);
        });

        $this->assertStringContainsString('reconcile.php', $log, 'the capture saw the requests');
        $this->assertStringContainsString('Fikcja Kunde AG', $pages[1], 'the description is shown');
        foreach (self::ACCOUNT_NUMBERS as $number) {
            foreach ($pages as $page) {
                $this->assertStringNotContainsString($number, $page);
            }
            $this->assertStringNotContainsString($number, $log);
        }
    }

    /** D2E-c: zakres bez żadnego pliku nie znaczy „wszystkie pliki”; ekran prosi o wybór i nic nie liczy. */
    public function test_2e5_an_empty_file_selection_computes_nothing(): void
    {
        $m = self::month();
        $http = HttpSession::loginAsHarnessAdmin();

        $page = $http->get(ReconcilePage::PATH . '?' . http_build_query(['accountid' => $m['account'], 'scope' => 1]));

        $this->assertStringContainsString(ReconcilePage::text('BANKIMPORT_Reconcile_NoFileSelected'), $page);
        $this->assertStringNotContainsString(ReconcilePage::text('BANKIMPORT_Reconcile_Pairs'), $page);
        $this->assertStringContainsString(ReconcilePage::text('BANKIMPORT_Reconcile_Pairs'), ReconcilePage::view($http, $m['account']), 'control: the default scope computes');
    }

    /** 2E-9: wczytanie pliku przez ekran, ponowne wczytanie i odmowy. */
    public function test_2e9_upload_through_the_screen(): void
    {
        global $db;
        $m = self::month(false);
        $http = HttpSession::loginAsHarnessAdmin();

        $page = ReconcilePage::upload($http, $m['account'], $m['content']);
        $this->assertTrue(ImportPage::showsMessage($page, ReconcilePage::text('BANKIMPORT_Reconcile_Uploaded', 1)));
        $resql = $db->query('SELECT e.channel FROM ' . MAIN_DB_PREFIX . EvidenceRegistry::EVIDENCE_TABLE . ' AS e JOIN ' . MAIN_DB_PREFIX . EvidenceRegistry::SOURCE_TABLE
            . ' AS s ON s.fk_evidence = e.rowid WHERE s.fk_account = ' . $m['account']);
        $this->assertSame(EvidenceRegistry::CHANNEL_UPLOAD, $db->fetch_object($resql)->channel);
        $this->assertStringContainsString('Fikcja Kunde AG', ReconcilePage::view($http, $m['account']), 'the loaded file is in the default scope');
        $before = self::registerChecksums();

        $page = ReconcilePage::upload($http, $m['account'], $m['content']);
        $this->assertTrue(ImportPage::showsMessage($page, ReconcilePage::text('BANKIMPORT_Reconcile_AlreadyRegistered')));
        $other = (new CamtFixtureBuilder())->statement(['id' => 'STMT-OTHER', 'iban' => CamtFixtureBuilder::OTHER_IBAN, 'entries' => []])->toXml();
        $page = ReconcilePage::upload($http, $m['account'], $other);
        $this->assertTrue(ImportPage::showsMessage($page, ReconcilePage::text(ReconcileScreen::KEY_REFUSED . EvidenceRegistry::REFUSED_NO_STATEMENT_OF_ACCOUNT)));
        $page = ReconcilePage::upload($http, $m['account'], 'not a bank file');
        $this->assertTrue(ImportPage::showsMessage($page, ReconcilePage::text(ReconcileScreen::KEY_REFUSED . EvidenceRegistry::REFUSED_FILE_UNREADABLE)));
        $this->assertSame($before, self::registerChecksums());
    }

    /** 2E-10, D2C-o: nagłówki innego przepisu odcisku, przebudowa z ekranu. */
    public function test_2e10_rebuild_from_the_screen(): void
    {
        global $db;
        $m = self::month();
        $table = MAIN_DB_PREFIX . EvidenceRegistry::HEADER_TABLE;
        $this->assertNotFalse($db->query('UPDATE ' . $table . " SET fingerprint_recipe = 'fingerprint-0' WHERE fk_account = " . $m['account']));
        $http = HttpSession::loginAsHarnessAdmin();

        $page = ReconcilePage::view($http, $m['account']);
        $this->assertTrue(ImportPage::showsMessage($page, ReconcilePage::text(ReconcileScreen::KEY_REFUSED . EvidenceRegistry::REFUSED_REBUILD_NEEDED)));
        $this->assertStringContainsString('value="rebuild"', $page);

        $page = ReconcilePage::act($http, 'rebuild', $m['account']);
        $this->assertTrue(ImportPage::showsMessage($page, ReconcilePage::text('BANKIMPORT_Reconcile_Rebuilt')));
        $resql = $db->query('SELECT DISTINCT fingerprint_recipe FROM ' . $table . ' WHERE fk_account = ' . $m['account']);
        $this->assertSame(StatementFingerprint::RECIPE, $db->fetch_object($resql)->fingerprint_recipe);
        $this->assertStringNotContainsString('value="rebuild"', ReconcilePage::view($http, $m['account']));
    }
}
