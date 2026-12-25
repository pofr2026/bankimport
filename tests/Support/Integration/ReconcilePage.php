<?php

namespace BankImport\Tests\Support\Integration;

/**
 * reconcile.php as a browser uses it (docs/specs/tryb-uzgadniaj.md §31): the result view (GET without
 * `action`) and the actions (POST with a CSRF token).
 */
final class ReconcilePage
{
    public const PATH = \BankImport\ReconcileScreen::PAGE;

    /** Sends the request without a token (null) or with a token that is not the session's. */
    public const NO_TOKEN = null;
    public const WRONG_TOKEN = 'not-the-session-token';

    /** @param list<int> $evidence scope; empty = the page's default */
    public static function view(HttpSession $http, int $accountId, array $evidence = []): string
    {
        $query = ['accountid' => $accountId];
        if ($evidence !== []) {
            $query['evidence'] = $evidence;
        }
        return $http->get(self::PATH . '?' . http_build_query($query));
    }

    /**
     * POST an action. $token '' takes a valid token of the session (the page head announces one),
     * NO_TOKEN sends none.
     *
     * @param array<string, mixed> $fields nested arrays (bank[], line[], evidence[]) are flattened
     */
    public static function act(HttpSession $http, string $action, int $accountId, array $fields = [], ?string $token = ''): string
    {
        if ($token === '') {
            $token = HttpSession::metaToken($http->get('/index.php'));
        }
        $fields = ['action' => $action, 'accountid' => (string) $accountId] + $fields;
        if ($token !== null) {
            $fields['token'] = $token;
        }
        $flat = [];
        foreach ($fields as $name => $value) {
            if (is_array($value)) {
                foreach (array_values($value) as $i => $item) {
                    $flat[$name . '[' . $i . ']'] = (string) $item;
                }
            } else {
                $flat[$name] = $value instanceof \CURLFile ? $value : (string) $value;
            }
        }
        return $http->post(self::PATH, $flat);
    }

    /** Upload $content as a statement file. */
    public static function upload(HttpSession $http, int $accountId, string $content, ?string $token = ''): string
    {
        $file = tempnam(sys_get_temp_dir(), 'bi-2e-');
        if ($file === false || file_put_contents($file, $content) === false) {
            throw new \RuntimeException('No scratch file');
        }
        try {
            return self::act($http, 'upload', $accountId, ['statement' => new \CURLFile($file, 'text/xml', 'statement.xml')], $token);
        } finally {
            @unlink($file);
        }
    }

    /**
     * Record a decision.
     *
     * @param list<string> $bank identities
     * @param list<int>    $lines
     * @param list<int>    $evidence scope
     */
    public static function decide(HttpSession $http, int $accountId, string $type, array $bank, array $lines, string $note = '', array $evidence = [], ?string $token = ''): string
    {
        return self::act($http, 'decide', $accountId, ['type' => $type, 'bank' => $bank, 'line' => $lines, 'note' => $note, 'evidence' => $evidence], $token);
    }

    /**
     * main.inc.php refused the request for its token: without one, a 403 text; with a token that is
     * not the session's, it drops the POST data (so no action runs) and warns that the token expired.
     */
    public static function isTokenRefusal(string $page): bool
    {
        return SetupPage::isCsrfRefusal($page)
            || ImportPage::showsMessage($page, self::text('SecurityTokenHasExpiredSoActionHasBeenCanceledPleaseRetry'));
    }

    /**
     * Open items the page offers for a decision (checkboxes of the decision form: ambiguous groups,
     * conflicts, items missing on either side, in transit), as R2-B3 needs them visible on the screen.
     *
     * @return array{bank: list<string>, line: list<int>}
     */
    public static function openItems(string $page): array
    {
        preg_match_all('/<input type="checkbox" name="bank\[\]" value="([^"]*)">/', $page, $bank);
        preg_match_all('/<input type="checkbox" name="line\[\]" value="(\d+)">/', $page, $line);
        return ['bank' => array_map('html_entity_decode', $bank[1]), 'line' => array_map('intval', $line[1])];
    }

    /**
     * Submits the file list of $page as a browser does: its hidden fields, the ticked files and the pressed
     * button with the name and value the page printed.
     *
     * @param list<int> $ticked evidence ids
     */
    public static function chooseFiles(HttpSession $http, string $page, array $ticked, string $buttonText): string
    {
        $document = new \DOMDocument();
        @$document->loadHTML('<?xml encoding="UTF-8">' . $page);
        $xpath = new \DOMXPath($document);
        $form = $xpath->query('//form[@method="get"][.//input[@name="shown"]]')->item(0);
        if ($form === null) {
            throw new \RuntimeException('No file list on the page');
        }
        $pairs = [];
        foreach ($xpath->query('.//input[@type="hidden"]', $form) as $field) {
            $pairs[] = [$field->getAttribute('name'), $field->getAttribute('value')];
        }
        foreach ($ticked as $id) {
            $pairs[] = ['evidence[]', (string) $id];
        }
        $pressed = false;
        foreach ($xpath->query('.//input[@type="submit"] | .//button[@type="submit"]', $form) as $button) {
            if (in_array($buttonText, [$button->getAttribute('value'), trim($button->textContent)], true)) {
                $pressed = true;
                $pairs[] = [$button->getAttribute('name'), $button->getAttribute('value')];
            }
        }
        if (!$pressed) {
            throw new \RuntimeException('No button on the page: ' . $buttonText);
        }
        $query = implode('&', array_map(
            static fn(array $pair): string => rawurlencode($pair[0]) . '=' . rawurlencode($pair[1]),
            array_filter($pairs, static fn(array $pair): bool => $pair[0] !== '')
        ));
        return $http->get(self::PATH . '?' . $query);
    }

    /** The translated text of a lang key, as the page prints it. */
    public static function text(string $key, ...$args): string
    {
        global $langs;
        $langs->loadLangs(['main', 'bankimport@bankimport']);
        return $langs->trans($key, ...$args);
    }
}
