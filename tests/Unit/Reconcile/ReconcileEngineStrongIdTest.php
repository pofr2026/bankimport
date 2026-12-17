<?php

namespace BankImport\Tests\Unit\Reconcile;

use BankImport\Reconcile\ReconcileEngine;
use BankImport\Tests\Support\MatchInputBuilder as B;
use PHPUnit\Framework\TestCase;

/**
 * Silne identyfikatory i ich konflikty (docs/specs/tryb-uzgadniaj.md §7.3, §7.4, §9.1):
 * kryteria UZG-34, UZG-35 (poza `stale_assignment`, patrz ReconcileEngineAssignmentTest)
 * i UZG-54. Silny identyfikator nigdy nie uchyla warunków R1–R7.
 */
class ReconcileEngineStrongIdTest extends TestCase
{
    private const RF = 'RF18 5390 0754 7034';

    /** Wpływ z jednym szczegółem niosącym referencję strukturalną (po decyzji §12.5). */
    private static function inflow(int $amount, string $date = '2026-01-05', array $o = []): array
    {
        return $o + ['amount' => $amount, 'date' => $date, 'ref' => 'B-1', 'details' => [['amount' => $amount, 'structuredRef' => self::RF]]];
    }

    public function test_matching_strong_id_with_all_attributes_equal_is_a_strong_id_pair(): void
    {
        $statement = B::statement([self::inflow(12000)]);

        $result = ReconcileEngine::match(B::input([$statement], [B::line(41, 12000, '2026-01-05', ['structuredRefs' => ['rf18539007547034']])]));

        $this->assertSame(
            [['bankIdentity' => B::identity($statement, 0), 'level' => 'entry', 'ledgerLineId' => 41, 'basis' => 'strong_id',
                'state' => 'proposed', 'strongIdType' => 'structured_ref', 'decisionId' => null]],
            $result->pairs
        );
    }

    public function test_uzg34_strong_id_resolves_ambiguity_when_it_points_at_exactly_one_pair(): void
    {
        $statement = B::statement([['amount' => 7500, 'date' => '2026-01-14', 'ref' => 'B-6'], ['amount' => 7500, 'date' => '2026-01-14', 'ref' => 'B-7']]);
        $lines = [B::line(51, 7500, '2026-01-14'), B::line(52, 7500, '2026-01-14', ['ref' => 'B-7'])];

        $result = ReconcileEngine::match(B::input([$statement], $lines));

        // Para z identyfikatorem zdjęta, reszta grupy policzona od nowa: zostaje jedna pozycja i jedna linia.
        $this->assertSame(
            [[B::identity($statement, 0), 51, 'attributes', null], [B::identity($statement, 1), 52, 'strong_id', 'acct_svcr_ref']],
            array_map(static fn(array $p): array => [$p['bankIdentity'], $p['ledgerLineId'], $p['basis'], $p['strongIdType']], $result->pairs)
        );
        $this->assertSame([], $result->ambiguous);
    }

    public function test_uzg34_rest_of_the_group_stays_ambiguous_after_the_strong_pair_is_taken(): void
    {
        $twin = ['amount' => 7500, 'date' => '2026-01-14'];
        $statement = B::statement([$twin + ['ref' => 'B-6'], $twin + ['ref' => 'B-7'], $twin + ['ref' => 'B-8']]);
        $lines = [B::line(51, 7500, '2026-01-14'), B::line(52, 7500, '2026-01-14', ['ref' => 'B-7']), B::line(53, 7500, '2026-01-14')];

        $result = ReconcileEngine::match(B::input([$statement], $lines));

        $this->assertSame([52], array_column($result->pairs, 'ledgerLineId'));
        $this->assertSame(
            [['bankIdentities' => [B::identity($statement, 0), B::identity($statement, 2)], 'ledgerLineIds' => [51, 53]]],
            $result->ambiguous
        );
    }

    public function test_uzg34_strong_id_pointing_at_two_pairs_resolves_nothing(): void
    {
        // Pozycja zgadza się referencją banku z jedną linią i EndToEndId z drugą: brak jednej wskazanej pary.
        $statement = B::statement([['amount' => 7500, 'date' => '2026-01-14', 'details' => [['amount' => 7500, 'e2e' => 'E2E-1', 'structuredRef' => self::RF]]]]);
        $lines = [B::line(51, 7500, '2026-01-14', ['structuredRefs' => [self::RF]]), B::line(52, 7500, '2026-01-14', ['e2e' => ['E2E-1']])];

        $result = ReconcileEngine::match(B::input([$statement], $lines));

        $this->assertSame([], $result->pairs);
        $this->assertSame([[51, 52]], array_column($result->ambiguous, 'ledgerLineIds'));
    }

    public function test_placeholder_end_to_end_id_is_not_a_strong_id(): void
    {
        $statement = B::statement([['amount' => -25000, 'date' => '2026-01-08', 'details' => [['amount' => -25000, 'e2e' => 'NOTPROVIDED']]]]);
        $lines = [B::line(51, -25000, '2026-01-08', ['e2e' => ['NOTPROVIDED']]), B::line(52, -25000, '2026-01-08', ['e2e' => ['notprovided']])];

        $result = ReconcileEngine::match(B::input([$statement], $lines));

        $this->assertSame([], $result->pairs);
        $this->assertSame([], $result->conflicts);
        $this->assertSame([[51, 52]], array_column($result->ambiguous, 'ledgerLineIds'));
    }

    public function test_uzg35_uzg54_matching_id_with_different_amount_is_a_conflict_with_delta(): void
    {
        // Nadpłata: wpływ 120,00 z referencją faktury na 100,00 (§9.1, wiersz 1).
        $statement = B::statement([self::inflow(12000)]);

        $result = ReconcileEngine::match(B::input([$statement], [B::line(41, 10000, '2026-01-05', ['structuredRefs' => [self::RF]])]));

        $this->assertSame([], $result->pairs);
        $this->assertSame(
            [['type' => 'strong_id_attribute_mismatch', 'bankIdentities' => [B::identity($statement, 0)], 'ledgerLineIds' => [41],
                'attribute' => 'amount', 'deltaMinor' => 2000, 'decisionId' => null]],
            $result->conflicts
        );
        // Obie strony są widoczne w konflikcie, więc nie powtarzają się w brakach.
        $this->assertSame([], $result->missingInLedger);
        $this->assertSame([], $result->missingInStatement);
    }

    public function test_uzg35_matching_id_with_opposite_sign_is_a_conflict(): void
    {
        $statement = B::statement([self::inflow(12000)]);

        $result = ReconcileEngine::match(B::input([$statement], [B::line(41, -12000, '2026-01-05', ['structuredRefs' => [self::RF]])]));

        $this->assertSame([], $result->pairs);
        $this->assertSame(['strong_id_attribute_mismatch', 'sign', null], [$result->conflicts[0]['type'], $result->conflicts[0]['attribute'], $result->conflicts[0]['deltaMinor']]);
    }

    public function test_uzg35_matching_id_on_line_of_another_currency_account_or_entity_is_a_conflict(): void
    {
        foreach (['currency' => ['currency' => 'EUR'], 'account' => ['accountId' => 8], 'entity' => ['entity' => 2]] as $attribute => $difference) {
            $statement = B::statement([self::inflow(12000)]);
            $line = B::line(41, 12000, '2026-01-05', $difference + ['structuredRefs' => [self::RF]]);

            $result = ReconcileEngine::match(B::input([$statement], [$line]));

            $this->assertSame([], $result->pairs, $attribute);
            $this->assertSame(['strong_id_attribute_mismatch', $attribute], [$result->conflicts[0]['type'], $result->conflicts[0]['attribute']], $attribute);
            $this->assertSame([], $result->excluded, $attribute);
        }
    }

    public function test_uzg35_matching_id_with_date_outside_window_is_a_conflict(): void
    {
        $statement = B::statement([self::inflow(12000, '2026-01-05')]);

        $result = ReconcileEngine::match(B::input([$statement], [B::line(41, 12000, '2026-01-20', ['structuredRefs' => [self::RF]])]));

        $this->assertSame([], $result->pairs);
        $this->assertSame(
            [['type' => 'strong_id_date_outside_window', 'bankIdentities' => [B::identity($statement, 0)], 'ledgerLineIds' => [41],
                'attribute' => null, 'deltaMinor' => null, 'decisionId' => null]],
            $result->conflicts
        );
    }

    public function test_uzg35_same_bank_reference_on_two_bank_positions_bars_both_even_from_attribute_pairing(): void
    {
        // Tylko referencja banku musi być niepowtarzalna; EndToEndId i referencja strukturalna
        // mogą się powtarzać (P13, ReconcileEngineRepeatedIdTest).
        $statement = B::statement([['amount' => 12000, 'date' => '2026-01-05', 'ref' => 'B-1'], ['amount' => 9000, 'date' => '2026-01-06', 'ref' => 'B-1']]);
        $lines = [B::line(41, 12000, '2026-01-05'), B::line(42, 9000, '2026-01-06', ['ref' => 'B-1'])];

        $result = ReconcileEngine::match(B::input([$statement], $lines));

        $this->assertSame([], $result->pairs);
        $this->assertSame(
            [['type' => 'strong_id_duplicate_bank', 'bankIdentities' => [B::identity($statement, 0), B::identity($statement, 1)], 'ledgerLineIds' => [],
                'attribute' => 'acct_svcr_ref', 'deltaMinor' => null, 'decisionId' => null]],
            $result->conflicts
        );
        $this->assertSame([41, 42], array_column($result->missingInStatement, 'ledgerLineId'));
    }

    public function test_uzg35_same_bank_reference_on_two_ledger_lines_bars_both(): void
    {
        $statement = B::statement([['amount' => 12000, 'date' => '2026-01-05', 'ref' => 'B-1']]);
        $lines = [B::line(41, 12000, '2026-01-05', ['ref' => 'B-1']), B::line(42, 12000, '2026-01-06', ['ref' => 'B-1'])];

        $result = ReconcileEngine::match(B::input([$statement], $lines));

        $this->assertSame([], $result->pairs);
        $this->assertSame([], $result->ambiguous);
        $this->assertSame(
            [['type' => 'strong_id_duplicate_ledger', 'bankIdentities' => [], 'ledgerLineIds' => [41, 42],
                'attribute' => 'acct_svcr_ref', 'deltaMinor' => null, 'decisionId' => null]],
            $result->conflicts
        );
        $this->assertSame([B::identity($statement, 0)], array_column($result->missingInLedger, 'bankIdentity'));
    }

    public function test_uzg35_contradicting_ids_exclude_an_attribute_candidate_and_mark_both_sides(): void
    {
        $statement = B::statement([['amount' => 12000, 'date' => '2026-01-05', 'ref' => 'B-1']]);

        $result = ReconcileEngine::match(B::input([$statement], [B::line(41, 12000, '2026-01-05', ['ref' => 'B-9'])]));

        $this->assertSame([], $result->pairs);
        $this->assertSame([], $result->conflicts);
        $this->assertSame(['strong_id_contradiction'], $result->missingInLedger[0]['flags']);
        $this->assertSame([['ledgerLineId' => 41, 'amountMinor' => 12000, 'flags' => ['strong_id_contradiction']]], $result->missingInStatement);
    }

    public function test_uzg35_contradiction_removes_only_that_candidate(): void
    {
        $statement = B::statement([['amount' => 12000, 'date' => '2026-01-05', 'ref' => 'B-1']]);
        $lines = [B::line(41, 12000, '2026-01-05', ['ref' => 'B-9']), B::line(42, 12000, '2026-01-05')];

        $result = ReconcileEngine::match(B::input([$statement], $lines));

        $this->assertSame([42], array_column($result->pairs, 'ledgerLineId'));
        $this->assertSame([41], array_column($result->missingInStatement, 'ledgerLineId'));
    }

    public function test_conflict_takes_both_sides_out_of_other_candidates(): void
    {
        // Nadpłata z referencją oraz druga linia o kwocie wpisu: silnik nie „ratuje” pary obok konfliktu.
        $statement = B::statement([self::inflow(12000)]);
        $lines = [B::line(41, 10000, '2026-01-05', ['structuredRefs' => [self::RF]]), B::line(42, 12000, '2026-01-05')];

        $result = ReconcileEngine::match(B::input([$statement], $lines));

        $this->assertSame([], $result->pairs);
        $this->assertSame(['strong_id_attribute_mismatch'], array_column($result->conflicts, 'type'));
        $this->assertSame([42], array_column($result->missingInStatement, 'ledgerLineId'));
    }

    public function test_uzg54_overpayment_without_strong_id_shows_both_sides_as_missing(): void
    {
        // §9.1, wiersz 2: linia +100,00 bez identyfikatora; moduł nie sugeruje związku.
        $statement = B::statement([self::inflow(12000)]);

        $result = ReconcileEngine::match(B::input([$statement], [B::line(41, 10000, '2026-01-05')]));

        $this->assertSame([], $result->pairs);
        $this->assertSame([], $result->conflicts);
        $this->assertSame([12000], array_column($result->missingInLedger, 'amountMinor'));
        $this->assertSame([10000], array_column($result->missingInStatement, 'amountMinor'));
    }

    public function test_uzg54_after_correction_to_one_line_it_is_an_ordinary_pair(): void
    {
        // §9.1, wiersz 3: człowiek poprawił linię na +120,00.
        $statement = B::statement([self::inflow(12000)]);

        $result = ReconcileEngine::match(B::input([$statement], [B::line(41, 12000, '2026-01-05', ['structuredRefs' => [self::RF]])]));

        $this->assertSame([41], array_column($result->pairs, 'ledgerLineId'));
        $this->assertSame([], $result->conflicts);
    }

    public function test_uzg54_engine_never_joins_two_lines_for_one_entry_on_its_own(): void
    {
        // §9.1, wiersz 4: dwie linie +100,00 i +20,00; łączy je dopiero decyzja manual_group.
        $statement = B::statement([['amount' => 12000, 'date' => '2026-01-05', 'ref' => 'B-1']]);

        $result = ReconcileEngine::match(B::input([$statement], [B::line(41, 10000, '2026-01-05'), B::line(42, 2000, '2026-01-05')]));

        $this->assertSame([], $result->pairs);
        $this->assertSame([], $result->ambiguous);
        $this->assertSame([12000], array_column($result->missingInLedger, 'amountMinor'));
        $this->assertSame([41, 42], array_column($result->missingInStatement, 'ledgerLineId'));
    }
}
