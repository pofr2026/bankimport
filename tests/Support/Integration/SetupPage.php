<?php

namespace BankImport\Tests\Support\Integration;

/**
 * The account-mode form of admin/setup.php as a browser sends it.
 */
final class SetupPage
{
    public const PATH = '/custom/bankimport/admin/setup.php';

    /** Change the mode of $accountId; $token null sends the request without a CSRF token. */
    public static function changeMode(HttpSession $http, int $accountId, string $mode, ?string $token = ''): string
    {
        if ($token === '') {
            $token = HttpSession::token($http->get(self::PATH));
        }
        $fields = ['action' => 'setmode', 'accountid' => (string) $accountId, 'mode' => $mode];
        if ($token !== null) {
            $fields['token'] = $token;
        }
        return $http->post(self::PATH, $fields);
    }

    /** Dolibarr's accessforbidden() page (ErrorForbidden, up to its first HTML tag). */
    public static function isAccessForbidden(string $page): bool
    {
        global $langs;
        $langs->load('errors');
        $text = strstr($langs->trans('ErrorForbidden'), '<', true);
        return strpos($page, $text !== false ? $text : $langs->trans('ErrorForbidden')) !== false;
    }

    /** main.inc.php's refusal of a request without a valid CSRF token. */
    public static function isCsrfRefusal(string $page): bool
    {
        return strpos($page, 'CSRF protection') !== false;
    }
}
