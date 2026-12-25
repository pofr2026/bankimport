<?php

namespace BankImport\Tests\Unit\Reconcile;

use BankImport\Reconcile\BankPositions;
use BankImport\Reconcile\BankTransactionCode;
use BankImport\Reconcile\CamtParser;
use BankImport\Reconcile\CanonicalHash;
use BankImport\Reconcile\CanonicalStatement;
use BankImport\Reconcile\CounterpartyAccount;
use BankImport\Reconcile\EntryIdentity;
use BankImport\AccountModeStore;
use BankImport\Reconcile\AccountModePolicy;
use BankImport\Reconcile\LedgerAccount;
use BankImport\Reconcile\ReadContract;
use BankImport\Reconcile\ReconcileOutcome;
use BankImport\Reconcile\ReconcileService;
use BankImport\Reconcile\StatementFingerprint;
use BankImport\Tests\Support\CamtFixtureBuilder;
use BankImport\Tests\Support\InMemoryLedger;
use BankImport\Tests\Support\MatchInputBuilder as B;
use PHPUnit\Framework\TestCase;

/**
 * H2-W1 (docs/specs/tryb-uzgadniaj.md §35): rachunek kontrahenta (`RltdPties/{Dbtr|Cdtr}Acct/Id`, IBAN
 * albo `Othr/Id`) i kod operacji (`BkTxCd`) w modelu tylko w pamięci — poza toArray(), zrzutami,
 * tożsamościami, odciskami i skrótami treści — pozycje banku z tymi faktami i kontrakt odczytu dla
 * innych modułów. Wszystkie numery, nazwy i kody fikcyjne.
 */
final class CounterpartyHintsTest extends TestCase
{
    private const PAYER_IBAN = CamtFixtureBuilder::OTHER_IBAN;
    private const SUPPLIER_IBAN = 'CH8599999000000000003';
    /** Ten sam numer z błędną sumą kontrolną (jak w starszych fiksturach tekstów). */
    private const BAD_CHECKSUM_IBAN = 'CH8399999000000000003';
    private const OTHER_ID = 'FIKTIV-KONTO-4711';
    private const PROPRIETARY = 'FIKTIV-PRTRY-77';
    private const ISSUER = 'FIKTIVBANK';
    private const PROPRIETARY_CODE = '<Prtry><Cd>' . self::PROPRIETARY . '</Cd><Issr>' . self::ISSUER . '</Issr></Prtry>';
    private const DOMAIN_CODE = '<Domn><Cd>PMNT</Cd><Fmly><Cd>ICDT</Cd><SubFmlyCd>ESCT</SubFmlyCd></Fmly></Domn>';

    /** Pola kontraktu pozycji w wersji 1, w tej kolejności (§35.1). */
    private const CONTRACT_FIELDS = [
        'bankIdentity', 'level', 'amountMinor', 'currency', 'bookingDate', 'counterpartyName', 'remittanceText',
        'counterpartyAccount', 'bankTransactionCode', 'ledgerLineIds', 'pairState',
    ];

    /** @param list<array<string, mixed>> $entries */
    private static function file(array $entries, string $version = '08'): string
    {
        return (new CamtFixtureBuilder('camt.053', $version))->statement([
            'id' => 'STMT-H2-03', 'seq' => '1', 'from' => '2026-03-01', 'to' => '2026-03-31', 'entries' => $entries,
        ])->toXml();
    }

    private static function statement(string $xml): CanonicalStatement
    {
        $result = CamtParser::parse($xml);
        self::assertSame([], $result->errors);
        return $result->document->statements[0];
    }

    /** @param array<string, mixed> $o */
    private static function credit(string $amount, array $o = []): array
    {
        return $o + ['amount' => $amount, 'cd' => 'CRDT', 'bookingDate' => '2026-03-10'];
    }

    /** @param array<string, mixed> $o */
    private static function detail(string $amount, array $o = []): array
    {
        return $o + ['amount' => $amount, 'cd' => 'CRDT'];
    }

    private static function account(?CounterpartyAccount $account): ?array
    {
        return $account === null ? null : $account->toArray();
    }

    public function test_h2w1_1_counterparty_account_follows_the_direction(): void
    {
        $both = ['debtor' => 'Fikcja Zahler AG', 'debtorIban' => self::PAYER_IBAN, 'creditor' => 'Fikcja Empfänger AG', 'creditorIban' => self::SUPPLIER_IBAN];
        $s = self::statement(self::file([
            self::credit('100.00', ['details' => [self::detail('100.00', $both)]]),
            ['amount' => '50.00', 'cd' => 'DBIT', 'bookingDate' => '2026-03-11', 'details' => [self::detail('50.00', ['cd' => 'DBIT'] + $both)]],
            // Kierunek szczegółu ma pierwszeństwo przed kierunkiem wpisu (jak nazwa kontrahenta).
            self::credit('20.00', ['details' => [self::detail('20.00', ['cd' => 'DBIT'] + $both)]]),
            // Kierunek wpisu, gdy szczegół go nie podaje.
            ['amount' => '30.00', 'cd' => 'DBIT', 'bookingDate' => '2026-03-12', 'details' => [['amount' => '30.00'] + $both]],
        ]));

        $this->assertSame(['iban' => self::PAYER_IBAN, 'otherId' => null], self::account($s->entries[0]->details[0]->counterpartyAccount));
        $this->assertSame(['iban' => self::SUPPLIER_IBAN, 'otherId' => null], self::account($s->entries[1]->details[0]->counterpartyAccount));
        $this->assertSame(['iban' => self::SUPPLIER_IBAN, 'otherId' => null], self::account($s->entries[2]->details[0]->counterpartyAccount));
        $this->assertSame(['iban' => self::SUPPLIER_IBAN, 'otherId' => null], self::account($s->entries[3]->details[0]->counterpartyAccount));
        $this->assertSame(
            ['Fikcja Zahler AG', 'Fikcja Empfänger AG', 'Fikcja Empfänger AG', 'Fikcja Empfänger AG'],
            array_map(static fn($entry): string => $entry->details[0]->counterpartyName, $s->entries),
            'the name follows the same direction (§41)'
        );
    }

    public function test_h2w1_1_other_id_and_canonical_iban(): void
    {
        $s = self::statement(self::file([
            self::credit('10.00', ['details' => [self::detail('10.00', ['debtorOtherId' => ' ' . self::OTHER_ID . ' '])]]),
            self::credit('11.00', ['details' => [self::detail('11.00', ['debtorIban' => 'ch15 9999 9000 0000 0000 2'])]]),
        ]));

        $this->assertSame(['iban' => null, 'otherId' => self::OTHER_ID], self::account($s->entries[0]->details[0]->counterpartyAccount));
        $this->assertSame(['iban' => self::PAYER_IBAN, 'otherId' => null], self::account($s->entries[1]->details[0]->counterpartyAccount));
    }

    public function test_h2w1_1_missing_or_invalid_accounts_are_null_without_file_errors(): void
    {
        $s = self::statement(self::file([
            self::credit('10.00', ['details' => [self::detail('10.00', ['debtorIban' => 'KEIN-IBAN'])]]),
            self::credit('11.00', ['details' => [self::detail('11.00', ['debtorOtherId' => str_repeat('9', 35)])]]),
            self::credit('12.00', ['details' => [self::detail('12.00')]]),
            self::credit('13.00', ['details' => [self::detail('13.00', ['debtor' => 'Fikcja Ohne Konto'])]]),
            // Rachunek tylko po drugiej stronie: uznanie czyta rachunek płatnika, którego nie ma.
            self::credit('14.00', ['details' => [self::detail('14.00', ['creditorIban' => self::SUPPLIER_IBAN])]]),
            self::credit('15.00'),
            self::credit('16.00', ['details' => [self::detail('16.00', ['debtorIban' => self::BAD_CHECKSUM_IBAN])]]),
        ]));

        foreach ([0, 1, 2, 3, 4, 6] as $entry) {
            $this->assertNull($s->entries[$entry]->details[0]->counterpartyAccount, 'entry ' . $entry);
        }
        $this->assertSame([], $s->entries[5]->details);
        $this->assertNull(CounterpartyAccount::fromFile(null, null));
        $this->assertNull(CounterpartyAccount::fromFile('', '  '));
    }

    public function test_h2w1_2_bank_transaction_codes_of_entries_and_details(): void
    {
        foreach (['04', '08'] as $version) {
            $s = self::statement(self::file([
                self::credit('10.00'),
                self::credit('11.00', ['bkTxCd' => self::PROPRIETARY_CODE]),
                self::credit('12.00', ['bkTxCd' => self::DOMAIN_CODE . self::PROPRIETARY_CODE]),
                self::credit('13.00', ['bkTxCd' => null, 'details' => [self::detail('13.00', ['bkTxCd' => self::DOMAIN_CODE])]]),
                // Pole dłuższe niż typ ISO (Max4Text) jest pomijane, reszta zostaje.
                self::credit('14.00', ['bkTxCd' => '<Domn><Cd>PMNTX</Cd><Fmly><Cd>RCDT</Cd><SubFmlyCd>OTHR</SubFmlyCd></Fmly></Domn>']),
                self::credit('15.00', ['bkTxCd' => '<Prtry><Cd>' . str_repeat('P', 36) . '</Cd></Prtry>']),
            ], $version));

            $code = static fn(?BankTransactionCode $c): ?array => $c === null ? null : $c->toArray();
            $this->assertSame(
                ['domain' => 'PMNT', 'family' => 'RCDT', 'subFamily' => 'OTHR', 'proprietary' => null, 'proprietaryIssuer' => null],
                $code($s->entries[0]->bankTransactionCode),
                $version
            );
            $this->assertSame(
                ['domain' => null, 'family' => null, 'subFamily' => null, 'proprietary' => self::PROPRIETARY, 'proprietaryIssuer' => self::ISSUER],
                $code($s->entries[1]->bankTransactionCode)
            );
            $this->assertSame(
                ['domain' => 'PMNT', 'family' => 'ICDT', 'subFamily' => 'ESCT', 'proprietary' => self::PROPRIETARY, 'proprietaryIssuer' => self::ISSUER],
                $code($s->entries[2]->bankTransactionCode)
            );
            $this->assertNull($s->entries[3]->bankTransactionCode, 'entry without BkTxCd');
            $this->assertSame('ESCT', $s->entries[3]->details[0]->bankTransactionCode->subFamily);
            $this->assertSame([null, 'RCDT', 'OTHR'], [
                $s->entries[4]->bankTransactionCode->domain, $s->entries[4]->bankTransactionCode->family, $s->entries[4]->bankTransactionCode->subFamily,
            ]);
            $this->assertNull($s->entries[5]->bankTransactionCode, 'the only field is too long');
        }
    }

    public function test_h2w1_3_new_fields_stay_out_of_every_dump(): void
    {
        $xml = self::file([
            self::credit('100.00', ['bkTxCd' => self::PROPRIETARY_CODE, 'details' => [
                self::detail('60.00', ['debtorIban' => self::PAYER_IBAN, 'bkTxCd' => self::PROPRIETARY_CODE]),
                self::detail('40.00', ['debtorOtherId' => self::OTHER_ID]),
            ]]),
        ]);
        $result = CamtParser::parse($xml);
        $statement = $result->document->statements[0];
        $entry = $statement->entries[0];
        $detail = $entry->details[0];
        $this->assertNotNull($detail->counterpartyAccount);
        $this->assertNotNull($entry->bankTransactionCode);

        ob_start();
        var_dump($result, $statement, $entry, $detail, $detail->counterpartyAccount, $detail->bankTransactionCode, $entry->bankTransactionCode);
        $varDump = (string) ob_get_clean();
        $dumps = [
            'json document' => json_encode($result->document->toArray()),
            'json result'   => json_encode($result->toArray()),
            'json entry'    => json_encode($entry),
            'json detail'   => json_encode($detail),
            'json account'  => json_encode($detail->counterpartyAccount),
            'json code'     => json_encode($detail->bankTransactionCode),
            'print_r'       => print_r([$result, $result->document, $statement, $entry, $detail, $detail->counterpartyAccount, $detail->bankTransactionCode, $entry->bankTransactionCode], true),
            'var_dump'      => $varDump,
            'var_export'    => var_export($statement->toArray(), true),
        ];
        foreach ($dumps as $where => $dump) {
            foreach ([substr(self::PAYER_IBAN, 4), self::OTHER_ID, self::PROPRIETARY, self::ISSUER] as $secret) {
                $this->assertFalse(strpos((string) $dump, $secret) !== false, $where . ': ' . $secret);
            }
        }
        foreach (['counterpartyAccount', 'bankTransactionCode'] as $field) {
            $this->assertArrayNotHasKey($field, $detail->toArray());
            $this->assertArrayNotHasKey($field, $entry->toArray());
        }
    }

    public function test_h2w1_4_identities_hashes_and_outcome_do_not_depend_on_the_new_fields(): void
    {
        $file = static fn(array $first, array $second, ?string $code): string => self::file([
            self::credit('100.00', ['ref' => 'BANK-REF-H2', 'bkTxCd' => $code, 'details' => [self::detail('60.00', $first), self::detail('40.00', $second)]]),
            self::credit('25.00', ['bkTxCd' => $code, 'details' => [self::detail('25.00', $first)]]),
        ]);
        $a = $file(['debtorIban' => self::PAYER_IBAN, 'bkTxCd' => self::DOMAIN_CODE], ['debtorOtherId' => self::OTHER_ID], CamtFixtureBuilder::DEFAULT_BANK_TRANSACTION_CODE);
        $b = $file(['debtorIban' => self::SUPPLIER_IBAN], ['debtorOtherId' => 'FIKTIV-ANDERS-1', 'bkTxCd' => self::PROPRIETARY_CODE], self::PROPRIETARY_CODE);
        $this->assertNotSame($a, $b);
        $sa = self::statement($a);
        $sb = self::statement($b);

        $this->assertSame(EntryIdentity::forStatement('1', $sa), EntryIdentity::forStatement('1', $sb));
        $this->assertEquals(StatementFingerprint::of('1', $sa), StatementFingerprint::of('1', $sb));
        $this->assertSame(CanonicalHash::of($sa->toArray()), CanonicalHash::of($sb->toArray()));
        foreach ([0, 1] as $i) {
            $this->assertSame(BankPositions::detailHash($sa->entries[0]->details[$i]), BankPositions::detailHash($sb->entries[0]->details[$i]));
        }
        $this->assertNotEquals($sa->entries[0]->details[0]->counterpartyAccount, $sb->entries[0]->details[0]->counterpartyAccount);

        $account = new LedgerAccount(B::ENTITY, B::ACCOUNT_ID, B::CURRENCY, CamtFixtureBuilder::IBAN, null);
        $ledger = static fn(): InMemoryLedger => new InMemoryLedger([B::line(11, 2500, '2026-03-10')], 0);
        $this->assertSame(
            json_encode(ReconcileService::run($account, $ledger(), [$a], [])->toArray()),
            json_encode(ReconcileService::run($account, $ledger(), [$b], [])->toArray())
        );
    }

    public function test_h2w1_5_positions_carry_the_account_and_the_code(): void
    {
        $s = self::statement(self::file([
            self::credit('100.00', ['details' => [self::detail('100.00', ['debtorIban' => self::PAYER_IBAN])]]),
            self::credit('300.00', ['bkTxCd' => self::DOMAIN_CODE, 'details' => [
                self::detail('100.00', ['debtorIban' => self::PAYER_IBAN]),
                self::detail('200.00', ['debtorOtherId' => self::OTHER_ID, 'bkTxCd' => self::PROPRIETARY_CODE]),
            ]]),
            self::credit('200.00', ['details' => [
                self::detail('120.00', ['debtorIban' => self::PAYER_IBAN]),
                self::detail('50.00'),
                self::detail('30.00', ['debtorIban' => 'ch15 9999 9000 0000 0000 2']),
            ]]),
        ]));
        $positions = BankPositions::of('1', 'CHF', [['file' => 1, 'statementIndex' => 0, 'statement' => $s]]);
        $ids = EntryIdentity::forStatement('1', $s);
        $facts = static function (string $identity) use ($positions): array {
            $f = $positions->facts($identity);
            return [self::account($f['counterpartyAccount']), $f['bankTransactionCode'] === null ? null : $f['bankTransactionCode']->toArray()];
        };
        $payer = ['iban' => self::PAYER_IBAN, 'otherId' => null];
        $other = ['iban' => null, 'otherId' => self::OTHER_ID];
        $default = ['domain' => 'PMNT', 'family' => 'RCDT', 'subFamily' => 'OTHR', 'proprietary' => null, 'proprietaryIssuer' => null];
        $domain = ['domain' => 'PMNT', 'family' => 'ICDT', 'subFamily' => 'ESCT', 'proprietary' => null, 'proprietaryIssuer' => null];
        $proprietary = ['domain' => null, 'family' => null, 'subFamily' => null, 'proprietary' => self::PROPRIETARY, 'proprietaryIssuer' => self::ISSUER];

        $this->assertSame([$payer, $default], $facts($ids[0]['entry']), 'one detail: its account');
        $this->assertSame([null, $domain], $facts($ids[1]['entry']), 'batch with different accounts: none for the entry');
        $this->assertSame([$payer, $domain], $facts($ids[1]['details'][0]), 'detail without a code: the entry code');
        $this->assertSame([$other, $proprietary], $facts($ids[1]['details'][1]), 'detail with its own code');
        $this->assertSame([$payer, $default], $facts($ids[2]['entry']), 'batch with one account (any spelling): that account');
        $this->assertSame([null, $default], $facts($ids[2]['details'][1]));
        $this->assertSame(['name' => '', 'text' => ''], $positions->description($ids[2]['details'][1]), 'description unchanged');
        $this->assertNull($positions->facts('unknown'));
    }

    public function test_h2w1_5_details_linked_from_camt054_carry_their_account_and_code(): void
    {
        $statement = self::file([self::credit('100.00', ['ref' => 'BANK-REF-1', 'batch' => '2'])]);
        $notification = (new CamtFixtureBuilder('camt.054'))->statement([
            'id' => 'NTF-H2', 'entries' => [self::credit('100.00', ['ref' => 'BANK-REF-1', 'details' => [
                self::detail('60.00', ['e2e' => 'E2E-1', 'debtorIban' => self::PAYER_IBAN, 'bkTxCd' => self::PROPRIETARY_CODE]),
                self::detail('40.00', ['e2e' => 'E2E-2', 'debtorOtherId' => self::OTHER_ID]),
            ]])],
        ])->toXml();
        $account = new LedgerAccount(B::ENTITY, B::ACCOUNT_ID, B::CURRENCY, CamtFixtureBuilder::IBAN, null);

        $outcome = ReconcileService::run($account, new InMemoryLedger([B::line(11, 6000, '2026-03-10')], 10000), [$statement, $notification], []);
        $contract = ReadContract::of($outcome);

        $this->assertSame(['NTF-H2'], array_column($outcome->link['linked'], 'notificationId'));
        $details = array_values(array_filter($contract['positions'], static fn(array $p): bool => $p['level'] === 'detail'));
        $this->assertSame([['iban' => self::PAYER_IBAN, 'otherId' => null], ['iban' => null, 'otherId' => self::OTHER_ID]], array_column($details, 'counterpartyAccount'));
        $this->assertSame([self::PROPRIETARY, 'OTHR'], [$details[0]['bankTransactionCode']['proprietary'], $details[1]['bankTransactionCode']['subFamily']]);
        $this->assertSame([[11], []], array_column($details, 'ledgerLineIds'));
    }

    public function test_h2w1_6_read_contract(): void
    {
        $xml = self::file([
            self::credit('100.00', ['details' => [self::detail('100.00', ['debtor' => 'Fikcja Kunde AG', 'debtorIban' => self::PAYER_IBAN, 'rmtInf' => '<Ustrd>Rechnung FA-0301</Ustrd>'])]]),
            self::credit('7.00'),
        ]);
        $account = new LedgerAccount(B::ENTITY, B::ACCOUNT_ID, B::CURRENCY, CamtFixtureBuilder::IBAN, null);
        $outcome = ReconcileService::run($account, new InMemoryLedger([B::line(11, 10000, '2026-03-10')], 0), [$xml], []);

        $contract = ReadContract::of($outcome);

        $this->assertSame(1, ReadContract::VERSION);
        // §36 (H2b-1): pola dopisane później idą po polach wersji 1; te nie zmieniają nazw, kolejności ani wartości.
        $this->assertSame(['contractVersion', 'refusal', 'positions'], array_slice(array_keys($contract), 0, 3));
        $this->assertSame([ReadContract::VERSION, null], [$contract['contractVersion'], $contract['refusal']]);
        $this->assertCount(2, $contract['positions']);
        foreach ($contract['positions'] as $position) {
            $this->assertSame(self::CONTRACT_FIELDS, array_slice(array_keys($position), 0, count(self::CONTRACT_FIELDS)));
        }
        $v1 = static fn(array $position): array => array_slice($position, 0, count(self::CONTRACT_FIELDS));
        [$paired, $missing] = array_map($v1, $contract['positions']);
        $this->assertSame([
            'bankIdentity'        => EntryIdentity::forStatement((string) B::ACCOUNT_ID, self::statement($xml))[0]['entry'],
            'level'               => 'entry',
            'amountMinor'         => 10000,
            'currency'            => 'CHF',
            'bookingDate'         => '2026-03-10',
            'counterpartyName'    => 'Fikcja Kunde AG',
            'remittanceText'      => 'Rechnung FA-0301',
            'counterpartyAccount' => ['iban' => self::PAYER_IBAN, 'otherId' => null],
            'bankTransactionCode' => ['domain' => 'PMNT', 'family' => 'RCDT', 'subFamily' => 'OTHR', 'proprietary' => null, 'proprietaryIssuer' => null],
            'ledgerLineIds'       => [11],
            'pairState'           => 'proposed',
        ], $paired);
        $this->assertSame([[], null, null], [$missing['ledgerLineIds'], $missing['pairState'], $missing['counterpartyAccount']]);

        $envelope = static fn(array $contract): array => array_slice($contract, 0, 3);
        $this->assertSame(
            ['contractVersion' => ReadContract::VERSION, 'refusal' => AccountModePolicy::NOT_RECONCILE_MODE, 'positions' => []],
            $envelope(ReadContract::of(ReconcileOutcome::refused(AccountModePolicy::NOT_RECONCILE_MODE)))
        );
        $this->assertSame(
            ['contractVersion' => ReadContract::VERSION, 'refusal' => AccountModeStore::ACCOUNT_UNAVAILABLE, 'positions' => []],
            $envelope(ReadContract::refused(AccountModeStore::ACCOUNT_UNAVAILABLE))
        );
        $this->assertSame(['contractVersion' => ReadContract::VERSION, 'refusal' => null, 'positions' => []], $envelope(ReadContract::withoutPositions()));
    }
}
