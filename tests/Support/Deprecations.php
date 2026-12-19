<?php

namespace BankImport\Tests\Support;

/**
 * Deprecations raised while a piece of code runs (docs/specs/tryb-uzgadniaj.md §34). PHPUnit only
 * lists them in its summary; a test that must prove "no deprecation" asserts on this list instead.
 * Meaningful only on the PHP version that raises the deprecation (the harness runs PHP 8.5).
 */
final class Deprecations
{
    /**
     * @param callable(): void $run
     * @return list<string> Messages of the deprecations raised by $run, in order.
     */
    public static function during(callable $run): array
    {
        $messages = [];
        set_error_handler(static function (int $level, string $message) use (&$messages): bool {
            $messages[] = $message;
            return true;
        }, E_DEPRECATED | E_USER_DEPRECATED);
        try {
            $run();
        } finally {
            restore_error_handler();
        }
        return $messages;
    }
}
