<?php

namespace BankImport\Ebics;

/**
 * Typy zleceń EBICS, które zna odbiornik (docs/specs/odbior-ebics.md §8.4): pobranie i wymiana
 * kluczy, żadnej wysyłki. Test kontraktowy EB-18 sprawdza, że kod odbiornika używa tylko klas
 * zleceń biblioteki z tej listy; `DownloadResponseGuard` wysyła tylko inicjalizacje z DOWNLOAD.
 * Zabezpieczenie po stronie oprogramowania; gwarancją jest potwierdzenie banku W-1.
 */
final class AllowedOrders
{
    /** Zlecenia pobrania wysyłane przez przebieg odbiornika. */
    public const DOWNLOAD = ['BTD'];
    /** Zlecenia inicjalizacji kluczy (procedura kluczy, §8.2, D6-4). */
    public const KEY_MANAGEMENT = ['INI', 'HIA', 'HPB'];

    /** @return list<string> */
    public static function all(): array
    {
        return array_merge(self::DOWNLOAD, self::KEY_MANAGEMENT);
    }
}
