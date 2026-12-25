<?php

namespace BankImport;

/**
 * Values of the file as the import stores them in a new bank line (docs/specs/obrona-stron.md §6). Dolibarr
 * prints the reference (`num_chq`) and the statement number (`num_releve`) as they are stored, inside a
 * quoted attribute and as page text, and the name of the other party (`emetteur`) as page text, so each is
 * stored without the characters that end that place in HTML. Every other character stays: an ordinary value is
 * unchanged. Whatever compares a reference of the file with a stored one compares what reference() gives
 * for both. The import key is not affected: it is computed from the values of the file.
 */
final class BankLineText
{
    private const TAG = ['<', '>'];
    private const ATTRIBUTE_END = '"';

    /** Also for the statement number. */
    public static function reference(string $value): string
    {
        return str_replace([...self::TAG, self::ATTRIBUTE_END], '', $value);
    }

    /** Quotes are ordinary in a name, and Dolibarr escapes it where it is an attribute. */
    public static function name(string $value): string
    {
        return str_replace(self::TAG, '', $value);
    }
}
