<?php

namespace BankImport\Tests\Integration;

use BankImport\Tests\Support\Integration\AccountModeFixture;
use BankImport\Tests\Support\Integration\FinancialSnapshot;
use BankImport\Tests\Support\Integration\HarnessFixtures;
use BankImport\Tests\Support\Integration\ImportRunner;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use PHPUnit\Framework\TestCase;

/**
 * D4-6 (docs/specs/tryb-uzgadniaj.md §23): a broken file on an account that must not be written
 * leaves the financial tables untouched and reports an error. Green today (the parser rejects the
 * file before any write); kept as a guard so the reconcile-mode block cannot regress the error path.
 */
final class ErrorPathWritesNothingTest extends TestCase
{
    #[DataProviderExternal(AccountModeFixture::class, 'blockedModes')]
    public function test_broken_file_writes_nothing_financial_and_reports_an_error(string $mode): void
    {
        global $db, $user;
        $accountId = HarnessFixtures::createBankAccount($db, $user);
        AccountModeFixture::set($db, $accountId, $mode);
        $before = FinancialSnapshot::capture($db);

        $result = ImportRunner::processFixture($db, $accountId, HarnessFixtures::BROKEN_FILE);

        $this->assertSame([], $before->diff(FinancialSnapshot::capture($db)));
        $this->assertSame(0, $result['success']);
        $this->assertNotEmpty($result['errors']);
    }
}
