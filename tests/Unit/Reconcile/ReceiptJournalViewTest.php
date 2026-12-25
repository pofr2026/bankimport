<?php

namespace BankImport\Tests\Unit\Reconcile;

use BankImport\Ebics\ReceiptJournal;
use BankImport\Reconcile\ReceiptJournalView;
use PHPUnit\Framework\TestCase;

/**
 * Odczyt dziennika odbiornika przez moduł (docs/specs/odbior-ebics.md §6, §11, §21.2 pkt 10; D63-13):
 * ostatni przebieg, stan odbiornika każdej paczki po SHA-256, ostatni błąd. Moduł nie ładuje kodu
 * odbiornika, więc nazwy zdarzeń są jego stałymi; test kontraktowy pilnuje, że są równe stałym
 * `ebics/src/ReceiptJournal`.
 */
final class ReceiptJournalViewTest extends TestCase
{
    private const SHA_A = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const SHA_B = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    /** @param array<string, scalar|null> $fields */
    private static function line(string $time, string $event, array $fields = []): string
    {
        return json_encode(['time' => $time, 'run' => 'r1', 'event' => $event] + $fields) . "\n";
    }

    public function test_d63_13_event_names_equal_the_receiver_constants(): void
    {
        $receiver = (new \ReflectionClass(ReceiptJournal::class))->getConstants();
        $view = (new \ReflectionClass(ReceiptJournalView::class))->getConstants();
        $events = array_filter($view, static fn($value, string $name): bool => is_string($value) && isset($receiver[$name]), ARRAY_FILTER_USE_BOTH);
        $this->assertNotEmpty($events);
        foreach ($events as $name => $value) {
            $this->assertSame($receiver[$name], $value, $name);
        }
        foreach (array_merge(ReceiptJournalView::RECEIPT_EVENTS, ReceiptJournalView::FAILURE_EVENTS, ReceiptJournalView::RUN_END_EVENTS) as $event) {
            $this->assertContains($event, $receiver, 'every event the view reads is one the receiver writes');
        }
    }

    public function test_d63_13_last_run_package_states_and_last_failure(): void
    {
        $journal = self::line('2026-03-02T06:00:00+01:00', ReceiptJournalView::RUN_STARTED)
            . self::line('2026-03-02T06:00:01+01:00', ReceiptJournalView::STORED, ['transaction_id' => 'T1', 'sha256' => self::SHA_A, 'size' => 10])
            . self::line('2026-03-02T06:00:02+01:00', ReceiptJournalView::ACKNOWLEDGED, ['transaction_id' => 'T1', 'sha256' => self::SHA_A])
            . self::line('2026-03-02T06:00:02+01:00', ReceiptJournalView::HANDED_OVER, ['sha256' => self::SHA_A])
            . self::line('2026-03-02T06:00:03+01:00', ReceiptJournalView::STORED, ['transaction_id' => 'T2', 'sha256' => self::SHA_B, 'size' => 10])
            . self::line('2026-03-02T06:00:04+01:00', ReceiptJournalView::ACK_UNCERTAIN, ['sha256' => self::SHA_B, 'exception' => 'X'])
            . self::line('2026-03-02T06:00:04+01:00', ReceiptJournalView::HANDED_OVER, ['sha256' => self::SHA_B])
            . self::line('2026-03-02T06:00:05+01:00', ReceiptJournalView::RUN_FINISHED, ['stored' => 2, 'uncertain' => true, 'failed' => false]);

        $view = ReceiptJournalView::read($journal, false);

        $this->assertSame(['event' => ReceiptJournalView::RUN_FINISHED, 'time' => '2026-03-02T06:00:05+01:00', 'stored' => 2, 'uncertain' => true, 'failed' => false], $view['lastRun']);
        $this->assertSame([
            self::SHA_A => ['receipt' => ReceiptJournalView::ACKNOWLEDGED, 'time' => '2026-03-02T06:00:02+01:00', 'handedOver' => true],
            self::SHA_B => ['receipt' => ReceiptJournalView::ACK_UNCERTAIN, 'time' => '2026-03-02T06:00:04+01:00', 'handedOver' => true],
        ], $view['packages']);
        $this->assertNull($view['lastFailure']);
    }

    public function test_d63_13_failure_keeps_its_reason_code_and_locked_run_counts_as_a_run(): void
    {
        $journal = self::line('2026-03-03T06:00:00+01:00', ReceiptJournalView::RUN_STARTED)
            . self::line('2026-03-03T06:00:01+01:00', ReceiptJournalView::TRANSPORT_FAILED, ['exception' => 'BankImport\\Ebics\\ReceiverFailure', 'reason' => 'bank_key_mismatch'])
            . self::line('2026-03-03T06:00:02+01:00', ReceiptJournalView::RUN_FINISHED, ['stored' => 0, 'uncertain' => false, 'failed' => true])
            . self::line('2026-03-03T07:00:00+01:00', ReceiptJournalView::RUN_SKIPPED_LOCKED);

        $view = ReceiptJournalView::read($journal, false);

        $this->assertSame(['event' => ReceiptJournalView::TRANSPORT_FAILED, 'time' => '2026-03-03T06:00:01+01:00', 'reason' => 'bank_key_mismatch'], $view['lastFailure']);
        $this->assertSame(ReceiptJournalView::RUN_SKIPPED_LOCKED, $view['lastRun']['event']);
        $this->assertSame(['stored' => null, 'uncertain' => null, 'failed' => null], array_intersect_key($view['lastRun'], ['stored' => 0, 'uncertain' => 0, 'failed' => 0]));
    }

    /** Bramka 2, N2: niepewne potwierdzenie z kodem przyczyny jest pokazywane z tym kodem. */
    public function test_uncertain_acknowledgement_with_a_reason_is_the_last_failure(): void
    {
        $view = ReceiptJournalView::read(
            self::line('2026-03-03T06:00:01+01:00', ReceiptJournalView::ACK_UNCERTAIN, ['sha256' => self::SHA_A, 'reason' => 'receipt_not_accepted']),
            false
        );

        $this->assertSame(['event' => ReceiptJournalView::ACK_UNCERTAIN, 'time' => '2026-03-03T06:00:01+01:00', 'reason' => 'receipt_not_accepted'], $view['lastFailure']);
        $this->assertSame(ReceiptJournalView::ACK_UNCERTAIN, $view['packages'][self::SHA_A]['receipt']);
    }

    public function test_d63_13_broken_lines_and_a_cut_first_line_are_skipped(): void
    {
        $journal = 'e":"stored","sha256":"' . self::SHA_A . "\"}\n"
            . "not json\n"
            . json_encode(['event' => ReceiptJournalView::STORED]) . "\n"
            . self::line('2026-03-04T06:00:00+01:00', ReceiptJournalView::STORED, ['sha256' => 'NOT-A-HASH'])
            . self::line('2026-03-04T06:00:01+01:00', ReceiptJournalView::STORED, ['sha256' => self::SHA_B]);

        $view = ReceiptJournalView::read($journal, true);

        $this->assertSame([self::SHA_B], array_keys($view['packages']));
        $this->assertSame(ReceiptJournalView::STORED, $view['packages'][self::SHA_B]['receipt']);
        $this->assertFalse($view['packages'][self::SHA_B]['handedOver']);
        $this->assertNull($view['lastRun']);
    }

    public function test_empty_journal(): void
    {
        $this->assertSame(['lastRun' => null, 'packages' => [], 'lastFailure' => null], ReceiptJournalView::read('', false));
    }
}
