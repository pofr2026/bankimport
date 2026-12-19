<?php

namespace BankImport\Tests\Unit\Reconcile;

use BankImport\Reconcile\PriorAssignment;
use BankImport\Reconcile\ReconcileEngine;
use BankImport\Tests\Support\MatchInputBuilder as B;
use PHPUnit\Framework\TestCase;

/**
 * Obowiązujące decyzje w silniku (docs/specs/tryb-uzgadniaj.md §7.3 R9, §7.4
 * `stale_assignment`, §7.6): kryteria UZG-36, UZG-37 oraz część UZG-35 i UZG-54.
 */
class ReconcileEngineAssignmentTest extends TestCase
{
    public function test_uzg36_accepted_pair_comes_back_confirmed_and_recalculation_changes_nothing(): void
    {
        $statement = B::statement([['amount' => 12000, 'date' => '2026-01-05', 'ref' => 'B-1']]);
        $lines = [B::line(41, 12000, '2026-01-05', ['ref' => 'B-1'])];
        $accept = B::assignment(9, 'accept', B::identity($statement, 0), [[41, 12000, '2026-01-05']]);

        $first = ReconcileEngine::match(B::input([$statement], $lines, ['assignments' => [$accept]]));
        $second = ReconcileEngine::match(B::input([$statement], $lines, ['assignments' => [$accept]]));

        $this->assertSame(
            [['bankIdentity' => B::identity($statement, 0), 'level' => 'entry', 'ledgerLineId' => 41, 'basis' => 'strong_id',
                'state' => 'confirmed', 'strongIdType' => 'acct_svcr_ref', 'decisionId' => 9]],
            $first->pairs
        );
        $this->assertSame($first->toArray(), $second->toArray());
    }

    public function test_uzg36_assignment_blocks_its_line_and_its_bank_position_for_other_pairs(): void
    {
        $statement = B::statement([['amount' => 7500, 'date' => '2026-01-14', 'ref' => 'B-6'], ['amount' => 7500, 'date' => '2026-01-14', 'ref' => 'B-7']]);
        $lines = [B::line(51, 7500, '2026-01-14'), B::line(52, 7500, '2026-01-14')];
        $manual = B::assignment(4, 'manual_pair', B::identity($statement, 1), [[51, 7500, '2026-01-14']]);

        $result = ReconcileEngine::match(B::input([$statement], $lines, ['assignments' => [$manual]]));

        // Bez decyzji to grupa niejednoznaczna 2 na 2; decyzja zajmuje jedną pozycję i jedną linię (R9),
        // a reszta paruje się jednoznacznie.
        $this->assertSame(
            [[B::identity($statement, 0), 52, 'attributes', 'proposed', null], [B::identity($statement, 1), 51, 'manual', 'confirmed', 4]],
            array_map(static fn(array $p): array => [$p['bankIdentity'], $p['ledgerLineId'], $p['basis'], $p['state'], $p['decisionId']], $result->pairs)
        );
        $this->assertSame([], $result->ambiguous);
    }

    public function test_uzg36_manual_pair_outside_date_window_is_kept(): void
    {
        $statement = B::statement([['amount' => 12000, 'date' => '2026-01-05']]);
        $manual = B::assignment(4, 'manual_pair', B::identity($statement, 0), [[41, 12000, '2026-01-25']]);

        $result = ReconcileEngine::match(B::input([$statement], [B::line(41, 12000, '2026-01-25')], ['assignments' => [$manual]]));

        $this->assertSame(['confirmed'], array_column($result->pairs, 'state'));
        $this->assertSame([], $result->missingInLedger);
    }

    public function test_uzg37_changed_amount_or_date_or_deleted_line_gives_stale_assignment_and_reopens_both_sides(): void
    {
        $statement = B::statement([['amount' => 12000, 'date' => '2026-01-05']]);
        $identity = B::identity($statement, 0);
        $accept = B::assignment(9, 'accept', $identity, [[41, 12000, '2026-01-05']]);
        $stale = [['type' => 'stale_assignment', 'bankIdentities' => [$identity], 'ledgerLineIds' => [41], 'attribute' => 'ledger_line', 'deltaMinor' => null, 'decisionId' => 9]];

        $amountChanged = ReconcileEngine::match(B::input([$statement], [B::line(41, 12500, '2026-01-05')], ['assignments' => [$accept]]));
        $this->assertSame($stale, $amountChanged->conflicts);
        $this->assertSame([], $amountChanged->pairs);
        $this->assertSame([$identity], array_column($amountChanged->missingInLedger, 'bankIdentity'));
        $this->assertSame([41], array_column($amountChanged->missingInStatement, 'ledgerLineId'));

        // Zmieniona data mieści się w oknie: decyzja nie obowiązuje, ale silnik proponuje parę od nowa.
        $dateChanged = ReconcileEngine::match(B::input([$statement], [B::line(41, 12000, '2026-01-06')], ['assignments' => [$accept]]));
        $this->assertSame($stale, $dateChanged->conflicts);
        $this->assertSame([['proposed', null]], array_map(static fn(array $p): array => [$p['state'], $p['decisionId']], $dateChanged->pairs));

        $deleted = ReconcileEngine::match(B::input([$statement], [], ['assignments' => [$accept]]));
        $this->assertSame($stale, $deleted->conflicts);
        $this->assertSame([$identity], array_column($deleted->missingInLedger, 'bankIdentity'));
    }

    public function test_reject_keeps_the_pair_from_being_proposed_again(): void
    {
        $statement = B::statement([['amount' => 12000, 'date' => '2026-01-05']]);
        $reject = B::assignment(5, 'reject', B::identity($statement, 0), [[41, 12000, '2026-01-05']]);

        $result = ReconcileEngine::match(B::input([$statement], [B::line(41, 12000, '2026-01-05'), B::line(42, 12000, '2026-01-06')], ['assignments' => [$reject]]));

        $this->assertSame([42], array_column($result->pairs, 'ledgerLineId'));
        $this->assertSame([41], array_column($result->missingInStatement, 'ledgerLineId'));
    }

    public function test_explained_position_stays_open_with_a_label(): void
    {
        $statement = B::statement([['amount' => -500, 'date' => '2026-01-07']]);
        $explained = B::assignment(6, 'explained', B::identity($statement, 0));

        $result = ReconcileEngine::match(B::input([$statement], [], ['assignments' => [$explained]]));

        $this->assertSame(['explained'], $result->missingInLedger[0]['flags']);
    }

    public function test_uzg54_manual_group_of_two_lines_for_one_entry_is_confirmed_when_sums_agree(): void
    {
        // §9.1, wiersz 4: wpływ 120,00 i linie +100,00 oraz +20,00.
        $statement = B::statement([['amount' => 12000, 'date' => '2026-01-05']]);
        $identity = B::identity($statement, 0);
        $group = B::assignment(7, 'manual_group', $identity, [[42, 2000, '2026-01-05'], [41, 10000, '2026-01-05']]);

        $result = ReconcileEngine::match(B::input([$statement], [B::line(41, 10000, '2026-01-05'), B::line(42, 2000, '2026-01-05')], ['assignments' => [$group]]));

        $this->assertSame(
            [[$identity, 41, 'manual', 'confirmed'], [$identity, 42, 'manual', 'confirmed']],
            array_map(static fn(array $p): array => [$p['bankIdentity'], $p['ledgerLineId'], $p['basis'], $p['state']], $result->pairs)
        );
        $this->assertSame([], $result->missingInLedger);
        $this->assertSame([], $result->missingInStatement);
    }

    public function test_manual_group_of_two_bank_positions_for_one_line_comes_as_two_parts_of_one_decision(): void
    {
        $statement = B::statement([['amount' => 7000, 'date' => '2026-01-05'], ['amount' => 5000, 'date' => '2026-01-06']]);
        $parts = [
            B::assignment(7, 'manual_group', B::identity($statement, 1), [[41, 12000, '2026-01-05']]),
            B::assignment(7, 'manual_group', B::identity($statement, 0), [[41, 12000, '2026-01-05']]),
        ];

        $result = ReconcileEngine::match(B::input([$statement], [B::line(41, 12000, '2026-01-05')], ['assignments' => $parts]));

        $this->assertSame([[B::identity($statement, 0), 41], [B::identity($statement, 1), 41]], array_map(static fn(array $p): array => [$p['bankIdentity'], $p['ledgerLineId']], $result->pairs));
        $this->assertSame([], $result->conflicts);
    }

    public function test_group_whose_sums_no_longer_agree_is_stale_never_a_pair(): void
    {
        $statement = B::statement([['amount' => 12000, 'date' => '2026-01-05']]);
        $group = B::assignment(7, 'manual_group', B::identity($statement, 0), [[41, 10000, '2026-01-05'], [42, 1999, '2026-01-05']]);

        $result = ReconcileEngine::match(B::input([$statement], [B::line(41, 10000, '2026-01-05'), B::line(42, 1999, '2026-01-05')], ['assignments' => [$group]]));

        $this->assertSame([], $result->pairs);
        $this->assertSame(['stale_assignment'], array_column($result->conflicts, 'type'));
    }

    public function test_g2_7_parts_of_one_decision_that_disagree_on_type_are_stale_and_nothing_is_applied(): void
    {
        $statement = B::statement([['amount' => 7000, 'date' => '2026-01-05'], ['amount' => 5000, 'date' => '2026-01-06']]);
        $parts = [
            B::assignment(7, 'manual_group', B::identity($statement, 0), [[41, 12000, '2026-01-05']]),
            B::assignment(7, 'reject', B::identity($statement, 1), [[41, 12000, '2026-01-05']]),
        ];

        $forward = ReconcileEngine::match(B::input([$statement], [B::line(41, 12000, '2026-01-05')], ['assignments' => $parts]));
        $backward = ReconcileEngine::match(B::input([$statement], [B::line(41, 12000, '2026-01-05')], ['assignments' => array_reverse($parts)]));

        $this->assertSame([], $forward->pairs);
        $this->assertSame(
            [['type' => 'stale_assignment', 'bankIdentities' => [B::identity($statement, 0), B::identity($statement, 1)], 'ledgerLineIds' => [41],
                'attribute' => null, 'deltaMinor' => null, 'decisionId' => 7]],
            $forward->conflicts
        );
        $this->assertSame($forward->toArray(), $backward->toArray());
    }

    public function test_g2_7_parts_of_one_decision_with_different_snapshots_of_the_same_line_are_stale(): void
    {
        $statement = B::statement([['amount' => 7000, 'date' => '2026-01-05'], ['amount' => 5000, 'date' => '2026-01-06']]);
        $parts = [
            B::assignment(7, 'manual_group', B::identity($statement, 0), [[41, 12000, '2026-01-05']]),
            B::assignment(7, 'manual_group', B::identity($statement, 1), [[41, 12500, '2026-01-05']]),
        ];

        $result = ReconcileEngine::match(B::input([$statement], [B::line(41, 12000, '2026-01-05')], ['assignments' => $parts]));

        $this->assertSame([], $result->pairs);
        $this->assertSame([['stale_assignment', 7]], array_map(static fn(array $c): array => [$c['type'], $c['decisionId']], $result->conflicts));
    }

    public function test_two_decisions_reaching_for_the_same_line_the_later_one_is_not_applied(): void
    {
        $statement = B::statement([['amount' => 7500, 'date' => '2026-01-14', 'ref' => 'B-6'], ['amount' => 7500, 'date' => '2026-01-14', 'ref' => 'B-7']]);
        $assignments = [
            B::assignment(12, 'manual_pair', B::identity($statement, 1), [[51, 7500, '2026-01-14']]),
            B::assignment(11, 'manual_pair', B::identity($statement, 0), [[51, 7500, '2026-01-14']]),
        ];

        $result = ReconcileEngine::match(B::input([$statement], [B::line(51, 7500, '2026-01-14')], ['assignments' => $assignments]));

        $this->assertSame([[B::identity($statement, 0), 11]], array_map(static fn(array $p): array => [$p['bankIdentity'], $p['decisionId']], $result->pairs));
        $this->assertSame([['competing_assignment', 12]], array_map(static fn(array $c): array => [$c['type'], $c['decisionId']], $result->conflicts));
        $this->assertSame([B::identity($statement, 1)], array_column($result->missingInLedger, 'bankIdentity'));
    }

    public function test_decision_pointing_at_an_excluded_position_is_stale_not_competing(): void
    {
        $statement = B::statement([['amount' => 12000, 'date' => '2026-01-05', 'status' => 'PDNG']]);
        $accept = B::assignment(9, 'accept', B::identity($statement, 0), [[41, 12000, '2026-01-05']]);

        $result = ReconcileEngine::match(B::input([$statement], [B::line(41, 12000, '2026-01-05')], ['assignments' => [$accept]]));

        $this->assertSame([], $result->pairs);
        $this->assertSame(['stale_assignment'], array_column($result->conflicts, 'type'));
        $this->assertSame([41], array_column($result->missingInStatement, 'ledgerLineId'));
    }

    public function test_line_bound_to_a_bank_position_outside_the_loaded_statements_is_not_available(): void
    {
        $statement = B::statement([['amount' => 12000, 'date' => '2026-01-05']]);
        $elsewhere = B::assignment(3, 'accept', str_repeat('e', 64), [[41, 12000, '2026-01-03']]);

        $result = ReconcileEngine::match(B::input([$statement], [B::line(41, 12000, '2026-01-03')], ['assignments' => [$elsewhere]]));

        $this->assertSame([], $result->pairs);
        $this->assertSame([], $result->conflicts);
        $this->assertSame([['ledgerLineId' => 41, 'amountMinor' => 12000]], $result->reconciledElsewhere);
        $this->assertSame([12000], array_column($result->missingInLedger, 'amountMinor'));
    }

    public function test_assignments_in_any_order_give_the_same_result(): void
    {
        $statement = B::statement([['amount' => 100, 'date' => '2026-01-05'], ['amount' => 200, 'date' => '2026-01-06'], ['amount' => 300, 'date' => '2026-01-07']]);
        $lines = [B::line(1, 100, '2026-01-05'), B::line(2, 200, '2026-01-06'), B::line(3, 300, '2026-01-07')];
        $assignments = [
            B::assignment(1, 'accept', B::identity($statement, 0), [[1, 100, '2026-01-05']]),
            B::assignment(2, 'reject', B::identity($statement, 1), [[2, 200, '2026-01-06']]),
            B::assignment(3, 'explained', B::identity($statement, 2)),
        ];

        $forward = ReconcileEngine::match(B::input([$statement], $lines, ['assignments' => $assignments]))->toArray();
        $backward = ReconcileEngine::match(B::input([$statement], array_reverse($lines), ['assignments' => array_reverse($assignments)]))->toArray();

        $this->assertSame($forward, $backward);
    }

    /**
     * 2D-3 (§30.2): decyzja, której pozycji klej nie umiał wskazać jednoznacznie po zmianie przepisu
     * tożsamości, nie obowiązuje: `stale_assignment`, obie strony otwarte, nic z niej nie zastosowane.
     */
    public function test_2d3_unresolved_decision_is_stale_and_applies_nothing(): void
    {
        $statement = B::statement([['amount' => 12000, 'date' => '2026-01-05']]);
        $identity = B::identity($statement, 0);
        $lines = [B::line(41, 12000, '2026-01-05')];
        foreach (['manual_pair', 'reject', 'explained'] as $type) {
            $snapshots = $type === 'explained' ? [] : [['id' => 41, 'amountMinorSnapshot' => 12000, 'operationDateSnapshot' => '2026-01-05']];
            $unresolved = new PriorAssignment(9, $type, $identity, $snapshots, false);

            $result = ReconcileEngine::match(B::input([$statement], $lines, ['assignments' => [$unresolved]]));

            $this->assertSame([['stale_assignment', 9]], array_map(static fn(array $c): array => [$c['type'], $c['decisionId']], $result->conflicts), $type);
            $this->assertSame([[$identity, 41, 'proposed']], array_map(static fn(array $p): array => [$p['bankIdentity'], $p['ledgerLineId'], $p['state']], $result->pairs), $type);
            $this->assertSame([], $result->missingInLedger, $type . ': bez oznaczenia explained');
        }
        $this->assertTrue((new PriorAssignment(9, 'accept', $identity))->resolved, 'domyślnie rozstrzygnięta');
    }
}
