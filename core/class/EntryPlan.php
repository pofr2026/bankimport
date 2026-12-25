<?php

namespace BankImport;

require_once __DIR__ . '/FeeSplitter.php';
require_once __DIR__ . '/EntryText.php';
require_once __DIR__ . '/ImportKey.php';
require_once __DIR__ . '/RemittanceRef.php';
require_once __DIR__ . '/StatementValue.php';

/**
 * Pure planner: turns ONE parsed bank entry into the list of bank line(s) to write,
 * with zero Dolibarr coupling and without touching the database.
 *
 * This is the behaviour-preserving extraction of the line-building logic that used to
 * live inline in BankImport::processXmlEntry()/processRow(). Pulling it out lets the new
 * import preview render exactly what a commit would write — the same plan feeds both the
 * dry-run preview and the actual write loop, so "preview == commit" holds by construction
 * rather than by keeping two code paths in sync. It also makes the logic unit-testable
 * without a live Dolibarr, mirroring FeeSplitter and StatementSummary (see tests/bootstrap.php).
 *
 * What stays OUTSIDE this class (in the Dolibarr glue) and why:
 *   - Turning a day into a timestamp (dol_mktime) is a Dolibarr function. Beyond mere
 *     availability, the import_key hashes the booking-date timestamp, so the glue must keep
 *     producing that timestamp exactly as before to stay dedup-compatible with already-stored
 *     rows. The glue reads the dates and the CSV amount (StatementValue) and passes them in.
 *   - The fee line's human label: only the BASE text ("Bank fee") is passed in, composed by
 *     the caller from the lang file. This class stays i18n-agnostic, exactly like FeeSplitter.
 *   - Duplicate detection (ImportedEntries reads the lines, EntryRecognition decides) and the write
 *     (Account::addline).
 *
 * Plan shape (returned by both planners):
 *   [
 *     'dateo' => int, 'datev' => int,
 *     'num_chq' => string,           // AcctSvcrRef (XML) / mandate reference (CSV)
 *     'owner_other' => string, 'bank_other' => string,
 *     'note' => string,              // private note; never the counterparty IBAN (D0a)
 *     'label' => string,             // principal line label
 *     'is_split' => bool,            // true only when an embedded fee was broken out
 *     'lines' => array<int, array{amount: float, label: string, import_key: string, is_fee: bool}>,
 *     'line_ref' => array{structured_ref: ?string, structured_ref_type: ?string, invoice_ref_token: ?string, counterparty_iban: ?string},
 *                                    // keystone matching keys (spec §3); IBAN raw, HMAC'd by the glue.
 *                                    // Pertains to the principal line; the glue keys it on that fk_bank.
 *   ]
 */
class EntryPlan
{
    /** Same length cap the previous inline code applied to stored labels/owners. */
    private const MAX_LABEL = 255;

    /**
     * Plan a single namespace-stripped CAMT.053 <Ntry>.
     *
     * @param \SimpleXMLElement $ntry         Namespace-stripped <Ntry> element.
     * @param int               $dateo        Booking-date timestamp (parsed by the glue via dol_mktime).
     * @param int               $datev        Value-date timestamp (parsed by the glue).
     * @param bool              $splitFees    Whether to break out an embedded same-currency fee.
     * @param string            $feeLabelBase i18n base text for a fee line (e.g. "Bank fee").
     * @param bool              $cutAnywhere  Cut long texts as earlier versions did, to find their import key.
     * @return array See class docblock for the shape.
     * @throws \InvalidArgumentException a StatementValue code when the amount or its direction is not readable
     */
    public static function planXmlEntry(\SimpleXMLElement $ntry, int $dateo, int $datev, bool $splitFees, string $feeLabelBase, bool $cutAnywhere = false): array
    {
        $datev = self::resolveValueDate($dateo, $datev);

        $amount = StatementValue::signedAmount($ntry);
        $cdtDbt = (string) $ntry->CdtDbtInd;

        $transactionId = trim((string) $ntry->AcctSvcrRef);

        // Counterparty name, remittance text, IBAN and BIC: one reader shared with the reconcile
        // parser (EntryText, W-7). Only the first NtryDtls block, as before.
        $details = array();
        if (isset($ntry->NtryDtls->TxDtls)) {
            foreach ($ntry->NtryDtls->TxDtls as $tx) {
                $details[] = EntryText::ofDetail($tx, $cdtDbt);
            }
        }
        $text = EntryText::combine($details, (string) $ntry->AddtlNtryInf);
        $label = $text['label'];
        $owner_other = $text['owner'];
        $iban_other = $text['iban'];
        $bank_other = $text['bic'];

        $label = self::limitString($label, $cutAnywhere);
        $owner_other = self::limitString($owner_other, $cutAnywhere);

        // Private note: the transaction ref only. The counterparty IBAN is deliberately NOT written
        // (D0a): llx_bank.note is plain text that Dolibarr also logs inside the INSERT at debug level.
        // Matching uses line_ref (IBAN HMAC'd by the glue) and dedup the import key, never the note.
        $note = ($transactionId !== '') ? 'AcctSvcrRef=' . $transactionId : '';

        // $ref (the 7th ImportKey::build slot) is unused on the XML path; keep '' to match
        // the original key derivation byte-for-byte.
        $ref = '';

        $split = $splitFees ? FeeSplitter::extract($ntry) : null;

        if ($split === null) {
            $lines = array(array(
                'amount'     => $amount,
                'label'      => $label,
                'import_key' => ImportKey::build($transactionId, $iban_other, $owner_other, $amount, $label, $ref, $dateo),
                'is_fee'     => false,
            ));
            $isSplit = false;
        } else {
            // The two lines MUST carry different import keys (ImportKey hashes only the ref when
            // present and ignores the amount), so the fee line's ref is salted.
            $feeRef = ($transactionId !== '') ? self::feeReference($transactionId) : '';
            $feeLabel = self::buildFeeLabel($feeLabelBase, $label, $cutAnywhere);
            $lines = array(
                array(
                    'amount'     => $split['main_amount'],
                    'label'      => $label,
                    'import_key' => ImportKey::build($transactionId, $iban_other, $owner_other, $split['main_amount'], $label, $ref, $dateo),
                    'is_fee'     => false,
                ),
                array(
                    'amount'     => $split['fee_amount'],
                    'label'      => $feeLabel,
                    'import_key' => ImportKey::build($feeRef, $iban_other, $owner_other, $split['fee_amount'], $feeLabel, $ref, $dateo),
                    'is_fee'     => true,
                ),
            );
            $isSplit = true;
        }

        // Keystone matching keys (spec §3): the structured reference + Swico token come from
        // RemittanceRef; the counterparty IBAN is REUSED from $iban_other above rather than re-derived
        // (DRY). Raw here — the write glue pseudonymises the IBAN (HMAC, §9). Pertains to the principal
        // transaction, so the glue keys it on the principal line, not a split fee line.
        $lineRef = RemittanceRef::parse($ntry);
        $lineRef['counterparty_iban'] = ($iban_other !== '') ? $iban_other : null;

        return array(
            'dateo'       => $dateo,
            'datev'       => $datev,
            'num_chq'     => $transactionId,
            'owner_other' => $owner_other,
            'bank_other'  => $bank_other,
            'note'        => $note,
            'label'       => $label,
            'is_split'    => $isSplit,
            'lines'       => $lines,
            'line_ref'    => $lineRef,
        );
    }

    /** What the import key of an entry's fee line is made of instead of the entry's own reference. */
    public static function feeReference(string $transactionId): string
    {
        return $transactionId . ':fee';
    }

    /**
     * Plan a single CSV row (camt.052 v8 export). CSV carries no embedded-fee structure, so the
     * result is always one non-fee line. The amount is read by the glue (StatementValue::csvAmount())
     * and passed in; dates likewise. num_chq carries the mandate reference, matching the previous
     * addline() argument order.
     *
     * @param array<int|string, string> $data         Raw CSV row.
     * @param array<string, int>        $fieldMapping  Column-name -> index map (BankImport::$fieldMapping).
     * @param float                     $amount        Signed amount (StatementValue::csvAmount()).
     * @param int                       $dateo         Booking-date timestamp.
     * @param int                       $datev         Value-date timestamp.
     * @param bool                      $cutAnywhere   See planXmlEntry().
     * @return array See class docblock for the shape.
     */
    public static function planCsvRow(array $data, array $fieldMapping, float $amount, int $dateo, int $datev, bool $cutAnywhere = false): array
    {
        $datev = self::resolveValueDate($dateo, $datev);

        $label       = self::limitString((string) $data[$fieldMapping['payment_purpose']], $cutAnywhere);
        $ref         = trim($data[$fieldMapping['mandate_reference']]);
        $bank_other  = $data[$fieldMapping['counterparty_bic']];
        $iban_other  = $data[$fieldMapping['counterparty_iban']];
        $owner_other = $data[$fieldMapping['counterparty_name']];

        // CSV rows have no transaction id, so the import key falls back to the amount-composite
        // (transaction_id = null), exactly as the previous processRow() did.
        $import_key = ImportKey::build(null, $iban_other, $owner_other, $amount, $label, $ref, $dateo);

        return array(
            'dateo'       => $dateo,
            'datev'       => $datev,
            'num_chq'     => $ref,
            // The key is made of the whole name, as before; the column holds less.
            'owner_other' => self::limitString((string) $owner_other, $cutAnywhere),
            'bank_other'  => $bank_other,
            'note'        => self::buildNote($data, $fieldMapping),
            'label'       => $label,
            'is_split'    => false,
            'lines'       => array(array(
                'amount'     => $amount,
                'label'      => $label,
                'import_key' => $import_key,
                'is_fee'     => false,
            )),
            // CSV carries no structured/QR reference, but the counterparty IBAN is present — emit a
            // line_ref with the IBAN only so the own-transfer filter / L1 IBAN-match stay uniform
            // across import sources (spec §10). Structured fields stay null.
            'line_ref'    => array(
                'structured_ref'      => null,
                'structured_ref_type' => null,
                'invoice_ref_token'   => null,
                'counterparty_iban'   => ($iban_other !== '') ? $iban_other : null,
            ),
        );
    }

    /**
     * A missing value date defaults to the booking date: CAMT.053 may omit <ValDt> and a Haspa
     * CSV may leave the Valutadatum column blank (the glue then passes 0). Shared by both planners so this rule and its rationale have a single home.
     *
     * @param int $dateo Booking-date timestamp (assumed already validated as > 0).
     * @param int $datev Value-date timestamp, or <= 0 when absent.
     * @return int $datev when present, else $dateo.
     */
    private static function resolveValueDate(int $dateo, int $datev): int
    {
        return $datev > 0 ? $datev : $dateo;
    }

    /**
     * Compose a fee line's label from the i18n base and the principal label, then length-clamp it.
     * Kept identical to the former BankImport::buildFeeLabel(), only the base text is now injected
     * instead of read from $langs here.
     */
    private static function buildFeeLabel(string $feeLabelBase, string $baseLabel, bool $cutAnywhere): string
    {
        $text = $feeLabelBase;
        if ($baseLabel !== '') {
            $text .= ': ' . $baseLabel;
        }
        return self::limitString($text, $cutAnywhere);
    }

    /**
     * Build the CSV private note (collector reference, creditor id). The counterparty IBAN is
     * deliberately left out (D0a, see planXmlEntry()); it still feeds the import key and line_ref.
     *
     * @param array<int|string, string> $data
     * @param array<string, int>        $fieldMapping
     */
    private static function buildNote(array $data, array $fieldMapping): string
    {
        $note = '';
        $sep = '';

        if (!empty($data[$fieldMapping['collector_reference']])) {
            $note .= $sep . 'Sammlerreferenz=' . $data[$fieldMapping['collector_reference']];
            $sep = ' ';
        }
        if (!empty($data[$fieldMapping['creditor_id']])) {
            $note .= $sep . 'GlaeubigerId=' . $data[$fieldMapping['creditor_id']];
            $sep = ' ';
        }

        return $note;
    }

    /**
     * The first MAX_LABEL bytes of a text, without a character cut in half: the database refuses the
     * line of such a text. Every other text, also one that was not valid UTF-8 before, stays what it
     * always was, and so does the import key made of it. (No mbstring: the import does not need it.)
     *
     * @param bool $cutAnywhere the cut of earlier versions, which a database that accepts broken texts stored
     */
    private static function limitString(string $text, bool $cutAnywhere): string
    {
        $limited = substr($text, 0, self::MAX_LABEL);
        if ($cutAnywhere || strlen($text) <= self::MAX_LABEL || !self::isUtf8($text) || self::isUtf8($limited)) {
            return $limited;
        }
        return (string) preg_replace('/[\xC0-\xFF][\x80-\xBF]*\z/', '', $limited);
    }

    private static function isUtf8(string $text): bool
    {
        return preg_match('//u', $text) === 1;
    }

    /**
     * Adds to a plan of planXmlEntry() the keys EntryRecognition needs: 'bank_ref', 'former_keys', without a
     * reference 'is_camt' and, for the placeholder "0", 'split_keys' (described there). The other keys an entry without a reference may be
     * stored under: with its long text cut inside a character and, with the placeholder, with the other setting for
     * fees, which changes the amount of its main line.
     */
    public static function withKeys(array $plan, \SimpleXMLElement $ntry): array
    {
        $reference = $plan['num_chq'];
        $isReference = ImportKey::isReference($reference);
        $keys = $splitKeys = array();
        foreach ($isReference ? array() : ($reference === ImportKey::PLACEHOLDER ? array(false, true) : array(false)) as $split) {
            foreach (array(false, true) as $cutAnywhere) {
                $variant = self::planXmlEntry($ntry, $plan['dateo'], $plan['datev'], $split, '', $cutAnywhere);
                $keys[] = $variant['lines'][0]['import_key'];
                if ($variant['is_split']) {
                    $splitKeys[] = $variant['lines'][0]['import_key'];
                }
            }
        }
        $plan['bank_ref'] = $isReference ? $reference : '';
        $plan['former_keys'] = array_values(array_diff(array_unique($keys), array($plan['lines'][0]['import_key'])));
        if (!$isReference) {
            $plan['is_camt'] = true;
        }
        if ($reference === ImportKey::PLACEHOLDER) {
            $plan['split_keys'] = $splitKeys;
        }
        return $plan;
    }

    /**
     * Adds to a plan of planXmlEntry() what EntryRecognition needs of the names, and stores the other party under its
     * own name also from version .08 (EntryText::partyOf()). Only for an entry with a bank reference: without one the
     * name is part of the import key, so there it stays the one planXmlEntry() read.
     *
     * @return array the plan with 'party', 'former_owner' and, if need be, another 'owner_other'
     */
    public static function withParty(array $plan, \SimpleXMLElement $ntry): array
    {
        $party = EntryText::partyOf($ntry);
        $plan['former_owner'] = $plan['owner_other'];
        $plan['party'] = $party !== '' ? $party : $plan['owner_other'];
        if (ImportKey::isReference($plan['num_chq'])) {
            $plan['owner_other'] = self::limitString($plan['party'], false);
        }
        return $plan;
    }
}
