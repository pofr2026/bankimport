<?php

namespace BankImport\Tests\Integration;

use BankImport\Reconcile\AccountModePolicy;
use BankImport\Tests\Support\CamtFixtureBuilder;
use BankImport\Tests\Support\CsvStatementBuilder;
use BankImport\Tests\Support\Integration\AccountModeFixture;
use BankImport\Tests\Support\Integration\HarnessFixtures;
use BankImport\Tests\Support\Integration\ImportedLines;
use BankImport\Tests\Support\Integration\ImportRunner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * An entry the bank has not booked yet is not written as a bank line; it is named to the user
 * (docs/specs/poprawki-importu.md §5).
 */
final class ImportOnlyBookedEntriesTest extends TestCase
{
    public static function files(): array
    {
        $entries = [
            ['amount' => '10.00', 'ref' => 'A'],
            ['amount' => '4.00', 'ref' => 'B', 'status' => 'PDNG'],
            ['amount' => '3.00', 'additionalInfo' => 'Avis', 'status' => 'INFO'],
            ['amount' => '2.00', 'ref' => 'C', 'omit' => ['Sts']],
        ];
        $camt = static fn(string $version): string => (new CamtFixtureBuilder('camt.053', $version))->statement(['seq' => '1', 'currency' => 'EUR', 'entries' => $entries])->toXml();
        return [
            'camt.053 .04' => [$camt('04'), '2, 3'],
            'camt.053 .08' => [$camt('08'), '2, 3'],
            'csv without the last columns' => [preg_replace('/;EUR;$/m', '', CsvStatementBuilder::csv(
                ['amount' => '10,00'], ['amount' => '4,00', 'info' => 'Umsatz vorgemerkt'], ['amount' => '2,00', 'info' => ''],
            )), '3'],
            'csv' => [CsvStatementBuilder::csv(
                ['amount' => '10,00'],
                // The bank leaves the booking day of a pending row empty.
                ['amount' => '4,00', 'info' => 'Umsatz vorgemerkt', 'bookingDate' => ''],
                ['amount' => '3,00', 'info' => 'umsatz vorgemerkt'],
                ['amount' => '2,00', 'info' => ''],
            ), '3, 4'],
        ];
    }

    #[DataProvider('files')]
    public function test_only_booked_entries_are_written(string $content, string $places): void
    {
        global $db;
        $accountId = $this->account();

        $preview = ImportRunner::previewContent($db, $accountId, $content);
        $result = ImportRunner::processContent($db, $accountId, $content);

        $this->assertSame([10.0, 2.0], array_column(ImportedLines::ofAccount($db, $accountId), 'amount'));
        $this->assertSame([10.0, 2.0], array_column($preview['rows'], 'amount'));
        $notices = [self::text('not_booked', substr_count($places, ',') + 1, $places)];
        $this->assertSame([[], $notices], [$preview['errors'], $preview['notices']]);
        $this->assertSame([2, 0, [], $notices], [$result['success'], $result['skipped'], $result['errors'], $result['notices']]);
        $isCsv = strpos($content, '<') === false;
        // Nothing is missing, and the totals of the bank prove nothing.
        $this->assertSame($isCsv ? [] : ['ok', 'skipped'], self::statuses($result));
    }

    /** The entry comes back booked in a later statement; that one is imported once. */
    public function test_the_entry_is_imported_once_it_is_booked(): void
    {
        global $db;
        foreach ([['ref' => 'B'], []] as $reference) {
            $accountId = $this->account();
            foreach ([['PDNG', 0], ['BOOK', 1], ['BOOK', 0], ['PDNG', 0]] as [$status, $written]) {
                $this->assertSame($written, ImportRunner::processContent($db, $accountId, self::entry($status, $reference))['success']);
            }
            $this->assertSame([4.0], array_column(ImportedLines::ofAccount($db, $accountId), 'amount'));
        }
    }

    /** An earlier version wrote such entries: the line is named, in the preview too, and stays. */
    public function test_the_line_of_an_entry_imported_too_early_is_named(): void
    {
        global $db;
        $csv = static fn(string $info): string => CsvStatementBuilder::csv(['amount' => '4,00', 'info' => $info]);
        $cases = [[self::entry('BOOK', ['ref' => 'B']), self::entry('PDNG', ['ref' => 'B']), 1], [self::entry('BOOK', []), self::entry('INFO', []), 1],
            [$csv('Umsatz gebucht'), $csv('Umsatz vorgemerkt'), 2]];
        foreach ($cases as [$asStored, $content, $place]) {
            $accountId = $this->account();
            ImportRunner::processContent($db, $accountId, $asStored);
            $lines = ImportedLines::ofAccount($db, $accountId);
            $notice = self::text('not_booked', 1, $place . ' (' . self::text('line', $lines[0]['id']) . ')');
            $this->assertSame([$notice], ImportRunner::previewContent($db, $accountId, $content)['notices']);
            $this->assertSame([$notice], ImportRunner::processContent($db, $accountId, $content)['notices']);
            $this->assertSame($lines, ImportedLines::ofAccount($db, $accountId));
        }
    }

    private function account(): int
    {
        global $db, $user;
        $accountId = HarnessFixtures::createBankAccount($db, $user);
        AccountModeFixture::set($db, $accountId, AccountModePolicy::MODE_IMPORT);
        return $accountId;
    }

    private static function entry(string $status, array $more): string
    {
        return (new CamtFixtureBuilder())->statement(['id' => 'S-' . $status, 'seq' => '1', 'currency' => 'EUR', 'entries' => [$more + ['amount' => '4.00', 'status' => $status]]])->toXml();
    }

    /** @return list<string> the statuses of the statement check */
    private static function statuses(array $result): array
    {
        $statuses = array_values(array_unique(array_column($result['verification'] ?? [], 'status')));
        sort($statuses);
        return $statuses;
    }

    private static function text(string $key, ...$values): string
    {
        global $langs;
        $langs->load('bankimport@bankimport');
        return $langs->trans('BANKIMPORT_Recognized_' . $key, ...$values);
    }
}
