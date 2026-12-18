<?php

namespace BankImport\Tests\Support\Integration;

use BankImport\Reconcile\AccountModePolicy;

/**
 * The one place where integration tests put a bank account into a mode (unset, import, reconcile).
 *
 * TODAY THE MODULE HAS NO STORE FOR THE MODE: where it lives (P6, docs/specs/tryb-uzgadniaj.md
 * §11, `llx_bankimport_account_mode` proposed) is decided after N1, and the server-side block in
 * writePlan()/processFile()/import.php (§4.2) is D3 part 2. Until then this method only validates
 * the mode and stores nothing; production code cannot see it, which is exactly why the D4 tests of
 * group "pending-d3-part2" are Red (§23 of that spec). D3 part 2 replaces the body of set() with a
 * write to the real store — the tests themselves do not change.
 */
final class AccountModeFixture
{
    /**
     * Modes in which the legacy write path must be unreachable: every known mode that
     * AccountModePolicy does not allow to write. Shape: a PHPUnit data provider.
     *
     * @return array<string, array{string}>
     */
    public static function blockedModes(): array
    {
        $modes = [];
        // The policy's MODE_* constants are the list of modes; reading them keeps one source.
        foreach ((new \ReflectionClass(AccountModePolicy::class))->getConstants() as $name => $mode) {
            if (strpos($name, 'MODE_') === 0 && !AccountModePolicy::allowsWrite($mode)) {
                $modes[$mode] = [$mode];
            }
        }
        return $modes;
    }

    /** @param \DoliDB $db */
    public static function set($db, int $accountId, string $mode): void
    {
        if (!AccountModePolicy::isKnown($mode)) {
            throw new \InvalidArgumentException('Unknown account mode: ' . $mode);
        }
        // Intentionally no write yet: see the class comment.
    }
}
