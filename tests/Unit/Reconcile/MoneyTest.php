<?php

namespace BankImport\Tests\Unit\Reconcile;

use BankImport\Reconcile\Money;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Money: zapis dziesiętny z pliku → jednostki minimalne (int), bez typu float
 * (docs/specs/tryb-uzgadniaj.md §12.1, kryterium UZG-14).
 */
class MoneyTest extends TestCase
{
    /** @return array<string, array{string, string, int}> */
    public static function validAmounts(): array
    {
        return [
            'UZG-14 dwa miejsca'        => ['120.00', 'CHF', 12000],
            'UZG-14 bez części ułamkowej' => ['5', 'CHF', 500],
            'UZG-14 pięć centymów'      => ['0.05', 'CHF', 5],
            'jedno miejsce'             => ['0.5', 'EUR', 50],
            'zero'                      => ['0', 'EUR', 0],
            'waluta bez groszy'         => ['1500', 'JPY', 1500],
            'waluta z trzema miejscami' => ['1.005', 'BHD', 1005],
            // 0.1 + 0.2 jako float nie daje 0.3; tekstowo każda z kwot jest dokładna.
            'wartość kłopotliwa dla float' => ['4.35', 'CHF', 435],
            'G2-2 największa kwota w CHF' => ['9999999999.99', 'CHF', 999999999999],
            'G2-2 największa kwota w JPY' => ['999999999999', 'JPY', 999999999999],
            'G2-2 największa kwota w BHD' => ['999999999.999', 'BHD', 999999999999],
            'zera wiodące'              => ['007.10', 'CHF', 710],
        ];
    }

    #[DataProvider('validAmounts')]
    public function test_uzg14_to_minor_converts_decimal_text_exactly(string $decimal, string $currency, int $expected): void
    {
        $this->assertSame($expected, Money::toMinor($decimal, $currency));
    }

    /** @return array<string, array{string, string}> */
    public static function invalidAmounts(): array
    {
        return [
            'UZG-14 trzy miejsca przy wykładniku 2' => ['1.005', 'CHF'],
            'ułamek w walucie bez groszy' => ['1.5', 'JPY'],
            'wartość ujemna'       => ['-1.00', 'CHF'],
            'plus'                 => ['+1.00', 'CHF'],
            'przecinek'            => ['1,00', 'CHF'],
            'pusty tekst'          => ['', 'CHF'],
            'sama kropka'          => ['.', 'CHF'],
            'brak części całkowitej' => ['.5', 'CHF'],
            'brak części ułamkowej' => ['5.', 'CHF'],
            'notacja wykładnicza'  => ['1e3', 'CHF'],
            'spacje'               => [' 1.00', 'CHF'],
            'znak nowego wiersza'  => ["1.00\n", 'CHF'],
            'separator tysięcy'    => ["1'000.00", 'CHF'],
            'G2-2 o jednostkę za dużo w CHF' => ['10000000000.00', 'CHF'],
            'G2-2 o jednostkę za dużo w JPY' => ['1000000000000', 'JPY'],
            'G2-2 o jednostkę za dużo w BHD' => ['1000000000.000', 'BHD'],
            'G2-2 zera wiodące nie obchodzą limitu' => ['00010000000000.00', 'CHF'],
            'G2-11 waluta o czterech miejscach CLF' => ['1.0000', 'CLF'],
            'G2-11 waluta o czterech miejscach UYW' => ['1.00', 'UYW'],
            'waluta małymi literami' => ['1.00', 'chf'],
            'waluta pusta'         => ['1.00', ''],
        ];
    }

    #[DataProvider('invalidAmounts')]
    public function test_uzg14_to_minor_rejects_anything_but_plain_non_negative_decimal(string $decimal, string $currency): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Money::toMinor($decimal, $currency);
    }

    /** @return array<string, array{string, string, int}> */
    public static function signedAmounts(): array
    {
        return [
            'uznanie'                  => ['120.5', 'CHF', 12050],
            'obciążenie'               => ['-120.5', 'CHF', -12050],
            'zero'                     => ['0', 'CHF', 0],
            'ujemne zero'              => ['-0', 'CHF', 0],
            'waluta bez groszy'        => ['-1500', 'JPY', -1500],
            'zera końcowe'             => ['-7.100', 'CHF', -710],
            'D25 największa ujemna'    => ['-9999999999.99', 'CHF', -999999999999],
            'D25 największa dodatnia'  => ['9999999999.99', 'CHF', 999999999999],
        ];
    }

    /** 2B-2: kwota linii Dolibarra (zapis dziesiętny ze znakiem po zaokrągleniu) → jednostki minimalne. */
    #[DataProvider('signedAmounts')]
    public function test_2b2_to_minor_signed_converts_signed_decimal_text_exactly(string $decimal, string $currency, int $expected): void
    {
        $this->assertSame($expected, Money::toMinorSigned($decimal, $currency));
    }

    /** @return array<string, array{string}> */
    public static function invalidSignedAmounts(): array
    {
        return [
            'pusty'            => [''],
            'sam minus'        => ['-'],
            'podwójny minus'   => ['--1'],
            'plus'             => ['+1'],
            'spacja po znaku'  => ['- 1'],
            'wykładnik'        => ['-1e5'],
            'za dużo cyfr'     => ['-10000000000.00'],
            'cyfra ponad wykładnik' => ['-1.005'],
        ];
    }

    #[DataProvider('invalidSignedAmounts')]
    public function test_2b2_to_minor_signed_rejects_anything_but_one_optional_minus(string $decimal): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('invalid_amount');
        Money::toMinorSigned($decimal, 'CHF');
    }

    public function test_exponent_defaults_to_two_with_named_exceptions(): void
    {
        $this->assertSame(2, Money::exponent('CHF'));
        $this->assertSame(2, Money::exponent('EUR'));
        $this->assertSame(0, Money::exponent('JPY'));
        $this->assertSame(3, Money::exponent('KWD'));
    }

    public function test_g2_2_amount_range_keeps_every_realistic_sum_inside_a_64_bit_integer(): void
    {
        $this->assertSame(999999999999, Money::MAX_MINOR);
        $this->assertTrue(Money::isInRange(Money::MAX_MINOR));
        $this->assertTrue(Money::isInRange(-Money::MAX_MINOR));
        $this->assertFalse(Money::isInRange(Money::MAX_MINOR + 1));
        $this->assertFalse(Money::isInRange(-Money::MAX_MINOR - 1));
        // Dziewięć milionów pozycji o największej kwocie nadal mieści się w int; plik 10 MiB
        // nie pomieści nawet miliona wpisów.
        $this->assertIsInt(Money::MAX_MINOR * 9000000);
        $this->assertLessThan(PHP_INT_MAX, Money::MAX_MINOR * 9000000);
    }

    public function test_g2_11_currencies_with_four_decimals_are_rejected_as_unsupported(): void
    {
        $this->assertSame(['CLF', 'UYW'], Money::UNSUPPORTED_CURRENCIES);
        foreach (Money::UNSUPPORTED_CURRENCIES as $currency) {
            try {
                Money::exponent($currency);
                $this->fail($currency);
            } catch (\InvalidArgumentException $e) {
                $this->assertSame('unsupported_currency', $e->getMessage());
            }
        }
    }

    public function test_exponent_rejects_malformed_currency_code(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Money::exponent('CH');
    }

    public function test_uzg14_source_uses_no_float_operation(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 3) . '/core/class/Reconcile/Money.php');
        $this->assertDoesNotMatchRegularExpression('/\bfloat\b|\bfloatval\b|\bround\s*\(|\bnumber_format\b|\(double\)/i', $this->stripComments($source));
    }

    private function stripComments(string $source): string
    {
        $code = '';
        foreach (token_get_all($source) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $code .= is_array($token) ? $token[1] : $token;
        }
        return $code;
    }

    /** @return array<string, array{int, string, string}> */
    public static function decimals(): array
    {
        return [
            'dwa miejsca'          => [12345, 'CHF', '123.45'],
            'grosze'               => [5, 'CHF', '0.05'],
            'ujemna poniżej jedności' => [-5, 'CHF', '-0.05'],
            'zero'                 => [0, 'EUR', '0.00'],
            'ujemna'               => [-1234567, 'CHF', '-12345.67'],
            'waluta bez groszy'    => [1500, 'JPY', '1500'],
            'ujemna bez groszy'    => [-1500, 'JPY', '-1500'],
            'trzy miejsca'         => [1005, 'BHD', '1.005'],
            'największa kwota'     => [999999999999, 'CHF', '9999999999.99'],
            'najmniejsza kwota'    => [-999999999999, 'CHF', '-9999999999.99'],
        ];
    }

    /** 2E: jednostki minimalne → zapis dziesiętny do wyświetlenia, odwrotność toMinorSigned(). */
    #[DataProvider('decimals')]
    public function test_2e5_to_decimal_writes_minor_units_with_the_currency_exponent(int $minor, string $currency, string $expected): void
    {
        $this->assertSame($expected, Money::toDecimal($minor, $currency));
        $this->assertSame($minor, Money::toMinorSigned($expected, $currency));
    }

    public function test_2e5_to_decimal_refuses_an_amount_out_of_range(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Money::toDecimal(Money::MAX_MINOR + 1, 'CHF');
    }
}
