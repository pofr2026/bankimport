<?php

namespace BankImport\Reconcile;

require_once __DIR__ . '/../StatementContinuity.php';
require_once __DIR__ . '/Money.php';
require_once __DIR__ . '/CanonicalStatement.php';
require_once __DIR__ . '/StatementFingerprint.php';

use BankImport\StatementContinuity;

/**
 * Kontrole samego wyciągu, zanim cokolwiek porówna się z Dolibarrem
 * (docs/specs/tryb-uzgadniaj.md §6, §12.3). Kwoty w jednostkach minimalnych, porównanie
 * dokładne, bez tolerancji.
 *
 * Rekord wyniku ma kształt rekordu `StatementSummary::verify()` (check, stmt, status,
 * ref, expected, actual, detail), żeby jeden widok mógł pokazać oba. To nie jest kopia
 * tamtej weryfikacji: `verify()` porównuje plik z tym, co import zapisał w `llx_bank`,
 * a tu sprawdzana jest spójność samego pliku. `detail` to krótki kod, nie zdanie:
 * teksty dla użytkownika należą do plików językowych (D3 część 2).
 *
 * Kontrole liczone dla każdego wpisu (detail_sum, batch_count, entry_currency,
 * entry_status) dają po jednym rekordzie na wpis, który nie jest `ok`, z `ref` równym
 * jego `AcctSvcrRef` i `detail` równym `entry_index=N`. Gdy takich wpisów nie ma, kontrola
 * daje jeden rekord zbiorczy.
 */
final class StatementChecks
{
    public const STATUS_OK       = 'ok';
    public const STATUS_MISMATCH = 'mismatch';
    public const STATUS_SKIPPED  = 'skipped';

    /**
     * Kontrole, których niezgodność blokuje parowanie wyciągu (§6). `account_match`
     * wykonuje klej (D3 część 2), ale o tym, że blokuje, rozstrzyga to jedno miejsce.
     */
    public const BLOCKING_CHECKS = ['balance_equation', 'detail_sum', 'entry_currency', 'account_match'];

    /** Kontrole, których `expected` i `actual` to kwoty w jednostkach minimalnych (do wyświetlenia, §31). */
    public const AMOUNT_CHECKS = ['balance_equation', 'credit_sum', 'debit_sum', 'net_entry', 'detail_sum', 'continuity'];

    private const DETAIL_NOT_DECLARED = 'not_declared';
    private const DETAIL_MISSING_BALANCE = 'missing_balance';
    /** Początek `detail` przerwy sald: po nim identyfikator wcześniejszego wyciągu. */
    private const GAP_FROM_STATEMENT = 'from_stmt=';
    private const DETAIL_NOTHING_TO_CHECK = 'nothing_to_check';

    /**
     * @return list<array{check: string, stmt: ?string, status: string, ref: ?string,
     *                    expected: mixed, actual: mixed, detail: string}>
     *         w stałej kolejności: balance_equation, entry_count, credit_count, credit_sum,
     *         debit_count, debit_sum, net_entry, detail_sum, batch_count, entry_currency,
     *         entry_status, duplicate_reference
     */
    public static function run(CanonicalStatement $statement): array
    {
        $id = $statement->statementId;
        $summary = $statement->summary;
        $totals = self::totals($statement);

        $records = [self::balanceEquation($statement, $totals['bookedNet'])];
        $records[] = self::declared('entry_count', $id, $summary === null ? null : $summary->entryCount, count($statement->entries));
        $records[] = self::declared('credit_count', $id, $summary === null ? null : $summary->creditCount, $totals['creditCount']);
        $records[] = self::declared('credit_sum', $id, $summary === null ? null : $summary->creditSumMinor, $totals['creditSum']);
        $records[] = self::declared('debit_count', $id, $summary === null ? null : $summary->debitCount, $totals['debitCount']);
        $records[] = self::declared('debit_sum', $id, $summary === null ? null : $summary->debitSumMinor, $totals['debitSum']);
        $records[] = self::declared('net_entry', $id, $summary === null ? null : $summary->netMinor, $totals['creditSum'] - $totals['debitSum']);

        return array_merge(
            $records,
            self::perEntry('detail_sum', $statement, self::STATUS_SKIPPED, [self::class, 'detailSum']),
            self::perEntry('batch_count', $statement, self::STATUS_SKIPPED, [self::class, 'batchCount']),
            self::perEntry(
                'entry_currency',
                $statement,
                self::STATUS_OK,
                static fn(CanonicalEntry $entry): array => [
                    $entry->currency === $statement->accountCurrency ? self::STATUS_OK : self::STATUS_MISMATCH,
                    $statement->accountCurrency,
                    $entry->currency,
                ]
            ),
            self::perEntry(
                'entry_status',
                $statement,
                self::STATUS_OK,
                static fn(CanonicalEntry $entry): array => [
                    $entry->isBooked() ? self::STATUS_OK : self::STATUS_MISMATCH,
                    CanonicalEntry::STATUS_BOOKED,
                    $entry->status,
                ]
            ),
            self::duplicateReferences($statement)
        );
    }

    /**
     * @param list<array<string, mixed>> $records rekordy z run(), continuity() albo kleju
     */
    public static function isBlocking(array $records): bool
    {
        foreach ($records as $record) {
            if ($record['status'] === self::STATUS_MISMATCH && in_array($record['check'], self::BLOCKING_CHECKS, true)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Ciągłość sald między wyciągami: zamknięcie wyciągu N = otwarcie wyciągu N+1,
     * osobno dla każdej waluty. Łańcucha nie liczy ta klasa, tylko istniejące
     * `StatementContinuity::check()`; tu jest wyłącznie zamiana modelu na jego wiersze
     * i wyniku na rekordy kontroli.
     *
     * `StatementContinuity` pracuje na float z tolerancją pół centa (`Amount`), więc
     * dla walut o trzech miejscach różnica jednej jednostki minimalnej nie jest
     * wykrywana; to ograniczenie istniejącej klasy, zapisane w specyfikacji.
     *
     * Wyciągi bez numeru kolejnego albo bez któregoś salda (w tym awiza camt.054) nie
     * mogą być ogniwem łańcucha i są pomijane.
     *
     * @param list<CanonicalStatement> $statements
     * @param ?string                  $accountKey klucz rachunku odcisków (StatementFingerprint::of()); null = bez `between`
     * @return list<array{check: string, stmt: ?string, status: string, ref: ?string,
     *                    expected: mixed, actual: mixed, detail: string, between?: array{string, string}}>
     */
    public static function continuity(array $statements, ?string $accountKey = null): array
    {
        $chain = [];
        foreach ($statements as $statement) {
            if ($statement->electronicSeqNb === null || $statement->openingBalanceMinor === null || $statement->closingBalanceMinor === null) {
                continue;
            }
            $chain[] = [
                'seq'      => $statement->electronicSeqNb,
                'currency' => $statement->accountCurrency,
                'opening'  => $statement->openingBalanceMinor,
                'closing'  => $statement->closingBalanceMinor,
                'id'       => $statement->statementId,
                'from'     => $statement->dateFrom,
                'to'       => $statement->dateTo,
            ] + ($accountKey === null ? [] : ['fingerprint' => StatementFingerprint::of($accountKey, $statement)->content]);
        }
        return self::continuityOfChain($chain);
    }

    /**
     * Ciągłość ogniw łańcucha już w postaci wierszy (np. nagłówki z rejestru wyciągów, 2C, P12):
     * kwoty w jednostkach minimalnych, kolejność dowolna (układa ją StatementContinuity::order()). Jedna droga do StatementContinuity
     * dla wyciągów z pliku i z bazy.
     *
     * Ogniwa z odciskiem dają przerwie pole `between`: odciski wcześniejszego i późniejszego wyciągu. Identyfikator
     * do tego nie wystarcza: bywa maskowany różnie w rejestrze i w wyniku i nie musi być niepowtarzalny.
     *
     * @param list<array{seq: string, currency: string, opening: int, closing: int, id: string,
     *                   from?: ?string, to?: ?string, fingerprint?: string}> $chain
     * @return list<array{check: string, stmt: ?string, status: string, ref: ?string,
     *                    expected: mixed, actual: mixed, detail: string, between?: array{string, string}}>
     */
    public static function continuityOfChain(array $chain): array
    {
        $rows = [];
        $perCurrency = [];
        foreach ($chain as $index => $link) {
            $unit = 10 ** Money::exponent($link['currency']);
            $rows[] = [
                'seq'      => $link['seq'],
                'currency' => $link['currency'],
                'opbd'     => $link['opening'] / $unit,
                'clbd'     => $link['closing'] / $unit,
                'id'       => (string) $index,
                'from'     => $link['from'] ?? null,
                'to'       => $link['to'] ?? null,
            ];
            $perCurrency[$link['currency']] = ($perCurrency[$link['currency']] ?? 0) + 1;
        }

        $records = [];
        foreach (StatementContinuity::check($rows) as $gap) {
            $unit = 10 ** Money::exponent($gap['currency']);
            [$from, $to] = [$chain[(int) $gap['from_id']], $chain[(int) $gap['to_id']]];
            $records[] = self::record(
                'continuity',
                $to['id'],
                self::STATUS_MISMATCH,
                $gap['currency'],
                (int) round($gap['expected_opbd'] * $unit),
                (int) round($gap['actual_opbd'] * $unit),
                self::GAP_FROM_STATEMENT . $from['id']
            ) + (isset($from['fingerprint'], $to['fingerprint']) ? ['between' => [$from['fingerprint'], $to['fingerprint']]] : []);
        }
        if ($records !== []) {
            return $records;
        }

        $hasChain = $perCurrency !== [] && max($perCurrency) > 1;
        return [self::record(
            'continuity',
            null,
            $hasChain ? self::STATUS_OK : self::STATUS_SKIPPED,
            null,
            null,
            null,
            $hasChain ? '' : self::DETAIL_NOTHING_TO_CHECK
        )];
    }

    /**
     * Czy szczegóły wpisu sumują się do jego kwoty. Jedna definicja dla kontroli
     * `detail_sum`, dla dopinania camt.054 i dla przebiegu silnika po szczegółach (§9.2).
     *
     * @return ?string null, gdy wpis nie ma szczegółów; STATUS_SKIPPED, gdy któryś szczegół
     *         nie ma kwoty albo ma inną walutę niż wpis; inaczej STATUS_OK albo STATUS_MISMATCH
     */
    public static function detailSumStatus(CanonicalEntry $entry): ?string
    {
        $result = self::detailSum($entry);
        return $result === null ? null : $result[0];
    }

    /** @return ?array{0: string, 1: ?int, 2: ?int} [status, kwota wpisu, suma szczegółów] */
    private static function detailSum(CanonicalEntry $entry): ?array
    {
        if ($entry->details === []) {
            return null;
        }
        $sum = 0;
        foreach ($entry->details as $detail) {
            if ($detail->amountMinor === null || $detail->currency !== $entry->currency) {
                return [self::STATUS_SKIPPED, null, null];
            }
            $sum += $detail->amountMinor;
        }
        return [$sum === $entry->amountMinor ? self::STATUS_OK : self::STATUS_MISMATCH, $entry->amountMinor, $sum];
    }

    /** @return ?array{0: string, 1: int, 2: int} [status, liczba zadeklarowana, liczba szczegółów] */
    private static function batchCount(CanonicalEntry $entry): ?array
    {
        // Paczka bez szczegółów nie jest niezgodnością: szczegóły mogą przyjść w camt.054.
        if ($entry->batchCount === null || $entry->details === []) {
            return null;
        }
        $actual = count($entry->details);
        return [$entry->batchCount === $actual ? self::STATUS_OK : self::STATUS_MISMATCH, $entry->batchCount, $actual];
    }

    /**
     * Uznania i obciążenia liczone osobno, według `CdtDbtInd` wpisu; nie ma kontroli
     * „uznania + obciążenia = wszystkie” (ta sama decyzja co AGG-8 w StatementSummary).
     *
     * @return array{creditCount: int, creditSum: int, debitCount: int, debitSum: int, bookedNet: int}
     */
    private static function totals(CanonicalStatement $statement): array
    {
        $totals = ['creditCount' => 0, 'creditSum' => 0, 'debitCount' => 0, 'debitSum' => 0, 'bookedNet' => 0];
        foreach ($statement->entries as $entry) {
            if ($entry->creditDebit === CanonicalEntry::CREDIT) {
                $totals['creditCount']++;
                $totals['creditSum'] += $entry->amountMinor;
            } else {
                $totals['debitCount']++;
                $totals['debitSum'] -= $entry->amountMinor;
            }
            if ($entry->isBooked()) {
                $totals['bookedNet'] += $entry->amountMinor;
            }
        }
        return $totals;
    }

    /** @return array<string, mixed> */
    private static function balanceEquation(CanonicalStatement $statement, int $bookedNet): array
    {
        if ($statement->openingBalanceMinor === null || $statement->closingBalanceMinor === null) {
            return self::record('balance_equation', $statement->statementId, self::STATUS_SKIPPED, null, null, null, self::DETAIL_MISSING_BALANCE);
        }
        return self::compared('balance_equation', $statement->statementId, $statement->closingBalanceMinor, $statement->openingBalanceMinor + $bookedNet);
    }

    /** Porównanie z wartością zadeklarowaną w `TxsSummry`; brak deklaracji to `skipped`, nie zero. */
    private static function declared(string $check, string $statementId, ?int $expected, int $actual): array
    {
        if ($expected === null) {
            return self::record($check, $statementId, self::STATUS_SKIPPED, null, null, $actual, self::DETAIL_NOT_DECLARED);
        }
        return self::compared($check, $statementId, $expected, $actual);
    }

    /** @return array<string, mixed> */
    private static function compared(string $check, string $statementId, int $expected, int $actual): array
    {
        return self::record($check, $statementId, $expected === $actual ? self::STATUS_OK : self::STATUS_MISMATCH, null, $expected, $actual, '');
    }

    /**
     * @param callable(CanonicalEntry): ?array{0: string, 1: mixed, 2: mixed} $evaluate
     *        [status, oczekiwane, faktyczne] albo null, gdy kontrola nie dotyczy wpisu
     * @return list<array<string, mixed>>
     */
    private static function perEntry(string $check, CanonicalStatement $statement, string $statusWhenNothingChecked, callable $evaluate): array
    {
        $records = [];
        $checked = 0;
        foreach ($statement->entries as $entry) {
            $result = $evaluate($entry);
            if ($result === null) {
                continue;
            }
            $checked++;
            if ($result[0] !== self::STATUS_OK) {
                $records[] = self::record($check, $statement->statementId, $result[0], $entry->acctSvcrRef, $result[1], $result[2], 'entry_index=' . $entry->entryIndex);
            }
        }
        if ($records !== []) {
            return $records;
        }
        return [$checked > 0
            ? self::record($check, $statement->statementId, self::STATUS_OK, null, null, null, '')
            : self::record($check, $statement->statementId, $statusWhenNothingChecked, null, null, null, self::DETAIL_NOTHING_TO_CHECK)];
    }

    /** @return list<array<string, mixed>> */
    private static function duplicateReferences(CanonicalStatement $statement): array
    {
        $counts = [];
        foreach ($statement->entries as $entry) {
            if ($entry->acctSvcrRef !== null) {
                $counts[$entry->acctSvcrRef] = ($counts[$entry->acctSvcrRef] ?? 0) + 1;
            }
        }
        if ($counts === []) {
            return [self::record('duplicate_reference', $statement->statementId, self::STATUS_SKIPPED, null, null, null, self::DETAIL_NOTHING_TO_CHECK)];
        }
        $records = [];
        foreach ($counts as $reference => $count) {
            if ($count > 1) {
                $records[] = self::record('duplicate_reference', $statement->statementId, self::STATUS_MISMATCH, (string) $reference, 1, $count, '');
            }
        }
        return $records !== [] ? $records : [self::record('duplicate_reference', $statement->statementId, self::STATUS_OK, null, null, null, '')];
    }

    /**
     * Jedyny przepis na rekord kontroli w kształcie §6, także dla kontroli liczonych poza tą klasą.
     *
     * @param mixed $expected
     * @param mixed $actual
     * @return array{check: string, stmt: ?string, status: string, ref: ?string, expected: mixed, actual: mixed, detail: string}
     */
    public static function record(string $check, ?string $statementId, string $status, ?string $reference, $expected, $actual, string $detail): array
    {
        return [
            'check'    => $check,
            'stmt'     => $statementId,
            'status'   => $status,
            'ref'      => $reference,
            'expected' => $expected,
            'actual'   => $actual,
            'detail'   => $detail,
        ];
    }
}
