<?php

namespace BankImport\Tests\Support\Integration;

use BankImport\AccountModeStore;
use BankImport\Reconcile\AccountModePolicy;

/**
 * The one place where integration tests put a bank account into a mode (unset, import, reconcile).
 *
 * set() goes through the module's own store (AccountModeStore::change(), the same path as the
 * setup page), so a test account gets its mode the way an administrator would give it: with the
 * change rules and a history row (docs/specs/tryb-uzgadniaj.md §4.1, §23.2, §27).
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
        global $user;
        if (!AccountModePolicy::isKnown($mode)) {
            throw new \InvalidArgumentException('Unknown account mode: ' . $mode);
        }
        $refusal = (new AccountModeStore($db))->change($accountId, $mode, $user);
        if ($refusal !== null) {
            throw new \RuntimeException('Mode ' . $mode . ' not set on account ' . $accountId . ': ' . $refusal);
        }
    }
}
