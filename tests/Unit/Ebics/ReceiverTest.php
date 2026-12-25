<?php

namespace BankImport\Tests\Unit\Ebics;

use BankImport\Ebics\DurableFile;
use BankImport\Ebics\PackageArchive;
use BankImport\Ebics\ReceiptJournal;
use BankImport\Tests\Support\Ebics\ReceiverWorkspace;
use BankImport\Tests\Support\Ebics\ScriptedTransport;
use PHPUnit\Framework\TestCase;

/**
 * Rdzeń odbiornika EBICS (docs/specs/odbior-ebics.md §5, §6, §18): paczka jest trwale w archiwum,
 * zanim bank dostanie pozytywne potwierdzenie; żadna awaria nie gubi pliku ani nie tworzy drugiego.
 */
class ReceiverTest extends TestCase
{
    /** Fikcyjny kontener: treść nie ma znaczenia dla rdzenia, ważne są bajty. */
    private const PACKAGE_A = "PK\x03\x04 fikcyjny kontener A CH4299999000000000001";
    private const PACKAGE_B = "PK\x03\x04 fikcyjny kontener B";

    private ReceiverWorkspace $ws;

    protected function setUp(): void
    {
        $this->ws = new ReceiverWorkspace();
    }

    protected function tearDown(): void
    {
        $this->ws->remove();
    }

    private static function archived(string $data): string
    {
        return PackageArchive::fileName(hash('sha256', $data));
    }

    public function test_r1_no_data(): void
    {
        $report = $this->ws->receiver(new ScriptedTransport([]))->run();

        $this->assertSame([ReceiptJournal::RUN_STARTED, ReceiptJournal::NO_DATA, ReceiptJournal::RUN_FINISHED], $this->ws->events());
        $this->assertSame([], ReceiverWorkspace::files($this->ws->archive));
        $this->assertSame(0, $report->stored);
        $this->assertFalse($report->uncertain);
    }

    public function test_r2_package_is_archived_before_the_positive_receipt_then_handed_over(): void
    {
        $seenAtReceipt = [];
        $transport = new ScriptedTransport([['data' => self::PACKAGE_A, 'tx' => 'TX-1']], function () use (&$seenAtReceipt): void {
            $seenAtReceipt = ['archive' => ReceiverWorkspace::files($this->ws->archive), 'journal' => $this->ws->events()];
        });

        $report = $this->ws->receiver($transport)->run();

        $this->assertSame(['receipt:positive'], $transport->events);
        $this->assertSame([self::archived(self::PACKAGE_A)], $seenAtReceipt['archive']);
        $this->assertSame([ReceiptJournal::RUN_STARTED, ReceiptJournal::STORED], $seenAtReceipt['journal']);
        $this->assertSame(self::PACKAGE_A, file_get_contents($this->ws->archive . '/' . self::archived(self::PACKAGE_A)));
        $this->assertSame(self::PACKAGE_A, file_get_contents($this->ws->incoming . '/' . self::archived(self::PACKAGE_A)));
        $this->assertSame([
            ReceiptJournal::RUN_STARTED, ReceiptJournal::STORED, ReceiptJournal::ACKNOWLEDGED,
            ReceiptJournal::HANDED_OVER, ReceiptJournal::NO_DATA, ReceiptJournal::RUN_FINISHED,
        ], $this->ws->events());
        $stored = $this->ws->journal()[1];
        $this->assertSame(['transaction_id' => 'TX-1', 'sha256' => hash('sha256', self::PACKAGE_A), 'size' => strlen(self::PACKAGE_A)],
            array_intersect_key($stored, array_flip(['transaction_id', 'sha256', 'size'])));
        $this->assertSame(1, $report->stored);
    }

    public function test_r3_store_failure_sends_negative_receipt_and_stops(): void
    {
        // Archiwum niezapisywalne niezależnie od uprawnień procesu (testy bywają uruchamiane jako root).
        $this->ws->breakArchive();
        $transport = new ScriptedTransport([['data' => self::PACKAGE_A, 'tx' => 'TX-1'], ['data' => self::PACKAGE_B, 'tx' => 'TX-2']]);

        $report = $this->ws->receiver($transport)->run();

        $this->assertSame(['receipt:negative'], $transport->events);
        $this->assertSame(1, $transport->calls, 'no further download after a failed store');
        $this->assertSame([ReceiptJournal::RUN_STARTED, ReceiptJournal::STORE_FAILED, ReceiptJournal::NEGATIVE_RECEIPT, ReceiptJournal::RUN_FINISHED], $this->ws->events());
        $this->assertSame('', file_get_contents($this->ws->archive), 'nothing written in place of the archive');
        $this->assertSame([], ReceiverWorkspace::files($this->ws->incoming));
        $this->assertTrue($report->failed);
    }

    public function test_r4_same_bytes_again_keep_one_file_and_are_acknowledged(): void
    {
        $this->ws->receiver(new ScriptedTransport([['data' => self::PACKAGE_A, 'tx' => 'TX-1']]))->run();
        $transport = new ScriptedTransport([['data' => self::PACKAGE_A, 'tx' => 'TX-2']]);

        $this->ws->receiver($transport)->run();

        $this->assertSame(['receipt:positive'], $transport->events);
        $this->assertSame([self::archived(self::PACKAGE_A)], ReceiverWorkspace::files($this->ws->archive));
        $this->assertContains(ReceiptJournal::DUPLICATE_BYTES, $this->ws->events());
    }

    public function test_r5_lost_receipt_after_store_is_uncertain_but_nothing_is_lost(): void
    {
        $transport = new ScriptedTransport([['data' => self::PACKAGE_A, 'tx' => 'TX-1', 'receipt' => 'fails'], ['data' => self::PACKAGE_B, 'tx' => 'TX-2']]);

        $report = $this->ws->receiver($transport)->run();

        $this->assertTrue($report->uncertain);
        $this->assertSame(1, $transport->calls);
        $this->assertSame([self::archived(self::PACKAGE_A)], ReceiverWorkspace::files($this->ws->archive));
        $this->assertSame([self::archived(self::PACKAGE_A)], ReceiverWorkspace::files($this->ws->incoming));
        $this->assertSame([
            ReceiptJournal::RUN_STARTED, ReceiptJournal::STORED, ReceiptJournal::ACK_UNCERTAIN,
            ReceiptJournal::HANDED_OVER, ReceiptJournal::RUN_FINISHED,
        ], $this->ws->events());
    }

    public function test_r6_transport_failure_before_data_stores_nothing_and_logs_only_the_class(): void
    {
        $report = $this->ws->receiver(new ScriptedTransport([['fail_before_data' => true]]))->run();

        $this->assertTrue($report->failed);
        $this->assertSame([ReceiptJournal::RUN_STARTED, ReceiptJournal::TRANSPORT_FAILED, ReceiptJournal::RUN_FINISHED], $this->ws->events());
        $this->assertSame(\RuntimeException::class, $this->ws->journal()[1]['exception']);
        $this->assertStringNotContainsString('secret detail', (string) file_get_contents($this->ws->journalFile));
        $this->assertSame([], ReceiverWorkspace::files($this->ws->archive));
    }

    public function test_r7_leftovers_of_an_interrupted_store_are_not_packages_and_are_removed(): void
    {
        file_put_contents($this->ws->archive . '/' . DurableFile::TEMP_PREFIX . 'crashed', 'half');

        $this->ws->receiver(new ScriptedTransport([['data' => self::PACKAGE_A, 'tx' => 'TX-1']]))->run();

        $this->assertSame([self::archived(self::PACKAGE_A)], ReceiverWorkspace::files($this->ws->archive));
        $this->assertSame([self::archived(self::PACKAGE_A)], ReceiverWorkspace::files($this->ws->incoming));
    }

    public function test_r8_busy_lock_skips_the_run_without_contacting_the_bank(): void
    {
        file_put_contents($this->ws->requests . '/request-1.json', '{}');
        $holder = fopen($this->ws->lockFile, 'c');
        $this->assertTrue(flock($holder, LOCK_EX));
        $transport = new ScriptedTransport([['data' => self::PACKAGE_A, 'tx' => 'TX-1']]);

        try {
            $report = $this->ws->receiver($transport)->run();
        } finally {
            flock($holder, LOCK_UN);
            fclose($holder);
        }

        $this->assertTrue($report->skippedLocked);
        $this->assertSame(0, $transport->calls);
        $this->assertSame([ReceiptJournal::RUN_SKIPPED_LOCKED], $this->ws->events());
        $this->assertSame(['request-1.json'], ReceiverWorkspace::files($this->ws->requests));
    }

    public function test_r9_requests_served_by_a_run_are_removed(): void
    {
        file_put_contents($this->ws->requests . '/request-1.json', '{}');
        file_put_contents($this->ws->requests . '/request-2.json', '{}');

        $this->ws->receiver(new ScriptedTransport([]))->run();

        $this->assertSame([], ReceiverWorkspace::files($this->ws->requests));
        $served = array_values(array_filter($this->ws->journal(), static fn(array $row): bool => $row['event'] === ReceiptJournal::REQUESTS_SERVED));
        $this->assertSame(2, $served[0]['count']);
    }

    public function test_r10_package_limit_per_run(): void
    {
        $script = [];
        foreach (range(1, 3) as $i) {
            $script[] = ['data' => self::PACKAGE_B . $i, 'tx' => 'TX-' . $i];
        }
        $transport = new ScriptedTransport($script);

        $report = $this->ws->receiver($transport, 2)->run();

        $this->assertSame(2, $transport->calls);
        $this->assertSame(2, $report->stored);
        $this->assertContains(ReceiptJournal::LIMIT_REACHED, $this->ws->events());
    }

    public function test_r11_journal_lines_are_json_with_the_given_clock_and_without_content(): void
    {
        $this->ws->receiver(new ScriptedTransport([['data' => self::PACKAGE_A, 'tx' => 'TX-1', 'receipt' => 'fails']]))->run();

        foreach ($this->ws->journal() as $row) {
            $this->assertSame(ReceiverWorkspace::CLOCK, $row['time']);
            $this->assertSame(ReceiverWorkspace::RUN_ID, $row['run']);
        }
        $raw = (string) file_get_contents($this->ws->journalFile);
        $this->assertStringNotContainsString('CH4299999000000000001', $raw);
        $this->assertStringNotContainsString('fikcyjny kontener', $raw);
        $this->assertStringNotContainsString('receipt lost', $raw);
    }

    /** G2-1: paczka potwierdzona, ale nieprzekazana, trafia do `incoming/` w następnym przebiegu. */
    public function test_acknowledged_package_missing_from_incoming_is_handed_over_by_the_next_run(): void
    {
        rmdir($this->ws->incoming);
        touch($this->ws->incoming);
        $first = $this->ws->receiver(new ScriptedTransport([['data' => self::PACKAGE_A, 'tx' => 'TX-1']]))->run();
        $this->assertTrue($first->failed);
        $this->assertContains(ReceiptJournal::HANDOVER_FAILED, $this->ws->events());

        unlink($this->ws->incoming);
        mkdir($this->ws->incoming);
        $this->ws->receiver(new ScriptedTransport([]))->run();

        $this->assertSame([self::archived(self::PACKAGE_A)], ReceiverWorkspace::files($this->ws->incoming));
        $this->assertSame(self::PACKAGE_A, file_get_contents($this->ws->incoming . '/' . self::archived(self::PACKAGE_A)));
    }

    /** E-3: uszkodzona kopia w `incoming/` jest naprawiana z archiwum przy następnym przebiegu; poprawna zostaje. */
    public function test_e3_damaged_incoming_copy_is_repaired_by_the_next_run(): void
    {
        $this->ws->receiver(new ScriptedTransport([['data' => self::PACKAGE_A, 'tx' => 'TX-1'], ['data' => self::PACKAGE_B, 'tx' => 'TX-2']]))->run();
        $damaged = $this->ws->incoming . '/' . self::archived(self::PACKAGE_A);
        file_put_contents($damaged, '');
        unlink($this->ws->journalFile);

        $report = $this->ws->receiver(new ScriptedTransport([]))->run();

        $this->assertSame(self::PACKAGE_A, file_get_contents($damaged));
        $this->assertFalse($report->failed);
        $handedOver = array_values(array_filter($this->ws->journal(), static fn(array $row): bool => $row['event'] === ReceiptJournal::HANDED_OVER));
        $this->assertSame([hash('sha256', self::PACKAGE_A)], array_column($handedOver, 'sha256'), 'only the damaged copy is replaced');
    }

    /** G2-3: zapis paczki udany, ale wpis `stored` do dziennika nie: bez pozytywnego potwierdzenia. */
    public function test_failed_journal_entry_for_the_stored_package_means_no_positive_receipt(): void
    {
        $transport = new ScriptedTransport([['data' => self::PACKAGE_A, 'tx' => 'TX-1']]);
        $calls = 0;
        // Drugie wywołanie zegara to wpis `stored` (pierwsze: `run_started`; nie ma pozostałości do sprzątania).
        $clock = static function () use (&$calls): string {
            if (++$calls === 2) {
                throw new \RuntimeException('disk full');
            }
            return ReceiverWorkspace::CLOCK;
        };

        $report = $this->ws->receiver($transport, ReceiverWorkspace::MAX_PACKAGES, $clock)->run();

        $this->assertSame([], $transport->events, 'no receipt at all');
        $this->assertTrue($report->failed);
        $this->assertFalse($report->uncertain, 'the receipt was certainly not sent');
    }

    /** G2-3: duplikat w środku przebiegu nie zatrzymuje kolejnych paczek. */
    public function test_duplicate_in_the_middle_of_a_run_does_not_stop_it(): void
    {
        $this->ws->receiver(new ScriptedTransport([['data' => self::PACKAGE_A, 'tx' => 'TX-1']]))->run();
        $transport = new ScriptedTransport([['data' => self::PACKAGE_A, 'tx' => 'TX-2'], ['data' => self::PACKAGE_B, 'tx' => 'TX-3']]);

        $report = $this->ws->receiver($transport)->run();

        $this->assertSame(['receipt:positive', 'receipt:positive'], $transport->events);
        $this->assertSame(1, $report->duplicates);
        $this->assertSame(1, $report->stored);
    }

    /** G2-5: przyczyna z własnych kodów odbiornika trafia do dziennika (bez treści). */
    public function test_corrupted_archive_entry_is_reported_with_its_reason(): void
    {
        file_put_contents($this->ws->archive . '/' . self::archived(self::PACKAGE_A), 'uszkodzone');

        $this->ws->receiver(new ScriptedTransport([['data' => self::PACKAGE_A, 'tx' => 'TX-1']]))->run();

        $failed = array_values(array_filter($this->ws->journal(), static fn(array $row): bool => $row['event'] === ReceiptJournal::STORE_FAILED));
        $this->assertSame('archive_content_mismatch', $failed[0]['reason']);
    }

    /** G2-6: identyfikator transakcji od banku z niepoprawnym UTF-8 nie blokuje zapisu ani potwierdzenia. */
    public function test_invalid_utf8_transaction_id_does_not_block_the_package(): void
    {
        $transport = new ScriptedTransport([['data' => self::PACKAGE_A, 'tx' => "TX-\xFF"]]);

        $report = $this->ws->receiver($transport)->run();

        $this->assertSame(['receipt:positive'], $transport->events);
        $this->assertSame(1, $report->stored);
    }

    /** G2-9: transport zgłasza brak danych po wywołaniu zapisu: zapisana paczka i tak jest przekazana. */
    public function test_stored_package_is_handed_over_even_if_the_transport_then_reports_no_data(): void
    {
        $transport = new ScriptedTransport([['data' => self::PACKAGE_A, 'tx' => 'TX-1', 'result' => 'no_data']]);

        $this->ws->receiver($transport)->run();

        $this->assertSame([self::archived(self::PACKAGE_A)], ReceiverWorkspace::files($this->ws->incoming));
    }
}
