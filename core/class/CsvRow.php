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

    /**
     * @param resource $handle Open file handle positioned at the next row.
     * @return array|false The row's fields, or false at end of file (as fgetcsv()).
     */
    public static function read($handle)
    {
        return fgetcsv($handle, 0, self::DELIMITER, self::ENCLOSURE, self::ESCAPE);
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
