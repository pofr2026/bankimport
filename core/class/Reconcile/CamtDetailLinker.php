<?php

namespace BankImport\Reconcile;

require_once __DIR__ . '/CanonicalStatement.php';
require_once __DIR__ . '/StatementChecks.php';
require_once __DIR__ . '/DetailLinkResult.php';

/**
 * Dopina szczegóły z awiz camt.054 do wpisów camt.053, które same ich nie mają
 * (docs/specs/tryb-uzgadniaj.md §9.3, §12.4). Awizo nie ma sald, więc w v1 służy
 * wyłącznie jako uzupełnienie; samo nie jest podstawą parowania.
 *
 * Dopięcie wymaga jednoznacznego trafienia: ten sam rachunek i waluta, zgodny
 * `AcctSvcrRef` wpisu, gdy obie strony go mają (w przeciwnym razie zgodny `NtryRef`),
 * równa kwota ze znakiem i data księgowania oraz szczegóły awiza sumujące się do kwoty
 * wpisu. Klucze czekają na potwierdzenie na plikach banku (pytanie P3).
 *
 * Rachunek jest porównywany wyłącznie w pamięci, polem `accountIban` obu stron; zgodność
 * pliku z rachunkiem Dolibarra (`account_match`) sprawdza klej, zanim wywoła tę klasę.
 */
final class CamtDetailLinker
{
    public const CONFLICT_DETAIL_SOURCE = 'detail_source_conflict';

    public const REASON_NO_DETAILS         = 'no_details';
    public const REASON_DETAIL_SUM_FAILED  = 'detail_sum_failed';
    public const REASON_NO_MATCH           = 'no_match';
    public const REASON_AMBIGUOUS_MATCH    = 'ambiguous_match';
    public const REASON_TARGET_HAS_DETAILS = 'target_has_details';

    private const KEY_BANK_REFERENCE = 'acct_svcr_ref';
    private const KEY_ENTRY_REFERENCE = 'ntry_ref';

    /**
     * @param list<CanonicalStatement> $statements    wyciągi camt.053
     * @param list<CanonicalStatement> $notifications awiza camt.054
     */
    public static function link(array $statements, array $notifications): DetailLinkResult
    {
        $statements = array_values($statements);
        $index = self::indexByAttributes($statements);
        $unlinked = [];
        $claims = [];   // wpisy awiz z trafieniem: lista [awizo, wpis awiza, lista celów [nr wyciągu, nr wpisu]]
        $claimants = []; // "nr wyciągu:nr wpisu" → liczba wpisów awiz, które w niego trafiają

        foreach ($notifications as $notification) {
            foreach ($notification->entries as $entry) {
                $reason = self::unusableReason($entry);
                $targets = $reason === null ? self::targets($statements, $index, $notification, $entry) : null;
                if ($targets === null) {
                    $unlinked[] = self::unlinked($notification, $entry, $reason ?? self::REASON_AMBIGUOUS_MATCH);
                    continue;
                }
                if ($targets === []) {
                    $unlinked[] = self::unlinked($notification, $entry, self::REASON_NO_MATCH);
                    continue;
                }
                $claims[] = [$notification, $entry, $targets];
                foreach ($targets as [$statementIndex, $entryIndex]) {
                    $key = $statementIndex . ':' . $entryIndex;
                    $claimants[$key] = ($claimants[$key] ?? 0) + 1;
                }
            }
        }

        $linked = [];
        $conflicts = [];
        $replacements = []; // nr wyciągu → [nr wpisu → wpis ze szczegółami]
        foreach ($claims as [$notification, $entry, $targets]) {
            $contested = false;
            foreach ($targets as [$statementIndex, $entryIndex]) {
                $contested = $contested || $claimants[$statementIndex . ':' . $entryIndex] > 1;
            }
            if ($contested) {
                // Dwa awiza do jednego wpisu: żadne nie jest wybierane „pierwsze z brzegu”.
                $unlinked[] = self::unlinked($notification, $entry, self::REASON_AMBIGUOUS_MATCH);
                continue;
            }

            $supplied = self::detailsAsArrays($entry);
            $entryConflicts = [];
            $entryLinks = [];
            foreach ($targets as [$statementIndex, $entryIndex]) {
                $target = $statements[$statementIndex]->entries[$entryIndex];
                $reference = [
                    'notificationId'         => $notification->statementId,
                    'notificationEntryIndex' => $entry->entryIndex,
                    'statementId'            => $statements[$statementIndex]->statementId,
                    'entryIndex'             => $target->entryIndex,
                ];
                if ($target->details === []) {
                    $entryLinks[] = $reference + ['detailCount' => count($entry->details)];
                    $replacements[$statementIndex][$entryIndex] = $target->withDetails($entry->details);
                } elseif (self::detailsAsArrays($target) !== $supplied) {
                    $entryConflicts[] = ['type' => self::CONFLICT_DETAIL_SOURCE] + $reference;
                }
            }
            if ($entryConflicts === [] && $entryLinks === []) {
                $unlinked[] = self::unlinked($notification, $entry, self::REASON_TARGET_HAS_DETAILS);
            }
            $linked = array_merge($linked, $entryLinks);
            $conflicts = array_merge($conflicts, $entryConflicts);
        }

        foreach ($replacements as $statementIndex => $entries) {
            $statements[$statementIndex] = $statements[$statementIndex]->withEntries(
                array_replace($statements[$statementIndex]->entries, $entries)
            );
        }

        return new DetailLinkResult($statements, self::sorted($linked), self::sorted($unlinked), self::sorted($conflicts));
    }

    /** Powód, dla którego wpis awiza w ogóle nie nadaje się do dopięcia; null, gdy się nadaje. */
    private static function unusableReason(CanonicalEntry $entry): ?string
    {
        if ($entry->details === []) {
            return self::REASON_NO_DETAILS;
        }
        return StatementChecks::detailSumStatus($entry) === StatementChecks::STATUS_OK ? null : self::REASON_DETAIL_SUM_FAILED;
    }

    /**
     * Wpisy camt.053, do których trafia wpis awiza.
     *
     * Kilka trafień jest jednoznacznych tylko wtedy, gdy to ten sam wpis w nakładających
     * się eksportach: wszystkie wskazane referencją banku i każde w innym wyciągu.
     *
     * @param list<CanonicalStatement>                         $statements
     * @param array<string, list<array{0: int, 1: int}>>       $index wynik indexByAttributes()
     * @return ?list<array{0: int, 1: int}> pary [nr wyciągu, nr wpisu]; [] bez trafienia;
     *         null, gdy trafień jest kilka i nie są tym samym wpisem
     */
    private static function targets(array $statements, array $index, CanonicalStatement $notification, CanonicalEntry $entry): ?array
    {
        $targets = [];
        $keys = [];
        foreach ($index[self::attributeKey($entry)] ?? [] as [$statementIndex, $entryIndex]) {
            $statement = $statements[$statementIndex];
            if ($statement->accountIban !== $notification->accountIban || $statement->accountCurrency !== $notification->accountCurrency) {
                continue;
            }
            $key = self::referenceKey($statement->entries[$entryIndex], $entry);
            if ($key === null) {
                continue;
            }
            $targets[] = [$statementIndex, $entryIndex];
            $keys[] = $key;
        }
        if (count($targets) <= 1) {
            return $targets;
        }
        $sameEntryEverywhere = array_unique($keys) === [self::KEY_BANK_REFERENCE]
            && count(array_unique(array_column($targets, 0))) === count($targets);
        return $sameEntryEverywhere ? $targets : null;
    }

    /**
     * Wpisy wyciągów według (waluta, kwota ze znakiem, data księgowania), w kolejności
     * wejścia. Wpis awiza porównuje się tylko z wpisami o tych samych trzech atrybutach,
     * zamiast z każdym wpisem każdego wyciągu.
     *
     * @param list<CanonicalStatement> $statements
     * @return array<string, list<array{0: int, 1: int}>>
     */
    private static function indexByAttributes(array $statements): array
    {
        $index = [];
        foreach ($statements as $statementIndex => $statement) {
            foreach ($statement->entries as $entryIndex => $entry) {
                $index[self::attributeKey($entry)][] = [$statementIndex, $entryIndex];
            }
        }
        return $index;
    }

    private static function attributeKey(CanonicalEntry $entry): string
    {
        return $entry->currency . '|' . $entry->amountMinor . '|' . $entry->bookingDate;
    }

    /**
     * Klucz referencji, którym wpis awiza trafia we wpis wyciągu o tej samej walucie,
     * kwocie i dacie; null, gdy nie trafia.
     */
    private static function referenceKey(CanonicalEntry $candidate, CanonicalEntry $entry): ?string
    {
        if ($candidate->acctSvcrRef !== null && $entry->acctSvcrRef !== null) {
            return $candidate->acctSvcrRef === $entry->acctSvcrRef ? self::KEY_BANK_REFERENCE : null;
        }
        return $candidate->ntryRef !== null && $candidate->ntryRef === $entry->ntryRef ? self::KEY_ENTRY_REFERENCE : null;
    }

    /** @return list<array<string, mixed>> */
    private static function detailsAsArrays(CanonicalEntry $entry): array
    {
        return array_map(static fn(CanonicalDetail $detail): array => $detail->toArray(), $entry->details);
    }

    /** @return array{notificationId: string, notificationEntryIndex: int, reason: string} */
    private static function unlinked(CanonicalStatement $notification, CanonicalEntry $entry, string $reason): array
    {
        return [
            'notificationId'         => $notification->statementId,
            'notificationEntryIndex' => $entry->entryIndex,
            'reason'                 => $reason,
        ];
    }

    /**
     * Stała kolejność niezależna od kolejności awiz na wejściu.
     *
     * @param list<array<string, int|string>> $records
     * @return list<array<string, int|string>>
     */
    private static function sorted(array $records): array
    {
        usort($records, static fn(array $a, array $b): int => [
            $a['notificationId'], $a['notificationEntryIndex'], $a['statementId'] ?? '', $a['entryIndex'] ?? 0,
        ] <=> [
            $b['notificationId'], $b['notificationEntryIndex'], $b['statementId'] ?? '', $b['entryIndex'] ?? 0,
        ]);
        return $records;
    }
}
