<?php

namespace BankImport\Tests\Unit\Reconcile;

use BankImport\Reconcile\CamtDetailLinker;
use BankImport\Reconcile\CamtParser;
use BankImport\Reconcile\ReconcileEngine;
use BankImport\Tests\Support\MatchInputBuilder as B;
use PHPUnit\Framework\TestCase;

/**
 * Paczki: jeden `Ntry`, wiele `TxDtls` (docs/specs/tryb-uzgadniaj.md §9.2, §9.3):
 * kryteria UZG-56, UZG-57, UZG-59. Najpierw wpis jako całość, potem szczegóły.
 */
class ReconcileEngineBatchTest extends TestCase
{
    private const FIXTURES = __DIR__ . '/../../fixtures/reconcile/';

    /** Paczka wypłat −300,00 = −100,00 − 150,00 − 50,00. */
    private static function batch(array $o = []): array
    {
        return $o + ['amount' => -30000, 'date' => '2026-01-10', 'ref' => 'B-4', 'batch' => 3, 'details' => [
            ['amount' => -10000, 'ref' => 'D-1'], ['amount' => -15000, 'ref' => 'D-2'], ['amount' => -5000, 'ref' => 'D-3'],
        ]];
    }

    public function test_uzg56_batch_with_one_collective_line_pairs_at_entry_level(): void
    {
        $statement = B::statement([self::batch()]);

        $result = ReconcileEngine::match(B::input([$statement], [B::line(41, -30000, '2026-01-10')]));

        $this->assertSame([[B::identity($statement, 0), 'entry', 41]], array_map(static fn(array $p): array => [$p['bankIdentity'], $p['level'], $p['ledgerLineId']], $result->pairs));
        $this->assertSame([], $result->batches);
        $this->assertSame([], $result->missingInLedger);
    }

    public function test_uzg56_batch_with_single_lines_pairs_at_detail_level_and_is_complete(): void
    {
        $statement = B::statement([self::batch()]);
        $lines = [B::line(41, -10000, '2026-01-10'), B::line(42, -15000, '2026-01-09'), B::line(43, -5000, '2026-01-11')];

        $result = ReconcileEngine::match(B::input([$statement], $lines));

        $this->assertSame(
            [[B::identity($statement, 0, 0), 'detail', 41], [B::identity($statement, 0, 1), 'detail', 42], [B::identity($statement, 0, 2), 'detail', 43]],
            array_map(static fn(array $p): array => [$p['bankIdentity'], $p['level'], $p['ledgerLineId']], $result->pairs)
        );
        $this->assertSame(
            [['bankIdentity' => B::identity($statement, 0), 'state' => 'batch_complete', 'detailCount' => 3, 'pairedCount' => 3]],
            $result->batches
        );
        $this->assertSame([], $result->missingInLedger);
        $this->assertSame([], $result->missingInStatement);
    }

    public function test_uzg56_partially_paired_batch_lists_unpaired_details_with_reference_to_the_entry(): void
    {
        $statement = B::statement([self::batch()]);

        $result = ReconcileEngine::match(B::input([$statement], [B::line(42, -15000, '2026-01-10')]));

        $this->assertSame([B::identity($statement, 0, 1)], array_column($result->pairs, 'bankIdentity'));
        $this->assertSame(
            [['bankIdentity' => B::identity($statement, 0), 'state' => 'batch_partial', 'detailCount' => 3, 'pairedCount' => 1]],
            $result->batches
        );
        $this->assertSame(
            [
                ['bankIdentity' => B::identity($statement, 0, 0), 'level' => 'detail', 'entryIdentity' => B::identity($statement, 0), 'amountMinor' => -10000, 'flags' => []],
                ['bankIdentity' => B::identity($statement, 0, 2), 'level' => 'detail', 'entryIdentity' => B::identity($statement, 0), 'amountMinor' => -5000, 'flags' => []],
            ],
            $result->missingInLedger
        );
    }

    public function test_batch_without_any_matching_line_is_reported_once_as_the_whole_entry(): void
    {
        $statement = B::statement([self::batch()]);

        $result = ReconcileEngine::match(B::input([$statement], [B::line(41, -999, '2026-01-10')]));

        $this->assertSame(
            [['bankIdentity' => B::identity($statement, 0), 'level' => 'entry', 'entryIdentity' => null, 'amountMinor' => -30000, 'flags' => []]],
            $result->missingInLedger
        );
        $this->assertSame([], $result->batches);
    }

    public function test_uzg56_batch_whose_details_do_not_add_up_or_lack_amounts_is_unusable(): void
    {
        $wrongSum = self::batch(['ref' => 'B-4']);
        $wrongSum['details'][2]['amount'] = -4999;
        $noAmount = self::batch(['ref' => 'B-5']);
        $noAmount['details'][1]['amount'] = null;
        $statement = B::statement([$wrongSum, $noAmount]);
        $lines = [B::line(41, -10000, '2026-01-10'), B::line(42, -15000, '2026-01-10')];

        $result = ReconcileEngine::match(B::input([$statement], $lines));

        $this->assertSame([], $result->pairs);
        $this->assertSame([['entry', ['batch_details_unusable']], ['entry', ['batch_details_unusable']]], array_map(static fn(array $m): array => [$m['level'], $m['flags']], $result->missingInLedger));
        $this->assertSame([41, 42], array_column($result->missingInStatement, 'ledgerLineId'));
    }

    public function test_uzg57_line_paired_at_entry_level_is_not_a_candidate_for_any_detail(): void
    {
        // Linia −100,00 ma parę z samodzielnym wpisem; szczegół paczki o tej samej kwocie jej nie dostaje.
        $statement = B::statement([['amount' => -10000, 'date' => '2026-01-10', 'ref' => 'B-3'], self::batch()]);

        $result = ReconcileEngine::match(B::input([$statement], [B::line(41, -10000, '2026-01-10'), B::line(42, -15000, '2026-01-10')]));

        $this->assertSame(
            [[B::identity($statement, 0), 'entry', 41], [B::identity($statement, 1, 1), 'detail', 42]],
            array_map(static fn(array $p): array => [$p['bankIdentity'], $p['level'], $p['ledgerLineId']], $result->pairs)
        );
        $this->assertSame([], $result->ambiguous);
        $this->assertSame([B::identity($statement, 1, 0), B::identity($statement, 1, 2)], array_column($result->missingInLedger, 'bankIdentity'));
    }

    public function test_entry_with_one_detail_is_not_a_batch_and_inherits_the_detail_identifiers(): void
    {
        $statement = B::statement([['amount' => 12000, 'date' => '2026-01-05', 'details' => [['amount' => 12000, 'e2e' => 'E2E-1']]]]);

        $result = ReconcileEngine::match(B::input([$statement], [B::line(41, 12000, '2026-01-05', ['e2e' => ['E2E-1']])]));

        $this->assertSame([['entry', 'strong_id', 'end_to_end_id']], array_map(static fn(array $p): array => [$p['level'], $p['basis'], $p['strongIdType']], $result->pairs));
        $this->assertSame([], $result->batches);
    }

    public function test_details_use_their_own_strong_ids_and_the_same_rules_as_entries(): void
    {
        $statement = B::statement([['amount' => 20000, 'date' => '2026-01-20', 'ref' => 'B-8', 'details' => [
            ['amount' => 10000, 'e2e' => 'E2E-A'], ['amount' => 10000, 'e2e' => 'E2E-B'],
        ]]]);
        $lines = [B::line(41, 10000, '2026-01-20', ['e2e' => ['E2E-B']]), B::line(42, 10000, '2026-01-20', ['e2e' => ['E2E-A']])];

        $result = ReconcileEngine::match(B::input([$statement], $lines));

        // Dwa identyczne szczegóły i dwie identyczne linie: bez identyfikatorów byłaby to grupa niejednoznaczna.
        $this->assertSame(
            [[B::identity($statement, 0, 0), 42, 'strong_id'], [B::identity($statement, 0, 1), 41, 'strong_id']],
            array_map(static fn(array $p): array => [$p['bankIdentity'], $p['ledgerLineId'], $p['basis']], $result->pairs)
        );
        $this->assertSame('batch_complete', $result->batches[0]['state']);
    }

    public function test_identical_details_without_identifiers_stay_ambiguous_and_the_batch_is_not_collapsed(): void
    {
        $statement = B::statement([['amount' => 20000, 'date' => '2026-01-20', 'details' => [['amount' => 10000], ['amount' => 10000]]]]);
        $lines = [B::line(41, 10000, '2026-01-20'), B::line(42, 10000, '2026-01-20')];

        $result = ReconcileEngine::match(B::input([$statement], $lines));

        $this->assertSame([], $result->pairs);
        $this->assertSame([['bankIdentities' => [B::identity($statement, 0, 0), B::identity($statement, 0, 1)], 'ledgerLineIds' => [41, 42]]], $result->ambiguous);
        $this->assertSame([], $result->missingInLedger);
        $this->assertSame([], $result->batches);
    }

    public function test_decision_on_a_detail_is_confirmed_and_puts_the_entry_into_detail_mode(): void
    {
        $statement = B::statement([self::batch()]);
        $accept = B::assignment(8, 'accept', B::identity($statement, 0, 1), [[42, -15000, '2026-01-10']]);

        $result = ReconcileEngine::match(B::input([$statement], [B::line(42, -15000, '2026-01-10'), B::line(43, -30000, '2026-01-10')], ['assignments' => [$accept]]));

        // Wpis nie paruje się już jako całość z linią −300,00: jeden z jego szczegółów jest związany decyzją.
        $this->assertSame([[B::identity($statement, 0, 1), 'detail', 'confirmed', 8]], array_map(static fn(array $p): array => [$p['bankIdentity'], $p['level'], $p['state'], $p['decisionId']], $result->pairs));
        $this->assertSame('batch_partial', $result->batches[0]['state']);
        $this->assertSame([43], array_column($result->missingInStatement, 'ledgerLineId'));
    }

    public function test_decisions_on_two_details_of_one_batch_both_hold(): void
    {
        $statement = B::statement([self::batch()]);
        $assignments = [
            B::assignment(8, 'accept', B::identity($statement, 0, 1), [[42, -15000, '2026-01-10']]),
            B::assignment(9, 'manual_pair', B::identity($statement, 0, 0), [[41, -10000, '2026-01-25']]),
        ];
        $lines = [B::line(41, -10000, '2026-01-25'), B::line(42, -15000, '2026-01-10'), B::line(43, -5000, '2026-01-10')];

        $result = ReconcileEngine::match(B::input([$statement], $lines, ['assignments' => $assignments]));

        $this->assertSame([], $result->conflicts);
        $this->assertSame(
            [[41, 'confirmed', 9], [42, 'confirmed', 8], [43, 'proposed', null]],
            array_map(static fn(array $p): array => [$p['ledgerLineId'], $p['state'], $p['decisionId']], $result->pairs)
        );
        $this->assertSame('batch_complete', $result->batches[0]['state']);
    }

    public function test_decision_on_the_whole_entry_after_a_decision_on_its_detail_is_competing(): void
    {
        $statement = B::statement([self::batch()]);
        $assignments = [
            B::assignment(8, 'accept', B::identity($statement, 0, 1), [[42, -15000, '2026-01-10']]),
            B::assignment(9, 'manual_pair', B::identity($statement, 0), [[43, -30000, '2026-01-10']]),
        ];
        $lines = [B::line(42, -15000, '2026-01-10'), B::line(43, -30000, '2026-01-10')];

        $result = ReconcileEngine::match(B::input([$statement], $lines, ['assignments' => $assignments]));

        $this->assertSame([[42, 8]], array_map(static fn(array $p): array => [$p['ledgerLineId'], $p['decisionId']], $result->pairs));
        $this->assertSame([['competing_assignment', 9]], array_map(static fn(array $c): array => [$c['type'], $c['decisionId']], $result->conflicts));
    }

    public function test_decision_on_a_detail_of_a_batch_that_does_not_add_up_is_stale(): void
    {
        $broken = self::batch();
        $broken['details'][2]['amount'] = -4999;
        $statement = B::statement([$broken]);
        $accept = B::assignment(8, 'accept', B::identity($statement, 0, 1), [[42, -15000, '2026-01-10']]);

        $result = ReconcileEngine::match(B::input([$statement], [B::line(42, -15000, '2026-01-10')], ['assignments' => [$accept]]));

        $this->assertSame([], $result->pairs);
        $this->assertSame(['stale_assignment'], array_column($result->conflicts, 'type'));
    }

    public function test_uzg59_unlinked_notification_changes_neither_pairing_nor_bridge(): void
    {
        $statements = CamtParser::parse((string) file_get_contents(self::FIXTURES . 'camt053_v08_january.xml'))->document->statements;
        $lines = [B::line(41, 12000, '2026-01-05'), B::line(42, 35000, '2026-01-20'), B::line(43, 60000, '2026-01-21')];
        $options = ['ledgerBalance' => 172000];
        $without = ReconcileEngine::match(B::input($statements, $lines, $options))->toArray();

        // Awizo o innej kwocie niż wpis zbiorczy: brak trafienia, wyciągi bez zmian.
        $notification = B::statement([['ref' => 'B-0008', 'ntryRef' => 'N-0008', 'amount' => 60100, 'date' => '2026-01-20',
            'details' => [['amount' => 35000], ['amount' => 25100]]]], ['id' => 'NTF-X', 'opening' => null]);
        $linked = CamtDetailLinker::link($statements, [$notification]);

        $this->assertSame(['no_match'], array_column($linked->unlinked, 'reason'));
        $this->assertSame($without, ReconcileEngine::match(B::input($linked->statements, $lines, $options))->toArray());
        $this->assertSame([41, 43], array_column($without['pairs'], 'ledgerLineId'));
        $this->assertNotNull($without['bridge']);
    }

    public function test_linked_notification_lets_the_collective_entry_pair_by_details(): void
    {
        $statements = CamtParser::parse((string) file_get_contents(self::FIXTURES . 'camt053_v08_january.xml'))->document->statements;
        $notifications = CamtParser::parse((string) file_get_contents(self::FIXTURES . 'camt054_v08_batch.xml'))->document->statements;
        $linked = CamtDetailLinker::link($statements, $notifications)->statements;
        $lines = [B::line(42, 35000, '2026-01-20'), B::line(43, 25000, '2026-01-21')];

        $before = ReconcileEngine::match(B::input($statements, $lines));
        $after = ReconcileEngine::match(B::input($linked, $lines));

        $this->assertSame([], $before->pairs);
        $this->assertSame([[B::identity($linked[0], 7, 0), 42], [B::identity($linked[0], 7, 1), 43]], array_map(static fn(array $p): array => [$p['bankIdentity'], $p['ledgerLineId']], $after->pairs));
        $this->assertSame('batch_complete', $after->batches[0]['state']);
    }
}
