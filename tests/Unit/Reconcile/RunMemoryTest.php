<?php

namespace BankImport\Tests\Unit\Reconcile;

use BankImport\Reconcile\LedgerAccount;
use BankImport\Reconcile\ReconcileOutcome;
use BankImport\Reconcile\ReconcileService;
use BankImport\Reconcile\RunMemory;
use BankImport\Tests\Support\CamtFixtureBuilder;
use BankImport\Tests\Support\InMemoryLedger;
use BankImport\Tests\Support\MatchInputBuilder as B;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/**
 * Pamięć przeliczenia szacowana z treści plików przed obliczeniem (docs/specs/tryb-uzgadniaj.md §39.3).
 */
final class RunMemoryTest extends TestCase
{
    private const POSITIONS = 5000;
    /** Szacunek do zmierzonego szczytu: raczej za duży (odmowa z komunikatem) niż za mały (urwana strona). */
    private const LOWEST_RATIO = 0.9;
    private const HIGHEST_RATIO = 1.6;

    /** @return array<string, array{list<int>}> szczegółów na kolejne wpisy, w kółko */
    public static function shapes(): array
    {
        return [
            'wpisy bez szczegółów' => [[0]], 'jeden szczegół na wpis' => [[1]], 'paczki po 20' => [[20]],
            'paczki między wpisami bez szczegółów' => [array_merge([20], array_fill(0, 20, 0))],
        ];
    }

    /**
     * @param list<int> $shape
     * @return array{0: string, 1: list<\BankImport\Reconcile\LedgerLine>}
     */
    private static function file(int $positions, array $shape): array
    {
        $entries = [];
        $lines = [];
        for ($i = 0, $id = 0; $id < $positions; $i++) {
            $details = $shape[$i % count($shape)];
            $parts = [];
            for ($j = 0; $j < max(1, $details); $j++) {
                $amount = 1000 + $i * 7 + $j;
                $parts[] = ['amount' => CamtFixtureBuilder::decimal($amount), 'cd' => 'CRDT', 'e2e' => 'E2E-' . $i . '-' . $j, 'debtor' => 'Fikcja Kunde AG'];
                $lines[] = B::line(++$id, $amount, '2026-01-15');
            }
            $sum = array_sum(array_map(static fn(array $p): int => CamtFixtureBuilder::cents($p['amount']), $parts));
            $entries[] = ['cd' => 'CRDT', 'amount' => CamtFixtureBuilder::decimal($sum), 'bookingDate' => '2026-01-15', 'ref' => 'REF-' . $i]
                + ($details === 0 ? [] : ['details' => $parts]) + ($details > 1 ? ['batch' => (string) $details] : []);
        }
        return [(new CamtFixtureBuilder())->statement(['id' => 'STMT-M', 'from' => '2026-01-01', 'to' => '2026-01-31', 'entries' => $entries])->toXml(), $lines];
    }

    /** Osobny proces: szczyt pamięci wcześniejszych testów zaniżyłby pomiar. */
    #[RunInSeparateProcess]
    #[DataProvider('shapes')]
    public function test_wy4_the_estimate_is_close_to_the_measured_peak(array $shape): void
    {
        [$content, $lines] = self::file(self::POSITIONS, $shape);
        $account = new LedgerAccount(1, B::ACCOUNT_ID, 'CHF', CamtFixtureBuilder::IBAN, null);
        $warm = self::file(1, [0]);
        ReconcileService::run($account, new InMemoryLedger($warm[1]), [1 => $warm[0]], []);
        $before = memory_get_usage();

        $outcome = ReconcileService::run($account, new InMemoryLedger($lines), [1 => $content], []);

        $this->assertSame(ReconcileOutcome::STATUS_COMPUTED, $outcome->status, (string) $outcome->refusal);
        $peak = memory_get_peak_usage() - $before;
        $ratio = RunMemory::needed($content) / $peak;
        $this->assertGreaterThan(self::LOWEST_RATIO, $ratio);
        $this->assertLessThan(self::HIGHEST_RATIO, $ratio);
    }

    public function test_wy4_counts_entries_and_details_whatever_the_namespace_prefix(): void
    {
        $this->assertSame(0, RunMemory::needed('<Document/>'));
        $entry = RunMemory::needed('<Ntry><Amt/></Ntry>');
        $this->assertGreaterThan(0, $entry);
        $this->assertSame($entry, RunMemory::needed('<ns:Ntry><ns:NtryDtls><ns:TxDtls></ns:TxDtls></ns:NtryDtls></ns:Ntry>'));
        $batch = '<Ntry><NtryDtls>' . str_repeat('<TxDtls></TxDtls>', 3) . '</NtryDtls></Ntry>';
        $this->assertSame(3 * $entry, RunMemory::needed($batch));
        $this->assertSame(5 * $entry, RunMemory::needed('<Ntry></Ntry>' . $batch . '<Ntry></Ntry>'), 'każdy wpis osobno');
        $this->assertSame($entry, RunMemory::needed('<TxsSummry><TtlNetNtry></TtlNetNtry></TxsSummry><Ntry></Ntry >'), 'podsumowanie nie jest wpisem');
        $this->assertSame(5 * $entry, RunMemory::needed(mb_convert_encoding('<Ntry></Ntry>' . $batch . '<Ntry></Ntry>', 'UTF-16', 'UTF-8')), 'UTF-16');
    }

    public function test_wy4_reads_the_php_memory_limit(): void
    {
        $this->assertNull(RunMemory::limitBytes('-1'));
        $this->assertSame(256 * 1024 * 1024, RunMemory::limitBytes('256M'));
        $this->assertSame(2 * 1024 * 1024 * 1024, RunMemory::limitBytes('2g'));
        $this->assertSame(512 * 1024, RunMemory::limitBytes('512K'));
        $this->assertSame(1048576, RunMemory::limitBytes('1048576'));
        $this->assertNull(RunMemory::limitBytes('0x10000000'), 'nieodczytany zapis nie odmawia niczego');
    }
}
