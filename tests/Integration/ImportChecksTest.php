<?php

namespace BankImport\Tests\Integration;

use BankImport\Reconcile\AccountModePolicy;
use BankImport\Tests\Support\CamtFixtureBuilder;
use BankImport\Tests\Support\CsvStatementBuilder;
use BankImport\Tests\Support\Integration\AccountModeFixture;
use BankImport\Tests\Support\Integration\HarnessFixtures;
use BankImport\Tests\Support\Integration\ImportedLines;
use BankImport\Tests\Support\Integration\ImportRunner;
use PHPUnit\Framework\TestCase;

/**
 * What the import says about the chosen account and the statement as a whole (docs/specs/poprawki-importu.md §7).
 */
final class ImportChecksTest extends TestCase
{
    private const STATEMENT = ['id' => 'S-1', 'seq' => '1', 'opening' => 0];

    private int $accountId;

    protected function setUp(): void
    {
        global $db, $user, $langs;
        $langs->load('bankimport@bankimport');
        $this->accountId = HarnessFixtures::createBankAccount($db, $user);
        AccountModeFixture::set($db, $this->accountId, AccountModePolicy::MODE_IMPORT);
    }

    public function test_a_statement_of_another_account_or_currency_is_a_warning_in_the_preview(): void
    {
        $this->updateAccount("iban_prefix = '" . CamtFixtureBuilder::IBAN . "'");
        $currency = $this->currency();
        $other = $currency === 'EUR' ? 'CHF' : 'EUR';
        $camt = fn(string $iban, string $ccy): string => self::camt([self::entry('A', '1.00'), self::entry('B', '2.00')], ['iban' => $iban, 'currency' => $ccy]);
        $csv = static fn(string $iban, string $ccy): string => CsvStatementBuilder::csv(['account' => $iban, 'currency' => $ccy], ['account' => $iban, 'currency' => $ccy, 'amount' => '-1,00']);
        foreach ([$camt, $csv] as $file) {
            $cases = [[CamtFixtureBuilder::IBAN, $currency, []], [CamtFixtureBuilder::OTHER_IBAN, $currency, [self::text('Recognized_other_account', 2)]],
                [CamtFixtureBuilder::IBAN, $other, [self::text('Recognized_other_currency', 2)]]];
            foreach ($cases as [$iban, $ccy, $notices]) {
                $preview = ImportRunner::previewContent($GLOBALS['db'], $this->accountId, $file($iban, $ccy));
                $this->assertSame([$notices, [], 2], [$preview['notices'], $preview['errors'], $preview['new']]);
            }
        }
    }

    /** Overlapping exports: an entry that came with another statement is not missing in this one. */
    public function test_an_entry_imported_with_another_statement_is_not_missing(): void
    {
        global $db;
        $shared = [self::entry('A', '10.00'), self::entry('B', '5.00', ['charges' => '<TtlChrgsAndTaxAmt Ccy="CHF">1.00</TtlChrgsAndTaxAmt>']), ['amount' => '3.00']];
        foreach ([false, true] as $splitFees) {
            $this->setUp();
            ImportRunner::processContent($db, $this->accountId, self::camt($shared, ['id' => 'S-1']), $splitFees);
            $result = ImportRunner::processContent($db, $this->accountId, self::camt([...$shared, self::entry('C', '4.00')], ['id' => 'S-2']), $splitFees);
            $this->assertSame([1, 3], [$result['success'], $result['skipped']]);
            $this->assertSame(['ok'], array_values(array_unique(array_column($result['verification'], 'status'))));
            // Again, after a reconciliation in Dolibarr gave the lines a number of its own.
            $this->assertNotFalse($db->query('UPDATE ' . MAIN_DB_PREFIX . "bank SET num_releve = '202601', rappro = 1 WHERE fk_account = " . $this->accountId));
            $result = ImportRunner::processContent($db, $this->accountId, self::camt($shared, ['id' => 'S-1']), $splitFees);
            $this->assertSame(['ok'], array_values(array_unique(array_column($result['verification'], 'status'))));
        }
    }

    /** The lines of a conflict are no proof: that entry is missing. */
    public function test_an_entry_that_was_not_imported_stays_missing(): void
    {
        global $db;
        ImportRunner::processContent($db, $this->accountId, self::camt([self::entry('A', '10.00')], ['id' => 'S-1']));
        $result = ImportRunner::processContent($db, $this->accountId, self::camt([self::entry('A', '10.00', ['cd' => 'DBIT']), self::entry('B', '1.00')], ['id' => 'S-2']));
        $missing = array_filter($result['verification'], static fn(array $c): bool => $c['check'] === 'per_entry' && $c['status'] === 'mismatch');
        $this->assertSame(['A'], array_column($missing, 'ref'));
        // Also when it is the only entry, so that no line of the statement is in the account.
        $result = ImportRunner::processContent($db, $this->accountId, self::camt([self::entry('A', '10.00', ['cd' => 'DBIT'])], ['id' => 'S-3']));
        $this->assertContains('mismatch', array_column($result['verification'], 'status'));
    }

    public function test_a_statement_that_cannot_be_checked_for_continuity_is_named(): void
    {
        global $db;
        foreach ([[['seq' => '1'], 0], [['seq' => null], 1], [['seq' => '2', 'omit' => ['OPBD']], 1]] as [$more, $count]) {
            $this->setUp();
            $notices = ImportRunner::processContent($db, $this->accountId, self::camt([self::entry('A', '1.00')], $more))['notices'];
            $this->assertSame($count === 0 ? [] : [self::text('Recognized_no_continuity', $count)], $notices);
        }
    }

    public function test_nothing_is_imported_into_a_closed_account(): void
    {
        global $db;
        $this->updateAccount('clos = 1');
        $result = ImportRunner::processContent($db, $this->accountId, self::camt([self::entry('A', '1.00')], []));
        $this->assertSame([0, [self::text('ImportRefused_closed')]], [$result['success'], $result['errors']]);
        $this->assertSame([], ImportedLines::ofAccount($db, $this->accountId));
        $this->updateAccount('clos = 0');
        $this->assertSame(1, ImportRunner::processContent($db, $this->accountId, self::camt([self::entry('A', '1.00')], []))['success']);
    }

    private static function entry(string $ref, string $amount, array $more = []): array
    {
        return $more + ['ref' => $ref, 'amount' => $amount];
    }

    private static function camt(array $entries, array $more): string
    {
        return (new CamtFixtureBuilder())->statement(['entries' => $entries] + $more + self::STATEMENT)->toXml();
    }

    private function updateAccount(string $set): void
    {
        global $db;
        $this->assertNotFalse($db->query('UPDATE ' . MAIN_DB_PREFIX . 'bank_account SET ' . $set . ' WHERE rowid = ' . $this->accountId));
    }

    private function currency(): string
    {
        global $db;
        return (string) $db->fetch_object($db->query('SELECT currency_code FROM ' . MAIN_DB_PREFIX . 'bank_account WHERE rowid = ' . $this->accountId))->currency_code;
    }

    private static function text(string $key, ...$values): string
    {
        global $langs;
        return $langs->trans('BANKIMPORT_' . $key, ...$values);
    }
}
