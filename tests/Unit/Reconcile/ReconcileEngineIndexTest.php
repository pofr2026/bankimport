<?php

namespace BankImport\Tests\Unit\Reconcile;

use BankImport\Reconcile\CanonicalHash;
use BankImport\Reconcile\MatchInput;
use BankImport\Reconcile\PriorAssignment;
use BankImport\Reconcile\ReconcileEngine;
use BankImport\Tests\Support\Deprecations;
use BankImport\Tests\Support\MatchInputBuilder as B;
use BankImport\Tests\Support\MatchScenario;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * Przyrost wydajności silnika (docs/specs/tryb-uzgadniaj.md §39.2, WY-1, WY-6): indeks linii według kwoty
 * i dnia oraz grupy niejednoznaczne bez rozwijania par dają ten sam wynik co algorytm sprzed zmiany.
 */
class ReconcileEngineIndexTest extends TestCase
{
    /**
     * Skróty wyników algorytmu sprzed zmiany (ReconcileEngine z e9e8600), ziarno = miejsce na liście + 1.
     * Zamierzona zmiana wyniku silnika oznacza policzenie ich od nowa i zapis w specyfikacji:
     * file_put_contents(GOLDEN, json_encode(array_map(static fn(int $seed): string
     *     => CanonicalHash::of(ReconcileEngine::match(MatchScenario::input($seed))->toArray()), range(1, SEEDS)), JSON_PRETTY_PRINT) . "\n").
     */
    private const GOLDEN = __DIR__ . '/../../fixtures/reconcile/engine-golden-before-39.json';

    private const SEEDS = 400;
    /** Najmniej tyle razy każda lista i każdy badany skutek muszą wystąpić we wszystkich ziarnach razem. */
    private const MIN_SEEN = 20;

    /** Tyle równych wpłat jednego dnia bez identyfikatorów (WY-6); pary rozwinięte zajmowały ponad 300 MB. */
    private const EQUAL_PAYMENTS = 625;
    private const MAX_PEAK_GROWTH_BYTES = 48 * 1024 * 1024;

    public function test_wy1_results_equal_those_of_the_previous_algorithm(): void
    {
        $golden = json_decode((string) file_get_contents(self::GOLDEN), true, 512, JSON_THROW_ON_ERROR);
        $this->assertCount(self::SEEDS, $golden);
        $lists = ['pairs' => 0, 'ambiguous' => 0, 'conflicts' => 0, 'batches' => 0, 'excluded' => 0];
        $seen = $lists + ['odrzucenie zmienia wynik' => 0, 'sprzeczne identyfikatory' => 0];
        foreach ($golden as $index => $expected) {
            $input = MatchScenario::input($index + 1);
            $result = ReconcileEngine::match($input);
            $counts = array_map(static fn(string $list): int => count($result->$list), array_combine(array_keys($lists), array_keys($lists)));
            $this->assertSame($expected, CanonicalHash::of($result->toArray()), 'ziarno ' . ($index + 1) . ' ' . json_encode($counts));
            foreach ($counts as $list => $count) {
                $seen[$list] += $count;
            }
            $flags = array_merge([], ...array_column(array_merge($result->missingInLedger, $result->missingInStatement), 'flags'));
            $seen['sprzeczne identyfikatory'] += in_array(ReconcileEngine::FLAG_STRONG_ID_CONTRADICTION, $flags, true) ? 1 : 0;
            $seen['odrzucenie zmienia wynik'] += ReconcileEngine::match(self::withoutRejections($input))->toArray() === $result->toArray() ? 0 : 1;
        }
        foreach ($seen as $list => $count) {
            $this->assertGreaterThan(self::MIN_SEEN, $count, 'generator dotyka: ' . $list);
        }
    }

    private static function withoutRejections(MatchInput $input): MatchInput
    {
        $kept = array_filter($input->assignments, static fn(PriorAssignment $a): bool => $a->type !== PriorAssignment::TYPE_REJECT);
        return new MatchInput(
            $input->entity, $input->accountId, $input->accountCurrency, $input->statements, $input->ledgerLines,
            array_values($kept), $input->rules, $input->ledgerBalanceMinor
        );
    }

    /** Rekordy bez pozycji banku (tożsamość null) nie dają deprecacji; ma znaczenie na PHP 8.5 (harness). */
    public function test_wy1_lines_before_the_period_raise_no_deprecation(): void
    {
        $lines = [B::line(1, 100, '2026-01-02'), B::line(2, 200, '2026-01-02')];
        $input = B::input([B::statement([['amount' => 5000]])], $lines, ['periodFrom' => '2026-01-10']);

        $deprecations = Deprecations::during(static function () use ($input, &$result): void {
            $result = ReconcileEngine::match($input);
        });

        $this->assertSame([null, null], array_column($result->excluded, 'bankIdentity'));
        $this->assertSame([], $deprecations);
    }

    /** Osobny proces: szczyt pamięci wcześniejszych testów zaniżyłby wzrost. */
    #[RunInSeparateProcess]
    public function test_wy6_many_equal_payments_of_one_day_do_not_expand_into_pairs(): void
    {
        $statement = B::statement(array_fill(0, self::EQUAL_PAYMENTS, ['amount' => 5000, 'date' => '2026-01-15']));
        $lines = array_map(static fn(int $id) => B::line($id, 5000, '2026-01-14'), range(1, self::EQUAL_PAYMENTS));
        $input = B::input([$statement], $lines);
        $before = memory_get_peak_usage();

        $result = ReconcileEngine::match($input);

        $this->assertCount(1, $result->ambiguous);
        $this->assertCount(self::EQUAL_PAYMENTS, $result->ambiguous[0]['bankIdentities']);
        $this->assertSame(range(1, self::EQUAL_PAYMENTS), $result->ambiguous[0]['ledgerLineIds']);
        $this->assertSame([], $result->pairs);
        $this->assertLessThan(self::MAX_PEAK_GROWTH_BYTES, memory_get_peak_usage() - $before);
    }

    /** Odrzucenie jednej pary w grupie równych wpłat zostawia pozostałe połączenia tej pozycji. */
    public function test_wy6_a_rejected_pair_leaves_the_other_candidates_of_the_group(): void
    {
        $statement = B::statement([['amount' => 5000], ['amount' => 5000]]);
        $lines = [B::line(1, 5000), B::line(2, 5000)];
        $reject = static fn(int $decision, int $entry, int $line) => B::assignment($decision, 'reject', B::identity($statement, $entry), [[$line, 5000, '2026-01-15']]);

        $one = ReconcileEngine::match(B::input([$statement], $lines, ['assignments' => [$reject(1, 0, 1)]]));
        $this->assertCount(1, $one->ambiguous);
        $this->assertSame([1, 2], $one->ambiguous[0]['ledgerLineIds']);

        $two = ReconcileEngine::match(B::input([$statement], $lines, ['assignments' => [$reject(1, 0, 1), $reject(2, 1, 2)]]));
        $this->assertSame([], $two->ambiguous);
        $this->assertSame([2, 1], array_column($two->pairs, 'ledgerLineId'));
    }
}
