<?php

namespace BankImport\Tests\Unit;

use BankImport\StatementValue;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Amounts and dates of a statement file are read by the notation of the file alone, or refused
 * (docs/specs/poprawki-importu.md §2): never another amount, sign or day.
 */
final class StatementValueTest extends TestCase
{
    public static function csvAmounts(): array
    {
        return [
            ['-12,50', -12.5], ['12,50', 12.5], ['+12,50', 12.5], ['1.234,56', 1234.56], ['-1.234.567,89', -1234567.89],
            ['1234,56', 1234.56], ['1234.56', 1234.56], ['-0.05', -0.05], ['25', 25.0], ['12,5', 12.5], ['0,00', 0.0],
            [' -12,50 ', -12.5], ['999.999.999.999,99', 999999999999.99], ['0000000999999999999.99', 999999999999.99],
        ];
    }

    #[DataProvider('csvAmounts')]
    public function test_csv_amount_is_read_by_the_notation_of_the_file(string $text, float $expected): void
    {
        $this->assertSame($expected, StatementValue::csvAmount($text));
    }

    public static function unreadableCsvAmounts(): array
    {
        return array_map(static fn(string $text): array => [$text], [
            '1.234', '1,234', '-1.234', '1.234.567', '12,500', '1.234.56', '1,234.56', '1234.567', '12.34,56', '1.2345,67',
            'n/a', '', ' ', '-', '12,50-', "\u{2212}12,50", '--12,50', '12,50 EUR', '(12,50)', '1 234,56', "1'234,56", '1e3', ',50',
            '12,', '12.', "12,50\n5", '0x1A', '١٢,٥٠',
            '1234567890123,50', '1.234.567.890.123,50', '1234567890123', str_repeat('9', 400),
        ]);
    }

    #[DataProvider('unreadableCsvAmounts')]
    public function test_any_other_csv_amount_is_refused(string $text): void
    {
        $this->expectExceptionMessage(StatementValue::INVALID_AMOUNT);
        StatementValue::csvAmount($text);
    }

    public function test_csv_date_is_an_existing_day_in_the_two_digit_year_notation(): void
    {
        $this->assertSame('2026-01-05', StatementValue::csvDate('05.01.26'));
        $this->assertSame('2026-01-05', StatementValue::csvDate(' 05.01.26 '));
        $this->assertSame('2024-02-29', StatementValue::csvDate('29.02.24'));
    }

    public static function unreadableCsvDates(): array
    {
        return array_map(static fn(string $text): array => [$text], [
            '05.01.2026', '31.02.26', '29.02.26', '00.00.00', '32.01.26', '05.13.26', '5.1.26', '05/01/26', '2026-01-05', '05.01.',
            'abc', '', "05.01.26\n1",
        ]);
    }

    #[DataProvider('unreadableCsvDates')]
    public function test_any_other_csv_date_is_refused(string $text): void
    {
        $this->expectExceptionMessage(StatementValue::INVALID_DATE);
        StatementValue::csvDate($text);
    }

    public static function camtAmounts(): array
    {
        return [
            ['12.50', 'CRDT', 12.5], ['12.50', 'DBIT', -12.5], ['594.380', 'CRDT', 594.38], ['5', 'CRDT', 5.0], [' 12.50 ', 'DBIT', -12.5],
            ['+1.00', 'CRDT', 1.0], ['.5', 'CRDT', 0.5], ['5.', 'CRDT', 5.0], ['000000000000000012.50', 'CRDT', 12.5], ['0.00', 'DBIT', 0.0],
        ];
    }

    #[DataProvider('camtAmounts')]
    public function test_camt_amount_is_a_decimal_with_a_direction(string $amount, string $direction, float $expected): void
    {
        $this->assertEqualsWithDelta($expected, StatementValue::signedAmount(self::node($amount, $direction)), 0.0);
    }

    public static function unreadableCamtAmounts(): array
    {
        return [
            ['12,50', 'CRDT', StatementValue::INVALID_AMOUNT], ['abc', 'CRDT', StatementValue::INVALID_AMOUNT],
            ['', 'CRDT', StatementValue::INVALID_AMOUNT], ['1 234.56', 'DBIT', StatementValue::INVALID_AMOUNT],
            ['-12.50', 'DBIT', StatementValue::INVALID_AMOUNT], ['1E3', 'CRDT', StatementValue::INVALID_AMOUNT],
            ['1e999', 'CRDT', StatementValue::INVALID_AMOUNT], [str_repeat('9', 400), 'CRDT', StatementValue::INVALID_AMOUNT],
            ['1234567890123.50', 'CRDT', StatementValue::INVALID_AMOUNT],
            ['.', 'CRDT', StatementValue::INVALID_AMOUNT], ['12.50', '', StatementValue::INVALID_DIRECTION],
            ['12.50', 'DEBIT', StatementValue::INVALID_DIRECTION], ['12.50', 'dbit', StatementValue::INVALID_DIRECTION],
        ];
    }

    #[DataProvider('unreadableCamtAmounts')]
    public function test_any_other_camt_amount_or_direction_is_refused(string $amount, string $direction, string $code): void
    {
        $this->expectExceptionMessage($code);
        StatementValue::signedAmount(self::node($amount, $direction));
    }

    public function test_a_camt_node_without_amount_or_direction_is_refused(): void
    {
        foreach (['<Ntry><CdtDbtInd>CRDT</CdtDbtInd></Ntry>' => StatementValue::INVALID_AMOUNT,
            '<Ntry><Amt Ccy="CHF">1.00</Amt></Ntry>' => StatementValue::INVALID_DIRECTION] as $xml => $code) {
            try {
                StatementValue::signedAmount(new \SimpleXMLElement($xml));
                $this->fail('refused: ' . $xml);
            } catch (\InvalidArgumentException $e) {
                $this->assertSame($code, $e->getMessage());
            }
        }
    }

    private static function node(string $amount, string $direction): \SimpleXMLElement
    {
        return new \SimpleXMLElement('<Ntry><Amt Ccy="CHF">' . $amount . '</Amt><CdtDbtInd>' . $direction . '</CdtDbtInd></Ntry>');
    }
}
