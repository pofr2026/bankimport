<?php

namespace BankImport\Tests\Unit\Reconcile;

use BankImport\Reconcile\MatchResult;
use BankImport\Reconcile\ReconcileEngine;
use BankImport\Reconcile\StatementChecks;
use BankImport\Tests\Support\MatchInputBuilder as B;
use PHPUnit\Framework\TestCase;

/**
 * Własności silnika na danych generowanych (docs/specs/tryb-uzgadniaj.md §12, §13.4):
 * UZG-40 (każda pozycja i linia dokładnie raz), UZG-39 (kolejność wejścia bez znaczenia)
 * oraz zamknięcie mostka sald. Generator jest deterministyczny: stałe ziarna, własny LCG.
 */
class ReconcileEnginePropertyTest extends TestCase
{
    private const SCENARIOS = 200;
    private const AMOUNTS = [100, 100, 250, 250, 999, -500, -500, -1200, 4000, 0];
    private const REFERENCES = [null, null, null, null, null, null, 'R-1', 'R-2', 'R-3', 'R-4', 'R-5', 'R-6'];
    private const END_TO_END_IDS = [null, null, null, null, null, 'E-1', 'E-2'];
    /** Ćwiartki i trzy czwarte kwot z AMOUNTS, żeby linie trafiały też w szczegóły paczek. */
    private const DETAIL_AMOUNTS = [25, 75, 62, 188, -125, -375, 1000, 3000, -300, -900];

    private int $state = 0;

    /** Liniowy generator kongruencyjny: te same dane przy każdym uruchomieniu, bez zegara. */
    private function next(int $bound): int
    {
        $this->state = ($this->state * 1103515245 + 12345) % 2147483648;
        return intdiv($this->state, 65536) % $bound;
    }

    /** @param list<mixed> $values */
    private function pick(array $values)
    {
        return $values[$this->next(count($values))];
    }

    private function day(): string
    {
        return sprintf('2026-01-%02d', 3 + $this->next(26));
    }

    /** @return array{0: list<\BankImport\Reconcile\CanonicalStatement>, 1: list<\BankImport\Reconcile\LedgerLine>, 2: list<\BankImport\Reconcile\PriorAssignment>} */
    private function scenario(int $seed): array
    {
        $this->state = $seed;
        $entries = [];
        for ($i = 0, $n = 2 + $this->next(7); $i < $n; $i++) {
            $entry = ['amount' => $this->pick(self::AMOUNTS), 'date' => $this->day(), 'ref' => $this->pick(self::REFERENCES)];
            if ($this->next(10) === 0) {
                $entry['status'] = 'PDNG';
            }
            if ($this->next(12) === 0) {
                $entry['currency'] = 'EUR';
            }
            if ($this->next(3) === 0 && $entry['amount'] !== 0) {
                $quarter = intdiv($entry['amount'], 4);
                $entry['details'] = [['amount' => $quarter, 'e2e' => $this->pick(self::END_TO_END_IDS)], ['amount' => $entry['amount'] - $quarter - $this->next(2) * ($this->next(6) === 0 ? 1 : 0)]];
            }
            $entries[] = $entry;
        }
        // Saldo zamknięcia jak w prawdziwym wyciągu rachunku CHF: wpis w innej walucie do niego nie wchodzi
        // (taki wyciąg zatrzymałaby kontrola entry_currency; silnik ma go mimo to znieść).
        $closing = 100000;
        foreach ($entries as $entry) {
            $booked = ($entry['status'] ?? 'BOOK') === 'BOOK' && ($entry['currency'] ?? B::CURRENCY) === B::CURRENCY;
            $closing += $booked ? $entry['amount'] : 0;
        }
        $statement = B::statement($entries, ['opening' => 100000, 'closing' => $closing]);

        $lines = [];
        for ($i = 1, $n = 2 + $this->next(8); $i <= $n; $i++) {
            $options = ['ref' => $this->pick(self::REFERENCES), 'e2e' => [$this->pick(self::END_TO_END_IDS)]];
            if ($this->next(12) === 0) {
                $options['currency'] = 'EUR';
            }
            if ($this->next(15) === 0) {
                $options['accountId'] = 99;
            }
            if ($this->next(10) === 0) {
                $options['reconciled'] = true;
            }
            $date = $this->next(12) === 0 ? '2025-12-20' : ($this->next(12) === 0 ? '2026-02-03' : $this->day());
            $lines[] = B::line($i * 10, $this->pick(array_merge(self::AMOUNTS, self::DETAIL_AMOUNTS)), $date, $options);
        }

        $assignments = [];
        if ($this->next(3) === 0) {
            $line = $this->pick($lines);
            $entryIndex = $this->next(count($entries));
            $type = $this->pick(['accept', 'manual_pair', 'reject', 'explained']);
            $snapshotAmount = $line->amountMinor + ($this->next(4) === 0 ? 1 : 0);
            $assignments[] = B::assignment(1, $type, B::identity($statement, $entryIndex), $type === 'explained' ? [] : [[$line->id, $snapshotAmount, $line->operationDate]]);
        }
        return [[$statement], $lines, $assignments];
    }

    /**
     * @return array{0: array<string, int>, 1: array<int, int>} liczba kategorii, w których
     *         występuje każda tożsamość banku i każda linia (bez konfliktów opisujących decyzję)
     */
    private static function occurrences(MatchResult $result): array
    {
        $bank = [];
        $lines = [];
        $countBank = static function (array $identities) use (&$bank): void {
            foreach (array_unique($identities) as $identity) {
                $bank[$identity] = ($bank[$identity] ?? 0) + 1;
            }
        };
        $countLines = static function (array $ids) use (&$lines): void {
            foreach (array_unique($ids) as $id) {
                $lines[$id] = ($lines[$id] ?? 0) + 1;
            }
        };

        $countBank(array_column($result->pairs, 'bankIdentity'));
        $countLines(array_column($result->pairs, 'ledgerLineId'));
        $countBank(array_merge([], ...array_column($result->ambiguous, 'bankIdentities')));
        $countLines(array_merge([], ...array_column($result->ambiguous, 'ledgerLineIds')));
        $conflicts = array_filter($result->conflicts, static fn(array $c): bool => !in_array($c['type'], ['stale_assignment', 'competing_assignment'], true));
        $countBank(array_merge([], ...array_column($conflicts, 'bankIdentities')));
        $countLines(array_merge([], ...array_column($conflicts, 'ledgerLineIds')));
        $countBank(array_column($result->missingInLedger, 'bankIdentity'));
        $countLines(array_column($result->missingInStatement, 'ledgerLineId'));
        $countLines(array_column($result->inTransit, 'ledgerLineId'));
        $countLines(array_column($result->reconciledElsewhere, 'ledgerLineId'));
        $countBank(array_filter(array_column($result->excluded, 'bankIdentity')));
        $countLines(array_filter(array_column($result->excluded, 'ledgerLineId')));

        return [$bank, $lines];
    }

    public function test_uzg40_every_bank_position_and_every_line_appears_in_exactly_one_category(): void
    {
        $seen = ['pairs' => 0, 'ambiguous' => 0, 'conflicts' => 0, 'batches' => 0, 'inTransit' => 0];
        for ($seed = 1; $seed <= self::SCENARIOS; $seed++) {
            [$statements, $lines, $assignments] = $this->scenario($seed);
            $result = ReconcileEngine::match(B::input($statements, $lines, ['assignments' => $assignments]));
            [$bank, $lineCounts] = self::occurrences($result);

            foreach ($lines as $line) {
                $this->assertSame(1, $lineCounts[$line->id] ?? 0, "ziarno $seed, linia {$line->id}");
            }
            $this->assertCount(count($lines), $lineCounts, "ziarno $seed");

            // Wpis występuje sam albo przez swoje szczegóły, nigdy na oba sposoby.
            $expanded = array_column($result->batches, 'bankIdentity');
            foreach ($statements[0]->entries as $entry) {
                $entryIdentity = B::identity($statements[0], $entry->entryIndex);
                $asEntry = $bank[$entryIdentity] ?? 0;
                $detailIdentities = array_map(static fn($d): string => B::identity($statements[0], $entry->entryIndex, $d->detailIndex), $entry->details);
                $asDetails = array_sum(array_map(static fn(string $identity): int => $bank[$identity] ?? 0, $detailIdentities));
                if ($asEntry === 1) {
                    $this->assertSame(0, $asDetails, "ziarno $seed, wpis {$entry->entryIndex}");
                    $this->assertNotContains($entryIdentity, $expanded);
                } else {
                    $this->assertSame(0, $asEntry, "ziarno $seed, wpis {$entry->entryIndex}");
                    $this->assertSame(count($entry->details), $asDetails, "ziarno $seed, wpis {$entry->entryIndex}");
                    $this->assertSame('ok', StatementChecks::detailSumStatus($entry));
                }
            }
            foreach ($seen as $list => $count) {
                $seen[$list] = $count + count($result->$list);
            }
        }
        // Generator musi rzeczywiście dotykać każdej gałęzi, inaczej własność byłaby pusta.
        foreach ($seen as $list => $count) {
            $this->assertGreaterThan(0, $count, $list);
        }
    }

    public function test_uzg39_shuffling_the_input_never_changes_the_result(): void
    {
        for ($seed = 1; $seed <= self::SCENARIOS; $seed++) {
            [$statements, $lines, $assignments] = $this->scenario($seed);
            $reference = ReconcileEngine::match(B::input($statements, $lines, ['assignments' => $assignments, 'ledgerBalance' => 123456]))->toArray();

            $rotated = array_merge(array_slice($lines, 3), array_slice($lines, 0, 3));
            foreach ([array_reverse($lines), $rotated] as $variant) {
                $this->assertSame(
                    $reference,
                    ReconcileEngine::match(B::input($statements, $variant, ['assignments' => array_reverse($assignments), 'ledgerBalance' => 123456]))->toArray(),
                    "ziarno $seed"
                );
            }
        }
    }

    public function test_pairs_always_have_equal_amounts_and_bridge_closes_when_the_ledger_balance_is_consistent(): void
    {
        for ($seed = 1; $seed <= self::SCENARIOS; $seed++) {
            [$statements, $lines, $assignments] = $this->scenario($seed);
            $statement = $statements[0];

            // Saldo Dolibarra zgodne z wejściem: saldo otwarcia + wszystkie linie rachunku do końca okresu
            // poza liniami sprzed okresu i uzgodnionymi gdzie indziej (te należą do wcześniejszych okresów).
            $probe = ReconcileEngine::match(B::input($statements, $lines, ['assignments' => $assignments]));
            $outside = array_merge(array_column($probe->reconciledElsewhere, 'ledgerLineId'), array_column($probe->excluded, 'ledgerLineId'));
            $balance = $statement->openingBalanceMinor;
            foreach ($lines as $line) {
                $ownAccount = $line->currency === B::CURRENCY && $line->accountId === B::ACCOUNT_ID;
                if ($ownAccount && !in_array($line->id, $outside, true) && $line->operationDate <= '2026-01-31') {
                    $balance += $line->amountMinor;
                }
            }
            $result = ReconcileEngine::match(B::input($statements, $lines, ['assignments' => $assignments, 'ledgerBalance' => $balance]));

            $this->assertSame(0, $result->bridge['differenceMinor'], "ziarno $seed");

            $lineAmounts = [];
            foreach ($lines as $line) {
                $lineAmounts[$line->id] = $line->amountMinor;
            }
            foreach ($result->pairs as $pair) {
                if ($pair['state'] !== 'proposed') {
                    continue;
                }
                $amount = null;
                foreach ($statement->entries as $entry) {
                    if (B::identity($statement, $entry->entryIndex) === $pair['bankIdentity']) {
                        $amount = $entry->amountMinor;
                    }
                    foreach ($entry->details as $detail) {
                        if (B::identity($statement, $entry->entryIndex, $detail->detailIndex) === $pair['bankIdentity']) {
                            $amount = $detail->amountMinor;
                        }
                    }
                }
                $this->assertSame($amount, $lineAmounts[$pair['ledgerLineId']], "ziarno $seed");
                $this->assertNotSame(0, $amount);
            }
        }
    }
}
