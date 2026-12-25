<?php

namespace BankImport;

/**
 * Who may open the module's pages (docs/specs/obrona-stron.md §2). Bank data concern the whole company, so
 * an account linked to a third party (`$user->socid`, a customer's or supplier's login) is refused whatever
 * rights it was given.
 */
final class PageAccess
{
    /** Name of the right to import statements in the descriptor. */
    public const IMPORT = 'import';

    /** @param string $right name of the right in the descriptor (e.g. self::IMPORT) */
    public static function allowed(\User $user, string $right): bool
    {
        return !self::isExternal($user) && $user->hasRight('bankimport', $right);
    }

    public static function administers(\User $user): bool
    {
        return !self::isExternal($user) && !empty($user->admin);
    }

    private static function isExternal(\User $user): bool
    {
        return (int) $user->socid > 0;
    }
}
