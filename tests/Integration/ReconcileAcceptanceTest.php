<?php

namespace BankImport\Tests\Integration;

use BankImport\DecisionRegister;
use BankImport\EvidenceRegistry;
use BankImport\ReconcileScreen;
use BankImport\Reconcile\AccountModePolicy;
use BankImport\Reconcile\PriorAssignment;
use BankImport\Reconcile\ReconcileEngine;
use BankImport\Reconcile\ReconcileOutcome;
use BankImport\Tests\Support\CamtFixtureBuilder;
use BankImport\Tests\Support\Integration\AccountModeFixture;
use BankImport\Tests\Support\Integration\FinancialSnapshot;
use BankImport\Tests\Support\Integration\HarnessFixtures;
use BankImport\Tests\Support\Integration\HttpDebugLog;
use BankImport\Tests\Support\Integration\HttpSession;
use BankImport\Tests\Support\Integration\ImportPage;
use BankImport\Tests\Support\Integration\InstanceSnapshot;
use BankImport\Tests\Support\Integration\LedgerFixture;
use BankImport\Tests\Support\Integration\NativeListPage;
use BankImport\Tests\Support\Integration\ReconcilePage;
use BankImport\Tests\Support\Integration\SetupPage;
use BankImport\Tests\Support\Integration\VariousPaymentPage;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../core/class/ReconcileScreen.php';

/**
 * Odbiór D4 na jednorazowym Dolibarrze 24.0.4 (przyrost 2G, docs/specs/tryb-uzgadniaj.md §15, §33):
 * R2-B1…R2-B4 w pełnym przebiegu przez HTTP, jak człowiek, i UZG-63 po tym przebiegu. Rachunki,
 * numery, nazwy i kwoty fikcyjne; IBAN losowy w każdym uruchomieniu.
 */
final class ReconcileAcceptanceTest extends TestCase
{
    /** Statement number the core is given on "Reconcile": the screen's proposal for March 2026. */
    private const MARCH_NUMBER = '202603';

    /**
     * Account in mode `unset` with the lines of a fictional March (Dolibarr's existing state, before
     * any snapshot), and the two files of that March: camt.053 (the batch entry without details) and
     * camt.054 (the batch's details).
     *
     * L1 pair accepted alone; L2 pair accepted by "accept all", later revoked; L3, L4 the batch's
     * details from camt.054; L5 manual pair (outside the date window); L6, L7 ambiguous group, L6
     * rejected; L8 only in Dolibarr; L9 in transit; the fee only in the statement, explained.
     *
     * @return array{account: int, lines: array<string, int>, statement: string, notification: string, ibans: list<string>}
     */
    private static function march(): array
    {
        global $db, $user;
        $iban = CamtFixtureBuilder::fictionalIban();
        $counterparty = CamtFixtureBuilder::fictionalIban();
        $account = LedgerFixture::account($db, $user, $iban);
        $currency = LedgerFixture::currency($db, $account);
        $l = static fn(string $date, string $amount): int => LedgerFixture::line($db, $user, $account, $date, $amount);
        $lines = [
            'L1' => $l('2026-03-06', '120.00'), 'L2' => $l('2026-03-10', '-45.50'), 'L3' => $l('2026-03-15', '200.00'),
            'L4' => $l('2026-03-15', '100.00'), 'L5' => $l('2026-03-29', '64.00'), 'L6' => $l('2026-03-18', '70.00'),
            'L7' => $l('2026-03-18', '70.00'), 'L8' => $l('2026-03-05', '-60.00'), 'L9' => $l('2026-03-31', '-200.00'),
        ];
        $batchRef = 'BANK-2G-' . $account . '-B';
        $statement = (new CamtFixtureBuilder())->messageId('MSG-2G-' . $account)->statement([
            'id' => $iban . '-2026-03', 'iban' => $iban, 'seq' => '3', 'from' => '2026-03-01', 'to' => '2026-03-31', 'currency' => $currency,
            'entries' => [
                ['cd' => 'CRDT', 'amount' => '120.00', 'bookingDate' => '2026-03-06', 'ref' => 'BANK-2G-' . $account . '-1', 'details' => [[
                    'amount' => '120.00', 'cd' => 'CRDT', 'debtor' => 'Fikcja Kunde AG', 'debtorIban' => $counterparty,
                    'rmtInf' => '<Ustrd>Rechnung FA-0302 von ' . trim(chunk_split($counterparty, 4, ' ')) . '</Ustrd>',
                ]]],
                ['cd' => 'DBIT', 'amount' => '45.50', 'bookingDate' => '2026-03-10', 'additionalInfo' => 'Fikcja Dauerauftrag ' . $iban],
                ['cd' => 'CRDT', 'amount' => '300.00', 'bookingDate' => '2026-03-15', 'ref' => $batchRef, 'batch' => '2'],
                ['cd' => 'CRDT', 'amount' => '64.00', 'bookingDate' => '2026-03-20'],
                ['cd' => 'CRDT', 'amount' => '70.00', 'bookingDate' => '2026-03-18'],
                ['cd' => 'DBIT', 'amount' => '5.00', 'bookingDate' => '2026-03-25', 'additionalInfo' => 'Fikcja Kontogebühr'],
            ],
        ])->toXml();
        $notification = (new CamtFixtureBuilder('camt.054'))->messageId('NTF-2G-' . $account)->statement([
            'id' => 'NTF-' . $iban, 'iban' => $iban, 'currency' => $currency,
            'entries' => [['cd' => 'CRDT', 'amount' => '300.00', 'bookingDate' => '2026-03-15', 'ref' => $batchRef, 'batch' => '2', 'details' => [
                ['amount' => '200.00', 'cd' => 'CRDT', 'e2e' => 'E2E-2G-1', 'debtor' => 'Fikcja Paket Eins', 'debtorIban' => $counterparty],
                ['amount' => '100.00', 'cd' => 'CRDT', 'e2e' => 'E2E-2G-2'],
            ]]],
        ])->toXml();
        return ['account' => $account, 'lines' => $lines, 'statement' => $statement, 'notification' => $notification, 'ibans' => [$iban, $counterparty]];
    }

    /**
     * The full reconcile run of R2-B1 as a person does it in the browser, up to opening the link to
     * Dolibarr's own list without pressing "Reconcile". Returns every page seen.
     *
     * @return list<string>
     */
    private static function fullRun(HttpSession $http, array $m): array
    {
        global $db;
        $account = $m['account'];
        $pages = [];
        $pages[] = $page = SetupPage::changeMode($http, $account, AccountModePolicy::MODE_RECONCILE);
        self::assertSame(AccountModePolicy::MODE_RECONCILE, AccountModeFixture::storedMode($db, $account), 'mode chosen on the setup page');

        $pages[] = $page = ReconcilePage::upload($http, $account, $m['statement']);
        self::assertTrue(ImportPage::showsMessage($page, ReconcilePage::text('BANKIMPORT_Reconcile_Uploaded', 1)), 'camt.053 loaded');
        $pages[] = $page = ReconcilePage::upload($http, $account, $m['notification']);
        self::assertTrue(ImportPage::showsMessage($page, ReconcilePage::text('BANKIMPORT_Reconcile_Uploaded', 1)), 'camt.054 loaded');
        $pages[] = ReconcilePage::view($http, $account);

        $outcome = self::outcome($account);
        $byLine = self::pairIdentities($outcome);
        self::assertSame(ReconcileEngine::LEVEL_DETAIL, self::pairLevel($outcome, $m['lines']['L3']), 'the camt.054 details pair on the detail level');
        self::assertCount(1, $outcome->match->ambiguous, 'L6, L7 and the entry of 70.00');
        [$group] = $outcome->match->ambiguous;
        $open = static function (string $amount) use ($outcome): string {
            $identities = array_column($outcome->match->missingInLedger, 'bankIdentity', 'amountMinor');
            self::assertArrayHasKey(CamtFixtureBuilder::cents($amount), $identities, $amount . ' missing in Dolibarr');
            return $identities[CamtFixtureBuilder::cents($amount)];
        };

        $decisions = [
            [PriorAssignment::TYPE_ACCEPT, [$byLine[$m['lines']['L1']]], [$m['lines']['L1']], ''],
            [PriorAssignment::TYPE_MANUAL_PAIR, [$open('64.00')], [$m['lines']['L5']], ''],
            [PriorAssignment::TYPE_REJECT, $group['bankIdentities'], [$m['lines']['L6']], ''],
            [PriorAssignment::TYPE_EXPLAINED, [$open('-5.00')], [], 'Fikcja Gebühr laut Bank'],
        ];
        foreach ($decisions as [$type, $bank, $lines, $note]) {
            $pages[] = $page = ReconcilePage::decide($http, $account, $type, $bank, $lines, $note);
            self::assertTrue(ImportPage::showsMessage($page, ReconcilePage::text('BANKIMPORT_Reconcile_DecisionSaved')), $type . ' saved');
        }
        $pages[] = $page = ReconcilePage::act($http, 'acceptall', $account);
        self::assertTrue(ImportPage::showsMessage($page, ReconcilePage::text('BANKIMPORT_Reconcile_AcceptedAll', 4, 0)), 'L2, L3, L4, L7 accepted');
        $acceptL2 = self::decisionOnLine($account, $m['lines']['L2']);
        $pages[] = $page = ReconcilePage::act($http, 'revoke', $account, ['decision' => (string) $acceptL2, 'note' => 'Fikcja: noch prüfen']);
        self::assertTrue(ImportPage::showsMessage($page, ReconcilePage::text('BANKIMPORT_Reconcile_DecisionRevoked')), 'revoked');

        $pages[] = $page = ReconcilePage::upload($http, $account, $m['statement']);
        self::assertTrue(ImportPage::showsMessage($page, ReconcilePage::text('BANKIMPORT_Reconcile_AlreadyRegistered')), 'the same file again registers nothing');

        $pages[] = $page = ReconcilePage::view($http, $account);
        self::assertStringContainsString(ReconcilePage::text('BANKIMPORT_Reconcile_NativeConfirmed', 0, 5), $page);
        $link = NativeListPage::linkOn($page);
        self::assertNotNull($link, 'link to the native list offered');
        $pages[] = $list = $http->get($link);
        self::assertSame(self::MARCH_NUMBER, NativeListPage::numberField($list), 'number proposed in the native list');
        return $pages;
    }

    private static function outcome(int $accountId): ReconcileOutcome
    {
        global $db;
        $loaded = (new EvidenceRegistry($db))->loaded($accountId);
        self::assertIsArray($loaded);
        $outcome = (new DecisionRegister($db))->result($accountId, array_column($loaded, 'evidence'));
        self::assertSame(ReconcileOutcome::STATUS_COMPUTED, $outcome->status, (string) $outcome->refusal);
        return $outcome;
    }

    /** @return array<int, string> ledger line id => bank identity of its pair */
    private static function pairIdentities(ReconcileOutcome $outcome): array
    {
        return array_column($outcome->match->pairs, 'bankIdentity', 'ledgerLineId');
    }

    private static function pairLevel(ReconcileOutcome $outcome, int $lineId): ?string
    {
        return array_column($outcome->match->pairs, 'level', 'ledgerLineId')[$lineId] ?? null;
    }

    /** The decision row (still in force) that holds $lineId. */
    private static function decisionOnLine(int $accountId, int $lineId): int
    {
        global $db;
        $effective = (new DecisionRegister($db))->effective($accountId);
        self::assertIsArray($effective);
        foreach ($effective as $decision) {
            if (in_array($lineId, $decision->ledgerLineIds(), true)) {
                return $decision->decisionId;
            }
        }
        self::fail('no decision holds line ' . $lineId);
    }

    /**
     * 2G-1 (R2-B1), 2G-3 (R2-B4 a), 2G-2 (R2-B4 e): the full run changes nothing outside the module;
     * the import refuses the account; only the core's own "Reconcile" sets the reconcile flags.
     */
    public function test_r2b1_full_run_writes_nothing_outside_the_module(): void
    {
        global $db, $user;
        $m = self::march();
        $importAccount = HarnessFixtures::createBankAccount($db, $user);
        AccountModeFixture::set($db, $importAccount, AccountModePolicy::MODE_IMPORT);
        $http = HttpSession::loginAsHarnessAdmin();
        $financial = FinancialSnapshot::capture($db);
        $instance = InstanceSnapshot::capture($db);

        self::fullRun($http, $m);
        // R2-B4 (a) on the same account, now with files and decisions in the register.
        $page = ImportPage::upload($http, $m['account']);
        $this->assertTrue(ImportPage::showsMessage($page, ImportPage::refusalText(AccountModePolicy::MODE_RECONCILE)), 'import preview refused');
        $this->assertFalse(HttpSession::hasHiddenField($page, 'tokenfile'), 'no preview parked');
        $preview = ImportPage::upload($http, $importAccount);
        $this->assertTrue(HttpSession::hasHiddenField($preview, 'tokenfile'), 'a genuine preview on the import account (control)');
        $page = ImportPage::commit($http, $preview, $m['account']);
        $this->assertTrue(ImportPage::showsMessage($page, ImportPage::refusalText(AccountModePolicy::MODE_RECONCILE)), 'forged commit refused');

        $this->assertSame([], $financial->diff(FinancialSnapshot::capture($db)), 'R2-B1: financial tables, flags and balances unchanged');
        $after = InstanceSnapshot::capture($db);
        $this->assertSame([], $instance->changesOutsideTheModule($after), 'R2-B1: only the module tables and directory changed');
        $this->assertNotSame([], $instance->changesInsideTheModule($after), 'the run left its trace in the module');

        // R2-B4 (e): the person presses "Reconcile" in Dolibarr's own list.
        $list = $http->get((string) NativeListPage::linkOn(ReconcilePage::view($http, $m['account'])));
        $ticked = array_keys(array_filter(NativeListPage::checkboxes($list)));
        $expected = [$m['lines']['L1'], $m['lines']['L3'], $m['lines']['L4'], $m['lines']['L5'], $m['lines']['L7']];
        sort($expected);
        $this->assertSame($expected, $ticked, 'exactly the lines of accepted pairs ticked');
        $before = FinancialSnapshot::capture($db);
        NativeListPage::confirm($http, $list, $m['account'], self::MARCH_NUMBER, $ticked);

        $after = FinancialSnapshot::capture($db);
        $this->assertSame([], $before->changesBeyondReconcileFlags($after), 'only the flags: same lines, amounts, largest rowid and balances');
        $flags = LedgerFixture::reconcileFlags($db, $m['lines']);
        foreach ($m['lines'] as $name => $id) {
            $confirmed = in_array($id, $expected, true);
            $this->assertSame($confirmed ? ['rappro' => 1, 'num_releve' => self::MARCH_NUMBER] : ['rappro' => 0, 'num_releve' => null], $flags[$id], $name);
        }
        $this->assertStringContainsString(ReconcilePage::text('BANKIMPORT_Reconcile_NativeConfirmed', 5, 5), ReconcilePage::view($http, $m['account']));
    }

    /**
     * 2G-4 (R2-B2): a statement entry without a line is missing; a person adds the line on Dolibarr's
     * own screen; the same file recomputed pairs it; an overlapping export with the same entry adds no
     * second position and no second pair; the decisions taken before it stand (also the one on that
     * entry); the module writes no line.
     */
    public function test_r2b2_line_added_by_hand_is_found_again_and_an_overlapping_export_adds_nothing(): void
    {
        global $db, $user;
        $iban = CamtFixtureBuilder::fictionalIban();
        $account = LedgerFixture::reconcileAccount($db, $user, $iban);
        $currency = LedgerFixture::currency($db, $account);
        $known = LedgerFixture::line($db, $user, $account, '2026-03-05', '40.00');
        $refs = ['known' => 'BANK-2G-' . $account . '-F', 'missing' => 'BANK-2G-' . $account . '-E'];
        $entry = static fn(string $ref, string $amount, string $date): array => ['cd' => 'CRDT', 'amount' => $amount, 'bookingDate' => $date, 'ref' => $ref];
        $march = (new CamtFixtureBuilder())->messageId('MSG-2G-B2-' . $account)->statement([
            'id' => 'STMT-2G-B2-1', 'iban' => $iban, 'seq' => '3', 'from' => '2026-03-01', 'to' => '2026-03-31', 'currency' => $currency,
            'entries' => [$entry($refs['known'], '40.00', '2026-03-05'), $entry($refs['missing'], '85.00', '2026-03-12')],
        ])->toXml();
        $http = HttpSession::loginAsHarnessAdmin();
        ReconcilePage::upload($http, $account, $march);
        $outcome = self::outcome($account);
        $page = ReconcilePage::decide($http, $account, PriorAssignment::TYPE_ACCEPT, [self::pairIdentities($outcome)[$known]], [$known]);
        $this->assertTrue(ImportPage::showsMessage($page, ReconcilePage::text('BANKIMPORT_Reconcile_DecisionSaved')));
        $missingAmount = CamtFixtureBuilder::cents('85.00');
        $missing = array_column(self::outcome($account)->match->missingInLedger, 'bankIdentity', 'amountMinor')[$missingAmount] ?? null;
        $this->assertNotNull($missing, 'the entry without a line is missing in Dolibarr');

        $beforeHand = FinancialSnapshot::capture($db);
        VariousPaymentPage::add($http, $account, '2026-03-12', '85.00', 'Fikcja Nachtrag von Hand');
        $added = self::lastLine($account);
        $this->assertNotSame($known, $added, 'the person added a line');
        $byHand = $beforeHand->changedKeys(FinancialSnapshot::capture($db));
        $this->assertSame(['bank', 'bank_url', 'payment_various'], array_values(array_intersect(['bank', 'bank_url', 'payment_various'], $byHand)), 'the core wrote the line, its link and the payment (control)');
        $financial = FinancialSnapshot::capture($db);
        $instance = InstanceSnapshot::capture($db);

        $outcome = self::outcome($account);
        $this->assertSame($missing, self::pairIdentities($outcome)[$added] ?? null, 'recomputing the same file proposes the pair');
        $this->assertNotContains($missing, array_column($outcome->match->missingInLedger, 'bankIdentity'), 'no longer missing');
        $page = ReconcilePage::decide($http, $account, PriorAssignment::TYPE_ACCEPT, [$missing], [$added]);
        $this->assertTrue(ImportPage::showsMessage($page, ReconcilePage::text('BANKIMPORT_Reconcile_DecisionSaved')), 'the person accepts the new pair');
        $overlap = (new CamtFixtureBuilder())->messageId('MSG-2G-B2-OVERLAP-' . $account)->statement([
            'id' => 'STMT-2G-B2-2', 'iban' => $iban, 'seq' => '4', 'from' => '2026-03-10', 'to' => '2026-04-10', 'currency' => $currency, 'opening' => '40.00',
            'entries' => [$entry($refs['missing'], '85.00', '2026-03-12'), $entry('BANK-2G-' . $account . '-G', '10.00', '2026-04-02')],
        ])->toXml();
        $page = ReconcilePage::upload($http, $account, $overlap);
        $this->assertTrue(ImportPage::showsMessage($page, ReconcilePage::text('BANKIMPORT_Reconcile_Uploaded', 1)), 'overlapping export loaded');
        $page = ReconcilePage::view($http, $account);

        $outcome = self::outcome($account);
        $positions = array_merge(array_column($outcome->match->pairs, 'bankIdentity'), array_column($outcome->match->missingInLedger, 'bankIdentity'));
        $this->assertSame(1, count(array_keys($positions, $missing, true)), 'one position for the entry in both exports');
        $this->assertNotContains($missingAmount, array_column($outcome->match->missingInLedger, 'amountMinor'), 'no second position of it under another identity');
        $this->assertSame([], $outcome->match->ambiguous);
        $this->assertSame([$added], array_keys(self::pairIdentities($outcome), $missing, true), 'one pair for it');
        $this->assertSame([], $outcome->match->conflicts);
        $states = array_column($outcome->match->pairs, 'state', 'ledgerLineId');
        $this->assertSame(ReconcileEngine::STATE_CONFIRMED, $states[$known], 'the earlier decision stands');
        $this->assertSame(ReconcileEngine::STATE_CONFIRMED, $states[$added], 'the decision on the entry repeated by the overlapping export stands');
        $this->assertStringContainsString(ReconcilePage::text('BANKIMPORT_Reconcile_Pairs'), $page);
        $this->assertSame($added, self::lastLine($account), 'the module added no line');
        $this->assertSame([], $financial->diff(FinancialSnapshot::capture($db)), 'R2-B1 still holds');
        $this->assertSame([], $instance->changesOutsideTheModule(InstanceSnapshot::capture($db)));
    }

    /**
     * 2G-5 (R2-B3) through the screen: (a) two lines of one amount and one entry, (b) overpayment 120
     * against a line of 100, (c) the same bank reference on two statement positions, (d) a repeated
     * EndToEndId with two lines of one amount. No pair anywhere, both sides visible with their reason,
     * nothing chosen; the person settles (a) by hand and the other line stays missing. Lines carry no
     * identifiers in reconcile mode before E13 (D2B-g), so the conflict of (b), (c) on two lines and the
     * P13 narrowing of (d) are proven by unit tests only (§33.4): on the harness (d) only shows that an
     * EndToEndId on the entry turns the group neither into a conflict nor into a pair.
     */
    public function test_r2b3_ambiguity_and_conflicts_leave_both_sides_open(): void
    {
        global $db, $user;
        $iban = CamtFixtureBuilder::fictionalIban();
        $account = LedgerFixture::reconcileAccount($db, $user, $iban);
        $currency = LedgerFixture::currency($db, $account);
        $l = static fn(string $date, string $amount): int => LedgerFixture::line($db, $user, $account, $date, $amount);
        $lines = [
            'a1' => $l('2026-03-14', '80.00'), 'a2' => $l('2026-03-16', '80.00'), 'b' => $l('2026-03-05', '100.00'),
            'c1' => $l('2026-03-08', '33.00'), 'c2' => $l('2026-03-09', '44.00'), 'd1' => $l('2026-03-22', '55.00'), 'd2' => $l('2026-03-22', '55.00'),
        ];
        $duplicated = 'BANK-2G-' . $account . '-DUP';
        $content = (new CamtFixtureBuilder())->messageId('MSG-2G-B3-' . $account)->statement([
            'id' => 'STMT-2G-B3', 'iban' => $iban, 'seq' => '3', 'from' => '2026-03-01', 'to' => '2026-03-31', 'currency' => $currency,
            'entries' => [
                ['cd' => 'CRDT', 'amount' => '80.00', 'bookingDate' => '2026-03-15'],
                ['cd' => 'CRDT', 'amount' => '120.00', 'bookingDate' => '2026-03-05', 'details' => [[
                    'amount' => '120.00', 'cd' => 'CRDT', 'rmtInf' => '<Strd><CdtrRefInf><Tp><CdOrPrtry><Cd>SCOR</Cd></CdOrPrtry></Tp><Ref>RF142G0301</Ref></CdtrRefInf></Strd>',
                ]]],
                ['cd' => 'CRDT', 'amount' => '33.00', 'bookingDate' => '2026-03-08', 'ref' => $duplicated],
                ['cd' => 'CRDT', 'amount' => '44.00', 'bookingDate' => '2026-03-09', 'ref' => $duplicated],
                ['cd' => 'CRDT', 'amount' => '55.00', 'bookingDate' => '2026-03-22', 'details' => [['amount' => '55.00', 'cd' => 'CRDT', 'e2e' => 'E2E-2G-REPEATED']]],
            ],
        ])->toXml();
        $http = HttpSession::loginAsHarnessAdmin();
        $financial = FinancialSnapshot::capture($db);
        ReconcilePage::upload($http, $account, $content);
        $page = ReconcilePage::view($http, $account);
        $outcome = self::outcome($account);

        $this->assertSame([], $outcome->match->pairs, 'no pair in any case');
        $groups = array_map(static function (array $g): array {
            sort($g['ledgerLineIds']);
            return $g['ledgerLineIds'];
        }, $outcome->match->ambiguous);
        sort($groups);
        $this->assertSame([[$lines['a1'], $lines['a2']], [$lines['d1'], $lines['d2']]], $groups, '(a), (d): ambiguous groups, not conflicts');
        $this->assertSame([['strong_id_duplicate_bank', 'acct_svcr_ref', 2]], array_map(
            static fn(array $c): array => [$c['type'], $c['attribute'], count($c['bankIdentities'])],
            $outcome->match->conflicts
        ), '(c): the repeated bank reference is a named conflict over both positions');
        $this->assertSame([CamtFixtureBuilder::cents('120.00')], array_column($outcome->match->missingInLedger, 'amountMinor'), '(b): the overpaid entry is open');
        $openLines = array_column($outcome->match->missingInStatement, 'ledgerLineId');
        sort($openLines);
        $this->assertSame([$lines['b'], $lines['c1'], $lines['c2']], $openLines, '(b), (c): the lines are open');
        // Both sides of every case are open on the page, offered for a decision (not only in the result).
        $open = ReconcilePage::openItems($page);
        sort($open['line']);
        $allLines = array_values($lines);
        sort($allLines);
        $this->assertSame($allLines, $open['line'], 'every line open on the page');
        $bankSide = array_merge(array_merge(...array_column($outcome->match->ambiguous, 'bankIdentities')),
            array_merge(...array_column($outcome->match->conflicts, 'bankIdentities')), array_column($outcome->match->missingInLedger, 'bankIdentity'));
        sort($bankSide);
        sort($open['bank']);
        $this->assertCount(5, $bankSide, 'the five entries');
        $this->assertSame($bankSide, $open['bank'], 'every entry open on the page');
        $this->assertStringContainsString(ReconcilePage::text(ReconcileScreen::KEY_CONFLICT . 'strong_id_duplicate_bank'), $page);

        $group = array_values(array_filter($outcome->match->ambiguous, static fn(array $g): bool => in_array($lines['a1'], $g['ledgerLineIds'], true)))[0];
        $page = ReconcilePage::decide($http, $account, PriorAssignment::TYPE_MANUAL_PAIR, $group['bankIdentities'], [$lines['a1']]);
        $this->assertTrue(ImportPage::showsMessage($page, ReconcilePage::text('BANKIMPORT_Reconcile_DecisionSaved')), 'settled by the person');
        $outcome = self::outcome($account);
        $this->assertSame([$lines['a1']], array_column($outcome->match->pairs, 'ledgerLineId'));
        $this->assertContains($lines['a2'], array_column($outcome->match->missingInStatement, 'ledgerLineId'), 'the other line is missing');
        $this->assertCount(1, $outcome->match->ambiguous, '(d) still waits for a person');
        $this->assertSame([], $financial->diff(FinancialSnapshot::capture($db)));
    }

    /**
     * 2G-6 (UZG-63): after the full run, neither the account number nor the counterparty's IBAN is in
     * any module table, any note of the account's lines, the debug log of the requests or any page of the
     * run (also the setup page and Dolibarr's own list behind the link). The evidence archive is the
     * file itself, byte for byte (UZG-60), and is not searched.
     */
    public function test_uzg63_no_account_number_after_the_full_run(): void
    {
        global $db;
        $m = self::march();
        $http = HttpSession::loginAsHarnessAdmin();
        $pages = [];
        $log = HttpDebugLog::capture(static function () use ($http, $m, &$pages): void {
            $pages = self::fullRun($http, $m);
        });

        $this->assertStringContainsString(ReconcileScreen::PAGE_PATH, $log, 'the capture saw the requests');
        $dump = '';
        foreach (InstanceSnapshot::tables($db, true) as $table) {
            $resql = $db->query('SELECT * FROM ' . MAIN_DB_PREFIX . $table);
            $this->assertNotFalse($resql, $table);
            while ($row = $db->fetch_array($resql)) {
                $dump .= json_encode($row);
            }
        }
        $resql = $db->query('SELECT note FROM ' . MAIN_DB_PREFIX . 'bank WHERE fk_account = ' . $m['account']);
        $this->assertNotFalse($resql);
        $notes = '';
        while ($row = $db->fetch_array($resql)) {
            $notes .= (string) $row['note'];
        }
        $allPages = implode('', $pages);
        $this->assertStringContainsString('Fikcja Kunde AG', $allPages, 'the pages show the descriptions');
        $this->assertStringContainsString('Rechnung FA-0302', $allPages, 'the payment text that carries the counterparty IBAN is shown (masked)');
        foreach ($m['ibans'] as $iban) {
            foreach (['module tables' => $dump, 'line notes' => $notes, 'debug log' => $log, 'pages' => $allPages] as $where => $text) {
                // Not assertStringNotContainsString: its failure would print the whole dump.
                $this->assertFalse(strpos(CamtFixtureBuilder::compact($text), substr($iban, 4)) !== false, $where . ': account number found (BBAN, any spacing)');
            }
        }
    }

    /** Newest bank line of the account. */
    private static function lastLine(int $accountId): int
    {
        global $db;
        $resql = $db->query('SELECT MAX(rowid) AS id FROM ' . MAIN_DB_PREFIX . 'bank WHERE fk_account = ' . $accountId);
        return (int) $db->fetch_object($resql)->id;
    }
}
