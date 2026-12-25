<?php

namespace BankImport\Tests\Integration;

use BankImport\EntryRecognition;
use BankImport\Reconcile\AccountModePolicy;
use BankImport\Tests\Support\CamtFixtureBuilder;
use BankImport\Tests\Support\CsvStatementBuilder;
use BankImport\Tests\Support\Integration\AccountModeFixture;
use BankImport\Tests\Support\Integration\HarnessFixtures;
use BankImport\Tests\Support\Integration\HttpSession;
use BankImport\Tests\Support\Integration\ImportedLines;
use BankImport\Tests\Support\Integration\ImportPage;
use BankImport\Tests\Support\Integration\ImportRunner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * An entry that is not written is either really there already or named to the user with the reason
 * (docs/specs/poprawki-importu.md §4).
 */
final class ImportRecognizesEntriesTest extends TestCase
{
    private const PAYMENT = ['amount' => '80.00', 'cd' => 'DBIT', 'ref' => 'REF-7', 'additionalInfo' => 'Zahlung'];
    private const REVERSAL = ['cd' => 'CRDT', 'reversal' => true, 'bookingDate' => '2026-01-20', 'additionalInfo' => 'Storno'] + self::PAYMENT;

    private int $accountId;

    protected function setUp(): void
    {
        global $db, $user, $langs;
        $langs->load('bankimport@bankimport');
        $this->accountId = HarnessFixtures::createBankAccount($db, $user);
        AccountModeFixture::set($db, $this->accountId, AccountModePolicy::MODE_IMPORT);
    }

    public function test_a_reversal_with_the_reference_of_its_payment_is_an_error_not_a_duplicate(): void
    {
        $preview = $this->preview(self::PAYMENT, self::REVERSAL);
        $this->assertSame([EntryRecognition::NEW, EntryRecognition::CONFLICT], array_column($preview['rows'], 'status'));
        $this->assertSame([], $preview['errors'], 'the payment can be imported');
        $this->assertSame([self::text('conflict', 1, '2 (' . self::text('earlier') . ')')], $preview['conflicts']);

        $first = $this->import(self::PAYMENT, self::REVERSAL);
        $this->assertSame([1, 0], [$first['success'], $first['skipped']]);
        $this->assertSame([-80.0], $this->amounts());
        $line = ImportedLines::ofAccount($GLOBALS['db'], $this->accountId)[0]['id'];
        $error = self::text('conflict', 1, '2 (' . self::text('line', $line) . ')');
        $this->assertSame([$error], $first['errors']);

        // In a later file of its own, and in the same file again.
        $this->assertSame([self::text('conflict', 1, '1 (' . self::text('line', $line) . ')')], $this->import(self::REVERSAL)['errors']);
        $again = $this->import(self::PAYMENT, self::REVERSAL);
        $this->assertSame([0, 1, [$error]], [$again['success'], $again['skipped'], $again['errors']]);
        $this->assertSame([-80.0], $this->amounts());
    }

    public function test_a_transaction_entered_by_hand_with_the_banks_reference_settles_the_conflict(): void
    {
        $this->import(self::PAYMENT, self::REVERSAL);
        $this->addLineByHand(80.0, self::REVERSAL['bookingDate'], self::PAYMENT['ref']);

        $again = $this->import(self::PAYMENT, self::REVERSAL);

        $this->assertSame([0, 2, [], []], [$again['success'], $again['skipped'], $again['errors'], $again['notices']]);
        $this->assertSame([-80.0, 80.0], $this->amounts());
    }

    /** A changed line is neither written again nor a false alarm. */
    public function test_a_line_changed_by_hand_is_left_alone_with_a_notice(): void
    {
        global $db;
        $this->import(self::PAYMENT);
        $line = ImportedLines::ofAccount($db, $this->accountId)[0]['id'];
        self::execute('UPDATE ' . MAIN_DB_PREFIX . 'bank SET amount = -75 WHERE rowid = ' . $line);

        $notice = self::text('changed', 1, '1 (' . self::text('line', $line) . ')');
        $this->assertSame([$notice], $this->preview(self::PAYMENT)['notices']);
        $again = $this->import(self::PAYMENT);

        $this->assertSame([0, 0, [], [$notice]], [$again['success'], $again['skipped'], $again['errors'], $again['notices']]);
        $this->assertSame([-75.0], $this->amounts());
    }

    /** The fee setting may change between two imports of one file. */
    public function test_the_same_file_with_the_other_fee_setting_is_already_imported(): void
    {
        global $db;
        $entry = self::PAYMENT + ['charges' => '<TtlChrgsAndTaxAmt Ccy="EUR">2.00</TtlChrgsAndTaxAmt>'];
        foreach ([[true, false], [false, true]] as $settings) {
            $this->setUp();
            foreach ($settings as $run => $splitFees) {
                $preview = ImportRunner::previewContent($db, $this->accountId, self::camt($entry), $splitFees);
                $this->assertSame([$run === 0 ? EntryRecognition::NEW : EntryRecognition::DUPLICATE], array_values(array_unique(array_column($preview['rows'], 'status'))));
                $result = ImportRunner::processContent($db, $this->accountId, self::camt($entry), $splitFees);
                $this->assertSame([1 - $run, $run, [], []], [$result['success'], $result['skipped'], $result['errors'], $result['notices']]);
            }
            $this->assertSame(-80.0, array_sum($this->amounts()));
        }
    }

    public function test_identical_rows_of_one_file_are_named_as_repeated(): void
    {
        global $db;
        $csv = CsvStatementBuilder::csv([], [], ['purpose' => 'andere'], []);
        $notice = self::text('repeated', 2, '3, 5');

        $preview = ImportRunner::previewContent($db, $this->accountId, $csv);
        $this->assertSame([EntryRecognition::NEW, EntryRecognition::REPEATED, EntryRecognition::NEW, EntryRecognition::REPEATED], array_column($preview['rows'], 'status'));
        $this->assertSame([$notice], $preview['notices']);

        $first = ImportRunner::processContent($db, $this->accountId, $csv);
        $this->assertSame([2, 0, [], [$notice]], [$first['success'], $first['skipped'], $first['errors'], $first['notices']]);
        $second = ImportRunner::processContent($db, $this->accountId, $csv);
        $this->assertSame([0, 2, [], [$notice]], [$second['success'], $second['skipped'], $second['errors'], $second['notices']]);
    }

    public static function misreadAmounts(): array
    {
        return ['-12,50' => ['-12,50', -12.5, -1250.0], '1.234,56' => ['1.234,56', 1234.56, 1.23]];
    }

    /**
     * A row an earlier version imported as -1250 (docs/specs/poprawki-importu.md §2) is not written a
     * second time with the right amount beside the wrong one.
     */
    #[DataProvider('misreadAmounts')]
    public function test_a_row_imported_earlier_with_a_misread_amount_is_named_not_doubled(string $text, float $right, float $misread): void
    {
        global $db;
        // The line as the earlier version left it: the import of the amount it had read.
        ImportRunner::processContent($db, $this->accountId, CsvStatementBuilder::csv(['amount' => number_format($misread, 2, '.', '')]));
        $line = ImportedLines::ofAccount($db, $this->accountId)[0]['id'];
        $csv = CsvStatementBuilder::csv(['amount' => $text]);

        $error = self::text('misread', 1, '2 (' . self::text('line', $line) . ')');
        $this->assertSame([$error], ImportRunner::previewContent($db, $this->accountId, $csv)['conflicts']);
        $this->assertSame([$error], ImportRunner::processContent($db, $this->accountId, $csv)['errors']);
        $this->assertSame([$misread], $this->amounts());

        self::execute('UPDATE ' . MAIN_DB_PREFIX . 'bank SET amount = ' . $right . ' WHERE rowid = ' . $line);
        $corrected = ImportRunner::processContent($db, $this->accountId, $csv);
        $this->assertSame([0, 1, []], [$corrected['success'], $corrected['skipped'], $corrected['errors']]);
        $this->assertSame([$right], $this->amounts());
    }

    public function test_the_page_names_the_conflict_and_still_imports_the_rest(): void
    {
        global $db, $langs;
        $http = HttpSession::loginAsHarnessAdmin();
        $preview = ImportPage::uploadContent($http, $this->accountId, self::camt(self::PAYMENT, self::REVERSAL, self::PAYMENT), 'statement.xml');

        $this->assertTrue(ImportPage::showsMessage($preview, self::text('conflict', 1, '2 (' . self::text('earlier') . ')')));
        $this->assertTrue(ImportPage::showsMessage($preview, self::text('repeated', 1, '3')));
        foreach ([EntryRecognition::NEW, EntryRecognition::CONFLICT, EntryRecognition::REPEATED] as $verdict) {
            $this->assertStringContainsString('>' . $langs->trans('BANKIMPORT_Preview_Status_' . $verdict) . '</td>', $preview);
        }

        $result = ImportPage::commit($http, $preview, $this->accountId);

        $line = ImportedLines::ofAccount($db, $this->accountId)[0]['id'];
        $this->assertTrue(ImportPage::showsMessage($result, self::text('conflict', 1, '2 (' . self::text('line', $line) . ')')));
        $this->assertTrue(ImportPage::showsMessage($result, self::text('repeated', 1, '3')));
        $this->assertSame([-80.0], $this->amounts());
    }

    private static function camt(array ...$entries): string
    {
        return (new CamtFixtureBuilder())->statement(['seq' => '1', 'currency' => 'EUR', 'entries' => $entries])->toXml();
    }

    private function preview(array ...$entries): array
    {
        return ImportRunner::previewContent($GLOBALS['db'], $this->accountId, self::camt(...$entries));
    }

    private function import(array ...$entries): array
    {
        return ImportRunner::processContent($GLOBALS['db'], $this->accountId, self::camt(...$entries));
    }

    /** @return list<float> */
    private function amounts(): array
    {
        return array_column(ImportedLines::ofAccount($GLOBALS['db'], $this->accountId), 'amount');
    }

    /** As the page "Entries" of the bank account does. */
    private function addLineByHand(float $amount, string $day, string $number): void
    {
        global $db, $user;
        $account = new \Account($db);
        $account->fetch($this->accountId);
        $this->assertGreaterThan(0, $account->addline(strtotime($day), 'VIR', 'von Hand', $amount, $number, 0, $user));
    }

    private static function execute(string $sql): void
    {
        self::assertNotFalse($GLOBALS['db']->query($sql));
    }

    private static function text(string $name, ...$values): string
    {
        global $langs;
        $key = 'BANKIMPORT_Recognized_' . $name;
        $text = $langs->trans($key, ...$values);
        self::assertStringStartsNotWith($key, $text, 'the text exists');
        return $text;
    }
}
