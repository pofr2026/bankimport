<?php

namespace BankImport\Tests\Integration;

use BankImport\EntryRecognition;
use BankImport\ImportKey;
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

    /**
     * The bank gave one reference to two transactions of the same day and amount. The second one is still not
     * written, but no longer passes for already imported.
     */
    public function test_a_transaction_with_another_party_under_the_same_reference_is_named(): void
    {
        global $db;
        [$first, $second] = [self::to('Alfa Beispiel AG'), self::to('Beta & Muster <i>GmbH</i>')];
        $this->assertSame([1, 0, [], []], self::outcome($this->import($first)));
        $line = ImportedLines::ofAccount($db, $this->accountId)[0]['id'];
        $notice = self::text('other_party', 1, '1 (' . $this->parties('Beta & Muster iGmbH/i', self::text('line', $line), 'Alfa Beispiel AG') . ')');

        $preview = $this->preview($second);
        $this->assertSame([[EntryRecognition::OTHER_PARTY], [], [], [$notice]],
            [array_column($preview['rows'], 'status'), $preview['errors'], $preview['conflicts'], $preview['notices']]);
        $this->assertSame([0, 0, [], [$notice]], self::outcome($this->import($second)));
        $this->assertSame([-80.0], $this->amounts());

        // The page shows the names of both, as text and as the import stores them.
        $page = ImportPage::uploadContent(HttpSession::loginAsHarnessAdmin(), $this->accountId, self::camt($second), 'statement.xml');
        $this->assertStringContainsString('Beta &amp; Muster iGmbH/i; ' . self::text('line', $line) . ': Alfa Beispiel AG)', $page);
        $this->assertStringNotContainsString('<i>GmbH', $page);

        // Entered by hand with the reference as its number, it is there.
        $this->addLineByHand(-80.0, '2026-01-15', self::PAYMENT['ref'], 'Beta & Muster GmbH');
        $this->assertSame([0, 2, [], []], self::outcome($this->import($first, self::to('Beta & Muster GmbH'))));
        $this->assertSame([-80.0, -80.0], $this->amounts());
    }

    public function test_another_party_in_the_same_file_is_not_called_a_repetition(): void
    {
        $entries = [self::to('Alfa Beispiel AG'), self::to('Beta Muster GmbH'), self::to('Beta Muster GmbH')];
        $notices = fn(string $place): array => [self::text('other_party', 1, '2 (' . $this->parties('Beta Muster GmbH', $place, 'Alfa Beispiel AG') . ')'), self::text('repeated', 1, '3')];

        $this->assertSame($notices(self::text('earlier')), $this->preview(...$entries)['notices']);
        $result = $this->import(...$entries);
        $line = ImportedLines::ofAccount($GLOBALS['db'], $this->accountId)[0]['id'];
        $this->assertSame([1, 0, [], $notices(self::text('line', $line))], self::outcome($result));
        $this->assertSame([-80.0], $this->amounts());
        // The statement has one more entry than the account: the check says so too.
        $this->assertContains('mismatch', array_column($result['verification'], 'status'));
    }

    /** Version .08 puts the name one level deeper. */
    public function test_another_party_in_a_file_of_version_08_is_named(): void
    {
        $entries = [self::to08('Alfa Beispiel AG'), self::to08('Beta Muster GmbH')];
        $notice = fn(int $number, string $place): array => [self::text('other_party', 1, $number . ' (' . $this->parties('Beta Muster GmbH', $place, 'Alfa Beispiel AG') . ')')];
        $preview = $this->preview(...$entries);
        $this->assertSame([$notice(2, self::text('earlier')), 'Alfa Beispiel AG'], [$preview['notices'], $preview['rows'][0]['owner']]);
        $result = $this->import(...$entries);
        [$line] = ImportedLines::ofAccount($GLOBALS['db'], $this->accountId);
        $this->assertSame([1, 0, [], $notice(2, self::text('line', $line['id']))], self::outcome($result));
        $this->assertSame('Alfa Beispiel AG', $line['owner']);
        $this->assertSame([0, 1, [], []], self::outcome($this->import($entries[0])));

        // Also when it comes in a file of its own.
        $this->assertSame($notice(1, self::text('line', $line['id'])), $this->preview($entries[1])['notices']);
        $this->assertSame([0, 0, [], $notice(1, self::text('line', $line['id']))], self::outcome($this->import($entries[1])));
        $this->assertSame([-80.0], $this->amounts());
    }

    public function test_the_fee_line_has_the_name_of_version_08_too(): void
    {
        $this->importWithFees(true, ['ref' => 'REF-8'] + self::to08('Alfa Beispiel AG') + self::withFee('Alfa Beispiel AG'));
        $this->assertSame(['Alfa Beispiel AG', 'Alfa Beispiel AG'], array_column(ImportedLines::ofAccount($GLOBALS['db'], $this->accountId), 'owner'));
    }

    public static function namesOfEarlierVersions(): array
    {
        return ['initiating party' => ['Erika Beispiel'], 'no name' => ['']];
    }

    /** An earlier version stored the initiating party, or no name, from version .08: that is no other party. */
    #[DataProvider('namesOfEarlierVersions')]
    public function test_a_line_with_the_name_of_an_earlier_version_is_recognized(string $stored): void
    {
        $entry = self::to08('Alfa Beispiel AG');
        $this->import($entry);
        self::execute('UPDATE ' . MAIN_DB_PREFIX . "bank SET emetteur = '" . $stored . "' WHERE fk_account = " . $this->accountId);

        $this->assertSame([[], [], ['duplicate']], [$this->preview($entry)['conflicts'], $this->preview($entry)['notices'], array_column($this->preview($entry)['rows'], 'status')]);
        $this->assertSame([0, 1, [], []], self::outcome($this->import($entry)));
        $this->assertSame([$stored], array_column(ImportedLines::ofAccount($GLOBALS['db'], $this->accountId), 'owner'));
    }

    /** Without a reference the name is part of the import key: name and key stay those of earlier versions. */
    public function test_the_name_of_an_entry_without_a_reference_stays(): void
    {
        global $db;
        foreach ([null, '0'] as $reference) {
            $this->setUp();
            $this->import(['ref' => $reference] + self::to08('Alfa Beispiel AG'));
            [$line] = ImportedLines::ofAccount($db, $this->accountId);
            $key = ImportKey::build($reference, '', 'Erika Beispiel', -80.0, self::PAYMENT['additionalInfo'], '', strtotime('2026-01-15 00:00:00'));
            $this->assertSame(['Erika Beispiel', $key], [$line['owner'], $line['import_key']]);
        }
    }

    /** What the import stores without markup is still the name in the file. */
    public function test_a_name_with_markup_is_recognized_in_the_stored_line(): void
    {
        foreach ([self::to('A<B Muster> & Co AG'), self::to08('A<B Muster> & Co AG')] as $entry) {
            $this->setUp();
            $this->import($entry);
            $this->assertSame([0, 1, [], []], self::outcome($this->import($entry)));
            $this->assertSame([[-80.0, 'AB Muster & Co AG']], array_map(static fn(array $l): array => [$l['amount'], $l['owner']], ImportedLines::ofAccount($GLOBALS['db'], $this->accountId)));
        }
    }

    /** A line renamed by hand in the page of the line stays; only another name is worth a look. */
    public function test_a_line_renamed_by_hand_is_a_notice_and_a_shorter_name_is_not(): void
    {
        foreach (['ALFA  BEISPIEL' => 0, 'Alfa' => 0, 'Gamma AG' => 1] as $name => $count) {
            $this->setUp();
            $this->import(self::to('Alfa Beispiel AG'));
            self::execute('UPDATE ' . MAIN_DB_PREFIX . "bank SET emetteur = '" . $name . "' WHERE fk_account = " . $this->accountId);
            $again = $this->import(self::to('Alfa Beispiel AG'));
            $this->assertSame([0, 1 - $count, $count], [$again['success'], $again['skipped'], count($again['notices'])], $name);
            $this->assertSame([-80.0], $this->amounts());
        }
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

    /** XML allows both quotes: the refund of a charge is no cost in either notation, so the entry stays whole. */
    public function test_a_refunded_charge_is_not_split_off_whatever_the_quotes_of_the_file(): void
    {
        global $db;
        $refund = ['amount' => '1000.00', 'charges' => '<Rcrd><Amt Ccy="EUR">2.00</Amt><CdtDbtInd>CRDT</CdtDbtInd></Rcrd>'] + self::PAYMENT;
        $charge = ['ref' => 'REF-8', 'charges' => '<Rcrd><Amt Ccy="EUR">2.00</Amt><CdtDbtInd>DBIT</CdtDbtInd></Rcrd>'] + $refund;
        $double = self::camt($refund, $charge);
        foreach (['"' => $double, "'" => preg_replace('/xmlns="([^"]+)"/', "xmlns='$1'", $double), 'spaces' => str_replace('xmlns=', 'xmlns = ', $double)] as $notation => $content) {
            $this->setUp();
            $this->assertSame([-1000.0, -998.0, -2.0], array_column(ImportRunner::previewContent($db, $this->accountId, $content, true)['rows'], 'amount'), $notation);
            ImportRunner::processContent($db, $this->accountId, $content, true);
            $this->assertSame([-1000.0, -998.0, -2.0], $this->amounts(), $notation);
        }
    }

    /** The key of an entry with the placeholder "0" is made of the amount of its main line, so the fee setting changes it. */
    #[DataProvider('feeSettings')]
    public function test_an_entry_with_a_placeholder_reference_is_recognized_under_the_other_fee_setting(bool $splitFirst): void
    {
        global $db;
        [$alfa, $beta] = [self::withFee('Alfa Beispiel AG'), self::withFee('Beta Muster GmbH')];
        $stored = $splitFirst ? [-198.0, -2.0] : [-200.0];
        $this->assertSame([1, 0, [], []], self::outcome($this->importWithFees($splitFirst, $alfa)));
        $this->assertSame($stored, $this->amounts());

        // The key of the other setting may also be that of another transaction, so the user is told.
        $line = ImportedLines::ofAccount($db, $this->accountId)[0]['id'];
        $notice = self::text('other_setting', 1, $this->place(1, -200.0, $line));
        $preview = ImportRunner::previewContent($db, $this->accountId, self::camt($alfa), !$splitFirst);
        $this->assertSame([[EntryRecognition::OTHER_SETTING], [], [], [$notice]],
            [array_values(array_unique(array_column($preview['rows'], 'status'))), $preview['errors'], $preview['conflicts'], $preview['notices']]);
        $again = $this->importWithFees(!$splitFirst, $alfa, $alfa);
        $this->assertSame([0, 1, [], [$notice, self::text('repeated', 1, '2')]], self::outcome($again));
        $this->assertSame($stored, $this->amounts());

        // Another entry of the same day and amount is another transaction.
        $this->assertSame([1, 1, [], [self::text('other_setting', 1, $this->place(2, -200.0, $line))]], self::outcome($this->importWithFees(!$splitFirst, $beta, $alfa)));
        $xml = str_replace('STMT-1', 'STMT-2', self::camt($alfa, $beta));
        $notice = self::text('other_setting', 1, $this->place(2, -200.0, ImportedLines::ofAccount($db, $this->accountId)[count($stored)]['id']));
        $this->assertSame([$notice], ImportRunner::previewContent($db, $this->accountId, $xml, $splitFirst)['notices']);
        $both = ImportRunner::processContent($db, $this->accountId, $xml, $splitFirst);
        $this->assertSame([0, 2, [], [$notice]], self::outcome($both));
        // The check of this other statement knows the fee line only from the recognition.
        $this->assertSame(['ok'], array_values(array_unique(array_column($both['verification'], 'status'))));
        $this->assertSame([...$stored, ...($splitFirst ? [-200.0] : [-198.0, -2.0])], $this->amounts());
    }

    public static function feeSettings(): array
    {
        return ['split first' => [true], 'whole first' => [false]];
    }

    /**
     * A whole entry of 198.00 has the key of the main line of 200.00 with a fee of 2.00. Only the fee line written with
     * it tells them apart: where it does not, the entry is named, neither dropped nor written a second time.
     */
    #[DataProvider('feeSettings')]
    public function test_an_entry_with_the_key_of_another_ones_main_line_is_named(bool $split): void
    {
        global $db;
        $fee = self::withFee('Alfa Beispiel AG');
        $whole = ['amount' => '198.00', 'charges' => null] + $fee;

        // The whole one is stored; the fee line that follows belongs to the entry of another party.
        $this->importWithFees(true, $whole, self::withFee('Beta Muster GmbH'));
        $lines = ImportedLines::ofAccount($db, $this->accountId);
        $this->assertSame([-198.0, -198.0, -2.0], array_column($lines, 'amount'));
        $error = self::text('misread', 1, '1 (' . self::text('line', $lines[0]['id']) . ')');
        $this->assertSame([$error], ImportRunner::previewContent($db, $this->accountId, self::camt($fee), $split)['conflicts']);
        $this->assertSame([0, 0, [$error], []], self::outcome($this->importWithFees($split, $fee)));

        // The one with the fee is stored, split: the whole one is not taken for it, and it is not written again.
        $this->setUp();
        $this->importWithFees(true, $fee);
        $lines = ImportedLines::ofAccount($db, $this->accountId);
        $error = self::text('misread', 1, '1 (' . self::text('line', $lines[0]['id']) . ', ' . self::text('line', $lines[1]['id']) . ')');
        $notices = $split ? [] : [self::text('other_setting', 1, $this->place(2, -200.0, $lines[0]['id']))];
        $this->assertSame([0, 1, [$error], $notices], self::outcome($this->importWithFees($split, $whole, $fee)));
        $this->assertSame([-198.0, -2.0], $this->amounts());
    }

    /** One text for all of them, however many a changed setting concerns. */
    public function test_entries_known_only_by_the_other_fee_setting_are_named_in_one_text(): void
    {
        global $db;
        $entries = array_map(static fn(int $net): array => ['amount' => $net . '.00'] + self::withFee('Alfa Beispiel AG'), [200, 300, 400]);
        $this->importWithFees(true, ...$entries);
        $lines = array_column(ImportedLines::ofAccount($db, $this->accountId), 'id');
        $places = [$this->place(1, -200.0, $lines[0]), $this->place(2, -300.0, $lines[2]), $this->place(3, -400.0, $lines[4])];
        $this->assertSame([0, 3, [], [self::text('other_setting', 3, implode(', ', $places))]], self::outcome($this->importWithFees(false, ...$entries)));

        // The same key, but no fee: possibly another transaction. It is not dropped without a word.
        $this->setUp();
        $whole = ['amount' => '198.00', 'charges' => null] + self::withFee('Alfa Beispiel AG');
        $this->importWithFees(true, $whole);
        $line = ImportedLines::ofAccount($db, $this->accountId)[0]['id'];
        $this->assertSame([0, 1, [], [self::text('other_setting', 1, $this->place(1, -198.0, $line))]],
            self::outcome($this->importWithFees(true, ['amount' => '198.00'] + self::withFee('Alfa Beispiel AG'))));
    }

    /** What the texts ask the user to enter by hand has no import key; the import does not write it a second time. */
    public function test_an_entry_with_a_placeholder_reference_entered_by_hand_is_named(): void
    {
        global $db;
        $entry = self::withFee('Alfa Beispiel AG');
        // Its number is of the person, not of the bank: the check after the import does not look for it in the file.
        $this->addLineByHand(-200.0, '2026-01-15', 'CHQ-17', 'Alfa Beispiel AG');
        $line = ImportedLines::ofAccount($db, $this->accountId)[0]['id'];
        foreach ([true, false] as $split) {
            $notice = self::text('by_hand', 1, $this->place(1, -200.0, $line));
            $preview = ImportRunner::previewContent($db, $this->accountId, self::camt($entry), $split);
            $this->assertSame([EntryRecognition::BY_HAND, [$notice]], [$preview['rows'][0]['status'], $preview['notices']]);
            $result = $this->importWithFees($split, $entry);
            $this->assertSame([0, 0, [], [$notice]], self::outcome($result));
            $this->assertNotContains('mismatch', array_column($result['verification'], 'status'), 'the line stands for the entry');
        }
        $this->assertSame([-200.0], $this->amounts());
        // Another day is another transaction.
        $this->assertSame([1, 0, [], []], self::outcome($this->importWithFees(false, ['bookingDate' => '2026-01-16'] + $entry)));

        // A line with the bank's reference of an entry stays that entry's for the check, also when it resembles another one.
        $this->setUp();
        [$alfa, $beta] = [self::to('Alfa Beispiel AG'), self::to('Beta Muster GmbH')];
        $this->import($alfa);
        $this->addLineByHand(-80.0, '2026-01-15', self::PAYMENT['ref'], 'Beta Muster GmbH');
        $checks = array_column($this->import($alfa, $beta, ['ref' => '0'] + $beta)['verification'], 'status', 'check');
        $this->assertSame([false, 'mismatch'], [isset($checks['per_entry']), $checks['unaddressable_sum']]);
    }

    /** Version .08 stores no counterparty for an entry without a reference, but the file names both. */
    #[DataProvider('withoutReference')]
    public function test_another_party_without_a_reference_is_named(?string $reference): void
    {
        $entries = array_map(static fn(string $name): array => ['ref' => $reference] + self::to08($name), ['Alfa Beispiel AG', 'Beta Muster GmbH', 'Alfa Beispiel AG']);
        $notices = fn(string $place): array => [self::text('other_party_unreferenced', 1, '2 (' . self::text('parties_unreferenced',
            dol_print_date(strtotime('2026-01-15'), 'day') . ', ' . price(-80.0), 'Beta Muster GmbH', 'Alfa Beispiel AG', $place) . ')'), self::text('repeated', 1, '3')];
        $preview = $this->preview(...$entries);
        $this->assertSame([[EntryRecognition::NEW, 'other_party_unreferenced', EntryRecognition::REPEATED], $notices(self::text('earlier'))],
            [array_column($preview['rows'], 'status'), $preview['notices']]);
        $result = $this->import(...$entries);
        $line = self::text('line', ImportedLines::ofAccount($GLOBALS['db'], $this->accountId)[0]['id']);
        $this->assertSame([1, 0, [], $notices($line)], self::outcome($result));
        $this->assertSame([-80.0], $this->amounts());
    }

    public static function withoutReference(): array
    {
        return ['no reference' => [null], 'placeholder' => ['0']];
    }

    /** The preview names the fee line of the same file too, like the import. */
    public function test_the_preview_names_the_fee_line_of_an_earlier_entry(): void
    {
        global $db;
        $fee = self::withFee('Alfa Beispiel AG');
        $entries = [$fee, ['amount' => '198.00', 'charges' => null] + $fee];
        $this->assertSame([self::text('misread', 1, '2 (' . self::text('earlier') . ', ' . self::text('earlier_fee') . ')')], ImportRunner::previewContent($db, $this->accountId, self::camt(...$entries), true)['conflicts']);
        $errors = $this->importWithFees(true, ...$entries)['errors'];
        $lines = array_map(static fn(array $line): string => self::text('line', $line['id']), ImportedLines::ofAccount($db, $this->accountId));
        $this->assertSame([self::text('misread', 1, '2 (' . implode(', ', $lines) . ')')], $errors);
    }

    /** The text has the name on the line, also where that is the initiating party of the other entry. */
    public function test_the_name_on_the_line_is_the_one_in_the_text(): void
    {
        global $db;
        [$bank, $muster] = [self::to('Bank X'), ['details' => [['creditorParty' => 'Muster AG', 'initiator' => 'Bank X']]] + self::to('')];
        $this->import($bank);
        $line = self::text('line', ImportedLines::ofAccount($db, $this->accountId)[0]['id']);
        foreach ([1 => [$muster, $bank], 2 => [$bank, $muster]] as $number => $entries) {
            $notice = self::text('other_party', 1, $number . ' (' . $this->parties('Muster AG', $line, 'Bank X') . ')');
            $this->assertSame([$notice], $this->preview(...$entries)['notices']);
            $this->assertSame([0, 1, [], [$notice]], self::outcome($this->import(...$entries)));
        }
        // Removed by hand: said so instead of a name from the file.
        self::execute('UPDATE ' . MAIN_DB_PREFIX . 'bank SET emetteur = NULL WHERE fk_account = ' . $this->accountId);
        $notice = self::text('other_party', 1, '2 (' . $this->parties('Beta Muster GmbH', $line, self::text('no_name')) . ')');
        $this->assertSame([$notice], $this->import($bank, self::to('Beta Muster GmbH'))['notices']);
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

    /** The payment to a party with this name. */
    private static function to(string $name): array
    {
        return self::PAYMENT + ['bookingDate' => '2026-01-15', 'details' => [['creditor' => $name]]];
    }

    /** The same in version .08, ordered by someone else. */
    private static function to08(string $name): array
    {
        return ['details' => [['creditorParty' => $name, 'initiator' => 'Erika Beispiel']]] + self::to($name);
    }

    /** A payment of 200.00 with the placeholder "0" as reference that holds a fee of 2.00. */
    private static function withFee(string $name): array
    {
        return ['ref' => '0', 'amount' => '200.00', 'charges' => '<Rcrd><Amt Ccy="EUR">2.00</Amt><CdtDbtInd>DBIT</CdtDbtInd></Rcrd>'] + self::to($name);
    }

    private function importWithFees(bool $split, array ...$entries): array
    {
        return ImportRunner::processContent($GLOBALS['db'], $this->accountId, self::camt(...$entries), $split);
    }

    /** @return array{0: int, 1: int, 2: list<string>, 3: list<string>} */
    private static function outcome(array $result): array
    {
        return [$result['success'], $result['skipped'], $result['errors'], $result['notices']];
    }

    /** An entry the bank has not booked keeps no line from a booked one, and its own line is named whatever the setting was. */
    public function test_an_entry_not_booked_yet_neither_holds_a_line_nor_hides_its_own(): void
    {
        global $db;
        $bank = self::to('Bank X');
        $this->import($bank);
        $muster = ['details' => [['creditorParty' => 'Muster AG', 'initiator' => 'Bank X']]] + $bank;
        $this->assertSame([0, 1, [], [self::text('not_booked', 1, '2 (' . self::text('line', ImportedLines::ofAccount($db, $this->accountId)[0]['id']) . ')')]],
            self::outcome($this->import($muster, ['status' => 'PDNG'] + $bank)));

        $this->setUp();
        $this->importWithFees(true, self::withFee('Alfa Beispiel AG'));
        $line = self::text('line', ImportedLines::ofAccount($db, $this->accountId)[0]['id']);
        $this->assertSame([0, 0, [], [self::text('not_booked', 1, '1 (' . $line . ')')]],
            self::outcome($this->importWithFees(false, ['status' => 'PDNG'] + self::withFee('Alfa Beispiel AG'))));

        // The text advises to delete the line named, so not one that may be of another transaction.
        $this->setUp();
        $this->importWithFees(true, ['amount' => '198.00', 'charges' => null] + self::withFee('Alfa Beispiel AG'));
        $this->assertSame([0, 0, [], [self::text('not_booked', 1, '1')]],
            self::outcome($this->importWithFees(true, ['status' => 'PDNG', 'amount' => '198.00'] + self::withFee('Alfa Beispiel AG'))));
    }

    /** A fee line left alone behind the line of a CSV row says nothing about the row. */
    public function test_a_csv_row_before_a_fee_line_left_alone_is_already_imported(): void
    {
        global $db;
        $csv = CsvStatementBuilder::csv([]);
        ImportRunner::processContent($db, $this->accountId, $csv);
        $this->importWithFees(true, self::withFee('Alfa Beispiel AG'));
        self::execute('DELETE FROM ' . MAIN_DB_PREFIX . 'bank WHERE rowid = ' . ImportedLines::ofAccount($db, $this->accountId)[1]['id']);
        $this->assertSame([0, 1, [], []], self::outcome(ImportRunner::processContent($db, $this->accountId, $csv)));
    }

    /** Place, day, amount and line of an entry in a text. */
    private function place(int $number, float $amount, int $line): string
    {
        return $number . ' (' . dol_print_date(strtotime('2026-01-15'), 'day') . ', ' . price($amount) . ', ' . self::text('line', $line) . ')';
    }

    private function parties(string $name, string $line, string $storedName): string
    {
        return $GLOBALS['langs']->transnoentities('BANKIMPORT_Recognized_parties', dol_print_date(strtotime('2026-01-15'), 'day') . ', ' . price(-80),
            self::PAYMENT['ref'], $name, $line, $storedName);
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
    private function addLineByHand(float $amount, string $day, string $number, string $name = ''): void
    {
        global $db, $user;
        $account = new \Account($db);
        $account->fetch($this->accountId);
        $this->assertGreaterThan(0, $account->addline(strtotime($day), 'VIR', 'von Hand', $amount, $number, 0, $user, $name));
    }

    private static function execute(string $sql): void
    {
        self::assertNotFalse($GLOBALS['db']->query($sql));
    }

    private static function text(string $name, ...$values): string
    {
        global $langs;
        $key = 'BANKIMPORT_Recognized_' . $name;
        $text = $langs->transnoentities($key, ...$values);
        self::assertStringStartsNotWith($key, $text, 'the text exists');
        return $text;
    }
}
