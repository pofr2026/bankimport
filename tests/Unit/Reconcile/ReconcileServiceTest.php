<?php

namespace BankImport\Tests\Unit\Reconcile;

use BankImport\Reconcile\AccountMatch;
use BankImport\Reconcile\CamtParser;
use BankImport\Reconcile\LedgerAccount;
use BankImport\Reconcile\LedgerSource;
use BankImport\Reconcile\MatchInput;
use BankImport\Reconcile\MatchRules;
use BankImport\Reconcile\ReconcileOutcome;
use BankImport\Reconcile\ReconcileService;
use BankImport\Reconcile\StatementFingerprint;
use BankImport\Tests\Support\CamtFixtureBuilder;
use BankImport\Tests\Support\InMemoryLedger;
use BankImport\Tests\Support\MatchInputBuilder as B;
use PHPUnit\Framework\TestCase;

/**
 * ReconcileService (docs/specs/tryb-uzgadniaj.md §25.3 E11, E14, E17; §28): wynik uzgodnienia
 * z podanych treści plików i ze strony Dolibarra podanej przez LedgerSource. Czysta część 2B;
 * odczyt bazy, trybu i konfiguracji sprawdzają testy integracyjne kleju.
 */
final class ReconcileServiceTest extends TestCase
{
    private static function account(array $o = []): LedgerAccount
    {
        return new LedgerAccount(
            B::ENTITY,
            B::ACCOUNT_ID,
            $o['currency'] ?? B::CURRENCY,
            array_key_exists('iban', $o) ? $o['iban'] : CamtFixtureBuilder::IBAN,
            $o['number'] ?? null
        );
    }

    /** camt.053 z jednym wyciągiem stycznia 2026. */
    private static function statementFile(array $entries, array $statement = []): string
    {
        return (new CamtFixtureBuilder())->statement($statement + [
            'id' => 'STMT-2026-01', 'seq' => '1', 'from' => '2026-01-01', 'to' => '2026-01-31', 'entries' => $entries,
        ])->toXml();
    }

    private static function credit(string $amount, string $date, array $o = []): array
    {
        return $o + ['amount' => $amount, 'cd' => 'CRDT', 'bookingDate' => $date];
    }

    private static function reconcile(array $contents, InMemoryLedger $ledger, ?LedgerAccount $account = null, array $settings = []): ReconcileOutcome
    {
        return ReconcileService::run($account ?? self::account(), $ledger, $contents, $settings);
    }

    public function test_2b1_pairs_a_statement_entry_with_a_ledger_line_and_closes_the_bridge(): void
    {
        $ledger = new InMemoryLedger([B::line(11, 10000, '2026-01-14')], 10000);

        $outcome = self::reconcile([self::statementFile([self::credit('100.00', '2026-01-15')])], $ledger);

        $this->assertSame(ReconcileOutcome::STATUS_COMPUTED, $outcome->status);
        $this->assertNull($outcome->refusal);
        $match = $outcome->match->toArray();
        $this->assertCount(1, $match['pairs']);
        $this->assertSame(11, $match['pairs'][0]['ledgerLineId']);
        $this->assertSame(0, $match['bridge']['differenceMinor']);
        $this->assertSame(
            [['lines', '2025-12-27', '2026-02-10'], ['balanceAt', '2026-01-31', '']],
            $ledger->calls,
            'okno linii z reguł domyślnych i saldo na koniec okresu'
        );
        $this->assertSame('2026-01-01', $outcome->rules->periodFrom);
        $this->assertSame('2026-01-31', $outcome->rules->periodTo);
    }

    /** UZG-27, 2B-3: wyciąg innego rachunku jest odrzucony przed parowaniem; nic nie jest wczytywane. */
    public function test_2b3_statement_of_another_account_is_refused_before_pairing(): void
    {
        $ledger = new InMemoryLedger([B::line(11, 10000, '2026-01-14')]);

        $outcome = self::reconcile([self::statementFile([self::credit('100.00', '2026-01-15')], ['iban' => CamtFixtureBuilder::OTHER_IBAN])], $ledger);

        $this->assertSame(ReconcileOutcome::STATUS_REFUSED, $outcome->status);
        $this->assertSame(ReconcileService::REFUSED_NO_USABLE_STATEMENT, $outcome->refusal);
        $this->assertNull($outcome->match);
        $this->assertSame([], $ledger->calls);
        $statement = $outcome->statements[0];
        $this->assertTrue($statement['blocking']);
        $this->assertSame(AccountMatch::DETAIL_ACCOUNT_ID_MISMATCH, self::check($statement, AccountMatch::CHECK)['detail']);
    }

    public function test_2b3_statement_in_another_currency_is_refused_before_pairing(): void
    {
        $ledger = new InMemoryLedger();

        $outcome = self::reconcile([self::statementFile([self::credit('100.00', '2026-01-15')], ['currency' => 'EUR'])], $ledger);

        $this->assertSame(ReconcileService::REFUSED_NO_USABLE_STATEMENT, $outcome->refusal);
        $this->assertSame(AccountMatch::DETAIL_CURRENCY_MISMATCH, self::check($outcome->statements[0], AccountMatch::CHECK)['detail']);
        $this->assertSame([], $ledger->calls);
    }

    public function test_2b3_ledger_account_without_identifier_blocks(): void
    {
        $outcome = self::reconcile([self::statementFile([self::credit('100.00', '2026-01-15')])], new InMemoryLedger(), self::account(['iban' => null]));

        $this->assertSame(ReconcileService::REFUSED_NO_USABLE_STATEMENT, $outcome->refusal);
        $this->assertSame(AccountMatch::DETAIL_LEDGER_ACCOUNT_ID_MISSING, self::check($outcome->statements[0], AccountMatch::CHECK)['detail']);
    }

    public function test_2b3_account_described_by_other_id_matches_the_account_number(): void
    {
        $ledger = new InMemoryLedger([B::line(11, 10000, '2026-01-15')], 10000);
        $file = self::statementFile([self::credit('100.00', '2026-01-15')], ['otherId' => CamtFixtureBuilder::OTHER_ID]);

        $outcome = self::reconcile([$file], $ledger, self::account(['iban' => null, 'number' => strtolower(CamtFixtureBuilder::OTHER_ID)]));

        $this->assertSame(ReconcileOutcome::STATUS_COMPUTED, $outcome->status);
        $this->assertCount(1, $outcome->match->pairs);
    }

    /** Plik obcego rachunku obok własnego: obcy wyciąg zablokowany, własny liczony. */
    public function test_2b3_only_statements_of_this_account_are_paired(): void
    {
        $ledger = new InMemoryLedger([B::line(11, 10000, '2026-01-15'), B::line(12, 20000, '2026-01-15')], 10000);
        $own = self::statementFile([self::credit('100.00', '2026-01-15')]);
        $foreign = self::statementFile([self::credit('200.00', '2026-01-15')], ['iban' => CamtFixtureBuilder::OTHER_IBAN, 'id' => 'STMT-OBCY']);

        $outcome = self::reconcile([$own, $foreign], $ledger);

        $this->assertSame(ReconcileOutcome::STATUS_COMPUTED, $outcome->status);
        $this->assertSame([false, true], array_column($outcome->statements, 'blocking'));
        $this->assertSame([0, 1], array_column($outcome->statements, 'file'));
        $this->assertSame([11], array_column($outcome->match->pairs, 'ledgerLineId'));
        $this->assertSame([12], array_column($outcome->match->missingInStatement, 'ledgerLineId'));
    }

    /** §6: wyciąg, który sam się nie sumuje, blokuje własne parowanie. */
    public function test_blocking_statement_check_excludes_the_statement(): void
    {
        $ledger = new InMemoryLedger();

        $outcome = self::reconcile([self::statementFile([self::credit('100.00', '2026-01-15')], ['closing' => '99.00'])], $ledger);

        $this->assertSame(ReconcileService::REFUSED_NO_USABLE_STATEMENT, $outcome->refusal);
        $this->assertSame('mismatch', self::check($outcome->statements[0], 'balance_equation')['status']);
        $this->assertSame('ok', self::check($outcome->statements[0], AccountMatch::CHECK)['status']);
    }

    /** Plik, którego nie da się odczytać, jest w wyniku z kodami błędów i nie wnosi niczego. */
    public function test_unreadable_file_is_reported_and_the_rest_is_computed(): void
    {
        $ledger = new InMemoryLedger([B::line(11, 10000, '2026-01-15')], 10000);

        $outcome = self::reconcile([self::statementFile([self::credit('100.00', '2026-01-15')]), '<Document>'], $ledger);

        $this->assertSame(ReconcileOutcome::STATUS_COMPUTED, $outcome->status);
        $this->assertSame([0, 1], array_column($outcome->files, 'file'));
        $this->assertSame([], $outcome->files[0]['errors']);
        $this->assertSame('camt.053', $outcome->files[0]['messageType']);
        $this->assertNull($outcome->files[1]['messageType']);
        $this->assertSame('not_well_formed', $outcome->files[1]['errors'][0]['code']);
    }

    public function test_no_file_at_all_is_refused(): void
    {
        $ledger = new InMemoryLedger();

        $this->assertSame(ReconcileService::REFUSED_NO_USABLE_STATEMENT, self::reconcile([], $ledger)->refusal);
        $this->assertSame([], $ledger->calls);
    }

    /** camt.054 tego rachunku jest dopinane; awizo obcego rachunku zablokowane i niedopięte. */
    public function test_notifications_of_this_account_are_linked_others_are_blocked(): void
    {
        $ledger = new InMemoryLedger([B::line(11, 6000, '2026-01-15'), B::line(12, 4000, '2026-01-15')], 10000);
        $statement = self::statementFile([self::credit('100.00', '2026-01-15', ['ref' => 'BANK-REF-1', 'batch' => '2'])]);
        $details = [['amount' => '60.00', 'cd' => 'CRDT', 'e2e' => 'E2E-1'], ['amount' => '40.00', 'cd' => 'CRDT', 'e2e' => 'E2E-2']];
        $notification = static fn(string $iban, string $id): string => (new CamtFixtureBuilder('camt.054'))->statement([
            'id' => $id, 'iban' => $iban,
            'entries' => [self::credit('100.00', '2026-01-15', ['ref' => 'BANK-REF-1', 'details' => $details])],
        ])->toXml();

        $outcome = self::reconcile([$statement, $notification(CamtFixtureBuilder::IBAN, 'NTF-1'), $notification(CamtFixtureBuilder::OTHER_IBAN, 'NTF-OBCE')], $ledger);

        $this->assertSame(ReconcileOutcome::STATUS_COMPUTED, $outcome->status);
        $this->assertSame([false, false, true], array_column($outcome->statements, 'blocking'));
        $this->assertSame(['camt.053', 'camt.054', 'camt.054'], array_column($outcome->statements, 'messageType'));
        $this->assertSame(['NTF-1'], array_column($outcome->link['linked'], 'notificationId'));
        $this->assertSame([11, 12], array_column($outcome->match->pairs, 'ledgerLineId'));
        $this->assertSame('batch_complete', $outcome->match->batches[0]['state']);
    }

    public function test_2b7_configured_rules_drive_the_ledger_window(): void
    {
        $ledger = new InMemoryLedger([], 10000);
        $settings = [MatchRules::SETTING_DAYS_BEFORE => '1', MatchRules::SETTING_DAYS_AFTER => '2'];

        $outcome = self::reconcile([self::statementFile([self::credit('100.00', '2026-01-15')])], $ledger, null, $settings);

        $this->assertSame([1, 2, 2], [$outcome->rules->daysBefore, $outcome->rules->daysAfter, $outcome->rules->transitDays]);
        $this->assertSame(['lines', '2025-12-31', '2026-02-04'], $ledger->calls[0]);
    }

    public function test_2b7_invalid_configuration_is_refused_without_reading_the_ledger(): void
    {
        $ledger = new InMemoryLedger();

        $outcome = self::reconcile([self::statementFile([self::credit('100.00', '2026-01-15')])], $ledger, null, [MatchRules::SETTING_TRANSIT_DAYS => '-3']);

        $this->assertSame(MatchRules::INVALID_SETTINGS, $outcome->refusal);
        $this->assertSame([], $ledger->calls);
        $this->assertCount(1, $outcome->statements, 'kontrole wyciągu zostają w wyniku');
    }

    public function test_unreadable_ledger_is_refused(): void
    {
        $outcome = self::reconcile([self::statementFile([self::credit('100.00', '2026-01-15')])], new InMemoryLedger([], 0, true));

        $this->assertSame(LedgerSource::UNREADABLE, $outcome->refusal);
        $this->assertNull($outcome->match);
    }

    /** Okres to suma `FrToDt` wyciągów; bez `FrToDt` daty księgowania wpisów. */
    public function test_period_spans_all_usable_statements_and_falls_back_to_booking_dates(): void
    {
        $january = self::statementFile([self::credit('100.00', '2026-01-15')]);
        $february = (new CamtFixtureBuilder())->statement([
            'id' => 'STMT-2026-02', 'seq' => '2', 'opening' => '100.00', 'omit' => ['FrToDt'],
            'entries' => [self::credit('50.00', '2026-02-03'), self::credit('25.00', '2026-02-20')],
        ])->toXml();

        $outcome = self::reconcile([$february, $january], new InMemoryLedger());

        $this->assertSame(['2026-01-01', '2026-02-20'], [$outcome->rules->periodFrom, $outcome->rules->periodTo]);
        $this->assertSame('ok', $outcome->continuity[0]['status']);
    }

    /** Przerwa sald nazywa oba wyciągi odciskami rejestru: identyfikator jest maskowany i nie musi być niepowtarzalny (§40.1). */
    public function test_a_gap_of_the_balances_names_both_statements_by_fingerprint(): void
    {
        $january = self::statementFile([self::credit('100.00', '2026-01-15')], ['id' => CamtFixtureBuilder::IBAN]);
        $february = self::statementFile([self::credit('1.00', '2026-02-15')],
            ['id' => CamtFixtureBuilder::IBAN, 'seq' => '2', 'opening' => '999.00', 'from' => '2026-02-01', 'to' => '2026-02-28']);
        $fingerprint = static fn(string $file): string => StatementFingerprint::of((string) B::ACCOUNT_ID, CamtParser::parse($file)->document->statements[0])->content;

        $gaps = self::reconcile([$february, $january], new InMemoryLedger())->continuity;

        $this->assertSame([['*', 'mismatch', [$fingerprint($january), $fingerprint($february)]]],
            array_map(static fn(array $gap): array => [$gap['stmt'], $gap['status'], $gap['between']], $gaps));
    }

    /** Dwa wyciągi zgodne z rachunkiem, ale zapisane różnie: odmowa zamiast wyjątku. */
    public function test_statements_that_mix_account_notations_are_refused(): void
    {
        $upper = self::statementFile([self::credit('100.00', '2026-01-15')]);
        $lower = self::statementFile([self::credit('100.00', '2026-01-16')], ['id' => 'STMT-B', 'iban' => strtolower(CamtFixtureBuilder::IBAN)]);

        $outcome = self::reconcile([$upper, $lower], new InMemoryLedger());

        $this->assertSame(MatchInput::MIXED_ACCOUNTS, $outcome->refusal);
    }

    /** UZG-63: wynik nie zawiera numeru rachunku z pliku ani z Dolibarra. */
    public function test_outcome_never_contains_an_account_identifier(): void
    {
        $outcome = self::reconcile(
            [self::statementFile([self::credit('100.00', '2026-01-15')]), self::statementFile([], ['iban' => CamtFixtureBuilder::OTHER_IBAN, 'id' => 'X'])],
            new InMemoryLedger([B::line(11, 10000, '2026-01-15')], 10000)
        );
        $dump = json_encode($outcome->toArray()) . print_r($outcome, true) . print_r(self::account(), true);

        foreach ([CamtFixtureBuilder::IBAN, CamtFixtureBuilder::OTHER_IBAN] as $iban) {
            $this->assertStringNotContainsString($iban, $dump);
        }
    }

    public function test_the_same_input_gives_the_same_outcome(): void
    {
        $files = [self::statementFile([self::credit('100.00', '2026-01-15'), self::credit('100.00', '2026-01-15')])];
        $lines = [B::line(12, 10000, '2026-01-15'), B::line(11, 10000, '2026-01-14')];

        $first = self::reconcile($files, new InMemoryLedger($lines, 20000))->toArray();
        $second = self::reconcile($files, new InMemoryLedger(array_reverse($lines), 20000))->toArray();

        $this->assertSame($first, $second);
        $this->assertCount(1, $first['match']['ambiguous']);
    }

    /** @param array{checks: list<array<string, mixed>>} $statement */
    private static function check(array $statement, string $name): array
    {
        foreach ($statement['checks'] as $record) {
            if ($record['check'] === $name) {
                return $record;
            }
        }
        self::fail('no check ' . $name);
    }
}
