<?php

namespace BankImport\Tests\Unit\Reconcile;

use BankImport\Reconcile\BankPositions;
use BankImport\Reconcile\CamtParser;
use BankImport\Reconcile\CanonicalStatement;
use BankImport\Reconcile\EntryIdentity;
use BankImport\Reconcile\LedgerAccount;
use BankImport\Reconcile\PriorAssignment;
use BankImport\Reconcile\ReadContract;
use BankImport\Reconcile\ReconcileEngine;
use BankImport\Reconcile\ReconcileOutcome;
use BankImport\Reconcile\ReconcileService;
use BankImport\Reconcile\RecordedDecision;
use BankImport\Tests\Support\CamtFixtureBuilder;
use BankImport\Tests\Support\InMemoryLedger;
use BankImport\Tests\Support\MatchInputBuilder as B;
use BankImport\Tests\Support\PhpSource;
use PHPUnit\Framework\TestCase;

/**
 * H2b (docs/specs/tryb-uzgadniaj.md §36): zgodne rozszerzenie kontraktu odczytu 1 — kategoria, flagi,
 * współrzędne źródła i skrót szczegółu pozycji, pola G-3, linie Dolibarra, konflikty, grupy, rodzaj pary
 * i decyzje. Jeden wyciąg fikcyjny z każdą kategorią po obu stronach. Wszystkie dane fikcyjne.
 */
final class ReadContractExtensionTest extends TestCase
{
    /** Klucz pliku w zakresie (w kleju: identyfikator dowodu). */
    private const FILE = 40;

    /** Pola pozycji kontraktu 1 z §35, w tej kolejności, przed nowymi (H2b-1). */
    private const V1_FIELDS = [
        'bankIdentity', 'level', 'amountMinor', 'currency', 'bookingDate', 'counterpartyName', 'remittanceText',
        'counterpartyAccount', 'bankTransactionCode', 'ledgerLineIds', 'pairState',
    ];
    /** Pola pozycji dopisane w §36. */
    private const H2B_FIELDS = [
        'entryIdentity', 'source', 'detailHash', 'category', 'exclusionReason', 'flags', 'pairBasis', 'pairKind', 'decisionIds',
        'valueDate', 'reversal', 'additionalInfo', 'structuredRef', 'structuredRefType', 'invoiceRefToken', 'endToEndId',
    ];
    private const LINE_FIELDS = [
        'ledgerLineId', 'category', 'amountMinor', 'operationDate', 'reconciledNatively', 'exclusionReason', 'flags',
        'bankIdentities', 'decisionIds',
    ];
    private const DECISION_FIELDS = ['decisionId', 'type', 'state', 'bankIdentities', 'ledgerLineIds', 'decidedAt', 'userId', 'note'];

    private const SCOR = '<Strd><CdtrRefInf><Tp><CdOrPrtry><Cd>SCOR</Cd></CdOrPrtry></Tp><Ref>RF18539007547034</Ref></CdtrRefInf></Strd>';
    private const QRR_SWICO = '<Strd><CdtrRefInf><Tp><CdOrPrtry><Prtry>QRR</Prtry></CdOrPrtry></Tp><Ref>210000000003139471430009017</Ref></CdtrRefInf>'
        . '<AddtlRmtInf>//S1/10/FA-0002/11/260305</AddtlRmtInf></Strd>';

    /** Wpisy wyciągu marca, po indeksie wpisu. */
    private const PAIRED = 0;      // para proponowana z linią 11
    private const EXPLAINED = 1;   // brak w Dolibarrze, wyjaśniony decyzją 10, decyzja 30 nieaktualna
    private const NATIVE = 2;      // para proponowana z linią 12 uzgodnioną natywnie
    private const DECIDED = 3;     // obciążenie storno, para z decyzją 20 z linią 13
    private const BATCH = 4;       // paczka: szczegół 0 w parze z linią 14, reszta braki
    private const PENDING = 5;     // nie zaksięgowany: wykluczony
    private const COLLAPSED = 6;   // paczka bez par: jeden wpis, szczegóły w nim
    private const CONFLICT = 7;    // ten sam EndToEndId co linia 19, inna kwota
    private const AMBIGUOUS_A = 8; // dwa równe wpisy i dwie równe linie
    private const AMBIGUOUS_B = 9;
    private const PARTIAL_REFS = 10; // paczka bez par: dwa szczegóły z tą samą referencją, trzeci bez
    private const UNUSABLE = 11;     // paczka ze szczegółem bez kwoty: szczegóły nie do użycia

    private static function account(): LedgerAccount
    {
        return new LedgerAccount(B::ENTITY, B::ACCOUNT_ID, B::CURRENCY, CamtFixtureBuilder::IBAN, null);
    }

    private static function file(): string
    {
        $credit = static fn(string $amount, string $day, array $o = []): array => $o + ['amount' => $amount, 'cd' => 'CRDT', 'bookingDate' => '2026-03-' . $day];
        return (new CamtFixtureBuilder())->statement([
            'id' => 'STMT-H2B-03', 'seq' => '1', 'from' => '2026-03-01', 'to' => '2026-03-31', 'opening' => '1000.00', 'entries' => [
                $credit('100.00', '10', ['valueDate' => '2026-03-11', 'additionalInfo' => 'Gutschrift Fiktiv', 'details' => [
                    ['amount' => '100.00', 'cd' => 'CRDT', 'e2e' => 'E2E-H2B-0', 'rmtInf' => self::SCOR],
                ]]),
                $credit('7.00', '12'),
                $credit('50.00', '15'),
                ['amount' => '30.00', 'cd' => 'DBIT', 'bookingDate' => '2026-03-16', 'reversal' => true],
                $credit('525.00', '05', ['batch' => 4, 'valueDate' => '2026-03-06', 'reversal' => true, 'additionalInfo' => 'Sammelgutschrift Fiktiv', 'details' => [
                    ['amount' => '60.00', 'cd' => 'CRDT', 'e2e' => 'E2E-B1', 'rmtInf' => self::SCOR],
                    ['amount' => '445.00', 'cd' => 'CRDT', 'e2e' => 'E2E-B2', 'rmtInf' => self::QRR_SWICO],
                    ['amount' => '20.00', 'cd' => 'CRDT', 'e2e' => 'E2E-B3'],
                    ['amount' => '0.00', 'cd' => 'CRDT'],
                ]]),
                $credit('12.00', '17', ['status' => 'PDNG']),
                $credit('25.00', '19', ['details' => [
                    ['amount' => '10.00', 'cd' => 'CRDT', 'e2e' => 'E2E-C', 'rmtInf' => self::SCOR],
                    ['amount' => '15.00', 'cd' => 'CRDT', 'e2e' => 'E2E-C', 'rmtInf' => self::SCOR],
                ]]),
                $credit('88.50', '18', ['details' => [['amount' => '88.50', 'cd' => 'CRDT', 'e2e' => 'E2E-X']]]),
                $credit('33.00', '22'),
                $credit('33.00', '22'),
                $credit('31.00', '24', ['details' => [
                    ['amount' => '11.00', 'cd' => 'CRDT', 'e2e' => 'E2E-P', 'rmtInf' => self::QRR_SWICO],
                    ['amount' => '12.00', 'cd' => 'CRDT', 'e2e' => 'E2E-P', 'rmtInf' => self::QRR_SWICO],
                    ['amount' => '8.00', 'cd' => 'CRDT'],
                ]]),
                $credit('40.00', '25', ['details' => [
                    ['amount' => '40.00', 'cd' => 'CRDT'],
                    ['cd' => 'CRDT'],
                ]]),
            ],
        ])->toXml();
    }

    private static function statement(): CanonicalStatement
    {
        $result = CamtParser::parse(self::file());
        self::assertSame([], $result->errors);
        return $result->document->statements[0];
    }

    private static function identity(int $entry, ?int $detail = null): string
    {
        $identities = EntryIdentity::forStatement((string) B::ACCOUNT_ID, self::statement())[$entry];
        return $detail === null ? $identities['entry'] : $identities['details'][$detail];
    }

    /** @param list<array{int, int, string}> $lines [id, kwota, dzień] */
    private static function decision(int $id, string $type, int $entry, int $amountMinor, string $day, array $lines, ?string $identity = null, int $file = self::FILE): RecordedDecision
    {
        return new RecordedDecision($id, $type, [[
            'identity' => $identity ?? self::identity($entry), 'recipe' => EntryIdentity::RECIPE, 'level' => 'entry',
            'file' => $file, 'statementIndex' => 0, 'entryIndex' => $entry, 'detailIndex' => null,
            'amountMinor' => $amountMinor, 'currency' => B::CURRENCY, 'bookingDate' => '2026-03-' . $day,
        ]], array_map(static fn(array $l): array => ['id' => $l[0], 'amountMinorSnapshot' => $l[1], 'operationDateSnapshot' => '2026-03-' . $l[2]], $lines));
    }

    private static function outcome(): ReconcileOutcome
    {
        $ledger = new InMemoryLedger([
            B::line(11, 10000, '2026-03-10'),
            B::line(12, 5000, '2026-03-15', ['reconciled' => true, 'statementNumber' => '202603']),
            B::line(13, -3000, '2026-03-16'),
            B::line(14, 6000, '2026-03-05'),
            B::line(15, 9900, '2026-03-20'),
            B::line(16, 1234, '2026-03-02', ['reconciled' => true]),
            B::line(17, 4400, '2026-03-29'),
            B::line(18, 7700, '2026-02-27'),
            B::line(19, 8800, '2026-03-18', ['e2e' => ['E2E-X']]),
            B::line(20, 3300, '2026-03-22'),
            B::line(21, 3300, '2026-03-22'),
            B::line(22, 0, '2026-03-10'),
        ], 0);
        $decisions = [
            self::decision(10, PriorAssignment::TYPE_EXPLAINED, self::EXPLAINED, 700, '12', []),
            self::decision(20, PriorAssignment::TYPE_ACCEPT, self::DECIDED, -3000, '16', [[13, -3000, '16']]),
            // Linia 98 nie istnieje: decyzja nieaktualna (stale_assignment), pozycja zostaje w swojej kategorii.
            self::decision(30, PriorAssignment::TYPE_MANUAL_PAIR, self::EXPLAINED, 700, '12', [[98, 700, '12']]),
            // Ta sama pozycja co decyzja 20, inna linia: competing_assignment; pozycja zostaje parą.
            self::decision(50, PriorAssignment::TYPE_MANUAL_PAIR, self::DECIDED, -3000, '16', [[15, 9900, '20']]),
            // Pozycja spoza zakresu: decyzja nieumieszczona.
            self::decision(40, PriorAssignment::TYPE_EXPLAINED, 0, 4200, '01', [], 'identity-outside-the-scope', 41),
        ];
        return ReconcileService::run(self::account(), $ledger, [self::FILE => self::file()], [], $decisions);
    }

    /** @return array<string, mixed> */
    private static function contract(): array
    {
        return ReadContract::of(self::outcome(), [
            ['id' => 10, 'type' => 'explained', 'target' => null, 'reason' => null, 'note' => 'Fiktive Bankgebühr', 'user' => 3, 'date' => '2026-04-02 10:00:00'],
            ['id' => 20, 'type' => 'accept', 'target' => null, 'reason' => null, 'note' => null, 'user' => 4, 'date' => '2026-04-02 10:05:00'],
        ]);
    }

    /** @param array<string, mixed> $contract */
    private static function position(array $contract, string $identity): array
    {
        $found = array_values(array_filter($contract['positions'], static fn(array $p): bool => $p['bankIdentity'] === $identity));
        self::assertCount(1, $found, $identity);
        return $found[0];
    }

    /** @param array<string, mixed> $contract */
    private static function line(array $contract, int $id): array
    {
        $found = array_values(array_filter($contract['ledgerLines'], static fn(array $l): bool => $l['ledgerLineId'] === $id));
        self::assertCount(1, $found, 'line ' . $id);
        return $found[0];
    }

    public function test_h2b_1_existing_fields_keep_their_order_and_new_ones_follow(): void
    {
        $contract = self::contract();

        $this->assertSame(1, ReadContract::VERSION);
        $this->assertSame(['contractVersion', 'refusal', 'positions', 'ledgerLines', 'conflicts', 'ambiguous', 'decisions'], array_keys($contract));
        foreach ($contract['positions'] as $position) {
            $this->assertSame([...self::V1_FIELDS, ...self::H2B_FIELDS], array_keys($position));
        }
        foreach ($contract['ledgerLines'] as $line) {
            $this->assertSame(self::LINE_FIELDS, array_keys($line));
        }
        foreach ($contract['decisions'] as $decision) {
            $this->assertSame(self::DECISION_FIELDS, array_keys($decision));
        }
        $empty = ['ledgerLines' => [], 'conflicts' => [], 'ambiguous' => [], 'decisions' => []];
        $this->assertSame(['contractVersion' => 1, 'refusal' => 'no_right', 'positions' => []] + $empty, ReadContract::refused('no_right'));
        $this->assertSame(['contractVersion' => 1, 'refusal' => null, 'positions' => []] + $empty, ReadContract::withoutPositions());
        $this->assertSame(
            ['contractVersion' => 1, 'refusal' => 'not_reconcile_mode', 'positions' => []] + $empty,
            ReadContract::of(ReconcileOutcome::refused('not_reconcile_mode'))
        );
        // Historia jest opcjonalna: bez niej te same pozycje, decyzje bez daty, użytkownika i notatki.
        $withoutHistory = ReadContract::of(self::outcome());
        $this->assertSame($contract['positions'], $withoutHistory['positions']);
        $this->assertSame([null, null, null], [$withoutHistory['decisions'][0]['decidedAt'], $withoutHistory['decisions'][0]['userId'], $withoutHistory['decisions'][0]['note']]);
    }

    public function test_h2b_2_every_position_has_exactly_one_category_and_the_engine_flags(): void
    {
        $contract = self::contract();
        $category = static fn(int $entry, ?int $detail = null): array => array_intersect_key(
            self::position($contract, self::identity($entry, $detail)),
            ['category' => true, 'exclusionReason' => true, 'flags' => true]
        );

        $this->assertSame(['category' => 'pair', 'exclusionReason' => null, 'flags' => []], $category(self::PAIRED));
        $this->assertSame(['category' => 'missing', 'exclusionReason' => null, 'flags' => [ReconcileEngine::FLAG_EXPLAINED]], $category(self::EXPLAINED));
        // Konflikty decyzji (stale_assignment decyzji 30, competing_assignment decyzji 50) nie zmieniają kategorii.
        $this->assertSame(['category' => 'pair', 'exclusionReason' => null, 'flags' => []], $category(self::DECIDED));
        $this->assertSame('expanded', $category(self::BATCH)['category']);
        $this->assertSame(['pair', 'missing', 'missing'], [$category(self::BATCH, 0)['category'], $category(self::BATCH, 1)['category'], $category(self::BATCH, 2)['category']]);
        $this->assertSame(['category' => 'excluded', 'exclusionReason' => ReconcileEngine::REASON_NOT_BOOKED, 'flags' => []], $category(self::PENDING));
        $this->assertSame(['missing', 'in_entry', 'in_entry'], [$category(self::COLLAPSED)['category'], $category(self::COLLAPSED, 0)['category'], $category(self::COLLAPSED, 1)['category']]);
        $this->assertSame(['category' => 'excluded', 'exclusionReason' => ReconcileEngine::REASON_ZERO_AMOUNT, 'flags' => []], $category(self::BATCH, 3), 'a zero detail of a batch shown by its details');
        $this->assertSame(['category' => 'missing', 'exclusionReason' => null, 'flags' => [ReconcileEngine::FLAG_BATCH_DETAILS_UNUSABLE]], $category(self::UNUSABLE));
        $this->assertSame('in_entry', $category(self::UNUSABLE, 0)['category'], 'a detail without amount is no position');
        $this->assertSame('conflict', $category(self::CONFLICT)['category']);
        $this->assertSame(['ambiguous', 'ambiguous'], [$category(self::AMBIGUOUS_A)['category'], $category(self::AMBIGUOUS_B)['category']]);
        $allowed = ['pair', 'ambiguous', 'conflict', 'missing', 'excluded', 'expanded', 'in_entry'];
        foreach ($contract['positions'] as $position) {
            $this->assertContains($position['category'], $allowed, $position['bankIdentity']);
        }
    }

    public function test_h2b_3_entry_identity_source_coordinates_and_detail_hash(): void
    {
        $contract = self::contract();
        $entry = self::position($contract, self::identity(self::BATCH));
        $detail = self::position($contract, self::identity(self::BATCH, 1));
        $statement = self::statement();

        $this->assertSame([null, ['evidenceId' => self::FILE, 'statementIndex' => 0, 'entryIndex' => self::BATCH, 'detailIndex' => null], null],
            [$entry['entryIdentity'], $entry['source'], $entry['detailHash']]);
        $this->assertSame([
            self::identity(self::BATCH),
            ['evidenceId' => self::FILE, 'statementIndex' => 0, 'entryIndex' => self::BATCH, 'detailIndex' => 1],
            BankPositions::detailHash($statement->entries[self::BATCH]->details[1]),
        ], [$detail['entryIdentity'], $detail['source'], $detail['detailHash']]);
    }

    public function test_h2b_4_g3_fields_of_entries_and_details(): void
    {
        $contract = self::contract();
        $g3 = static fn(array $position): array => array_intersect_key($position, array_flip([
            'valueDate', 'reversal', 'additionalInfo', 'structuredRef', 'structuredRefType', 'invoiceRefToken', 'endToEndId',
        ]));

        $this->assertSame([
            'valueDate' => '2026-03-11', 'reversal' => false, 'additionalInfo' => 'Gutschrift Fiktiv',
            'structuredRef' => 'RF18539007547034', 'structuredRefType' => 'SCOR', 'invoiceRefToken' => null, 'endToEndId' => 'E2E-H2B-0',
        ], $g3(self::position($contract, self::identity(self::PAIRED))), 'an entry with one detail carries its references');
        $this->assertSame([
            'valueDate' => null, 'reversal' => true, 'additionalInfo' => null,
            'structuredRef' => null, 'structuredRefType' => null, 'invoiceRefToken' => null, 'endToEndId' => null,
        ], $g3(self::position($contract, self::identity(self::DECIDED))), 'reversal of the entry; no details, no references');
        $this->assertSame([
            'valueDate' => '2026-03-06', 'reversal' => true, 'additionalInfo' => 'Sammelgutschrift Fiktiv',
            'structuredRef' => '210000000003139471430009017', 'structuredRefType' => 'QRR', 'invoiceRefToken' => 'FA-0002', 'endToEndId' => 'E2E-B2',
        ], $g3(self::position($contract, self::identity(self::BATCH, 1))), 'a detail carries its own references and the facts of its entry (DH2b-c)');
        $partial = $g3(self::position($contract, self::identity(self::PARTIAL_REFS)));
        $this->assertSame([null, null, null, null], [$partial['structuredRef'], $partial['structuredRefType'], $partial['invoiceRefToken'], $partial['endToEndId']], 'a reference of only some details is no reference of the batch (DH2b-b)');
        $batch = $g3(self::position($contract, self::identity(self::BATCH)));
        $this->assertSame([null, null, null, null], [$batch['structuredRef'], $batch['structuredRefType'], $batch['invoiceRefToken'], $batch['endToEndId']], 'different references of a batch');
        $common = $g3(self::position($contract, self::identity(self::COLLAPSED)));
        $this->assertSame(['RF18539007547034', 'SCOR', 'E2E-C'], [$common['structuredRef'], $common['structuredRefType'], $common['endToEndId']], 'the reference common to every detail');
    }

    public function test_h2b_5_ledger_lines_conflicts_and_ambiguous_groups(): void
    {
        $contract = self::contract();
        $line = static fn(int $id): array => array_intersect_key(self::line($contract, $id), array_flip(['category', 'exclusionReason', 'reconciledNatively', 'bankIdentities']));

        $this->assertSame(range(11, 22), array_column($contract['ledgerLines'], 'ledgerLineId'), 'each line once, by id');
        foreach ($contract['ledgerLines'] as $record) {
            $this->assertSame([], $record['flags'], 'no line of this file carries an engine flag');
        }
        $this->assertSame(['category' => 'pair', 'reconciledNatively' => false, 'exclusionReason' => null, 'bankIdentities' => [self::identity(self::PAIRED)]], $line(11));
        $this->assertSame(['category' => 'pair', 'reconciledNatively' => true, 'exclusionReason' => null, 'bankIdentities' => [self::identity(self::NATIVE)]], $line(12));
        $this->assertSame([self::identity(self::BATCH, 0)], $line(14)['bankIdentities']);
        $this->assertSame(['category' => 'missing', 'reconciledNatively' => false, 'exclusionReason' => null, 'bankIdentities' => []], $line(15));
        $this->assertSame('reconciled_elsewhere', $line(16)['category']);
        $this->assertSame('in_transit', $line(17)['category']);
        $this->assertSame(['category' => 'excluded', 'reconciledNatively' => false, 'exclusionReason' => ReconcileEngine::REASON_BEFORE_PERIOD, 'bankIdentities' => []], $line(18));
        $this->assertSame('conflict', $line(19)['category']);
        $this->assertSame(['ambiguous', 'ambiguous'], [$line(20)['category'], $line(21)['category']]);
        $this->assertSame(['category' => 'excluded', 'reconciledNatively' => false, 'exclusionReason' => ReconcileEngine::REASON_ZERO_AMOUNT, 'bankIdentities' => []], $line(22));
        $this->assertSame([9900, '2026-03-20'], [self::line($contract, 15)['amountMinor'], self::line($contract, 15)['operationDate']]);

        $this->assertSame(self::outcome()->match->conflicts, $contract['conflicts']);
        $this->assertSame(self::outcome()->match->ambiguous, $contract['ambiguous']);
        $types = array_column($contract['conflicts'], 'type');
        $this->assertContains(ReconcileEngine::CONFLICT_ATTRIBUTE_MISMATCH, $types);
        $this->assertContains(ReconcileEngine::CONFLICT_STALE_ASSIGNMENT, $types);
        $this->assertContains(ReconcileEngine::CONFLICT_COMPETING_ASSIGNMENT, $types);
        $this->assertSame([[self::identity(self::AMBIGUOUS_A), self::identity(self::AMBIGUOUS_B)]], array_column($contract['ambiguous'], 'bankIdentities'));
    }

    public function test_h2b_6_pair_kinds_and_decisions_by_id(): void
    {
        $contract = self::contract();
        $pair = static fn(int $entry, ?int $detail = null): array => array_intersect_key(
            self::position($contract, self::identity($entry, $detail)),
            array_flip(['pairState', 'pairBasis', 'pairKind', 'decisionIds'])
        );

        $this->assertSame(['pairState' => 'proposed', 'pairBasis' => 'attributes', 'pairKind' => 'paired_proposed', 'decisionIds' => []], $pair(self::PAIRED));
        $this->assertSame(['pairState' => 'proposed', 'pairBasis' => 'attributes', 'pairKind' => 'paired_native', 'decisionIds' => []], $pair(self::NATIVE));
        $this->assertSame(['pairState' => 'confirmed', 'pairBasis' => 'attributes', 'pairKind' => 'paired_decided', 'decisionIds' => [20, 50]], $pair(self::DECIDED));
        $this->assertSame(['category' => 'missing', 'decisionIds' => [50]], array_intersect_key(self::line($contract, 15), ['category' => true, 'decisionIds' => true]), 'a competing decision does not change the category');
        $this->assertSame(['pairState' => null, 'pairBasis' => null, 'pairKind' => null, 'decisionIds' => [10, 30]], $pair(self::EXPLAINED));
        $this->assertSame([20], self::line($contract, 13)['decisionIds']);
        $this->assertSame([], self::line($contract, 11)['decisionIds']);

        $this->assertSame([10, 20, 30, 40, 50], array_column($contract['decisions'], 'decisionId'));
        [$explained, $accepted, $stale, $outside, $competing] = $contract['decisions'];
        $this->assertSame(['manual_pair', 'conflict'], [$competing['type'], $competing['state']]);
        $this->assertSame([
            'decisionId' => 10, 'type' => 'explained', 'state' => 'applied', 'bankIdentities' => [self::identity(self::EXPLAINED)],
            'ledgerLineIds' => [], 'decidedAt' => '2026-04-02 10:00:00', 'userId' => 3, 'note' => 'Fiktive Bankgebühr',
        ], $explained);
        $this->assertSame(['accept', 'applied', [self::identity(self::DECIDED)], [13], 4, null], [
            $accepted['type'], $accepted['state'], $accepted['bankIdentities'], $accepted['ledgerLineIds'], $accepted['userId'], $accepted['note'],
        ]);
        $this->assertSame(['manual_pair', 'conflict', [98]], [$stale['type'], $stale['state'], $stale['ledgerLineIds']]);
        $this->assertSame(['unplaced', ['identity-outside-the-scope'], null], [$outside['state'], $outside['bankIdentities'], $outside['decidedAt']]);
    }

    public function test_h2b_8_outcome_keeps_the_lines_out_of_to_array_and_dumps(): void
    {
        $outcome = self::outcome();

        $this->assertCount(12, $outcome->ledgerLines);
        $this->assertArrayNotHasKey('ledgerLines', $outcome->toArray());
        foreach ([print_r($outcome->positions, true), print_r($outcome, true)] as $dump) {
            $this->assertStringNotContainsString('Gutschrift Fiktiv', $dump, 'no file text in a dump');
        }
        $this->assertSame([], ReconcileOutcome::refused('not_reconcile_mode')->ledgerLines);
    }

    public function test_h2b_7_accounts_and_scopes_shape(): void
    {
        $statements = [['statementId' => 'STMT-***-03', 'dateFrom' => '2026-03-01', 'dateTo' => '2026-03-31', 'seq' => '1']];
        $result = ReadContract::accounts(null, [
            ['account' => ['id' => 7, 'ref' => 'BANK-A', 'label' => 'Fiktivbank', 'mode' => 'reconcile', 'targets' => []], 'loaded' => [
                ['evidence' => 40, 'date' => '2026-04-01 09:00:00', 'messageType' => 'camt.053', 'channel' => 'upload', 'statements' => $statements],
            ]],
            ['account' => ['id' => 8, 'ref' => 'BANK-B', 'label' => 'Zweite Fiktivbank', 'mode' => 'reconcile', 'targets' => []], 'loaded' => 'unreadable'],
        ]);

        $this->assertSame(['contractVersion' => 1, 'refusal' => null, 'accounts' => [
            ['accountId' => 7, 'ref' => 'BANK-A', 'label' => 'Fiktivbank', 'refusal' => null, 'evidence' => [
                ['evidenceId' => 40, 'loadedAt' => '2026-04-01 09:00:00', 'messageType' => 'camt.053', 'channel' => 'upload', 'statements' => $statements],
            ]],
            ['accountId' => 8, 'ref' => 'BANK-B', 'label' => 'Zweite Fiktivbank', 'refusal' => 'unreadable', 'evidence' => []],
        ]], $result, 'one unreadable account does not hide the others (DH2b-f)');
        $this->assertSame(['contractVersion' => 1, 'refusal' => 'no_right', 'accounts' => []], ReadContract::accounts('no_right', []));
    }

    public function test_h2b_9_screen_and_facade_choose_reconcile_accounts_by_one_rule(): void
    {
        $root = dirname(__DIR__, 3);
        foreach (['reconcile.php', 'core/class/Api/ReconcileReadApi.php'] as $file) {
            $source = PhpSource::withoutComments((string) file_get_contents($root . '/' . $file));
            $this->assertSame(1, substr_count($source, '->inMode(AccountModePolicy::MODE_RECONCILE)'), $file);
            $this->assertSame(0, preg_match('/->accounts\(\)/', $source), $file . ': no second filter over all accounts');
        }
    }
}
