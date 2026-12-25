<?php

namespace BankImport\Tests\Unit;

use BankImport\CsvRow;
use BankImport\Tests\Support\Deprecations;
use PHPUnit\Framework\TestCase;

/**
 * Czytanie wierszy CSV wyciągu (docs/specs/tryb-uzgadniaj.md §34): jawny znak ucieczki daje
 * dokładnie to samo parsowanie co dawne `fgetcsv($handle, 0, ';')` bez `$escape`. Oczekiwane
 * wiersze zapisano z dawnego wywołania (PHP 8.3, §34.2); wiersze 3 i 4 fikstury rozróżniają
 * ucieczkę `\` od pustej (inna liczba pól albo inna treść). Brak deprecacji ma znaczenie tylko na
 * PHP 8.4+: dowodzi go przebieg tego testu w kontenerze harnessu (PHP 8.5), nie CI (8.1, 8.3).
 */
class CsvRowTest extends TestCase
{
    private const FIXTURE = __DIR__ . '/../fixtures/csv/escape.csv';

    /** Wiersze fikstury, jak zwracało je `fgetcsv($handle, 0, ';')` przed zmianą. */
    private const EXPECTED_ROWS = [
        ['Buchungstag', 'Verwendungszweck', 'Betrag'],
        ['02.03.26', 'Rechnung "RE-0042" Teil 1', '119,00'],
        ['03.03.26', 'Pfad C:\\Daten\\";Rest', '-25,00'],
        ['04.03.26', 'Zitat \\"innen\\" Ende', '10,00'],
        ['05.03.26', 'ohne\\Anfuehrung', '5,00'],
        ['06.03.26', "Zeile 1\nZeile 2", '7,50'],
    ];

    public function test_rows_parse_exactly_as_before_and_without_deprecation(): void
    {
        $handle = fopen(self::FIXTURE, 'r');
        $this->assertNotFalse($handle);
        $rows = [];
        try {
            $deprecations = Deprecations::during(static function () use ($handle, &$rows): void {
                while (($row = CsvRow::read($handle)) !== false) {
                    $rows[] = $row;
                }
            });
        } finally {
            fclose($handle);
        }

        $this->assertSame(self::EXPECTED_ROWS, $rows);
        $this->assertSame([], $deprecations);
    }

    /** The file decides when it can: only text that is not UTF-8 leaves the choice to the user. */
    public function test_a_utf8_file_is_read_as_utf8_whatever_was_chosen(): void
    {
        $latin = iconv('UTF-8', 'ISO-8859-1', 'Müller');
        foreach (['UTF-8', 'utf-8', 'ISO-8859-1', ''] as $chosen) {
            $this->assertSame('UTF-8', CsvRow::encodingOf("Name\nMüller", $chosen), $chosen);
            $this->assertSame('UTF-8', CsvRow::encodingOf('ASCII', $chosen), $chosen);
        }
        $this->assertSame('ISO-8859-1', CsvRow::encodingOf($latin, 'ISO-8859-1'));
        $this->assertNull(CsvRow::encodingOf($latin, 'UTF-8'));
        $this->assertSame(['Müller', 'x'], CsvRow::toUtf8([$latin, 'x'], 'ISO-8859-1'));
        $this->assertSame(['Müller', 'x'], CsvRow::toUtf8(['Müller', 'x'], 'UTF-8'));
    }
}
