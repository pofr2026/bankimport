<?php

namespace BankImport;

require_once __DIR__ . '/EntryText.php';
require_once __DIR__ . '/IbanPseudonymizer.php';
require_once __DIR__ . '/Reconcile/AccountMatch.php';
require_once __DIR__ . '/Reconcile/CanonicalStatement.php';
require_once __DIR__ . '/Reconcile/LedgerAccount.php';

use BankImport\Reconcile\AccountMatch;
use BankImport\Reconcile\CanonicalStatement;
use BankImport\Reconcile\LedgerAccount;

/**
 * Whether an entry or row of a file belongs to the bank account chosen for the import
 * (docs/specs/poprawki-importu.md §7). Pure. The comparison is the one of the reconcile mode
 * (AccountMatch); there a doubt blocks, here it is a warning, so what cannot be compared (no number in
 * the file or in Dolibarr) leaves only the currency to decide. Never returns a value of the file.
 */
final class StatementAccount
{
    public const OTHER_ACCOUNT = 'other_account';
    public const OTHER_CURRENCY = 'other_currency';

    /** @param \SimpleXMLElement $stmt namespace-stripped `Stmt` that holds $ntry */
    public static function problemOfEntry(\SimpleXMLElement $stmt, \SimpleXMLElement $ntry, LedgerAccount $account): ?string
    {
        $iban = trim((string) ($stmt->Acct->Id->IBAN ?? ''));
        return self::problem($iban !== '' ? $iban : (string) ($stmt->Acct->Id->Othr->Id ?? ''), (string) ($ntry->Amt['Ccy'] ?? $stmt->Acct->Ccy), $account);
    }

    /**
     * @param string $number   account number as written in the file, an IBAN or not; '' when it has none
     * @param string $currency '' when the file has none
     * @return ?string OTHER_ACCOUNT, OTHER_CURRENCY or null
     */
    public static function problem(string $number, string $currency, LedgerAccount $account): ?string
    {
        $canonical = IbanPseudonymizer::canonicalize($number);
        // The registry of EntryText does not know every country; what equals the IBAN in Dolibarr is one.
        $isIban = EntryText::isIban($canonical) || ($canonical !== '' && $canonical === IbanPseudonymizer::canonicalize((string) $account->iban));
        $currency = trim($currency) === '' ? $account->currency : trim($currency);
        $statement = new CanonicalStatement('', null, null, $isIban ? $number : null, $currency, null, null, null, null, null, array(),
            null, $isIban ? null : $number);
        switch (AccountMatch::check($statement, $account->currency, $account->iban, $account->accountNumber)['detail']) {
            case AccountMatch::DETAIL_ACCOUNT_ID_MISMATCH:
                return self::OTHER_ACCOUNT;
            case '':
                return null;
            default:
                return $currency === $account->currency ? null : self::OTHER_CURRENCY;
        }
    }
}
