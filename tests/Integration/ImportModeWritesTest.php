<?php

namespace BankImport\Tests\Integration;

use BankImport\Reconcile\AccountModePolicy;
use BankImport\Tests\Support\Integration\AccountModeFixture;
use BankImport\Tests\Support\Integration\FinancialSnapshot;
use BankImport\Tests\Support\Integration\HarnessFixtures;
use BankImport\Tests\Support\Integration\HttpSession;
use BankImport\Tests\Support\Integration\ImportPage;
use BankImport\Tests\Support\Integration\ImportRunner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Positive control for D4: in import mode the legacy import still writes, and only once. If the
 * reconcile-mode tests pass, this suite proves they did not pass because the import is broken.
 */
final class ImportModeWritesTest extends TestCase
{
    /** Entries in note-iban/camt053_note.xml and data rows in note-iban/statement.csv. */
    private const CAMT_ENTRIES = 5;
    private const CSV_ROWS = 4;

    public static function fixtures(): array
    {
        return [
            'camt.053' => [HarnessFixtures::CAMT053_FILE, self::CAMT_ENTRIES],
            'csv'      => [HarnessFixtures::CSV_FILE, self::CSV_ROWS],
        ];
    }

    #[DataProvider('fixtures')]
    public function test_import_mode_writes_each_entry_once(string $fixture, int $expected): void
    {
        global $db, $user;
        $accountId = HarnessFixtures::createBankAccount($db, $user);
        AccountModeFixture::set($db, $accountId, AccountModePolicy::MODE_IMPORT);
        $before = FinancialSnapshot::capture($db);

        $first = ImportRunner::processFixture($db, $accountId, $fixture);
        $this->assertSame([], $first['errors']);
        $this->assertSame($expected, $first['success']);
        $afterFirst = FinancialSnapshot::capture($db);
        $this->assertSame(
            (int) $before->toArray()['bank']['n'] + $expected,
            (int) $afterFirst->toArray()['bank']['n']
        );

        $second = ImportRunner::processFixture($db, $accountId, $fixture);
        $this->assertSame(0, $second['success']);
        $this->assertSame($expected, $second['skipped']);
        $this->assertSame([], $afterFirst->diff(FinancialSnapshot::capture($db)));
    }

    /** The HTTP path the forged-commit tests rely on really writes when the account allows it. */
    public function test_import_page_preview_and_commit_write_on_an_import_account(): void
    {
        global $db, $user;
        $accountId = HarnessFixtures::createBankAccount($db, $user);
        AccountModeFixture::set($db, $accountId, AccountModePolicy::MODE_IMPORT);
        $http = HttpSession::loginAsHarnessAdmin();

        $preview = ImportPage::upload($http, $accountId);
        $this->assertTrue(HttpSession::hasHiddenField($preview, 'tokenfile'), 'preview parked for commit');
        $before = FinancialSnapshot::capture($db);

        ImportPage::commit($http, $preview, $accountId);

        $this->assertSame(
            (int) $before->toArray()['bank']['n'] + self::CAMT_ENTRIES,
            (int) FinancialSnapshot::capture($db)->toArray()['bank']['n']
        );
    }
}
