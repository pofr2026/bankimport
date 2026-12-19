<?php

namespace BankImport\Tests\Unit\Reconcile;

use BankImport\Reconcile\AccountMatch;
use BankImport\Reconcile\StatementChecks;
use BankImport\Tests\Support\CamtFixtureBuilder;
use BankImport\Tests\Support\MatchInputBuilder as B;
use PHPUnit\Framework\TestCase;

/**
 * Kontrola `account_match` (docs/specs/tryb-uzgadniaj.md §6, UZG-27, kryterium 2P-3): rachunek
 * i waluta z pliku wobec rachunku Dolibarra. Czysta klasa; dane rachunku Dolibarra podaje klej.
 */
class AccountMatchTest extends TestCase
{
    /** IBAN z CamtFixtureBuilder::IBAN zapisany tak, jak bywa wpisany w Dolibarrze. */
    private const IBAN_AS_TYPED = ' ch42 9999 9000 0000 0000 1 ';

    private static function ibanStatement(string $currency = 'CHF'): \BankImport\Reconcile\CanonicalStatement
    {
        return B::statement([], ['id' => 'S-1', 'currency' => $currency]);
    }

    private static function otherStatement(): \BankImport\Reconcile\CanonicalStatement
    {
        return B::statement([], ['id' => 'S-1', 'iban' => null, 'otherId' => CamtFixtureBuilder::OTHER_ID]);
    }

    /** @return array<string, mixed> */
    private static function record(string $status, string $detail, ?string $expected = null, ?string $actual = null): array
    {
        return ['check' => 'account_match', 'stmt' => 'S-1', 'status' => $status, 'ref' => null, 'expected' => $expected, 'actual' => $actual, 'detail' => $detail];
    }

    public function test_2p3_same_iban_in_another_notation_matches(): void
    {
        $record = AccountMatch::check(self::ibanStatement(), 'CHF', self::IBAN_AS_TYPED, null);

        $this->assertSame(self::record(StatementChecks::STATUS_OK, ''), $record);
        $this->assertFalse(StatementChecks::isBlocking([$record]));
    }

    public function test_2p3_same_other_identifier_in_another_notation_matches(): void
    {
        $record = AccountMatch::check(self::otherStatement(), 'CHF', null, ' rachunek-fikcyjny ');

        $this->assertSame(self::record(StatementChecks::STATUS_OK, ''), $record);
    }

    public function test_2p3_iban_with_any_separator_matches_but_the_other_identifier_keeps_its_punctuation(): void
    {
        // Alfabet IBAN to tylko litery i cyfry, więc kreski i kropki są wyłącznie zapisem;
        // numer `Othr/Id` jest dowolnym tekstem, w którym znaki interpunkcyjne mogą coś znaczyć.
        $this->assertSame(self::record('ok', ''), AccountMatch::check(self::ibanStatement(), 'CHF', 'CH42-9999.9000-0000-0000-1', null));
        $this->assertSame(
            self::record('mismatch', AccountMatch::DETAIL_ACCOUNT_ID_MISMATCH),
            AccountMatch::check(self::otherStatement(), 'CHF', null, 'RACHUNEK.FIKCYJNY')
        );
    }

    public function test_2p3_file_side_notation_is_normalized_too(): void
    {
        $iban = B::statement([], ['id' => 'S-1', 'iban' => 'ch42 9999 9000 0000 0000 1']);
        $other = B::statement([], ['id' => 'S-1', 'iban' => null, 'otherId' => 'rachunek-fikcyjny']);

        $this->assertSame(self::record('ok', ''), AccountMatch::check($iban, 'CHF', CamtFixtureBuilder::IBAN, null));
        $this->assertSame(self::record('ok', ''), AccountMatch::check($other, 'CHF', null, CamtFixtureBuilder::OTHER_ID));
    }

    /** @return array<string, array{0: \BankImport\Reconcile\CanonicalStatement, 1: string, 2: ?string, 3: ?string, 4: array<string, mixed>}> */
    public static function blocked(): array
    {
        $iban = self::ibanStatement();
        $other = self::otherStatement();
        $none = B::statement([], ['id' => 'S-1', 'iban' => null]);
        return [
            'inny IBAN'                         => [$iban, 'CHF', CamtFixtureBuilder::OTHER_IBAN, null, self::record('mismatch', AccountMatch::DETAIL_ACCOUNT_ID_MISMATCH)],
            'inny numer Othr'                   => [$other, 'CHF', null, CamtFixtureBuilder::SECOND_OTHER_ID, self::record('mismatch', AccountMatch::DETAIL_ACCOUNT_ID_MISMATCH)],
            'inna waluta'                       => [$iban, 'EUR', CamtFixtureBuilder::IBAN, null, self::record('mismatch', AccountMatch::DETAIL_CURRENCY_MISMATCH, 'EUR', 'CHF')],
            'plik bez identyfikatora'           => [$none, 'CHF', CamtFixtureBuilder::IBAN, CamtFixtureBuilder::OTHER_ID, self::record('mismatch', AccountMatch::DETAIL_FILE_ACCOUNT_ID_MISSING)],
            'Dolibarr bez IBAN'                 => [$iban, 'CHF', null, CamtFixtureBuilder::OTHER_ID, self::record('mismatch', AccountMatch::DETAIL_LEDGER_ACCOUNT_ID_MISSING)],
            'Dolibarr z IBAN pustym'            => [$iban, 'CHF', "  \t", null, self::record('mismatch', AccountMatch::DETAIL_LEDGER_ACCOUNT_ID_MISSING)],
            'Dolibarr bez numeru rachunku'      => [$other, 'CHF', CamtFixtureBuilder::IBAN, null, self::record('mismatch', AccountMatch::DETAIL_LEDGER_ACCOUNT_ID_MISSING)],
            'Dolibarr z numerem pustym'         => [$other, 'CHF', CamtFixtureBuilder::IBAN, " \t", self::record('mismatch', AccountMatch::DETAIL_LEDGER_ACCOUNT_ID_MISSING)],
            'identyfikator przed walutą'        => [$iban, 'EUR', CamtFixtureBuilder::OTHER_IBAN, null, self::record('mismatch', AccountMatch::DETAIL_ACCOUNT_ID_MISMATCH)],
        ];
    }

    /** @param array<string, mixed> $expected */
    #[\PHPUnit\Framework\Attributes\DataProvider('blocked')]
    public function test_2p3_mismatch_or_missing_identifier_blocks_with_a_named_reason(
        \BankImport\Reconcile\CanonicalStatement $statement,
        string $ledgerCurrency,
        ?string $ledgerIban,
        ?string $ledgerAccountNumber,
        array $expected
    ): void {
        $record = AccountMatch::check($statement, $ledgerCurrency, $ledgerIban, $ledgerAccountNumber);

        $this->assertSame($expected, $record);
        $this->assertTrue(StatementChecks::isBlocking([$record]));
    }

    public function test_2p3_record_never_carries_an_account_identifier(): void
    {
        $records = [
            AccountMatch::check(self::ibanStatement(), 'CHF', CamtFixtureBuilder::OTHER_IBAN, null),
            AccountMatch::check(self::otherStatement(), 'CHF', null, CamtFixtureBuilder::SECOND_OTHER_ID),
            AccountMatch::check(self::ibanStatement(), 'CHF', self::IBAN_AS_TYPED, null),
        ];

        $exported = (string) json_encode($records);
        foreach ([CamtFixtureBuilder::IBAN, CamtFixtureBuilder::OTHER_IBAN, CamtFixtureBuilder::OTHER_ID, CamtFixtureBuilder::SECOND_OTHER_ID, '9999'] as $identifier) {
            $this->assertStringNotContainsString($identifier, $exported);
        }
    }

    public function test_2p3_record_has_the_shape_of_the_other_statement_checks(): void
    {
        $record = AccountMatch::check(self::ibanStatement(), 'CHF', CamtFixtureBuilder::IBAN, null);

        $this->assertSame(array_keys(StatementChecks::run(self::ibanStatement())[0]), array_keys($record));
        $this->assertContains($record['check'], StatementChecks::BLOCKING_CHECKS);
    }
}
