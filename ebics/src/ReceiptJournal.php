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

    /** @param callable(): string $clock czas zdarzenia (ISO 8601), podawany przez wywołującego */
    public function __construct(private string $file, callable $clock, private string $runId)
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
        $created = !is_file($this->file);
        $handle = @fopen($this->file, 'ab');
        if ($handle === false) {
            throw new ReceiverFailure('journal_open_failed');
        }
        $written = fwrite($handle, $line) === strlen($line) && fflush($handle) && fsync($handle);
        fclose($handle);
        if (!$written) {
            throw new ReceiverFailure('journal_write_failed');
        }
        if ($created) {
            // Nowy plik dziennika: utrwalamy też jego wpis w katalogu.
            DurableFile::syncExisting($this->file);
        }
    }
}
