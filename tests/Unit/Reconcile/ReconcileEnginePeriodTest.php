<?php

namespace BankImport\Tests\Unit\Reconcile;

use BankImport\Reconcile\ReconcileEngine;
use BankImport\Tests\Support\MatchInputBuilder as B;
use PHPUnit\Framework\TestCase;

/**
 * Uzgodnienie w obie strony na granicy okresu i mostek sald (docs/specs/tryb-uzgadniaj.md
 * §8): kryteria UZG-51, UZG-52, UZG-53.
 */
class ReconcileEnginePeriodTest extends TestCase
{
    public function test_uzg51_unpaired_line_from_the_last_transit_days_is_in_transit_not_missing(): void
    {
        $december = B::statement([], ['from' => '2026-12-01', 'to' => '2026-12-31']);
        $lines = [B::line(1, -20000, '2026-12-27'), B::line(2, -20000, '2026-12-26'), B::line(3, -300, '2027-01-02')];
        $options = ['periodFrom' => '2026-12-01', 'periodTo' => '2026-12-31', 'transitDays' => 5];

        $result = ReconcileEngine::match(B::input([$december], $lines, $options));

        // Ostatnie pięć dni okresu to 27–31 grudnia; linia po końcu okresu też jest w drodze.
        $this->assertSame([['ledgerLineId' => 1, 'amountMinor' => -20000, 'flags' => []], ['ledgerLineId' => 3, 'amountMinor' => -300, 'flags' => []]], $result->inTransit);
        $this->assertSame([2], array_column($result->missingInStatement, 'ledgerLineId'));
    }

    public function test_uzg51_transit_margin_comes_from_match_rules(): void
    {
        $december = B::statement([], ['from' => '2026-12-01', 'to' => '2026-12-31']);
        $lines = [B::line(1, -20000, '2026-12-31')];
        $period = ['periodFrom' => '2026-12-01', 'periodTo' => '2026-12-31'];

        $this->assertCount(0, ReconcileEngine::match(B::input([$december], $lines, $period + ['transitDays' => 0]))->inTransit);
        $this->assertCount(1, ReconcileEngine::match(B::input([$december], $lines, $period + ['transitDays' => 1]))->inTransit);
    }

    public function test_uzg51_after_loading_the_next_statement_the_line_in_transit_pairs_across_the_boundary(): void
    {
        $december = B::statement([], ['id' => 'S-12', 'from' => '2026-12-01', 'to' => '2026-12-31', 'opening' => 100000]);
        $january = B::statement([['amount' => -20000, 'date' => '2027-01-03']], ['id' => 'S-01', 'seq' => '2', 'from' => '2027-01-01', 'to' => '2027-01-31', 'opening' => 100000]);
        $lines = [B::line(1, -20000, '2026-12-30')];

        $alone = ReconcileEngine::match(B::input([$december], $lines, ['periodFrom' => '2026-12-01', 'periodTo' => '2026-12-31']));
        $both = ReconcileEngine::match(B::input([$december, $january], $lines, ['periodFrom' => '2026-12-01', 'periodTo' => '2027-01-31']));

        $this->assertSame([1], array_column($alone->inTransit, 'ledgerLineId'));
        $this->assertSame([1], array_column($both->pairs, 'ledgerLineId'));
        $this->assertSame([], $both->inTransit);
        $this->assertSame([], $both->missingInStatement);
    }

    public function test_uzg51_after_the_window_passes_the_line_becomes_missing_in_statement(): void
    {
        $december = B::statement([], ['id' => 'S-12', 'from' => '2026-12-01', 'to' => '2026-12-31']);
        $january = B::statement([], ['id' => 'S-01', 'seq' => '2', 'from' => '2027-01-01', 'to' => '2027-01-31']);

        $result = ReconcileEngine::match(B::input([$december, $january], [B::line(1, -20000, '2026-12-30')], ['periodFrom' => '2026-12-01', 'periodTo' => '2027-01-31']));

        $this->assertSame([1], array_column($result->missingInStatement, 'ledgerLineId'));
        $this->assertSame([], $result->inTransit);
    }

    public function test_uzg52_line_reconciled_natively_without_a_pair_here_is_reconciled_elsewhere(): void
    {
        $statement = B::statement([['amount' => 500, 'date' => '2026-01-10']]);
        $lines = [
            B::line(1, 900, '2026-01-02', ['reconciled' => true, 'statementNumber' => '202512']),
            B::line(2, 900, '2026-01-30', ['reconciled' => true, 'statementNumber' => '202512']),
            B::line(3, 500, '2026-01-10', ['reconciled' => true, 'statementNumber' => '202601']),
        ];

        $result = ReconcileEngine::match(B::input([$statement], $lines));

        $this->assertSame([['ledgerLineId' => 1, 'amountMinor' => 900], ['ledgerLineId' => 2, 'amountMinor' => 900]], $result->reconciledElsewhere);
        // Linia uzgodniona natywnie nadal paruje się ze swoim wpisem: moduł odczytuje stan, nie zgaduje.
        $this->assertSame([3], array_column($result->pairs, 'ledgerLineId'));
        $this->assertSame([], $result->missingInStatement);
        $this->assertSame([], $result->inTransit);
    }

    public function test_unpaired_line_from_before_the_period_belongs_to_an_earlier_reconciliation(): void
    {
        $result = ReconcileEngine::match(B::input([B::statement([])], [B::line(1, 900, '2025-12-29')]));

        $this->assertSame([['bankIdentity' => null, 'level' => null, 'ledgerLineId' => 1, 'reason' => 'before_period']], $result->excluded);
        $this->assertSame([], $result->missingInStatement);
    }

    /** Przykład z §8: CLBD 1 000,00; przelew −200,00 z 30.12 w drodze; opłata −5,00 tylko w banku. */
    private static function specExample(bool $withTransfer): \BankImport\Reconcile\MatchResult
    {
        $december = B::statement(
            [['amount' => 50000, 'date' => '2026-12-10'], ['amount' => -500, 'date' => '2026-12-20']],
            ['from' => '2026-12-01', 'to' => '2026-12-31', 'opening' => 50500]
        );
        $lines = [B::line(1, 50000, '2026-12-10')];
        if ($withTransfer) {
            $lines[] = B::line(2, -20000, '2026-12-30');
        }
        return ReconcileEngine::match(B::input([$december], $lines, ['periodFrom' => '2026-12-01', 'periodTo' => '2026-12-31', 'ledgerBalance' => 80500]));
    }

    public function test_uzg53_bridge_for_the_spec_example_closes_with_zero_difference(): void
    {
        $result = self::specExample(true);

        $this->assertSame(
            ['closingBalanceMinor' => 100000, 'ledgerOnlyMinor' => -20000, 'bankOnlyMinor' => -500,
                'expectedLedgerMinor' => 80500, 'ledgerBalanceMinor' => 80500, 'differenceMinor' => 0],
            $result->bridge
        );
        $this->assertSame([2], array_column($result->inTransit, 'ledgerLineId'));
        $this->assertSame([-500], array_column($result->missingInLedger, 'amountMinor'));
    }

    public function test_uzg53_removing_one_line_from_the_input_gives_difference_equal_to_its_amount(): void
    {
        $this->assertSame(-20000, self::specExample(false)->bridge['differenceMinor']);
    }

    public function test_g2_8_bridge_is_refused_when_the_last_statement_does_not_end_on_the_period_end(): void
    {
        // Saldo zamknięcia z 31.01 nie jest saldem banku na 15.02: mostek liczony z takiej pary dat kłamałby.
        $statement = B::statement([['amount' => 500, 'date' => '2026-01-10']], ['opening' => 1000]);
        $noPeriod = B::statement([['amount' => 500, 'date' => '2026-01-10']], ['opening' => 1000, 'to' => null, 'from' => null]);
        $lines = [B::line(1, 500, '2026-01-10')];

        $later = ReconcileEngine::match(B::input([$statement], $lines, ['periodTo' => '2026-02-15', 'ledgerBalance' => 1500]));
        $earlier = ReconcileEngine::match(B::input([$statement], $lines, ['periodTo' => '2026-01-30', 'ledgerBalance' => 1500]));
        $unknown = ReconcileEngine::match(B::input([$noPeriod], $lines, ['ledgerBalance' => 1500]));
        $exact = ReconcileEngine::match(B::input([$statement], $lines, ['ledgerBalance' => 1500]));

        foreach ([$later, $earlier, $unknown] as $result) {
            $this->assertNull($result->bridge);
            $this->assertSame('period_end_mismatch', $result->bridgeUnavailableReason);
        }
        $this->assertSame(0, $exact->bridge['differenceMinor']);
        $this->assertNull($exact->bridgeUnavailableReason);
        $this->assertArrayHasKey('bridgeUnavailableReason', $exact->toArray());
    }

    public function test_g2_8_missing_bridge_always_names_its_reason(): void
    {
        $statement = B::statement([['amount' => 500, 'date' => '2026-01-10']]);
        $notification = B::statement([['amount' => 500, 'date' => '2026-01-10']], ['opening' => null]);

        $this->assertSame('no_ledger_balance', ReconcileEngine::match(B::input([$statement], []))->bridgeUnavailableReason);
        $this->assertSame('no_closing_balance', ReconcileEngine::match(B::input([$notification], [], ['ledgerBalance' => 1]))->bridgeUnavailableReason);
        $this->assertSame('no_closing_balance', ReconcileEngine::match(B::input([], [], ['ledgerBalance' => 1]))->bridgeUnavailableReason);
    }

    public function test_bridge_is_null_without_ledger_balance_or_closing_balance(): void
    {
        $statement = B::statement([['amount' => 500, 'date' => '2026-01-10']]);
        $notification = B::statement([['amount' => 500, 'date' => '2026-01-10']], ['opening' => null]);

        $this->assertNull(ReconcileEngine::match(B::input([$statement], []))->bridge);
        $this->assertNull(ReconcileEngine::match(B::input([$notification], [], ['ledgerBalance' => 1]))->bridge);
        $this->assertNull(ReconcileEngine::match(B::input([], [], ['ledgerBalance' => 1]))->bridge);
    }

    public function test_bridge_counts_ambiguous_and_conflicting_items_on_both_sides(): void
    {
        // Saldo otwarcia 0; bank: +75,00 i +120,00; Dolibarr: dwie linie +75,00 i linia +100,00 z referencją wpisu 120,00.
        $statement = B::statement([
            ['amount' => 7500, 'date' => '2026-01-14'],
            ['amount' => 12000, 'date' => '2026-01-05', 'ref' => 'B-1'],
        ]);
        $lines = [B::line(1, 7500, '2026-01-14'), B::line(2, 7500, '2026-01-14'), B::line(3, 10000, '2026-01-05', ['ref' => 'B-1'])];

        $result = ReconcileEngine::match(B::input([$statement], $lines, ['ledgerBalance' => 25000]));

        $this->assertCount(1, $result->ambiguous);
        $this->assertCount(1, $result->conflicts);
        $this->assertSame([19500, 25000, 19500, 0], [
            $result->bridge['closingBalanceMinor'], $result->bridge['ledgerOnlyMinor'], $result->bridge['bankOnlyMinor'], $result->bridge['differenceMinor'],
        ]);
    }

    public function test_bridge_counts_a_partially_paired_batch_by_its_unpaired_details_never_twice(): void
    {
        $statement = B::statement([['amount' => -30000, 'date' => '2026-01-10', 'details' => [['amount' => -10000], ['amount' => -15000], ['amount' => -5000]]]], ['opening' => 100000]);

        $result = ReconcileEngine::match(B::input([$statement], [B::line(1, -15000, '2026-01-10')], ['ledgerBalance' => 85000]));

        $this->assertSame([-15000, 0], [$result->bridge['bankOnlyMinor'], $result->bridge['differenceMinor']]);
    }

    public function test_bridge_handles_a_pair_that_straddles_the_end_of_the_period(): void
    {
        // Wpis zaksięgowany 30.01 ma parę z linią wpisaną 02.02: na 31.01 bank już ją ma, Dolibarr jeszcze nie.
        $statement = B::statement([['amount' => 4000, 'date' => '2026-01-30']], ['opening' => 1000]);

        $result = ReconcileEngine::match(B::input([$statement], [B::line(1, 4000, '2026-02-02')], ['ledgerBalance' => 1000]));

        $this->assertSame([1], array_column($result->pairs, 'ledgerLineId'));
        $this->assertSame([5000, 0, 4000, 0], [
            $result->bridge['closingBalanceMinor'], $result->bridge['ledgerOnlyMinor'], $result->bridge['bankOnlyMinor'], $result->bridge['differenceMinor'],
        ]);
    }

    public function test_bridge_uses_the_closing_balance_of_the_last_statement(): void
    {
        $january = B::statement([['amount' => 500, 'date' => '2026-01-10']], ['id' => 'S-1', 'opening' => 1000]);
        $february = B::statement([['amount' => -200, 'date' => '2026-02-10']], ['id' => 'S-2', 'seq' => '2', 'from' => '2026-02-01', 'to' => '2026-02-28', 'opening' => 1500]);
        $lines = [B::line(1, 500, '2026-01-10'), B::line(2, -200, '2026-02-10')];

        $result = ReconcileEngine::match(B::input([$february, $january], $lines, ['periodTo' => '2026-02-28', 'ledgerBalance' => 1300]));

        $this->assertSame([1300, 0], [$result->bridge['closingBalanceMinor'], $result->bridge['differenceMinor']]);
    }
}
