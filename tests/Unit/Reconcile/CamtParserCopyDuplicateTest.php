<?php

namespace BankImport\Tests\Unit\Reconcile;

use BankImport\Reconcile\CamtParser;
use BankImport\Tests\Support\CamtFixtureBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Oznaczenie kopii albo duplikatu wyciągu (`Stmt/CpyDplctInd`, docs/specs/odbior-ebics.md §7.4):
 * parser je zapisuje; tożsamość i odcisk wyciągu go nie używają.
 */
class CamtParserCopyDuplicateTest extends TestCase
{
    private static function xml(?string $indicator, string $version = '08'): string
    {
        $statement = ['id' => 'STMT-1', 'seq' => '999', 'from' => '2026-01-01', 'to' => '2026-01-31',
            'entries' => [['amount' => '10.00', 'cd' => 'CRDT', 'ref' => 'B-1']]];
        if ($indicator !== null) {
            $statement['copyDuplicate'] = $indicator;
        }
        return (new CamtFixtureBuilder('camt.053', $version))->statement($statement)->toXml();
    }

    /** @return array<string, array{string, string}> */
    public static function indicators(): array
    {
        $cases = [];
        foreach (['04', '08'] as $version) {
            foreach (['DUPL', 'COPY', 'CODU'] as $code) {
                $cases[$code . ' v' . $version] = [$code, $version];
            }
        }
        return $cases;
    }

    #[DataProvider('indicators')]
    public function test_known_indicator_is_kept(string $code, string $version): void
    {
        $result = CamtParser::parse(self::xml($code, $version));

        $this->assertSame([], $result->errors);
        $statement = $result->document->statements[0];
        $this->assertSame($code, $statement->copyDuplicateIndicator);
        $this->assertSame($code, $statement->toArray()['copyDuplicateIndicator']);
    }

    public function test_missing_indicator_is_null(): void
    {
        $statement = CamtParser::parse(self::xml(null))->document->statements[0];

        $this->assertNull($statement->copyDuplicateIndicator);
        $this->assertArrayHasKey('copyDuplicateIndicator', $statement->toArray());
    }

    public function test_unknown_indicator_rejects_the_document(): void
    {
        $result = CamtParser::parse(self::xml('ORIG'));

        $this->assertNull($result->document);
        $this->assertSame('invalid_indicator', $result->errors[0]['code']);
        $this->assertStringEndsWith('/CpyDplctInd', $result->errors[0]['path']);
    }
}
