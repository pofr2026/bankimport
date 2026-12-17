<?php

namespace BankImport\Tests\Unit\Reconcile;

use BankImport\Reconcile\CanonicalStatement;
use BankImport\Reconcile\LedgerLine;
use BankImport\Reconcile\MatchResult;
use BankImport\Reconcile\ReconcileEngine;
use BankImport\Reconcile\StrongIds;
use BankImport\Tests\Support\MatchInputBuilder as B;
use PHPUnit\Framework\TestCase;

/**
 * Identyfikatory, które uczciwie się powtarzają (docs/specs/tryb-uzgadniaj.md §7.4,
 * decyzja P13 z §16a, kryteria P13-1 do P13-8 z §20): `EndToEndId` stałego zlecenia
 * i referencja strukturalna faktury płaconej w ratach. Powtórzenie zawęża kandydatów,
 * a o parze decydują atrybuty R1–R7; `AcctSvcrRef` musi pozostać niepowtarzalny.
 */
class ReconcileEngineRepeatedIdTest extends TestCase
{
    private const RF = 'RF18 5390 0754 7034';
    private const OTHER_RF = 'RF45 0000 0000 0000 0001';
    private const E2E = 'DA-MIETE-0007';
    private const MANY = 6000;
    private const MANY_SECONDS = 5.0;
    private const QUARTER = ['to' => '2026-03-31'];
    private const QUARTER_RULES = ['periodTo' => '2026-03-31'];

    /** Pozycja banku z jednym szczegółem niosącym identyfikatory. */
    private static function entry(int $amount, string $date, string $bankRef, array $ids): array
    {
        return ['amount' => $amount, 'date' => $date, 'ref' => $bankRef, 'details' => [$ids + ['amount' => $amount]]];
    }

    /** @return list<array{0: string, 1: int, 2: string, 3: ?string}> */
    private static function pairs(MatchResult $result): array
    {
        return array_map(static fn(array $p): array => [$p['bankIdentity'], $p['ledgerLineId'], $p['basis'], $p['strongIdType']], $result->pairs);
    }

    /** Trzy miesiące stałego zlecenia: te same kwoty, ten sam `EndToEndId`, daty co miesiąc. */
    private static function standingOrder(): CanonicalStatement
    {
        return B::statement([
            self::entry(-150000, '2026-01-05', 'B-1', ['e2e' => self::E2E]),
            self::entry(-150000, '2026-02-05', 'B-2', ['e2e' => self::E2E]),
            self::entry(-150000, '2026-03-05', 'B-3', ['e2e' => self::E2E]),
        ], self::QUARTER);
    }

    public function test_p13_standing_order_with_the_same_end_to_end_id_pairs_month_by_month(): void
    {
        $statement = self::standingOrder();
        $lines = [
            B::line(41, -150000, '2026-01-05', ['e2e' => [self::E2E]]),
            B::line(42, -150000, '2026-02-04', ['e2e' => [self::E2E]]),
            B::line(43, -150000, '2026-03-06', ['e2e' => [self::E2E]]),
        ];

        $result = ReconcileEngine::match(B::input([$statement], $lines, self::QUARTER_RULES));

        $this->assertSame([], $result->conflicts);
        $this->assertSame([], $result->ambiguous);
        $this->assertSame(
            [
                [B::identity($statement, 0), 41, 'strong_id', 'end_to_end_id'],
                [B::identity($statement, 1), 42, 'strong_id', 'end_to_end_id'],
                [B::identity($statement, 2), 43, 'strong_id', 'end_to_end_id'],
            ],
            self::pairs($result)
        );
    }

    public function test_p13_standing_order_pairs_by_attributes_when_the_lines_carry_no_identifier(): void
    {
        $statement = self::standingOrder();
        $lines = [B::line(41, -150000, '2026-01-05'), B::line(42, -150000, '2026-02-04'), B::line(43, -150000, '2026-03-06')];

        $result = ReconcileEngine::match(B::input([$statement], $lines, self::QUARTER_RULES));

        $this->assertSame([], $result->conflicts);
        $this->assertSame(
            [
                [B::identity($statement, 0), 41, 'attributes', null],
                [B::identity($statement, 1), 42, 'attributes', null],
                [B::identity($statement, 2), 43, 'attributes', null],
            ],
            self::pairs($result)
        );
    }

    public function test_p13_next_months_line_with_the_same_identifier_is_in_transit_not_a_conflict(): void
    {
        // Wczytany tylko styczeń; klej podał też linię lutową (zakres linii wykracza poza okres, §8).
        $statement = B::statement([self::entry(-150000, '2026-01-28', 'B-1', ['e2e' => self::E2E])]);
        $lines = [B::line(41, -150000, '2026-01-28', ['e2e' => [self::E2E]]), B::line(42, -150000, '2026-02-05', ['e2e' => [self::E2E]])];

        $result = ReconcileEngine::match(B::input([$statement], $lines));

        $this->assertSame([], $result->conflicts);
        $this->assertSame([[B::identity($statement, 0), 41, 'strong_id', 'end_to_end_id']], self::pairs($result));
        $this->assertSame([42], array_column($result->inTransit, 'ledgerLineId'));
    }

    public function test_p13_instalments_with_the_same_structured_reference_pair_by_amount(): void
    {
        $statement = B::statement([
            self::entry(6000, '2026-01-05', 'B-1', ['structuredRef' => self::RF]),
            self::entry(4000, '2026-01-07', 'B-2', ['structuredRef' => self::RF]),
        ]);
        $lines = [B::line(41, 6000, '2026-01-05', ['structuredRefs' => [self::RF]]), B::line(42, 4000, '2026-01-07', ['structuredRefs' => [self::RF]])];

        $result = ReconcileEngine::match(B::input([$statement], $lines));

        $this->assertSame([], $result->conflicts);
        $this->assertSame([], $result->ambiguous);
        $this->assertSame(
            [[B::identity($statement, 0), 41, 'strong_id', 'structured_ref'], [B::identity($statement, 1), 42, 'strong_id', 'structured_ref']],
            self::pairs($result)
        );
    }

    public function test_p13_instalments_in_one_batch_pair_on_the_detail_level(): void
    {
        $statement = B::statement([['amount' => 10000, 'date' => '2026-01-05', 'ref' => 'B-1', 'details' => [
            ['amount' => 6000, 'structuredRef' => self::RF],
            ['amount' => 4000, 'structuredRef' => self::RF],
        ]]]);
        $lines = [B::line(41, 6000, '2026-01-05', ['structuredRefs' => [self::RF]]), B::line(42, 4000, '2026-01-05', ['structuredRefs' => [self::RF]])];

        $result = ReconcileEngine::match(B::input([$statement], $lines));

        $this->assertSame([], $result->conflicts);
        $this->assertSame(
            [[B::identity($statement, 0, 0), 41, 'strong_id', 'structured_ref'], [B::identity($statement, 0, 1), 42, 'strong_id', 'structured_ref']],
            self::pairs($result)
        );
        $this->assertSame(['batch_complete'], array_column($result->batches, 'state'));
    }

    public function test_p13_two_identical_instalments_are_ambiguous_and_never_paired(): void
    {
        $statement = B::statement([
            self::entry(5000, '2026-01-05', 'B-1', ['structuredRef' => self::RF]),
            self::entry(5000, '2026-01-05', 'B-2', ['structuredRef' => self::RF]),
        ]);
        $lines = [B::line(41, 5000, '2026-01-05', ['structuredRefs' => [self::RF]]), B::line(42, 5000, '2026-01-05', ['structuredRefs' => [self::RF]])];

        $result = ReconcileEngine::match(B::input([$statement], $lines));

        $this->assertSame([], $result->pairs);
        $this->assertSame([], $result->conflicts);
        $this->assertSame(
            [['bankIdentities' => [B::identity($statement, 0), B::identity($statement, 1)], 'ledgerLineIds' => [41, 42]]],
            $result->ambiguous
        );
        $this->assertSame([], $result->missingInLedger);
        $this->assertSame([], $result->missingInStatement);
    }

    public function test_p13_reference_on_two_ledger_lines_pairs_the_one_that_matches_by_attributes(): void
    {
        $statement = B::statement([self::entry(12000, '2026-01-05', 'B-1', ['structuredRef' => self::RF])]);
        $lines = [B::line(41, 12000, '2026-01-05', ['structuredRefs' => [self::RF]]), B::line(42, 8000, '2026-01-20', ['structuredRefs' => [self::RF]])];

        $result = ReconcileEngine::match(B::input([$statement], $lines));

        $this->assertSame([], $result->conflicts);
        $this->assertSame([[B::identity($statement, 0), 41, 'strong_id', 'structured_ref']], self::pairs($result));
        $this->assertSame([42], array_column($result->missingInStatement, 'ledgerLineId'));
    }

    public function test_p13_two_ledger_lines_with_the_reference_matching_one_position_are_ambiguous(): void
    {
        $statement = B::statement([self::entry(12000, '2026-01-05', 'B-1', ['structuredRef' => self::RF])]);
        $lines = [B::line(41, 12000, '2026-01-05', ['structuredRefs' => [self::RF]]), B::line(42, 12000, '2026-01-06', ['structuredRefs' => [self::RF]])];

        $result = ReconcileEngine::match(B::input([$statement], $lines));

        $this->assertSame([], $result->pairs);
        $this->assertSame([], $result->conflicts);
        $this->assertSame([['bankIdentities' => [B::identity($statement, 0)], 'ledgerLineIds' => [41, 42]]], $result->ambiguous);
    }

    public function test_p13_repeated_identifier_prefers_the_line_that_carries_it_over_a_line_without_one(): void
    {
        $statement = B::statement([
            self::entry(6000, '2026-01-05', 'B-1', ['structuredRef' => self::RF]),
            self::entry(4000, '2026-01-07', 'B-2', ['structuredRef' => self::RF]),
        ]);
        $lines = [B::line(41, 6000, '2026-01-05'), B::line(42, 6000, '2026-01-05', ['structuredRefs' => [self::RF]]), B::line(43, 4000, '2026-01-07')];

        $result = ReconcileEngine::match(B::input([$statement], $lines));

        $this->assertSame(
            [[B::identity($statement, 0), 42, 'strong_id', 'structured_ref'], [B::identity($statement, 1), 43, 'attributes', null]],
            self::pairs($result)
        );
        $this->assertSame([41], array_column($result->missingInStatement, 'ledgerLineId'));
    }

    public function test_p13_repeated_identifier_never_pairs_with_a_line_carrying_another_one(): void
    {
        $statement = B::statement([
            self::entry(6000, '2026-01-05', 'B-1', ['structuredRef' => self::RF]),
            self::entry(4000, '2026-01-07', 'B-2', ['structuredRef' => self::RF]),
        ]);
        $lines = [B::line(41, 6000, '2026-01-05', ['structuredRefs' => [self::OTHER_RF]]), B::line(42, 4000, '2026-01-07')];

        $result = ReconcileEngine::match(B::input([$statement], $lines));

        $this->assertSame([[B::identity($statement, 1), 42, 'attributes', null]], self::pairs($result));
        $this->assertSame([['strong_id_contradiction']], array_column($result->missingInLedger, 'flags'));
        $this->assertSame([41], array_column($result->missingInStatement, 'ledgerLineId'));
    }

    public function test_p13_repeated_identifier_with_no_attribute_match_leaves_both_sides_missing_without_conflict(): void
    {
        // Identyfikator powtórzony nie wskazuje jednej operacji, więc niezgodna kwota nie jest konfliktem (inaczej niż w §9.1).
        $statement = B::statement([
            self::entry(6000, '2026-01-05', 'B-1', ['structuredRef' => self::RF]),
            self::entry(12000, '2026-01-07', 'B-2', ['structuredRef' => self::RF]),
        ]);
        $lines = [B::line(41, 6000, '2026-01-05', ['structuredRefs' => [self::RF]]), B::line(42, 4000, '2026-01-07', ['structuredRefs' => [self::RF]])];

        $result = ReconcileEngine::match(B::input([$statement], $lines));

        $this->assertSame([], $result->conflicts);
        $this->assertSame([[B::identity($statement, 0), 41, 'strong_id', 'structured_ref']], self::pairs($result));
        $this->assertSame([12000], array_column($result->missingInLedger, 'amountMinor'));
        $this->assertSame([42], array_column($result->missingInStatement, 'ledgerLineId'));
    }

    public function test_p13_identifier_repeated_on_the_bank_side_pairs_with_a_line_without_one(): void
    {
        // Dawniej oba wpisy trafiały do `strong_id_duplicate_bank` i żaden się nie parował.
        $statement = B::statement([
            self::entry(12000, '2026-01-05', 'B-1', ['e2e' => 'E2E-1']),
            self::entry(9000, '2026-01-06', 'B-2', ['e2e' => 'E2E-1']),
        ]);
        $lines = [B::line(41, 12000, '2026-01-05'), B::line(42, 9000, '2026-01-06', ['e2e' => ['E2E-1']])];

        $result = ReconcileEngine::match(B::input([$statement], $lines));

        $this->assertSame([], $result->conflicts);
        $this->assertSame(
            [[B::identity($statement, 0), 41, 'attributes', null], [B::identity($statement, 1), 42, 'strong_id', 'end_to_end_id']],
            self::pairs($result)
        );
    }

    public function test_p13_duplicated_bank_reference_is_still_a_conflict_even_when_the_positions_share_a_repeatable_identifier(): void
    {
        $statement = B::statement([
            self::entry(12000, '2026-01-05', 'B-1', ['structuredRef' => self::RF]),
            self::entry(9000, '2026-01-06', 'B-1', ['structuredRef' => self::RF]),
        ]);
        $lines = [B::line(41, 12000, '2026-01-05'), B::line(42, 9000, '2026-01-06', ['structuredRefs' => [self::RF]])];

        $result = ReconcileEngine::match(B::input([$statement], $lines));

        $this->assertSame([], $result->pairs);
        $this->assertSame(
            [['type' => 'strong_id_duplicate_bank', 'bankIdentities' => [B::identity($statement, 0), B::identity($statement, 1)], 'ledgerLineIds' => [],
                'attribute' => 'acct_svcr_ref', 'deltaMinor' => null, 'decisionId' => null]],
            $result->conflicts
        );
        $this->assertSame([41, 42], array_column($result->missingInStatement, 'ledgerLineId'));
    }

    public function test_p13_every_kind_is_either_unique_or_repeatable(): void
    {
        $this->assertSame(StrongIds::KINDS_BY_PRIORITY, array_merge(StrongIds::UNIQUE_KINDS, StrongIds::REPEATABLE_KINDS));
    }

    public function test_p13_matching_identifier_on_a_line_of_another_account_is_still_a_conflict(): void
    {
        // Linie innego rachunku nie liczą się do powtórzeń: identyfikator na jednej pozycji i jednej
        // własnej linii nadal wskazuje operację, a jego obecność na obcym rachunku jest konfliktem.
        $statement = B::statement([self::entry(12000, '2026-01-05', 'B-1', ['structuredRef' => self::RF])]);
        $lines = [B::line(41, 12000, '2026-01-05', ['structuredRefs' => [self::RF]]), B::line(42, 12000, '2026-01-05', ['accountId' => 8, 'structuredRefs' => [self::RF]])];

        $result = ReconcileEngine::match(B::input([$statement], $lines));

        $this->assertSame([], $result->pairs);
        $this->assertSame([['strong_id_attribute_mismatch', 'account', [42]]], array_map(
            static fn(array $c): array => [$c['type'], $c['attribute'], $c['ledgerLineIds']],
            $result->conflicts
        ));
    }

    public function test_p13_unique_identifier_with_another_amount_is_still_a_conflict(): void
    {
        // Strażnik §9.1: identyfikator na jednej pozycji i jednej linii nadal wskazuje operację.
        $statement = B::statement([self::entry(12000, '2026-01-05', 'B-1', ['e2e' => self::E2E])]);

        $result = ReconcileEngine::match(B::input([$statement], [B::line(41, 10000, '2026-01-05', ['e2e' => [self::E2E]])]));

        $this->assertSame([], $result->pairs);
        $this->assertSame([['strong_id_attribute_mismatch', 'amount', 2000]], array_map(
            static fn(array $c): array => [$c['type'], $c['attribute'], $c['deltaMinor']],
            $result->conflicts
        ));
    }

    /** Dwie raty z tą samą RF, każda z własnym, niepowtórzonym `EndToEndId`. */
    private static function instalmentsWithOwnEndToEndIds(int $firstAmount, string $firstDate): CanonicalStatement
    {
        return B::statement([
            self::entry($firstAmount, $firstDate, 'B-1', ['structuredRef' => self::RF, 'e2e' => 'U-1']),
            self::entry(4000, '2026-01-07', 'B-2', ['structuredRef' => self::RF, 'e2e' => 'U-2']),
        ]);
    }

    /** @return list<array{0: string, 1: ?string, 2: ?int, 3: list<string>, 4: list<int>}> */
    private static function conflicts(MatchResult $result): array
    {
        return array_map(
            static fn(array $c): array => [$c['type'], $c['attribute'], $c['deltaMinor'], $c['bankIdentities'], $c['ledgerLineIds']],
            $result->conflicts
        );
    }

    public function test_g2_1_unique_lower_kind_still_identifies_when_the_higher_kind_is_repeated_amount(): void
    {
        // Nadpłata raty o 1,00: RF jest powtórzona, ale EndToEndId wskazuje dokładnie tę operację.
        $statement = self::instalmentsWithOwnEndToEndIds(6100, '2026-01-05');
        $ids = ['structuredRefs' => [self::RF]];
        $lines = [B::line(41, 6000, '2026-01-05', $ids + ['e2e' => ['U-1']]), B::line(42, 4000, '2026-01-07', $ids + ['e2e' => ['U-2']])];

        $result = ReconcileEngine::match(B::input([$statement], $lines));

        $this->assertSame([['strong_id_attribute_mismatch', 'amount', 100, [B::identity($statement, 0)], [41]]], self::conflicts($result));
        $this->assertSame([[B::identity($statement, 1), 42, 'strong_id', 'structured_ref']], self::pairs($result));
        $this->assertSame([], $result->missingInLedger);
        $this->assertSame([], $result->missingInStatement);
    }

    public function test_g2_1_unique_lower_kind_still_identifies_when_the_higher_kind_is_repeated_date(): void
    {
        $statement = self::instalmentsWithOwnEndToEndIds(6000, '2026-01-05');
        $ids = ['structuredRefs' => [self::RF]];
        $lines = [B::line(41, 6000, '2026-01-20', $ids + ['e2e' => ['U-1']]), B::line(42, 4000, '2026-01-07', $ids + ['e2e' => ['U-2']])];

        $result = ReconcileEngine::match(B::input([$statement], $lines));

        $this->assertSame([['strong_id_date_outside_window', null, null, [B::identity($statement, 0)], [41]]], self::conflicts($result));
        $this->assertSame([42], array_column($result->pairs, 'ledgerLineId'));
    }

    public function test_g2_1_unique_lower_kind_still_identifies_when_the_higher_kind_is_repeated_foreign_line(): void
    {
        $statement = self::instalmentsWithOwnEndToEndIds(6000, '2026-01-05');
        $ids = ['structuredRefs' => [self::RF]];
        $lines = [
            B::line(41, 6000, '2026-01-05', $ids),
            B::line(42, 4000, '2026-01-07', $ids),
            B::line(43, 6000, '2026-01-05', $ids + ['e2e' => ['U-1'], 'accountId' => 8]),
        ];

        $result = ReconcileEngine::match(B::input([$statement], $lines));

        $this->assertSame([['strong_id_attribute_mismatch', 'account', null, [B::identity($statement, 0)], [43]]], self::conflicts($result));
        $this->assertSame([42], array_column($result->pairs, 'ledgerLineId'));
    }

    public function test_g2_3_repeated_identifier_left_open_on_both_sides_is_flagged_on_both(): void
    {
        // Nadpłacona rata bez własnego identyfikatora: nie ma konfliktu (D31), ale obie strony niosą znak, że łączy je RF.
        $statement = B::statement([
            self::entry(6000, '2026-01-05', 'B-1', ['structuredRef' => self::RF]),
            self::entry(4100, '2026-01-07', 'B-2', ['structuredRef' => self::RF]),
        ]);
        $ids = ['structuredRefs' => [self::RF]];
        $lines = [B::line(41, 6000, '2026-01-05', $ids), B::line(42, 4000, '2026-01-07', $ids), B::line(43, 900, '2026-01-07')];

        $result = ReconcileEngine::match(B::input([$statement], $lines));

        $this->assertSame([], $result->conflicts);
        $this->assertSame([41], array_column($result->pairs, 'ledgerLineId'));
        $this->assertSame([[4100, ['strong_id_repeated_no_candidate']]], array_map(
            static fn(array $m): array => [$m['amountMinor'], $m['flags']],
            $result->missingInLedger
        ));
        $this->assertSame(
            [['ledgerLineId' => 42, 'amountMinor' => 4000, 'flags' => ['strong_id_repeated_no_candidate']], ['ledgerLineId' => 43, 'amountMinor' => 900, 'flags' => []]],
            $result->missingInStatement
        );
    }

    public function test_g2_3_repeated_identifier_open_on_one_side_only_is_not_flagged(): void
    {
        // Stałe zlecenie: linia następnego miesiąca czeka na swój wyciąg i nie jest niczym podejrzanym.
        $statement = B::statement([self::entry(-150000, '2026-01-28', 'B-1', ['e2e' => self::E2E])]);
        $lines = [B::line(41, -150000, '2026-01-28', ['e2e' => [self::E2E]]), B::line(42, -150000, '2026-02-05', ['e2e' => [self::E2E]])];

        $result = ReconcileEngine::match(B::input([$statement], $lines));

        $this->assertSame([['ledgerLineId' => 42, 'amountMinor' => -150000, 'flags' => []]], $result->inTransit);
    }

    public function test_p13_identifier_repeated_on_every_position_does_not_make_the_pass_quadratic(): void
    {
        // Bank, który wpisuje wszędzie tę samą wartość zamiast identyfikatora: pary po kwocie, koszt liniowy.
        $entries = [];
        $lines = [];
        for ($i = 0; $i < self::MANY; $i++) {
            $entries[] = self::entry(100 + $i, '2026-01-14', 'B-' . $i, ['e2e' => self::E2E]);
            $lines[] = B::line($i + 1, 100 + $i, '2026-01-14', ['e2e' => [self::E2E]]);
        }

        $start = hrtime(true);
        $result = ReconcileEngine::match(B::input([B::statement($entries)], $lines));
        $seconds = (hrtime(true) - $start) / 1e9;

        $this->assertCount(self::MANY, $result->pairs);
        $this->assertSame([], $result->conflicts);
        $this->assertLessThan(self::MANY_SECONDS, $seconds);
    }

    public function test_p13_result_does_not_depend_on_input_order(): void
    {
        foreach ($this->scenarios() as $name => [$entries, $lines, $statementOptions, $rules]) {
            $reference = ReconcileEngine::match(B::input([B::statement($entries, $statementOptions)], $lines, $rules));
            $this->assertNotSame([], $reference->pairs + $reference->ambiguous, $name);
            $this->assertSame(
                $reference->toArray(),
                ReconcileEngine::match(B::input([B::statement($entries, $statementOptions)], array_reverse($lines), $rules))->toArray(),
                $name
            );
            // Odwrócona kolejność wpisów zmienia tożsamości złożone tylko wtedy, gdy wpisy są nierozróżnialne;
            // tu każdy ma własną referencję banku, więc wynik musi być ten sam co do tożsamości.
            $reversed = ReconcileEngine::match(B::input([B::statement(array_reverse($entries), $statementOptions)], $lines, $rules));
            $this->assertSame(self::unordered($reference), self::unordered($reversed), $name);
        }
    }

    /** @return array<string, array{0: list<array<string, mixed>>, 1: list<LedgerLine>, 2: array<string, mixed>, 3: array<string, mixed>}> */
    private function scenarios(): array
    {
        $ids = ['structuredRefs' => [self::RF]];
        return [
            'standing order' => [
                [
                    self::entry(-150000, '2026-01-05', 'B-1', ['e2e' => self::E2E]),
                    self::entry(-150000, '2026-02-05', 'B-2', ['e2e' => self::E2E]),
                    self::entry(-150000, '2026-03-05', 'B-3', ['e2e' => self::E2E]),
                ],
                [
                    B::line(41, -150000, '2026-01-05', ['e2e' => [self::E2E]]),
                    B::line(42, -150000, '2026-02-04', ['e2e' => [self::E2E]]),
                    B::line(43, -150000, '2026-03-06', ['e2e' => [self::E2E]]),
                ],
                self::QUARTER,
                self::QUARTER_RULES,
            ],
            'instalments' => [
                [self::entry(6000, '2026-01-05', 'B-1', ['structuredRef' => self::RF]), self::entry(4000, '2026-01-07', 'B-2', ['structuredRef' => self::RF])],
                [B::line(41, 6000, '2026-01-05', $ids), B::line(42, 4000, '2026-01-07', $ids)],
                [],
                [],
            ],
            'identical instalments' => [
                [self::entry(5000, '2026-01-05', 'B-1', ['structuredRef' => self::RF]), self::entry(5000, '2026-01-05', 'B-2', ['structuredRef' => self::RF])],
                [B::line(41, 5000, '2026-01-05', $ids), B::line(42, 5000, '2026-01-05', $ids)],
                [],
                [],
            ],
        ];
    }

    /** Wynik bez kolejności rekordów: pary i grupy jako posortowane zbiory. */
    private static function unordered(MatchResult $result): array
    {
        $pairs = self::pairs($result);
        sort($pairs);
        $groups = array_map(static function (array $group): array {
            sort($group['bankIdentities']);
            return $group;
        }, $result->ambiguous);
        return [$pairs, $groups, $result->conflicts];
    }
}
