<?php

namespace BankImport\Tests\Unit\Reconcile;

use BankImport\Reconcile\CamtParser;
use BankImport\Reconcile\CanonicalDocument;
use BankImport\Tests\Support\CamtFixtureBuilder;
use PHPUnit\Framework\TestCase;

/**
 * CamtParser → model kanoniczny (docs/specs/tryb-uzgadniaj.md §12.2), ścieżka poprawnych
 * plików: kryteria UZG-10 do UZG-13, UZG-17, UZG-18. Błędy i niezaufany XML: CamtParserRejectionTest.
 */
class CamtParserTest extends TestCase
{
    /** @return list<array<string, mixed>> */
    private static function mixedEntries(): array
    {
        return [
            ['amount' => '120.00', 'cd' => 'CRDT', 'bookingDate' => '2026-01-05', 'valueDate' => '2026-01-06',
                'ref' => 'BANKREF-0001', 'ntryRef' => 'N-1',
                'details' => [['amount' => '120.00', 'e2e' => 'E2E-0001', 'txId' => 'TX-0001']]],
            ['amount' => '5.00', 'cd' => 'DBIT', 'bookingDate' => '2026-01-07', 'ref' => 'BANKREF-0002'],
            ['amount' => '300.00', 'cd' => 'DBIT', 'bookingDate' => '2026-01-10', 'ref' => 'BANKREF-0003', 'batch' => '3',
                'details' => [
                    ['amount' => '100.00', 'ref' => 'DREF-1', 'e2e' => 'E2E-A'],
                    ['amount' => '150.00', 'ref' => 'DREF-2', 'e2e' => 'E2E-B'],
                    ['amount' => '50.00', 'cd' => 'DBIT', 'e2e' => 'NOTPROVIDED'],
                ]],
            ['amount' => '40.00', 'cd' => 'CRDT', 'bookingDate' => '2026-01-12', 'ref' => 'BANKREF-0004',
                'reversal' => true, 'status' => 'PDNG'],
        ];
    }

    private static function parseOk(string $xml): CanonicalDocument
    {
        $result = CamtParser::parse($xml);
        self::assertSame([], $result->errors);
        self::assertInstanceOf(CanonicalDocument::class, $result->document);
        return $result->document;
    }

    private static function statementXml(string $type, string $version): string
    {
        return (new CamtFixtureBuilder($type, $version))->statement([
            'id' => 'STMT-2026-01', 'seq' => '7', 'legalSeq' => '1', 'from' => '2026-01-01', 'to' => '2026-01-31',
            'opening' => '1000.00', 'entries' => self::mixedEntries(),
        ])->toXml();
    }

    public function test_camt053_statement_header_balances_and_summary_are_read(): void
    {
        $document = self::parseOk(self::statementXml('camt.053', '08'));

        $this->assertSame('camt.053', $document->messageType);
        $this->assertSame('08', $document->version);
        $this->assertSame('MSG-FIKCYJNY-1', $document->messageId);
        $this->assertSame('2026-02-01T06:00:00', $document->creationDateTime);
        $this->assertCount(1, $document->statements);

        $statement = $document->statements[0];
        $this->assertSame('STMT-2026-01', $statement->statementId);
        $this->assertSame('7', $statement->electronicSeqNb);
        $this->assertSame('1', $statement->legalSeqNb);
        $this->assertSame(CamtFixtureBuilder::IBAN, $statement->accountIban);
        $this->assertSame('CHF', $statement->accountCurrency);
        $this->assertSame('2026-01-01', $statement->dateFrom);
        $this->assertSame('2026-01-31', $statement->dateTo);
        $this->assertSame(100000, $statement->openingBalanceMinor);
        // 1000.00 + 120.00 − 5.00 − 300.00; wpis PDNG (40.00) nie wchodzi do salda księgowego.
        $this->assertSame(81500, $statement->closingBalanceMinor);

        $this->assertSame(
            ['entryCount' => 4, 'creditCount' => 2, 'creditSumMinor' => 16000, 'debitCount' => 2, 'debitSumMinor' => 30500, 'netMinor' => -14500],
            $statement->summary->toArray()
        );
    }

    public function test_entry_fields_sign_dates_and_flags_are_read(): void
    {
        $entries = self::parseOk(self::statementXml('camt.053', '08'))->statements[0]->entries;

        $this->assertCount(4, $entries);
        $this->assertSame([0, 1, 2, 3], array_map(static fn($e) => $e->entryIndex, $entries));
        $this->assertSame([12000, -500, -30000, 4000], array_map(static fn($e) => $e->amountMinor, $entries));
        $this->assertSame(['CRDT', 'DBIT', 'DBIT', 'CRDT'], array_map(static fn($e) => $e->creditDebit, $entries));

        $first = $entries[0];
        $this->assertSame('N-1', $first->ntryRef);
        $this->assertSame('BANKREF-0001', $first->acctSvcrRef);
        $this->assertSame('CHF', $first->currency);
        $this->assertSame('2026-01-05', $first->bookingDate);
        $this->assertSame('2026-01-06', $first->valueDate);
        $this->assertFalse($first->reversal);
        $this->assertNull($first->batchCount);

        $this->assertNull($entries[1]->valueDate);
        $this->assertNull($entries[1]->ntryRef);
        $this->assertSame([], $entries[1]->details);
        $this->assertSame(3, $entries[2]->batchCount);
        // RvslInd jest tylko zapisywany; znak wynika wyłącznie z CdtDbtInd.
        $this->assertTrue($entries[3]->reversal);
        $this->assertSame(4000, $entries[3]->amountMinor);
    }

    public function test_uzg13_three_tx_details_give_three_details_nothing_is_merged(): void
    {
        $details = self::parseOk(self::statementXml('camt.053', '08'))->statements[0]->entries[2]->details;

        $this->assertCount(3, $details);
        $this->assertSame([0, 1, 2], array_map(static fn($d) => $d->detailIndex, $details));
        // Znak szczegółu z własnego CdtDbtInd, a gdy go brak, z wpisu (tu: DBIT).
        $this->assertSame([-10000, -15000, -5000], array_map(static fn($d) => $d->amountMinor, $details));
        $this->assertSame(['DREF-1', 'DREF-2', null], array_map(static fn($d) => $d->acctSvcrRef, $details));
        $this->assertSame(['E2E-A', 'E2E-B', 'NOTPROVIDED'], array_map(static fn($d) => $d->endToEndId, $details));
        $this->assertSame(['CHF', 'CHF', 'CHF'], array_map(static fn($d) => $d->currency, $details));
    }

    public function test_detail_identifiers_and_missing_amount(): void
    {
        $xml = (new CamtFixtureBuilder('camt.053', '08'))->statement([
            'opening' => '0.00',
            'entries' => [['amount' => '10.00', 'cd' => 'CRDT', 'details' => [
                ['e2e' => 'E2E-9', 'txId' => 'TX-9', 'uetr' => '00000000-0000-4000-8000-000000000001', 'ref' => 'DREF-9'],
            ]]],
        ])->toXml();

        $detail = self::parseOk($xml)->statements[0]->entries[0]->details[0];

        $this->assertNull($detail->amountMinor);
        $this->assertSame('CHF', $detail->currency);
        $this->assertSame('DREF-9', $detail->acctSvcrRef);
        $this->assertSame('E2E-9', $detail->endToEndId);
        $this->assertSame('TX-9', $detail->txId);
        $this->assertSame('00000000-0000-4000-8000-000000000001', $detail->uetr);
        // §12.5: bez decyzji właściciela pola referencji strukturalnej zostają puste.
        $this->assertNull($detail->structuredRef);
        $this->assertNull($detail->structuredRefType);
        $this->assertNull($detail->invoiceRefToken);
    }

    public function test_uzg10_camt053_versions_04_and_08_give_equal_model_except_version(): void
    {
        $v04 = self::parseOk(self::statementXml('camt.053', '04'))->toArray();
        $v08 = self::parseOk(self::statementXml('camt.053', '08'))->toArray();

        $this->assertSame('04', $v04['version']);
        $this->assertSame('08', $v08['version']);
        unset($v04['version'], $v08['version']);
        $this->assertSame($v08, $v04);
    }

    public function test_uzg11_camt054_versions_give_statements_without_balances_with_entries_and_details(): void
    {
        foreach (['04', '08'] as $version) {
            $document = self::parseOk(self::statementXml('camt.054', $version));

            $this->assertSame('camt.054', $document->messageType);
            $this->assertSame($version, $document->version);
            $statement = $document->statements[0];
            $this->assertNull($statement->openingBalanceMinor);
            $this->assertNull($statement->closingBalanceMinor);
            $this->assertNull($statement->summary);
            $this->assertCount(4, $statement->entries);
            $this->assertCount(3, $statement->entries[2]->details);
        }
    }

    public function test_uzg12_status_is_read_from_sts_text_in_04_and_sts_cd_in_08(): void
    {
        $xml04 = self::statementXml('camt.053', '04');
        $xml08 = self::statementXml('camt.053', '08');
        $this->assertStringContainsString('<Sts>PDNG</Sts>', $xml04);
        $this->assertStringContainsString('<Sts><Cd>PDNG</Cd></Sts>', $xml08);

        foreach ([$xml04, $xml08] as $xml) {
            $statuses = array_map(static fn($e) => $e->status, self::parseOk($xml)->statements[0]->entries);
            $this->assertSame(['BOOK', 'BOOK', 'BOOK', 'PDNG'], $statuses);
        }
    }

    public function test_uzg17_several_statements_keep_file_order(): void
    {
        $xml = (new CamtFixtureBuilder('camt.053', '08'))
            ->statement(['id' => 'STMT-EUR', 'seq' => '2', 'currency' => 'EUR', 'opening' => '10.00',
                'entries' => [['amount' => '1.00', 'cd' => 'CRDT']]])
            ->statement(['id' => 'STMT-CHF', 'seq' => '1', 'currency' => 'CHF', 'opening' => '20.00', 'entries' => []])
            ->toXml();

        $statements = self::parseOk($xml)->statements;

        $this->assertSame(['STMT-EUR', 'STMT-CHF'], array_map(static fn($s) => $s->statementId, $statements));
        $this->assertSame(['EUR', 'CHF'], array_map(static fn($s) => $s->accountCurrency, $statements));
        $this->assertSame([1100, 2000], array_map(static fn($s) => $s->closingBalanceMinor, $statements));
    }

    public function test_uzg18_two_parses_of_the_same_content_give_identical_arrays(): void
    {
        $xml = self::statementXml('camt.053', '08');

        $this->assertSame(CamtParser::parse($xml)->toArray(), CamtParser::parse($xml)->toArray());
        $this->assertSame(json_encode(CamtParser::parse($xml)->toArray()), json_encode(CamtParser::parse($xml)->toArray()));
    }

    public function test_booking_date_time_keeps_the_date_part_as_written_without_timezone_conversion(): void
    {
        $xml = (new CamtFixtureBuilder('camt.053', '08'))->statement([
            'opening' => '0.00',
            'entries' => [['amount' => '1.00', 'cd' => 'CRDT', 'bookingDateTime' => '2026-01-31T23:30:00-11:00']],
        ])->toXml();

        $this->assertSame('2026-01-31', self::parseOk($xml)->statements[0]->entries[0]->bookingDate);
    }

    public function test_overdraft_balance_is_negative_and_entry_currency_falls_back_to_account(): void
    {
        $xml = (new CamtFixtureBuilder('camt.053', '08'))->statement([
            'opening' => '-50.00', 'entries' => [['amount' => '20.00', 'cd' => 'CRDT']],
        ])->toXml();
        $xml = str_replace('<Amt Ccy="CHF">20.00</Amt>', '<Amt>20.00</Amt>', $xml);

        $statement = self::parseOk($xml)->statements[0];

        $this->assertSame(-5000, $statement->openingBalanceMinor);
        $this->assertSame(-3000, $statement->closingBalanceMinor);
        $this->assertSame('CHF', $statement->entries[0]->currency);
    }

    public function test_missing_optional_blocks_give_nulls_not_defaults(): void
    {
        $xml = (new CamtFixtureBuilder('camt.053', '08'))->statement([
            'omit' => ['IBAN', 'FrToDt', 'OPBD'], 'summary' => false, 'entries' => [],
        ])->toXml();

        $statement = self::parseOk($xml)->statements[0];

        $this->assertNull($statement->accountIban);
        $this->assertNull($statement->electronicSeqNb);
        $this->assertNull($statement->legalSeqNb);
        $this->assertNull($statement->dateFrom);
        $this->assertNull($statement->dateTo);
        $this->assertNull($statement->openingBalanceMinor);
        $this->assertSame(0, $statement->closingBalanceMinor);
        $this->assertNull($statement->summary);
    }

    public function test_partial_summary_keeps_missing_fields_null(): void
    {
        $xml = (new CamtFixtureBuilder('camt.053', '08'))->statement([
            'opening' => '0.00', 'entries' => [['amount' => '1.00', 'cd' => 'CRDT']],
            'summary' => ['net' => null, 'debitCount' => null, 'debitSum' => null],
        ])->toXml();

        $this->assertSame(
            ['entryCount' => 1, 'creditCount' => 1, 'creditSumMinor' => 100, 'debitCount' => null, 'debitSumMinor' => null, 'netMinor' => null],
            self::parseOk($xml)->statements[0]->summary->toArray()
        );
    }

    public function test_account_iban_stays_in_memory_and_never_reaches_to_array(): void
    {
        $result = CamtParser::parse(self::statementXml('camt.053', '08'));

        $this->assertSame(CamtFixtureBuilder::IBAN, $result->document->statements[0]->accountIban);
        $this->assertStringNotContainsString(CamtFixtureBuilder::IBAN, (string) json_encode($result->toArray()));
    }

    public function test_model_objects_are_immutable(): void
    {
        $entry = self::parseOk(self::statementXml('camt.053', '08'))->statements[0]->entries[0];

        $this->expectException(\LogicException::class);
        $entry->amountMinor = 1;
    }
}
