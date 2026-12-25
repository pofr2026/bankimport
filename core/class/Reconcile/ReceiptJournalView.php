<?php

namespace BankImport\Reconcile;

/**
 * Odczyt dziennika odbiornika EBICS przez moduł (docs/specs/odbior-ebics.md §6, §11, §21.2 pkt 10):
 * ostatni przebieg, stan odbiornika każdej paczki (po SHA-256 kontenera) i ostatni błąd. Dziennik
 * zawiera wyłącznie pola z listy dozwolonej odbiornika (bez treści, IBAN i kluczy), a moduł i tak
 * bierze z niego tylko czas, zdarzenie, liczby, SHA-256 i kod przyczyny.
 *
 * Moduł nie ładuje kodu odbiornika (osobny pakiet, poza paczką modułu), więc nazwy zdarzeń są
 * stałymi tej klasy; ReceiptJournalViewTest sprawdza, że są równe stałym `ebics/src/ReceiptJournal`.
 * Klej podaje końcówkę pliku; wiersz niebędący poprawnym zdarzeniem jest pomijany.
 */
final class ReceiptJournalView
{
    public const RUN_STARTED = 'run_started';
    public const RUN_SKIPPED_LOCKED = 'run_skipped_locked';
    public const RUN_FINISHED = 'run_finished';
    public const STORED = 'stored';
    public const DUPLICATE_BYTES = 'duplicate_bytes';
    public const ACKNOWLEDGED = 'acknowledged';
    public const ACK_UNCERTAIN = 'ack_uncertain';
    public const HANDED_OVER = 'handed_over';
    public const STORE_FAILED = 'store_failed';
    public const NEGATIVE_RECEIPT = 'negative_receipt';
    public const TRANSPORT_FAILED = 'transport_failed';
    public const HANDOVER_FAILED = 'handover_failed';

    /** Zdarzenia, które mówią, w jakim stanie odbiornik zostawił paczkę (ostatnie wygrywa). */
    public const RECEIPT_EVENTS = [self::STORED, self::DUPLICATE_BYTES, self::ACKNOWLEDGED, self::ACK_UNCERTAIN];
    /** Błędy przebiegu pokazywane z kodem przyczyny (ACK_UNCERTAIN tylko wtedy, gdy ma przyczynę). */
    public const FAILURE_EVENTS = [self::TRANSPORT_FAILED, self::STORE_FAILED, self::NEGATIVE_RECEIPT, self::HANDOVER_FAILED];
    /** Zdarzenia, którymi przebieg się zaczyna albo kończy. */
    public const RUN_END_EVENTS = [self::RUN_STARTED, self::RUN_FINISHED, self::RUN_SKIPPED_LOCKED];

    /** A SHA-256 in lower-case hex, as the receiver names packages (also the module's check of a package name). */
    public const SHA256 = '/\A[0-9a-f]{64}\z/';

    /**
     * @param string $tail      końcówka dziennika (wiersze JSON)
     * @param bool   $truncated czy końcówka zaczyna się w środku pliku (pierwszy wiersz może być ucięty)
     * @return array{lastRun: ?array{event: string, time: string, stored: ?int, uncertain: ?bool, failed: ?bool},
     *               packages: array<string, array{receipt: string, time: string, handedOver: bool}>,
     *               lastFailure: ?array{event: string, time: string, reason: ?string}}
     */
    public static function read(string $tail, bool $truncated): array
    {
        $lines = explode("\n", $tail);
        if ($truncated) {
            array_shift($lines);
        }
        $view = ['lastRun' => null, 'packages' => [], 'lastFailure' => null];
        foreach ($lines as $line) {
            $record = json_decode($line, true);
            if (!is_array($record) || !is_string($record['event'] ?? null) || !is_string($record['time'] ?? null)) {
                continue;
            }
            self::apply($view, $record['event'], $record['time'], $record);
        }
        return $view;
    }

    /** @param array<string, mixed> $record */
    private static function apply(array &$view, string $event, string $time, array $record): void
    {
        if (in_array($event, self::RUN_END_EVENTS, true)) {
            $view['lastRun'] = ['event' => $event, 'time' => $time, 'stored' => self::typed($record, 'stored', 'is_int'),
                'uncertain' => self::typed($record, 'uncertain', 'is_bool'), 'failed' => self::typed($record, 'failed', 'is_bool')];
            return;
        }
        $reason = self::typed($record, 'reason', 'is_string');
        if (in_array($event, self::FAILURE_EVENTS, true) || ($event === self::ACK_UNCERTAIN && $reason !== null)) {
            $view['lastFailure'] = ['event' => $event, 'time' => $time, 'reason' => $reason];
        }
        $sha = $record['sha256'] ?? null;
        if (!is_string($sha) || preg_match(self::SHA256, $sha) !== 1) {
            return;
        }
        if (in_array($event, self::RECEIPT_EVENTS, true)) {
            $view['packages'][$sha] = ['receipt' => $event, 'time' => $time, 'handedOver' => $view['packages'][$sha]['handedOver'] ?? false];
        } elseif ($event === self::HANDED_OVER && isset($view['packages'][$sha])) {
            $view['packages'][$sha]['handedOver'] = true;
        }
    }

    /**
     * @param array<string, mixed> $record
     * @return mixed wartość pola, gdy ma oczekiwany typ, inaczej null
     */
    private static function typed(array $record, string $field, callable $is)
    {
        return isset($record[$field]) && $is($record[$field]) ? $record[$field] : null;
    }
}
