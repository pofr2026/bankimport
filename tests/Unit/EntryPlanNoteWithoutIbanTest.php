<?php

namespace BankImport\Tests\Unit;

use BankImport\EntryPlan;
use BankImport\Tests\Support\LiveCamt;
use PHPUnit\Framework\TestCase;

/**
 * D0a (docs/specs/tryb-uzgadniaj.md §14, §16a, §21): nowe linie bankowe nie zapisują jawnego IBAN
 * kontrahenta w notatce (`llx_bank.note`), a cała reszta planu importu, w tym klucz importu, zostaje
 * bajt w bajt taka jak przed zmianą, więc ponowny import tych samych danych niczego nie dubluje.
 *
 * Plik wzorcowy wygenerowano z kodu `HEAD` sprzed zmiany (osobny git worktree, §21.3) funkcją
 * planAll() tego testu; `EntryPlan` to jedyne źródło argumentów `writePlan()` → `addline()`, więc
 * zgodność planu poza `note` dowodzi zgodności zapisu poza treścią notatki.
 */
class EntryPlanNoteWithoutIbanTest extends TestCase
{
    private const FIXTURES = __DIR__ . '/../fixtures/';
    private const XML_SOURCES = ['note-iban/camt053_note.xml', 'remittance/camt053_refs.xml'];
    private const CSV_SOURCE = 'note-iban/statement.csv';
    private const GOLDEN = self::FIXTURES . 'note-iban/golden-plan-before-21.json';

    /** Separator CSV jak w `BankImport::processFileCsv()`. */
    private const CSV_DELIMITER = ';';

    /** Mapowanie kolumn jak `BankImport::$fieldMapping` (profil CSV modułu). */
    private const CSV_FIELD_MAPPING = [
        'booking_date' => 1, 'value_date' => 2, 'payment_purpose' => 4, 'creditor_id' => 5,
        'mandate_reference' => 6, 'collector_reference' => 8, 'counterparty_name' => 11,
        'counterparty_iban' => 12, 'counterparty_bic' => 13, 'amount' => 14,
    ];

    /** Format daty w CSV; strefa UTC zamiast `dol_mktime()`, bo plan tylko przenosi znacznik czasu. */
    private const CSV_DATE_FORMAT = '!d.m.y';
    private const FEE_LABEL = 'Fee';

    /** Oczekiwana nowa notatka każdego planu, w kolejności planAll(). */
    private const EXPECTED_NOTES = [
        'AcctSvcrRef=NOTE-0001',
        'AcctSvcrRef=NOTE-0002',
        'AcctSvcrRef=NOTE-0003',
        '',
        'AcctSvcrRef=NOTE-0005',
        'AcctSvcrRef=REF-0001',
        'AcctSvcrRef=REF-0002',
        'AcctSvcrRef=REF-0003',
        'AcctSvcrRef=REF-0004',
        'AcctSvcrRef=REF-0005',
        'AcctSvcrRef=REF-0006',
        'Sammlerreferenz=SAMMLER-0001 GlaeubigerId=DE98ZZZ09999999999',
        '',
        'GlaeubigerId=DE98ZZZ09999999998',
        '',
    ];

    /**
     * Plany wszystkich wpisów fikstur XML i wierszy CSV. Publiczna i statyczna, bo tę samą funkcję
     * wywołuje generator pliku wzorcowego na kodzie sprzed zmiany (§21.3).
     *
     * @return list<array{source: string, plan: array}>
     */
    public static function planAll(): array
    {
        $plans = [];
        foreach (self::XML_SOURCES as $source) {
            foreach (LiveCamt::entries(self::FIXTURES . $source) as $ntry) {
                $dateo = self::utc('!Y-m-d', (string) $ntry->BookgDt->Dt);
                $datev = self::utc('!Y-m-d', (string) $ntry->ValDt->Dt);
                $plans[] = ['source' => $source, 'plan' => EntryPlan::planXmlEntry($ntry, $dateo, $datev, true, self::FEE_LABEL)];
            }
        }

        $handle = fopen(self::FIXTURES . self::CSV_SOURCE, 'r');
        self::assertNotFalse($handle);
        fgetcsv($handle, 0, self::CSV_DELIMITER); // nagłówek, jak w imporcie
        while (($data = fgetcsv($handle, 0, self::CSV_DELIMITER)) !== false) {
            $map = self::CSV_FIELD_MAPPING;
            $amount = (float) str_replace(',', '.', $data[$map['amount']]);
            $dateo = self::utc(self::CSV_DATE_FORMAT, $data[$map['booking_date']]);
            $datev = self::utc(self::CSV_DATE_FORMAT, $data[$map['value_date']]);
            $plans[] = ['source' => self::CSV_SOURCE, 'plan' => EntryPlan::planCsvRow($data, $map, $amount, $dateo, $datev)];
        }
        fclose($handle);

        return $plans;
    }

    public function test_note_has_no_counterparty_iban_and_everything_else_matches_the_golden_plan(): void
    {
        $golden = json_decode(file_get_contents(self::GOLDEN), true, 512, JSON_THROW_ON_ERROR);
        $actual = json_decode(json_encode(self::planAll(), JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);

        $this->assertCount(count(self::EXPECTED_NOTES), $golden);
        $this->assertSame(array_column($golden, 'source'), array_column($actual, 'source'));
        foreach ($golden as $i => $before) {
            $after = $actual[$i]['plan'];
            $this->assertSame(self::EXPECTED_NOTES[$i], $after['note'], "note of plan #$i");

            $beforeRest = $before['plan'];
            unset($beforeRest['note'], $after['note']);
            $this->assertSame($beforeRest, $after, "plan #$i outside note (incl. import_key) must be unchanged");
        }
    }

    public function test_no_counterparty_iban_of_any_fixture_entry_reaches_a_note(): void
    {
        $withIban = 0;
        foreach (self::planAll() as $i => $item) {
            $iban = $item['plan']['line_ref']['counterparty_iban'];
            if ($iban === null) {
                continue;
            }
            $withIban++;
            $this->assertStringNotContainsString($iban, $item['plan']['note'], "plan #$i");
            $this->assertStringNotContainsString('CounterpartyIBAN', $item['plan']['note'], "plan #$i");
        }
        $this->assertSame(8, $withIban, 'fixtures must exercise entries that carry an IBAN');
    }

    /** Znacznik czasu UTC daty z fikstury; pusta wartość daje 0 jak brak daty w kleju. */
    private static function utc(string $format, string $value): int
    {
        if ($value === '') {
            return 0;
        }
        return \DateTimeImmutable::createFromFormat($format, $value, new \DateTimeZone('UTC'))->getTimestamp();
    }
}
