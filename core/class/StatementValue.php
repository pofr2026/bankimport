<?php

namespace BankImport;

/**
 * Strict reading of the amounts and dates of a statement file by the import
 * (docs/specs/poprawki-importu.md §2): the notation of the file alone decides, never the user's
 * language, and a text that is not in that notation is refused instead of becoming another amount,
 * sign or day.
 *
 * Exceptions carry a constant code and never the refused text, which comes from an untrusted file.
 */
final class StatementValue
{
    public const INVALID_AMOUNT = 'invalid_amount';
    public const INVALID_DIRECTION = 'invalid_direction';
    public const INVALID_DATE = 'invalid_date';

    /** `CdtDbtInd` → sign of the amount. */
    private const DIRECTIONS = ['CRDT' => 1, 'DBIT' => -1];

    /*
     * At most 12 digits before the decimals, without leading zeros: more than any statement holds, and a
     * float still keeps the cents.
     */

    /** German notation: comma before one or two decimals, dots only between groups of three digits. */
    private const CSV_GERMAN_AMOUNT = '/\A[+-]?(?:0*\d{1,12}|\d{1,3}(?:\.\d{3}){1,3}),\d{1,2}\z/';

    /**
     * Plain notation: a dot before one or two decimals, or no decimals. A dot before exactly three
     * digits is refused: `1.234` may mean 1234 or 1.234, and nothing in the file decides it.
     */
    private const CSV_PLAIN_AMOUNT = '/\A[+-]?0*\d{1,12}(?:\.\d{1,2})?\z/';

    /** DD.MM.YY: the export writes a two-digit year; any other length is refused, never cut. */
    private const CSV_DATE = '/\A(\d{2})\.(\d{2})\.(\d{2})\z/';
    private const CSV_CENTURY = '20';

    /** Non-negative `xs:decimal`, the type of ISO 20022 amounts: no comma, exponent or minus. */
    private const CAMT_AMOUNT = '/\A\+?(?:0*\d{1,12}(?:\.\d*)?|\.\d+)\z/';

    /**
     * @throws \InvalidArgumentException INVALID_AMOUNT
     */
    public static function csvAmount(string $text): float
    {
        $text = trim($text);
        if (preg_match(self::CSV_GERMAN_AMOUNT, $text) === 1) {
            return (float) str_replace(['.', ','], ['', '.'], $text);
        }
        if (preg_match(self::CSV_PLAIN_AMOUNT, $text) === 1) {
            return (float) $text;
        }
        throw new \InvalidArgumentException(self::INVALID_AMOUNT);
    }

    /**
     * The amount earlier versions made of this text for a user whose language writes a comma between
     * thousands (they removed the commas). It is part of the import key of the lines imported so, by which
     * the import recognizes them (EntryRecognition::MISREAD).
     *
     * @param string $text text accepted by csvAmount()
     */
    public static function formerCsvAmount(string $text): float
    {
        return (float) str_replace(',', '', trim($text));
    }

    /**
     * @return string `YYYY-MM-DD`
     * @throws \InvalidArgumentException INVALID_DATE
     */
    public static function csvDate(string $text): string
    {
        if (preg_match(self::CSV_DATE, trim($text), $parts) === 1) {
            [, $day, $month, $year] = $parts;
            $year = self::CSV_CENTURY . $year;
            if (checkdate((int) $month, (int) $day, (int) $year)) {
                return $year . '-' . $month . '-' . $day;
            }
        }
        throw new \InvalidArgumentException(self::INVALID_DATE);
    }

    /**
     * The magnitude of a camt amount element.
     *
     * @throws \InvalidArgumentException INVALID_AMOUNT
     */
    public static function camtAmount(\SimpleXMLElement $amount): float
    {
        $text = trim((string) $amount);
        if (preg_match(self::CAMT_AMOUNT, $text) !== 1) {
            throw new \InvalidArgumentException(self::INVALID_AMOUNT);
        }
        return (float) $text;
    }

    /**
     * `Amt` with the sign of `CdtDbtInd`: how every camt block (entry, balance, net total) carries a
     * signed amount. Namespace-stripped children.
     *
     * @throws \InvalidArgumentException INVALID_AMOUNT or INVALID_DIRECTION
     */
    public static function signedAmount(\SimpleXMLElement $node): float
    {
        $amount = self::camtAmount($node->Amt);
        $sign = self::DIRECTIONS[(string) $node->CdtDbtInd] ?? null;
        if ($sign === null) {
            throw new \InvalidArgumentException(self::INVALID_DIRECTION);
        }
        return $sign * $amount;
    }
}
