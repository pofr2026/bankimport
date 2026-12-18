<?php

namespace BankImport\Tests\Integration;

use BankImport\Tests\Support\Integration\AccountModeFixture;
use BankImport\Tests\Support\Integration\FinancialSnapshot;
use BankImport\Tests\Support\Integration\HarnessFixtures;
use BankImport\Tests\Support\Integration\ImportRunner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\DataProviderExternal;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * D4 (melody-meads-ops pakiety/D4.md; ADR-0003 consequences, P0): on an account that is not in
 * import mode the legacy write path is unreachable — no payment, bank line, link or ledger entry
 * changes, whatever the channel (camt.053, CSV) and on retry
 * (docs/specs/tryb-uzgadniaj.md §3, §4.2, §15 R2-B1/R2-B4 (a)(b), §23).
 *
 * Group "pending-d3-part2": prepared Red. The block itself (§4.2) and the store behind
 * AccountModeFixture belong to D3 part 2, which waits for N1; until then these tests fail because
 * the import writes. They are excluded from the default integration run and must turn green,
 * unchanged, when D3 part 2 lands.
 */
#[Group('pending-d3-part2')]
final class ReconcileModeNoFinancialWritesTest extends TestCase
{
    public static function blockedModesAndChannels(): array
    {
        $cases = [];
        foreach (array_keys(AccountModeFixture::blockedModes()) as $mode) {
            foreach (['camt.053' => HarnessFixtures::CAMT053_FILE, 'csv' => HarnessFixtures::CSV_FILE] as $channel => $file) {
                $cases[$mode . ' / ' . $channel] = [$mode, $file];
            }
        }
        return $cases;
    }

    #[DataProvider('blockedModesAndChannels')]
    public function test_import_and_its_retry_write_nothing_financial(string $mode, string $fixture): void
    {
        global $db, $user;
        $accountId = HarnessFixtures::createBankAccount($db, $user);
        AccountModeFixture::set($db, $accountId, $mode);
        $before = FinancialSnapshot::capture($db);

        foreach (['first run', 'retry'] as $attempt) {
            $result = ImportRunner::processFixture($db, $accountId, $fixture);

            $this->assertSame([], $before->diff(FinancialSnapshot::capture($db)), $attempt);
            $this->assertSame(0, $result['success'], $attempt);
            $this->assertNotEmpty($result['errors'], $attempt . ': the refusal must be reported, not silent');
        }
    }

    /**
     * writePlan() is the only caller of Account::addline (pinned by WritePathChokePointTest), so the
     * block there is the real guarantee; processFile() and import.php only shorten the way (§4.2).
     */
    #[DataProviderExternal(AccountModeFixture::class, 'blockedModes')]
    public function test_write_plan_itself_refuses_and_writes_nothing(string $mode): void
    {
        global $db, $user;
        $accountId = HarnessFixtures::createBankAccount($db, $user);
        AccountModeFixture::set($db, $accountId, $mode);
        $before = FinancialSnapshot::capture($db);

        $result = ImportRunner::writeFirstCamtEntry($db, $accountId, HarnessFixtures::CAMT053_FILE);

        $this->assertSame([], $before->diff(FinancialSnapshot::capture($db)));
        $this->assertIsString($result, 'writePlan() must refuse with a message');
        $this->assertNotSame('skipped', $result, 'a refusal is not a duplicate');
        $this->assertSame(0, (int) $db->transaction_opened, 'no transaction left open');
    }
}
