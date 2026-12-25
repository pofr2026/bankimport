<?php

namespace BankImport\Tests\Support;

use BankImport\Reconcile\LedgerLine;
use BankImport\Reconcile\MatchInput;
use BankImport\Tests\Support\MatchInputBuilder as B;

/**
 * Losowe wejście silnika z ziarna (docs/specs/tryb-uzgadniaj.md §39.2), do porównania dwóch algorytmów parowania:
 * mało kwot i dni, więc dużo remisów i grup niejednoznacznych; linie na granicy okna i dzień za nią;
 * okresy obejmujące zmianę czasu w marcu i październiku; paczki, identyfikatory (także powtórzone), linie
 * innego rachunku, nakładające się wyciągi i decyzje. To samo ziarno daje to samo wejście w każdej wersji PHP
 * (Mt19937). Dane fikcyjne.
 */
final class MatchScenario
{
    private const AMOUNTS = [1000, 1000, 1000, 2500, 2500, -500, -500, -1200, 4000, 0];
    private const DETAIL_AMOUNTS = [400, 600, 1500, 1000];
    /** Pierwszy dzień okresu; drugi i trzeci obejmują zmianę czasu w Europie (2026-03-29, 2026-10-25). */
    private const PERIODS = ['2026-01-10', '2026-03-24', '2026-10-20'];
    private const PERIOD_DAYS = 10;

    public static function input(int $seed): MatchInput
    {
        mt_srand($seed);
        $first = new \DateTimeImmutable(self::pick(self::PERIODS), new \DateTimeZone('UTC'));
        $day = static fn(int $offset): string => $first->modify(sprintf('%+d days', $offset))->format('Y-m-d');
        $daysBefore = mt_rand(0, 6);
        $daysAfter = mt_rand(0, 6);
        // Co trzecie wejście bez identyfikatorów linii, jak dziś czyta je klej (DolibarrLedger).
        $identified = mt_rand(0, 2) !== 0;
        $id = static fn(string $prefix, int $chance): ?string => mt_rand(1, 100) <= $chance ? $prefix . mt_rand(1, 6) : null;

        $entries = [];
        for ($i = 0, $n = mt_rand(1, 30); $i < $n; $i++) {
            $entry = ['amount' => self::pick(self::AMOUNTS), 'date' => $day(mt_rand(0, self::PERIOD_DAYS)), 'ref' => $id('REF-', 20)];
            if (mt_rand(0, 4) === 0) {
                $parts = [self::pick(self::DETAIL_AMOUNTS), self::pick(self::DETAIL_AMOUNTS)];
                $entry['amount'] = array_sum($parts) + (mt_rand(0, 9) === 0 ? 1 : 0);
                $entry['details'] = array_map(static fn(int $amount): array => ['amount' => $amount, 'e2e' => $id('E2E-', 40)], $parts);
            } elseif (mt_rand(0, 1) === 0) {
                $entry['details'] = [['amount' => $entry['amount'], 'e2e' => $id('E2E-', 50), 'structuredRef' => $id('RF-', 20)]];
            }
            $entries[] = $entry + (mt_rand(0, 19) === 0 ? ['status' => 'PDNG'] : []);
        }
        $period = ['from' => $day(0), 'to' => $day(self::PERIOD_DAYS)];
        $statements = [B::statement($entries, $period)];
        if (mt_rand(0, 2) === 0) {
            // Nakładający się eksport o tym samym okresie i numerze: o kolejności rozstrzyga skrót treści.
            $statements[] = B::statement(array_slice($entries, mt_rand(0, count($entries) - 1)), $period);
            shuffle($statements);
        }

        $lines = [];
        for ($i = 1, $n = mt_rand(1, 40); $i <= $n; $i++) {
            $ids = $identified ? ['ref' => $id('REF-', 15), 'structuredRefs' => [$id('RF-', 15)], 'e2e' => [$id('E2E-', 25)]] : [];
            $foreign = mt_rand(0, 24) === 0 ? self::pick([['currency' => 'EUR'], ['accountId' => 99], ['entity' => 2]]) : [];
            $lines[] = B::line(
                $i,
                self::pick(array_merge(self::AMOUNTS, self::DETAIL_AMOUNTS)),
                $day(mt_rand(-8, self::PERIOD_DAYS + 8)),
                $ids + $foreign + ['reconciled' => mt_rand(0, 9) === 0]
            );
        }
        shuffle($lines);

        $assignments = [];
        for ($decision = 1, $n = mt_rand(0, 4); $decision <= $n; $decision++) {
            $line = self::pick($lines);
            $type = self::pick(['reject', 'reject', 'accept', 'manual_pair', 'explained']);
            $entryIndex = mt_rand(0, count($statements[0]->entries) - 1);
            $entry = $statements[0]->entries[$entryIndex];
            // Co drugie odrzucenie dotyczy szczegółu paczki, jeśli wpis ją ma.
            $detailIndex = $type === 'reject' && count($entry->details) > 1 && mt_rand(0, 1) === 0 ? 0 : null;
            if ($type === 'reject') {
                // Odrzucenie ma trafiać w prawdziwego kandydata: linia o tej samej kwocie, jeśli jest.
                $amount = $detailIndex === null ? $entry->amountMinor : $entry->details[$detailIndex]->amountMinor;
                $same = array_values(array_filter($lines, static fn(LedgerLine $l): bool => $l->amountMinor === $amount));
                $line = $same === [] ? $line : self::pick($same);
            }
            $assignments[] = B::assignment(
                $decision,
                $type,
                B::identity($statements[0], $entryIndex, $detailIndex),
                $type === 'explained' ? [] : [[$line->id, $line->amountMinor, $line->operationDate]]
            );
        }

        // Reszta zestawu testów nie dostaje przewidywalnych liczb losowych.
        mt_srand();
        return B::input($statements, $lines, [
            'assignments' => $assignments, 'daysBefore' => $daysBefore, 'daysAfter' => $daysAfter, 'ledgerBalance' => 123456,
            'periodFrom' => $period['from'], 'periodTo' => $period['to'],
        ]);
    }

    /** @param list<mixed> $values */
    private static function pick(array $values)
    {
        return $values[mt_rand(0, count($values) - 1)];
    }
}
