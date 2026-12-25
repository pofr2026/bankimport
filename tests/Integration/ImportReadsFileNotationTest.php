<?php

namespace BankImport\Tests\Integration;

use BankImport\Reconcile\AccountModePolicy;
use BankImport\StatementValue;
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
 * The import reads amounts and dates by the notation of the file, whatever the user's language, and
 * refuses what it cannot read (docs/specs/poprawki-importu.md §2).
 */
final class ImportReadsFileNotationTest extends TestCase
{
    private const REFERENCE_LANGUAGE = 'de_DE';

    /**
     * Import keys of the three rows of languagesStatement(): sha1 of booking date, IBAN, name, amount with
     * two decimals, purpose and mandate joined by "|", first 14 characters, computed outside the module.
     */
    private const KEYS = ['58d4ba4379f60f', 'a5211e96e913e5', '11bca09493a1c7'];

    public static function languages(): array
    {
        return array_map(static fn(string $code): array => [$code], ['en_US' => 'en_US', 'de_DE' => 'de_DE', 'de_CH' => 'de_CH', 'fr_FR' => 'fr_FR']);
    }

    #[DataProvider('languages')]
    public function test_csv_amounts_do_not_depend_on_the_users_language(string $language): void
    {
        [$result, $lines, $preview] = self::inLanguage($language, fn(): array => self::import(self::languagesStatement()));

        $this->assertSame([], $result['errors']);
        $this->assertSame([-12.5, 1234.56, 1234.56], array_column($lines, 'amount'));
        $this->assertSame([-12.5, 1234.56, 1234.56], array_column($preview['rows'], 'amount'));
        $this->assertSame(self::KEYS, array_column($lines, 'import_key'));
    }

    public function test_the_same_file_in_another_language_is_already_imported(): void
    {
        global $db, $user;
        $accountId = HarnessFixtures::createBankAccount($db, $user);
        AccountModeFixture::set($db, $accountId, AccountModePolicy::MODE_IMPORT);
        $import = static fn(): array => ImportRunner::processContent($db, $accountId, self::languagesStatement());

        $this->assertSame(3, self::inLanguage(self::REFERENCE_LANGUAGE, $import)['success']);
        $second = self::inLanguage('en_US', $import);

        $this->assertSame([0, 3], [$second['success'], $second['skipped']]);
    }

    private static function languagesStatement(): string
    {
        return CsvStatementBuilder::csv(
            ['amount' => '-12,50', 'purpose' => 'A'],
            ['amount' => '1.234,56', 'purpose' => 'B'],
            ['amount' => '1234.56', 'purpose' => 'C'],
        );
    }

    /** On the import page an unreadable row stops the whole file before anything is written. */
    public function test_the_page_refuses_a_file_with_an_unreadable_row(): void
    {
        global $db, $user;
        $accountId = HarnessFixtures::createBankAccount($db, $user);
        AccountModeFixture::set($db, $accountId, AccountModePolicy::MODE_IMPORT);
        $csv = CsvStatementBuilder::csv(['amount' => '1.234'], ['purpose' => 'lesbar']);

        $page = ImportPage::uploadContent(HttpSession::loginAsHarnessAdmin(), $accountId, $csv, 'statement.csv');

        $this->assertFalse(HttpSession::hasHiddenField($page, 'tokenfile'), 'nothing to confirm');
        global $langs;
        $langs->load('bankimport@bankimport');
        $this->assertTrue(ImportPage::showsMessage($page, 'Row 2: ' . $langs->trans('BANKIMPORT_EntryError_csv_amount')));
        $this->assertTrue(ImportPage::showsMessage($page, $langs->trans('BANKIMPORT_Preview_Blocked', 1)));
        $this->assertSame([], ImportedLines::ofAccount($db, $accountId));
    }

    /**
     * The key of a line imported before (German user, price2num()) must be found again: same amount,
     * hence same key, for every valid notation of the file.
     */
    public function test_valid_amounts_keep_the_value_and_so_the_import_key_of_a_german_user(): void
    {
        self::inLanguage(self::REFERENCE_LANGUAGE, function (): void {
            foreach (['-12,50', '12,50', '+12,50', '1.234,56', '-1.234.567,89', '1234,56', '1234.56', '-0,05', '25', '12,5', '0,00'] as $text) {
                $this->assertSame((float) price2num($text), StatementValue::csvAmount($text), $text);
            }
        });
    }

    public static function unreadableRows(): array
    {
        return [
            'ambiguous amount'       => [['amount' => '1.234'], 'BANKIMPORT_EntryError_csv_amount'],
            'text instead of amount' => [['amount' => 'n/a'], 'BANKIMPORT_EntryError_csv_amount'],
            'sign after the amount'  => [['amount' => '12,50-'], 'BANKIMPORT_EntryError_csv_amount'],
            'typographic minus'      => [['amount' => "\u{2212}12,50"], 'BANKIMPORT_EntryError_csv_amount'],
            'four-digit year'        => [['bookingDate' => '05.01.2026'], 'BANKIMPORT_EntryError_csv_booking_date'],
            'no such day'            => [['bookingDate' => '31.02.26'], 'BANKIMPORT_EntryError_csv_booking_date'],
            'not a date'             => [['bookingDate' => 'heute'], 'BANKIMPORT_EntryError_csv_booking_date'],
            'bad value date'         => [['valueDate' => '00.00.00'], 'BANKIMPORT_EntryError_csv_value_date'],
        ];
    }

    /** @param array<string, string> $row */
    #[DataProvider('unreadableRows')]
    public function test_an_unreadable_csv_row_is_an_error_and_writes_nothing(array $row, string $textKey): void
    {
        [$result, $lines, $preview] = self::import(CsvStatementBuilder::csv($row, ['purpose' => 'lesbar']));

        $this->assertSame([['lesbar', -25.0]], array_map(static fn(array $l): array => [$l['label'], $l['amount']], $lines), 'only the readable row');
        $error = 'Row 2: ' . self::text($textKey);
        $this->assertSame([$error], $result['errors']);
        $this->assertSame([$error], $preview['errors']);
    }

    public function test_an_empty_value_date_is_still_the_booking_date(): void
    {
        [$result, $lines] = self::import(CsvStatementBuilder::csv(['valueDate' => '']));
        $this->assertSame([], $result['errors']);
        $this->assertSame([['2026-01-05', '2026-01-05']], array_map(static fn(array $l): array => [$l['dateo'], $l['datev']], $lines));
    }

    public static function unreadableEntries(): array
    {
        return [
            'comma amount'       => ['<Amt Ccy="CHF">12.50</Amt>', '<Amt Ccy="CHF">12,50</Amt>', 'BANKIMPORT_EntryError_camt_amount'],
            'text amount'        => ['<Amt Ccy="CHF">12.50</Amt>', '<Amt Ccy="CHF">abc</Amt>', 'BANKIMPORT_EntryError_camt_amount'],
            'no amount'          => ['<Amt Ccy="CHF">12.50</Amt>', '', 'BANKIMPORT_EntryError_camt_amount'],
            'no direction'       => ["<CdtDbtInd>DBIT</CdtDbtInd>\n        <Sts>", '<Sts>', 'BANKIMPORT_EntryError_camt_direction'],
            'unknown direction'  => ["<CdtDbtInd>DBIT</CdtDbtInd>\n        <Sts>", '<CdtDbtInd>SOLL</CdtDbtInd><Sts>', 'BANKIMPORT_EntryError_camt_direction'],
            'no such day'        => ['<BookgDt><Dt>2026-01-15</Dt>', '<BookgDt><Dt>2026-02-31</Dt>', 'BANKIMPORT_EntryError_camt_booking_date'],
            'no booking date'    => ['<BookgDt><Dt>2026-01-15</Dt></BookgDt>', '', 'BANKIMPORT_EntryError_camt_booking_date'],
            'word after the day' => ['<BookgDt><Dt>2026-01-15</Dt>', '<BookgDt><Dt>2026-01-15 tomorrow</Dt>', 'BANKIMPORT_EntryError_camt_booking_date'],
            'bad value date'     => ['<ValDt><Dt>2026-01-16</Dt>', '<ValDt><Dt>2026-01-32</Dt>', 'BANKIMPORT_EntryError_camt_value_date'],
        ];
    }

    #[DataProvider('unreadableEntries')]
    public function test_an_unreadable_camt_entry_is_an_error_and_writes_nothing(string $valid, string $broken, string $textKey): void
    {
        $xml = (new CamtFixtureBuilder())->statement(['opening' => '100.00', 'entries' => [
            ['amount' => '12.50', 'cd' => 'DBIT', 'ref' => 'REF-1', 'valueDate' => '2026-01-16', 'additionalInfo' => 'kaputt'],
        ]])->toXml();
        $this->assertSame(1, substr_count($xml, $valid), 'the fixture holds the text to break once');

        [$result, $lines, $preview] = self::import(str_replace($valid, $broken, $xml));

        $this->assertSame([], array_map(static fn(array $l): array => [$l['dateo'], $l['datev'], $l['amount']], $lines));
        $error = 'Entry 1: ' . self::text($textKey);
        $this->assertSame([$error], $result['errors']);
        $this->assertSame([$error], $preview['errors']);
    }

    /** @return array{0: array, 1: list<array<string, mixed>>, 2: array} result, written lines, preview before the import */
    private static function import(string $content): array
    {
        global $db, $user;
        $accountId = HarnessFixtures::createBankAccount($db, $user);
        AccountModeFixture::set($db, $accountId, AccountModePolicy::MODE_IMPORT);
        $preview = ImportRunner::previewContent($db, $accountId, $content);
        $result = ImportRunner::processContent($db, $accountId, $content);
        return [$result, ImportedLines::ofAccount($db, $accountId), $preview];
    }

    private static function text(string $key): string
    {
        global $langs;
        $langs->load('bankimport@bankimport');
        $text = $langs->trans($key);
        self::assertNotSame($key, $text, 'the text exists');
        return $text;
    }

    private static function inLanguage(string $code, callable $run)
    {
        global $langs, $conf;
        $previous = $langs;
        $langs = new \Translate('', $conf);
        $langs->setDefaultLang($code);
        $langs->load('main');
        try {
            return $run();
        } finally {
            $langs = $previous;
        }
    }
}
