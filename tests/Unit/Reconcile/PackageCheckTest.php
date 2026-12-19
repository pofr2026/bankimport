<?php

namespace BankImport\Tests\Unit\Reconcile;

use BankImport\Reconcile\AccountModePolicy;
use BankImport\Reconcile\ContainerPolicy;
use BankImport\Reconcile\LedgerAccount;
use BankImport\Reconcile\PackageCheck;
use BankImport\Reconcile\StatementRegister;
use BankImport\Tests\Support\CamtFixtureBuilder;
use PHPUnit\Framework\TestCase;

/**
 * Kontrola paczki EBICS w pamięci (docs/specs/odbior-ebics.md §7.2, §21.2 pkt 5; D63-1, D63-2):
 * każdy plik parsowany, każdy wyciąg przypisany do rachunku Dolibarra użytkownika EBICS, kontrole
 * wyciągu jak dla wgranego pliku. Paczka jest kompletna tylko, gdy przeszły wszystkie pliki; powód
 * to kod i pozycja pliku, nigdy numer rachunku. Wszystkie dane fikcyjne.
 */
final class PackageCheckTest extends TestCase
{
    private const CHF_ACCOUNT = 11;
    private const EUR_ACCOUNT = 12;
    private const IMPORT_ACCOUNT = 13;

    /** @param array<string, mixed> $overrides */
    private static function statement(array $overrides = []): array
    {
        return $overrides + [
            'id' => 'STMT-EBICS-1', 'seq' => '5', 'from' => '2026-03-01', 'to' => '2026-03-01', 'opening' => '500.00',
            'entries' => [['amount' => '40.00', 'cd' => 'CRDT', 'ref' => 'EB-1', 'bookingDate' => '2026-03-01']],
        ];
    }

    /** @param list<array<string, mixed>> $statements */
    private static function file(array $statements): string
    {
        $builder = new CamtFixtureBuilder();
        foreach ($statements as $statement) {
            $builder->statement($statement);
        }
        return $builder->toXml();
    }

    /** @return list<array{account: LedgerAccount, mode: string}> */
    private static function accounts(string $importMode = AccountModePolicy::MODE_IMPORT): array
    {
        return [
            ['account' => new LedgerAccount(1, self::CHF_ACCOUNT, 'CHF', CamtFixtureBuilder::IBAN, null), 'mode' => AccountModePolicy::MODE_RECONCILE],
            ['account' => new LedgerAccount(1, self::EUR_ACCOUNT, 'EUR', CamtFixtureBuilder::OTHER_IBAN, null), 'mode' => AccountModePolicy::MODE_RECONCILE],
            ['account' => new LedgerAccount(1, self::IMPORT_ACCOUNT, 'CHF', null, CamtFixtureBuilder::OTHER_ID), 'mode' => $importMode],
        ];
    }

    public function test_d63_1_package_with_statements_of_two_accounts_and_currencies_is_complete(): void
    {
        $chf = self::file([self::statement()]);
        $both = self::file([
            self::statement(['id' => 'STMT-CHF-2', 'seq' => '6', 'from' => '2026-03-02', 'to' => '2026-03-02', 'opening' => '540.00']),
            self::statement(['id' => 'STMT-EUR-1', 'iban' => CamtFixtureBuilder::OTHER_IBAN, 'currency' => 'EUR']),
        ]);

        $result = PackageCheck::check([0 => $chf, 1 => $both], self::accounts());

        $this->assertSame(PackageCheck::STATE_COMPLETE, $result['state']);
        $this->assertNull($result['reason']);
        $this->assertNull($result['reasonEntry']);
        $this->assertSame([
            0 => ['sha256' => hash('sha256', $chf), 'size' => strlen($chf), 'statements' => 1, 'outcome' => PackageCheck::OUTCOME_OK,
                'register' => [self::CHF_ACCOUNT], 'manualImport' => false],
            1 => ['sha256' => hash('sha256', $both), 'size' => strlen($both), 'statements' => 2, 'outcome' => PackageCheck::OUTCOME_OK,
                'register' => [self::CHF_ACCOUNT, self::EUR_ACCOUNT], 'manualImport' => false],
        ], $result['entries']);
    }

    public function test_d63_1_one_bad_file_makes_the_whole_package_incomplete_and_registers_nothing(): void
    {
        $good = self::file([self::statement()]);
        $broken = self::file([self::statement(['closing' => '999.00'])]);

        $result = PackageCheck::check([0 => $good, 1 => $broken], self::accounts());

        $this->assertSame(PackageCheck::STATE_INCOMPLETE, $result['state']);
        $this->assertSame(PackageCheck::STATEMENT_CHECKS_BLOCKING, $result['reason']);
        $this->assertSame(1, $result['reasonEntry']);
        $this->assertSame(PackageCheck::OUTCOME_OK, $result['entries'][0]['outcome']);
        $this->assertSame(PackageCheck::STATEMENT_CHECKS_BLOCKING, $result['entries'][1]['outcome']);
        $this->assertFalse(PackageCheck::registers($result), 'an incomplete package is no basis for reconciliation');
        $this->assertTrue(PackageCheck::registers(PackageCheck::check([0 => $good], self::accounts())));
    }

    public function test_d63_2_statement_of_an_unassigned_account_is_account_unknown(): void
    {
        $foreign = self::file([self::statement(['iban' => 'CH5604835012345678009'])]);

        $result = PackageCheck::check([0 => $foreign], self::accounts());

        $this->assertSame(PackageCheck::STATE_INCOMPLETE, $result['state']);
        $this->assertSame(PackageCheck::ACCOUNT_UNKNOWN, $result['reason']);
        $this->assertSame(0, $result['reasonEntry']);
        $this->assertStringNotContainsString('CH5604835012345678009', serialize($result), 'no account number in the result');
    }

    public function test_d63_2_known_account_number_in_another_currency_is_currency_mismatch(): void
    {
        $usd = self::file([self::statement(['currency' => 'USD'])]);

        $result = PackageCheck::check([0 => $usd], self::accounts());

        $this->assertSame(PackageCheck::STATE_INCOMPLETE, $result['state']);
        $this->assertSame(PackageCheck::CURRENCY_MISMATCH, $result['reason']);
    }

    public function test_d63_3_unparsable_file_makes_the_package_parse_failed_even_after_another_problem(): void
    {
        $foreign = self::file([self::statement(['iban' => 'CH5604835012345678009'])]);

        $result = PackageCheck::check([0 => $foreign, 1 => '<Document>not camt'], self::accounts());

        $this->assertSame(PackageCheck::STATE_PARSE_FAILED, $result['state']);
        $this->assertSame(PackageCheck::PARSE_FAILED, $result['reason']);
        $this->assertSame(1, $result['reasonEntry']);
        $this->assertSame(0, $result['entries'][1]['statements']);
        $this->assertSame([], $result['entries'][1]['register']);
    }

    public function test_d63_7_statement_of_an_import_mode_account_is_for_manual_import_only(): void
    {
        $import = self::file([self::statement(['otherId' => CamtFixtureBuilder::OTHER_ID])]);

        $result = PackageCheck::check([0 => $import], self::accounts());

        $this->assertSame(PackageCheck::STATE_COMPLETE, $result['state']);
        $this->assertSame([], $result['entries'][0]['register'], 'no registration for an import-mode account (§9)');
        $this->assertTrue($result['entries'][0]['manualImport']);
    }

    public function test_d63_f_account_without_a_mode_is_account_mode_unset(): void
    {
        $import = self::file([self::statement(['otherId' => CamtFixtureBuilder::OTHER_ID])]);

        $result = PackageCheck::check([0 => $import], self::accounts(AccountModePolicy::MODE_UNSET));

        $this->assertSame(PackageCheck::STATE_INCOMPLETE, $result['state']);
        $this->assertSame(PackageCheck::ACCOUNT_MODE_UNSET, $result['reason']);
    }

    public function test_statement_the_register_would_refuse_makes_the_package_incomplete(): void
    {
        $long = self::file([self::statement(['id' => str_repeat('L', StatementRegister::FIELD_LIMITS['statement_id'] + 1)])]);

        $result = PackageCheck::check([0 => $long], self::accounts());

        $this->assertSame(PackageCheck::STATE_INCOMPLETE, $result['state']);
        $this->assertSame(StatementRegister::REFUSED_FIELD_TOO_LONG, $result['reason']);
    }

    public function test_first_problem_in_entry_order_is_the_reason(): void
    {
        $usd = self::file([self::statement(['currency' => 'USD'])]);
        $foreign = self::file([self::statement(['iban' => 'CH5604835012345678009'])]);

        $result = PackageCheck::check([3 => $usd, 1 => $foreign], self::accounts());

        $this->assertSame(PackageCheck::ACCOUNT_UNKNOWN, $result['reason']);
        $this->assertSame(1, $result['reasonEntry']);
        $this->assertSame([1, 3], array_keys($result['entries']));
    }

    public function test_package_without_files_or_accounts_is_refused(): void
    {
        $empty = PackageCheck::check([], self::accounts());
        $this->assertSame([PackageCheck::STATE_INCOMPLETE, ContainerPolicy::EMPTY], [$empty['state'], $empty['reason']]);
        $result = PackageCheck::check([0 => self::file([self::statement()])], []);
        $this->assertSame(PackageCheck::ACCOUNT_UNKNOWN, $result['reason']);
    }
}
