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

    /** Dolibarr stores no number for the placeholder "0", and the fee line split off is no entry of its own. */
    public function test_entries_with_a_placeholder_reference_are_checked_like_entries_without_one(): void
    {
        global $db;
        $fee = ['charges' => '<TtlChrgsAndTaxAmt Ccy="CHF">1.00</TtlChrgsAndTaxAmt>', 'cd' => 'DBIT'];
        $entries = [self::entry('0', '10.00', $fee), self::entry('0', '20.00', $fee), self::entry('0', '5.00', ['cd' => 'CRDT']), self::entry('A', '7.00', $fee), ['amount' => '3.00']];
        foreach ([false, true] as $splitFees) {
            $this->setUp();
            $import = fn(array $entries, string $id, bool $split): array => ImportRunner::processContent($db, $this->accountId, self::camt($entries, ['id' => $id]), $split);
            $fresh = $import($entries, 'S-1', $splitFees);
            $this->assertSame([5, $splitFees ? 8 : 5], [$fresh['success'], count(ImportedLines::ofAccount($db, $this->accountId))]);
            $this->assertSame([], self::mismatches($fresh));
            $this->assertSame([], self::mismatches($import($entries, 'S-2', !$splitFees)), 'recognized in another statement');

            // One that is not written is still missing: the second of two equal ones.
            $twice = $import([...$entries, $entries[1]], 'S-3', $splitFees);
            $this->assertSame([5, ['count', 'debit_sum', 'net_entry', 'unaddressable_sum']], [$twice['skipped'], self::mismatches($twice)]);
        }
        // So is one whose fee line was deleted: its main line has another amount.
        $fee = ImportedLines::ofAccount($db, $this->accountId)[1];
        $this->assertSame(-1.0, $fee['amount']);
        $this->assertNotFalse($db->query('DELETE FROM ' . MAIN_DB_PREFIX . 'bank WHERE rowid = ' . $fee['id']));
        $broken = $import($entries, 'S-4', true);
        $this->assertSame([0, 1, ['count', 'debit_sum', 'net_entry', 'unaddressable_sum']], [$broken['success'], count($broken['errors']), self::mismatches($broken)]);
    }

    /** The account holds a sum per reference, so with a payment and its reversal under one the numbers of entries prove nothing. */
    public function test_a_reversal_entered_by_hand_under_the_reference_of_its_payment_completes_the_statement(): void
    {
        global $db, $user;
        $content = self::camt([self::entry('A', '100.00', ['cd' => 'DBIT']), self::entry('A', '100.00', ['cd' => 'CRDT', 'reversal' => true]), self::entry('B', '5.00')], []);
        $this->assertContains('per_entry', self::mismatches(ImportRunner::processContent($db, $this->accountId, $content)));
        $payment = ImportedLines::ofAccount($db, $this->accountId)[0];
        $account = new \Account($db);
        $account->fetch($this->accountId);
        $this->assertGreaterThan(0, $account->addline(strtotime($payment['dateo']), 'VIR', 'von Hand', 100.0, 'A', 0, $user));

        $result = ImportRunner::processContent($db, $this->accountId, $content);
        $this->assertSame([0, 3, []], [$result['success'], $result['skipped'], $result['errors']]);
        $this->assertSame(['count' => 'skipped', 'credit_sum' => 'skipped', 'debit_sum' => 'skipped', 'net_entry' => 'ok', 'unaddressable_sum' => 'ok'],
            array_column($result['verification'], 'status', 'check'));
    }

    /** Two transactions entered by hand for two entries with "0" are both found, so nothing is missing. */
    public function test_two_entries_entered_by_hand_are_checked_with_a_line_each(): void
    {
        global $db, $user;
        $details = ['cd' => 'DBIT', 'bookingDate' => '2026-01-15', 'details' => [['creditor' => 'Alfa Beispiel AG']]];
        $entries = [self::entry('0', '10.00', $details), self::entry('0', '10.00', ['additionalInfo' => 'Miete'] + $details)];
        $account = new \Account($db);
        $account->fetch($this->accountId);
        foreach ($entries as $entry) {
            $this->assertGreaterThan(0, $account->addline(strtotime('2026-01-15'), 'VIR', 'von Hand', -10.0, '', 0, $user, 'Alfa Beispiel AG'));
        }
        $result = ImportRunner::processContent($db, $this->accountId, self::camt($entries, []));
        $this->assertSame([0, []], [$result['success'], self::mismatches($result)]);
        $lines = array_column(ImportedLines::ofAccount($db, $this->accountId), 'id');
        $this->assertStringContainsString((string) $lines[1], $result['notices'][0]);
    }

    /** A line that stands for an entry of another statement of the file does not count in the one that wrote it. */
    public function test_two_statements_of_a_file_with_one_reference_do_not_count_a_line_twice(): void
    {
        global $db, $user;
        $entry = static fn(string $name): array => self::entry('A', '200.00', ['cd' => 'DBIT', 'bookingDate' => '2026-01-15', 'details' => [['creditor' => $name]]]);
        ImportRunner::processContent($db, $this->accountId, self::camt([$entry('Alfa Beispiel AG')], ['id' => 'S-1']));
        $account = new \Account($db);
        $account->fetch($this->accountId);
        $this->assertGreaterThan(0, $account->addline(strtotime('2026-01-15'), 'VIR', 'von Hand', -200.0, 'A', 0, $user, 'Beta Muster GmbH'));

        $file = (new CamtFixtureBuilder())->statement(['id' => 'S-1', 'entries' => [$entry('Beta Muster GmbH')]] + self::STATEMENT)
            ->statement(['id' => 'S-2', 'entries' => [$entry('Alfa Beispiel AG')]] + self::STATEMENT)->toXml();
        $result = ImportRunner::processContent($db, $this->accountId, $file);
        $this->assertSame([0, 2, []], [$result['success'], $result['skipped'], self::mismatches($result)]);
        // A line of the statement that stands for no entry of the file is still one too many.
        $this->assertGreaterThan(0, $account->addline(strtotime('2026-01-15'), 'VIR', 'von Hand', -1.0, 'B', 0, $user, '', '', '', '', 'S-1'));
        $this->assertContains('per_entry', self::mismatches(ImportRunner::processContent($db, $this->accountId, $file)));
    }

    /** Overlapping statements of one file hold the same entry, so its line counts in each that has it. */
    public function test_an_entry_repeated_in_another_statement_of_the_file_is_not_missing_there(): void
    {
        global $db, $user;
        $details = ['cd' => 'DBIT', 'bookingDate' => '2026-01-15', 'details' => [['creditor' => 'Alfa Beispiel AG']]];
        $file = static function (array $entries, string ...$ids): string {
            $builder = new CamtFixtureBuilder();
            foreach ($ids as $id) {
                $builder->statement(['id' => $id, 'entries' => $entries, 'summary' => ['total' => ['count' => count($entries)]]] + self::STATEMENT);
            }
            return $builder->toXml();
        };
        foreach (['A', '0'] as $i => $ref) {
            $entries = [self::entry($ref, '20' . $i . '.00', $details)];
            [$first, $second] = ["F$i", "G$i"];
            ImportRunner::processContent($db, $this->accountId, $file($entries, $second));
            $this->assertSame([], self::mismatches(ImportRunner::processContent($db, $this->accountId, $file($entries, $first, $second))), $ref);
            $this->assertSame([], self::mismatches(ImportRunner::processContent($db, $this->accountId, $file($entries, $second, $second))), $ref);
        }

        // One transaction stored twice is still reported, though the other statement has an entry for the second line.
        $account = new \Account($db);
        $account->fetch($this->accountId);
        $this->assertGreaterThan(0, $account->addline(strtotime('2026-01-15'), 'VIR', 'doppelt', -200.0, 'A', 0, $user, 'Alfa Beispiel AG', '', '', '', 'G0'));
        $entries = [self::entry('A', '200.00', $details)];
        $this->assertContains('per_entry', self::mismatches(ImportRunner::processContent($db, $this->accountId, $file($entries, 'G0', 'F0'))));
    }

    /** A fee line whose main line was deleted is one too many, whichever entry it is added to. */
    public function test_a_fee_line_left_alone_is_reported(): void
    {
        global $db;
        $entries = [self::entry('0', '5.00', ['cd' => 'CRDT']), self::entry('0', '20.00', ['cd' => 'DBIT', 'charges' => '<TtlChrgsAndTaxAmt Ccy="CHF">1.00</TtlChrgsAndTaxAmt>'])];
        ImportRunner::processContent($db, $this->accountId, self::camt($entries, []), true);
        $lines = ImportedLines::ofAccount($db, $this->accountId);
        $this->assertSame([5.0, -19.0, -1.0], array_column($lines, 'amount'));
        $this->assertNotFalse($db->query('DELETE FROM ' . MAIN_DB_PREFIX . 'bank WHERE rowid = ' . $lines[1]['id']));

        $result = ImportRunner::processContent($db, $this->accountId, self::camt($entries, []), true);
        $this->assertSame([5.0, -1.0, -19.0, -1.0], array_column(ImportedLines::ofAccount($db, $this->accountId), 'amount'));
        $this->assertSame([], array_diff(['net_entry', 'unaddressable_sum'], self::mismatches($result)));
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

    /** @return list<string> the checks after the import that found something */
    private static function mismatches(array $result): array
    {
        return array_column(array_filter($result['verification'], static fn(array $c): bool => $c['status'] !== 'ok'), 'check');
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
