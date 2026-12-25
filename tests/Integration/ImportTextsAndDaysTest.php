<?php

namespace BankImport\Tests\Integration;

use BankImport\EntryRecognition;
use BankImport\ImportKey;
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
 * Long texts, the encoding of a CSV file and the day of a camt entry (docs/specs/poprawki-importu.md §6).
 */
final class ImportTextsAndDaysTest extends TestCase
{
    private const NAME = 'Müller & Söhne';

    private int $accountId;
    private string $timeZone;

    protected function setUp(): void
    {
        global $db, $user, $langs;
        $langs->load('bankimport@bankimport');
        $this->timeZone = date_default_timezone_get();
        $this->accountId = HarnessFixtures::createBankAccount($db, $user);
        AccountModeFixture::set($db, $this->accountId, AccountModePolicy::MODE_IMPORT);
    }

    protected function tearDown(): void
    {
        date_default_timezone_set($this->timeZone);
    }

    public function test_a_long_text_with_a_wide_character_at_the_limit_is_imported(): void
    {
        $text = str_repeat('a', 254) . 'ü und mehr';
        $xml = (new CamtFixtureBuilder())->statement(['entries' => [
            ['amount' => '1.00', 'additionalInfo' => $text], ['amount' => '2.00', 'ref' => 'R', 'details' => [['amount' => null, 'debtor' => $text]]],
        ]])->toXml();
        foreach ([CsvStatementBuilder::csv(['purpose' => $text]), $xml] as $content) {
            $this->assertSame([], $this->import($content)['errors']);
        }
        $lines = $this->lines();
        $cut = str_repeat('a', 254);
        $this->assertSame([$cut, $cut, $cut], [$lines[0]['label'], $lines[1]['label'], $lines[2]['owner']]);
    }

    public static function encodings(): array
    {
        return ['ISO-8859-1 chosen' => ['ISO-8859-1'], 'UTF-8 chosen' => ['UTF-8']];
    }

    #[DataProvider('encodings')]
    public function test_a_utf8_csv_is_read_right_whatever_was_chosen(string $chosen): void
    {
        $csv = CsvStatementBuilder::csv(['name' => self::NAME]);
        $this->assertSame([1, []], self::counts($this->import($csv, $chosen)));
        $this->assertSame([self::NAME], array_column($this->lines(), 'owner'));
        // The other choice, and the same file in the other encoding, are the same row.
        foreach ([[$csv, 'UTF-8'], [$csv, 'ISO-8859-1'], [self::latin($csv), 'ISO-8859-1']] as [$content, $encoding]) {
            $this->assertSame(EntryRecognition::DUPLICATE, $this->preview($content, $encoding)['rows'][0]['status']);
            $this->assertSame([0, []], self::counts($this->import($content, $encoding)));
        }
    }

    public function test_a_file_that_is_not_utf8_is_refused_when_utf8_was_chosen(): void
    {
        global $langs;
        $error = $langs->trans('BANKIMPORT_EntryError_csv_encoding');
        $csv = self::latin(CsvStatementBuilder::csv(['name' => self::NAME]));
        $this->assertSame([$error], $this->preview($csv, 'UTF-8')['errors']);
        $this->assertSame([0, [$error]], self::counts($this->import($csv, 'UTF-8')));
        $this->assertSame([], $this->lines());
        $this->assertSame([1, []], self::counts($this->import($csv, 'ISO-8859-1')));
        $this->assertSame([self::NAME], array_column($this->lines(), 'owner'));
    }

    /**
     * An earlier version stored "MÃ¼ller" for a UTF-8 file with ISO-8859-1 chosen, also of a text that
     * grew over the limit that way (the "a" puts the cut between characters: else nothing was stored). The row is recognized under that key; no second line is written.
     */
    public function test_a_row_imported_garbled_before_is_not_imported_again(): void
    {
        $rows = [['name' => self::NAME], ['name' => self::NAME], ['purpose' => 'a' . str_repeat('ü', 100)], ['name' => self::NAME, 'amount' => '-12,50']];
        $csv = CsvStatementBuilder::csv(...$rows);
        $garbled = (string) iconv('ISO-8859-1', 'UTF-8', $csv);
        // What the earlier version wrote is what this one writes for the garbled text itself.
        $this->assertSame([3, []], self::counts($this->import($garbled, 'UTF-8')));

        // The same rows, also as an export in the other encoding. The second one is a repetition.
        foreach ([$csv, self::latin($csv)] as $content) {
            $again = $this->import($content, 'ISO-8859-1');
            $this->assertSame([0, 3, [], 1], [$again['success'], $again['skipped'], $again['errors'], count($again['notices'])]);
            $this->assertCount(3, $this->lines());
        }
    }

    /** Both faults of the earlier version at once: the text garbled and the amount misread. */
    public function test_a_garbled_row_with_a_misread_amount_is_named(): void
    {
        global $langs;
        $garbled = (string) iconv('ISO-8859-1', 'UTF-8', CsvStatementBuilder::csv(['name' => self::NAME, 'amount' => '-1250.00']));
        $this->import($garbled, 'UTF-8');
        $line = $langs->trans('BANKIMPORT_Recognized_line', $this->lines()[0]['id']);

        $again = $this->import(CsvStatementBuilder::csv(['name' => self::NAME, 'amount' => '-12,50']));

        $this->assertSame([$langs->trans('BANKIMPORT_Recognized_misread', 1, '2 (' . $line . ')')], $again['errors']);
        $this->assertCount(1, $this->lines());
    }

    /** A database that is not strict stored a text cut inside a character, and its key was made of that text. */
    public function test_a_row_stored_with_its_text_cut_inside_a_character_is_not_imported_again(): void
    {
        global $db;
        $text = str_repeat('a', 254) . 'ü und mehr';
        $day = strtotime('2026-01-05');
        $cut = substr($text, 0, 255);
        $csv = CsvStatementBuilder::csv(['purpose' => $text]);
        $xml = (new CamtFixtureBuilder())->statement(['seq' => '1', 'currency' => 'EUR', 'entries' => [['amount' => '1.00', 'bookingDate' => '2026-01-05', 'additionalInfo' => $text]]])->toXml();
        $keys = [[$csv, ImportKey::build(null, 'DE00999990000000000011', 'Fikcja Verein e.V.', -25.0, $cut, '', $day)], [$xml, ImportKey::build(null, '', '', 1.0, $cut, '', $day)]];
        foreach ($keys as [$content, $key]) {
            $this->setUp();
            $this->import($content);
            $line = $this->lines()[0];
            $this->assertNotSame($key, $line['import_key']);
            $this->assertNotFalse($db->query('UPDATE ' . MAIN_DB_PREFIX . "bank SET import_key = '" . $key . "' WHERE rowid = " . $line['id']));
            $again = $this->import($content);
            $this->assertSame([0, 1, []], [$again['success'], $again['skipped'], $again['errors']]);
        }
    }

    /** The key of an entry with the placeholder "0" as reference holds the day, which stays that of the server. */
    public function test_a_placeholder_reference_keeps_its_key(): void
    {
        date_default_timezone_set('Europe/Zurich');
        $this->import((new CamtFixtureBuilder())->statement(['entries' => [['amount' => '1.00', 'ref' => '0', 'bookingDateTime' => '2026-01-15T23:30:00Z']]])->toXml());
        $this->assertSame(['2026-01-16'], array_column($this->lines(), 'dateo'));
        $this->assertSame([ImportKey::build('0', '', '', 1.0, '', '', strtotime('2026-01-16'))], array_column($this->lines(), 'import_key'));
    }

    public function test_a_placeholder_day_is_refused(): void
    {
        global $langs;
        foreach ([['valueDate' => '1900-01-01'], ['bookingDate' => '0001-01-01'], ['bookingDateTime' => '2026-01-15T25:61:61Z']] as $day) {
            $xml = (new CamtFixtureBuilder())->statement(['entries' => [$day + ['amount' => '1.00', 'ref' => 'R']]])->toXml();
            $field = isset($day['valueDate']) ? 'camt_value_date' : 'camt_booking_date';
            $this->assertSame(['Entry 1: ' . $langs->trans('BANKIMPORT_EntryError_' . $field)], $this->import($xml)['errors']);
        }
        $this->assertSame([], $this->lines());
    }

    public function test_a_long_name_in_a_csv_row_is_imported(): void
    {
        $this->assertSame([1, []], self::counts($this->import(CsvStatementBuilder::csv(['name' => str_repeat('a', 254) . 'ü und mehr']))));
        $this->assertSame([str_repeat('a', 254)], array_column($this->lines(), 'owner'));
    }

    public static function serverZones(): array
    {
        return array_combine($zones = ['Europe/Zurich', 'UTC', 'America/New_York', 'Pacific/Auckland'], array_map(static fn(string $z): array => [$z], $zones));
    }

    /** The day the bank wrote, wherever the server is; a line of an earlier version is still recognized. */
    #[DataProvider('serverZones')]
    public function test_the_day_of_an_entry_with_a_reference_is_the_day_in_the_file(string $zone): void
    {
        global $db;
        date_default_timezone_set($zone);
        $xml = (new CamtFixtureBuilder())->statement(['seq' => '1', 'currency' => 'EUR', 'entries' => [
            ['amount' => '1.00', 'ref' => 'LATE', 'bookingDateTime' => '2026-01-15T23:30:00Z'],
            ['amount' => '2.00', 'ref' => 'EARLY', 'bookingDateTime' => '2026-01-15T00:30:00Z'],
        ]])->toXml();
        $this->assertSame([2, []], self::counts($this->import($xml)));
        $this->assertSame(['2026-01-15', '2026-01-15'], array_column($this->lines(), 'dateo'));

        foreach ($this->lines() as $i => $line) {
            $former = date('Y-m-d', strtotime(['2026-01-15T23:30:00Z', '2026-01-15T00:30:00Z'][$i]));
            $this->assertNotFalse($db->query('UPDATE ' . MAIN_DB_PREFIX . "bank SET dateo = '" . $former . "' WHERE rowid = " . $line['id']));
        }
        $again = $this->import($xml);
        $this->assertSame([0, 2, [], []], [$again['success'], $again['skipped'], $again['errors'], $again['notices']]);
    }

    /** Without a reference the day is in the key, so it stays the day of the server. */
    #[DataProvider('serverZones')]
    public function test_the_day_of_an_entry_without_a_reference_stays_the_day_of_the_server(string $zone): void
    {
        date_default_timezone_set($zone);
        $this->import((new CamtFixtureBuilder())->statement(['entries' => [['amount' => '1.00', 'bookingDateTime' => '2026-01-15T23:30:00Z']]])->toXml());
        $this->assertSame([date('Y-m-d', strtotime('2026-01-15T23:30:00Z'))], array_column($this->lines(), 'dateo'));
    }

    private static function latin(string $utf8): string
    {
        return (string) iconv('UTF-8', 'ISO-8859-1', $utf8);
    }

    private function import(string $content, string $encoding = 'UTF-8'): array
    {
        return ImportRunner::processContent($GLOBALS['db'], $this->accountId, $content, false, $encoding);
    }

    private function preview(string $content, string $encoding): array
    {
        return ImportRunner::previewContent($GLOBALS['db'], $this->accountId, $content, false, $encoding);
    }

    /** @return array{0: int, 1: list<string>} */
    private static function counts(array $result): array
    {
        return [$result['success'], $result['errors']];
    }

    private function lines(): array
    {
        return ImportedLines::ofAccount($GLOBALS['db'], $this->accountId);
    }
}
