<?php

namespace BankImport\Tests\Unit\Ebics;

use BankImport\Ebics\ReceiptJournal;
use BankImport\Tests\Support\Ebics\ReceiverWorkspace;
use PHPUnit\Framework\TestCase;

/** Dziennik odbioru (docs/specs/odbior-ebics.md §6, §22): całe wiersze i uprawnienia pliku. */
class ReceiptJournalTest extends TestCase
{
    private ReceiverWorkspace $ws;

    protected function setUp(): void
    {
        $this->ws = new ReceiverWorkspace();
    }

    protected function tearDown(): void
    {
        $this->ws->remove();
    }

    private function journal(): ReceiptJournal
    {
        return new ReceiptJournal($this->ws->journalFile, static fn(): string => ReceiverWorkspace::CLOCK, ReceiverWorkspace::RUN_ID, ReceiverWorkspace::FILE_MODE);
    }

    /** Zapis przerwany w środku wiersza (brak miejsca) nie skleja się z następnym zdarzeniem. */
    public function test_record_after_a_partly_written_line_starts_a_new_line(): void
    {
        $this->journal()->record(ReceiptJournal::RUN_STARTED);
        $partial = '{"time":"2026-12-19T06:00:00+00:00","run":"ru';
        file_put_contents($this->ws->journalFile, $partial, FILE_APPEND);

        $this->journal()->record(ReceiptJournal::NO_DATA);
        $this->journal()->record(ReceiptJournal::RUN_FINISHED);

        $lines = explode("\n", (string) file_get_contents($this->ws->journalFile));
        $this->assertCount(5, $lines, 'three events, the partial line and the final line end');
        $this->assertSame($partial, $lines[1], 'the partial line stays as evidence');
        $this->assertSame(ReceiptJournal::NO_DATA, json_decode($lines[2], true)['event'] ?? null);
        $this->assertSame(ReceiptJournal::RUN_FINISHED, json_decode($lines[3], true)['event'] ?? null);
        $this->assertSame('', $lines[4]);
    }

    /** Nowy dziennik ma tryb z konfiguracji niezależnie od umask; tryb istniejącego ustala administrator. */
    public function test_new_journal_has_the_configured_mode_whatever_the_umask(): void
    {
        foreach ([0, 0077] as $umask) {
            $previous = umask($umask);
            try {
                $this->journal()->record(ReceiptJournal::RUN_STARTED);
            } finally {
                umask($previous);
            }
            clearstatcache();
            $this->assertSame(ReceiverWorkspace::FILE_MODE, fileperms($this->ws->journalFile) & 0777);
            unlink($this->ws->journalFile);
        }

        $this->journal()->record(ReceiptJournal::RUN_STARTED);
        chmod($this->ws->journalFile, 0600);
        $this->journal()->record(ReceiptJournal::RUN_FINISHED);
        clearstatcache();
        $this->assertSame(0600, fileperms($this->ws->journalFile) & 0777);
    }

    /** Bramka 2, N1: pierwszy zapis nie doszedł do skutku (brak miejsca, przerwanie), a plik już powstał. */
    public function test_journal_left_empty_by_an_interrupted_first_write_gets_the_configured_mode(): void
    {
        touch($this->ws->journalFile);
        chmod($this->ws->journalFile, 0600);

        $this->journal()->record(ReceiptJournal::RUN_STARTED);

        clearstatcache();
        $this->assertSame(ReceiverWorkspace::FILE_MODE, fileperms($this->ws->journalFile) & 0777);
    }
}
