<?php

namespace BankImport\Ebics;

/**
 * Kod wyjścia polecenia `bin/receive` (§20 B-14), czytany przez harmonogram systemu. Szczegóły są
 * w dzienniku odbioru; kod mówi tylko, czy ktoś musi zajrzeć.
 */
final class ExitCode
{
    /** Pobrano paczki albo bank nie miał danych. */
    public const OK = 0;
    /** Błąd zapisu, przekazania, transportu albo kluczy banku: wymaga sprawdzenia. */
    public const FAILED = 1;
    /** Paczka w archiwum, ale los potwierdzenia nieznany; następny przebieg to wyjaśni (§5 krok 6). */
    public const UNCERTAIN = 2;
    /** Inny przebieg trzyma blokadę; ten nie kontaktował się z bankiem (§4.3). */
    public const LOCKED = 3;
    /** Odmowa startu: konfiguracja, środowisko, plik kluczy użytkownika (EX_CONFIG z sysexits.h). */
    public const START_REFUSED = 78;

    /** Błąd ma pierwszeństwo przed niepewnością: niepewność wyjaśni się sama, błąd nie. */
    public static function fromReport(RunReport $report): int
    {
        if ($report->skippedLocked) {
            return self::LOCKED;
        }
        if ($report->failed) {
            return self::FAILED;
        }
        return $report->uncertain ? self::UNCERTAIN : self::OK;
    }
}
