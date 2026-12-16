<?php

namespace BankImport\Reconcile;

/**
 * Daty kalendarzowe `RRRR-MM-DD` trybu „uzgadniaj”: bez zegara, bez strefy serwera
 * (docs/specs/tryb-uzgadniaj.md §12). Data z pliku jest brana dokładnie tak, jak ją
 * zapisał bank; przeliczenie na strefę instalacji dawałoby różne wyniki na różnych
 * serwerach.
 */
final class CalendarDate
{
    private const DATE_PATTERN = '/\A(\d{4})-(\d{2})-(\d{2})\z/';

    /** Data ISO z opcjonalnym czasem i przesunięciem strefy, jak w `ISODate` i `ISODateTime`. */
    private const DATE_OR_DATE_TIME_PATTERN = '/\A(\d{4}-\d{2}-\d{2})(?:T\d{2}:\d{2}:\d{2}(?:\.\d+)?)?(?:Z|[+-]\d{2}:\d{2})?\z/';

    private const SECONDS_PER_DAY = 86400;

    /** Czy tekst jest istniejącą datą kalendarzową w postaci `RRRR-MM-DD`. */
    public static function isValid(string $date): bool
    {
        return preg_match(self::DATE_PATTERN, $date, $parts) === 1
            && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]);
    }

    /**
     * Część z datą z `ISODate` albo `ISODateTime`, bez przeliczania stref; null, gdy
     * tekst nie ma tej postaci albo data nie istnieje.
     */
    public static function datePart(string $text): ?string
    {
        if (preg_match(self::DATE_OR_DATE_TIME_PATTERN, $text, $parts) !== 1 || !self::isValid($parts[1])) {
            return null;
        }
        return $parts[1];
    }

    /**
     * Numer dnia (dni od 1970-01-01) do liczenia odstępów w dniach kalendarzowych.
     * Liczony w UTC z samych liczb daty, więc nie zależy od strefy serwera ani od zegara.
     *
     * @throws \InvalidArgumentException dla tekstu, który nie jest poprawną datą
     */
    public static function dayNumber(string $date): int
    {
        if (!self::isValid($date)) {
            throw new \InvalidArgumentException('invalid_date');
        }
        [$year, $month, $day] = array_map('intval', explode('-', $date));
        return intdiv(gmmktime(0, 0, 0, $month, $day, $year), self::SECONDS_PER_DAY);
    }
}
