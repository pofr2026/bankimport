<?php

namespace BankImport\Tests\Support\Integration;

/**
 * Drives the legacy import (BankImport::processFile) and its private write path the same way
 * import.php does, for one account. Private methods are reached through reflection only to call
 * writePlan() directly: it is the single choke point in front of Account::addline (§4.2 point 1),
 * so D4 proves the block there, not just on the shortcuts in front of it.
 */
final class ImportRunner
{
    /** @param \DoliDB $db */
    public static function processFixture($db, int $accountId, string $fixture, bool $splitFees = false): array
    {
        return self::processWith(self::importer($db, $accountId, $splitFees), $fixture);
    }

    /** processFile() on a given importer, so a test can run several files through one object (one request). */
    public static function processWith(\BankImport $import, string $fixture): array
    {
        $file = HarnessFixtures::scratchCopy($fixture);
        try {
            return $import->processFile($file);
        } finally {
            @unlink($file);
        }
    }

    /** processFile() of a statement given as text (built by the test). */
    public static function processContent($db, int $accountId, string $content, bool $splitFees = false, string $encoding = 'UTF-8'): array
    {
        return self::withFile($content, static fn(string $file): array => self::importer($db, $accountId, $splitFees, $encoding)->processFile($file));
    }

    /** buildPreview() of a statement given as text. */
    public static function previewContent($db, int $accountId, string $content, bool $splitFees = false, string $encoding = 'UTF-8'): array
    {
        return self::withFile($content, static fn(string $file): array => self::importer($db, $accountId, $splitFees, $encoding)->buildPreview($file));
    }

    private static function withFile(string $content, callable $run): array
    {
        $file = tempnam(sys_get_temp_dir(), 'bi-import-');
        if ($file === false || file_put_contents($file, $content) === false) {
            throw new \RuntimeException('Cannot write a scratch statement');
        }
        try {
            return $run($file);
        } finally {
            @unlink($file);
        }
    }

    /**
     * Plans the first entry of a camt.053 fixture exactly like the import does and hands that
     * plan to writePlan().
     *
     * @param \DoliDB $db
     * @return true|array|string writePlan()'s result
     */
    public static function writeFirstCamtEntry($db, int $accountId, string $fixture)
    {
        $import = self::importer($db, $accountId);

        $error = '';
        $xml = self::invoke($import, 'loadXml', [HarnessFixtures::fixturePath($fixture), &$error]);
        if ($xml === null) {
            throw new \RuntimeException('Fixture not loadable: ' . $error);
        }
        $stmt = $xml->BkToCstmrStmt->Stmt[0];
        $planned = self::invoke($import, 'planXmlNtry', [$stmt->Ntry[0]]);
        if (!isset($planned['plan'])) {
            throw new \RuntimeException('Fixture entry not plannable: ' . ($planned['error'] ?? ''));
        }
        return self::invoke($import, 'writePlan', [$planned['plan'], (string) $stmt->Id, new \BankImport\EntryRecognition()]);
    }

    /**
     * Fee splitting set explicitly: the expected line counts must not depend on the
     * BANKIMPORT_SPLIT_FEES default of the harness instance.
     *
     * @param \DoliDB $db
     */
    public static function importer($db, int $accountId, bool $splitFees = false, string $encoding = 'UTF-8'): \BankImport
    {
        $import = new \BankImport($db);
        $import->setAccountId($accountId);
        $import->setSplitFees($splitFees);
        $import->setEncoding($encoding);
        return $import;
    }

    private static function invoke(\BankImport $import, string $method, array $args)
    {
        $reflection = new \ReflectionMethod($import, $method);
        return $reflection->invokeArgs($import, $args);
    }
}
