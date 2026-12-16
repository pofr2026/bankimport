<?php

namespace BankImport\Tests\Unit\Reconcile;

use BankImport\Reconcile\ReconcileEngine;
use BankImport\Tests\Support\MatchInputBuilder as B;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Silnik parowania, reguły podstawowe (docs/specs/tryb-uzgadniaj.md §7.2, §7.3, §8):
 * kryteria UZG-30 do UZG-33, UZG-38, UZG-39, UZG-50. Dane fikcyjne.
 */
class ReconcileEngineMatchingTest extends TestCase
{
    public function test_entry_and_line_with_equal_attributes_become_a_proposed_pair(): void
    {
        $statement = B::statement([['amount' => 12000, 'date' => '2026-01-15']]);

        $result = ReconcileEngine::match(B::input([$statement], [B::line(41, 12000, '2026-01-14')]));

        $this->assertSame(
            [['bankIdentity' => B::identity($statement, 0), 'level' => 'entry', 'ledgerLineId' => 41, 'basis' => 'attributes',
                'state' => 'proposed', 'strongIdType' => null, 'decisionId' => null]],
            $result->pairs
        );
        foreach (['ambiguous', 'conflicts', 'missingInLedger', 'missingInStatement', 'inTransit', 'reconciledElsewhere', 'excluded', 'batches'] as $list) {
            $this->assertSame([], $result->$list, $list);
        }
        $this->assertNull($result->bridge);
    }

    /** @return array<string, array{array<string, mixed>, array<string, mixed>, int}> */
    public static function violations(): array
    {
        return [
            'R1 inny podmiot'   => [[], ['entity' => 2], 12000],
            'R2 inny rachunek'  => [[], ['accountId' => 8], 12000],
            'R3 inna waluta linii' => [[], ['currency' => 'EUR'], 12000],
            'R3 inna waluta wpisu' => [['currency' => 'EUR'], [], 12000],
            'R4 inny znak'      => [[], [], -12000],
            'R5 kwota o jednostkę większa' => [[], [], 12001],
            'R5 kwota o jednostkę mniejsza' => [[], [], 11999],
            'R6 data poza oknem' => [['date' => '2026-01-25'], [], 12000],
            'R7 status inny niż BOOK' => [['status' => 'PDNG'], [], 12000],
        ];
    }

    /**
     * @param array<string, mixed> $entry
     * @param array<string, mixed> $line
     */
    #[DataProvider('violations')]
    public function test_uzg30_breaking_one_condition_with_the_others_met_gives_no_pair(array $entry, array $line, int $lineAmount): void
    {
        $statement = B::statement([$entry + ['amount' => 12000, 'date' => '2026-01-15']]);

        $result = ReconcileEngine::match(B::input([$statement], [B::line(41, $lineAmount, '2026-01-15', $line)]));

        $this->assertSame([], $result->pairs);
        $this->assertSame([], $result->ambiguous);
    }

    public function test_uzg30_zero_amount_never_forms_a_pair(): void
    {
        $statement = B::statement([['amount' => 0, 'date' => '2026-01-15']]);

        $result = ReconcileEngine::match(B::input([$statement], [B::line(41, 0, '2026-01-15')]));

        $this->assertSame([], $result->pairs);
        $this->assertSame(
            [
                ['bankIdentity' => B::identity($statement, 0), 'level' => 'entry', 'ledgerLineId' => null, 'reason' => 'zero_amount'],
                ['bankIdentity' => null, 'level' => null, 'ledgerLineId' => 41, 'reason' => 'zero_amount'],
            ],
            $result->excluded
        );
    }

    /** @return array<string, array{string, bool}> */
    public static function windowEdges(): array
    {
        return [
            'dzień przed dolną granicą' => ['2026-01-11', false],
            'dolna granica (księgowanie − daysBefore)' => ['2026-01-12', true],
            'data księgowania' => ['2026-01-15', true],
            'górna granica (księgowanie + daysAfter)' => ['2026-01-17', true],
            'dzień za górną granicą' => ['2026-01-18', false],
        ];
    }

    #[DataProvider('windowEdges')]
    public function test_uzg31_line_on_window_edge_pairs_and_one_day_further_does_not(string $lineDate, bool $pairs): void
    {
        $statement = B::statement([['amount' => 12000, 'date' => '2026-01-15']]);
        $input = B::input([$statement], [B::line(41, 12000, $lineDate)], ['daysBefore' => 3, 'daysAfter' => 2]);

        $this->assertCount($pairs ? 1 : 0, ReconcileEngine::match($input)->pairs);
    }

    public function test_uzg31_window_comes_from_match_rules_and_crosses_month_boundary(): void
    {
        $statement = B::statement([['amount' => 12000, 'date' => '2026-01-02']]);
        $line = B::line(41, 12000, '2025-12-29');

        $this->assertCount(0, ReconcileEngine::match(B::input([$statement], [$line], ['daysBefore' => 3]))->pairs);
        $this->assertCount(1, ReconcileEngine::match(B::input([$statement], [$line], ['daysBefore' => 4]))->pairs);
        $this->assertCount(0, ReconcileEngine::match(B::input([$statement], [$line], ['daysBefore' => 0, 'daysAfter' => 30]))->pairs);
    }

    public function test_uzg32_two_lines_for_one_entry_are_ambiguous_whatever_the_input_order(): void
    {
        $statement = B::statement([['amount' => 7500, 'date' => '2026-01-14']]);
        $first = B::line(51, 7500, '2026-01-14');
        $second = B::line(52, 7500, '2026-01-13');

        $forward = ReconcileEngine::match(B::input([$statement], [$first, $second]));
        $backward = ReconcileEngine::match(B::input([$statement], [$second, $first]));

        $this->assertSame([], $forward->pairs);
        $this->assertSame([['bankIdentities' => [B::identity($statement, 0)], 'ledgerLineIds' => [51, 52]]], $forward->ambiguous);
        $this->assertSame([], $forward->missingInLedger);
        $this->assertSame([], $forward->missingInStatement);
        $this->assertSame($forward->toArray(), $backward->toArray());
    }

    public function test_uzg33_two_entries_for_one_line_are_ambiguous(): void
    {
        // Dwa identyczne wpływy tego samego dnia i jedna linia w Dolibarrze.
        $statement = B::statement([['amount' => 7500, 'date' => '2026-01-14', 'ref' => 'B-6'], ['amount' => 7500, 'date' => '2026-01-14', 'ref' => 'B-7']]);

        $result = ReconcileEngine::match(B::input([$statement], [B::line(51, 7500, '2026-01-14')]));

        $this->assertSame([], $result->pairs);
        $this->assertSame(
            [['bankIdentities' => [B::identity($statement, 0), B::identity($statement, 1)], 'ledgerLineIds' => [51]]],
            $result->ambiguous
        );
    }

    public function test_uzg33_two_identical_entries_and_two_lines_stay_one_ambiguous_group(): void
    {
        $statement = B::statement([['amount' => 7500, 'date' => '2026-01-14'], ['amount' => 7500, 'date' => '2026-01-14'], ['amount' => 300, 'date' => '2026-01-14']]);
        $lines = [B::line(51, 7500, '2026-01-14'), B::line(52, 7500, '2026-01-14'), B::line(53, 300, '2026-01-14')];

        $result = ReconcileEngine::match(B::input([$statement], $lines));

        // Nikt nie jest wybierany „pierwszy z brzegu”; niezależna para obok grupy powstaje normalnie.
        $this->assertSame([53], array_column($result->pairs, 'ledgerLineId'));
        $this->assertSame([[51, 52]], array_column($result->ambiguous, 'ledgerLineIds'));
        $this->assertCount(2, $result->ambiguous[0]['bankIdentities']);
    }

    public function test_uzg38_entries_not_booked_in_another_currency_or_zero_are_excluded_with_reason(): void
    {
        $statement = B::statement([
            ['amount' => 100, 'status' => 'PDNG'],
            ['amount' => 200, 'currency' => 'EUR'],
            ['amount' => 0],
            ['amount' => 0, 'status' => 'INFO', 'currency' => 'EUR'],
            ['amount' => 300],
        ]);

        $result = ReconcileEngine::match(B::input([$statement], []));

        $this->assertSame(
            ['not_booked', 'currency_mismatch', 'zero_amount', 'not_booked'],
            array_column($result->excluded, 'reason')
        );
        $this->assertSame(
            [B::identity($statement, 0), B::identity($statement, 1), B::identity($statement, 2), B::identity($statement, 3)],
            array_column($result->excluded, 'bankIdentity')
        );
        $this->assertSame([B::identity($statement, 4)], array_column($result->missingInLedger, 'bankIdentity'));
    }

    public function test_uzg38_lines_of_another_entity_account_or_currency_are_excluded_with_reason(): void
    {
        $lines = [
            B::line(3, 100, '2026-01-15', ['currency' => 'EUR']),
            B::line(1, 100, '2026-01-15', ['entity' => 2]),
            B::line(2, 100, '2026-01-15', ['accountId' => 8]),
        ];

        $result = ReconcileEngine::match(B::input([B::statement([])], $lines));

        $this->assertSame(
            [
                ['bankIdentity' => null, 'level' => null, 'ledgerLineId' => 1, 'reason' => 'entity_mismatch'],
                ['bankIdentity' => null, 'level' => null, 'ledgerLineId' => 2, 'reason' => 'account_mismatch'],
                ['bankIdentity' => null, 'level' => null, 'ledgerLineId' => 3, 'reason' => 'currency_mismatch'],
            ],
            $result->excluded
        );
        $this->assertSame([], $result->missingInStatement);
    }

    public function test_uzg50_unmatched_entry_and_unmatched_line_land_on_their_own_lists(): void
    {
        $statement = B::statement([['amount' => -500, 'date' => '2026-01-07', 'ref' => 'B-2'], ['amount' => 12000, 'date' => '2026-01-15']]);
        $lines = [B::line(41, 12000, '2026-01-15'), B::line(42, -25000, '2026-01-08')];

        $result = ReconcileEngine::match(B::input([$statement], $lines));

        $this->assertSame([41], array_column($result->pairs, 'ledgerLineId'));
        $this->assertSame(
            [['bankIdentity' => B::identity($statement, 0), 'level' => 'entry', 'entryIdentity' => null, 'amountMinor' => -500, 'flags' => []]],
            $result->missingInLedger
        );
        $this->assertSame([['ledgerLineId' => 42, 'amountMinor' => -25000, 'flags' => []]], $result->missingInStatement);
    }

    public function test_uzg39_shuffled_statements_entries_and_lines_give_identical_result(): void
    {
        $january = B::statement([
            ['amount' => 12000, 'date' => '2026-01-05', 'ref' => 'B-1'], ['amount' => -500, 'date' => '2026-01-07'],
            ['amount' => 7500, 'date' => '2026-01-14'], ['amount' => 7500, 'date' => '2026-01-14'],
        ], ['id' => 'S-1']);
        $february = B::statement([['amount' => 900, 'date' => '2026-02-03'], ['amount' => -500, 'date' => '2026-02-07']],
            ['id' => 'S-2', 'seq' => '2', 'from' => '2026-02-01', 'to' => '2026-02-28']);
        $lines = [B::line(1, 12000, '2026-01-05'), B::line(2, 7500, '2026-01-14'), B::line(3, 7500, '2026-01-15'),
            B::line(4, 900, '2026-02-03'), B::line(5, -500, '2026-02-06'), B::line(6, 4200, '2026-01-20')];
        $options = ['periodTo' => '2026-02-28'];

        $reference = ReconcileEngine::match(B::input([$january, $february], $lines, $options))->toArray();
        $reversed = ReconcileEngine::match(B::input([$february, $january], array_reverse($lines), $options))->toArray();

        $this->assertSame($reference, $reversed);
        $this->assertSame(json_encode($reference), json_encode($reversed));
        $this->assertSame([1, 4, 5], array_column($reference['pairs'], 'ledgerLineId'));
        $this->assertSame($reference, ReconcileEngine::match(B::input([$january, $february], $lines, $options))->toArray());
    }

    public function test_uzg39_engine_source_reads_no_clock_randomness_or_globals(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 3) . '/core/class/Reconcile/ReconcileEngine.php');

        $this->assertDoesNotMatchRegularExpression(
            '/\b(time|microtime|date|gmdate|strtotime|rand|mt_rand|random_int|shuffle|uniqid|getenv)\s*\(|\$GLOBALS|\bglobal\s+\$|new\s+\\\\?DateTime/',
            $source
        );
    }

    public function test_g2_1_engine_handles_a_large_statement_without_quadratic_identity_cost(): void
    {
        $entries = [];
        $lines = [];
        for ($i = 0; $i < 12000; $i++) {
            $entries[] = ['amount' => 100 + $i, 'date' => '2026-01-14'] + ($i % 2 === 0 ? ['ref' => 'B-' . $i] : []);
            $lines[] = B::line($i + 1, 100 + $i, '2026-01-14');
        }

        $start = hrtime(true);
        $result = ReconcileEngine::match(B::input([B::statement($entries)], $lines));
        $seconds = (hrtime(true) - $start) / 1e9;

        $this->assertCount(12000, $result->pairs);
        $this->assertLessThan(5.0, $seconds);
    }

    public function test_same_entry_in_overlapping_exports_is_one_bank_position(): void
    {
        $january = B::statement([['amount' => 12000, 'date' => '2026-01-30', 'ref' => 'B-1']], ['id' => 'S-1']);
        $overlap = B::statement([['amount' => 12000, 'date' => '2026-01-30', 'ref' => 'B-1']], ['id' => 'S-2', 'seq' => '2', 'from' => '2026-01-25', 'to' => '2026-02-05']);

        $result = ReconcileEngine::match(B::input([$january, $overlap], [B::line(41, 12000, '2026-01-30')], ['periodTo' => '2026-02-05']));

        $this->assertCount(1, $result->pairs);
        $this->assertSame([], $result->ambiguous);
        $this->assertSame([], $result->missingInLedger);
    }

    public function test_same_identity_with_different_attributes_is_a_conflict_not_a_silent_merge(): void
    {
        $january = B::statement([['amount' => 12000, 'date' => '2026-01-30', 'ref' => 'B-1']], ['id' => 'S-1']);
        $overlap = B::statement([['amount' => 12100, 'date' => '2026-01-30', 'ref' => 'B-1']], ['id' => 'S-2', 'seq' => '2', 'from' => '2026-01-25', 'to' => '2026-02-05']);

        $result = ReconcileEngine::match(B::input([$january, $overlap], [B::line(41, 12000, '2026-01-30')], ['periodTo' => '2026-02-05']));

        $this->assertSame([], $result->pairs);
        $this->assertSame(['identity_attribute_mismatch'], array_column($result->conflicts, 'type'));
        $this->assertSame([41], array_column($result->missingInStatement, 'ledgerLineId'));
    }
}
