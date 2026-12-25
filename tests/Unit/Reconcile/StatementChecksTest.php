<?php

namespace BankImport\Tests\Unit\Reconcile;

use BankImport\Reconcile\CamtParser;
use BankImport\Reconcile\CanonicalStatement;
use BankImport\Reconcile\StatementChecks;
use BankImport\Tests\Support\CamtFixtureBuilder;
use BankImport\Tests\Support\MatchInputBuilder as B;
use PHPUnit\Framework\TestCase;

/**
 * Kontrole samego wyciągu (docs/specs/tryb-uzgadniaj.md §6, §12.3): kryteria UZG-20 do UZG-26.
 * Kwoty w jednostkach minimalnych, porównanie dokładne.
 */
class StatementChecksTest extends TestCase
{
    private const FIXTURES = __DIR__ . '/../../fixtures/reconcile/';

    /** @return list<array<string, mixed>> */
    private static function entries(): array
    {
        return [
            ['amount' => '120.00', 'cd' => 'CRDT', 'ref' => 'B-1'],
            ['amount' => '5.00', 'cd' => 'DBIT', 'ref' => 'B-2'],
            ['amount' => '300.00', 'cd' => 'DBIT', 'ref' => 'B-3', 'batch' => '3', 'details' => [
                ['amount' => '100.00'], ['amount' => '150.00'], ['amount' => '50.00'],
            ]],
        ];
    }

    /** @param array<string, mixed> $statement */
    private static function statement(array $statement, string $type = 'camt.053'): CanonicalStatement
    {
        $xml = (new CamtFixtureBuilder($type, '08'))->statement($statement + ['id' => 'S-1', 'opening' => '1000.00'])->toXml();
        $result = CamtParser::parse($xml);
        self::assertSame([], $result->errors);
        return $result->document->statements[0];
    }

    /**
     * @param list<array<string, mixed>> $records
     * @return list<array<string, mixed>>
     */
    private static function of(array $records, string $check): array
    {
        return array_values(array_filter($records, static fn(array $r): bool => $r['check'] === $check));
    }

    /**
     * @param list<array<string, mixed>> $records
     * @return array<string, string> kontrola → status (dla kontroli z jednym rekordem)
     */
    private static function statuses(array $records): array
    {
        return array_column($records, 'status', 'check');
    }

    public function test_consistent_statement_passes_every_check_in_fixed_order_and_shape(): void
    {
        $records = StatementChecks::run(self::statement(['entries' => self::entries()]));

        $this->assertSame(
            ['balance_equation', 'entry_count', 'credit_count', 'credit_sum', 'debit_count', 'debit_sum', 'net_entry',
                'detail_sum', 'batch_count', 'entry_currency', 'entry_status', 'duplicate_reference'],
            array_column($records, 'check')
        );
        $this->assertSame(array_fill(0, 12, 'ok'), array_column($records, 'status'));
        foreach ($records as $record) {
            $this->assertSame(['check', 'stmt', 'status', 'ref', 'expected', 'actual', 'detail'], array_keys($record));
            $this->assertSame('S-1', $record['stmt']);
        }
        $this->assertFalse(StatementChecks::isBlocking($records));
    }

    public function test_uzg20_balance_equation_ok_then_one_minor_unit_off_is_a_mismatch(): void
    {
        $ok = self::of(StatementChecks::run(self::statement(['entries' => self::entries()])), 'balance_equation')[0];
        $this->assertSame(['ok', 81500, 81500], [$ok['status'], $ok['expected'], $ok['actual']]);

        $entries = self::entries();
        $entries[0]['amount'] = '120.01';
        $records = StatementChecks::run(self::statement(['entries' => $entries, 'closing' => '815.00']));
        $off = self::of($records, 'balance_equation')[0];

        $this->assertSame('mismatch', $off['status']);
        $this->assertSame(81500, $off['expected']);
        $this->assertSame(81501, $off['actual']);
        $this->assertTrue(StatementChecks::isBlocking($records));
    }

    public function test_uzg20_balance_equation_counts_only_booked_entries_and_is_skipped_without_balances(): void
    {
        $entries = array_merge(self::entries(), [['amount' => '999.00', 'cd' => 'CRDT', 'status' => 'PDNG', 'ref' => 'B-9']]);
        $withPending = StatementChecks::run(self::statement(['entries' => $entries]));
        $this->assertSame('ok', self::statuses($withPending)['balance_equation']);

        $noOpening = self::of(StatementChecks::run(self::statement(['entries' => self::entries(), 'omit' => ['OPBD']])), 'balance_equation')[0];
        $this->assertSame(['skipped', null, null], [$noOpening['status'], $noOpening['expected'], $noOpening['actual']]);

        $notification = StatementChecks::run(self::statement(['entries' => self::entries()], 'camt.054'));
        $this->assertSame('skipped', self::statuses($notification)['balance_equation']);
        $this->assertFalse(StatementChecks::isBlocking($notification));
    }

    public function test_uzg21_credit_and_debit_totals_are_checked_separately(): void
    {
        $creditSumOff = self::statuses(StatementChecks::run(self::statement(['entries' => self::entries(), 'summary' => ['creditSum' => '120.01']])));
        $this->assertSame('mismatch', $creditSumOff['credit_sum']);
        $this->assertSame(['ok', 'ok', 'ok', 'ok'], [$creditSumOff['credit_count'], $creditSumOff['debit_count'], $creditSumOff['debit_sum'], $creditSumOff['entry_count']]);

        $debitCountOff = StatementChecks::run(self::statement(['entries' => self::entries(), 'summary' => ['debitCount' => '3']]));
        $statuses = self::statuses($debitCountOff);
        $this->assertSame('mismatch', $statuses['debit_count']);
        $this->assertSame(['ok', 'ok', 'ok'], [$statuses['credit_count'], $statuses['credit_sum'], $statuses['debit_sum']]);
        $record = self::of($debitCountOff, 'debit_count')[0];
        $this->assertSame([3, 2], [$record['expected'], $record['actual']]);
        // Niezgodność podsumowania jest ostrzeżeniem, nie blokadą (§6).
        $this->assertFalse(StatementChecks::isBlocking($debitCountOff));
    }

    public function test_uzg21_sums_are_unsigned_and_net_is_signed(): void
    {
        $records = StatementChecks::run(self::statement(['entries' => self::entries()]));

        $this->assertSame([12000, 12000], [self::of($records, 'credit_sum')[0]['expected'], self::of($records, 'credit_sum')[0]['actual']]);
        $this->assertSame([30500, 30500], [self::of($records, 'debit_sum')[0]['expected'], self::of($records, 'debit_sum')[0]['actual']]);
        $this->assertSame([-18500, -18500], [self::of($records, 'net_entry')[0]['expected'], self::of($records, 'net_entry')[0]['actual']]);

        $netOff = self::statuses(StatementChecks::run(self::statement(['entries' => self::entries(), 'summary' => ['netCd' => 'CRDT']])));
        $this->assertSame('mismatch', $netOff['net_entry']);
    }

    public function test_uzg21_zero_amount_entry_is_counted_on_the_side_of_its_indicator(): void
    {
        $entries = array_merge(self::entries(), [['amount' => '0.00', 'cd' => 'DBIT', 'ref' => 'B-0']]);
        $statuses = self::statuses(StatementChecks::run(self::statement(['entries' => $entries])));

        $this->assertSame(['ok', 'ok', 'ok'], [$statuses['entry_count'], $statuses['credit_count'], $statuses['debit_count']]);
    }

    public function test_uzg22_missing_summary_or_part_of_it_is_skipped_not_compared_with_zero(): void
    {
        $none = self::statuses(StatementChecks::run(self::statement(['entries' => self::entries(), 'summary' => false])));
        foreach (['entry_count', 'credit_count', 'credit_sum', 'debit_count', 'debit_sum', 'net_entry'] as $check) {
            $this->assertSame('skipped', $none[$check], $check);
        }

        $partial = self::statuses(StatementChecks::run(self::statement([
            'entries' => self::entries(), 'summary' => ['net' => null, 'debitCount' => null, 'debitSum' => null],
        ])));
        $this->assertSame(
            ['ok', 'ok', 'ok', 'skipped', 'skipped', 'skipped'],
            [$partial['entry_count'], $partial['credit_count'], $partial['credit_sum'], $partial['debit_count'], $partial['debit_sum'], $partial['net_entry']]
        );
    }

    public function test_uzg23_detail_sum_mismatch_names_the_entry_and_blocks(): void
    {
        $entries = self::entries();
        $entries[2]['details'][2]['amount'] = '49.99';
        $records = StatementChecks::run(self::statement(['entries' => $entries]));
        $detailSum = self::of($records, 'detail_sum');

        $this->assertCount(1, $detailSum);
        $this->assertSame(
            ['check' => 'detail_sum', 'stmt' => 'S-1', 'status' => 'mismatch', 'ref' => 'B-3', 'expected' => -30000, 'actual' => -29999, 'detail' => 'entry_index=2'],
            $detailSum[0]
        );
        $this->assertTrue(StatementChecks::isBlocking($records));
    }

    public function test_uzg23_detail_without_amount_or_in_another_currency_is_skipped(): void
    {
        $entries = [
            ['amount' => '10.00', 'cd' => 'CRDT', 'ref' => 'B-1', 'details' => [['e2e' => 'E-1']]],
            ['amount' => '20.00', 'cd' => 'CRDT', 'ref' => 'B-2', 'details' => [['amount' => '18.00', 'currency' => 'EUR']]],
            ['amount' => '30.00', 'cd' => 'CRDT', 'ref' => 'B-3', 'details' => [['amount' => '30.00']]],
        ];
        $records = StatementChecks::run(self::statement(['entries' => $entries]));
        $detailSum = self::of($records, 'detail_sum');

        $this->assertSame(['skipped', 'skipped'], array_column($detailSum, 'status'));
        $this->assertSame(['B-1', 'B-2'], array_column($detailSum, 'ref'));
        $this->assertFalse(StatementChecks::isBlocking($records));
    }

    public function test_uzg23_detail_sum_without_any_details_is_skipped(): void
    {
        $records = StatementChecks::run(self::statement(['entries' => [['amount' => '1.00', 'cd' => 'CRDT']]]));

        $this->assertSame('skipped', self::statuses($records)['detail_sum']);
        $this->assertSame('skipped', self::statuses($records)['batch_count']);
    }

    public function test_uzg23_detail_sum_status_of_single_entry_is_shared_with_the_engine(): void
    {
        $entries = self::statement(['entries' => [
            ['amount' => '10.00', 'cd' => 'CRDT'],
            ['amount' => '10.00', 'cd' => 'CRDT', 'details' => [['amount' => '4.00'], ['amount' => '6.00']]],
            ['amount' => '10.00', 'cd' => 'CRDT', 'details' => [['amount' => '4.00'], ['amount' => '5.00']]],
            ['amount' => '10.00', 'cd' => 'CRDT', 'details' => [['amount' => '4.00'], []]],
        ]])->entries;

        $this->assertSame([null, 'ok', 'mismatch', 'skipped'], array_map([StatementChecks::class, 'detailSumStatus'], $entries));
    }

    public function test_uzg24_batch_count_compares_declared_number_with_details(): void
    {
        $entries = self::entries();
        $entries[2]['batch'] = '4';
        $entries[] = ['amount' => '7.00', 'cd' => 'CRDT', 'ref' => 'B-4', 'batch' => '2'];
        $records = StatementChecks::run(self::statement(['entries' => $entries]));
        $batch = self::of($records, 'batch_count');

        // Paczka bez szczegółów (mogą przyjść w camt.054) nie daje rekordu niezgodności.
        $this->assertCount(1, $batch);
        $this->assertSame(['mismatch', 'B-3', 4, 3, 'entry_index=2'], [$batch[0]['status'], $batch[0]['ref'], $batch[0]['expected'], $batch[0]['actual'], $batch[0]['detail']]);
        $this->assertFalse(StatementChecks::isBlocking($records));
    }

    public function test_uzg24_entry_currency_other_than_account_is_a_blocking_mismatch(): void
    {
        $entries = self::entries();
        $entries[1]['currency'] = 'EUR';
        $records = StatementChecks::run(self::statement(['entries' => $entries, 'closing' => '815.00']));
        $currency = self::of($records, 'entry_currency');

        $this->assertCount(1, $currency);
        $this->assertSame(['mismatch', 'B-2', 'CHF', 'EUR'], [$currency[0]['status'], $currency[0]['ref'], $currency[0]['expected'], $currency[0]['actual']]);
        $this->assertTrue(StatementChecks::isBlocking($records));
    }

    public function test_uzg24_entry_currency_is_never_skipped(): void
    {
        $this->assertSame('ok', self::statuses(StatementChecks::run(self::statement(['entries' => []])))['entry_currency']);
    }

    public function test_uzg24_entry_status_lists_entries_that_are_not_booked(): void
    {
        $entries = array_merge(self::entries(), [
            ['amount' => '9.00', 'cd' => 'CRDT', 'status' => 'PDNG', 'ref' => 'B-8'],
            ['amount' => '9.00', 'cd' => 'CRDT', 'status' => 'INFO'],
        ]);
        $records = StatementChecks::run(self::statement(['entries' => $entries]));
        $status = self::of($records, 'entry_status');

        $this->assertSame(['mismatch', 'mismatch'], array_column($status, 'status'));
        $this->assertSame(['PDNG', 'INFO'], array_column($status, 'actual'));
        $this->assertSame(['B-8', null], array_column($status, 'ref'));
        $this->assertSame(['entry_index=3', 'entry_index=4'], array_column($status, 'detail'));
        $this->assertFalse(StatementChecks::isBlocking($records));
    }

    public function test_uzg24_duplicate_reference_reports_each_repeated_reference_once(): void
    {
        $entries = [
            ['amount' => '1.00', 'cd' => 'CRDT', 'ref' => 'B-1'],
            ['amount' => '2.00', 'cd' => 'CRDT', 'ref' => 'B-2'],
            ['amount' => '3.00', 'cd' => 'CRDT', 'ref' => 'B-1'],
            ['amount' => '4.00', 'cd' => 'CRDT'],
            ['amount' => '5.00', 'cd' => 'CRDT'],
        ];
        $records = StatementChecks::run(self::statement(['entries' => $entries]));
        $duplicates = self::of($records, 'duplicate_reference');

        $this->assertCount(1, $duplicates);
        $this->assertSame(['mismatch', 'B-1', 1, 2], [$duplicates[0]['status'], $duplicates[0]['ref'], $duplicates[0]['expected'], $duplicates[0]['actual']]);
        $this->assertFalse(StatementChecks::isBlocking($records));

        $noReferences = StatementChecks::run(self::statement(['entries' => [['amount' => '4.00', 'cd' => 'CRDT']]]));
        $this->assertSame('skipped', self::statuses($noReferences)['duplicate_reference']);
    }

    public function test_uzg26_is_blocking_is_true_exactly_for_the_blocking_checks(): void
    {
        $record = static fn(string $check, string $status): array => [
            'check' => $check, 'stmt' => 'S', 'status' => $status, 'ref' => null, 'expected' => null, 'actual' => null, 'detail' => '',
        ];
        $blocking = ['balance_equation', 'detail_sum', 'entry_currency', 'account_match'];
        $warnings = ['entry_count', 'credit_count', 'credit_sum', 'debit_count', 'debit_sum', 'net_entry',
            'batch_count', 'entry_status', 'duplicate_reference', 'continuity'];

        $this->assertSame($blocking, StatementChecks::BLOCKING_CHECKS);
        foreach ($blocking as $check) {
            $this->assertTrue(StatementChecks::isBlocking([$record('entry_count', 'ok'), $record($check, 'mismatch')]), $check);
            $this->assertFalse(StatementChecks::isBlocking([$record($check, 'skipped'), $record($check, 'ok')]), $check);
        }
        foreach ($warnings as $check) {
            $this->assertFalse(StatementChecks::isBlocking([$record($check, 'mismatch')]), $check);
        }
        $this->assertFalse(StatementChecks::isBlocking([]));
    }

    public function test_uzg25_continuity_reports_gap_in_one_currency_without_touching_the_other(): void
    {
        $chf1 = self::statement(['id' => 'CHF-1', 'seq' => '1', 'opening' => '100.00', 'entries' => [['amount' => '50.00', 'cd' => 'CRDT']]]);
        // Przerwa: poprzedni wyciąg zamknął się na 150.00, ten otwiera się na 140.00.
        $chf2 = self::statement(['id' => 'CHF-2', 'seq' => '2', 'opening' => '140.00', 'entries' => []]);
        $eur1 = self::statement(['id' => 'EUR-1', 'seq' => '1', 'currency' => 'EUR', 'opening' => '10.00', 'entries' => []]);
        $eur2 = self::statement(['id' => 'EUR-2', 'seq' => '2', 'currency' => 'EUR', 'opening' => '10.00', 'entries' => []]);

        // Kolejność wejścia nie ma znaczenia: łańcuch porządkuje StatementContinuity.
        $records = StatementChecks::continuity([$eur2, $chf2, $eur1, $chf1]);

        $this->assertSame(
            [['check' => 'continuity', 'stmt' => 'CHF-2', 'status' => 'mismatch', 'ref' => 'CHF', 'expected' => 15000, 'actual' => 14000, 'detail' => 'from_stmt=CHF-1']],
            $records
        );
    }

    public function test_uzg25_continuous_chain_is_ok_and_single_statement_or_notifications_are_skipped(): void
    {
        $first = self::statement(['id' => 'A', 'seq' => '1', 'opening' => '100.00', 'entries' => [['amount' => '50.00', 'cd' => 'CRDT']]]);
        $second = self::statement(['id' => 'B', 'seq' => '2', 'opening' => '150.00', 'entries' => []]);
        $notification = self::statement(['id' => 'N', 'seq' => '3', 'entries' => []], 'camt.054');
        $noSequence = self::statement(['id' => 'C', 'opening' => '1.00', 'entries' => []]);

        $this->assertSame(['ok'], array_column(StatementChecks::continuity([$second, $first]), 'status'));
        $this->assertSame(['skipped'], array_column(StatementChecks::continuity([$first]), 'status'));
        $this->assertSame(['skipped'], array_column(StatementChecks::continuity([$first, $notification, $noSequence]), 'status'));
        $this->assertSame(['skipped'], array_column(StatementChecks::continuity([]), 'status'));
    }

    /** E-2: bank numeruje wyciągi od 1 co roku; łańcuch idzie po okresie wyciągu. */
    public function test_continuity_follows_the_statement_period_when_numbers_restart(): void
    {
        $december = self::statement(['id' => 'DEC', 'seq' => '250', 'from' => '2026-12-31', 'to' => '2026-12-31', 'opening' => '100.00', 'entries' => []]);
        $january = self::statement(['id' => 'JAN', 'seq' => '1', 'from' => '2027-01-02', 'to' => '2027-01-02', 'opening' => '100.00', 'entries' => [['amount' => '50.00', 'cd' => 'CRDT', 'bookingDate' => '2027-01-02']]]);
        $february = self::statement(['id' => 'FEB', 'seq' => '2', 'from' => '2027-01-03', 'to' => '2027-01-03', 'opening' => '140.00', 'entries' => []]);

        $this->assertSame(['ok'], array_column(StatementChecks::continuity([$january, $december]), 'status'));
        $this->assertSame(
            [['stmt' => 'FEB', 'detail' => 'from_stmt=JAN', 'expected' => 15000, 'actual' => 14000]],
            array_map(
                static fn(array $record): array => ['stmt' => $record['stmt'], 'detail' => $record['detail'], 'expected' => $record['expected'], 'actual' => $record['actual']],
                StatementChecks::continuity([$february, $january, $december])
            )
        );
    }

    public function test_2c5_continuity_of_stored_chain_rows_matches_continuity_of_statements(): void
    {
        // Wiersze łańcucha z rejestru (2C, P12): kwoty w jednostkach minimalnych, ten sam wynik
        // co z wyciągów; przerwa w jednej walucie nie dotyka drugiej.
        $rows = [
            ['seq' => '2', 'currency' => 'EUR', 'opening' => 1000, 'closing' => 1000, 'id' => 'EUR-2'],
            ['seq' => '2', 'currency' => 'CHF', 'opening' => 14000, 'closing' => 14000, 'id' => 'CHF-2'],
            ['seq' => '1', 'currency' => 'EUR', 'opening' => 1000, 'closing' => 1000, 'id' => 'EUR-1'],
            ['seq' => '1', 'currency' => 'CHF', 'opening' => 10000, 'closing' => 15000, 'id' => 'CHF-1'],
        ];
        $this->assertSame(
            [['check' => 'continuity', 'stmt' => 'CHF-2', 'status' => 'mismatch', 'ref' => 'CHF', 'expected' => 15000, 'actual' => 14000, 'detail' => 'from_stmt=CHF-1']],
            StatementChecks::continuityOfChain($rows)
        );
        $this->assertSame(['ok'], array_column(StatementChecks::continuityOfChain([$rows[0], $rows[2]]), 'status'));
        $this->assertSame(['skipped'], array_column(StatementChecks::continuityOfChain([$rows[0]]), 'status'));
        $this->assertSame(['skipped'], array_column(StatementChecks::continuityOfChain([]), 'status'));
    }

    public function test_g2_10_continuity_cannot_see_one_minor_unit_in_three_decimal_currencies(): void
    {
        // Utrwalone ograniczenie (B1-8): łańcuch liczy istniejące StatementContinuity na float
        // z tolerancją pół centa, a jednostka minimalna KWD to 0,001: różnica poniżej pięciu jednostek
        // jest niewidoczna. Zmiana tego zachowania wymaga zmiany ścieżki importu, czyli decyzji właściciela.
        $first = B::statement([], ['id' => 'K-1', 'seq' => '1', 'currency' => 'KWD', 'opening' => 1000, 'closing' => 1000]);
        $oneUnitOff = B::statement([], ['id' => 'K-2', 'seq' => '2', 'currency' => 'KWD', 'opening' => 1001, 'closing' => 1001]);
        $fourUnitsOff = B::statement([], ['id' => 'K-2', 'seq' => '2', 'currency' => 'KWD', 'opening' => 1004, 'closing' => 1004]);
        $sixUnitsOff = B::statement([], ['id' => 'K-2', 'seq' => '2', 'currency' => 'KWD', 'opening' => 1006, 'closing' => 1006]);

        $this->assertSame(['ok'], array_column(StatementChecks::continuity([$first, $oneUnitOff]), 'status'));
        $this->assertSame(['ok'], array_column(StatementChecks::continuity([$first, $fourUnitsOff]), 'status'));
        $detected = StatementChecks::continuity([$first, $sixUnitsOff]);
        $this->assertSame([['mismatch', 1000, 1006]], array_map(static fn(array $r): array => [$r['status'], $r['expected'], $r['actual']], $detected));
    }

    public function test_g2_2_totals_of_boundary_amounts_stay_exact_integers(): void
    {
        $max = \BankImport\Reconcile\Money::MAX_MINOR;
        $entries = array_fill(0, 2000, ['amount' => $max, 'date' => '2026-01-10']);
        $statement = B::statement($entries, ['opening' => $max, 'closing' => $max]);

        $records = StatementChecks::run($statement);
        $balance = self::of($records, 'balance_equation')[0];
        $creditSum = self::of($records, 'credit_sum')[0];

        $this->assertSame('mismatch', $balance['status']);
        $this->assertSame(2001 * $max, $balance['actual']);
        $this->assertSame(2000 * $max, $creditSum['actual']);
        $this->assertIsInt($balance['actual']);
    }

    public function test_uzg25_continuity_delegates_to_the_existing_chain_check(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 3) . '/core/class/Reconcile/StatementChecks.php');

        $this->assertStringContainsString('StatementContinuity::check(', $source);
    }

    public function test_static_fixtures_are_internally_consistent(): void
    {
        foreach (['camt053_v04_january.xml', 'camt053_v08_january.xml', 'camt053_v08_multicurrency.xml'] as $file) {
            $result = CamtParser::parse((string) file_get_contents(self::FIXTURES . $file));
            $this->assertSame([], $result->errors, $file);
            foreach ($result->document->statements as $statement) {
                $records = StatementChecks::run($statement);
                $this->assertNotContains('mismatch', array_column($records, 'status'), $file);
                $this->assertSame('ok', self::statuses($records)['balance_equation'], $file);
                $this->assertSame('ok', self::statuses($records)['net_entry'], $file);
            }
        }
    }

    public function test_uzg10_static_fixtures_in_both_versions_give_the_same_model(): void
    {
        foreach (['camt053_v%s_january.xml', 'camt054_v%s_batch.xml'] as $pattern) {
            $v04 = CamtParser::parse((string) file_get_contents(self::FIXTURES . sprintf($pattern, '04')))->toArray();
            $v08 = CamtParser::parse((string) file_get_contents(self::FIXTURES . sprintf($pattern, '08')))->toArray();
            $this->assertSame([], $v04['errors']);
            unset($v04['document']['version'], $v08['document']['version']);
            $this->assertSame($v08, $v04, $pattern);
        }
    }
}
