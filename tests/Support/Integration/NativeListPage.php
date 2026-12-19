<?php

namespace BankImport\Tests\Support\Integration;

use BankImport\ReconcileScreen;

/**
 * Dolibarr's own bank line list in reconcile mode (compta/bank/bankentries_list.php?action=reconcile),
 * as a browser uses it after the link of the reconcile screen (docs/specs/tryb-uzgadniaj.md §10, §32).
 * Read from the core 24.0.4 page: checkboxes `rowid[<id>]` (checked when the id is in the `rowid`
 * parameter), the statement number field `num_releve`, the button `confirm_reconcile`.
 */
final class NativeListPage
{
    /** The link the reconcile screen offers, as a path below Dolibarr's root; null when it offers none. */
    public static function linkOn(string $reconcilePage): ?string
    {
        $pattern = '/<a class="butAction" href="([^"]*' . preg_quote(ReconcileScreen::NATIVE_LIST, '/') . '[^"]*)"/';
        return preg_match($pattern, $reconcilePage, $m) === 1 ? html_entity_decode($m[1]) : null;
    }

    /**
     * Every line checkbox of the list: line id → checked.
     *
     * @return array<int, bool>
     */
    public static function checkboxes(string $html): array
    {
        preg_match_all('/<input class="flat checkforselect" name="rowid\[(\d+)\]"[^>]*>/', $html, $m, PREG_SET_ORDER);
        $boxes = [];
        foreach ($m as [$tag, $id]) {
            $boxes[(int) $id] = strpos($tag, ' checked') !== false;
        }
        ksort($boxes);
        return $boxes;
    }

    /** Initial value of the statement number field; null when the page has no reconcile form. */
    public static function numberField(string $html): ?string
    {
        if (preg_match('/<input [^>]*id="num_releve"[^>]*>/', $html, $tag) !== 1) {
            return null;
        }
        return preg_match('/ value="([^"]*)"/', $tag[0], $value) === 1 ? html_entity_decode($value[1]) : '';
    }

    /**
     * Press "Reconcile" in the core list for $lines under $number, with the token of the list page.
     *
     * @param list<int> $lines
     */
    public static function confirm(HttpSession $http, string $listPage, int $accountId, string $number, array $lines): string
    {
        $fields = [
            'token' => HttpSession::token($listPage), 'action' => 'reconcile', 'id' => (string) $accountId,
            'search_account' => (string) $accountId, 'search_conciliated' => '0', 'num_releve' => $number,
            'confirm_reconcile' => 'Reconcile',
        ];
        foreach ($lines as $id) {
            $fields['rowid[' . $id . ']'] = (string) $id;
        }
        return $http->post(ReconcileScreen::NATIVE_LIST, $fields);
    }
}
