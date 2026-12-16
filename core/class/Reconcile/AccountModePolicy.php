<?php

namespace BankImport\Reconcile;

/**
 * Tryb rachunku i to, na co pozwala (docs/specs/tryb-uzgadniaj.md §4).
 *
 * Polityka jest zamknięta domyślnie: każda wartość spoza trzech znanych, także pusta
 * i różniąca się wielkością liter albo spacją, zachowuje się jak MODE_UNSET, czyli nie
 * pozwala ani zapisywać, ani uzgadniać. Odczyt trybu z bazy i podpięcie do writePlan()
 * należą do kleju (D3 część 2); ta klasa niczego nie czyta.
 */
final class AccountModePolicy
{
    public const MODE_UNSET     = 'unset';
    public const MODE_IMPORT    = 'import';
    public const MODE_RECONCILE = 'reconcile';

    private const KNOWN_MODES = [self::MODE_UNSET, self::MODE_IMPORT, self::MODE_RECONCILE];

    public static function isKnown(string $mode): bool
    {
        return in_array($mode, self::KNOWN_MODES, true);
    }

    /** Wartość nieznana staje się MODE_UNSET; znana wraca bez zmian. */
    public static function normalize(string $mode): string
    {
        return self::isKnown($mode) ? $mode : self::MODE_UNSET;
    }

    /** Czy wolno zapisywać linie bankowe (dotychczasowy import). */
    public static function allowsWrite(string $mode): bool
    {
        return self::normalize($mode) === self::MODE_IMPORT;
    }

    /** Czy wolno wczytywać dowód i parować w trybie „uzgadniaj”. */
    public static function allowsReconcile(string $mode): bool
    {
        return self::normalize($mode) === self::MODE_RECONCILE;
    }
}
