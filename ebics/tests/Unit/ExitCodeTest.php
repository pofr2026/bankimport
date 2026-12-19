<?php

namespace BankImport\Ebics\Tests\Unit;

use BankImport\Ebics\ExitCode;
use BankImport\Ebics\RunReport;
use PHPUnit\Framework\TestCase;

/** Kod wyjścia polecenia odbiornika z raportu przebiegu (docs/specs/odbior-ebics.md §20 B-14). */
class ExitCodeTest extends TestCase
{
    private static function report(bool $failed = false, bool $uncertain = false, bool $locked = false): RunReport
    {
        $report = new RunReport();
        $report->failed = $failed;
        $report->uncertain = $uncertain;
        $report->skippedLocked = $locked;
        return $report;
    }

    public function test_b14_codes_are_distinct_and_success_is_zero(): void
    {
        $codes = [ExitCode::OK, ExitCode::FAILED, ExitCode::UNCERTAIN, ExitCode::LOCKED, ExitCode::START_REFUSED];

        $this->assertSame(0, ExitCode::OK);
        $this->assertSame($codes, array_values(array_unique($codes)));
    }

    public function test_b14_report_maps_to_exit_code(): void
    {
        $this->assertSame(ExitCode::OK, ExitCode::fromReport(self::report()));
        $this->assertSame(ExitCode::FAILED, ExitCode::fromReport(self::report(true)));
        $this->assertSame(ExitCode::UNCERTAIN, ExitCode::fromReport(self::report(false, true)));
        $this->assertSame(ExitCode::LOCKED, ExitCode::fromReport(self::report(false, false, true)));
    }

    public function test_b14_failure_takes_precedence_over_uncertainty(): void
    {
        $this->assertSame(ExitCode::FAILED, ExitCode::fromReport(self::report(true, true)));
    }
}
