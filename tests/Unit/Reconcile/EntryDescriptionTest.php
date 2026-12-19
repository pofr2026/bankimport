<?php

namespace BankImport\Tests\Unit\Reconcile;

use BankImport\Reconcile\BankPositions;
use BankImport\Reconcile\CamtParser;
use BankImport\Reconcile\CanonicalHash;
use BankImport\Reconcile\EntryIdentity;
use BankImport\Reconcile\ReconcileService;
use BankImport\Reconcile\LedgerAccount;
use BankImport\Tests\Support\CamtFixtureBuilder;
use BankImport\Tests\Support\InMemoryLedger;
use BankImport\Tests\Support\MatchInputBuilder as B;
use PHPUnit\Framework\TestCase;

/**
 * Opis pozycji banku do ekranu wyniku (W-7, docs/specs/tryb-uzgadniaj.md §31): parser czyta nazwę
 * kontrahenta i tekst każdego szczegółu oraz `AddtlNtryInf` wpisu tylko w pamięci (poza toArray(),
 * więc tożsamości, odciski i skróty treści się nie zmieniają; IBAN i BIC kontrahenta nie wchodzą do
 * modelu), a BankPositions składa z nich opis pozycji. Wynik przeliczenia nie niesie numeru
 * rachunku w identyfikatorach wyciągów (UZG-63, 2E-8). Wszystkie numery i nazwy fikcyjne.
 */
final class EntryDescriptionTest extends TestCase
{
    private const FIXTURE = __DIR__ . '/../../fixtures/entry-text/camt053_texts.xml';

    /** Nazwy i teksty z fikstury: żaden nie może trafić do toArray(). */
    private const TEXTS = ['Fikcja', 'Rechnung FA-0201', 'Sammelauftrag', 'Kontoführungsgebühr', 'Lastschrift', 'FIKDCHZZXXX', 'CH1599999000000000002', 'CH8399999000000000003'];

    private static function statement(): \BankImport\Reconcile\CanonicalStatement
    {
        $result = CamtParser::parse((string) file_get_contents(self::FIXTURE));
        self::assertSame([], $result->errors);
        return $result->document->statements[0];
    }

    public function test_2e7_parser_keeps_texts_in_memory_only(): void
    {
        $statement = self::statement();
        $entry = $statement->entries[0];

        $this->assertSame('Fikcja Auftraggeber AG', $entry->details[0]->counterpartyName);
        $this->assertSame('Sammelauftrag Teil 1', $entry->details[0]->remittanceText);
        $this->assertSame('Fikcja Zweiter GmbH', $entry->details[1]->counterpartyName);
        $this->assertSame('Rechnung FA-0201', $entry->details[1]->remittanceText);
        $this->assertSame('Kontoführungsgebühr April', $statement->entries[1]->additionalInfo);
        $this->assertSame('Fikcja Versicherung AG', $statement->entries[2]->details[0]->counterpartyName, 'debit: the creditor');

        $dumps = [
            json_encode($statement->toArray(), JSON_UNESCAPED_UNICODE),
            print_r($statement, true),
            print_r($entry, true),
            print_r($entry->details[1], true),
            json_encode($entry->details[1], JSON_UNESCAPED_UNICODE),
        ];
        foreach ($dumps as $dump) {
            foreach (self::TEXTS as $text) {
                $this->assertStringNotContainsString($text, (string) $dump);
            }
        }
        $this->assertArrayNotHasKey('counterpartyName', $entry->details[1]->toArray());
        $this->assertArrayNotHasKey('additionalInfo', $entry->toArray());
    }

    public function test_2e7_identities_and_detail_hashes_do_not_depend_on_texts(): void
    {
        $original = (string) file_get_contents(self::FIXTURE);
        $renamed = str_replace(['Fikcja Zweiter GmbH', 'Rechnung FA-0201', 'Kontoführungsgebühr April'], ['Fikcja Andere AG', 'Andere Rechnung', 'Anderer Text'], $original);
        $a = CamtParser::parse($original)->document->statements[0];
        $b = CamtParser::parse($renamed)->document->statements[0];

        $this->assertSame(EntryIdentity::forStatement('1', $a), EntryIdentity::forStatement('1', $b));
        $this->assertSame(BankPositions::detailHash($a->entries[0]->details[1]), BankPositions::detailHash($b->entries[0]->details[1]));
        $this->assertSame(CanonicalHash::of($a->toArray()), CanonicalHash::of($b->toArray()));
        $this->assertNotSame($a->entries[0]->details[1]->remittanceText, $b->entries[0]->details[1]->remittanceText);
    }

    public function test_2e7_positions_describe_entries_and_details(): void
    {
        $statement = self::statement();
        $positions = BankPositions::of('1', 'CHF', [['file' => 7, 'statementIndex' => 0, 'statement' => $statement]]);
        $identities = EntryIdentity::forStatement('1', $statement);

        $this->assertSame(
            ['name' => 'Fikcja Auftraggeber AG', 'text' => 'Sammelauftrag Teil 1 | Rechnung FA-0201 | Nur im zweiten Block'],
            $positions->description($identities[0]['entry'])
        );
        $this->assertSame(['name' => 'Fikcja Zweiter GmbH', 'text' => 'Rechnung FA-0201'], $positions->description($identities[0]['details'][1]));
        $this->assertSame(['name' => '', 'text' => 'Kontoführungsgebühr April'], $positions->description($identities[1]['entry']));
        $this->assertSame(['name' => 'Fikcja Versicherung AG', 'text' => 'Lastschrift ohne Verwendungszweck'], $positions->description($identities[2]['entry']));
        $this->assertSame('Fikcja Leerzeichen', $positions->description($identities[3]['entry'])['name']);
        $this->assertNull($positions->description('unknown'));
    }

    public function test_2e8_outcome_has_no_account_number_in_statement_ids(): void
    {
        $own = (new CamtFixtureBuilder())->statement([
            'id' => CamtFixtureBuilder::IBAN . '-2026-01', 'seq' => '1', 'from' => '2026-01-01', 'to' => '2026-01-31',
            'entries' => [['amount' => '100.00', 'cd' => 'CRDT', 'bookingDate' => '2026-01-15']],
        ])->statement([
            'id' => 'CH15 9999 9000 0000 0000 2/01', 'seq' => '1', 'iban' => CamtFixtureBuilder::OTHER_IBAN, 'from' => '2026-01-01', 'to' => '2026-01-31',
            'entries' => [['amount' => '1.00', 'cd' => 'CRDT', 'bookingDate' => '2026-01-15']],
        ])->toXml();
        $broken = (new CamtFixtureBuilder())->statement([
            'id' => CamtFixtureBuilder::IBAN . '-2026-02', 'seq' => '3', 'from' => '2026-02-01', 'to' => '2026-02-28', 'opening' => '999.00',
            'entries' => [['amount' => '5.00', 'cd' => 'CRDT', 'bookingDate' => '2026-02-02']],
        ])->toXml();
        $account = new LedgerAccount(B::ENTITY, B::ACCOUNT_ID, B::CURRENCY, CamtFixtureBuilder::IBAN, null);

        $outcome = ReconcileService::run($account, new InMemoryLedger([B::line(11, 10000, '2026-01-14')], 10000), [$own, $broken], []);

        $dump = json_encode($outcome->toArray());
        $this->assertNotEmpty($outcome->continuity, 'the continuity break is reported');
        $this->assertCount(3, $outcome->statements);
        foreach (['CH4299999000000000001', '99999000000000001', 'CH1599999000000000002', 'CH15 9999 9000 0000 0000 2'] as $number) {
            $this->assertStringNotContainsString($number, (string) $dump);
        }
        $this->assertSame('*-2026-01', $outcome->statements[0]['statementId']);
        $this->assertSame('*/01', $outcome->statements[1]['statementId']);
    }
}
