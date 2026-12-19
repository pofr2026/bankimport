<?php

namespace BankImport\Reconcile;

/**
 * Mostek sald (docs/specs/tryb-uzgadniaj.md §8): dowód, że listy braków są kompletne.
 *
 *   saldo zamknięcia wyciągu
 *     + suma linii Dolibarra bez pozycji w banku do dnia końca okresu
 *     − suma wpisów banku bez linii Dolibarra do tego dnia
 *     = oczekiwane saldo rachunku w Dolibarrze
 *
 * Różnica inna niż zero oznacza linie albo wpisy spoza wczytanego zakresu.
 */
final class ReconciliationBridge
{
    /** Klucz wyniku z różnicą niewyjaśnioną (ekran wyróżnia ją, gdy nie jest zerem). */
    public const DIFFERENCE = 'differenceMinor';

    /**
     * Wszystkie kwoty ze znakiem, w jednostkach minimalnych.
     *
     * @return array{closingBalanceMinor: int, ledgerOnlyMinor: int, bankOnlyMinor: int,
     *               expectedLedgerMinor: int, ledgerBalanceMinor: int, differenceMinor: int}
     *         differenceMinor = saldo Dolibarra − saldo oczekiwane
     */
    public static function compute(
        int $closingBalanceMinor,
        int $ledgerBalanceMinor,
        int $ledgerOnlyMinor,
        int $bankOnlyMinor
    ): array {
        $expected = $closingBalanceMinor + $ledgerOnlyMinor - $bankOnlyMinor;

        return [
            'closingBalanceMinor' => $closingBalanceMinor,
            'ledgerOnlyMinor'     => $ledgerOnlyMinor,
            'bankOnlyMinor'       => $bankOnlyMinor,
            'expectedLedgerMinor' => $expected,
            'ledgerBalanceMinor'  => $ledgerBalanceMinor,
            self::DIFFERENCE      => $ledgerBalanceMinor - $expected,
        ];
    }
}
