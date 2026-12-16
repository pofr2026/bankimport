<?php

namespace BankImport\Tests\Unit\Reconcile;

use BankImport\Reconcile\CamtDetailLinker;
use BankImport\Reconcile\CamtParser;
use BankImport\Reconcile\CanonicalStatement;
use BankImport\Reconcile\StatementChecks;
use BankImport\Tests\Support\CamtFixtureBuilder;
use BankImport\Tests\Support\MatchInputBuilder as B;
use PHPUnit\Framework\TestCase;

/**
 * Dopinanie szczegółów z camt.054 do wpisu camt.053 (docs/specs/tryb-uzgadniaj.md §9.3,
 * §12.4), kryterium UZG-58: jednoznaczne dopięcie, brak trafienia, dwa trafienia, wpis
 * z własnymi szczegółami.
 */
class CamtDetailLinkerTest extends TestCase
{
    private const FIXTURES = __DIR__ . '/../../fixtures/reconcile/';

    /** Księgowanie zbiorcze bez szczegółów. */
    private const COLLECTIVE = ['ref' => 'B-8', 'ntryRef' => 'N-8', 'amount' => 60000, 'date' => '2026-01-20', 'batch' => 2];

    /** @return list<CanonicalStatement> */
    private static function fixture(string $file): array
    {
        $result = CamtParser::parse((string) file_get_contents(self::FIXTURES . $file));
        self::assertSame([], $result->errors);
        return $result->document->statements;
    }

    /** @param array<string, mixed> $entry */
    private static function notification(array $entry = [], array $o = []): CanonicalStatement
    {
        $entry += self::COLLECTIVE + ['details' => [['amount' => 35000, 'ref' => 'D-1'], ['amount' => 25000, 'ref' => 'D-2']]];
        return B::statement([$entry], $o + ['id' => 'NTF-1', 'opening' => null]);
    }

    public function test_uzg58_unambiguous_notification_supplies_details_in_both_versions(): void
    {
        foreach (['04', '08'] as $version) {
            $statements = self::fixture("camt053_v{$version}_january.xml");
            $notifications = self::fixture("camt054_v{$version}_batch.xml");

            $result = CamtDetailLinker::link($statements, $notifications);

            $this->assertSame(
                [['notificationId' => 'NTF-2026-01-20', 'notificationEntryIndex' => 0, 'statementId' => 'STMT-2026-01', 'entryIndex' => 7, 'detailCount' => 2]],
                $result->linked
            );
            $this->assertSame([], $result->unlinked);
            $this->assertSame([], $result->conflicts);

            $linkedEntry = $result->statements[0]->entries[7];
            $this->assertSame([35000, 25000], array_map(static fn($d) => $d->amountMinor, $linkedEntry->details));
            $this->assertSame(['D-0008-1', 'D-0008-2'], array_map(static fn($d) => $d->acctSvcrRef, $linkedEntry->details));
            $this->assertSame('ok', StatementChecks::detailSumStatus($linkedEntry));
            // Wejście zostaje nietknięte, a pozostałe wpisy są te same.
            $this->assertSame([], $statements[0]->entries[7]->details);
            $this->assertSame($statements[0]->entries[3]->toArray(), $result->statements[0]->entries[3]->toArray());
            $this->assertSame($statements[0]->closingBalanceMinor, $result->statements[0]->closingBalanceMinor);
        }
    }

    /** @return array<string, array{array<string, mixed>, array<string, mixed>}> */
    public static function nonMatching(): array
    {
        return [
            'inna kwota'          => [['amount' => 60001, 'details' => [['amount' => 60001]]], []],
            'inny znak'           => [['amount' => -60000, 'details' => [['amount' => -60000]]], []],
            'inna data księgowania' => [['date' => '2026-01-21'], []],
            'inna referencja banku mimo zgodnego NtryRef' => [['ref' => 'B-9'], []],
            'inna waluta wpisu'   => [['currency' => 'EUR'], []],
            'inna waluta rachunku' => [[], ['currency' => 'EUR']],
            'inny rachunek'       => [[], ['iban' => CamtFixtureBuilder::OTHER_IBAN]],
            'brak wspólnego klucza' => [['ref' => null, 'ntryRef' => null], []],
        ];
    }

    /**
     * @param array<string, mixed> $entry
     * @param array<string, mixed> $notificationOptions
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('nonMatching')]
    public function test_uzg58_notification_without_a_hit_stays_unlinked(array $entry, array $notificationOptions): void
    {
        $statements = [B::statement([['amount' => 100], self::COLLECTIVE])];

        $result = CamtDetailLinker::link($statements, [self::notification($entry, $notificationOptions)]);

        $this->assertSame([], $result->linked);
        $this->assertSame([['notificationId' => 'NTF-1', 'notificationEntryIndex' => 0, 'reason' => 'no_match']], $result->unlinked);
        $this->assertSame([], $result->statements[0]->entries[1]->details);
    }

    public function test_uzg58_ntry_ref_is_the_key_when_one_side_has_no_bank_reference(): void
    {
        $statements = [B::statement([['ref' => null] + self::COLLECTIVE])];

        $result = CamtDetailLinker::link($statements, [self::notification()]);

        $this->assertCount(1, $result->linked);
        $this->assertCount(2, $result->statements[0]->entries[0]->details);
    }

    public function test_uzg58_two_hits_leave_the_notification_unlinked(): void
    {
        $twin = ['ref' => null] + self::COLLECTIVE;
        $statements = [B::statement([$twin, $twin])];

        $result = CamtDetailLinker::link($statements, [self::notification()]);

        $this->assertSame([], $result->linked);
        $this->assertSame('ambiguous_match', $result->unlinked[0]['reason']);
        $this->assertSame([[], []], array_map(static fn($e) => $e->details, $result->statements[0]->entries));
    }

    public function test_uzg58_two_notifications_for_one_entry_are_both_left_unlinked(): void
    {
        $statements = [B::statement([self::COLLECTIVE])];
        $first = self::notification([], ['id' => 'NTF-A']);
        $second = self::notification(['details' => [['amount' => 60000]]], ['id' => 'NTF-B']);

        $result = CamtDetailLinker::link($statements, [$second, $first]);

        $this->assertSame([], $result->linked);
        $this->assertSame(['NTF-A', 'NTF-B'], array_column($result->unlinked, 'notificationId'));
        $this->assertSame(['ambiguous_match', 'ambiguous_match'], array_column($result->unlinked, 'reason'));
    }

    public function test_uzg58_entry_with_own_different_details_is_a_conflict_and_keeps_them(): void
    {
        $own = ['details' => [['amount' => 30000], ['amount' => 30000]]] + self::COLLECTIVE;
        $statements = [B::statement([$own])];

        $result = CamtDetailLinker::link($statements, [self::notification()]);

        $this->assertSame([], $result->linked);
        $this->assertSame([], $result->unlinked);
        $this->assertSame(
            [['type' => 'detail_source_conflict', 'notificationId' => 'NTF-1', 'notificationEntryIndex' => 0, 'statementId' => 'STMT-2026-01', 'entryIndex' => 0]],
            $result->conflicts
        );
        $this->assertSame([30000, 30000], array_map(static fn($d) => $d->amountMinor, $result->statements[0]->entries[0]->details));
    }

    public function test_uzg58_entry_with_the_same_details_is_not_a_conflict_and_not_linked(): void
    {
        $same = ['details' => [['amount' => 35000, 'ref' => 'D-1'], ['amount' => 25000, 'ref' => 'D-2']]] + self::COLLECTIVE;

        $result = CamtDetailLinker::link([B::statement([$same])], [self::notification()]);

        $this->assertSame([], $result->conflicts);
        $this->assertSame([], $result->linked);
        $this->assertSame('target_has_details', $result->unlinked[0]['reason']);
    }

    public function test_notification_without_details_or_with_details_that_do_not_add_up_is_unlinked(): void
    {
        $statements = [B::statement([self::COLLECTIVE])];

        $empty = CamtDetailLinker::link($statements, [self::notification(['details' => []])]);
        $short = CamtDetailLinker::link($statements, [self::notification(['details' => [['amount' => 35000], ['amount' => 24999]]])]);
        $noAmount = CamtDetailLinker::link($statements, [self::notification(['details' => [['amount' => 35000], ['amount' => null]]])]);

        $this->assertSame('no_details', $empty->unlinked[0]['reason']);
        $this->assertSame('detail_sum_failed', $short->unlinked[0]['reason']);
        $this->assertSame('detail_sum_failed', $noAmount->unlinked[0]['reason']);
        $this->assertSame([], $short->statements[0]->entries[0]->details);
    }

    public function test_same_entry_in_overlapping_exports_is_one_hit_and_gets_details_in_both(): void
    {
        $january = B::statement([self::COLLECTIVE], ['id' => 'S-1']);
        $overlap = B::statement([['amount' => 5], self::COLLECTIVE], ['id' => 'S-2', 'from' => '2026-01-15', 'to' => '2026-02-14']);

        $result = CamtDetailLinker::link([$january, $overlap], [self::notification()]);

        $this->assertSame([['S-1', 0], ['S-2', 1]], array_map(static fn(array $l): array => [$l['statementId'], $l['entryIndex']], $result->linked));
        $this->assertCount(2, $result->statements[0]->entries[0]->details);
        $this->assertCount(2, $result->statements[1]->entries[1]->details);
    }

    public function test_result_does_not_depend_on_notification_order_and_exposes_to_array(): void
    {
        $statements = [B::statement([self::COLLECTIVE, ['ref' => 'B-9', 'amount' => 1000, 'date' => '2026-01-22']])];
        $a = self::notification([], ['id' => 'NTF-A']);
        $b = B::statement([['ref' => 'B-9', 'amount' => 1000, 'date' => '2026-01-22', 'details' => [['amount' => 400], ['amount' => 600]]]], ['id' => 'NTF-B', 'opening' => null]);
        $c = self::notification(['ref' => 'B-404'], ['id' => 'NTF-C']);

        $forward = CamtDetailLinker::link($statements, [$a, $b, $c])->toArray();
        $backward = CamtDetailLinker::link($statements, [$c, $b, $a])->toArray();

        $this->assertSame($forward, $backward);
        $this->assertSame(['statements', 'linked', 'unlinked', 'conflicts'], array_keys($forward));
        $this->assertSame(['NTF-A', 'NTF-B'], array_column($forward['linked'], 'notificationId'));
        $this->assertSame(['NTF-C'], array_column($forward['unlinked'], 'notificationId'));
    }
}
