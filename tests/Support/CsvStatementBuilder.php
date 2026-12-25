<?php

namespace BankImport\Tests\Support;

/**
 * Builds a fictional CSV statement in the layout the import reads (camt.052 v8 CSV export, 17 columns).
 * A row names only the columns the test is about; the rest are fictional defaults.
 */
final class CsvStatementBuilder
{
    private const COLUMNS = [
        'account', 'bookingDate', 'valueDate', 'type', 'purpose', 'creditorId', 'mandate', 'customerRef', 'collectorRef',
        'original', 'expenses', 'name', 'iban', 'bic', 'amount', 'currency', 'info',
    ];

    private const HEADER = 'Auftragskonto;Buchungstag;Valutadatum;Buchungstext;Verwendungszweck;Glaeubiger ID;Mandatsreferenz;'
        . 'Kundenreferenz;Sammlerreferenz;Lastschrift Ursprungsbetrag;Auslagenersatz Ruecklastschrift;'
        . 'Beguenstigter/Zahlungspflichtiger;Kontonummer/IBAN;BIC (SWIFT-Code);Betrag;Waehrung;Info';

    private const DEFAULTS = [
        'account' => 'DE00999990000000000001', 'bookingDate' => '05.01.26', 'valueDate' => '05.01.26', 'type' => 'LASTSCHRIFT',
        'purpose' => 'Beitrag Januar', 'name' => 'Fikcja Verein e.V.', 'iban' => 'DE00999990000000000011',
        'bic' => 'FIKCDEZZXXX', 'amount' => '-25,00', 'currency' => 'EUR', 'info' => 'Umsatz gebucht',
    ];

    /** @param array<string, string> ...$rows */
    public static function csv(array ...$rows): string
    {
        $lines = [self::HEADER];
        foreach ($rows as $row) {
            $unknown = array_diff(array_keys($row), self::COLUMNS);
            if ($unknown !== []) {
                throw new \InvalidArgumentException('Unknown CSV columns: ' . implode(', ', $unknown));
            }
            $values = $row + self::DEFAULTS;
            $lines[] = implode(';', array_map(static fn(string $column): string => $values[$column] ?? '', self::COLUMNS));
        }
        return implode("\n", $lines) . "\n";
    }
}
