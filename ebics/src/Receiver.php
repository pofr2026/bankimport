<?php

namespace BankImport\Ebics;

/**
 * Jeden przebieg odbiornika EBICS (docs/specs/odbior-ebics.md §5, §18): pobiera paczki jedna po
 * drugiej, każdą zapisuje trwale w archiwum ZANIM transport wyśle pozytywne potwierdzenie, potem
 * przekazuje kopię do modułu. Każda niepewność kończy przebieg: następny zacznie od stanu banku
 * i archiwum, a powtórzone bajty rozpozna archiwum.
 */
final class Receiver
{
    public function __construct(
        private DownloadTransport $transport,
        private PackageArchive $archive,
        private ReceiptJournal $journal,
        private RunLock $lock,
        private Spool $spool,
        private int $maxPackagesPerRun
    ) {
        if ($maxPackagesPerRun <= 0) {
            throw new \InvalidArgumentException('max_packages_not_positive');
        }
    }

    public function run(): RunReport
    {
        $report = new RunReport();
        if (!$this->lock->acquire()) {
            $report->skippedLocked = true;
            $this->journal->record(ReceiptJournal::RUN_SKIPPED_LOCKED);
            return $report;
        }
        try {
            $this->journal->record(ReceiptJournal::RUN_STARTED);
            $leftovers = $this->archive->removeLeftovers() + $this->spool->removeLeftovers();
            if ($leftovers > 0) {
                $this->journal->record(ReceiptJournal::LEFTOVERS_REMOVED, ['count' => $leftovers]);
            }
            $this->recoverHandovers($report);
            $requests = $this->spool->pendingRequests();
            $this->downloadAll($report);
            if ($requests !== []) {
                $this->journal->record(ReceiptJournal::REQUESTS_SERVED, ['count' => $this->spool->markServed($requests)]);
            }
            $this->journal->record(ReceiptJournal::RUN_FINISHED, [
                'stored' => $report->stored, 'uncertain' => $report->uncertain, 'failed' => $report->failed,
            ]);
            return $report;
        } finally {
            $this->lock->release();
        }
    }

    /**
     * Archiwum jest źródłem prawdy (§5): paczka, która jest w archiwum, a w `incoming/` jej nie ma
     * albo ma inną treść (przerwanie między potwierdzeniem a przekazaniem, błąd przekazania,
     * uszkodzona kopia), trafia tam teraz. Moduł nie usuwa plików z `incoming/` (D62-e), więc brak
     * kopii zawsze oznacza zaległość. Skrót kopii liczony jest co przebieg (raz dziennie i na żądanie).
     */
    private function recoverHandovers(RunReport $report): void
    {
        foreach ($this->archive->packages() as $package) {
            if (!$this->spool->hasCopy($package)) {
                $this->handOver($package, $report);
            }
        }
    }

    private function downloadAll(RunReport $report): void
    {
        for ($handled = 0; $handled < $this->maxPackagesPerRun; $handled++) {
            if (!$this->downloadOne($report)) {
                return;
            }
        }
        $this->journal->record(ReceiptJournal::LIMIT_REACHED, ['count' => $handled]);
    }

    /** @return bool czy pobierać dalej */
    private function downloadOne(RunReport $report): bool
    {
        $stored = null;
        $persistReturned = false;
        $persist = function (string $orderData, string $transactionId) use (&$stored, &$persistReturned, $report): bool {
            try {
                $stored = $this->archive->store($orderData);
            } catch (\Throwable $error) {
                $this->journal->record(ReceiptJournal::STORE_FAILED, ['transaction_id' => $transactionId] + self::describe($error));
                $persistReturned = true;
                return false;
            }
            // Wyjątek z dziennika wychodzi stąd do transportu: bez wpisu `stored` nie ma potwierdzenia.
            $this->journal->record($stored->alreadyArchived() ? ReceiptJournal::DUPLICATE_BYTES : ReceiptJournal::STORED, [
                'transaction_id' => $transactionId, 'sha256' => $stored->sha256(), 'size' => $stored->size(),
            ]);
            if ($stored->alreadyArchived()) {
                $report->duplicates++;
            } else {
                $report->stored++;
            }
            $persistReturned = true;
            return true;
        };

        try {
            $result = $this->transport->downloadOne($persist);
        } catch (\Throwable $error) {
            return $this->afterTransportFailure($error, $stored, $persistReturned, $report);
        }

        if ($stored === null) {
            if ($persistReturned) {
                $report->failed = true;
                $this->journal->record(ReceiptJournal::NEGATIVE_RECEIPT, ['transaction_id' => $result->transactionId()]);
            } else {
                $this->journal->record(ReceiptJournal::NO_DATA);
            }
            return false;
        }
        if (!$result->hadData()) {
            // Transport wbrew umowie zgłosił brak danych po zapisie: stan potwierdzenia nieznany.
            $report->uncertain = true;
            $this->journal->record(ReceiptJournal::ACK_UNCERTAIN, ['sha256' => $stored->sha256()]);
            $this->handOver($stored, $report);
            return false;
        }
        $this->journal->record(ReceiptJournal::ACKNOWLEDGED, ['transaction_id' => $result->transactionId(), 'sha256' => $stored->sha256()]);
        return $this->handOver($stored, $report);
    }

    /**
     * Wyjątek transportu. Przed zapisem: nic nie przyszło. Po zapisie, ale przed powrotem `$persist`
     * (np. błąd dziennika): potwierdzenie na pewno nie odeszło. Po powrocie `$persist`: dane są
     * w archiwum, a potwierdzenie mogło dojść albo nie (§5 krok 6).
     */
    private function afterTransportFailure(\Throwable $error, ?StoredPackage $stored, bool $persistReturned, RunReport $report): bool
    {
        if ($stored !== null && $persistReturned) {
            $report->uncertain = true;
            $this->journal->record(ReceiptJournal::ACK_UNCERTAIN, ['sha256' => $stored->sha256()] + self::describe($error));
        } else {
            $report->failed = true;
            $this->tryRecord(ReceiptJournal::TRANSPORT_FAILED, self::describe($error));
        }
        if ($stored !== null) {
            $this->handOver($stored, $report);
        }
        return false;
    }

    /** @return bool czy przekazanie się udało (paczka i tak jest w archiwum) */
    private function handOver(StoredPackage $stored, RunReport $report): bool
    {
        try {
            $this->spool->handOver($stored);
        } catch (\Throwable $error) {
            $report->failed = true;
            $this->journal->record(ReceiptJournal::HANDOVER_FAILED, ['sha256' => $stored->sha256()] + self::describe($error));
            return false;
        }
        $this->journal->record(ReceiptJournal::HANDED_OVER, ['sha256' => $stored->sha256()]);
        return true;
    }

    /** Wpis, który nie może przesłonić pierwotnego błędu (dziennik bywa jego przyczyną). */
    private function tryRecord(string $event, array $fields): void
    {
        try {
            $this->journal->record($event, $fields);
        } catch (\Throwable $ignored) {
            // Pierwotny błąd jest już w raporcie przebiegu; drugi błąd dziennika niczego nie zmienia.
        }
    }

    /**
     * Opis wyjątku do dziennika i na stderr polecenia: klasa i — tylko dla własnych błędów odbiornika —
     * kod przyczyny. Komunikat obcego wyjątku może zawierać tekst odpowiedzi banku, więc nigdy nie jest
     * zapisywany.
     *
     * @return array{exception: string, reason?: string}
     */
    public static function describe(\Throwable $error): array
    {
        $fields = ['exception' => get_class($error)];
        if ($error instanceof ReceiverFailure) {
            $fields['reason'] = $error->reason();
        }
        return $fields;
    }
}
