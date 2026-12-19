<?php

namespace BankImport\Tests\Unit\Reconcile;

use BankImport\Reconcile\CamtParser;
use BankImport\Tests\Support\CamtFixtureBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * CamtParser wobec niezaufanego i błędnego pliku (docs/specs/tryb-uzgadniaj.md §12.2):
 * kryteria UZG-15 i UZG-16 oraz kody `invalid_*`. Błąd pliku jest wynikiem, nie wyjątkiem.
 */
class CamtParserRejectionTest extends TestCase
{
    private const FIXTURES = __DIR__ . '/../../fixtures/reconcile/';

    /** @return list<string> */
    private static function codes(string $xml): array
    {
        $result = CamtParser::parse($xml);
        self::assertNull($result->document, 'dokument musi być null, gdy są błędy');
        self::assertNotSame([], $result->errors);
        return array_map(static fn(array $error): string => (string) $error['code'], $result->errors);
    }

    /** @param array<string, mixed> $entry */
    private static function oneEntryXml(array $entry, string $version = '08'): string
    {
        return (new CamtFixtureBuilder('camt.053', $version))->statement([
            'opening' => '0.00', 'entries' => [$entry + ['amount' => '10.00', 'cd' => 'CRDT']],
        ])->toXml();
    }

    public function test_uzg15_doctype_with_external_entities_is_rejected_before_reading(): void
    {
        $xml = (string) file_get_contents(self::FIXTURES . 'xxe_doctype.xml');

        $result = CamtParser::parse($xml);

        $this->assertNull($result->document);
        $this->assertSame([['code' => 'doctype_forbidden']], $result->errors);
    }

    public function test_uzg15_doctype_is_rejected_even_when_the_text_check_cannot_see_it(): void
    {
        // UTF-16 ukrywa napis „<!DOCTYPE” przed porównaniem bajtów; decyduje drzewo dokumentu.
        $xml = '<?xml version="1.0" encoding="UTF-16"?><!DOCTYPE Document [<!ENTITY a "aaaaaaaaaa">]>'
            . '<Document xmlns="urn:iso:std:iso:20022:tech:xsd:camt.053.001.08"><BkToCstmrStmt/></Document>';
        $utf16 = "\xFF\xFE" . mb_convert_encoding($xml, 'UTF-16LE', 'UTF-8');
        $this->assertStringNotContainsString('<!DOCTYPE', $utf16);

        $this->assertSame(['doctype_forbidden'], self::codes($utf16));
    }

    public function test_uzg15_internal_entity_expansion_bomb_is_rejected(): void
    {
        $xml = '<?xml version="1.0"?><!DOCTYPE d [<!ENTITY a "aaaaaaaaaa"><!ENTITY b "&a;&a;&a;&a;&a;&a;&a;&a;">'
            . '<!ENTITY c "&b;&b;&b;&b;&b;&b;&b;&b;">]>'
            . '<Document xmlns="urn:iso:std:iso:20022:tech:xsd:camt.053.001.08"><BkToCstmrStmt><GrpHdr><MsgId>&c;</MsgId></GrpHdr></BkToCstmrStmt></Document>';

        $this->assertSame(['doctype_forbidden'], self::codes($xml));
    }

    public function test_uzg15_not_well_formed_xml_gives_code_without_file_content(): void
    {
        $xml = (string) file_get_contents(self::FIXTURES . 'broken.xml');

        $result = CamtParser::parse($xml);

        $this->assertNull($result->document);
        $this->assertCount(1, $result->errors);
        $this->assertSame('not_well_formed', $result->errors[0]['code']);
        $encoded = (string) json_encode($result->toArray());
        $this->assertStringNotContainsString('12.34', $encoded);
        $this->assertStringNotContainsString('CH42', $encoded);
        $this->assertStringNotContainsString('USZKODZONY', $encoded);
    }

    /** @return array<string, array{string}> */
    public static function notXml(): array
    {
        return [
            'pusty tekst'  => [''],
            'same spacje'  => ["  \n "],
            'zwykły tekst' => ['Datum;Betrag;Text'],
            'bajt zerowy'  => ["<Document>\0</Document>"],
        ];
    }

    #[DataProvider('notXml')]
    public function test_uzg15_content_that_is_not_xml_gives_not_well_formed(string $content): void
    {
        $this->assertSame(['not_well_formed'], self::codes($content));
    }

    /** @return array<string, array{string, string}> */
    public static function unsupportedRoots(): array
    {
        $body = '<BkToCstmrStmt><GrpHdr><MsgId>M</MsgId></GrpHdr></BkToCstmrStmt>';
        return [
            'wersja spoza listy' => [
                '<Document xmlns="urn:iso:std:iso:20022:tech:xsd:camt.053.001.02">' . $body . '</Document>',
                'urn:iso:std:iso:20022:tech:xsd:camt.053.001.02',
            ],
            'inny komunikat' => [
                '<Document xmlns="urn:iso:std:iso:20022:tech:xsd:pain.001.001.09"><CstmrCdtTrfInitn/></Document>',
                'urn:iso:std:iso:20022:tech:xsd:pain.001.001.09',
            ],
            'brak przestrzeni nazw' => ['<Document>' . $body . '</Document>', ''],
            'inny element główny' => [
                '<Envelope xmlns="urn:iso:std:iso:20022:tech:xsd:camt.053.001.08">' . $body . '</Envelope>',
                'urn:iso:std:iso:20022:tech:xsd:camt.053.001.08',
            ],
        ];
    }

    #[DataProvider('unsupportedRoots')]
    public function test_uzg15_unknown_namespace_or_version_gives_unsupported_message(string $xml, string $namespace): void
    {
        $result = CamtParser::parse($xml);

        $this->assertNull($result->document);
        $this->assertSame([['code' => 'unsupported_message', 'namespace' => $namespace]], $result->errors);
    }

    public function test_uzg15_reported_namespace_is_shortened_and_stripped_of_unexpected_characters(): void
    {
        $hostile = 'urn:x <script>alert(1)</script> ' . str_repeat('A', 500);
        $result = CamtParser::parse('<Document xmlns="' . htmlspecialchars($hostile) . '"/>');

        $reported = (string) $result->errors[0]['namespace'];
        $this->assertSame('unsupported_message', $result->errors[0]['code']);
        $this->assertLessThanOrEqual(CamtParser::MAX_REPORTED_NAMESPACE_LENGTH, strlen($reported));
        $this->assertMatchesRegularExpression('/\A[A-Za-z0-9:._?-]*\z/', $reported);
    }

    public function test_content_over_the_size_limit_is_rejected_without_parsing(): void
    {
        $xml = self::oneEntryXml([]) . str_repeat(' ', CamtParser::MAX_CONTENT_BYTES);

        $this->assertSame(['too_large'], self::codes($xml));
    }

    /** @return array<string, array{string}> */
    public static function mandatoryEntryElements(): array
    {
        return ['Amt' => ['Amt'], 'CdtDbtInd' => ['CdtDbtInd'], 'BookgDt' => ['BookgDt'], 'Sts' => ['Sts']];
    }

    #[DataProvider('mandatoryEntryElements')]
    public function test_uzg16_missing_mandatory_entry_element_gives_path_not_default(string $element): void
    {
        foreach (['04', '08'] as $version) {
            $result = CamtParser::parse(self::oneEntryXml(['omit' => [$element]], $version));

            $this->assertNull($result->document);
            $this->assertSame([['code' => 'missing_mandatory', 'path' => 'Stmt[0]/Ntry[0]/' . $element]], $result->errors);
        }
    }

    public function test_uzg16_empty_mandatory_element_counts_as_missing(): void
    {
        $xml = str_replace('<Sts><Cd>BOOK</Cd></Sts>', '<Sts><Cd> </Cd></Sts>', self::oneEntryXml([]));

        $this->assertSame([['code' => 'missing_mandatory', 'path' => 'Stmt[0]/Ntry[0]/Sts']], CamtParser::parse($xml)->errors);
    }

    public function test_uzg16_missing_statement_level_elements(): void
    {
        $builder = (new CamtFixtureBuilder('camt.053', '08'))
            ->statement(['opening' => '0.00', 'entries' => []])
            ->statement(['omit' => ['Id', 'Ccy'], 'opening' => '0.00', 'entries' => []]);

        $this->assertSame(
            [
                ['code' => 'missing_mandatory', 'path' => 'Stmt[1]/Id'],
                ['code' => 'missing_mandatory', 'path' => 'Stmt[1]/Acct/Ccy'],
            ],
            CamtParser::parse($builder->toXml())->errors
        );
    }

    public function test_uzg16_message_without_any_statement_block(): void
    {
        $this->assertSame(
            [['code' => 'missing_mandatory', 'path' => 'BkToCstmrStmt/Stmt']],
            CamtParser::parse((new CamtFixtureBuilder('camt.053', '08'))->toXml())->errors
        );
        $this->assertSame(
            [['code' => 'missing_mandatory', 'path' => 'BkToCstmrDbtCdtNtfctn']],
            CamtParser::parse('<Document xmlns="urn:iso:std:iso:20022:tech:xsd:camt.054.001.08"><BkToCstmrStmt/></Document>')->errors
        );
    }

    public function test_uzg16_balance_and_net_total_without_indicator_are_missing_not_credit(): void
    {
        $xml = (new CamtFixtureBuilder('camt.053', '08'))->statement(['opening' => '5.00', 'entries' => []])->toXml();
        $xml = str_replace('<Amt Ccy="CHF">5.00</Amt><CdtDbtInd>CRDT</CdtDbtInd><Dt><Dt>2026-01-01', '<Amt Ccy="CHF">5.00</Amt><Dt><Dt>2026-01-01', $xml);
        $xml = str_replace('<TtlNetNtry><Amt>0.00</Amt><CdtDbtInd>CRDT</CdtDbtInd>', '<TtlNetNtry><Amt>0.00</Amt>', $xml);

        $this->assertSame(
            [
                ['code' => 'missing_mandatory', 'path' => 'Stmt[0]/Bal[0]/CdtDbtInd'],
                ['code' => 'missing_mandatory', 'path' => 'Stmt[0]/TxsSummry/TtlNtries/TtlNetNtry/CdtDbtInd'],
            ],
            CamtParser::parse($xml)->errors
        );
    }

    /** @return array<string, array{string}> */
    public static function badAmounts(): array
    {
        return [
            'UZG-14 trzy miejsca w CHF' => ['1.005'],
            'ujemna'    => ['-1.00'],
            'tekst'     => ['abc'],
            'przecinek' => ['1,00'],
        ];
    }

    #[DataProvider('badAmounts')]
    public function test_uzg14_invalid_entry_amount_gives_invalid_amount(string $amount): void
    {
        $result = CamtParser::parse(self::oneEntryXml(['amount' => $amount]));

        $this->assertContains(['code' => 'invalid_amount', 'path' => 'Stmt[0]/Ntry[0]/Amt'], $result->errors);
        $this->assertStringNotContainsString($amount, (string) json_encode($result->errors));
    }

    public function test_invalid_amounts_in_detail_balance_and_summary_are_located(): void
    {
        $xml = (new CamtFixtureBuilder('camt.053', '08'))->statement([
            'opening' => '0.00', 'closing' => '1.00',
            'summary' => ['creditSum' => '10.001', 'net' => 'x'],
            // Szczegół z cyfrą niezerową ponad wykładnik (W-9: same zera końcowe są poprawne).
            'entries' => [['amount' => '10.00', 'cd' => 'CRDT', 'details' => [['amount' => '10.001']]]],
        ])->toXml();
        $xml = str_replace('<Amt Ccy="CHF">1.00</Amt>', '<Amt Ccy="CHF">1.0.0</Amt>', $xml);

        $this->assertSame(
            [
                ['code' => 'invalid_amount', 'path' => 'Stmt[0]/Bal[1]/Amt'],
                ['code' => 'invalid_amount', 'path' => 'Stmt[0]/TxsSummry/TtlNtries/TtlNetNtry/Amt'],
                ['code' => 'invalid_amount', 'path' => 'Stmt[0]/TxsSummry/TtlCdtNtries/Sum'],
                ['code' => 'invalid_amount', 'path' => 'Stmt[0]/Ntry[0]/NtryDtls/TxDtls[0]/Amt'],
            ],
            CamtParser::parse($xml)->errors
        );
    }

    public function test_unknown_currency_code_gives_invalid_amount(): void
    {
        $xml = str_replace('Ccy="CHF">10.00', 'Ccy="chf">10.00', self::oneEntryXml([]));

        $this->assertContains(['code' => 'invalid_amount', 'path' => 'Stmt[0]/Ntry[0]/Amt'], CamtParser::parse($xml)->errors);
    }

    public function test_g2_2_amount_above_the_money_range_gives_invalid_amount(): void
    {
        $this->assertContains(
            ['code' => 'invalid_amount', 'path' => 'Stmt[0]/Ntry[0]/Amt'],
            CamtParser::parse(self::oneEntryXml(['amount' => '10000000000.00']))->errors
        );
    }

    public function test_g2_11_statement_in_a_four_decimal_currency_is_rejected_not_misread(): void
    {
        $xml = (new CamtFixtureBuilder('camt.053', '08'))->statement(['currency' => 'CLF', 'opening' => '1.00', 'entries' => []])->toXml();

        $result = CamtParser::parse($xml);

        $this->assertNull($result->document);
        $this->assertContains('invalid_amount', array_column($result->errors, 'code'));
    }

    /** @return array<string, array{string}> */
    public static function badDates(): array
    {
        return [
            'dzień poza miesiącem' => ['2026-02-30'],
            'rok dwucyfrowy'       => ['26-01-05'],
            'format lokalny'       => ['05.01.2026'],
            'śmieci po dacie'      => ['2026-01-05x'],
        ];
    }

    #[DataProvider('badDates')]
    public function test_invalid_booking_date_gives_invalid_date(string $date): void
    {
        $this->assertSame(
            [['code' => 'invalid_date', 'path' => 'Stmt[0]/Ntry[0]/BookgDt']],
            CamtParser::parse(self::oneEntryXml(['bookingDate' => $date]))->errors
        );
    }

    public function test_invalid_value_date_and_period_dates_give_invalid_date(): void
    {
        $xml = (new CamtFixtureBuilder('camt.053', '08'))->statement([
            'from' => '2026-13-01', 'to' => '2026-01-31', 'opening' => '0.00',
            'entries' => [['amount' => '10.00', 'cd' => 'CRDT', 'valueDate' => '2026-00-10']],
        ])->toXml();

        $this->assertSame(
            [
                ['code' => 'invalid_date', 'path' => 'Stmt[0]/FrToDt/FrDtTm'],
                ['code' => 'invalid_date', 'path' => 'Stmt[0]/Ntry[0]/ValDt'],
            ],
            CamtParser::parse($xml)->errors
        );
    }

    public function test_invalid_credit_debit_indicator_gives_invalid_indicator(): void
    {
        $xml = (new CamtFixtureBuilder('camt.053', '08'))->statement([
            'opening' => '0.00', 'summary' => false,
            'entries' => [
                ['amount' => '10.00', 'cd' => 'CREDIT'],
                ['amount' => '10.00', 'cd' => 'CRDT', 'details' => [['amount' => '10.00', 'cd' => 'crdt']]],
            ],
        ])->toXml();

        $this->assertSame(
            [
                ['code' => 'invalid_indicator', 'path' => 'Stmt[0]/Ntry[0]/CdtDbtInd'],
                ['code' => 'invalid_indicator', 'path' => 'Stmt[0]/Ntry[1]/NtryDtls/TxDtls[0]/CdtDbtInd'],
            ],
            CamtParser::parse($xml)->errors
        );
    }

    public function test_non_numeric_declared_counts_give_invalid_number(): void
    {
        $xml = (new CamtFixtureBuilder('camt.053', '08'))->statement([
            'opening' => '0.00', 'summary' => ['creditCount' => '1e1'],
            'entries' => [['amount' => '10.00', 'cd' => 'CRDT', 'batch' => '-2']],
        ])->toXml();

        $this->assertSame(
            [
                ['code' => 'invalid_number', 'path' => 'Stmt[0]/TxsSummry/TtlCdtNtries/NbOfNtries'],
                ['code' => 'invalid_number', 'path' => 'Stmt[0]/Ntry[0]/NtryDtls/Btch/NbOfTxs'],
            ],
            CamtParser::parse($xml)->errors
        );
    }

    public function test_balance_in_another_currency_than_the_account_is_an_error(): void
    {
        $xml = (new CamtFixtureBuilder('camt.053', '08'))->statement(['opening' => '5.00', 'entries' => []])->toXml();
        $xml = preg_replace('/<Amt Ccy="CHF">5\.00/', '<Amt Ccy="EUR">5.00', $xml, 1);

        $this->assertSame([['code' => 'currency_mismatch', 'path' => 'Stmt[0]/Bal[0]/Amt']], CamtParser::parse((string) $xml)->errors);
    }

    public function test_error_list_is_capped(): void
    {
        $entries = array_fill(0, CamtParser::MAX_ERRORS + 20, ['amount' => 'x', 'cd' => 'CRDT']);
        $xml = (new CamtFixtureBuilder('camt.053', '08'))->statement(['opening' => '0.00', 'summary' => false, 'closing' => '0.00', 'entries' => $entries])->toXml();

        $this->assertCount(CamtParser::MAX_ERRORS, CamtParser::parse($xml)->errors);
    }

    public function test_parsing_leaves_libxml_error_state_as_it_was(): void
    {
        $before = libxml_use_internal_errors(false);
        try {
            CamtParser::parse('<nie-xml');
            $this->assertFalse(libxml_use_internal_errors(false));
            $this->assertSame([], libxml_get_errors());
        } finally {
            libxml_use_internal_errors($before);
        }
    }
}
