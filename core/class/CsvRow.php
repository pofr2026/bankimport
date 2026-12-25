<?php

namespace BankImport;

/**
 * One row of a CSV bank statement (the camt.052 CSV export the module imports), read the same way
 * by the import and the preview.
 *
 * The escape character is passed explicitly: PHP 8.4+ deprecates relying on the default of
 * fgetcsv()'s $escape, whose default is due to change. The value is that old default, so parsing
 * stays byte-for-byte what it was (a backslash before a quote does not end a quoted field); an
 * empty escape would change the fields of such rows and with them the import key.
 */
class CsvRow
{
    private const DELIMITER = ';';
    private const ENCLOSURE = '"';
    private const ESCAPE = '\\';
    private const PENDING = 'vorgemerkt';
    private const UTF8 = 'UTF-8';

    /**
     * @param resource $handle Open file handle positioned at the next row.
     * @return array|false The row's fields, or false at end of file (as fgetcsv()).
     */
    public static function read($handle)
    {
        return fgetcsv($handle, 0, self::DELIMITER, self::ENCLOSURE, self::ESCAPE);
    }

    /**
     * The encoding of a CSV file: UTF-8 when the whole file is valid UTF-8, whatever the user chose
     * (ISO-8859-1 text with an umlaut is not), otherwise the chosen one.
     *
     * @return ?string null when UTF-8 was chosen for a file that is not UTF-8
     */
    public static function encodingOf(string $content, string $chosen): ?string
    {
        if (preg_match('//u', $content) === 1) {
            return self::UTF8;
        }
        return self::isUtf8Name($chosen) ? null : $chosen;
    }

    /**
     * The row as UTF-8.
     *
     * @param list<string> $row
     * @return list<string>
     */
    public static function toUtf8(array $row, string $encoding): array
    {
        return self::isUtf8Name($encoding) ? $row
            : array_map(static fn(?string $field): string => (string) iconv($encoding, self::UTF8 . '//TRANSLIT', (string) $field), $row);
    }

    /** An empty name is UTF-8: the row is taken as it is, as before. */
    private static function isUtf8Name(string $encoding): bool
    {
        return in_array(strtoupper($encoding), array('', self::UTF8), true);
    }

    /**
     * Whether the bank marks the row as not booked yet (`Umsatz vorgemerkt` in the column `Info`).
     * A row without that column is taken as booked, as before.
     *
     * @param string $info the column `Info`, '' when the row has none
     */
    public static function isNotBooked(string $info): bool
    {
        return stripos($info, self::PENDING) !== false;
    }
}
