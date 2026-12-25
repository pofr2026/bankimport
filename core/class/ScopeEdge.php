<?php

namespace BankImport;

use BankImport\Reconcile\BankPositions;
use BankImport\Reconcile\CalendarDate;
use BankImport\Reconcile\LedgerLine;

require_once __DIR__ . '/Reconcile/CalendarDate.php';

/**
 * Where a scope of files ends although the account has more statements (docs/specs/tryb-uzgadniaj.md §39.5). An
 * item near an omitted statement may belong to an entry the run did not see: the screen marks it, and "accept
 * all" leaves its pair to the user.
 */
final class ScopeEdge
{
    /** @var list<array{0: int, 1: int}> day numbers, first and last, near omitted days */
    private array $near = array();
    private int $omittedStatements;
    private int $omittedNotifications;
    /** @var array<string, bool> */
    private array $known = array();

    /**
     * @param int                               $omittedStatements    statements left out, each content once
     * @param int                               $omittedNotifications notification files (camt.054) left out although
     *                                                                they are about chosen days
     * @param list<array{0: string, 1: string}> $omitted              periods of the statements left out
     * @param list<array{0: string, 1: string}> $covered              periods of the chosen statements
     * @param list<array{0: string, 1: string}> $notifications        periods of the notifications left out; the
     *                                                                chosen statements lack the details of their days
     * @param int                               $edgeDays             days around an omitted day that count as near
     */
    public function __construct(int $omittedStatements, int $omittedNotifications, array $omitted, array $covered, array $notifications, int $edgeDays)
    {
        $this->omittedStatements = $omittedStatements;
        $this->omittedNotifications = $omittedNotifications;
        $days = static fn(array $period): array => array(CalendarDate::dayNumber($period[0]), CalendarDate::dayNumber($period[1]));
        $covered = self::merged(array_map($days, $covered));
        $missing = array_map($days, $notifications);
        foreach (self::merged(array_map($days, $omitted)) as $interval) {
            array_push($missing, ...self::without($interval, $covered));
        }
        $this->near = self::merged(array_map(static fn(array $interval): array => array($interval[0] - $edgeDays, $interval[1] + $edgeDays), $missing));
    }

    public function omittedStatements(): int
    {
        return $this->omittedStatements;
    }

    public function omittedNotifications(): int
    {
        return $this->omittedNotifications;
    }

    public function isNear(string $date): bool
    {
        if (!isset($this->known[$date])) {
            $day = CalendarDate::dayNumber($date);
            $this->known[$date] = false;
            foreach ($this->near as [$first, $last]) {
                if ($day >= $first && $day <= $last) {
                    $this->known[$date] = true;
                    break;
                }
            }
        }
        return $this->known[$date];
    }

    /**
     * The pairs of a run without those that have a side near an omitted statement.
     *
     * @param list<array{bankIdentity: string, ledgerLineId: int}> $pairs
     * @param list<LedgerLine>                                     $lines lines of the run
     * @return list<array<string, mixed>>
     */
    public function pairsInside(array $pairs, BankPositions $positions, array $lines): array
    {
        if ($this->near === array()) {
            return $pairs;
        }
        $dates = array();
        foreach ($lines as $line) {
            $dates[$line->id] = $line->operationDate;
        }
        return array_values(array_filter($pairs, fn(array $pair): bool => !$this->isNear($dates[$pair['ledgerLineId']])
            && !$this->isNear($positions->find($pair['bankIdentity'])['bookingDate'])));
    }

    /**
     * @param list<array{0: int, 1: int}> $intervals
     * @return list<array{0: int, 1: int}> in order, overlapping and adjacent ones joined
     */
    private static function merged(array $intervals): array
    {
        sort($intervals);
        $merged = array();
        foreach ($intervals as [$first, $last]) {
            $end = count($merged) - 1;
            if ($end >= 0 && $first <= $merged[$end][1] + 1) {
                $merged[$end][1] = max($merged[$end][1], $last);
            } else {
                $merged[] = array($first, $last);
            }
        }
        return $merged;
    }

    /**
     * @param array{0: int, 1: int}       $interval
     * @param list<array{0: int, 1: int}> $covered merged()
     * @return list<array{0: int, 1: int}> parts of $interval outside $covered
     */
    private static function without(array $interval, array $covered): array
    {
        [$first, $last] = $interval;
        $parts = array();
        foreach ($covered as [$from, $to]) {
            if ($to < $first || $from > $last) {
                continue;
            }
            if ($from > $first) {
                $parts[] = array($first, $from - 1);
            }
            $first = $to + 1;
        }
        if ($first <= $last) {
            $parts[] = array($first, $last);
        }
        return $parts;
    }
}
