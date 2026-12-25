<?php

namespace BankImport\Tests\Unit;

use BankImport\EntryText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../core/class/EntryText.php';

/**
 * Odczyt tekstu wpisu (W-7, docs/specs/tryb-uzgadniaj.md §31): nazwa, tytuł, IBAN, `Othr/Id` (§35)
 * i BIC kontrahenta jednego `TxDtls` według kierunku, sklejenie wpisu jak w planie importu i maskowanie
 * IBAN w tekście do wyświetlenia. Wszystkie numery i nazwy fikcyjne.
 */
final class EntryTextTest extends TestCase
{
    private static function tx(string $inner): \SimpleXMLElement
    {
        return simplexml_load_string('<TxDtls>' . $inner . '</TxDtls>', 'SimpleXMLElement', LIBXML_NONET);
    }

    public function test_2e7_credit_reads_the_debtor(): void
    {
        $tx = self::tx('<RltdPties><Dbtr><Nm> Fikcja Zahler </Nm></Dbtr><DbtrAcct><Id><IBAN>CH1599999000000000002</IBAN></Id></DbtrAcct>'
            . '<Cdtr><Nm>Fikcja Eigene</Nm></Cdtr></RltdPties>'
            . '<RltdAgts><DbtrAgt><FinInstnId><BICFI>FIKCCHZZXXX</BICFI></FinInstnId></DbtrAgt></RltdAgts>'
            . '<RmtInf><Ustrd>Rechnung 1</Ustrd></RmtInf><AddtlTxInf>Zusatz</AddtlTxInf>');

        $this->assertSame(
            ['text' => 'Rechnung 1', 'name' => 'Fikcja Zahler', 'iban' => 'CH1599999000000000002', 'bic' => 'FIKCCHZZXXX', 'otherId' => ''],
            EntryText::ofDetail($tx, EntryText::CREDIT)
        );
    }

    /** Version .08: the party has its name in `Pty`; ofDetail() leaves it to partyOfDetail(), because its name is in import keys. */
    public function test_41_the_party_of_a_detail_is_read_where_each_version_has_it(): void
    {
        $names = static fn(string $parties): array => array_map(
            static fn(string $direction): string => EntryText::partyOfDetail(self::tx('<RltdPties>' . $parties . '</RltdPties>'), $direction),
            [EntryText::CREDIT, 'DBIT']
        );
        $this->assertSame(['Fikcja D', 'Fikcja C'], $names('<Dbtr><Pty><Nm> Fikcja D </Nm></Pty></Dbtr><Cdtr><Pty><Nm>Fikcja C</Nm></Pty></Cdtr>'));
        $this->assertSame(['Fikcja D', 'Fikcja C'], $names('<Dbtr><Nm>Fikcja D</Nm></Dbtr><Cdtr><Nm>Fikcja C</Nm></Cdtr>'));
        $this->assertSame(['', ''], $names('<InitgPty><Pty><Nm>Fikcja I</Nm></Pty></InitgPty>'));
        $this->assertSame('Fikcja I', EntryText::ofDetail(self::tx('<RltdPties><InitgPty><Pty><Nm>Fikcja I</Nm></Pty></InitgPty><Cdtr><Pty><Nm>Fikcja C</Nm></Pty></Cdtr></RltdPties>'), 'DBIT')['name']);
    }

    public function test_2e7_debit_reads_the_creditor_and_falls_back(): void
    {
        $tx = self::tx('<RltdPties><InitgPty><Pty><Nm>Fikcja Auftraggeber</Nm></Pty></InitgPty></RltdPties>'
            . '<RltdAgts><CdtrAgt><FinInstnId><BIC>FIKDCHZZ</BIC></FinInstnId></CdtrAgt></RltdAgts>'
            . '<AddtlTxInf>Nur Zusatz</AddtlTxInf>');

        $this->assertSame(
            ['text' => 'Nur Zusatz', 'name' => 'Fikcja Auftraggeber', 'iban' => '', 'bic' => 'FIKDCHZZ', 'otherId' => ''],
            EntryText::ofDetail($tx, 'DBIT')
        );
    }

    /** H2W1-1 (§35): `Othr/Id` rachunku kontrahenta według kierunku, jak IBAN. */
    public function test_h2w1_1_other_id_of_the_counterparty_account(): void
    {
        $tx = self::tx('<RltdPties><DbtrAcct><Id><Othr><Id> FIKTIV-ZAHLER-1 </Id></Othr></Id></DbtrAcct>'
            . '<CdtrAcct><Id><Othr><Id>FIKTIV-EMPF-2</Id></Othr></Id></CdtrAcct></RltdPties>');

        $credit = EntryText::ofDetail($tx, EntryText::CREDIT);
        $this->assertSame(['FIKTIV-ZAHLER-1', ''], [$credit['otherId'], $credit['iban']]);
        $this->assertSame('FIKTIV-EMPF-2', EntryText::ofDetail($tx, 'DBIT')['otherId']);
    }

    public function test_2e7_combine_takes_the_first_non_empty_value_and_joins_texts(): void
    {
        $details = [
            ['text' => 'Teil 1', 'name' => '', 'iban' => '', 'bic' => 'B1'],
            ['text' => '', 'name' => 'Fikcja A', 'iban' => 'I1', 'bic' => 'B2'],
            ['text' => 'Teil 3', 'name' => 'Fikcja B', 'iban' => 'I2', 'bic' => ''],
        ];

        $this->assertSame(
            ['label' => 'Teil 1 | Teil 3', 'owner' => 'Fikcja A', 'iban' => 'I1', 'bic' => 'B1'],
            EntryText::combine($details, 'Buchungstext')
        );
        $this->assertSame(
            ['label' => 'Buchungstext', 'owner' => '', 'iban' => '', 'bic' => ''],
            EntryText::combine([], 'Buchungstext')
        );
    }

    public function test_2e7_combine_accepts_details_without_account_fields(): void
    {
        $this->assertSame(
            ['label' => 'Text', 'owner' => 'Fikcja', 'iban' => '', 'bic' => ''],
            EntryText::combine([['text' => 'Text', 'name' => 'Fikcja']], '')
        );
    }

    /** @return array<string, array{string, string}> */
    public static function ibanTexts(): array
    {
        return [
            'compact'            => ['Zahlung von CH1599999000000000002 danke', 'Zahlung von * danke'],
            'grouped'            => ['IBAN CH15 9999 9000 0000 0000 2, Rechnung 7', 'IBAN *, Rechnung 7'],
            'two'                => ['CH4299999000000000001/CH1599999000000000002', '*/*'],
            'foreign'            => ['FR83 9999 9000 0000 0000 0000 004', '*'],
            'wrong checksum'     => ['CH1699999000000000002', 'CH1699999000000000002'],
            'creditor reference' => ['RF18 5390 0754 7034 Rechnung AB12', 'RF18 5390 0754 7034 Rechnung AB12'],
            'too long for its country' => ['CH15999990000000000021', 'CH15999990000000000021'],
            'no iban'            => ['Miete Mai 2026', 'Miete Mai 2026'],
        ];
    }

    #[DataProvider('ibanTexts')]
    public function test_2e8_every_valid_iban_in_a_text_is_masked(string $text, string $expected): void
    {
        $this->assertSame($expected, EntryText::maskIbans($text));
    }
}
