<?php

namespace BankImport\Tests\Unit;

use BankImport\AccountModeStore;
use BankImport\Reconcile\AccountModePolicy;
use PHPUnit\Framework\TestCase;

/**
 * 2A-1 (docs/specs/tryb-uzgadniaj.md §25.4, §27; K1 §1.5, §2.2): the mode table and its three public
 * columns are part of the contract with other modules, so the SQL file names them, carries the K1
 * warning, and its `mode` column holds every value of AccountModePolicy. The history table
 * records who changed which mode when (§4.1).
 */
final class AccountModeSchemaTest extends TestCase
{
    private const SQL_DIR = __DIR__ . '/../../sql/';

    public function test_mode_table_has_the_public_k1_columns_and_warning(): void
    {
        $sql = $this->sqlOf(AccountModeStore::TABLE);
        $this->assertStringContainsString('K1', $sql, 'K1 warning in the table file');
        foreach (['fk_account', 'entity', 'mode'] as $column) {
            $this->assertMatchesRegularExpression('/^\s*' . $column . '\s+\w+/m', $sql, $column);
        }
        $this->assertMatchesRegularExpression('/PRIMARY KEY\s*\(\s*fk_account\s*\)/', $sql);
        $this->assertModeColumnsFit($sql, ['mode']);
    }

    public function test_history_table_records_each_change(): void
    {
        $sql = $this->sqlOf(AccountModeStore::LOG_TABLE);
        foreach (['rowid', 'fk_account', 'entity', 'mode_from', 'mode_to', 'fk_user', 'date_change'] as $column) {
            $this->assertMatchesRegularExpression('/^\s*' . $column . '\s+\w+/m', $sql, $column);
        }
        $this->assertModeColumnsFit($sql, ['mode_from', 'mode_to']);
        $keys = (string) file_get_contents(self::SQL_DIR . 'llx_' . AccountModeStore::LOG_TABLE . '.key.sql');
        $this->assertMatchesRegularExpression('/ADD INDEX \w+\s*\(\s*fk_account\s*\)/', $keys);
    }

    private function sqlOf(string $table): string
    {
        $file = self::SQL_DIR . 'llx_' . $table . '.sql';
        $this->assertFileExists($file);
        $sql = (string) file_get_contents($file);
        $this->assertStringContainsString('CREATE TABLE llx_' . $table . '(', $sql);
        return $sql;
    }

    /** Every MODE_* value fits the varchar of each mode column. */
    private function assertModeColumnsFit(string $sql, array $columns): void
    {
        $longest = max(array_map('strlen', AccountModePolicy::modes()));
        foreach ($columns as $column) {
            $this->assertMatchesRegularExpression('/^\s*' . $column . '\s+varchar\((\d+)\)\s+NOT NULL/m', $sql, $column);
            preg_match('/^\s*' . $column . '\s+varchar\((\d+)\)/m', $sql, $m);
            $this->assertGreaterThanOrEqual($longest, (int) $m[1], $column);
        }
    }
}
