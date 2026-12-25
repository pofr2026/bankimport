<?php

namespace BankImport;

/**
 * Pure reader of the human text of a CAMT entry: counterparty name, remittance text, counterparty
 * IBAN and BIC (docs/specs/tryb-uzgadniaj.md §31, W-7).
 *
 * One implementation for both paths: the import plan (EntryPlan::planXmlEntry(), whose label, owner,
 * IBAN and BIC feed the written line and the import key; the owner of an entry with a reference comes
 * from partyOf()) and the reconcile parser, which keeps the name (from partyOfDetail() first, §41) and
 * the text (to describe bank positions, W-7) and the counterparty account, IBAN or `Othr/Id` (for the
 * read contract of other modules, W1, §35), in memory only; the BIC never enters the reconcile model.
 *
 * Every field is best-effort: a missing block yields '' (real files omit what does not apply).
 */
final class EntryText
{
    /** `CdtDbtInd` of an incoming payment: the counterparty is the debtor; any other value, the creditor. */
    public const CREDIT = 'CRDT';

    /** Separator of the texts of several transaction details in one label. */
    private const TEXT_SEPARATOR = ' | ';

    /**
     * IBAN length per country (ISO 13616 registry). A text is masked only where a country code,
     * exactly its length and the check digits agree, so references and invoice numbers stay.
     */
    private const IBAN_LENGTHS = [
        'AD' => 24, 'AE' => 23, 'AL' => 28, 'AT' => 20, 'AZ' => 28, 'BA' => 20, 'BE' => 16, 'BG' => 22, 'BH' => 22,
        'BI' => 27, 'BR' => 29, 'BY' => 28, 'CH' => 21, 'CR' => 22, 'CY' => 28, 'CZ' => 24, 'DE' => 22, 'DJ' => 27,
        'DK' => 18, 'DO' => 28, 'EE' => 20, 'EG' => 29, 'ES' => 24, 'FI' => 18, 'FK' => 18, 'FO' => 18, 'FR' => 27,
        'GB' => 22, 'GE' => 22, 'GI' => 23, 'GL' => 18, 'GR' => 27, 'GT' => 28, 'HN' => 28, 'HR' => 21, 'HU' => 28,
        'IE' => 22, 'IL' => 23, 'IQ' => 23, 'IS' => 26, 'IT' => 27, 'JO' => 30, 'KW' => 30, 'KZ' => 20, 'LB' => 28,
        'LC' => 32, 'LI' => 21, 'LT' => 20, 'LU' => 20, 'LV' => 21, 'LY' => 25, 'MC' => 27, 'MD' => 24, 'ME' => 22,
        'MK' => 19, 'MN' => 20, 'MR' => 27, 'MT' => 31, 'MU' => 30, 'NI' => 28, 'NL' => 18, 'NO' => 15, 'OM' => 23,
        'PK' => 24, 'PL' => 28, 'PS' => 29, 'QA' => 29, 'RO' => 24, 'RS' => 22, 'RU' => 33, 'SA' => 24, 'SC' => 31,
        'SD' => 18, 'SE' => 24, 'SI' => 19, 'SK' => 24, 'SM' => 27, 'SO' => 23, 'ST' => 25, 'SV' => 28, 'TL' => 23,
        'TN' => 24, 'TR' => 26, 'UA' => 29, 'VA' => 22, 'VG' => 24, 'XK' => 20, 'YE' => 30,
    ];

    /** ISO 13616 check: the rearranged number modulo IBAN_MODULUS equals IBAN_REMAINDER. */
    private const IBAN_MODULUS = 97;
    private const IBAN_REMAINDER = 1;
    /** Country code and check digits (moved to the end for the check; StatementRegister masks the rest). */
    public const IBAN_HEAD_LENGTH = 4;
    /** Letters count from 10 (A) in the check. */
    private const IBAN_LETTER_OFFSET = 55;

    /** What replaces a masked IBAN (the same mark as the account number in statement ids). */
    public const MASK = '*';

    /**
     * One `TxDtls`: remittance text (`RmtInf/Ustrd`, else `AddtlTxInf`), counterparty name (`Nm` of
     * the debtor for a credit, of the creditor otherwise, else the initiating party), IBAN and BIC
     * (`BICFI`, else `BIC`) of the counterparty's account and agent, and the account's `Othr/Id`
     * (read only by the reconcile parser, docs/specs/tryb-uzgadniaj.md §35; the import ignores it).
     *
     * @param \SimpleXMLElement $tx          children reachable by property access (namespace stripped,
     *                                       or the element taken in its namespace context)
     * @param string            $creditDebit `CdtDbtInd` that decides the direction
     * @return array{text: string, name: string, iban: string, bic: string, otherId: string}
     */
    public static function ofDetail(\SimpleXMLElement $tx, string $creditDebit): array
    {
        $partyTag = self::partyTag($creditDebit);
        [$acctTag, $agtTag] = [$partyTag . 'Acct', $partyTag . 'Agt'];

        $text = self::xmlText($tx, ['RmtInf', 'Ustrd']);
        if ($text === '') {
            $text = self::xmlText($tx, ['AddtlTxInf']);
        }
        $name = self::xmlText($tx, ['RltdPties', $partyTag, 'Nm']);
        if ($name === '') {
            $name = self::xmlText($tx, ['RltdPties', 'InitgPty', 'Pty', 'Nm']);
        }
        $bic = self::xmlText($tx, ['RltdAgts', $agtTag, 'FinInstnId', 'BICFI']);
        if ($bic === '') {
            $bic = self::xmlText($tx, ['RltdAgts', $agtTag, 'FinInstnId', 'BIC']);
        }

        return [
            'text' => $text,
            'name' => $name,
            'iban' => self::xmlText($tx, ['RltdPties', $acctTag, 'Id', 'IBAN']),
            'bic'  => $bic,
            'otherId' => self::xmlText($tx, ['RltdPties', $acctTag, 'Id', 'Othr', 'Id']),
        ];
    }

    /**
     * Name of the other party of a whole entry: the first one its details have, also from `Pty/Nm`, where version
     * .08 puts it. The import stores it for an entry with a reference (EntryPlan::withParty()). ofDetail() must not
     * read that one: its name is part of the import key of an entry without a reference.
     */
    public static function partyOf(\SimpleXMLElement $ntry): string
    {
        foreach (isset($ntry->NtryDtls->TxDtls) ? $ntry->NtryDtls->TxDtls : [] as $tx) {
            $name = self::partyOfDetail($tx, (string) $ntry->CdtDbtInd);
            if ($name !== '') {
                return $name;
            }
        }
        return '';
    }

    /** Name of the other party of one detail, where version .08 has it (`Pty/Nm`) or earlier ones (`Nm`); '' without one. */
    public static function partyOfDetail(\SimpleXMLElement $tx, string $creditDebit): string
    {
        foreach ([['Pty', 'Nm'], ['Nm']] as $path) {
            $name = self::xmlText($tx, ['RltdPties', self::partyTag($creditDebit), ...$path]);
            if ($name !== '') {
                return $name;
            }
        }
        return '';
    }

    private static function partyTag(string $creditDebit): string
    {
        return $creditDebit === self::CREDIT ? 'Dbtr' : 'Cdtr';
    }

    /**
     * The text of a whole entry from its details: texts joined in order, the first non-empty name,
     * IBAN and BIC; without any detail text, the entry's `AddtlNtryInf`. Not length-limited.
     *
     * @param list<array{text: string, name: string, iban?: string, bic?: string}> $details
     * @return array{label: string, owner: string, iban: string, bic: string}
     */
    public static function combine(array $details, string $additionalInfo): array
    {
        $texts = [];
        $first = ['name' => '', 'iban' => '', 'bic' => ''];
        foreach ($details as $detail) {
            if ($detail['text'] !== '') {
                $texts[] = $detail['text'];
            }
            foreach (array_keys($first) as $field) {
                if ($first[$field] === '' && ($detail[$field] ?? '') !== '') {
                    $first[$field] = $detail[$field];
                }
            }
        }
        $label = implode(self::TEXT_SEPARATOR, $texts);

        return [
            'label' => $label === '' ? trim($additionalInfo) : $label,
            'owner' => $first['name'],
            'iban'  => $first['iban'],
            'bic'   => $first['bic'],
        ];
    }

    /**
     * $text with every valid IBAN (country code, its registry length, check digits; written in one
     * piece or in groups separated by single spaces, upper case) replaced by MASK. For texts shown on
     * screen, where a payer may have typed an account number into the remittance text.
     */
    public static function maskIbans(string $text): string
    {
        if (preg_match_all('/(?<![A-Za-z0-9])[A-Z]{2}[0-9]{2}/', $text, $starts, PREG_OFFSET_CAPTURE) === 0) {
            return $text;
        }
        // From the end, so earlier offsets stay valid after a replacement.
        foreach (array_reverse($starts[0]) as [$head, $offset]) {
            $length = self::IBAN_LENGTHS[substr($head, 0, 2)] ?? null;
            if ($length === null) {
                continue;
            }
            $span = self::ibanSpan($text, $offset, $length);
            if ($span !== null) {
                $text = substr_replace($text, self::MASK, $offset, $span);
            }
        }
        return $text;
    }

    /** Length in $text of the IBAN of $length characters starting at $offset, or null. */
    private static function ibanSpan(string $text, int $offset, int $length): ?int
    {
        $characters = '';
        $position = $offset;
        $end = strlen($text);
        while ($position < $end && strlen($characters) < $length) {
            $char = $text[$position];
            if (ctype_upper($char) || ctype_digit($char)) {
                $characters .= $char;
            } elseif (!($char === ' ' && $characters !== '' && $position + 1 < $end && ctype_alnum($text[$position + 1]))) {
                break;
            }
            $position++;
        }
        if (strlen($characters) !== $length || ($position < $end && ctype_alnum($text[$position]))) {
            return null;
        }
        return self::validChecksum($characters) ? $position - $offset : null;
    }

    /**
     * Whether $candidate (canonical: upper case, no separators) is an IBAN by the same rule as
     * maskIbans(): a registry country, exactly its length, valid check digits. Also the counterparty
     * account of the reconcile read contract (Reconcile\CounterpartyAccount, §35) uses it.
     */
    public static function isIban(string $candidate): bool
    {
        $length = self::IBAN_LENGTHS[substr($candidate, 0, 2)] ?? null;
        return $length !== null && strlen($candidate) === $length && preg_match('/\A[A-Z]{2}[0-9]{2}[A-Z0-9]+\z/', $candidate) === 1
            && self::validChecksum($candidate);
    }

    private static function validChecksum(string $iban): bool
    {
        $rearranged = substr($iban, self::IBAN_HEAD_LENGTH) . substr($iban, 0, self::IBAN_HEAD_LENGTH);
        $remainder = 0;
        foreach (str_split($rearranged) as $char) {
            $digits = ctype_digit($char) ? $char : (string) (ord($char) - self::IBAN_LETTER_OFFSET);
            foreach (str_split($digits) as $digit) {
                $remainder = ($remainder * 10 + (int) $digit) % self::IBAN_MODULUS;
            }
        }
        return $remainder === self::IBAN_REMAINDER;
    }

    /**
     * Text at $path below $node, trimmed; '' when any step is missing. Moved verbatim from
     * EntryPlan::xmlText() (before that BankImport::xmlText()).
     *
     * @param mixed $node
     * @param list<string> $path
     */
    private static function xmlText($node, array $path): string
    {
        foreach ($path as $key) {
            if (!($node instanceof \SimpleXMLElement) || !isset($node->{$key})) {
                return '';
            }
            $node = $node->{$key};
        }
        return trim((string) $node);
    }
}
