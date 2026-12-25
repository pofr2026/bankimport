<?php

namespace BankImport\Tests\Support\Integration;

/**
 * The two steps of import.php (preview upload, commit) as a browser sends them.
 */
final class ImportPage
{
    private const PATH = '/custom/bankimport/import.php';

    /**
     * Fee splitting off in both steps (the upload sends no checkbox, the commit sends it like the
     * preview's hidden field), so line counts never depend on BANKIMPORT_SPLIT_FEES.
     */
    private const SPLIT_FEES_OFF = '0';

    /** Upload the camt.053 fixture for preview; returns the preview page. */
    public static function upload(HttpSession $http, int $accountId): string
    {
        return self::uploadFile($http, $accountId, new \CURLFile(HarnessFixtures::fixturePath(HarnessFixtures::CAMT053_FILE), 'text/xml', 'statement.xml'));
    }

    /** Upload a statement given as text (built by the test) for preview; returns the preview page. */
    public static function uploadContent(HttpSession $http, int $accountId, string $content, string $name): string
    {
        return self::uploadFile($http, $accountId, new \CURLStringFile($content, $name));
    }

    private static function uploadFile(HttpSession $http, int $accountId, object $upload): string
    {
        $form = $http->get(self::PATH);
        return $http->post(self::PATH, [
            'token'     => HttpSession::token($form),
            'action'    => 'upload',
            'accountid' => (string) $accountId,
            'encoding'  => 'UTF-8',
            'statement' => $upload,
        ]);
    }

    /** Commit the parked preview, naming $accountId in the hidden field (possibly forged). */
    public static function commit(HttpSession $http, string $previewPage, int $accountId): string
    {
        return $http->post(self::PATH, self::commitFields($previewPage, $accountId));
    }

    /**
     * Several people confirm their previews at the same moment (HttpSession::postTogether()).
     *
     * @param list<array{0: HttpSession, 1: string}> $previews session and its preview page
     * @return list<string> result pages
     */
    public static function commitTogether(array $previews, int $accountId, callable $whileOpen): array
    {
        return HttpSession::postTogether(array_map(
            static fn(array $p): array => [$p[0], self::PATH, self::commitFields($p[1], $accountId)],
            $previews
        ), $whileOpen);
    }

    /** @return array<string, string> */
    private static function commitFields(string $previewPage, int $accountId): array
    {
        return [
            'token'     => HttpSession::token($previewPage),
            'action'    => 'commit',
            'accountid' => (string) $accountId,
            'tokenfile' => HttpSession::hiddenField($previewPage, 'tokenfile'),
            'splitfees' => self::SPLIT_FEES_OFF,
            'encoding'  => 'UTF-8',
        ];
    }

    /** The refusal the module shows for an account in $state (a mode or an AccountModeStore problem). */
    public static function refusalText(string $state): string
    {
        global $langs;
        $langs->load('bankimport@bankimport');
        return $langs->trans(\BankImport::IMPORT_REFUSED_KEY . $state);
    }

    /** Whether $text reaches the page, in any of the escapings Dolibarr uses for event messages. */
    public static function showsMessage(string $page, string $text): bool
    {
        foreach ([$text, dol_escape_js($text), dol_escape_htmltag($text)] as $needle) {
            if ($needle !== '' && strpos($page, $needle) !== false) {
                return true;
            }
        }
        return false;
    }
}
