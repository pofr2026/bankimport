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
    /** URL of the screen below Dolibarr's root, as the descriptor's menu names it. */
    public const PAGE = '/custom/bankimport/reconcile.php';
    /** The same page for dol_buildpath() (module directory, wherever the custom root is). */
    public const PAGE_PATH = '/bankimport/reconcile.php';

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
    public const KEY_REASON = 'BANKIMPORT_Reconcile_Reason_';
    public const KEY_BRIDGE = 'BANKIMPORT_Reconcile_Bridge_';
    public const KEY_BRIDGE_UNAVAILABLE = 'BANKIMPORT_Reconcile_BridgeUnavailable_';
    public const KEY_UNLINKED = 'BANKIMPORT_Reconcile_Unlinked_';
    public const KEY_RULE = 'BANKIMPORT_Reconcile_Rule_';

    /** Checks whose expected and actual values are amounts in minor units (§6, continuity). */
    public const AMOUNT_CHECKS = ['balance_equation', 'credit_sum', 'debit_sum', 'net_entry', 'detail_sum', 'continuity'];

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
     * A text from the bank file for the screen: without the account's numbers (StatementRegister::mask())
     * and without any valid IBAN (EntryText::maskIbans(); a payer may type one into the remittance text).
     */
    public static function displayText(string $text, LedgerAccount $account): string
    {
        return EntryText::maskIbans(StatementRegister::mask($text, $account->iban, $account->accountNumber));
    }
}
