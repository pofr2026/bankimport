<?php

namespace BankImport\Tests\Unit\Reconcile;

use BankImport\Reconcile\CamtParser;
use BankImport\Reconcile\CanonicalDetail;
use BankImport\Tests\Support\CamtFixtureBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * UZG-19 (docs/specs/tryb-uzgadniaj.md §12.5, §16a): parser kanoniczny wypełnia
 * `structuredRef`, `structuredRefType` i `invoiceRefToken` każdego szczegółu przez
 * `RemittanceRef::parseTxDtls()`, w dokumencie z domyślną przestrzenią nazw i z prefiksem.
 */
class CamtParserStructuredRefTest extends TestCase
{
    private const SCOR = '<Strd><CdtrRefInf><Tp><CdOrPrtry><Cd>SCOR</Cd></CdOrPrtry></Tp><Ref>RF18539007547034</Ref></CdtrRefInf></Strd>';
    private const QRR_SWICO = '<Strd><CdtrRefInf><Tp><CdOrPrtry><Prtry>QRR</Prtry></CdOrPrtry></Tp><Ref>210000000003139471430009017</Ref></CdtrRefInf>'
        . '<AddtlRmtInf>//S1/10/FA-0002/11/260305</AddtlRmtInf></Strd>';

    private static function xml(): string
    {
        return (new CamtFixtureBuilder('camt.053', '08'))->statement([
            'id' => 'STMT-2026-03', 'seq' => '3', 'legalSeq' => '1', 'from' => '2026-03-01', 'to' => '2026-03-31',
            'opening' => '1000.00',
            'entries' => [[
                'amount' => '525.00', 'cd' => 'CRDT', 'bookingDate' => '2026-03-05', 'ref' => 'REF-B1', 'batch' => 3,
                'details' => [
                    ['amount' => '100.00', 'cd' => 'CRDT', 'e2e' => 'E2E-1', 'rmtInf' => self::SCOR],
                    ['amount' => '405.00', 'cd' => 'CRDT', 'e2e' => 'E2E-2', 'rmtInf' => self::QRR_SWICO],
                    ['amount' => '20.00', 'cd' => 'CRDT', 'e2e' => 'E2E-3'],
                ],
            ]],
        ])->toXml();
    }

    /** Ten sam dokument z przestrzenią nazw pod prefiksem `c:` zamiast domyślnej. */
    private static function prefixed(string $xml): string
    {
        $xml = preg_replace('/<(\/?)([A-Za-z]\w*)(?=[\s>\/])/', '<$1c:$2', $xml);
        return preg_replace('/\sxmlns="/', ' xmlns:c="', $xml, 1);
    }

    /** @return array<string, array{string}> */
    public static function documents(): array
    {
        return ['domyślna przestrzeń nazw' => [self::xml()], 'przestrzeń nazw z prefiksem' => [self::prefixed(self::xml())]];
    }

    /** @return list<CanonicalDetail> */
    private static function details(string $xml): array
    {
        $result = CamtParser::parse($xml);
        self::assertNotNull($result->document, json_encode($result->errors));
        return $result->document->statements[0]->entries[0]->details;
    }

    #[DataProvider('documents')]
    public function test_uzg19_each_detail_carries_its_own_structured_reference(string $xml): void
    {
        $details = self::details($xml);

        $this->assertSame(['RF18539007547034', 'SCOR', null], [$details[0]->structuredRef, $details[0]->structuredRefType, $details[0]->invoiceRefToken]);
        $this->assertSame(['210000000003139471430009017', 'QRR', 'FA-0002'], [$details[1]->structuredRef, $details[1]->structuredRefType, $details[1]->invoiceRefToken]);
        $this->assertSame([null, null, null], [$details[2]->structuredRef, $details[2]->structuredRefType, $details[2]->invoiceRefToken]);
    }

    /**
     * Lista szczegółów pochodzi z jednego źródła także wtedy, gdy wpis ma dwa bloki NtryDtls,
     * a między szczegółami stoi element `TxDtls` z obcej przestrzeni nazw (pomijany).
     */
    public function test_uzg19_references_follow_their_details_across_blocks_and_foreign_elements(): void
    {
        $foreign = '<o:TxDtls xmlns:o="urn:fikcja:obca"><o:RmtInf><o:Ustrd>//S1/10/OBCA</o:Ustrd></o:RmtInf></o:TxDtls>';
        $xml = self::xml();
        // Drugi szczegół z obcym elementem przed nim, a trzeci w osobnym bloku NtryDtls.
        $xml = preg_replace('/(<TxDtls><Refs><EndToEndId>E2E-2)/', $foreign . '$1', $xml, 1);
        $xml = preg_replace('/(<\/TxDtls>\s*)(\s*<TxDtls><Refs><EndToEndId>E2E-3)/', '$1</NtryDtls><NtryDtls>$2', $xml, 1);
        $this->assertStringContainsString('<o:TxDtls', $xml);
        $this->assertSame(2, substr_count($xml, '<NtryDtls>'));

        foreach ([$xml, self::prefixed($xml)] as $document) {
            $details = self::details($document);
            $this->assertCount(3, $details);
            $this->assertSame(['E2E-1', 'RF18539007547034'], [$details[0]->endToEndId, $details[0]->structuredRef]);
            $this->assertSame(['E2E-2', 'FA-0002'], [$details[1]->endToEndId, $details[1]->invoiceRefToken]);
            $this->assertSame(['E2E-3', null], [$details[2]->endToEndId, $details[2]->structuredRef]);
        }
    }
}
