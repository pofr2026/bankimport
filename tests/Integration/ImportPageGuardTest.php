<?php

namespace BankImport\Tests\Integration;

use BankImport\PageAccess;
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

/** The uploaded file on the import page, from the preview to the confirmation (docs/specs/obrona-stron.md §5). */
final class ImportPageGuardTest extends TestCase
{
    private const OLD_SECONDS = 7200;

    private int $accountId;

    protected function setUp(): void
    {
        global $db, $user, $langs;
        $langs->load('bankimport@bankimport');
        foreach (self::parked() as $file) {
            unlink($file);
        }
        $this->accountId = HarnessFixtures::createBankAccount($db, $user);
        AccountModeFixture::set($db, $this->accountId, AccountModePolicy::MODE_IMPORT);
    }

    public function test_the_parked_file_exists_only_between_preview_and_confirmation(): void
    {
        $http = $this->member();
        $page = $this->preview($http);
        $this->assertCount(1, self::parked());

        ImportPage::commit($http, $page, $this->accountId);

        $this->assertSame([], self::parked());
        $this->assertCount(1, $this->lines());
    }

    public static function filesWithoutPreview(): array
    {
        return [
            'not readable'    => ['<Document><BkToCstmrStmt>', 'statement.xml'],
            'unreadable row'  => [CsvStatementBuilder::csv(['amount' => 'n/a']), 'statement.csv'],
            'no transactions' => [CsvStatementBuilder::csv(), 'statement.csv'],
        ];
    }

    #[DataProvider('filesWithoutPreview')]
    public function test_a_file_that_cannot_be_confirmed_is_not_kept(string $content, string $name): void
    {
        ImportPage::uploadContent($this->member(), $this->accountId, $content, $name);

        $this->assertSame([], self::parked());
    }

    public function test_every_visit_removes_files_of_abandoned_previews(): void
    {
        $http = $this->member();
        $this->preview($http);
        [$abandoned] = self::parked();
        touch($abandoned, time() - self::OLD_SECONDS);
        $this->preview($http);
        $this->assertFileDoesNotExist($abandoned, 'an upload, as before');
        [$abandoned] = self::parked();
        touch($abandoned, time() - self::OLD_SECONDS);

        $this->member()->get(ImportPage::PATH);

        $this->assertSame([], self::parked());
    }

    /** With nobody else on the page, the own preview can be confirmed after the hour too. */
    public function test_the_visit_that_confirms_does_not_remove_its_own_file(): void
    {
        $http = $this->member();
        $page = $this->preview($http);
        touch(self::parked()[0], time() - self::OLD_SECONDS);

        ImportPage::commit($http, $page, $this->accountId);

        $this->assertCount(1, $this->lines());
    }

    public function test_a_file_over_the_limit_of_the_server_is_called_too_large(): void
    {
        global $langs;
        $http = $this->member();
        $form = $http->get(ImportPage::PATH);
        $this->assertTrue(str_contains($form, ImportPage::PATH . '?uploadform=1"'), 'Dolibarr then explains an upload that arrives without any field');

        $large = 'x' . str_repeat(' ', self::iniBytes('upload_max_filesize'));
        if (strlen($large) + 4096 < self::iniBytes('post_max_size')) {
            $page = ImportPage::uploadContent($http, $this->accountId, $large, 'statement.csv');
            $this->assertTrue(ImportPage::showsMessage($page, $langs->trans('BANKIMPORT_Reconcile_FileTooLarge', \BankImport::maxFileSizeLabel())));
        }
    }

    public function test_only_the_session_that_uploaded_the_file_confirms_or_cancels_it(): void
    {
        global $langs;
        $owner = $this->member();
        $page = $this->preview($owner);
        $other = $this->member();
        $form = $other->get(ImportPage::PATH);
        $fields = ['token' => HttpSession::token($form)] + ImportPage::commitFields($page, $this->accountId);

        $answer = $other->post(ImportPage::PATH, $fields);
        $this->assertTrue(ImportPage::showsMessage($answer, $langs->trans('BANKIMPORT_Preview_Expired')));
        $other->post(ImportPage::PATH, ['token' => HttpSession::token($answer), 'action' => 'cancel'] + $fields);
        $this->assertSame([], $this->lines());
        $this->assertCount(1, self::parked());

        ImportPage::commit($owner, $page, $this->accountId);
        $this->assertCount(1, $this->lines());
    }

    public function test_a_link_neither_confirms_nor_cancels(): void
    {
        $http = $this->member();
        $page = $this->preview($http);

        foreach (['commit', 'cancel'] as $action) {
            $http->get(ImportPage::PATH . '?' . http_build_query(['action' => $action] + ImportPage::commitFields($page, $this->accountId)));
        }

        $this->assertSame([], $this->lines());
        $this->assertCount(1, self::parked());
    }

    /** Also on an installation that switched the general check of the token off. */
    public function test_a_confirmation_needs_the_token(): void
    {
        global $db;
        require_once DOL_DOCUMENT_ROOT . '/core/lib/admin.lib.php';
        $http = $this->member();
        $page = $this->preview($http);
        dolibarr_set_const($db, 'MAIN_SECURITY_CSRF_WITH_TOKEN', '0', 'chaine', 0, '', 0);
        try {
            $http->post(ImportPage::PATH, array_diff_key(ImportPage::commitFields($page, $this->accountId), ['token' => 0]));
        } finally {
            dolibarr_del_const($db, 'MAIN_SECURITY_CSRF_WITH_TOKEN', 0);
        }

        $this->assertSame([], $this->lines());
    }

    /** The message of the parser quotes the file; the user gets the line instead. */
    public function test_an_unreadable_xml_names_the_line_and_quotes_nothing(): void
    {
        global $langs;
        $page = ImportPage::uploadContent($this->member(), $this->accountId, "<Document>\n<Geheim>\n</Document>", 'statement.xml');

        $reason = $langs->trans('BANKIMPORT_Reconcile_FileError_not_well_formed');
        $this->assertTrue(ImportPage::showsMessage($page, $langs->trans('BANKIMPORT_FileUnreadableLine', $reason, 3)));
        $this->assertFalse(str_contains($page, 'Geheim'));
    }

    public static function refusedDocuments(): array
    {
        $attributes = '';
        for ($i = 0; $i <= 1000; $i++) {
            $attributes .= ' a' . $i . '=""';
        }
        return [
            'document type'            => ['doctype_forbidden', '<?xml version="1.0"?><!DOCTYPE Document [<!ENTITY a "x">]><Document><BkToCstmrStmt/></Document>'],
            'encoding that hides them' => ['unsupported_encoding', '<?xml version="1.0" encoding="UTF-7"?>+ADwAIQ-DOCTYPE Document><Document><BkToCstmrStmt/></Document>'],
            'crowded element'          => ['too_many_attributes', '<Document' . $attributes . '><BkToCstmrStmt/></Document>'],
        ];
    }

    #[DataProvider('refusedDocuments')]
    public function test_the_import_refuses_the_documents_the_reconcile_mode_refuses(string $code, string $xml): void
    {
        global $db, $langs;
        $file = tempnam(sys_get_temp_dir(), 'bi-refused-') . '.xml';
        file_put_contents($file, $xml);
        try {
            $import = ImportRunner::importer($db, $this->accountId);
            $expected = [$langs->trans('BANKIMPORT_FileUnreadable', $langs->trans('BANKIMPORT_Reconcile_FileError_' . $code))];
            $this->assertSame($expected, $import->buildPreview($file)['errors']);
            $this->assertSame($expected, $import->processFile($file)['errors']);
        } finally {
            unlink($file);
        }
    }

    public static function tooLongValues(): array
    {
        $entry = ['amount' => '10.00', 'cd' => 'CRDT', 'bookingDate' => '2026-01-05'];
        $camt = static fn(array $statement, array ...$entries): string => (new CamtFixtureBuilder())
            ->statement($statement + ['opening' => '0.00', 'entries' => array_map(static fn(array $values): array => $values + $entry, $entries)])->toXml();
        return [
            'reference'          => [$camt([], ['ref' => str_repeat('Ä', 51)], ['ref' => 'R2']), '1', 1],
            'statement id'       => [$camt(['id' => str_repeat('S', 51)], ['ref' => 'R1'], ['ref' => 'R2']), '1, 2', 0],
            'reference of a row' => [CsvStatementBuilder::csv(['mandate' => str_repeat('M', 51)], ['purpose' => 'P2']), '2', 1],
            'name of a row'      => [CsvStatementBuilder::csv(['name' => str_repeat('N', 256)], ['purpose' => 'P2']), '2', 1],
            'bank of a row'      => [CsvStatementBuilder::csv(['bic' => str_repeat('B', 256)], ['purpose' => 'P2']), '2', 1],
        ];
    }

    /** The other entries of the file are imported, so what the message advises (enter it by hand) helps. */
    #[DataProvider('tooLongValues')]
    public function test_an_entry_the_bank_line_cannot_hold_is_named_and_not_written(string $content, string $places, int $others): void
    {
        global $db, $langs;
        $error = $langs->trans('BANKIMPORT_Recognized_too_long', substr_count($places, ',') + 1, $places);

        $preview = ImportRunner::previewContent($db, $this->accountId, $content);
        $this->assertSame([[], [$error], $others], [$preview['errors'], $preview['conflicts'], $preview['new']]);
        $result = ImportRunner::processContent($db, $this->accountId, $content);
        $this->assertSame([[$error], $others], [$result['errors'], $result['success']]);

        $this->assertCount($others, $this->lines());
    }

    /** What an earlier version wrote and the database cut is still the same entry. */
    public function test_an_entry_already_in_the_account_stays_imported_whatever_its_length(): void
    {
        global $db;
        $content = CsvStatementBuilder::csv(['mandate' => str_repeat('M', 50), 'name' => str_repeat('N', 255)]);
        $longer = CsvStatementBuilder::csv(['mandate' => str_repeat('M', 51), 'name' => str_repeat('N', 256)]);
        $this->assertSame(1, ImportRunner::processContent($db, $this->accountId, $content)['success']);
        $key = $this->keyOf($longer);
        $this->assertNotFalse($db->query('UPDATE ' . MAIN_DB_PREFIX . "bank SET import_key = '" . $key . "' WHERE rowid = " . $this->lines()[0]['id']));

        $preview = ImportRunner::previewContent($db, $this->accountId, $longer);
        $result = ImportRunner::processContent($db, $this->accountId, $longer);

        $this->assertSame([[], [], 1], [$preview['errors'], $preview['conflicts'], $preview['duplicate']]);
        $this->assertSame([[], 1], [$result['errors'], $result['skipped']]);
    }

    /** Dolibarr trims the name and the bank before it stores them. */
    public function test_spaces_around_a_name_do_not_count(): void
    {
        global $db;
        $content = CsvStatementBuilder::csv(['name' => 'Fikcja' . str_repeat(' ', 300), 'bic' => str_repeat(' ', 300)]);

        $this->assertSame([], ImportRunner::processContent($db, $this->accountId, $content)['errors']);
        $this->assertSame('Fikcja', $this->lines()[0]['owner']);
    }

    /** Texts put into other texts are encoded once, not once per level. */
    public function test_a_message_shows_umlauts(): void
    {
        global $db, $langs;
        $entry = ['amount' => '80.00', 'cd' => 'DBIT', 'ref' => 'REF-7', 'bookingDate' => '2026-01-05'];
        $xml = (new CamtFixtureBuilder())->statement(['opening' => '0.00', 'entries' => [$entry, ['cd' => 'CRDT'] + $entry]])->toXml();
        $language = $langs;
        $langs = new \Translate('', $GLOBALS['conf']);
        $langs->setDefaultLang('de_DE');
        try {
            [$conflict] = ImportRunner::previewContent($db, $this->accountId, $xml)['conflicts'];
            $shown = html_entity_decode(dol_escape_htmltag($conflict), ENT_QUOTES, 'UTF-8');
            $this->assertTrue(str_contains($shown, 'eine frühere Buchung'), $shown);
        } finally {
            $langs = $language;
        }
    }

    public function test_a_value_of_the_full_length_is_stored(): void
    {
        global $db;
        $reference = str_repeat('Ä', 50);
        $xml = (new CamtFixtureBuilder())->statement(['id' => str_repeat('S', 50), 'opening' => '0.00', 'entries' => [
            ['amount' => '10.00', 'cd' => 'CRDT', 'bookingDate' => '2026-01-05', 'ref' => $reference],
        ]])->toXml();

        $this->assertSame([], ImportRunner::processContent($db, $this->accountId, $xml)['errors']);

        $this->assertSame([$reference, str_repeat('S', 50)], [$this->lines()[0]['num_chq'], $this->lines()[0]['num_releve']]);
    }

    private static function iniBytes(string $setting): int
    {
        return ini_parse_quantity((string) ini_get($setting));
    }

    private function member(): HttpSession
    {
        global $db, $user;
        return HarnessFixtures::memberSession($db, $user, [PageAccess::IMPORT]);
    }

    private function preview(HttpSession $http): string
    {
        return ImportPage::uploadContent($http, $this->accountId, CsvStatementBuilder::csv(['purpose' => 'P1']), 'statement.csv');
    }

    private function lines(): array
    {
        global $db;
        return ImportedLines::ofAccount($db, $this->accountId);
    }

    /** Import key of the only row of the file. */
    private function keyOf(string $csv): string
    {
        global $db;
        $data = str_getcsv(explode("\n", $csv)[1], ';', '"', '');
        $plan = (new \ReflectionMethod(\BankImport::class, 'planCsvRowData'))->invoke(ImportRunner::importer($db, $this->accountId), $data)['plan'];
        return $plan['lines'][0]['import_key'];
    }

    /** @return list<string> */
    private static function parked(): array
    {
        return array_values(array_filter(glob(DOL_DATA_ROOT . '/bankimport/temp/*') ?: [], 'is_file'));
    }
}
