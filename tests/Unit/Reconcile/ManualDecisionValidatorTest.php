<?php

namespace BankImport\Tests\Unit\Reconcile;

use BankImport\Reconcile\ManualDecisionValidator;
use BankImport\Tests\Support\MatchInputBuilder as B;
use PHPUnit\Framework\TestCase;

/**
 * Walidacja decyzji ręcznych przed zapisem do rejestru (docs/specs/tryb-uzgadniaj.md §7.6):
 * kryterium UZG-55. Decyzja nigdy nie łączy pozycji o różnym rachunku, walucie, znaku
 * ani o niezgodnej sumie.
 */
class ManualDecisionValidatorTest extends TestCase
{
    /** @return array{identity: string, entity: int, accountId: int, currency: string, amountMinor: int} */
    private static function bank(string $identity, int $amount, array $o = []): array
    {
        return $o + ['identity' => $identity, 'entity' => B::ENTITY, 'accountId' => B::ACCOUNT_ID, 'currency' => B::CURRENCY, 'amountMinor' => $amount];
    }

    public function test_manual_pair_with_equal_attributes_is_allowed_even_far_apart_in_time(): void
    {
        $errors = ManualDecisionValidator::validate('manual_pair', [self::bank('a', 12000)], [B::line(41, 12000, '2026-03-30')], []);

        $this->assertSame([], $errors);
    }

    public function test_manual_pair_rejects_each_attribute_difference_by_name(): void
    {
        $bank = [self::bank('a', 12000)];

        $this->assertSame(['entity_mismatch'], ManualDecisionValidator::validate('manual_pair', $bank, [B::line(41, 12000, '2026-01-05', ['entity' => 2])], []));
        $this->assertSame(['account_mismatch'], ManualDecisionValidator::validate('manual_pair', $bank, [B::line(41, 12000, '2026-01-05', ['accountId' => 8])], []));
        $this->assertSame(['currency_mismatch'], ManualDecisionValidator::validate('manual_pair', $bank, [B::line(41, 12000, '2026-01-05', ['currency' => 'EUR'])], []));
        $this->assertSame(['sign_mismatch', 'amount_mismatch'], ManualDecisionValidator::validate('manual_pair', $bank, [B::line(41, -12000, '2026-01-05')], []));
        $this->assertSame(['amount_mismatch'], ManualDecisionValidator::validate('manual_pair', $bank, [B::line(41, 12001, '2026-01-05')], []));
        $this->assertSame(['zero_amount'], ManualDecisionValidator::validate('manual_pair', [self::bank('a', 0)], [B::line(41, 0, '2026-01-05')], []));
        $this->assertSame(['currency_mismatch'], ManualDecisionValidator::validate('manual_pair', [self::bank('a', 12000, ['currency' => 'EUR'])], [B::line(41, 12000, '2026-01-05')], []));
    }

    public function test_uzg55_manual_group_is_allowed_when_the_sum_matches_to_the_minor_unit(): void
    {
        $oneToMany = ManualDecisionValidator::validate('manual_group', [self::bank('a', 12000)], [B::line(41, 10000), B::line(42, 2000)], []);
        $manyToOne = ManualDecisionValidator::validate('manual_group', [self::bank('a', 7000), self::bank('b', 5000)], [B::line(41, 12000)], []);

        $this->assertSame([], $oneToMany);
        $this->assertSame([], $manyToOne);
    }

    public function test_uzg55_manual_group_with_sum_off_by_one_minor_unit_is_rejected(): void
    {
        $bank = [self::bank('a', 12000)];

        $this->assertSame(['sum_mismatch'], ManualDecisionValidator::validate('manual_group', $bank, [B::line(41, 10000), B::line(42, 2001)], []));
        $this->assertSame(['sum_mismatch'], ManualDecisionValidator::validate('manual_group', $bank, [B::line(41, 10000), B::line(42, 1999)], []));
        $this->assertSame(['sum_mismatch'], ManualDecisionValidator::validate('manual_group', [self::bank('a', 7000), self::bank('b', 5001)], [B::line(41, 12000)], []));
    }

    public function test_manual_group_requires_same_sign_account_and_currency_for_every_member(): void
    {
        $bank = [self::bank('a', 12000)];

        // +140,00 i −20,00 sumują się do 120,00, ale grupa nie może mieszać znaków (R4 dla każdej linii).
        $this->assertSame(['sign_mismatch'], ManualDecisionValidator::validate('manual_group', $bank, [B::line(41, 14000), B::line(42, -2000)], []));
        $this->assertSame(['currency_mismatch'], ManualDecisionValidator::validate('manual_group', $bank, [B::line(41, 10000), B::line(42, 2000, '2026-01-15', ['currency' => 'EUR'])], []));
        $this->assertSame(['account_mismatch'], ManualDecisionValidator::validate('manual_group', $bank, [B::line(41, 10000), B::line(42, 2000, '2026-01-15', ['accountId' => 8])], []));
    }

    public function test_cardinality_is_checked_for_every_decision_type(): void
    {
        $a = self::bank('a', 12000);
        $b = self::bank('b', 12000);
        $line = B::line(41, 12000);
        $other = B::line(42, 12000);

        $this->assertSame(['invalid_cardinality'], ManualDecisionValidator::validate('manual_pair', [$a, $b], [$line], []));
        $this->assertSame(['invalid_cardinality'], ManualDecisionValidator::validate('manual_pair', [$a], [], []));
        $this->assertSame(['invalid_cardinality'], ManualDecisionValidator::validate('accept', [$a], [$line, $other], []));
        $this->assertSame(['invalid_cardinality'], ManualDecisionValidator::validate('manual_group', [$a], [$line], []));
        $this->assertSame(['invalid_cardinality'], ManualDecisionValidator::validate('manual_group', [$a, $b], [$line, $other], []));
        $this->assertSame(['invalid_cardinality'], ManualDecisionValidator::validate('reject', [$a], [], []));
        $this->assertSame(['invalid_cardinality'], ManualDecisionValidator::validate('explained', [$a], [$line], []));
        $this->assertSame(['invalid_cardinality'], ManualDecisionValidator::validate('explained', [], [], []));
        $this->assertSame(['invalid_cardinality'], ManualDecisionValidator::validate('manual_pair', [$a, $a], [$line], []));
    }

    public function test_accept_reject_and_explained_with_valid_shape_are_allowed(): void
    {
        $bank = [self::bank('a', 12000)];

        $this->assertSame([], ManualDecisionValidator::validate('accept', $bank, [B::line(41, 12000)], []));
        // Odrzucenie nie łączy niczego, więc nie wymaga zgodnych atrybutów.
        $this->assertSame([], ManualDecisionValidator::validate('reject', $bank, [B::line(41, 500)], []));
        $this->assertSame([], ManualDecisionValidator::validate('explained', $bank, [], []));
        $this->assertSame(['amount_mismatch'], ManualDecisionValidator::validate('accept', $bank, [B::line(41, 500)], []));
    }

    public function test_competing_assignment_on_the_bank_position_or_on_the_line_blocks_a_binding_decision(): void
    {
        $bank = [self::bank('a', 12000)];
        $line = [B::line(41, 12000)];
        $bankTaken = [B::assignment(1, 'accept', 'a', [[77, 12000, '2026-01-05']])];
        $lineTaken = [B::assignment(2, 'manual_group', 'zzz', [[41, 12000, '2026-01-15'], [42, 1, '2026-01-15']])];
        $notBinding = [B::assignment(3, 'reject', 'a', [[41, 12000, '2026-01-15']]), B::assignment(4, 'explained', 'a')];

        $this->assertSame(['competing_assignment'], ManualDecisionValidator::validate('manual_pair', $bank, $line, $bankTaken));
        $this->assertSame(['competing_assignment'], ManualDecisionValidator::validate('manual_pair', $bank, $line, $lineTaken));
        $this->assertSame(['competing_assignment'], ManualDecisionValidator::validate('explained', $bank, [], $bankTaken));
        $this->assertSame([], ManualDecisionValidator::validate('manual_pair', $bank, $line, $notBinding));
        $this->assertSame([], ManualDecisionValidator::validate('reject', $bank, $line, $bankTaken));
    }

    public function test_unknown_type_and_revoke_are_not_validated_here(): void
    {
        $this->assertSame(['unknown_type'], ManualDecisionValidator::validate('merge', [], [], []));
        // Cofnięcie dotyczy wcześniejszej decyzji, nie pozycji; jej istnienie sprawdza klej.
        $this->assertSame(['unknown_type'], ManualDecisionValidator::validate('revoke', [], [], []));
    }

    public function test_g2_2_bank_item_with_amount_outside_the_money_range_is_malformed(): void
    {
        $tooBig = \BankImport\Reconcile\Money::MAX_MINOR + 1;

        $this->assertSame(['invalid_bank_item'], ManualDecisionValidator::validate('manual_pair', [self::bank('a', $tooBig)], [B::line(41, 12000)], []));
        // Sumy kwot granicznych liczą się dokładnie: grupa o sumie różnej o jednostkę nadal jest odrzucana.
        $max = \BankImport\Reconcile\Money::MAX_MINOR;
        $this->assertSame([], ManualDecisionValidator::validate('manual_group', [self::bank('a', $max)], [B::line(41, $max - 1), B::line(42, 1)], []));
        $this->assertSame(['sum_mismatch'], ManualDecisionValidator::validate('manual_group', [self::bank('a', $max)], [B::line(41, $max - 1), B::line(42, 2)], []));
    }

    public function test_malformed_bank_item_is_reported_not_guessed(): void
    {
        $this->assertSame(['invalid_bank_item'], ManualDecisionValidator::validate('manual_pair', [['identity' => 'a', 'amountMinor' => '120.00']], [B::line(41, 12000)], []));
    }
}
