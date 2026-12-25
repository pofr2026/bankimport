<?php

namespace BankImport\Tests\Integration;

use BankImport\ImportKey;
use BankImport\Reconcile\AccountModePolicy;
use BankImport\Tests\Support\CamtFixtureBuilder;
use BankImport\Tests\Support\CsvStatementBuilder;
use BankImport\Tests\Support\Integration\AccountModeFixture;
use BankImport\Tests\Support\Integration\HarnessFixtures;
use BankImport\Tests\Support\Integration\HttpSession;
use BankImport\Tests\Support\Integration\ImportedLines;
use BankImport\Tests\Support\Integration\InterceptedDatabase;
use BankImport\Tests\Support\Integration\ImportPage;
use BankImport\Tests\Support\Integration\ImportRunner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Two people confirm the same file at the same moment: every entry is written once
 * (docs/specs/poprawki-importu.md §3).
 *
 * The race is made deterministic: this process blocks inserts into the account's lines, sends both
 * confirmations, waits until both wait for the database, then lets them go.
 */
final class ConcurrentImportTest extends TestCase
{
    private const DEADLINE_SECONDS = 20;

    public static function statements(): array
    {
        return [
            'camt.053' => ['xml', (new CamtFixtureBuilder())->statement(['entries' => [
                ['amount' => '12.50', 'ref' => 'REF-1'], ['amount' => '7.00', 'cd' => 'DBIT', 'additionalInfo' => 'ohne Referenz'],
            ]])->toXml(), [12.5, -7.0]],
            'csv' => ['csv', CsvStatementBuilder::csv(['purpose' => 'A', 'amount' => '1,00'], ['purpose' => 'B', 'amount' => '-2,00']), [1.0, -2.0]],
        ];
    }

    /** @param list<float> $amounts */
    #[DataProvider('statements')]
    public function test_two_simultaneous_imports_write_every_entry_once(string $extension, string $content, array $amounts): void
    {
        global $db, $user, $langs;
        $accountId = HarnessFixtures::createBankAccount($db, $user);
        AccountModeFixture::set($db, $accountId, AccountModePolicy::MODE_IMPORT);
        $previews = [];
        foreach (['first', 'second'] as $person) {
            $http = HttpSession::loginAsHarnessAdmin();
            $previews[] = [$http, ImportPage::uploadContent($http, $accountId, $content, 'statement.' . $extension)];
        }

        $db->begin();
        $db->query('SELECT rowid FROM ' . MAIN_DB_PREFIX . 'bank WHERE fk_account = ' . $accountId . ' FOR UPDATE');
        $pages = ImportPage::commitTogether($previews, $accountId, static function (callable $proceed) use ($previews, $db): void {
            try {
                self::waitUntilBlocked(count($previews), $proceed);
            } finally {
                $db->rollback();
            }
        });

        $this->assertEqualsCanonicalizing($amounts, array_column(ImportedLines::ofAccount($db, $accountId), 'amount'));
        $langs->load('bankimport@bankimport');
        // Each entry was written by one of them and reported as already imported to the other.
        $reported = ['BANKIMPORT_Success_imported' => 0, 'BANKIMPORT_Skipped_imported' => 0];
        foreach ($pages as $page) {
            foreach (array_keys($reported) as $key) {
                foreach (range(1, count($amounts)) as $n) {
                    $reported[$key] += ImportPage::showsMessage($page, $langs->trans($key, $n)) ? $n : 0;
                }
            }
        }
        $this->assertSame([count($amounts), count($amounts)], array_values($reported));
    }

    public static function failingQueries(): array
    {
        return [
            // "Is it there already?" without an answer is not "no".
            'duplicate check' => ['/^\s*SELECT\b.*\bimport_key\b/is', true],
            // Only the import writes: the preview does not ask for these.
            'begin of the transaction' => ['/^BEGIN$/', false],
            'lock'            => ['/FOR UPDATE$/', false],
            'bank line'       => ['/^INSERT INTO \w+bank\b/', false],
            'import key'      => ['/^UPDATE\b.*\bimport_key\b/', false],
            'end of the transaction' => ['/^COMMIT$/', false],
        ];
    }

    #[DataProvider('failingQueries')]
    public function test_an_entry_is_written_completely_or_not_at_all(string $failingQuery, bool $previewFails): void
    {
        global $db, $user, $langs;
        $accountId = HarnessFixtures::createBankAccount($db, $user);
        AccountModeFixture::set($db, $accountId, AccountModePolicy::MODE_IMPORT);
        $failing = self::databaseWithoutAnswerTo($failingQuery);
        $csv = CsvStatementBuilder::csv([]);

        ob_start(); // Dolibarr itself prints a note when its INSERT fails.
        $result = ImportRunner::processContent($failing, $accountId, $csv);
        ob_end_clean();
        $preview = ImportRunner::previewContent($failing, $accountId, $csv);

        $this->assertSame([], ImportedLines::ofAccount($db, $accountId));
        $this->assertSame(0, (int) $failing->transaction_opened);
        $langs->load('bankimport@bankimport');
        $error = 'Row 2: ' . $langs->trans('BANKIMPORT_EntryError_database');
        $this->assertSame([$error], $result['errors']);
        $this->assertSame([0, 0], [$result['success'], $result['skipped']]);
        $this->assertSame($previewFails ? [$error] : [], $preview['errors']);
    }

    /** The same when the keys are known and only the lines they lead to cannot be read. */
    public function test_a_known_entry_whose_line_cannot_be_read_is_not_written_again(): void
    {
        global $db, $user, $langs;
        $accountId = HarnessFixtures::createBankAccount($db, $user);
        AccountModeFixture::set($db, $accountId, AccountModePolicy::MODE_IMPORT);
        $csv = CsvStatementBuilder::csv([]);
        ImportRunner::processContent($db, $accountId, $csv);

        $result = ImportRunner::processContent(self::databaseWithoutAnswerTo('/rowid IN \\(/'), $accountId, $csv);

        $langs->load('bankimport@bankimport');
        $this->assertSame([0, 0, ['Row 2: ' . $langs->trans('BANKIMPORT_EntryError_database')]], [$result['success'], $result['skipped'], $result['errors']]);
        $this->assertCount(1, ImportedLines::ofAccount($db, $accountId));
    }

    /** An entry with its fee on a second line is not left with only one of them. */
    public function test_a_split_entry_is_not_written_in_part(): void
    {
        global $db, $user;
        $accountId = HarnessFixtures::createBankAccount($db, $user);
        AccountModeFixture::set($db, $accountId, AccountModePolicy::MODE_IMPORT);
        $entry = ['amount' => '100.00', 'cd' => 'DBIT', 'ref' => 'REF-1', 'charges' => '<TtlChrgsAndTaxAmt Ccy="CHF">1.00</TtlChrgsAndTaxAmt>'];
        $xml = (new CamtFixtureBuilder())->statement(['entries' => [$entry]])->toXml();
        $feeKey = ImportKey::build('REF-1:fee', '', '', 0.0, '', '', 0);
        $failing = self::databaseWithoutAnswerTo('/^UPDATE\b.*\bimport_key\b.*' . $feeKey . '/');

        $refused = ImportRunner::processContent($failing, $accountId, $xml, true);
        $this->assertSame([0, 1], [$refused['success'], count($refused['errors'])]);
        $this->assertSame([], ImportedLines::ofAccount($db, $accountId));

        $this->assertSame(1, ImportRunner::processContent($db, $accountId, $xml, true)['success']);
        $this->assertEqualsCanonicalizing([-99.0, -1.0], array_column(ImportedLines::ofAccount($db, $accountId), 'amount'));
    }

    /** The duplicate check needs its own transaction: an outer one would read an old snapshot. */
    #[DataProvider('statements')]
    public function test_an_import_inside_an_open_transaction_is_refused(string $extension, string $content): void
    {
        global $db, $user, $langs;
        $accountId = HarnessFixtures::createBankAccount($db, $user);
        AccountModeFixture::set($db, $accountId, AccountModePolicy::MODE_IMPORT);

        $db->begin();
        try {
            $result = ImportRunner::processContent($db, $accountId, $content);
        } finally {
            $db->rollback();
        }

        $langs->load('bankimport@bankimport');
        $this->assertSame([$langs->trans('BANKIMPORT_EntryError_open_transaction')], $result['errors'], $extension);
        $this->assertSame([], ImportedLines::ofAccount($db, $accountId));
    }

    /** The harness connection with one kind of query failing. */
    private static function databaseWithoutAnswerTo(string $pattern): \DoliDB
    {
        global $db;
        return new InterceptedDatabase($db, static fn(string $query): bool => preg_match($pattern, $query) !== 1);
    }

    /** Waits until $count other connections wait for a lock (their statement does not finish). */
    private static function waitUntilBlocked(int $count, callable $proceed): void
    {
        global $db;
        $deadline = microtime(true) + self::DEADLINE_SECONDS;
        do {
            $proceed();
            $resql = $db->query("SELECT COUNT(*) AS n FROM information_schema.PROCESSLIST WHERE ID <> CONNECTION_ID() AND COMMAND = 'Query'"
                . " AND (INFO LIKE 'INSERT INTO " . MAIN_DB_PREFIX . "bank%' OR INFO LIKE '%bank_account%FOR UPDATE')");
            $waiting = (int) $db->fetch_object($resql)->n;
        } while ($waiting < $count && microtime(true) < $deadline);
        self::assertSame($count, $waiting, 'both imports wait for the database');
    }
}
