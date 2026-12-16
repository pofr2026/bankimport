<?php

namespace BankImport\Tests\Unit\Reconcile;

use BankImport\Reconcile\CalendarDate;
use BankImport\Reconcile\MatchRules;
use BankImport\Reconcile\PriorAssignment;
use BankImport\Reconcile\StrongIds;
use BankImport\Tests\Support\MatchInputBuilder as B;
use PHPUnit\Framework\TestCase;

/** Obiekty wejścia silnika parowania (docs/specs/tryb-uzgadniaj.md §7.4, §12.6). */
class MatchInputModelTest extends TestCase
{
    public function test_strong_ids_are_normalized_whitespace_removed_and_upper_cased(): void
    {
        $ids = new StrongIds(" rf18 5390\t0754 7034 ", ['rf18 5390 0754 7034', 'RF18539007547034', " qr 1\n"], ['e2e-1']);

        $this->assertSame('RF18539007547034', $ids->acctSvcrRef);
        $this->assertSame(['QR1', 'RF18539007547034'], $ids->structuredRefs);
        $this->assertSame(['E2E-1'], $ids->endToEndIds);
    }

    public function test_placeholder_and_empty_values_are_not_identifiers(): void
    {
        $ids = new StrongIds(' ', ['', 'NotProvided'], ['NOTPROVIDED', ' not provided ', 'E-1']);

        $this->assertNull($ids->acctSvcrRef);
        $this->assertSame([], $ids->structuredRefs);
        $this->assertSame(['E-1'], $ids->endToEndIds);
        $this->assertContains('NOTPROVIDED', StrongIds::PLACEHOLDERS);
        $this->assertTrue((new StrongIds(null, [], ['NOTPROVIDED']))->isEmpty());
        $this->assertFalse($ids->isEmpty());
    }

    public function test_relation_is_decided_by_the_first_kind_both_sides_carry_in_priority_order(): void
    {
        $bank = new StrongIds('B-1', ['RF1'], ['E-1']);

        $this->assertSame(['match', 'acct_svcr_ref'], StrongIds::relation($bank, new StrongIds('b-1')));
        $this->assertSame(['match', 'structured_ref'], StrongIds::relation($bank, new StrongIds(null, ['RF9', 'RF1'])));
        $this->assertSame(['match', 'end_to_end_id'], StrongIds::relation($bank, new StrongIds(null, [], ['E-1'])));
        $this->assertSame(['contradiction', 'acct_svcr_ref'], StrongIds::relation($bank, new StrongIds('B-2', ['RF1'], ['E-1'])));
        $this->assertSame(['contradiction', 'structured_ref'], StrongIds::relation($bank, new StrongIds(null, ['RF9'], ['E-1'])));
        $this->assertSame(['none', null], StrongIds::relation($bank, new StrongIds(null)));
        $this->assertSame(['none', null], StrongIds::relation(new StrongIds(null), new StrongIds('B-1')));
    }

    public function test_match_rules_carry_named_defaults_and_validate_their_values(): void
    {
        $this->assertSame([5, 5, 5], [MatchRules::DEFAULT_DAYS_BEFORE, MatchRules::DEFAULT_DAYS_AFTER, MatchRules::DEFAULT_TRANSIT_DAYS]);
        $this->assertSame(MatchRules::DEFAULT_DAYS_AFTER, MatchRules::DEFAULT_TRANSIT_DAYS);

        $rules = new MatchRules(1, 2, 3, '2026-01-01', '2026-01-31');
        $this->assertSame(
            ['daysBefore' => 1, 'daysAfter' => 2, 'transitDays' => 3, 'periodFrom' => '2026-01-01', 'periodTo' => '2026-01-31'],
            $rules->toArray()
        );

        foreach ([[-1, 0, 0, '2026-01-01', '2026-01-31'], [0, -1, 0, '2026-01-01', '2026-01-31'], [0, 0, -1, '2026-01-01', '2026-01-31'],
            [0, 0, 0, '2026-02-01', '2026-01-31'], [0, 0, 0, '2026-01-01', '2026-01-32'], [0, 0, 0, '01.01.2026', '2026-01-31']] as $arguments) {
            try {
                new MatchRules(...$arguments);
                $this->fail('oczekiwano odrzucenia: ' . json_encode($arguments));
            } catch (\InvalidArgumentException $e) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_day_number_counts_calendar_days_across_month_year_and_leap_day(): void
    {
        $this->assertSame(0, CalendarDate::dayNumber('1970-01-01'));
        $this->assertSame(1, CalendarDate::dayNumber('2027-01-01') - CalendarDate::dayNumber('2026-12-31'));
        $this->assertSame(2, CalendarDate::dayNumber('2024-03-01') - CalendarDate::dayNumber('2024-02-28'));
        $this->assertSame(365, CalendarDate::dayNumber('2026-01-01') - CalendarDate::dayNumber('2025-01-01'));

        $this->expectException(\InvalidArgumentException::class);
        CalendarDate::dayNumber('2026-02-30');
    }

    public function test_ledger_line_rejects_invalid_date_and_exposes_to_array(): void
    {
        $line = B::line(11, -500, '2026-01-07', ['ref' => 'b-2', 'reconciled' => true, 'statementNumber' => '202601']);

        $this->assertSame(
            ['id' => 11, 'entity' => 1, 'accountId' => 7, 'currency' => 'CHF', 'amountMinor' => -500, 'operationDate' => '2026-01-07',
                'reconciled' => true, 'statementNumber' => '202601',
                'strongIds' => ['acctSvcrRef' => 'B-2', 'structuredRefs' => [], 'endToEndIds' => []]],
            $line->toArray()
        );

        $this->expectException(\InvalidArgumentException::class);
        B::line(12, 1, '2026-1-7');
    }

    public function test_prior_assignment_validates_type_and_snapshot_shape(): void
    {
        $assignment = B::assignment(3, PriorAssignment::TYPE_ACCEPT, str_repeat('a', 64), [[11, -500, '2026-01-07']]);
        $this->assertTrue($assignment->isBinding());
        $this->assertSame([11], $assignment->ledgerLineIds());
        $this->assertFalse(B::assignment(4, PriorAssignment::TYPE_REJECT, str_repeat('a', 64), [[11, -500, '2026-01-07']])->isBinding());
        $this->assertFalse(B::assignment(5, PriorAssignment::TYPE_EXPLAINED, str_repeat('a', 64))->isBinding());
        $this->assertSame(
            ['accept', 'reject', 'manual_pair', 'manual_group', 'explained'],
            PriorAssignment::TYPES
        );

        foreach ([
            static fn() => B::assignment(1, 'revoke', 'x'),
            static fn() => B::assignment(1, 'accept', 'x', [[11, -500, 'wczoraj']]),
            static fn() => new PriorAssignment(1, 'accept', 'x', [['id' => 11]]),
        ] as $invalid) {
            try {
                $invalid();
                $this->fail('oczekiwano odrzucenia');
            } catch (\InvalidArgumentException $e) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_g2_2_amounts_outside_the_money_range_are_rejected_at_construction(): void
    {
        $tooBig = \BankImport\Reconcile\Money::MAX_MINOR + 1;
        $this->assertSame(\BankImport\Reconcile\Money::MAX_MINOR, B::line(1, \BankImport\Reconcile\Money::MAX_MINOR)->amountMinor);

        foreach ([
            static fn() => B::line(1, $tooBig),
            static fn() => B::line(1, -$tooBig),
            static fn() => B::entry(['amount' => $tooBig]),
            static fn() => B::detail(['amount' => -$tooBig]),
            static fn() => B::statement([], ['opening' => $tooBig]),
            static fn() => B::statement([], ['opening' => 0, 'closing' => -$tooBig]),
        ] as $index => $outOfRange) {
            try {
                $outOfRange();
                $this->fail('oczekiwano odrzucenia kwoty spoza zakresu: ' . $index);
            } catch (\InvalidArgumentException $e) {
                $this->assertSame('amount_out_of_range', $e->getMessage());
            }
        }
    }

    public function test_g2_9_strong_id_with_invalid_utf8_is_kept_not_silently_dropped(): void
    {
        $ids = new StrongIds("\xFF ab\t1", ["rf \xC3\x28 9"], []);

        // Bajt spoza UTF-8 nie może sprawić, że identyfikator zniknie: wtedy sprzeczność
        // identyfikatorów przestałaby być widoczna.
        $this->assertSame("\xFFAB1", $ids->acctSvcrRef);
        $this->assertSame(["RF\xC3\x289"], $ids->structuredRefs);
        $this->assertFalse($ids->isEmpty());
    }

    public function test_match_input_rejects_statements_of_two_different_accounts(): void
    {
        $own = B::statement([['amount' => 100]], ['id' => 'S-1']);
        $foreign = B::statement([['amount' => 100]], ['id' => 'S-2', 'iban' => \BankImport\Tests\Support\CamtFixtureBuilder::OTHER_IBAN]);
        $this->assertSame([], B::input([$own, $own], [])->ledgerLines);

        try {
            B::input([$own, $foreign], []);
            $this->fail('oczekiwano odrzucenia wyciągów dwóch rachunków');
        } catch (\InvalidArgumentException $e) {
            // Komunikat jest stałym kodem: numer rachunku nie może wyciec przez wyjątek do logu.
            $this->assertSame('mixed_accounts', $e->getMessage());
        }
    }

    public function test_match_input_rejects_duplicate_ledger_line_ids(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        B::input([], [B::line(1, 100), B::line(1, 200)]);
    }
}
