<?php

namespace BankImport\Tests\Integration;

use BankImport\ImportedEntries;
use BankImport\ImportKey;
use BankImport\Reconcile\AccountModePolicy;
use BankImport\Tests\Support\CamtFixtureBuilder;
use BankImport\Tests\Support\Integration\AccountModeFixture;
use BankImport\Tests\Support\Integration\HarnessFixtures;
use BankImport\Tests\Support\Integration\ImportedLines;
use BankImport\Tests\Support\Integration\ImportRunner;
use BankImport\Tests\Support\Integration\InterceptedDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A large statement reads the lines of the account once, not for every entry, and still knows every
 * line written since (docs/specs/poprawki-importu.md §8).
 */
final class ImportReadsLinesOnceTest extends TestCase
{
    /** One full portion of ImportedEntries::LINES_PER_READ: the imported lines are in the next one. */
    private const LINES = 10000;
    private const ENTRIES = 40;

    private int $accountId;

    protected function setUp(): void
    {
        global $db, $user;
        $this->accountId = HarnessFixtures::createBankAccount($db, $user);
        AccountModeFixture::set($db, $this->accountId, AccountModePolicy::MODE_IMPORT);
    }

    /** So many lines would slow down the other tests of the harness and count in the next run. */
    protected function tearDown(): void
    {
        global $db;
        $db->query('DELETE FROM ' . MAIN_DB_PREFIX . 'bank WHERE fk_account = ' . $this->accountId);
    }

    public function test_the_work_does_not_grow_with_entries_times_lines(): void
    {
        global $db;
        $this->insertLines(self::LINES);
        $statement = self::statement(range(1, self::ENTRIES));

        $skipped = [];
        foreach (['previewContent', 'processContent', 'processContent'] as $run) {
            $before = self::rowsRead();
            $skipped[] = ImportRunner::$run($db, $this->accountId, $statement)['skipped'] ?? null;
            // Reading the lines a few times over is fine (the check after the import reads them too).
            $this->assertLessThan(self::LINES * 5, self::rowsRead() - $before, $run);
        }
        $this->assertSame([null, 0, self::ENTRIES], $skipped);
        $this->assertCount(self::LINES + self::ENTRIES, ImportedLines::ofAccount($db, $this->accountId));
    }

    /** What another import writes, or someone changes or deletes, between two entries counts for the next one. */
    public function test_lines_written_changed_or_deleted_during_the_run_are_known(): void
    {
        global $db;
        $entries = new ImportedEntries($db, $this->accountId);
        $plan = ['lines' => [['import_key' => ImportKey::build('R1', '', '', 0, '', ''), 'amount' => 1.0]], 'bank_ref' => 'R1', 'former_keys' => []];
        $this->assertSame([], $entries->linesOf($plan));

        ImportRunner::processContent($db, $this->accountId, self::statement([1, 2]));
        $found = $entries->linesOf($plan);
        $this->assertSame([1.0], array_column($found, 'amount'));

        $this->assertNotFalse($db->query('UPDATE ' . MAIN_DB_PREFIX . 'bank SET amount = 5 WHERE rowid = ' . $found[0]['id']));
        $this->assertSame([5.0], array_column($entries->linesOf($plan), 'amount'));
        $this->assertNotFalse($db->query('DELETE FROM ' . MAIN_DB_PREFIX . 'bank WHERE rowid = ' . $found[0]['id']));
        $this->assertSame([], $entries->linesOf($plan));
    }

    public static function readsWithoutTheLock(): array
    {
        return [
            'by the preview' => [true, []],
            'for an entry not booked yet' => [false, [['amount' => '9.00', 'ref' => 'P', 'status' => 'PDNG']]],
        ];
    }

    /**
     * Another import has written the entry but not committed it when a read without the lock passes over
     * it: the line of someone else after it is there already. Under the lock the import must find it.
     */
    #[DataProvider('readsWithoutTheLock')]
    public function test_the_import_finds_a_line_that_a_read_without_the_lock_passed_over(bool $previews, array $entriesBefore): void
    {
        global $db;
        $gap = $this->insertLine('NULL', '');
        $this->insertLine('NULL', '');
        $this->assertNotFalse($db->query('DELETE FROM ' . MAIN_DB_PREFIX . 'bank WHERE rowid = ' . $gap));
        $isCommitted = false;
        $import = new \BankImport(new InterceptedDatabase($db, function (string $query) use (&$isCommitted, $gap): bool {
            if (!$isCommitted && str_ends_with($query, 'FOR UPDATE')) {
                $isCommitted = true;
                $this->insertLine((string) $gap, ImportKey::build('R1', '', '', 0, '', ''));
            }
            return true;
        }));
        $import->setAccountId($this->accountId);
        $import->setEncoding('UTF-8');
        $file = tempnam(sys_get_temp_dir(), 'bi-');
        file_put_contents($file, self::statement([1], $entriesBefore));

        if ($previews) {
            $this->assertSame(1, $import->buildPreview($file)['new']);
        }
        $result = $import->processFile($file);
        unlink($file);

        $this->assertTrue($isCommitted);
        $this->assertSame([0, 1, []], [$result['success'], $result['skipped'], $result['errors']]);
    }

    /** @param string $id rowid, or NULL for the next one */
    /** The main line is the last one of a portion, its fee line the first one of the next. */
    public function test_a_fee_line_in_the_next_portion_belongs_to_its_main_line(): void
    {
        global $db;
        $resql = $db->query('SELECT COUNT(*) AS n FROM ' . MAIN_DB_PREFIX . 'bank WHERE fk_account = ' . $this->accountId);
        $this->insertLines(self::LINES - 1 - (int) $db->fetch_object($resql)->n);
        $entry = ['ref' => '0', 'amount' => '200.00', 'cd' => 'DBIT', 'charges' => '<Rcrd><Amt Ccy="EUR">2.00</Amt></Rcrd>'];
        $xml = (new CamtFixtureBuilder())->statement(['currency' => 'EUR', 'entries' => [$entry]])->toXml();
        foreach ([[true, 1, 0], [false, 0, 1]] as [$split, $success, $skipped]) {
            $result = ImportRunner::processContent($db, $this->accountId, $xml, $split);
            $this->assertSame([[], $success, $skipped], [$result['errors'], $result['success'], $result['skipped']]);
        }
        $this->assertSame([-198.0, -2.0], array_slice(array_column(ImportedLines::ofAccount($db, $this->accountId), 'amount'), -2));
    }

    private function insertLines(int $count): void
    {
        global $db;
        $db->begin();
        foreach (array_chunk(range(1, $count), 500) as $numbers) {
            $rows = array_map(fn(int $n): string => "('2026-01-01', 1, 'Fikcja', 'VIR', " . $this->accountId . ", 'k" . $n . "', 'n" . $n . "')", $numbers);
            $this->assertNotFalse($db->query('INSERT INTO ' . MAIN_DB_PREFIX . 'bank (dateo, amount, label, fk_type, fk_account, import_key, num_chq) VALUES ' . implode(',', $rows)));
        }
        $db->commit();
    }

    private function insertLine(string $id, string $key): int
    {
        global $db;
        $this->assertNotFalse($db->query('INSERT INTO ' . MAIN_DB_PREFIX . 'bank (rowid, dateo, amount, label, fk_type, fk_account, import_key) VALUES ('
            . $id . ", '2026-01-15', 1, 'Fikcja', 'VIR', " . $this->accountId . ", '" . $key . "')"));
        return (int) $db->last_insert_id(MAIN_DB_PREFIX . 'bank');
    }

    private static function statement(array $numbers, array $before = []): string
    {
        $entries = array_merge($before, array_map(static fn(int $n): array => ['amount' => $n . '.00', 'ref' => 'R' . $n], $numbers));
        return (new CamtFixtureBuilder())->statement(['seq' => '1', 'currency' => 'EUR', 'entries' => $entries])->toXml();
    }

    /** Rows this connection has read so far. */
    private static function rowsRead(): int
    {
        global $db;
        $resql = $db->query("SHOW SESSION STATUS WHERE Variable_name IN ('Handler_read_next', 'Handler_read_rnd_next', 'Handler_read_key')");
        $sum = 0;
        while ($row = $db->fetch_object($resql)) {
            $sum += (int) $row->Value;
        }
        return $sum;
    }
}
