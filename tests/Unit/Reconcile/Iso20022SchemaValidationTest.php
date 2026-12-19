<?php

namespace BankImport\Tests\Unit\Reconcile;

use BankImport\Tests\Support\CamtFixtureBuilder;
use BankImport\Tests\Support\Iso20022Schema;
use PHPUnit\Framework\TestCase;

/**
 * Kryterium 2P-6 (docs/specs/tryb-uzgadniaj.md §25.7 W-10, §26.4): fikstury statyczne i wyjście
 * CamtFixtureBuilder przechodzą walidację schematem ISO 20022 swojej wersji. Schematy podaje
 * zmienna Iso20022Schema::ENV; bez niej test walidacji jest pomijany. Mechanizm walidacji
 * (wybór pliku, zgłaszanie błędów) sprawdzają zawsze testy na własnym, minimalnym schemacie.
 */
class Iso20022SchemaValidationTest extends TestCase
{
    private const FIXTURES = __DIR__ . '/../../fixtures/reconcile/';

    /** Pliki z błędem celowym (nie są dokumentami camt do walidacji). */
    private const DELIBERATELY_BROKEN = ['broken.xml', 'xxe_doctype.xml'];

    /** Minimalny schemat zastępczy w przestrzeni nazw camt.053.001.08: `Document` z jednym `MsgId`. */
    private const PROBE_SCHEMA = <<<'XSD'
<?xml version="1.0" encoding="UTF-8"?>
<xs:schema xmlns:xs="http://www.w3.org/2001/XMLSchema" xmlns="urn:iso:std:iso:20022:tech:xsd:camt.053.001.08"
           targetNamespace="urn:iso:std:iso:20022:tech:xsd:camt.053.001.08" elementFormDefault="qualified">
  <xs:element name="Document"><xs:complexType><xs:sequence><xs:element name="MsgId" type="xs:string"/></xs:sequence></xs:complexType></xs:element>
</xs:schema>
XSD;

    private ?string $probeDirectory = null;

    protected function tearDown(): void
    {
        if ($this->probeDirectory !== null) {
            array_map('unlink', glob($this->probeDirectory . '/*') ?: []);
            rmdir($this->probeDirectory);
        }
    }

    private function probeDirectory(): string
    {
        $this->assertNull($this->probeDirectory, 'jeden katalog zastępczy na test');
        $this->probeDirectory = sys_get_temp_dir() . '/bankimport-xsd-' . bin2hex(random_bytes(6));
        mkdir($this->probeDirectory);
        file_put_contents($this->probeDirectory . '/camt.053.001.08.xsd', self::PROBE_SCHEMA);
        return $this->probeDirectory;
    }

    private static function probeDocument(string $body): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
            . '<Document xmlns="urn:iso:std:iso:20022:tech:xsd:camt.053.001.08">' . $body . '</Document>';
    }

    public function test_2p6_validation_picks_the_schema_from_the_namespace_and_reports_errors(): void
    {
        $directory = $this->probeDirectory();

        $this->assertSame([], Iso20022Schema::validate(self::probeDocument('<MsgId>M-1</MsgId>'), $directory));

        $errors = Iso20022Schema::validate(self::probeDocument("\n<Unexpected/>"), $directory);
        $this->assertCount(1, $errors);
        $this->assertStringStartsWith('wiersz 3: ', $errors[0]);
        $this->assertStringContainsString('Unexpected', $errors[0]);
    }

    public function test_2p6_missing_schema_or_foreign_document_is_an_error_not_a_pass(): void
    {
        $directory = $this->probeDirectory();
        $notification = (new CamtFixtureBuilder('camt.054', '08'))->statement(['entries' => []])->toXml();

        $this->assertSame(['schema_missing: camt.054.001.08.xsd'], Iso20022Schema::validate($notification, $directory));
        $this->assertSame(['unsupported_namespace: urn:example'], Iso20022Schema::validate('<Document xmlns="urn:example"/>', $directory));
        $this->assertStringStartsWith('wiersz 1: ', Iso20022Schema::validate('<Document', $directory)[0]);
        // Człon przestrzeni nazw nie może wyprowadzić ścieżki poza katalog schematów.
        $this->assertSame(
            ['unsupported_namespace: urn:iso:std:iso:20022:tech:xsd:../../camt.053.001.08'],
            Iso20022Schema::validate('<Document xmlns="urn:iso:std:iso:20022:tech:xsd:../../camt.053.001.08"/>', $directory)
        );
    }

    public function test_2p6_schema_importing_anything_outside_its_directory_fails_without_network(): void
    {
        $directory = $this->probeDirectory();
        $importing = str_replace(
            '<xs:element name="Document">',
            '<xs:import namespace="urn:example" schemaLocation="http://127.0.0.1:9/remote.xsd"/><xs:element name="Document">',
            self::PROBE_SCHEMA
        );
        file_put_contents($directory . '/camt.053.001.08.xsd', $importing);

        $errors = Iso20022Schema::validate(self::probeDocument('<MsgId>M-1</MsgId>'), $directory);

        $this->assertNotSame([], $errors, 'schemat z nieudanym importem nie może dać zaliczenia');
    }

    public function test_2p6_validation_leaves_libxml_error_state_as_it_was(): void
    {
        $directory = $this->probeDirectory();
        $previous = libxml_use_internal_errors(false);
        try {
            Iso20022Schema::validate(self::probeDocument('<Unexpected/>'), $directory);
            $this->assertFalse(libxml_use_internal_errors(false));
            $this->assertSame([], libxml_get_errors());
        } finally {
            libxml_use_internal_errors($previous);
        }
    }

    /** @return array<string, array{string}> fikstury statyczne i wyjście buildera w każdej wersji */
    public static function documents(): array
    {
        $documents = [];
        $files = glob(self::FIXTURES . '*.xml') ?: [];
        foreach ($files as $file) {
            if (!in_array(basename($file), self::DELIBERATELY_BROKEN, true)) {
                $documents[basename($file)] = [(string) file_get_contents($file)];
            }
        }
        // Zmiana katalogu albo nazw nie może po cichu usunąć fikstur statycznych z walidacji.
        if ($documents === [] || array_diff(self::DELIBERATELY_BROKEN, array_map('basename', $files)) !== []) {
            throw new \LogicException('fikstury statyczne nie znalezione w ' . self::FIXTURES);
        }
        $entry = ['amount' => '120.00', 'ref' => 'B-1', 'ntryRef' => 'N-1', 'valueDate' => '2026-01-15', 'batch' => '1',
            'details' => [['amount' => '120.00', 'ref' => 'D-1', 'e2e' => 'E-1', 'txId' => 'T-1']]];
        foreach (['camt.053', 'camt.054'] as $type) {
            foreach (['04', '08'] as $version) {
                $documents["CamtFixtureBuilder $type.001.$version"] = [(new CamtFixtureBuilder($type, $version))->statement([
                    'id' => 'S-1', 'seq' => '1', 'from' => '2026-01-01', 'to' => '2026-01-31', 'opening' => '100.00', 'entries' => [$entry],
                ])->toXml()];
            }
        }
        return $documents;
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('documents')]
    public function test_2p6_fixtures_validate_against_the_iso_20022_schema_of_their_version(string $xml): void
    {
        $directory = Iso20022Schema::directory();
        if ($directory === null) {
            $this->markTestSkipped('Schematy ISO 20022 nie są w repozytorium (W-10): ustaw ' . Iso20022Schema::ENV . ' na katalog z plikami camt.05x.001.0x.xsd.');
        }

        $this->assertSame([], Iso20022Schema::validate($xml, $directory));
    }
}
