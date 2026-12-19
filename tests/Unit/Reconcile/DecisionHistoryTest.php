<?php

namespace BankImport\Tests\Unit\Reconcile;

use BankImport\Reconcile\DecisionHistory;
use BankImport\Reconcile\ReconcileEngine;
use PHPUnit\Framework\TestCase;

/**
 * Historia decyzji (docs/specs/tryb-uzgadniaj.md §7.6, §30.1; UZG-61, 2D-1): wiersze są tylko
 * dopisywane, cofnięcie i unieważnienie to nowe wiersze, a stan na dowolną chwilę wynika z samej
 * historii.
 */
final class DecisionHistoryTest extends TestCase
{
    private static function row(int $id, string $type, string $date, ?int $target = null): array
    {
        return ['id' => $id, 'type' => $type, 'target' => $target, 'date' => $date];
    }

    /** Decyzja 1, jej cofnięcie 2, decyzja 3, unieważnienie 3 przez usunięcie linii (4), decyzja 5. */
    private static function history(): array
    {
        return [
            self::row(1, 'accept', '2026-02-01 10:00:00'),
            self::row(2, DecisionHistory::TYPE_REVOKE, '2026-02-02 10:00:00', 1),
            self::row(3, 'manual_pair', '2026-02-03 10:00:00'),
            self::row(4, DecisionHistory::TYPE_INVALIDATE, '2026-02-04 10:00:00', 3),
            self::row(5, 'explained', '2026-02-05 10:00:00'),
        ];
    }

    public function test_2d1_state_at_any_moment_follows_from_the_history_alone(): void
    {
        $history = self::history();

        $this->assertSame([], DecisionHistory::effective($history, '2026-01-31 23:59:59'));
        $this->assertSame([1], DecisionHistory::effective($history, '2026-02-01 10:00:00'), 'chwila zapisu włącznie');
        $this->assertSame([1], DecisionHistory::effective($history, '2026-02-02 09:59:59'));
        $this->assertSame([], DecisionHistory::effective($history, '2026-02-02 10:00:00'));
        $this->assertSame([3], DecisionHistory::effective($history, '2026-02-03 12:00:00'));
        $this->assertSame([], DecisionHistory::effective($history, '2026-02-04 12:00:00'));
        $this->assertSame([5], DecisionHistory::effective($history, '2026-02-05 10:00:00'));
        $this->assertSame([5], DecisionHistory::effective($history), 'bez chwili: stan bieżący');
    }

    public function test_2d1_order_of_rows_does_not_matter(): void
    {
        $history = self::history();
        $reversed = array_reverse($history);

        $this->assertSame(DecisionHistory::effective($history, '2026-02-03 12:00:00'), DecisionHistory::effective($reversed, '2026-02-03 12:00:00'));
        $this->assertSame(DecisionHistory::effective($history), DecisionHistory::effective($reversed));
    }

    public function test_uzg61_only_an_effective_primary_decision_can_be_ended(): void
    {
        $history = self::history();

        $this->assertNull(DecisionHistory::endRefusal($history, 5));
        $this->assertSame(DecisionHistory::REFUSED_ALREADY_ENDED, DecisionHistory::endRefusal($history, 1), 'cofnięta');
        $this->assertSame(DecisionHistory::REFUSED_ALREADY_ENDED, DecisionHistory::endRefusal($history, 3), 'unieważniona');
        $this->assertSame(DecisionHistory::REFUSED_NOT_PRIMARY, DecisionHistory::endRefusal($history, 2), 'cofnięcia się nie cofa');
        $this->assertSame(DecisionHistory::REFUSED_NOT_PRIMARY, DecisionHistory::endRefusal($history, 4));
        $this->assertSame(DecisionHistory::REFUSED_UNKNOWN_DECISION, DecisionHistory::endRefusal($history, 99));
    }

    public function test_a_decision_ended_twice_stays_ended_once(): void
    {
        // Wyzwalacz nie blokuje wiersza rachunku (§30.3), więc cofnięcie i unieważnienie tej samej
        // decyzji mogą się spotkać; historia przyjmuje oba wiersze, a stan się nie zmienia.
        $history = [
            self::row(1, 'accept', '2026-02-01 10:00:00'),
            self::row(2, DecisionHistory::TYPE_INVALIDATE, '2026-02-02 10:00:00', 1),
            self::row(3, DecisionHistory::TYPE_REVOKE, '2026-02-02 10:00:00', 1),
        ];

        $this->assertSame([], DecisionHistory::effective($history));
    }

    public function test_types_reasons_and_ending_types(): void
    {
        $this->assertSame(['accept', 'reject', 'manual_pair', 'manual_group', 'explained'], DecisionHistory::PRIMARY_TYPES);
        $this->assertSame(['revoke', 'invalidate'], DecisionHistory::ENDING_TYPES);
        $this->assertSame(array_merge(DecisionHistory::PRIMARY_TYPES, DecisionHistory::ENDING_TYPES), DecisionHistory::TYPES);
        $this->assertSame(ReconcileEngine::CONFLICT_STALE_ASSIGNMENT, DecisionHistory::REASON_STALE);
        $this->assertSame([DecisionHistory::REASON_LINE_DELETED, DecisionHistory::REASON_STALE], DecisionHistory::REASONS);
    }

    /** @dataProvider malformedRows */
    public function test_malformed_history_is_refused_not_guessed(array $rows): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(DecisionHistory::INVALID_HISTORY);
        DecisionHistory::effective($rows);
    }

    public static function malformedRows(): array
    {
        return [
            'unknown type'                => [[self::row(1, 'approve', '2026-02-01 10:00:00')]],
            'ending row without target'   => [[self::row(1, 'accept', '2026-02-01 10:00:00'), self::row(2, 'revoke', '2026-02-02 10:00:00')]],
            'primary row with target'     => [[self::row(1, 'accept', '2026-02-01 10:00:00', 1)]],
            'date not a moment'           => [[self::row(1, 'accept', '2026-02-01')]],
            'duplicate id'                => [[self::row(1, 'accept', '2026-02-01 10:00:00'), self::row(1, 'reject', '2026-02-01 10:00:00')]],
        ];
    }
}
