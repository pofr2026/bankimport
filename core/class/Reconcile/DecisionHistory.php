<?php

namespace BankImport\Reconcile;

require_once __DIR__ . '/PriorAssignment.php';

/**
 * Historia decyzji jednego rachunku (docs/specs/tryb-uzgadniaj.md §7.6, §30.1; UZG-61, 2D-1).
 *
 * Wiersze są tylko dopisywane. Wiersz pierwotny (PRIMARY_TYPES) wyraża decyzję człowieka; wiersz
 * kończący (ENDING_TYPES) kończy jeden wiersz pierwotny: `revoke` z woli człowieka, `invalidate`
 * z powodu wykrytego przez moduł (REASONS). Stan na dowolną chwilę wynika z samej historii.
 *
 * Ten sam wiersz pierwotny może mieć kilka wierszy kończących (wyzwalacz usunięcia linii nie
 * czeka na blokadę rachunku, §30.3); liczy się najwcześniejszy.
 */
final class DecisionHistory
{
    public const TYPE_REVOKE = 'revoke';
    public const TYPE_INVALIDATE = 'invalidate';

    public const PRIMARY_TYPES = PriorAssignment::TYPES;
    public const ENDING_TYPES = [self::TYPE_REVOKE, self::TYPE_INVALIDATE];
    public const TYPES = [...self::PRIMARY_TYPES, ...self::ENDING_TYPES];

    /** Powody unieważnienia: linia usunięta (wyzwalacz) albo nieaktualna migawka linii (przeliczenie). */
    public const REASON_LINE_DELETED = 'line_deleted';
    // Równe ReconcileEngine::CONFLICT_STALE_ASSIGNMENT (DecisionHistoryTest pilnuje); wpisane, a nie
    // wzięte z silnika, bo wyzwalacz usunięcia linii ładuje tę klasę i nie powinien ładować silnika.
    public const REASON_STALE = 'stale_assignment';
    public const REASONS = [self::REASON_LINE_DELETED, self::REASON_STALE];

    public const REFUSED_UNKNOWN_DECISION = 'unknown_decision';
    public const REFUSED_NOT_PRIMARY = 'decision_not_revocable';
    public const REFUSED_ALREADY_ENDED = 'decision_already_ended';

    /** Historia w złym kształcie: klej czyta ją z bazy, więc to błąd danych, nie odmowa. */
    public const INVALID_HISTORY = 'invalid_decision_history';

    /** Chwila w zapisie bazy: RRRR-MM-DD GG:MM:SS. */
    private const MOMENT = '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/';

    /**
     * Identyfikatory wierszy pierwotnych obowiązujących w chwili $asOf (włącznie), rosnąco.
     *
     * @param list<array{id: int, type: string, target: ?int, date: string}> $rows
     * @param string|null $asOf chwila RRRR-MM-DD GG:MM:SS; null = cała historia
     * @return list<int>
     * @throws \InvalidArgumentException INVALID_HISTORY
     */
    public static function effective(array $rows, ?string $asOf = null): array
    {
        $byId = self::validated($rows);
        $ended = [];
        $primary = [];
        foreach ($byId as $id => $row) {
            if ($asOf !== null && $row['date'] > $asOf) {
                continue;
            }
            if (in_array($row['type'], self::ENDING_TYPES, true)) {
                $ended[$row['target']] = true;
            } else {
                $primary[] = $id;
            }
        }
        return array_values(array_filter($primary, static fn(int $id): bool => !isset($ended[$id])));
    }

    /**
     * Czy wiersz $target można teraz zakończyć (cofnąć albo unieważnić); null = można.
     *
     * @param list<array{id: int, type: string, target: ?int, date: string}> $rows historia rachunku
     */
    public static function endRefusal(array $rows, int $target): ?string
    {
        $byId = self::validated($rows);
        if (!isset($byId[$target])) {
            return self::REFUSED_UNKNOWN_DECISION;
        }
        if (!in_array($byId[$target]['type'], self::PRIMARY_TYPES, true)) {
            return self::REFUSED_NOT_PRIMARY;
        }
        return in_array($target, self::effective($rows), true) ? null : self::REFUSED_ALREADY_ENDED;
    }

    /**
     * @param list<array{id: int, type: string, target: ?int, date: string}> $rows
     * @return array<int, array{id: int, type: string, target: ?int, date: string}> według identyfikatora
     */
    private static function validated(array $rows): array
    {
        $byId = [];
        foreach ($rows as $row) {
            $valid = is_array($row) && is_int($row['id'] ?? null) && !isset($byId[$row['id']])
                && in_array($row['type'] ?? null, self::TYPES, true)
                && is_string($row['date'] ?? null) && preg_match(self::MOMENT, $row['date']) === 1
                && (in_array($row['type'], self::ENDING_TYPES, true) ? is_int($row['target'] ?? null) : ($row['target'] ?? null) === null);
            if (!$valid) {
                throw new \InvalidArgumentException(self::INVALID_HISTORY);
            }
            $byId[$row['id']] = $row;
        }
        ksort($byId);
        return $byId;
    }
}
