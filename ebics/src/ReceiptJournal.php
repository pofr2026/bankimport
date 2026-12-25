<?php

namespace BankImport\Ebics;

/**
 * Dziennik odbioru (docs/specs/odbior-ebics.md §6): jeden wiersz JSON na zdarzenie, dopisywany
 * i utrwalany (`fsync`) od razu. Zawiera tylko czas, przebieg, zdarzenie i pola z listy
 * dozwolonej; nigdy treść paczki, komunikat wyjątku, IBAN ani materiał kluczy (EB-21).
 */
final class ReceiptJournal
{
    public const RUN_STARTED = 'run_started';
    public const RUN_SKIPPED_LOCKED = 'run_skipped_locked';
    public const LEFTOVERS_REMOVED = 'leftovers_removed';
    public const NO_DATA = 'no_data';
    public const STORED = 'stored';
    public const DUPLICATE_BYTES = 'duplicate_bytes';
    public const STORE_FAILED = 'store_failed';
    public const ACKNOWLEDGED = 'acknowledged';
    public const NEGATIVE_RECEIPT = 'negative_receipt';
    public const ACK_UNCERTAIN = 'ack_uncertain';
    public const TRANSPORT_FAILED = 'transport_failed';
    public const HANDED_OVER = 'handed_over';
    public const HANDOVER_FAILED = 'handover_failed';
    public const LIMIT_REACHED = 'limit_reached';
    public const REQUESTS_SERVED = 'requests_served';
    public const RUN_FINISHED = 'run_finished';

    /** Pola, które wolno zapisać; inne są odrzucane, żeby nic poufnego nie trafiło do dziennika. */
    private const ALLOWED_FIELDS = ['transaction_id', 'sha256', 'size', 'count', 'exception', 'reason', 'stored', 'uncertain', 'failed'];
    /** Niepoprawne UTF-8 (np. w identyfikatorze transakcji od banku) jest zastępowane, nie blokuje paczki. */
    private const JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR;

    /** @var callable(): string */
    private $clock;

    /**
     * @param callable(): string $clock czas zdarzenia (ISO 8601), podawany przez wywołującego
     * @param int $mode uprawnienia nowego (pustego) pliku dziennika (czyta go moduł, jak kopie w `incoming/`)
     */
    public function __construct(private string $file, callable $clock, private string $runId, private int $mode)
    {
        $this->clock = $clock;
    }

    /** @param array<string, scalar|null> $fields */
    public function record(string $event, array $fields = []): void
    {
        foreach ($fields as $name => $value) {
            if (!in_array($name, self::ALLOWED_FIELDS, true) || !(is_scalar($value) || $value === null)) {
                throw new \InvalidArgumentException('journal_field_not_allowed');
            }
        }
        $line = json_encode(['time' => ($this->clock)(), 'run' => $this->runId, 'event' => $event] + $fields, self::JSON_FLAGS) . "\n";
        $handle = DurableFile::openPrivate($this->file, 'a+b');
        if ($handle === false) {
            throw new ReceiverFailure('journal_open_failed');
        }
        // Pusty plik to nowy dziennik, także gdy poprzedni pierwszy zapis nie doszedł do skutku.
        $new = (fstat($handle)['size'] ?? 0) === 0;
        if ($new && !@chmod($this->file, $this->mode)) {
            fclose($handle);
            throw new ReceiverFailure('journal_open_failed');
        }
        if (self::endsInsideLine($handle)) {
            $line = "\n" . $line;
        }
        $written = fwrite($handle, $line) === strlen($line) && fflush($handle) && fsync($handle);
        fclose($handle);
        if (!$written) {
            throw new ReceiverFailure('journal_write_failed');
        }
        if ($new) {
            // Nowy plik dziennika: utrwalamy też jego wpis w katalogu.
            DurableFile::syncExisting($this->file);
        }
    }

    /**
     * Czy ostatni zapis urwał się w środku wiersza (np. brak miejsca). Urwany wiersz zostaje jako ślad.
     *
     * @param resource $handle
     */
    private static function endsInsideLine($handle): bool
    {
        return fseek($handle, -1, SEEK_END) === 0 && fread($handle, 1) !== "\n";
    }
}
