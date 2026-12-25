<?php

namespace BankImport\Tests\Unit\Reconcile;

use BankImport\Reconcile\CamtParser;
use BankImport\Reconcile\Money;
use BankImport\Reconcile\StatementChecks;
use BankImport\Tests\Support\CamtFixtureBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Zera końcowe ponad wykładnik waluty (docs/specs/tryb-uzgadniaj.md §25.7 W-9, kryterium 2P-5,
 * decyzja właściciela 2026-12-19): `681.250` i `681.25` to w liczbach dziesiętnych XML ta sama
 * wartość, więc w walucie o wykładniku 2 obie dają 68125. Cyfra niezerowa ponad wykładnik
 * zmieniałaby kwotę po zaokrągleniu i zostaje `invalid_amount`.
 */
class TrailingZerosTest extends TestCase
{
    /** @return array<string, array{string, string, int}> */
    public static function sameValue(): array
    {
        return [
            'W-9 jedno zero ponad wykładnik 2'  => ['681.250', 'CHF', 68125],
            'W-9 kilka zer ponad wykładnik 2'   => ['681.25000', 'CHF', 68125],
            'W-9 zero kwoty z zerami'           => ['0.000', 'CHF', 0],
            'W-9 waluta bez groszy'             => ['1500.000', 'JPY', 1500],
            'W-9 waluta z trzema miejscami'     => ['1.0050', 'BHD', 1005],
            'W-9 największa kwota z zerem'      => ['9999999999.990', 'CHF', Money::MAX_MINOR],
        ];
    }

    #[DataProvider('sameValue')]
    public function test_2p5_trailing_zeros_beyond_the_exponent_are_the_same_value(string $decimal, string $currency, int $expected): void
    {
        $this->assertSame($expected, Money::toMinor($decimal, $currency));
    }

    /** @return array<string, array{string, string}> */
    public static function changedValue(): array
    {
        return [
            'W-9 cyfra niezerowa ponad wykładnik 2' => ['681.251', 'CHF'],
            'W-9 cyfra niezerowa po zerach'         => ['681.2501', 'CHF'],
            'W-9 ułamek w walucie bez groszy'       => ['1500.010', 'JPY'],
            'W-9 cyfra niezerowa przy wykładniku 3' => ['1.0051', 'BHD'],
            'W-9 zera nie obchodzą limitu kwoty'    => ['10000000000.000', 'CHF'],
        ];
    }

    #[DataProvider('changedValue')]
    public function test_2p5_non_zero_digit_beyond_the_exponent_stays_invalid(string $decimal, string $currency): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('invalid_amount');
        Money::toMinor($decimal, $currency);
    }

    /** Wyciąg, w którym każda kwota (saldo, suma, wpis, szczegół) jest zapisana z jednym miejscem więcej. */
    private static function xmlWithThreeDecimals(string $lastDigit): string
    {
        $xml = (new CamtFixtureBuilder('camt.053', '08'))->statement([
            'opening' => '100.00',
            'entries' => [['amount' => '681.25', 'details' => [['amount' => '681.25']]]],
        ])->toXml();
        // Każde wystąpienie kwoty z dwoma miejscami dostaje trzecią cyfrę.
        return (string) preg_replace('/>(\d+\.\d\d)</', '>${1}' . $lastDigit . '<', $xml);
    }

    public function test_2p5_entry_detail_balance_and_summary_amounts_accept_trailing_zeros(): void
    {
        $xml = self::xmlWithThreeDecimals('0');
        $this->assertStringContainsString('<Sum>681.250</Sum>', $xml);

        $result = CamtParser::parse($xml);

        $this->assertSame([], $result->errors);
        $statement = $result->document->statements[0];
        $this->assertSame(68125, $statement->entries[0]->amountMinor);
        $this->assertSame(68125, $statement->entries[0]->details[0]->amountMinor);
        $this->assertSame(10000, $statement->openingBalanceMinor);
        $this->assertSame(78125, $statement->closingBalanceMinor);
        $this->assertSame(68125, $statement->summary->creditSumMinor);
        $this->assertSame(68125, $statement->summary->netMinor);
        $this->assertFalse(StatementChecks::isBlocking(StatementChecks::run($statement)));
    }

    public function test_2p5_entry_and_summary_amounts_with_a_non_zero_extra_digit_are_invalid(): void
    {
        $errors = CamtParser::parse(self::xmlWithThreeDecimals('1'))->errors;

        $this->assertContains(['code' => 'invalid_amount', 'path' => 'Stmt[0]/Ntry[0]/Amt'], $errors);
        $this->assertContains(['code' => 'invalid_amount', 'path' => 'Stmt[0]/TxsSummry/TtlCdtNtries/Sum'], $errors);
        $this->assertContains(['code' => 'invalid_amount', 'path' => 'Stmt[0]/Ntry[0]/NtryDtls/TxDtls[0]/Amt'], $errors);
        $this->assertContains(['code' => 'invalid_amount', 'path' => 'Stmt[0]/Bal[0]/Amt'], $errors);
    }
}
