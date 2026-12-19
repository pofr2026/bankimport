<?php

namespace BankImport\Tests\Support\Integration;

use BankImport\Reconcile\CalendarDate;

/**
 * Dolibarr's own screen for a bank line without invoice ("various payment",
 * compta/bank/various_payment/card.php), the default way a person adds a line by hand in 24.0.4 (the
 * old form of the line list needs BANK_USE_OLD_VARIOUS_PAYMENT). Read from the core page: `sens` 1 is
 * money in, 0 money out (the line amount gets the sign); the payment type is a code of c_paiement.
 * R2-B2, docs/specs/tryb-uzgadniaj.md §15, §33.
 */
final class VariousPaymentPage
{
    public const PATH = '/compta/bank/various_payment/card.php';

    /** Payment type code of a bank transfer in Dolibarr's dictionary. */
    private const TRANSFER = 'VIR';

    private const SENS_IN = '1';
    private const SENS_OUT = '0';

    /**
     * Add a line of $amount (signed decimal, "85.00" or "-12.50") on $date (YYYY-MM-DD) to $accountId,
     * as a person fills in the form; returns the page after the redirect.
     */
    public static function add(HttpSession $http, int $accountId, string $date, string $amount, string $label): string
    {
        [$year, $month, $day] = CalendarDate::parts($date);
        $form = $http->get(self::PATH . '?action=create');
        return $http->post(self::PATH, [
            'token' => HttpSession::token($form), 'action' => 'add', 'accountid' => (string) $accountId,
            'label' => $label, 'amount' => ltrim($amount, '-'), 'sens' => $amount[0] === '-' ? self::SENS_OUT : self::SENS_IN,
            'paymenttype' => self::TRANSFER, 'datepday' => (string) $day, 'datepmonth' => (string) $month, 'datepyear' => (string) $year,
        ]);
    }
}
