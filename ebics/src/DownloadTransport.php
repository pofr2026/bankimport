<?php

namespace BankImport\Ebics;

/**
 * Pobranie jednej paczki z banku (docs/specs/odbior-ebics.md §5, §18.1).
 *
 * Implementacja wywołuje `$persist(string $orderData, string $transactionId): bool` po odszyfrowaniu
 * danych, a przed potwierdzeniem odbioru: `true` oznacza potwierdzenie pozytywne, `false` negatywne.
 * Wyjątek z `$persist` przerywa pobranie bez potwierdzenia i wychodzi dalej. Błąd po powrocie
 * `$persist` (np. utracona odpowiedź na potwierdzenie) to wyjątek.
 */
interface DownloadTransport
{
    public function downloadOne(callable $persist): DownloadResult;
}
