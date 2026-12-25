<?php

namespace BankImport\Reconcile;

/**
 * Pamięć, której potrzebuje przeliczenie wczytanych plików, znana przed obliczeniem (docs/specs/tryb-uzgadniaj.md
 * §39.3). Przekroczenie `memory_limit` w środku kończy żądanie urwaną stroną, więc zakres, który się nie zmieści,
 * ma być odmową. Szczyt zależy od liczby pozycji (wpis, a wpis zbiorczy tyle razy, ile ma szczegółów), a prawie
 * nie od długości tekstów, dlatego rozmiar pliku nie jest dobrą miarą.
 */
final class RunMemory
{
    /** Szczyt na pozycję, przy górnym końcu pomiarów (§39.3: 6,3–9,5 KB zależnie od kształtu danych). */
    private const BYTES_PER_POSITION = 9600;

    /** Koniec wpisu i koniec szczegółu, z przedrostkiem przestrzeni nazw albo bez. */
    private const ENTRY_END = '~</(?:[\w.-]+:)?Ntry\s*>~';
    private const DETAIL_END = '~</(?:[\w.-]+:)?TxDtls\s*>~';

    private const UNITS = ['k' => 1024, 'm' => 1024 ** 2, 'g' => 1024 ** 3];

    /** Bajty potrzebne na przeliczenie pliku, który jest już w pamięci. */
    public static function needed(string $content): int
    {
        // Plik w UTF-16 ma między znakami znaczników bajty zerowe.
        $entries = preg_split(self::ENTRY_END, str_replace("\0", '', $content));
        // Ostatni kawałek to reszta pliku za ostatnim wpisem.
        array_pop($entries);
        $positions = 0;
        foreach ($entries as $entry) {
            $positions += max(1, preg_match_all(self::DETAIL_END, $entry));
        }
        return $positions * self::BYTES_PER_POSITION;
    }

    /** `memory_limit` z konfiguracji PHP w bajtach; null = bez limitu. */
    public static function limitBytes(string $setting): ?int
    {
        $bytes = (int) $setting * (self::UNITS[strtolower(substr(trim($setting), -1))] ?? 1);
        // Zapis, którego nie umiemy odczytać, nie może odmawiać każdego zakresu.
        return $bytes <= 0 ? null : $bytes;
    }
}
