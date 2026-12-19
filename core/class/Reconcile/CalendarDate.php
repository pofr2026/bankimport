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

    /**
     * Stałe algorytmu shift() (H. Hinnant, „chrono-compatible low-level date algorithms”): era
     * to 400 lat kalendarza gregoriańskiego (146097 dni) liczona od 0000-03-01, 719468 dni przed
     * 1970-01-01. Liczby wpisane w shift() to stałe tego algorytmu: 1460 = 4 lata − 1 dzień,
     * 36524 = 100 lat, 146096 = era − 1 dzień, 365 dni roku, 153 dni pięciu miesięcy od marca.
     */
    private const DAYS_PER_ERA = 146097;
    private const DAYS_FROM_ERA_START_TO_EPOCH = 719468;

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
        [$year, $month, $day] = self::parts($date);
        return intdiv(gmmktime(0, 0, 0, $month, $day, $year), self::SECONDS_PER_DAY);
    }

    /**
     * Rok, miesiąc i dzień poprawnej daty `RRRR-MM-DD` jako liczby (np. dla funkcji dat Dolibarra w kleju).
     *
     * @return array{0: int, 1: int, 2: int}
     * @throws \InvalidArgumentException dla tekstu, który nie jest poprawną datą
     */
    public static function parts(string $date): array
    {
        if (!self::isValid($date)) {
            throw new \InvalidArgumentException('invalid_date');
        }
        return array_map('intval', explode('-', $date));
    }

    /**
     * Data przesunięta o podaną liczbę dni kalendarzowych (ujemna: wstecz), np. granice okna
     * linii wczytywanych przez klej (§8). Zamiana numeru dnia na datę samą arytmetyką
     * kalendarza gregoriańskiego (algorytm „civil from days”, H. Hinnant), bez zegara i strefy.
     *
     * @throws \InvalidArgumentException dla tekstu, który nie jest poprawną datą
     */
    public static function shift(string $date, int $days): string
    {
        $z = self::dayNumber($date) + $days + self::DAYS_FROM_ERA_START_TO_EPOCH;
        $era = intdiv($z >= 0 ? $z : $z - self::DAYS_PER_ERA + 1, self::DAYS_PER_ERA);
        $dayOfEra = $z - $era * self::DAYS_PER_ERA;
        $yearOfEra = intdiv($dayOfEra - intdiv($dayOfEra, 1460) + intdiv($dayOfEra, 36524) - intdiv($dayOfEra, 146096), 365);
        $dayOfYear = $dayOfEra - (365 * $yearOfEra + intdiv($yearOfEra, 4) - intdiv($yearOfEra, 100));
        $monthFromMarch = intdiv(5 * $dayOfYear + 2, 153);
        $day = $dayOfYear - intdiv(153 * $monthFromMarch + 2, 5) + 1;
        $month = $monthFromMarch < 10 ? $monthFromMarch + 3 : $monthFromMarch - 9;
        $year = $yearOfEra + $era * 400 + ($month <= 2 ? 1 : 0);
        return sprintf('%04d-%02d-%02d', $year, $month, $day);
    }
}
