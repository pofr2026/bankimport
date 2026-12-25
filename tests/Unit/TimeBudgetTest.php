<?php

namespace BankImport\Tests\Unit;

use BankImport\TimeBudget;
use PHPUnit\Framework\TestCase;

/**
 * Budżet czasu żądania (docs/specs/tryb-uzgadniaj.md §39.3, WY-2): następny krok zaczyna się tylko wtedy, gdy
 * najdłuższy dotychczasowy krok jeszcze się zmieści w bezpiecznej części limitu PHP.
 */
final class TimeBudgetTest extends TestCase
{
    /** @param list<float> $times wskazania zegara w kolejnych pytaniach */
    private static function budget(int $maxExecutionTime, array $times, float $startedAt = 1000.0): TimeBudget
    {
        return new TimeBudget($startedAt, $maxExecutionTime, static function () use (&$times): float {
            return (float) array_shift($times);
        });
    }

    public function test_wy2_stops_before_the_step_that_would_not_fit(): void
    {
        $safe = 30 * TimeBudget::SAFE_PERCENT / 100;
        $budget = self::budget(30, [1000.0 + $safe / 3, 1000.0 + 2 * $safe / 3, 1000.0 + $safe]);

        $this->assertTrue($budget->allowsAnother());
        $this->assertTrue($budget->allowsAnother(), 'dokładnie w granicy');
        $this->assertFalse($budget->allowsAnother());
    }

    public function test_wy2_the_longest_step_decides_not_the_last_one(): void
    {
        $budget = self::budget(50, [1020.0, 1021.0]);

        $this->assertTrue($budget->allowsAnother());
        $this->assertFalse($budget->allowsAnother(), '21 s + najdłuższy krok 20 s > 40 s');
    }

    public function test_wy2_a_first_step_that_cannot_fit_is_not_started(): void
    {
        $this->assertFalse(self::budget(30, [1013.0])->allowsAnother());
    }

    /** 0 = PHP bez limitu; serwer WWW i przeglądarka też nie czekają bez końca. */
    public function test_wy2_without_a_php_limit_the_default_applies(): void
    {
        $this->assertTrue(self::budget(0, [1000.0 + TimeBudget::DEFAULT_SECONDS / 4])->allowsAnother());
        $this->assertFalse(self::budget(0, [1000.0 + TimeBudget::DEFAULT_SECONDS])->allowsAnother());
    }

    /** Serwer WWW i serwery pośrednie zwykle nie czekają tak długo, jak pozwala PHP. */
    public function test_wy2_a_long_php_limit_is_not_used_up(): void
    {
        $this->assertTrue(self::budget(600, [1000.0 + TimeBudget::MAX_SECONDS / 4])->allowsAnother());
        $this->assertFalse(self::budget(600, [1000.0 + TimeBudget::MAX_SECONDS])->allowsAnother());
    }

    public function test_wy2_the_budget_of_the_request_starts_with_the_request(): void
    {
        $started = $_SERVER['REQUEST_TIME_FLOAT'];
        $limit = ini_get('max_execution_time');
        ini_set('max_execution_time', '1000');
        try {
            $_SERVER['REQUEST_TIME_FLOAT'] = microtime(true) - 10;
            $this->assertTrue(TimeBudget::ofRequest()->allowsAnother());
            $_SERVER['REQUEST_TIME_FLOAT'] = microtime(true) - 500;
            $this->assertFalse(TimeBudget::ofRequest()->allowsAnother());
        } finally {
            ini_set('max_execution_time', (string) $limit);
            $_SERVER['REQUEST_TIME_FLOAT'] = $started;
        }
    }
}
