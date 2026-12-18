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
        $form = $http->get(self::PATH);
        return $http->post(self::PATH, [
            'token'     => HttpSession::token($form),
            'action'    => 'upload',
            'accountid' => (string) $accountId,
            'encoding'  => 'UTF-8',
            'statement' => new \CURLFile(HarnessFixtures::fixturePath(HarnessFixtures::CAMT053_FILE), 'text/xml', 'statement.xml'),
        ]);
    }

    /** Commit the parked preview, naming $accountId in the hidden field (possibly forged). */
    public static function commit(HttpSession $http, string $previewPage, int $accountId): string
    {
        return $http->post(self::PATH, [
            'token'     => HttpSession::token($previewPage),
            'action'    => 'commit',
            'accountid' => (string) $accountId,
            'tokenfile' => HttpSession::hiddenField($previewPage, 'tokenfile'),
            'splitfees' => self::SPLIT_FEES_OFF,
            'encoding'  => 'UTF-8',
        ]);
    }
}
