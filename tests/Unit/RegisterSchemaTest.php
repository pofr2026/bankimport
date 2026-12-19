<?php

namespace BankImport\Tests\Unit;

use BankImport\DecisionRegister;
use BankImport\EbicsInbox;
use BankImport\ReconcileScreen;
use BankImport\Reconcile\PackageCheck;
use BankImport\EvidenceRegistry;
use BankImport\Reconcile\DecisionHistory;
use BankImport\Reconcile\EntryIdentity;
use BankImport\Reconcile\RecordedDecision;
use BankImport\Reconcile\CanonicalDocument;
use BankImport\Reconcile\StatementRegister;
use PHPUnit\Framework\TestCase;

/**
 * 2C (docs/specs/tryb-uzgadniaj.md §25.4, §29; W-4, W-5, UZG-60, UZG-63): tabele dowodów, źródeł
 * i nagłówków wyciągów trybu `reconcile`. Kolumny i klucze, długości pól równe granicom planu,
 * a w żadnej tabeli kolumna na numer rachunku z pliku albo na identyfikator komunikatu.
 */
final class RegisterSchemaTest extends TestCase
{
    private const SQL_DIR = __DIR__ . '/../../sql/';

    /** Nazwy kolumn, których w tabelach rejestru być nie może (UZG-63). */
    private const FORBIDDEN_COLUMNS = '/^\s*(\w*iban\w*|\w*account_number\w*|msg_id|message_id|\w*other_id\w*|storage_path)\s/mi';

    public function test_evidence_table_holds_the_file_facts_with_one_row_per_hash(): void
    {
        $sql = $this->sqlOf(EvidenceRegistry::EVIDENCE_TABLE);
        foreach (['rowid', 'entity', 'sha256', 'filesize', 'message_type', 'message_version', 'channel', 'fk_user_creat', 'date_creation'] as $column) {
            $this->assertColumn($sql, $column);
        }
        $this->assertMatchesRegularExpression('/^\s*sha256\s+char\(64\)\s+NOT NULL/m', $sql);
        $this->assertTextHolds($sql, 'message_type', max(array_map('strlen', [CanonicalDocument::TYPE_STATEMENT, CanonicalDocument::TYPE_NOTIFICATION])));
        $this->assertTextHolds($sql, 'channel', max(array_map('strlen', EvidenceRegistry::CHANNELS)));
        $this->assertMatchesRegularExpression('/ADD UNIQUE INDEX \w+\s*\(\s*entity\s*,\s*sha256\s*\)/', $this->keysOf(EvidenceRegistry::EVIDENCE_TABLE));
    }

    public function test_source_table_records_which_statement_of_which_file_was_registered_for_an_account(): void
    {
        $sql = $this->sqlOf(EvidenceRegistry::SOURCE_TABLE);
        foreach (['rowid', 'entity', 'fk_account', 'fk_evidence', 'statement_index', 'fingerprint', 'fk_user_creat', 'date_creation'] as $column) {
            $this->assertColumn($sql, $column);
        }
        $this->assertMatchesRegularExpression('/ADD UNIQUE INDEX \w+\s*\(\s*fk_account\s*,\s*fk_evidence\s*,\s*statement_index\s*\)/', $this->keysOf(EvidenceRegistry::SOURCE_TABLE));
    }

    public function test_header_table_has_one_row_per_fingerprint_and_fits_the_plan(): void
    {
        $sql = $this->sqlOf(EvidenceRegistry::HEADER_TABLE);
        $this->assertColumn($sql, 'rowid');
        $this->assertColumn($sql, 'entity');
        $this->assertColumn($sql, 'fk_account');
        // Każda wartość nagłówka z planu ma kolumnę o tej samej nazwie.
        foreach (StatementRegister::HEADER_COLUMNS as $column) {
            $this->assertColumn($sql, $column);
        }
        foreach (StatementRegister::FIELD_LIMITS as $column => $limit) {
            $this->assertTextFits($sql, $column, $limit);
        }
        foreach (['opening_balance', 'closing_balance'] as $column) {
            $this->assertMatchesRegularExpression('/^\s*' . $column . '\s+bigint\b/m', $sql, 'minor units, not double (W-4)');
        }
        $keys = $this->keysOf(EvidenceRegistry::HEADER_TABLE);
        $this->assertMatchesRegularExpression('/ADD UNIQUE INDEX \w+\s*\(\s*fk_account\s*,\s*fingerprint\s*\)/', $keys);
        $this->assertMatchesRegularExpression('/ADD INDEX \w+\s*\(\s*fk_account\s*,\s*period_key\s*\)/', $keys);
    }

    public function test_no_register_table_has_a_column_for_the_account_number_or_message_id(): void
    {
        foreach ([EvidenceRegistry::EVIDENCE_TABLE, EvidenceRegistry::SOURCE_TABLE, EvidenceRegistry::HEADER_TABLE] as $table) {
            $this->assertDoesNotMatchRegularExpression(self::FORBIDDEN_COLUMNS, $this->sqlOf($table), $table);
        }
    }

    public function test_descriptor_creates_the_archive_directory_without_loading_the_register(): void
    {
        // The descriptor names the directory literally: it is loaded on every Modules page and must
        // not pull in the reconcile classes (gate 2, G2C-6).
        $descriptor = (string) file_get_contents(__DIR__ . '/../../core/modules/modBankImport.class.php');
        $this->assertStringContainsString("\$this->dirs = array('/bankimport/" . EvidenceRegistry::ARCHIVE_DIR . "')", $descriptor);
        $this->assertStringNotContainsString('EvidenceRegistry', $descriptor);
    }

    /** 2D (§30.1): historia decyzji tylko dopisywana, bez klucza unikalnego na celu wiersza kończącego. */
    public function test_decision_table_holds_the_append_only_history(): void
    {
        $sql = $this->sqlOf(DecisionRegister::DECISION_TABLE);
        foreach (['rowid', 'entity', 'fk_account', 'decision_type', 'fk_decision_revoked', 'reason', 'note', 'fk_user', 'date_decision'] as $column) {
            $this->assertColumn($sql, $column);
        }
        $this->assertTextHolds($sql, 'decision_type', max(array_map('strlen', DecisionHistory::TYPES)));
        $this->assertTextHolds($sql, 'reason', max(array_map('strlen', DecisionHistory::REASONS)));
        $this->assertTextFits($sql, 'note', DecisionRegister::NOTE_MAX_LENGTH);
        $keys = $this->keysOf(DecisionRegister::DECISION_TABLE);
        $this->assertMatchesRegularExpression('/ADD INDEX \w+\s*\(\s*fk_account\s*\)/', $keys);
        $this->assertMatchesRegularExpression('/ADD INDEX \w+\s*\(\s*fk_decision_revoked\s*\)/', $keys);
        $this->assertStringNotContainsString('UNIQUE', $keys, 'a revocation and an invalidation of one decision may both be written');
    }

    /** 2D (§30.1, W-5 B): strona banku jako tożsamość z wersją przepisu, współrzędne i migawka. */
    public function test_decision_bank_table_holds_identity_coordinates_and_snapshot(): void
    {
        $sql = $this->sqlOf(DecisionRegister::BANK_TABLE);
        foreach (['rowid', 'fk_decision', 'identity', 'identity_recipe', 'level', 'fk_evidence', 'statement_index', 'entry_index',
            'detail_index', 'amount_minor', 'currency', 'booking_date', 'detail_hash'] as $column) {
            $this->assertColumn($sql, $column);
        }
        $this->assertMatchesRegularExpression('/^\s*identity\s+char\(64\)\s+NOT NULL/m', $sql);
        $this->assertMatchesRegularExpression('/^\s*detail_hash\s+char\(64\)/m', $sql);
        $this->assertTextHolds($sql, 'identity_recipe', strlen(EntryIdentity::RECIPE));
        $this->assertTextHolds($sql, 'level', max(strlen(RecordedDecision::LEVEL_ENTRY), strlen(RecordedDecision::LEVEL_DETAIL)));
        $this->assertMatchesRegularExpression('/^\s*amount_minor\s+bigint\b/m', $sql, 'minor units');
        $this->assertMatchesRegularExpression('/ADD UNIQUE INDEX \w+\s*\(\s*fk_decision\s*,\s*identity\s*\)/', $this->keysOf(DecisionRegister::BANK_TABLE));
    }

    public function test_decision_line_table_holds_the_line_snapshot_found_by_line(): void
    {
        $sql = $this->sqlOf(DecisionRegister::LINE_TABLE);
        foreach (['rowid', 'fk_decision', 'fk_bank', 'amount_minor_snapshot', 'dateo_snapshot'] as $column) {
            $this->assertColumn($sql, $column);
        }
        $this->assertMatchesRegularExpression('/^\s*amount_minor_snapshot\s+bigint\b/m', $sql);
        $keys = $this->keysOf(DecisionRegister::LINE_TABLE);
        $this->assertMatchesRegularExpression('/ADD UNIQUE INDEX \w+\s*\(\s*fk_decision\s*,\s*fk_bank\s*\)/', $keys);
        $this->assertMatchesRegularExpression('/ADD INDEX \w+\s*\(\s*fk_bank\s*\)/', $keys);
    }

    public function test_no_decision_table_has_a_column_for_the_account_number_or_a_foreign_key(): void
    {
        foreach (DecisionRegister::TABLES as $table) {
            $this->assertDoesNotMatchRegularExpression(self::FORBIDDEN_COLUMNS, $this->sqlOf($table), $table);
            $statements = preg_replace('/--.*$/m', '', $this->sqlOf($table) . $this->keysOf($table));
            $this->assertDoesNotMatchRegularExpression('/FOREIGN\s+KEY|REFERENCES/i', $statements, $table);
        }
    }

    /** D6-3 (odbior-ebics.md §21.1, D63-14): paczka EBICS ze stanem modułu, jeden wiersz na kontener i podmiot. */
    public function test_d63_14_package_table_holds_the_module_state_of_one_container(): void
    {
        $sql = $this->sqlOf(EbicsInbox::PACKAGE_TABLE);
        foreach (['rowid', 'entity', 'sha256', 'filesize', 'state', 'reason', 'reason_entry', 'date_claim', 'date_creation', 'fk_user_creat',
            'date_processed', 'fk_user_processed'] as $column) {
            $this->assertColumn($sql, $column);
        }
        $this->assertMatchesRegularExpression('/^\s*sha256\s+char\(64\)\s+NOT NULL/m', $sql);
        $this->assertTextHolds($sql, 'state', max(array_map('strlen', EbicsInbox::STATES)));
        $this->assertTextHolds($sql, 'reason', max(array_map('strlen', EbicsInbox::reasons())));
        $this->assertMatchesRegularExpression('/ADD UNIQUE INDEX \w+\s*\(\s*entity\s*,\s*sha256\s*\)/', $this->keysOf(EbicsInbox::PACKAGE_TABLE));
    }

    /** D6-3 (§21.1): pozycje kontenera z dowodem pliku (N:M), bez nazwy pliku z kontenera i bez rachunku. */
    public function test_d63_14_entry_table_links_files_to_their_container(): void
    {
        $sql = $this->sqlOf(EbicsInbox::ENTRY_TABLE);
        foreach (['rowid', 'fk_package', 'entry_index', 'sha256', 'filesize', 'statement_count', 'outcome', 'manual_import', 'fk_evidence'] as $column) {
            $this->assertColumn($sql, $column);
        }
        $this->assertTextHolds($sql, 'outcome', max(array_map('strlen', EbicsInbox::reasons())));
        $keys = $this->keysOf(EbicsInbox::ENTRY_TABLE);
        $this->assertMatchesRegularExpression('/ADD UNIQUE INDEX \w+\s*\(\s*fk_package\s*,\s*entry_index\s*\)/', $keys);
        $this->assertMatchesRegularExpression('/ADD INDEX \w+\s*\(\s*fk_evidence\s*\)/', $keys);
        $this->assertMatchesRegularExpression('/ADD INDEX \w+\s*\(\s*sha256\s*\)/', $keys);
        $this->assertContains(PackageCheck::OUTCOME_OK, EbicsInbox::reasons());
    }

    /** UZG-63, §8.6: bez numeru rachunku, nazw plików od banku, identyfikatorów EBICS, ścieżek i rachunku w pozycji. */
    public function test_d63_14_package_tables_have_no_column_for_bank_given_data(): void
    {
        foreach (EbicsInbox::TABLES as $table) {
            $sql = $this->sqlOf($table);
            $this->assertDoesNotMatchRegularExpression(self::FORBIDDEN_COLUMNS, $sql, $table);
            $this->assertDoesNotMatchRegularExpression('/^\s*(\w*name\w*|\w*path\w*|\w*host\w*|\w*partner\w*|transaction\w*|fk_account|message\w*)\s/mi', $sql, $table);
        }
    }

    /** D63-14 (§11): uprawnienie `ebics_fetch` = numer modułu + 2, domyślnie nienadane, nazwa literalnie. */
    public function test_d63_14_descriptor_defines_the_fetch_right(): void
    {
        $descriptor = (string) file_get_contents(__DIR__ . '/../../core/modules/modBankImport.class.php');
        $this->assertSame(2, EbicsInbox::RIGHT_OFFSET);
        $this->assertMatchesRegularExpression(
            '/rights\[\$r\]\[0\] = \$this->numero \+ ' . EbicsInbox::RIGHT_OFFSET . ';\s*\n.*\n\s*\$this->rights\[\$r\]\[3\] = 0;\s*\n\s*\$this->rights\[\$r\]\[4\] = \'' . EbicsInbox::RIGHT . '\';/',
            $descriptor
        );
        $this->assertStringNotContainsString('EbicsInbox', preg_replace('/\/\/.*$/m', '', $descriptor));
        $this->assertNotSame(ReconcileScreen::RIGHT_OFFSET, EbicsInbox::RIGHT_OFFSET);
    }

    public function test_harness_lists_the_register_tables_among_the_module_tables(): void
    {
        foreach (array_merge([EvidenceRegistry::EVIDENCE_TABLE, EvidenceRegistry::SOURCE_TABLE, EvidenceRegistry::HEADER_TABLE], DecisionRegister::TABLES, EbicsInbox::TABLES) as $table) {
            $this->assertContains($table, \BankImport\Tests\Support\Integration\HarnessFixtures::MODULE_TABLES);
        }
    }

    private function sqlOf(string $table): string
    {
        $file = self::SQL_DIR . 'llx_' . $table . '.sql';
        $this->assertFileExists($file);
        $sql = (string) file_get_contents($file);
        $this->assertStringContainsString('CREATE TABLE llx_' . $table . '(', $sql);
        return $sql;
    }

    private function keysOf(string $table): string
    {
        $file = self::SQL_DIR . 'llx_' . $table . '.key.sql';
        $this->assertFileExists($file);
        return (string) file_get_contents($file);
    }

    private function assertColumn(string $sql, string $column): void
    {
        $this->assertMatchesRegularExpression('/^\s*' . $column . '\s+\w+/m', $sql, $column);
    }

    /** The varchar of $column holds at least $length characters. */
    private function assertTextHolds(string $sql, string $column, int $length): void
    {
        $this->assertMatchesRegularExpression('/^\s*' . $column . '\s+varchar\((\d+)\)/m', $sql, $column);
        preg_match('/^\s*' . $column . '\s+varchar\((\d+)\)/m', $sql, $m);
        $this->assertGreaterThanOrEqual($length, (int) $m[1], $column);
    }

    /** The varchar of $column holds exactly $length characters (the plan refuses longer texts). */
    private function assertTextFits(string $sql, string $column, int $length): void
    {
        $this->assertMatchesRegularExpression('/^\s*' . $column . '\s+varchar\(' . $length . '\)/m', $sql, $column . ' varchar(' . $length . ')');
    }
}
