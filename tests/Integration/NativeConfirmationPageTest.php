<?php

namespace BankImport\Tests\Integration;

use BankImport\EvidenceRegistry;
use BankImport\ReconcileScreen;
use BankImport\Reconcile\NativeConfirmation;
use BankImport\Tests\Support\CamtFixtureBuilder;
use BankImport\Tests\Support\Integration\FinancialSnapshot;
use BankImport\Tests\Support\Integration\HarnessFixtures;
use BankImport\Tests\Support\Integration\HttpSession;
use BankImport\Tests\Support\Integration\ImportPage;
use BankImport\Tests\Support\Integration\LedgerFixture;
use BankImport\Tests\Support\Integration\NativeListPage;
use BankImport\Tests\Support\Integration\ReconcilePage;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../core/class/ReconcileScreen.php';
require_once __DIR__ . '/../../core/class/Reconcile/NativeConfirmation.php';
require_once __DIR__ . '/../../core/modules/modBankImport.class.php';

/**
 * Przyrost 2F przez HTTP na jednorazowym Dolibarrze 24.0.4 (docs/specs/tryb-uzgadniaj.md §10, §32;
 * UZG-65…UZG-67, R2-B4 (e)): odsyłacz z ekranu wyniku do natywnej listy uzgodnienia, natywne
 * „Uzgodnij” rdzenia i stan „potwierdzone natywnie” z odczytu. Dane fikcyjne.
 */
final class NativeConfirmationPageTest extends TestCase
{
    /** Rows of the snapshot that the core's "Reconcile" may change (rappro, num_releve of the lines). */
    private const RECONCILE_ROWS = ['bank', 'bank[rappro=1]', 'bank[num_releve]'];

    /**
     * Fikcyjny styczeń: dwie pary przyjęte przez ekran (L2 po końcu okresu), L3 bez pary.
     * $ambiguous: dwie linie i jeden wpis tej samej kwoty (grupa niejednoznaczna).
     *
     * @return array{account: int, lines: array<string, int>, http: HttpSession}
     */
    private static function january(bool $accept = true, bool $ambiguous = false): array
    {
        global $db, $user;
        $account = LedgerFixture::reconcileAccount($db, $user);
        $l = static fn(string $date, string $amount): int => LedgerFixture::line($db, $user, $account, $date, $amount);
        $lines = ['L1' => $l('2026-01-09', '120.00'), 'L2' => $l('2026-02-03', '75.00'), 'L3' => $l('2026-01-20', '10.00')];
        $entries = [
            ['cd' => 'CRDT', 'amount' => '120.00', 'bookingDate' => '2026-01-10', 'ref' => 'BANK-2F-' . $account . '-1'],
            ['cd' => 'CRDT', 'amount' => '75.00', 'bookingDate' => '2026-01-30', 'ref' => 'BANK-2F-' . $account . '-2'],
        ];
        if ($ambiguous) {
            $lines['L4'] = $l('2026-01-18', '70.00');
            $lines['L5'] = $l('2026-01-18', '70.00');
            $entries[] = ['cd' => 'CRDT', 'amount' => '70.00', 'bookingDate' => '2026-01-18'];
        }
        $content = (new CamtFixtureBuilder())->messageId('MSG-2F-' . $account)->statement([
            'id' => 'STMT-2F-' . $account, 'seq' => '1', 'from' => '2026-01-01', 'to' => '2026-01-31',
            'currency' => LedgerFixture::currency($db, $account), 'entries' => $entries,
        ])->toXml();
        self::assertNull((new EvidenceRegistry($db))->ingest($account, $content, EvidenceRegistry::CHANNEL_UPLOAD, $user)['refusal']);
        $http = HttpSession::loginAsHarnessAdmin();
        if ($accept) {
            ReconcilePage::act($http, 'acceptall', $account);
        }
        return ['account' => $account, 'lines' => $lines, 'http' => $http];
    }

    /** @return array<int, array{rappro: int, num_releve: ?string}> */
    private static function flags(array $lineIds): array
    {
        global $db;
        $resql = $db->query('SELECT rowid, rappro, num_releve FROM ' . MAIN_DB_PREFIX . 'bank WHERE rowid IN (' . implode(',', array_map('intval', $lineIds)) . ') ORDER BY rowid');
        self::assertNotFalse($resql);
        $flags = [];
        while ($row = $db->fetch_array($resql)) {
            $flags[(int) $row['rowid']] = ['rappro' => (int) $row['rappro'], 'num_releve' => $row['num_releve']];
        }
        return $flags;
    }

    /** 2F-3, 2F-4, UZG-65: the link opens the core list with the proposal and the accepted lines ticked; nothing written. */
    public function test_2f4_link_opens_the_native_list_with_the_accepted_lines_ticked_and_writes_nothing(): void
    {
        global $db;
        $m = self::january();
        $before = FinancialSnapshot::capture($db);
        $page = ReconcilePage::view($m['http'], $m['account']);

        $this->assertStringContainsString(ReconcilePage::text('BANKIMPORT_Reconcile_NativeConfirmed', 0, 2), $page);
        $this->assertStringContainsString('<strong>202601</strong>', $page, 'proposed number');
        $link = NativeListPage::linkOn($page);
        $this->assertNotNull($link, 'link offered');
        $this->assertStringNotContainsString('confirm_reconcile', $link);
        $this->assertStringNotContainsString('token', $link);

        $list = $m['http']->get($link);
        $this->assertSame('202601', NativeListPage::numberField($list), 'number field filled with the proposal');
        $this->assertSame([$m['lines']['L1'] => true, $m['lines']['L2'] => true, $m['lines']['L3'] => false], NativeListPage::checkboxes($list), 'exactly the accepted lines ticked, every row of the window on the page');
        $this->assertSame([], $before->diff(FinancialSnapshot::capture($db)), 'opening the link writes nothing');
        $this->assertSame([0, 0, 0], array_column(self::flags($m['lines']), 'rappro'));
    }

    /** 2F-5, UZG-66, R2-B4 (e): the core's "Reconcile" sets the flags; the screen reads "n of m"; only the flags changed. */
    public function test_2f5_native_reconcile_sets_the_flags_and_the_screen_reads_them(): void
    {
        global $db, $langs;
        $langs->load('banks');
        $m = self::january();
        $before = FinancialSnapshot::capture($db);
        $list = $m['http']->get((string) NativeListPage::linkOn(ReconcilePage::view($m['http'], $m['account'])));

        $done = NativeListPage::confirm($m['http'], $list, $m['account'], '202601', [$m['lines']['L1'], $m['lines']['L2']]);
        $this->assertTrue(ImportPage::showsMessage($done, ReconcilePage::text('XNewLinesConciliated', 2)), 'core confirmed');

        $this->assertSame([
            $m['lines']['L1'] => ['rappro' => 1, 'num_releve' => '202601'],
            $m['lines']['L2'] => ['rappro' => 1, 'num_releve' => '202601'],
            $m['lines']['L3'] => ['rappro' => 0, 'num_releve' => null],
        ], self::flags($m['lines']));
        $after = FinancialSnapshot::capture($db);
        $changed = array_map(static fn(string $d): string => explode(':', $d)[0], $before->diff($after));
        $this->assertSame([], array_diff($changed, self::RECONCILE_ROWS), 'only the reconcile flags moved: ' . implode('; ', $before->diff($after)));
        $bank = static fn(FinancialSnapshot $s): array => array_diff_key($s->toArray()['bank'], ['checksum' => true]);
        $this->assertSame($bank($before), $bank($after), 'same lines, amounts and largest rowid');
        $this->assertSame($before->toArray()['balances'], $after->toArray()['balances']);

        $page = ReconcilePage::view($m['http'], $m['account']);
        $this->assertStringContainsString(ReconcilePage::text('BANKIMPORT_Reconcile_NativeConfirmed', 2, 2), $page);
        $this->assertStringContainsString(ReconcilePage::text(ReconcileScreen::KEY_NATIVE . NativeConfirmation::LINK_NOTHING_PENDING), $page);
        $this->assertNull(NativeListPage::linkOn($page), 'nothing left to confirm');
    }

    /** 2F-5, §10 pkt 6: a line reconciled under another number is flagged, not corrected; the rest stays offered. */
    public function test_2f5_line_reconciled_under_another_number_is_flagged(): void
    {
        global $langs;
        $m = self::january();
        $list = $m['http']->get((string) NativeListPage::linkOn(ReconcilePage::view($m['http'], $m['account'])));
        NativeListPage::confirm($m['http'], $list, $m['account'], '202512', [$m['lines']['L1']]);

        $page = ReconcilePage::view($m['http'], $m['account']);
        $this->assertStringContainsString(ReconcilePage::text('BANKIMPORT_Reconcile_NativeConfirmed', 1, 2), $page);
        $this->assertStringContainsString(dol_escape_htmltag($langs->transnoentitiesnoconv('BANKIMPORT_Reconcile_NativeOtherNumber', '202512')), $page);
        $this->assertSame([$m['lines']['L2'] => true, $m['lines']['L3'] => false], NativeListPage::checkboxes($m['http']->get((string) NativeListPage::linkOn($page))));
        $this->assertSame('202512', self::flags([$m['lines']['L1']])[$m['lines']['L1']]['num_releve'], 'module corrected nothing');
    }

    /** 2F-1, UZG-67: BANK_STATEMENT_REGEX_RULE withholds a proposal that does not follow it, with the reason; the link stays without a number. */
    public function test_2f1_uzg67_statement_rule_decides_the_proposal(): void
    {
        $m = self::january();
        HarnessFixtures::withConstants([NativeConfirmation::SETTING_NUMBER_RULE => '^[0-9]{8}$'], function () use ($m): void {
            $page = ReconcilePage::view($m['http'], $m['account']);
            $this->assertStringContainsString(ReconcilePage::text(ReconcileScreen::KEY_NATIVE . NativeConfirmation::NUMBER_RULE_MISMATCH), $page);
            $this->assertSame('', NativeListPage::numberField($m['http']->get((string) NativeListPage::linkOn($page))), 'number left to the user');
        });
        HarnessFixtures::withConstants([NativeConfirmation::SETTING_NUMBER_RULE => '^[0-9]{6}$'], function () use ($m): void {
            $this->assertStringContainsString('<strong>202601</strong>', ReconcilePage::view($m['http'], $m['account']));
        });
    }

    /** 2F-1: with free statement numbers the format of the module setting reaches the core field as text. */
    public function test_2f1_free_number_format_reaches_the_core_field(): void
    {
        $m = self::january();
        HarnessFixtures::withConstants([NativeConfirmation::SETTING_FREE_NUMBER => '1', NativeConfirmation::SETTING_FORMAT => 'KA-{yyyy}/{mm}'], function () use ($m): void {
            $page = ReconcilePage::view($m['http'], $m['account']);
            $this->assertSame('KA-2026/01', NativeListPage::numberField($m['http']->get((string) NativeListPage::linkOn($page))));
        });
        HarnessFixtures::withConstants([NativeConfirmation::SETTING_FORMAT => 'KA-{yyyy}/{mm}'], function () use ($m): void {
            $page = ReconcilePage::view($m['http'], $m['account']);
            $this->assertStringContainsString(ReconcilePage::text(ReconcileScreen::KEY_NATIVE . NativeConfirmation::NUMBER_NOT_INTEGER), $page);
        });
    }

    /** 2F-2: no link without accepted lines, nor while an ambiguous group is open; the reason is shown. */
    public function test_2f2_link_withheld_with_its_reason(): void
    {
        $proposedOnly = self::january(false);
        $page = ReconcilePage::view($proposedOnly['http'], $proposedOnly['account']);
        $this->assertNull(NativeListPage::linkOn($page));
        $this->assertStringContainsString(ReconcilePage::text('BANKIMPORT_Reconcile_NativeConfirmed', 0, 0), $page);
        $this->assertStringContainsString(ReconcilePage::text(ReconcileScreen::KEY_NATIVE . NativeConfirmation::LINK_NOTHING_PENDING), $page);

        $ambiguous = self::january(true, true);
        $page = ReconcilePage::view($ambiguous['http'], $ambiguous['account']);
        $this->assertNull(NativeListPage::linkOn($page));
        $this->assertStringContainsString(ReconcilePage::text(ReconcileScreen::KEY_NATIVE . NativeConfirmation::LINK_AMBIGUOUS), $page);
        $this->assertStringContainsString(ReconcilePage::text('BANKIMPORT_Reconcile_NativeConfirmed', 0, 2), $page, 'state shown all the same');
    }

    /** 2F-2: a user without the core reconcile right gets the link and the notice that "Reconcile" needs it. */
    public function test_2f2_user_without_the_core_right_is_told(): void
    {
        global $db, $user;
        $m = self::january();
        [$id, $login, $password] = HarnessFixtures::createNonAdminUser($db, $user);
        $member = new \User($db);
        $this->assertGreaterThan(0, $member->fetch($id));
        $this->assertGreaterThan(0, $member->addrights((new \modBankImport($db))->numero + ReconcileScreen::RIGHT_OFFSET));
        $page = ReconcilePage::view(HttpSession::loginAs($login, $password), $m['account']);

        $this->assertNotNull(NativeListPage::linkOn($page));
        $this->assertStringContainsString(ReconcilePage::text('BANKIMPORT_Reconcile_NativeNeedsRight'), $page);
        $this->assertStringNotContainsString(ReconcilePage::text('BANKIMPORT_Reconcile_NativeNeedsRight'), ReconcilePage::view($m['http'], $m['account']), 'administrator has it');
    }

    /** G2F-8: a statement number typed in Dolibarr is shown as text, never as HTML. */
    public function test_g2f8_number_typed_in_dolibarr_is_escaped(): void
    {
        global $db, $langs;
        $m = self::january();
        LedgerFixture::setStatementNumber($db, $m['lines']['L1'], '<b>x</b>');
        $page = ReconcilePage::view($m['http'], $m['account']);
        $this->assertStringContainsString(ReconcilePage::text('BANKIMPORT_Reconcile_NativeConfirmed', 1, 2), $page, 'language loaded, state read');
        $this->assertStringNotContainsString('<b>x</b>', $page);
        $this->assertStringContainsString(dol_escape_htmltag($langs->transnoentitiesnoconv('BANKIMPORT_Reconcile_NativeOtherNumber', '<b>x</b>')), $page);
    }

    /** G2F-1, 2F-3, §10 pkt 3: above MAX_TICKED_ROWS rows the link carries filters only and the screen lists the lines to tick. */
    public function test_g2f1_above_the_row_limit_the_screen_lists_the_lines_to_tick(): void
    {
        global $db, $user;
        $m = self::january();
        for ($i = 0; $i < NativeConfirmation::MAX_TICKED_ROWS; $i++) {
            LedgerFixture::line($db, $user, $m['account'], '2026-01-21', '1.00');
        }
        $page = ReconcilePage::view($m['http'], $m['account']);
        $link = (string) NativeListPage::linkOn($page);

        $this->assertNotSame('', $link);
        $this->assertStringNotContainsString('rowid', $link);
        $this->assertStringNotContainsString('limit', $link);
        $this->assertStringContainsString(ReconcilePage::text('BANKIMPORT_Reconcile_NativeTickByHand', 2), $page);
        foreach ([$m['lines']['L1'], $m['lines']['L2']] as $id) {
            $this->assertStringContainsString(ReconcileScreen::LINE_CARD . $id . '"', $page);
        }
        $this->assertSame('202601', NativeListPage::numberField($m['http']->get($link)));
    }
}
