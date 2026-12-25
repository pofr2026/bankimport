<?php

namespace BankImport\Tests\Unit;

use BankImport\Reconcile\LedgerAccount;
use BankImport\StatementAccount;
use BankImport\Tests\Support\CamtFixtureBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class StatementAccountTest extends TestCase
{
    private const IBAN = CamtFixtureBuilder::IBAN;
    private const OTHER_IBAN = CamtFixtureBuilder::OTHER_IBAN;

    public static function accounts(): array
    {
        $spaced = trim(chunk_split(self::IBAN, 4, ' '));
        return [
            'the same IBAN'                      => [self::IBAN, 'CHF', self::IBAN, null, null],
            'the same IBAN, written apart'       => [$spaced, 'CHF', self::IBAN, null, null],
            'an IBAN of a country not listed'    => ['MA64 0000 0000', 'CHF', 'MA6400000000', '4711', null],
            'another IBAN'                       => [self::OTHER_IBAN, 'CHF', self::IBAN, null, StatementAccount::OTHER_ACCOUNT],
            'another IBAN, other currency too'   => [self::OTHER_IBAN, 'EUR', self::IBAN, null, StatementAccount::OTHER_ACCOUNT],
            'the same IBAN, other currency'      => [self::IBAN, 'EUR', self::IBAN, null, StatementAccount::OTHER_CURRENCY],
            'the same IBAN, no currency in file' => [self::IBAN, '', self::IBAN, null, null],
            'number, no number in Dolibarr'      => ['4711', 'CHF', self::IBAN, null, null],
            'the same number'                    => ['4711', 'CHF', self::IBAN, '4711', null],
            'another number'                     => ['4712', 'CHF', self::IBAN, '4711', StatementAccount::OTHER_ACCOUNT],
            'IBAN missing in Dolibarr'           => [self::IBAN, 'CHF', null, '4711', null],
            'IBAN missing there, other currency' => [self::IBAN, 'EUR', null, null, StatementAccount::OTHER_CURRENCY],
            'no number in the file'              => ['', 'CHF', self::IBAN, null, null],
            'nothing in the file'                => ['', '', self::IBAN, null, null],
        ];
    }

    #[DataProvider('accounts')]
    public function test_another_account_or_currency_is_a_problem(string $number, string $currency, ?string $iban, ?string $ownNumber, ?string $problem): void
    {
        $account = new LedgerAccount(1, 7, 'CHF', $iban, $ownNumber);
        $this->assertSame($problem, StatementAccount::problem($number, $currency, $account));
        // The same in camt, whichever element holds the number.
        foreach (['IBAN' => '<IBAN>%s</IBAN>', 'Othr' => '<Othr><Id>%s</Id></Othr>'] as $element) {
            $amount = '<Amt' . ($currency === '' ? '' : ' Ccy="' . $currency . '"') . '>1.00</Amt>';
            $stmt = simplexml_load_string('<Stmt><Acct><Id>' . sprintf($element, $number) . '</Id></Acct><Ntry>' . $amount . '</Ntry></Stmt>');
            $this->assertSame($problem, StatementAccount::problemOfEntry($stmt, $stmt->Ntry, $account));
        }
    }

    public function test_an_entry_without_a_currency_has_that_of_the_statement(): void
    {
        $account = new LedgerAccount(1, 7, 'CHF', null, null);
        $stmt = simplexml_load_string('<Stmt><Acct><Ccy>EUR</Ccy></Acct><Ntry><Amt>1.00</Amt></Ntry><Ntry><Amt Ccy="CHF">1.00</Amt></Ntry></Stmt>');
        $this->assertSame(StatementAccount::OTHER_CURRENCY, StatementAccount::problemOfEntry($stmt, $stmt->Ntry[0], $account));
        $this->assertNull(StatementAccount::problemOfEntry($stmt, $stmt->Ntry[1], $account));
    }
}
