<?php

namespace BankImport\Reconcile;

/**
 * Tryb rachunku i to, na co pozwala (docs/specs/tryb-uzgadniaj.md §4).
 *
 * Polityka jest zamknięta domyślnie: każda wartość spoza trzech znanych, także pusta
 * i różniąca się wielkością liter albo spacją, zachowuje się jak MODE_UNSET, czyli nie
 * pozwala ani zapisywać, ani uzgadniać. Ta klasa niczego nie czyta: tryb trzyma i czyta
 * `BankImport\AccountModeStore`, a blokadę importu stosuje `BankImport::importRefusal()` (§4.2).
 */
final class AccountModePolicy
{
    public const MODE_UNSET     = 'unset';
    public const MODE_IMPORT    = 'import';
    public const MODE_RECONCILE = 'reconcile';

    /** Refusal of everything reconcile mode does, for an account in another mode (DolibarrLedger::open()). */
    public const NOT_RECONCILE_MODE = 'not_reconcile_mode';

    private const KNOWN_MODES = [self::MODE_UNSET, self::MODE_IMPORT, self::MODE_RECONCILE];

    /** Powody odmowy zmiany trybu (changeRefusal); klucz tekstu dla użytkownika budują ekrany. */
    public const REFUSE_UNKNOWN_MODE        = 'unknown_mode';
    public const REFUSE_NOT_CONCILIABLE     = 'not_conciliable';
    public const REFUSE_RECONCILE_TO_IMPORT = 'reconcile_to_import';

    /** @return list<string> wszystkie tryby, w kolejności wyświetlania */
    public static function modes(): array
    {
        return self::KNOWN_MODES;
    }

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

    /**
     * Czy wolno zmienić tryb rachunku z $from na $to (UZG-04, §4.1; P2, §16a; K1 §2.2).
     *
     * - Tryb docelowy musi być dokładnie jedną ze stałych (nie normalizujemy: literówka w żądaniu
     *   nie może po cichu stać się `unset`).
     * - `reconcile` tylko dla rachunku, który Dolibarr pozwala uzgadniać (`Account::canBeConciliated()`).
     * - `import` nigdy dla rachunku, który jest albo był w trybie `reconcile` ($everReconcile z historii).
     *   Powrót `reconcile → unset` jest dozwolony, bo K1 każe nim oddać rachunek drugiemu modułowi;
     *   bez historii droga `reconcile → unset → import` obchodziłaby zakaz P2.
     *
     * Zmiana na ten sam tryb nie jest odmawiana; kto zapisuje, traktuje ją jako brak zmiany.
     *
     * @return string|null kod REFUSE_* albo null, gdy zmiana jest dozwolona
     */
    public static function changeRefusal(string $from, string $to, bool $canBeConciliated, bool $everReconcile): ?string
    {
        if (!self::isKnown($to)) {
            return self::REFUSE_UNKNOWN_MODE;
        }
        if ($to === self::MODE_RECONCILE && !$canBeConciliated) {
            return self::REFUSE_NOT_CONCILIABLE;
        }
        if ($to === self::MODE_IMPORT && ($everReconcile || self::normalize($from) === self::MODE_RECONCILE)) {
            return self::REFUSE_RECONCILE_TO_IMPORT;
        }
        return null;
    }
}
