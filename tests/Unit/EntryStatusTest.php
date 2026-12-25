<?php

namespace BankImport\Tests\Unit;

use BankImport\CsvRow;
use BankImport\Reconcile\EntryStatus;
use BankImport\StatementSummary;
use BankImport\Tests\Support\CamtFixtureBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Which entries the bank has booked (docs/specs/poprawki-importu.md §5). */
final class EntryStatusTest extends TestCase
{
    public static function statuses(): array
    {
        return [
            'text .04 booked'    => ['<Sts>BOOK</Sts>', false],
            'text .04 pending'   => ['<Sts>PDNG</Sts>', true],
            'code .08 booked'    => ["<Sts>\n <Cd>BOOK</Cd>\n</Sts>", false],
            'code .08 pending'   => ['<Sts><Cd>PDNG</Cd></Sts>', true],
            'code .08 info'      => ['<Sts><Cd> INFO </Cd></Sts>', true],
            'code .08 future'    => ['<Sts><Cd>FUTR</Cd></Sts>', true],
            'proprietary'        => ['<Sts><Prtry>PDNG</Prtry></Sts>', true],
            'no status'          => ['', false],
            'empty status'       => ['<Sts/>', false],
            'empty code'         => ['<Sts><Cd> </Cd></Sts>', false],
        ];
    }

    #[DataProvider('statuses')]
    public function test_only_a_stated_other_status_means_not_booked(string $status, bool $notBooked): void
    {
        $this->assertSame($notBooked, EntryStatus::isNotBooked(simplexml_load_string('<Ntry>' . $status . '</Ntry>')));
    }

    public function test_csv_rows_are_not_booked_when_the_info_column_says_pending(): void
    {
        $this->assertTrue(CsvRow::isNotBooked('Umsatz vorgemerkt'));
        $this->assertTrue(CsvRow::isNotBooked('UMSATZ VORGEMERKT UND NICHT GEBUCHT'));
        foreach (['Umsatz gebucht', '', 'Kontostand'] as $info) {
            $this->assertFalse(CsvRow::isNotBooked($info), $info);
        }
    }

    /** The check after the import expects only what is imported. */
    public function test_the_summary_expects_booked_entries_only(): void
    {
        $entries = [['amount' => '10.00', 'ref' => 'A'], ['amount' => '4.00', 'ref' => 'B', 'status' => 'PDNG'], ['amount' => '3.00', 'status' => 'INFO']];
        foreach (['04', '08'] as $version) {
            $parsed = self::parse($version, $entries);
            $this->assertSame(['A'], array_keys($parsed['entries']));
            $this->assertSame([], $parsed['unaddressable_entries']);
            $this->assertSame([false, null, null, null], [$parsed['summary_available'], $parsed['count'], $parsed['credit_sum'], $parsed['net_entry']]);
        }
        $this->assertSame([true, 1], [self::parse('08', [$entries[0]])['summary_available'], self::parse('08', [$entries[0]])['count']]);
    }

    private static function parse(string $version, array $entries): array
    {
        $xml = (new CamtFixtureBuilder('camt.053', $version))->statement(['entries' => $entries])->toXml();
        return StatementSummary::parse(simplexml_load_string(preg_replace('/\sxmlns="[^"]+"/', '', $xml, 1)))[0];
    }
}
