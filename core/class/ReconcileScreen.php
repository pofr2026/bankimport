<?php

namespace BankImport;

use BankImport\Reconcile\LedgerAccount;
use BankImport\Reconcile\StatementRegister;

require_once __DIR__ . '/EntryText.php';
require_once __DIR__ . '/Reconcile/StatementRegister.php';

/**
 * What the reconcile result screen (reconcile.php, docs/specs/tryb-uzgadniaj.md §31) shares with its
 * tests: the right, the page, the language-key prefixes of every code the screen shows, and the text
 * rule of the screen (descriptions without account numbers). No database, no HTTP.
 */
final class ReconcileScreen
{
    /** Right `bankimport` / RIGHT: read the result, load files, record and revoke decisions (§4.3). */
    public const RIGHT = 'reconcile';
    /** Its number is the module number plus RIGHT_OFFSET (W-6; the import right is the module number). */
    public const RIGHT_OFFSET = 1;
    /** The screen for dol_buildpath() (module directory, wherever the custom root is). */
    public const PAGE_PATH = '/bankimport/reconcile.php';
    /** URL of the screen below Dolibarr's root, as the descriptor's menu names it (written out there). */
    public const PAGE = '/custom' . self::PAGE_PATH;
    /** Dolibarr's card of one bank line, below its root; the line id follows. */
    public const LINE_CARD = '/compta/bank/line.php?rowid=';
    /** Dolibarr's list of bank lines, below its root; with `action=reconcile` its own reconcile screen (§10). */
    public const NATIVE_LIST = '/compta/bank/bankentries_list.php';
    /** Dolibarr's right that its "Reconcile" button needs (module, right). */
    public const NATIVE_RIGHT = ['banque', 'consolidate'];

    /**
     * Most pairs accepted by one "accept all" request: every pair is its own decision checked against a
     * fresh run (D2E-e). With many files a run takes seconds, so the time limit (TimeBudget) usually ends
     * the request earlier; the screen asks to repeat for the rest.
     */
    public const ACCEPT_ALL_LIMIT = 50;

    /** Rows of one page of the file list and of each result list. */
    public const ROWS_PER_PAGE = 100;

    /** Between the counterparty name and the payment text of a description. */
    public const DESCRIPTION_SEPARATOR = ' · ';

    /** Prefix + code = language key. One prefix per kind of code. */
    public const KEY_REFUSED = 'BANKIMPORT_Reconcile_Refused_';
    public const KEY_FILE_ERROR = 'BANKIMPORT_Reconcile_FileError_';
    public const KEY_CHECK = 'BANKIMPORT_Reconcile_Check_';
    public const KEY_CHECK_DETAIL = 'BANKIMPORT_Reconcile_CheckDetail_';
    public const KEY_STATUS = 'BANKIMPORT_Verification_Status_';
    public const KEY_CONFLICT = 'BANKIMPORT_Reconcile_Conflict_';
    public const KEY_ATTRIBUTE = 'BANKIMPORT_Reconcile_Attribute_';
    public const KEY_FLAG = 'BANKIMPORT_Reconcile_Flag_';
    public const KEY_EXCLUDED = 'BANKIMPORT_Reconcile_Excluded_';
    public const KEY_BATCH = 'BANKIMPORT_Reconcile_Batch_';
    public const KEY_BASIS = 'BANKIMPORT_Reconcile_Basis_';
    public const KEY_STATE = 'BANKIMPORT_Reconcile_State_';
    public const KEY_LEVEL = 'BANKIMPORT_Reconcile_Level_';
    public const KEY_DECISION = 'BANKIMPORT_Reconcile_Decision_';
    public const KEY_BRIDGE = 'BANKIMPORT_Reconcile_Bridge_';
    public const KEY_BRIDGE_UNAVAILABLE = 'BANKIMPORT_Reconcile_BridgeUnavailable_';
    public const KEY_UNLINKED = 'BANKIMPORT_Reconcile_Unlinked_';
    public const KEY_RULE = 'BANKIMPORT_Reconcile_Rule_';
    public const KEY_CHANNEL = 'BANKIMPORT_Reconcile_Channel_';
    public const KEY_NATIVE = 'BANKIMPORT_Reconcile_Native_';
    /** EBICS receipt (docs/specs/odbior-ebics.md §11, §21): module state of a package, receiver event, reason. */
    public const KEY_EBICS_STATE = 'BANKIMPORT_Ebics_State_';
    public const KEY_EBICS_RECEIPT = 'BANKIMPORT_Ebics_Receipt_';
    public const KEY_EBICS_REASON = 'BANKIMPORT_Ebics_Reason_';

    /** A package file offered for the ordinary import (§9) is named by its hash, never by the bank's name. */
    public const IMPORT_FILE_PREFIX = 'camt-';
    public const IMPORT_FILE_HASH_LENGTH = 16;
    public const IMPORT_FILE_EXTENSION = '.xml';

    /** Characters of a description shown in a table cell (the full text is in the cell's title). */
    public const DESCRIPTION_LENGTH = 80;

    /**
     * Text of $code under $prefix; a code without a key (e.g. `entry_index=3`, a strong-id kind) is
     * shown as it is.
     *
     * @param \Translate $langs
     */
    public static function label($langs, string $prefix, string $code): string
    {
        $key = $prefix . $code;
        $text = $langs->trans($key);
        return $text === $key ? $code : $text;
    }

    /**
     * Text of a package reason: its own EBICS key, else the register refusal of the same code (a reason
     * may be a refusal of ingest()), else the code.
     *
     * @param \Translate $langs
     */
    public static function ebicsReason($langs, string $code): string
    {
        $key = self::KEY_EBICS_REASON . $code;
        $text = $langs->trans($key);
        return $text === $key ? self::label($langs, self::KEY_REFUSED, $code) : $text;
    }

    /**
     * The loaded files by the year in which a statement of theirs ends, newest year first.
     *
     * @param list<array{evidence: int, statements: list<array{dateFrom: ?string, dateTo: ?string}>}> $loaded
     *        EvidenceRegistry::loaded()
     * @return array<int, list<int>> evidence ids in the order given; files without a period are in no year
     */
    public static function filesByYear(array $loaded): array
    {
        $years = [];
        foreach ($loaded as $file) {
            foreach ($file['statements'] as $statement) {
                $date = $statement['dateTo'] ?? $statement['dateFrom'];
                if ($date !== null) {
                    $years[(int) substr($date, 0, 4)][$file['evidence']] = $file['evidence'];
                }
            }
        }
        krsort($years);
        return array_map('array_values', $years);
    }

    public static function importFileName(string $sha256): string
    {
        return self::IMPORT_FILE_PREFIX . substr($sha256, 0, self::IMPORT_FILE_HASH_LENGTH) . self::IMPORT_FILE_EXTENSION;
    }

    /** Counterparty name and payment text of a bank position, the empty ones left out. */
    public static function describe(string $name, string $text): string
    {
        return implode(self::DESCRIPTION_SEPARATOR, array_filter([$name, $text], 'strlen'));
    }

    /**
     * URL of Dolibarr's reconcile list with the query of NativeConfirmation::link(); $root is Dolibarr's
     * URL root (DOL_URL_ROOT). Opening it writes nothing: no `confirm_reconcile`, no token (§10 pkt 1).
     *
     * @param array<string, mixed> $query
     */
    public static function nativeListUrl(string $root, array $query): string
    {
        return $root . self::NATIVE_LIST . '?' . http_build_query($query);
    }

    /**
     * A text from the bank file for the screen: without the account's numbers (StatementRegister::mask())
     * and without any valid IBAN (EntryText::maskIbans(); a payer may type one into the remittance text).
     */
    public static function displayText(string $text, LedgerAccount $account): string
    {
        return EntryText::maskIbans(StatementRegister::mask($text, $account->iban, $account->accountNumber));
    }
}
