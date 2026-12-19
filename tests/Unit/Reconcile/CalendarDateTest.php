<?php

namespace BankImport\Tests\Unit\Reconcile;

use BankImport\Reconcile\CalendarDate;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Daty kalendarzowe bez zegara i bez stref (docs/specs/tryb-uzgadniaj.md §12, §12.2). */
class CalendarDateTest extends TestCase
{
    public function test_date_part_accepts_iso_date_and_date_time_as_written(): void
    {
        $this->assertSame('2026-01-05', CalendarDate::datePart('2026-01-05'));
        $this->assertSame('2026-01-05', CalendarDate::datePart('2026-01-05T23:59:59.999Z'));
        $this->assertSame('2026-01-05', CalendarDate::datePart('2026-01-05+01:00'));
        $this->assertSame('2026-01-05', CalendarDate::datePart('2026-01-05Z'));
        $this->assertSame('2024-02-29', CalendarDate::datePart('2024-02-29'));
    }

    public function test_date_part_rejects_impossible_and_malformed_dates(): void
    {
        foreach (['2026-02-29', '2026-13-01', '2026-00-10', '26-01-05', '2026-1-5', '2026-01-05x', '', "2026-01-05\n", '2026-01-05 '] as $text) {
            $this->assertNull(CalendarDate::datePart($text), $text);
        }
    }

    public function test_is_valid_accepts_only_plain_calendar_dates(): void
    {
        $this->assertTrue(CalendarDate::isValid('2026-12-31'));
        $this->assertFalse(CalendarDate::isValid('2026-12-31T00:00:00'));
        $this->assertFalse(CalendarDate::isValid('2026-02-30'));
    }

    /** @return array<string, array{string, int, string}> */
    public static function shifts(): array
    {
        return [
            'bez przesunięcia'        => ['2026-01-15', 0, '2026-01-15'],
            'przez koniec roku'       => ['2026-01-01', -2, '2025-12-30'],
            'do przodu przez miesiąc' => ['2026-01-31', 7, '2026-02-07'],
            'rok przestępny'          => ['2024-02-28', 1, '2024-02-29'],
            'rok nieprzestępny'       => ['2026-03-01', -1, '2026-02-28'],
            'rok 2000 przestępny'     => ['2000-03-01', -1, '2000-02-29'],
            'rok 1900 nieprzestępny'  => ['1900-03-01', -1, '1900-02-28'],
            'daleko w przód'          => ['2026-01-01', 366, '2027-01-02'],
        ];
    }

    /** 2B-7: okno linii liczone w dniach kalendarzowych, bez zegara i bez strefy serwera. */
    #[DataProvider('shifts')]
    public function test_2b7_shift_moves_by_calendar_days(string $date, int $days, string $expected): void
    {
        $this->assertSame($expected, CalendarDate::shift($date, $days));
        $this->assertSame(CalendarDate::dayNumber($date) + $days, CalendarDate::dayNumber($expected));
    }

    public function test_2b7_shift_rejects_an_invalid_date(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        CalendarDate::shift('2026-02-30', 1);
    }
}
