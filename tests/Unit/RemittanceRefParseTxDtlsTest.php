<?php

namespace BankImport\Tests\Unit;

use BankImport\RemittanceRef;
use PHPUnit\Framework\TestCase;

/**
 * UZG-19 (docs/specs/tryb-uzgadniaj.md §12.5): `parseTxDtls()` czyta referencję strukturalną
 * i znacznik Swico z jednego szczegółu, także drugiego i kolejnego w paczce, a `parse()` zwraca
 * dla wpisu to samo co `parseTxDtls()` dla jego pierwszego szczegółu.
 */
class RemittanceRefParseTxDtlsTest extends TestCase
{
    private const FIXTURE = __DIR__ . '/../fixtures/remittance/camt053_refs.xml';

    private static function entries(): \SimpleXMLElement
    {
        $content = preg_replace('/\sxmlns="[^"]+"/', '', file_get_contents(self::FIXTURE), 1);
        return simplexml_load_string($content, 'SimpleXMLElement', LIBXML_NONET)->BkToCstmrStmt->Stmt->Ntry;
    }

    public function test_uzg19_second_detail_of_a_batch_has_its_own_reference_and_swico_token(): void
    {
        $batch = self::entries()[1];

        $this->assertSame(
            ['structured_ref' => 'RF0420260002', 'structured_ref_type' => 'SCOR', 'invoice_ref_token' => 'FA-0002'],
            RemittanceRef::parseTxDtls($batch->NtryDtls->TxDtls[1])
        );
        $this->assertSame(
            ['structured_ref' => '210000000003139471430009017', 'structured_ref_type' => 'QRR', 'invoice_ref_token' => null],
            RemittanceRef::parseTxDtls($batch->NtryDtls->TxDtls[0])
        );
    }

    public function test_uzg19_detail_without_remittance_information_gives_nulls(): void
    {
        $this->assertSame(
            ['structured_ref' => null, 'structured_ref_type' => null, 'invoice_ref_token' => null],
            RemittanceRef::parseTxDtls(self::entries()[4]->NtryDtls->TxDtls)
        );
    }

    public function test_uzg19_parse_of_an_entry_equals_parse_of_its_first_detail(): void
    {
        foreach (self::entries() as $index => $ntry) {
            if (!isset($ntry->NtryDtls->TxDtls)) {
                continue;
            }
            $this->assertSame(
                RemittanceRef::parseTxDtls($ntry->NtryDtls->TxDtls[0]),
                RemittanceRef::parse($ntry),
                'wpis ' . $index
            );
        }
    }
}
