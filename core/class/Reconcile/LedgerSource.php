<?php

namespace BankImport\Reconcile;

require_once __DIR__ . '/LedgerLine.php';

/**
 * Strona Dolibarra jednego rachunku, tak jak potrzebuje jej ReconcileService
 * (docs/specs/tryb-uzgadniaj.md §7.1, §8, §28). Klej czyta ją z bazy przy każdym przeliczeniu
 * (bez bufora, §7.5); testy jednostkowe podają ją z pamięci. Tylko odczyt.
 */
interface LedgerSource
{
    /** Kod wyjątku, gdy strony Dolibarra nie da się odczytać (zapytanie, kwota poza zakresem). */
    public const UNREADABLE = 'ledger_unreadable';

    /**
     * Linie rachunku z datą operacji w przedziale [$from, $to] (RRRR-MM-DD, obie granice włącznie).
     *
     * @return list<LedgerLine>
     * @throws \RuntimeException z komunikatem UNREADABLE
     */
    public function lines(string $from, string $to): array;

    /**
     * Saldo rachunku w Dolibarrze na koniec dnia $date, w jednostkach minimalnych ze znakiem.
     *
     * @throws \RuntimeException z komunikatem UNREADABLE
     */
    public function balanceAt(string $date): int;
}
