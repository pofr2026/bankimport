<?php

namespace BankImport\Tests\Unit\Reconcile;

use BankImport\Reconcile\EntryIdentity;
use BankImport\Reconcile\LedgerAccount;
use BankImport\Reconcile\LedgerLine;
use BankImport\Reconcile\NativeConfirmation;
use BankImport\Reconcile\PriorAssignment;
use BankImport\Reconcile\ReconcileEngine;
use BankImport\Reconcile\ReconcileOutcome;
use BankImport\Reconcile\ReconcileService;
use BankImport\Reconcile\RecordedDecision;
use BankImport\Tests\Support\CamtFixtureBuilder;
use BankImport\Tests\Support\InMemoryLedger;
use BankImport\Tests\Support\MatchInputBuilder as B;
use PHPUnit\Framework\TestCase;

/**
 * Przyrost 2F (docs/specs/tryb-uzgadniaj.md §10, §32): proponowany numer wyciągu, stan „potwierdzone
 * natywnie” z odczytu i parametry odsyłacza do natywnej listy uzgodnienia. Czysta logika: wynik
 * przeliczenia, linie i ustawienia na wejściu. Wszystkie kwoty i numery fikcyjne.
 */
final class NativeConfirmationTest extends TestCase
{
    private const FILE = 7;

    /** Linie fikcyjnego miesiąca: dwie pary (druga linia po końcu okresu) i jedna linia bez pary. */
    private const L1 = 11;
    private const L2 = 12;
    private const L3 = 13;

    private static function account(): LedgerAccount
    {
        return new LedgerAccount(B::ENTITY, B::ACCOUNT_ID, B::CURRENCY, CamtFixtureBuilder::IBAN, null);
    }

    /** @param list<array<string, mixed>> $extra further statements of the same file */
    private static function file(array $extra = []): string
    {
        $builder = (new CamtFixtureBuilder())->statement([
            'id' => 'STMT-2026-01', 'seq' => '1', 'from' => '2026-01-01', 'to' => '2026-01-31', 'entries' => [
                ['amount' => '120.00', 'cd' => 'CRDT', 'bookingDate' => '2026-01-10', 'ref' => 'B-1'],
                ['amount' => '75.00', 'cd' => 'CRDT', 'bookingDate' => '2026-01-30', 'ref' => 'B-2'],
            ],
        ]);
        foreach ($extra as $statement) {
            $builder->statement($statement);
        }
        return $builder->toXml();
    }

    /** @return array<int, LedgerLine> */
    private static function lines(array $reconciled = []): array
    {
        $line = static fn(int $id, int $minor, string $date): LedgerLine => new LedgerLine(
            $id, B::ENTITY, B::ACCOUNT_ID, B::CURRENCY, $minor, $date,
            isset($reconciled[$id]), $reconciled[$id] ?? null
        );
        return [
            self::L1 => $line(self::L1, 12000, '2026-01-09'),
            self::L2 => $line(self::L2, 7500, '2026-02-03'),
            self::L3 => $line(self::L3, 1000, '2026-01-20'),
        ];
    }

    /**
     * The run with every proposed pair accepted (decisions built from the first run, as the register does).
     *
     * @param array<int, string> $reconciled line id → num_releve of lines with rappro = 1
     */
    private static function accepted(array $reconciled = [], string $file = ''): ReconcileOutcome
    {
        $file = $file === '' ? self::file() : $file;
        $ledger = new InMemoryLedger(array_values(self::lines($reconciled)));
        $first = ReconcileService::run(self::account(), $ledger, [self::FILE => $file], []);
        self::assertSame(ReconcileOutcome::STATUS_COMPUTED, $first->status, (string) $first->refusal);
        $decisions = [];
        foreach ($first->match->pairs as $i => $pair) {
            $item = $first->positions->find($pair['bankIdentity']) + ['recipe' => EntryIdentity::RECIPE];
            $line = self::lines()[$pair['ledgerLineId']];
            $decisions[] = new RecordedDecision($i + 1, PriorAssignment::TYPE_ACCEPT, [$item], [
                ['id' => $line->id, 'amountMinorSnapshot' => $line->amountMinor, 'operationDateSnapshot' => $line->operationDate],
            ]);
        }
        $outcome = ReconcileService::run(self::account(), $ledger, [self::FILE => $file], [], $decisions);
        self::assertSame(ReconcileOutcome::STATUS_COMPUTED, $outcome->status, (string) $outcome->refusal);
        return $outcome;
    }

    /** 2F-1: default RRRRMM of the period end; the format of the module setting. */
    public function test_2f1_proposed_number_is_year_and_month_of_the_period_end(): void
    {
        $this->assertSame(['202601', null], NativeConfirmation::proposeNumber('2026-01-31', []));
        $this->assertSame(['202601', null], NativeConfirmation::proposeNumber('2026-01-31', [NativeConfirmation::SETTING_FORMAT => '']));
        $this->assertSame(['20260131', null], NativeConfirmation::proposeNumber('2026-01-31', [NativeConfirmation::SETTING_FORMAT => '{yyyy}{mm}{dd}']));
        $this->assertSame(['2601', null], NativeConfirmation::proposeNumber('2026-01-31', [NativeConfirmation::SETTING_FORMAT => '{yy}{mm}']));
        $this->assertSame(['KA-2026/01', null], NativeConfirmation::proposeNumber('2026-01-31', [
            NativeConfirmation::SETTING_FORMAT => 'KA-{yyyy}/{mm}', NativeConfirmation::SETTING_FREE_NUMBER => '1',
        ]));
    }

    /** 2F-1: without free numbers the core field takes an integer only (pattern [0-9]+, GETPOSTINT). */
    public function test_2f1_without_free_numbers_only_an_integer_is_proposed(): void
    {
        foreach (['KA-{yyyy}{mm}', '{mm}{yyyy}', ' {yyyy}{mm}'] as $format) {
            $this->assertSame([null, NativeConfirmation::NUMBER_NOT_INTEGER], NativeConfirmation::proposeNumber('2026-01-31', [NativeConfirmation::SETTING_FORMAT => $format]), $format);
        }
        $this->assertSame(['012026', null], NativeConfirmation::proposeNumber('2026-01-31', [
            NativeConfirmation::SETTING_FORMAT => '{mm}{yyyy}', NativeConfirmation::SETTING_FREE_NUMBER => '1',
        ]));
        $this->assertSame([null, NativeConfirmation::NUMBER_NOT_INTEGER], NativeConfirmation::proposeNumber('2026-01-31', [
            NativeConfirmation::SETTING_FORMAT => 'KA-{yyyy}', NativeConfirmation::SETTING_FREE_NUMBER => '0',
        ]), 'setting 0 is off, as getDolGlobalInt reads it');
        $this->assertSame([null, NativeConfirmation::NUMBER_NOT_INTEGER], NativeConfirmation::proposeNumber('2026-01-31', [
            NativeConfirmation::SETTING_FORMAT => '99999999999999{yyyy}{mm}',
        ]), 'beyond PHP_INT_MAX GETPOSTINT would change the number');
    }

    /** 2F-1: longer than the core column: no proposal. */
    public function test_2f1_number_longer_than_the_column_is_not_proposed(): void
    {
        $format = str_repeat('K', NativeConfirmation::MAX_NUMBER_LENGTH - 6) . '{yyyy}{mm}';
        $free = [NativeConfirmation::SETTING_FREE_NUMBER => '1'];
        $this->assertSame([str_repeat('K', NativeConfirmation::MAX_NUMBER_LENGTH - 6) . '202601', null], NativeConfirmation::proposeNumber('2026-01-31', [NativeConfirmation::SETTING_FORMAT => $format] + $free));
        $this->assertSame([null, NativeConfirmation::NUMBER_TOO_LONG], NativeConfirmation::proposeNumber('2026-01-31', [NativeConfirmation::SETTING_FORMAT => 'K' . $format] + $free));
    }

    /** 2F-1, UZG-67: BANK_STATEMENT_REGEX_RULE checked as the core checks it ('/' . rule . '/'). */
    public function test_2f1_uzg67_proposal_follows_the_statement_rule_or_is_withheld(): void
    {
        $rule = static fn(string $r): array => [NativeConfirmation::SETTING_NUMBER_RULE => $r];
        $this->assertSame(['202601', null], NativeConfirmation::proposeNumber('2026-01-31', $rule('^[0-9]{6}$')));
        $this->assertSame([null, NativeConfirmation::NUMBER_RULE_MISMATCH], NativeConfirmation::proposeNumber('2026-01-31', $rule('^[0-9]{8}$')));
        $this->assertSame([null, NativeConfirmation::NUMBER_RULE_INVALID], NativeConfirmation::proposeNumber('2026-01-31', $rule('^[0-9')));
        $this->assertSame([null, NativeConfirmation::NUMBER_RULE_INVALID], NativeConfirmation::proposeNumber('2026-01-31', $rule('x/e')), 'a slash ends the pattern in the core check');
    }

    /** 2F-1: an empty format result is no proposal. */
    public function test_2f1_format_without_a_value_is_not_proposed(): void
    {
        $this->assertSame([null, NativeConfirmation::NUMBER_EMPTY], NativeConfirmation::proposeNumber('2026-01-31', [NativeConfirmation::SETTING_FORMAT => ' ', NativeConfirmation::SETTING_FREE_NUMBER => '1']));
    }

    /** 2F-2, 2F-3: accepted pairs give the lines to tick and the window of the link. */
    public function test_2f3_state_names_accepted_lines_pending_ones_and_the_window(): void
    {
        $state = NativeConfirmation::state(self::accepted(), self::lines(), []);

        $this->assertSame([self::L1, self::L2], $state['accepted']);
        $this->assertSame([], $state['confirmed']);
        $this->assertSame([self::L1, self::L2], $state['pending']);
        $this->assertSame('202601', $state['number']);
        $this->assertNull($state['numberRefusal']);
        $this->assertNull($state['linkRefusal']);
        $this->assertSame(['2026-01-01', '2026-02-03'], $state['window'], 'the period, widened to the latest line to tick');
    }

    /** 2F-3: query of the native list; every row on one page, the pending lines ticked; nothing that writes. */
    public function test_2f3_link_ticks_the_pending_lines_on_one_page(): void
    {
        $state = NativeConfirmation::state(self::accepted(), self::lines(), []);
        $rows = array_values(self::lines());
        $link = NativeConfirmation::link(B::ACCOUNT_ID, $state, $rows);

        $this->assertTrue($link['ticked']);
        $this->assertSame([
            'action' => 'reconcile', 'id' => B::ACCOUNT_ID, 'search_account' => B::ACCOUNT_ID, 'search_conciliated' => 0,
            'search_start_dtday' => 1, 'search_start_dtmonth' => 1, 'search_start_dtyear' => 2026,
            'search_end_dtday' => 3, 'search_end_dtmonth' => 2, 'search_end_dtyear' => 2026,
            'num_releve' => '202601', 'limit' => 3, 'rowid' => [self::L1, self::L2],
        ], $link['query']);
        $this->assertArrayNotHasKey('confirm_reconcile', $link['query']);
        $this->assertArrayNotHasKey('token', $link['query']);
    }

    /** 2F-3: rows already reconciled are not on the native list (search_conciliated=0), so not counted. */
    public function test_2f3_limit_counts_only_rows_the_native_list_shows(): void
    {
        $state = NativeConfirmation::state(self::accepted(), self::lines(), []);
        $rows = array_values(self::lines([self::L3 => '202512']));
        $this->assertSame(2, NativeConfirmation::link(B::ACCOUNT_ID, $state, $rows)['query']['limit']);
    }

    /** 2F-3, §10 pkt 3: above LINK_ROW_LIMIT rows only the filters; the screen lists the lines to tick. */
    public function test_2f3_above_the_row_limit_the_link_carries_filters_only(): void
    {
        $state = NativeConfirmation::state(self::accepted(), self::lines(), []);
        $rows = array_values(self::lines());
        for ($i = 0; count($rows) <= NativeConfirmation::MAX_TICKED_ROWS; $i++) {
            $rows[] = new LedgerLine(1000 + $i, B::ENTITY, B::ACCOUNT_ID, B::CURRENCY, 100, '2026-01-15');
        }
        $link = NativeConfirmation::link(B::ACCOUNT_ID, $state, $rows);

        $this->assertFalse($link['ticked']);
        $this->assertArrayNotHasKey('rowid', $link['query']);
        $this->assertArrayNotHasKey('limit', $link['query']);
        $this->assertSame('reconcile', $link['query']['action']);
        $this->assertSame(0, $link['query']['search_conciliated']);
    }

    /** 2F-3: without a proposed number the field stays for the user to fill. */
    public function test_2f3_without_a_proposal_the_link_has_no_number(): void
    {
        $state = NativeConfirmation::state(self::accepted(), self::lines(), [NativeConfirmation::SETTING_NUMBER_RULE => '^X']);
        $this->assertSame(NativeConfirmation::NUMBER_RULE_MISMATCH, $state['numberRefusal']);
        $this->assertNull($state['linkRefusal'], 'a missing proposal does not withhold the link');
        $this->assertArrayNotHasKey('num_releve', NativeConfirmation::link(B::ACCOUNT_ID, $state, array_values(self::lines()))['query']);
    }

    /** 2F-5, UZG-66: confirmed natively = accepted lines with rappro = 1; another number is a warning. */
    public function test_2f5_natively_confirmed_lines_are_read_and_another_number_is_flagged(): void
    {
        $lines = self::lines([self::L1 => '202601', self::L2 => '202602']);
        $state = NativeConfirmation::state(self::accepted([self::L1 => '202601', self::L2 => '202602']), $lines, []);

        $this->assertSame([self::L1, self::L2], $state['accepted']);
        $this->assertSame([self::L1, self::L2], $state['confirmed']);
        $this->assertSame([self::L2 => '202602'], $state['otherNumber']);
        $this->assertSame([], $state['pending']);
        $this->assertSame(NativeConfirmation::LINK_NOTHING_PENDING, $state['linkRefusal']);
        $this->assertNull($state['window']);
    }

    /** 2F-5: a statement number saved without rappro ("save statement only") is not a confirmation. */
    public function test_2f5_number_without_the_reconciled_flag_is_not_confirmed(): void
    {
        $lines = self::lines();
        $lines[self::L1] = new LedgerLine(self::L1, B::ENTITY, B::ACCOUNT_ID, B::CURRENCY, 12000, '2026-01-09', false, '202601');
        $state = NativeConfirmation::state(self::accepted(), $lines, []);
        $this->assertSame([], $state['confirmed']);
        $this->assertSame([self::L1, self::L2], $state['pending']);
    }

    /** 2F-2: proposed pairs are not accepted lines; without any, nothing to confirm. */
    public function test_2f2_proposed_pairs_are_not_offered(): void
    {
        $outcome = ReconcileService::run(self::account(), new InMemoryLedger(array_values(self::lines())), [self::FILE => self::file()], []);
        $this->assertSame([ReconcileEngine::STATE_PROPOSED], array_values(array_unique(array_column($outcome->match->pairs, 'state'))));
        $state = NativeConfirmation::state($outcome, self::lines(), []);
        $this->assertSame([], $state['accepted']);
        $this->assertSame(NativeConfirmation::LINK_NOTHING_PENDING, $state['linkRefusal']);
    }

    /** 2F-2, §10 pkt 5: an ambiguous group withholds the link. */
    public function test_2f2_ambiguous_group_withholds_the_link(): void
    {
        $file = self::file([[
            'id' => 'STMT-2026-01-B', 'seq' => '2', 'from' => '2026-01-01', 'to' => '2026-01-31', 'entries' => [
                ['amount' => '10.00', 'cd' => 'CRDT', 'bookingDate' => '2026-01-20'],
            ],
        ]]);
        $lines = self::lines();
        $lines[14] = new LedgerLine(14, B::ENTITY, B::ACCOUNT_ID, B::CURRENCY, 1000, '2026-01-21');
        $ledger = new InMemoryLedger(array_values($lines));
        $outcome = ReconcileService::run(self::account(), $ledger, [self::FILE => $file], []);
        $this->assertNotSame([], $outcome->match->ambiguous);

        $state = NativeConfirmation::state($outcome, $lines, []);
        $this->assertSame(NativeConfirmation::LINK_AMBIGUOUS, $state['linkRefusal']);
        $this->assertNull($state['window']);
    }

    /** 2F-2: a statement with a blocking check withholds the link (its entries are not in the run). */
    public function test_2f2_blocking_check_withholds_the_link(): void
    {
        $file = self::file([[
            'id' => 'STMT-2026-01-C', 'seq' => '2', 'from' => '2026-01-01', 'to' => '2026-01-31', 'closing' => '1.00', 'entries' => [
                ['amount' => '10.00', 'cd' => 'CRDT', 'bookingDate' => '2026-01-20'],
            ],
        ]]);
        $state = NativeConfirmation::state(self::accepted([], $file), self::lines(), []);
        $this->assertSame([self::L1, self::L2], $state['accepted']);
        $this->assertSame(NativeConfirmation::LINK_BLOCKING_CHECK, $state['linkRefusal']);
    }

    /** 2F-2: a file the parser refused withholds the link (the run misses its statements). */
    public function test_2f2_file_error_withholds_the_link(): void
    {
        $ledger = new InMemoryLedger(array_values(self::lines()));
        $outcome = ReconcileService::run(self::account(), $ledger, [self::FILE => self::file(), self::FILE + 1 => '<not-camt/>'], []);
        $this->assertSame(ReconcileOutcome::STATUS_COMPUTED, $outcome->status);
        $this->assertSame(NativeConfirmation::LINK_FILE_ERROR, NativeConfirmation::state($outcome, self::lines(), [])['linkRefusal']);
    }

    /** 2F-2: an open conflict withholds the link. */
    public function test_2f2_conflict_withholds_the_link(): void
    {
        // The decision binds L1 to the first entry with an amount snapshot the line no longer has: stale_assignment.
        $first = ReconcileService::run(self::account(), new InMemoryLedger(array_values(self::lines())), [self::FILE => self::file()], []);
        $pair = $first->match->pairs[0];
        $decision = new RecordedDecision(1, PriorAssignment::TYPE_ACCEPT, [$first->positions->find($pair['bankIdentity']) + ['recipe' => EntryIdentity::RECIPE]], [
            ['id' => $pair['ledgerLineId'], 'amountMinorSnapshot' => 1, 'operationDateSnapshot' => '2026-01-09'],
        ]);
        $outcome = ReconcileService::run(self::account(), new InMemoryLedger(array_values(self::lines())), [self::FILE => self::file()], [], [$decision]);
        $this->assertNotSame([], $outcome->match->conflicts);
        $this->assertSame(NativeConfirmation::LINK_CONFLICTS, NativeConfirmation::state($outcome, self::lines(), [])['linkRefusal']);
    }

    /** A refused run has no state to offer. */
    public function test_refused_run_offers_nothing(): void
    {
        $state = NativeConfirmation::state(ReconcileOutcome::refused('not_reconcile_mode'), [], []);
        $this->assertSame([], $state['accepted']);
        $this->assertNull($state['number']);
        $this->assertSame(NativeConfirmation::LINK_NOT_COMPUTED, $state['linkRefusal']);
    }

    /** G2F-3: with free numbers, a number the core's input filter (GETPOST 'alpha') would change is not proposed. */
    public function test_g2f3_number_the_core_filter_would_change_is_not_proposed(): void
    {
        $free = [NativeConfirmation::SETTING_FREE_NUMBER => '1'];
        foreach (['KA {yyyy} ', '<b>{yyyy}</b>', 'KA"{yyyy}', 'KA&#47;{yyyy}', '../{yyyy}', 'KA\\1{yyyy}'] as $format) {
            $this->assertSame([null, NativeConfirmation::NUMBER_ALTERED], NativeConfirmation::proposeNumber('2026-01-31', [NativeConfirmation::SETTING_FORMAT => $format] + $free), $format);
        }
        $this->assertSame(['KA 2026/01', null], NativeConfirmation::proposeNumber('2026-01-31', [NativeConfirmation::SETTING_FORMAT => 'KA {yyyy}/{mm}'] + $free));
    }

    /** G2F-2: a line reconciled without any number is confirmed, without the warning about another number. */
    public function test_g2f2_reconciled_line_without_a_number_is_not_flagged(): void
    {
        $lines = self::lines();
        $lines[self::L1] = new LedgerLine(self::L1, B::ENTITY, B::ACCOUNT_ID, B::CURRENCY, 12000, '2026-01-09', true, null);
        $state = NativeConfirmation::state(self::accepted(), $lines, []);
        $this->assertSame([self::L1], $state['confirmed']);
        $this->assertSame([], $state['otherNumber']);
    }

    /** G2F-9: lines of a manual group (one bank item, several lines) are all accepted lines to tick. */
    public function test_g2f9_manual_group_lines_are_accepted(): void
    {
        $lines = self::lines();
        $lines[self::L1] = new LedgerLine(self::L1, B::ENTITY, B::ACCOUNT_ID, B::CURRENCY, 8000, '2026-01-09');
        $lines[15] = new LedgerLine(15, B::ENTITY, B::ACCOUNT_ID, B::CURRENCY, 4000, '2026-01-11');
        $ledger = new InMemoryLedger(array_values($lines));
        $first = ReconcileService::run(self::account(), $ledger, [self::FILE => self::file()], []);
        $entry = array_values(array_filter($first->match->missingInLedger, static fn(array $i): bool => $i['amountMinor'] === 12000))[0]['bankIdentity'];
        $decision = new RecordedDecision(1, PriorAssignment::TYPE_MANUAL_GROUP, [$first->positions->find($entry) + ['recipe' => EntryIdentity::RECIPE]], [
            ['id' => self::L1, 'amountMinorSnapshot' => 8000, 'operationDateSnapshot' => '2026-01-09'],
            ['id' => 15, 'amountMinorSnapshot' => 4000, 'operationDateSnapshot' => '2026-01-11'],
        ]);
        $outcome = ReconcileService::run(self::account(), $ledger, [self::FILE => self::file()], [], [$decision]);
        $state = NativeConfirmation::state($outcome, $lines, []);
        $this->assertSame([self::L1, 15], $state['accepted']);
        $this->assertSame([self::L1, 15], $state['pending']);
    }
}
