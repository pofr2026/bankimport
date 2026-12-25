<?php

namespace BankImport;

use BankImport\Reconcile\CalendarDate;
use BankImport\Reconcile\CanonicalDocument;

require_once __DIR__ . '/ScopeEdge.php';
require_once __DIR__ . '/Reconcile/CalendarDate.php';
require_once __DIR__ . '/Reconcile/CanonicalDocument.php';

/**
 * Choices of the reconcile screen by the periods of the loaded statements (docs/specs/tryb-uzgadniaj.md §39.5,
 * D2E-c): the last months, which the screen shows without a choice, and the years.
 *
 * A choice also takes the neighbouring statements that the date window of the rules can reach
 * (MatchRules::edgeDays()): a line near the first day may belong to an entry booked before it, and without that
 * entry it would look missing, or pair with another entry of the same amount. Notifications (camt.054) carry the
 * details of batches, so they follow the days of the chosen statements.
 */
final class FilePeriods
{
    public const DEFAULT_MONTHS = 12;
    private const LAST_DAY = '9999-12-31';

    /** @var list<array<string, mixed>> */
    private array $loaded;
    private int $edgeDays;

    /**
     * @param list<array{evidence: int, date: string, messageType: string,
     *             statements: list<array{statementId: ?string, dateFrom: ?string, dateTo: ?string, seq: ?string, fingerprint: string}>}> $loaded
     *        EvidenceRegistry::loaded()
     */
    public function __construct(array $loaded, int $edgeDays)
    {
        $this->loaded = $loaded;
        $this->edgeDays = $edgeDays;
    }

    /**
     * The last DEFAULT_MONTHS months up to the end of the newest statement, not up to today: an account without
     * new files keeps its result.
     *
     * @return array{0: string, 1: string}|null first and last day; null without a statement that names its period
     */
    public function recentPeriod(): ?array
    {
        $end = null;
        foreach ($this->loaded as $file) {
            foreach (self::isStatement($file) ? self::periods($file) : array() as [, $to]) {
                $end = max((string) $end, $to);
            }
        }
        if ($end === null) {
            return null;
        }
        // Counted from the day after the end, so a period that ends with a month starts with a month.
        [$year, $month, $day] = CalendarDate::parts(CalendarDate::shift($end, 1));
        return array(gmdate('Y-m-d', gmmktime(0, 0, 0, $month - self::DEFAULT_MONTHS, $day, $year)), $end);
    }

    /**
     * Files of recentPeriod() with their neighbours. A file without a period is left out only when it was loaded
     * before them, so it cannot hold anything newer.
     *
     * @return list<int> evidence ids in the order of the loaded files
     */
    public function recent(): array
    {
        $period = $this->recentPeriod();
        if ($period === null) {
            return array_column($this->loaded, 'evidence');
        }
        $first = CalendarDate::shift($period[0], -$this->edgeDays);
        return $this->during($first, null, static fn(array $file, string $from): bool => self::loadedOn($file) >= $from);
    }

    /**
     * Files of every year in which a statement ends, newest year first, with their neighbours.
     *
     * @return array<int, list<int>> evidence ids in the order of the loaded files; a file without a period is in
     *         no year
     */
    public function byYear(): array
    {
        $years = array();
        foreach (array_filter($this->loaded, array(self::class, 'isStatement')) as $file) {
            foreach (self::periods($file) as [, $to]) {
                $years[(int) substr($to, 0, 4)] = array();
            }
        }
        krsort($years);
        foreach (array_keys($years) as $year) {
            $years[$year] = $this->during(
                CalendarDate::shift(sprintf('%04d-01-01', $year), -$this->edgeDays),
                CalendarDate::shift(sprintf('%04d-12-31', $year), $this->edgeDays),
                static fn(): bool => false
            );
        }
        return $years;
    }

    /** @param list<int> $chosen evidence ids of the scope */
    public function edge(array $chosen): ScopeEdge
    {
        $isChosen = array_flip($chosen);
        $covered = array();
        $known = array();
        foreach ($this->loaded as $file) {
            if (isset($isChosen[$file['evidence']]) && self::isStatement($file)) {
                array_push($covered, ...self::periods($file));
                $known += array_flip(array_column($file['statements'], 'fingerprint'));
            }
        }
        $firstDay = $covered === array() ? null : min(array_column($covered, 0));
        $omitted = array();
        $statements = 0;
        $notifications = array();
        $notificationCount = 0;
        foreach ($this->loaded as $file) {
            if (isset($isChosen[$file['evidence']])) {
                continue;
            }
            if (!self::isStatement($file)) {
                $within = array_filter(self::periods($file), static fn(array $period): bool => self::overlaps($period, $covered));
                array_push($notifications, ...$within);
                // Without a period it may belong to the chosen days unless it was loaded before them.
                $undated = self::periods($file) === array() && $firstDay !== null && self::loadedOn($file) >= $firstDay;
                $notificationCount += (int) ($within !== array() || $undated);
                continue;
            }
            foreach ($file['statements'] as $statement) {
                // The same statement from another file is not missing; the same days with other content are.
                if (!isset($known[$statement['fingerprint']])) {
                    $known[$statement['fingerprint']] = true;
                    $statements++;
                    array_push($omitted, ...self::periods(array('statements' => array($statement))));
                }
            }
        }
        return new ScopeEdge($statements, $notificationCount, $omitted, $covered, $notifications, $this->edgeDays);
    }

    /**
     * Whether a statement left out of the scope lies between two chosen ones, so a difference between their
     * balances says nothing. True as well when the days of one of them are not known.
     *
     * @param list<int> $chosen evidence ids of the scope
     * @param string    $from   fingerprint of the earlier statement, $to of the later one (`between` of
     *                          StatementChecks::continuityOfChain())
     */
    public function omittedBetween(array $chosen, string $from, string $to): bool
    {
        $isChosen = array_flip($chosen);
        $days = array();
        $known = array();
        $omitted = array();
        foreach (array_filter($this->loaded, array(self::class, 'isStatement')) as $file) {
            foreach ($file['statements'] as $statement) {
                if (isset($isChosen[$file['evidence']])) {
                    $known[$statement['fingerprint']] = true;
                    foreach (self::periods(array('statements' => array($statement))) as $period) {
                        $days[$statement['fingerprint']] = $period;
                    }
                } else {
                    $omitted[$statement['fingerprint']] = $statement;
                }
            }
        }
        $omitted = array_diff_key($omitted, $known);
        if ($omitted === array()) {
            return false;
        }
        if (!isset($days[$from], $days[$to])) {
            return true;
        }
        [$first, $last] = array($days[$from][0], $days[$to][1]);
        foreach (self::periods(array('statements' => $omitted)) as [$start, $end]) {
            if ($start >= $first && $end <= $last) {
                return true;
            }
        }
        return false;
    }

    /**
     * Statements that touch the days from $first to $last (null = no end), and the notifications of all days
     * these statements cover: a statement that starts before $first needs the details of its first days too.
     *
     * @param callable(array<string, mixed>, string): bool $undated whether a file without a period belongs to
     *        the files from the given day on
     * @return list<int>
     */
    private function during(string $first, ?string $last, callable $undated): array
    {
        $files = array();
        $days = array(array($first, $last ?? self::LAST_DAY));
        foreach (array(true, false) as $statements) {
            foreach ($this->loaded as $file) {
                if (self::isStatement($file) !== $statements) {
                    continue;
                }
                $periods = self::periods($file);
                if ($periods === array() ? $undated($file, $days[0][0]) : array_filter($periods, static fn(array $p): bool => self::overlaps($p, $days)) !== array()) {
                    $files[$file['evidence']] = $periods;
                }
            }
            if ($statements && $files !== array()) {
                $covered = array_merge($days, ...array_values($files));
                $days = array(array(min(array_column($covered, 0)), max(array_column($covered, 1))));
            }
        }
        return array_values(array_filter(array_column($this->loaded, 'evidence'), static fn(int $id): bool => isset($files[$id])));
    }

    /**
     * @param array{0: string, 1: string}       $period
     * @param list<array{0: string, 1: string}> $others
     */
    private static function overlaps(array $period, array $others): bool
    {
        foreach ($others as [$from, $to]) {
            if ($period[1] >= $from && $period[0] <= $to) {
                return true;
            }
        }
        return false;
    }

    private static function isStatement(array $file): bool
    {
        return $file['messageType'] === CanonicalDocument::TYPE_STATEMENT;
    }

    private static function loadedOn(array $file): string
    {
        return substr($file['date'], 0, 10);
    }

    /** @return list<array{0: string, 1: string}> first and last day of each statement of the file that names one */
    private static function periods(array $file): array
    {
        $periods = array();
        foreach ($file['statements'] as $statement) {
            $from = $statement['dateFrom'] ?? $statement['dateTo'];
            if ($from !== null) {
                $periods[] = array($from, $statement['dateTo'] ?? $from);
            }
        }
        return $periods;
    }
}
