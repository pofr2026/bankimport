<?php

namespace BankImport\Tests\Unit;

use BankImport\FilePeriods;
use BankImport\Reconcile\CalendarDate;
use BankImport\Reconcile\CanonicalDocument;
use BankImport\Reconcile\MatchInput;
use BankImport\Reconcile\MatchResult;
use BankImport\Reconcile\MatchRules;
use BankImport\Reconcile\ReconcileEngine;
use BankImport\Tests\Support\MatchInputBuilder as B;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Domyślny zakres ekranu: ostatnie 12 miesięcy, lata i granica zakresu (docs/specs/tryb-uzgadniaj.md §39.5,
 * zmiana D2E-c). $loaded jak z EvidenceRegistry::loaded(), od najnowszego pliku.
 */
final class FilePeriodsTest extends TestCase
{
    private const EDGE = 20;

    /** @param array{0: ?string, 1: ?string} ...$periods */
    private static function file(int $id, array ...$periods): array
    {
        return self::loaded($id, CanonicalDocument::TYPE_STATEMENT, '2026-07-01 10:00:00', $periods);
    }

    private static function loaded(int $id, string $type, string $loadedOn, array $periods): array
    {
        return ['evidence' => $id, 'date' => $loadedOn, 'messageType' => $type, 'statements' => array_map(
            static fn(array $p, int $index): array => ['statementId' => 'ST-' . $id, 'dateFrom' => $p[0], 'dateTo' => $p[1], 'seq' => null, 'fingerprint' => $p[2] ?? $id . '-' . $index],
            $periods,
            array_keys($periods)
        )];
    }

    /** @return array<string, array{string, string}> koniec najnowszego wyciągu → pierwszy dzień */
    public static function ends(): array
    {
        return [
            'koniec miesiąca'               => ['2026-06-30', '2025-07-01'],
            'środek miesiąca'               => ['2026-06-17', '2025-06-18'],
            'koniec lutego'                 => ['2026-02-28', '2025-03-01'],
            '29 lutego'                     => ['2024-02-29', '2023-03-01'],
            'dzień przed 29 lutego'         => ['2024-02-28', '2023-03-01'],
            'koniec roku'                   => ['2025-12-31', '2025-01-01'],
        ];
    }

    #[DataProvider('ends')]
    public function test_d2ec_twelve_months_end_with_the_newest_statement(string $end, string $from): void
    {
        $periods = new FilePeriods([self::file(2, ['2020-01-01', '2020-01-31']), self::file(1, ['2023-01-01', $end])], self::EDGE);
        $this->assertSame([$from, $end], $periods->recentPeriod(), 'od końca najnowszego wyciągu, nie od dziś ani od ostatnio wczytanego pliku');
    }

    /** Sąsiednie wyciągi w zasięgu okna dat są dobierane, starsze pominięte. */
    public function test_d2ec_the_neighbouring_statements_belong_to_the_scope(): void
    {
        $loaded = [
            self::file(9, ['2026-06-01', '2026-06-30']),
            self::file(8, ['2025-07-01', '2025-07-31']),
            self::file(7, ['2025-06-11', '2025-06-11']),
            self::file(6, ['2025-06-10', '2025-06-10']),
            self::file(5, ['2025-01-01', '2025-05-31'], ['2026-05-01', '2026-05-31']),
        ];
        $this->assertSame([9, 8, 7, 5], (new FilePeriods($loaded, self::EDGE))->recent(), '20 dni przed 2025-07-01 to 2025-06-11');
        $this->assertSame([9, 8, 5], (new FilePeriods($loaded, 0))->recent());
    }

    /** Plik bez okresu: starszy tylko wtedy, gdy wczytano go przed zakresem; bez wyciągów z okresem wszystko. */
    public function test_d2ec_files_without_a_period(): void
    {
        $undated = static fn(int $id, string $loadedOn): array => self::loaded($id, CanonicalDocument::TYPE_NOTIFICATION, $loadedOn, [[null, null]]);
        $loaded = [self::file(3, ['2026-06-30', '2026-06-30']), $undated(2, '2025-06-11 00:00:00'), $undated(1, '2025-06-10 23:59:59')];
        $this->assertSame([3, 2], (new FilePeriods($loaded, self::EDGE))->recent());

        $none = new FilePeriods([$undated(2, '2026-01-01 10:00:00'), $undated(1, '2020-01-01 10:00:00')], self::EDGE);
        $this->assertNull($none->recentPeriod());
        $this->assertSame([2, 1], $none->recent());
        $this->assertSame([], (new FilePeriods([], self::EDGE))->recent());
    }

    /** Koniec okresu dają wyciągi, nie awiza camt.054. */
    public function test_d2ec_a_notification_does_not_move_the_period(): void
    {
        $loaded = [
            self::loaded(2, CanonicalDocument::TYPE_NOTIFICATION, '2026-07-05 10:00:00', [['2026-07-04', '2026-07-04']]),
            self::file(1, ['2026-06-01', '2026-06-30']),
        ];
        $this->assertSame(['2025-07-01', '2026-06-30'], (new FilePeriods($loaded, self::EDGE))->recentPeriod());
    }

    public function test_wy5_files_of_a_year_with_their_neighbours(): void
    {
        $loaded = [
            self::file(9, ['2026-01-21', '2026-01-21']), self::file(8, ['2026-01-20', '2026-01-20']),
            self::file(7, ['2025-01-01', '2025-12-31']), self::file(6, ['2024-12-12', '2024-12-12']),
            self::file(5, ['2024-12-11', '2024-12-11']), self::file(4, [null, null]),
        ];
        $this->assertSame([2026 => [9, 8, 7], 2025 => [8, 7, 6], 2024 => [7, 6, 5]], (new FilePeriods($loaded, self::EDGE))->byYear());
        $this->assertSame([], (new FilePeriods([], self::EDGE))->byYear());
    }

    /** Awiza z początku dobranego wyciągu mają szczegóły jego paczek, choć kończą się przed zakresem. */
    public function test_d2ec_notifications_follow_the_days_of_the_chosen_statements(): void
    {
        $notification = static fn(int $id, ?string $date, string $loadedOn = '2026-07-01 10:00:00'): array => self::loaded($id, CanonicalDocument::TYPE_NOTIFICATION, $loadedOn, [[$date, $date]]);
        $loaded = [
            $notification(9, '2026-07-02'), self::file(8, ['2025-07-01', '2026-06-30']), $notification(7, '2025-06-01'),
            self::file(6, ['2025-06-01', '2025-06-30']), $notification(5, '2025-05-31'), self::file(4, ['2025-05-01', '2025-05-31']),
            $notification(3, null, '2025-06-01 08:00:00'), $notification(2, null, '2025-05-31 08:00:00'),
        ];
        $periods = new FilePeriods($loaded, self::EDGE);
        $this->assertSame([9, 8, 7, 6, 3], $periods->recent());
        $this->assertSame(0, $periods->edge($periods->recent())->omittedNotifications());
        $this->assertSame([2026 => [9, 8, 7, 6, 5, 4], 2025 => [9, 8, 7, 6, 5, 4]], (new FilePeriods($loaded, 366))->byYear());

        $own = $periods->edge([8, 6, 3]);
        $this->assertSame(1, $own->omittedNotifications(), 'awizo 7 z dni wyciągu 6; 5 i 9 są spoza wybranych dni');
        $this->assertSame([true, false], [$own->isNear('2025-06-21'), $own->isNear('2025-06-22')], 'dni pominiętego awiza są przy granicy, choć wyciąg je obejmuje');
    }

    /** Ten sam okres o innej treści to inny wyciąg; ten sam odcisk z drugiego pliku nie jest pominięty. */
    public function test_d2ec_omitted_statements_are_counted_by_their_content(): void
    {
        $loaded = [
            self::file(5, ['2026-03-02', '2026-03-02', 'A']), self::file(4, ['2026-03-01', '2026-03-01', 'B']), self::file(3, ['2026-03-01', '2026-03-01', 'C']),
            self::file(2, ['2026-02-28', '2026-02-28', 'D']), self::file(1, ['2026-02-28', '2026-02-28', 'D']),
        ];
        $periods = new FilePeriods($loaded, 0);
        $this->assertSame(2, $periods->edge([5, 4])->omittedStatements(), 'C obok B z tego samego dnia i jedno D');
        $this->assertFalse($periods->edge([5, 4])->isNear('2026-03-01'), 'dzień ma wybrany wyciąg');
        $this->assertSame(0, $periods->edge([5, 4, 3, 2])->omittedStatements());
    }

    /** Przerwa sald między dwoma wybranymi wyciągami nic nie znaczy, gdy między nimi leży pominięty. */
    public function test_d2ec_a_gap_with_an_omitted_statement_in_between(): void
    {
        $loaded = [
            self::file(5, ['2026-03-01', '2026-03-31']), self::file(4, ['2026-02-01', '2026-02-28']), self::file(3, ['2026-01-31', '2026-01-31']),
            self::file(2, ['2026-01-31', '2026-01-31']), self::file(1, ['2025-12-01', '2025-12-31']),
        ];
        $periods = new FilePeriods($loaded, self::EDGE);
        $this->assertTrue($periods->omittedBetween([5, 3], '3-0', '5-0'));
        $this->assertTrue($periods->omittedBetween([4, 3], '3-0', '4-0'), 'drugi wyciąg tego samego dnia');
        $this->assertFalse($periods->omittedBetween([5, 4], '4-0', '5-0'), 'starsze pominięte nie leżą pomiędzy');
        $this->assertFalse($periods->omittedBetween([5, 4, 3, 2, 1], '3-0', '5-0'));
        $this->assertTrue($periods->omittedBetween([5, 4], 'nieznany', '5-0'), 'bez dni wyciągu nie da się rozstrzygnąć');
    }

    /** Identyfikator nie wskazuje wyciągu: po zamaskowaniu numeru rachunku kilka wyciągów może mieć ten sam. */
    public function test_a_gap_is_judged_by_the_statement_not_by_its_id(): void
    {
        $loaded = array_map(static function (array $file): array {
            $file['statements'][0]['statementId'] = '*';
            return $file;
        }, [
            self::file(4, ['2026-03-01', '2026-03-31']), self::file(3, ['2026-02-01', '2026-02-28']),
            self::file(2, ['2025-12-01', '2025-12-31']), self::file(1, ['2025-11-01', '2025-11-30']),
        ]);
        $periods = new FilePeriods($loaded, self::EDGE);
        $this->assertFalse($periods->omittedBetween([4, 3, 1], '3-0', '4-0'), 'pominięty grudzień nie leży między lutym a marcem');
        $this->assertTrue($periods->omittedBetween([4, 3, 1], '1-0', '3-0'));
    }

    /** Dni blisko pominiętych wyciągów; dzień, który ma też wybrany wyciąg, nie jest pominięty. */
    public function test_d2ec_days_near_omitted_statements(): void
    {
        $loaded = [
            self::file(5, ['2026-03-01', '2026-03-31']), self::file(4, ['2026-01-01', '2026-01-31']),
            self::file(3, ['2025-11-01', '2025-11-30', 'X']), self::file(2, ['2025-11-01', '2025-11-30', 'X']), self::file(1, [null, null]),
        ];
        $edge = (new FilePeriods($loaded, 5))->edge([5, 3]);
        $this->assertSame(2, $edge->omittedStatements(), 'wyciąg 4 i plik bez okresu; 2 jest tym samym wyciągiem co wybrany 3');
        foreach (['2025-12-26' => false, '2025-12-27' => true, '2026-01-15' => true, '2026-02-05' => true, '2026-02-06' => false, '2025-11-15' => false, '2026-03-02' => false] as $date => $near) {
            $this->assertSame($near, $edge->isNear($date), $date);
        }
        $all = (new FilePeriods($loaded, 5))->edge([5, 4, 3, 2, 1]);
        $this->assertSame(0, $all->omittedStatements());
        $this->assertFalse($all->isNear('2026-01-15'));
    }

    /** Pominięte dni wewnątrz wybranego okresu i wyciąg wystający poza wybrany. */
    public function test_d2ec_partly_covered_statements_are_omitted_where_nothing_covers_them(): void
    {
        $loaded = [self::file(2, ['2026-01-10', '2026-01-20']), self::file(1, ['2026-01-01', '2026-01-31'])];
        $edge = (new FilePeriods($loaded, 0))->edge([2]);
        $this->assertSame(1, $edge->omittedStatements());
        $this->assertSame([true, false, false, true], array_map([$edge, 'isNear'], ['2026-01-09', '2026-01-10', '2026-01-20', '2026-01-21']));
    }

    public function test_d2ec_the_edge_follows_the_date_window_of_the_rules(): void
    {
        $this->assertSame(20, MatchRules::edgeDays([]));
        $this->assertSame(16, MatchRules::edgeDays([MatchRules::SETTING_DAYS_BEFORE => '1', MatchRules::SETTING_DAYS_AFTER => '7']));
        $this->assertSame(20, MatchRules::edgeDays([MatchRules::SETTING_DAYS_AFTER => 'x']), 'zła wartość: przeliczenie i tak jest odmową');
    }

    /**
     * Warunek zlecenia (3): w pokazanym okresie zakres 12 miesięcy daje te same pary, braki i pozycje w drodze co
     * wszystkie pliki. Losowe wyciągi od jednego do dziewięciu dni, paczki ze szczegółami, dużo remisów przy
     * granicy; bez sąsiednich wyciągów te same dane dają fałszywe wyniki, więc próba by je wykryła.
     */
    public function test_d2ec_the_edge_of_the_scope_changes_nothing_inside_the_period(): void
    {
        $differences = ['z sąsiednimi' => 0, 'bez sąsiednich' => 0];
        for ($seed = 1; $seed <= 400; $seed++) {
            [$statements, $lines, $rules] = self::days($seed);
            $start = CalendarDate::shift('2026-01-01', 45);
            $full = self::inPeriod($statements, $lines, $rules, '2026-01-01', $start);
            $edge = MatchRules::edgeDays([MatchRules::SETTING_DAYS_BEFORE => (string) $rules[0], MatchRules::SETTING_DAYS_AFTER => (string) $rules[1]]);
            $differences['z sąsiednimi'] += (int) ($full !== self::inPeriod($statements, $lines, $rules, CalendarDate::shift($start, -$edge), $start));
            $differences['bez sąsiednich'] += (int) ($full !== self::inPeriod($statements, $lines, $rules, $start, $start));
        }
        $this->assertSame(0, $differences['z sąsiednimi']);
        $this->assertGreaterThan(40, $differences['bez sąsiednich'], 'dane sięgają granicy');
    }

    /** @return array{0: list<\BankImport\Reconcile\CanonicalStatement>, 1: list<\BankImport\Reconcile\LedgerLine>, 2: array{int, int}} */
    private static function days(int $seed): array
    {
        mt_srand($seed);
        $rules = [mt_rand(0, 5), mt_rand(0, 5)];
        $statements = [];
        $lines = [];
        $line = static function (int $amount, string $date, ?string $ref = null) use (&$lines, $rules): void {
            $offset = mt_rand(-6, 6);
            // Identyfikator tylko w oknie dat: konflikt daty łączy linię z wpisem dowolnie odległym, więc
            // zależy od wczytanych plików przy każdym zapasie (§39.5).
            $identified = $ref !== null && $offset >= -$rules[0] && $offset <= $rules[1] && mt_rand(0, 5) === 0;
            $lines[] = B::line(count($lines) + 1, $amount, CalendarDate::shift($date, $offset), $identified ? ['ref' => $ref] : []);
        };
        for ($day = 0, $i = 0; $day < 70; $day += $length, $i++) {
            $length = mt_rand(0, 1) === 0 ? 1 : mt_rand(1, 9);
            $entries = [];
            for ($n = mt_rand(0, 2 * $length); $n > 0; $n--) {
                $date = CalendarDate::shift('2026-01-01', $day + mt_rand(0, $length - 1));
                $ref = 'REF-' . $i . '-' . $n;
                if (mt_rand(0, 3) === 0) {
                    $parts = [[1000, 2500][mt_rand(0, 1)], [1000, 1500][mt_rand(0, 1)]];
                    $entries[] = ['amount' => array_sum($parts), 'date' => $date, 'ref' => $ref, 'details' => array_map(static fn(int $part): array => ['amount' => $part], $parts)];
                    foreach (mt_rand(0, 2) === 0 ? [array_sum($parts)] : $parts as $part) {
                        $line($part, $date);
                    }
                    continue;
                }
                $amount = [1000, 2500, 4000, -500][mt_rand(0, 3)];
                $entries[] = ['amount' => $amount, 'date' => $date, 'ref' => $ref];
                if (mt_rand(0, 4) > 0) {
                    $line($amount, $date, $ref);
                }
            }
            $statements[] = B::statement($entries, [
                'id' => 'ST-' . $i, 'seq' => (string) ($i + 1), 'from' => CalendarDate::shift('2026-01-01', $day), 'to' => CalendarDate::shift('2026-01-01', $day + $length - 1),
            ]);
        }
        mt_srand();
        return [$statements, $lines, $rules];
    }

    /** Stan każdej pozycji i linii od $start, policzony z wyciągów kończących się od $first i linii ich okna. */
    private static function inPeriod(array $statements, array $lines, array $rules, string $first, string $start): array
    {
        $end = end($statements)->dateTo;
        $statements = array_values(array_filter($statements, static fn($statement): bool => $statement->dateTo >= $first));
        $input = static fn(array $lines): MatchInput => B::input($statements, $lines, ['daysBefore' => $rules[0], 'daysAfter' => $rules[1], 'periodFrom' => $statements[0]->dateFrom, 'periodTo' => $end]);
        $window = $input([])->rules;
        $lines = array_values(array_filter($lines, static fn($line): bool => $line->operationDate >= $window->ledgerFrom() && $line->operationDate <= $window->ledgerTo()));
        $result = ReconcileEngine::match($input($lines));

        $bankDates = [];
        foreach ($statements as $statement) {
            foreach ($statement->entries as $index => $entry) {
                foreach (array_merge([null], array_keys($entry->details)) as $detail) {
                    $bankDates[B::identity($statement, $index, $detail)] = $entry->bookingDate;
                }
            }
        }
        return self::states($result, $bankDates, array_column(array_map(static fn($line): array => [$line->id, $line->operationDate], $lines), 1, 0), $start);
    }

    /** @return array<string, string> */
    private static function states(MatchResult $result, array $bankDates, array $lineDates, string $start): array
    {
        $states = [];
        $bank = static function (string $identity, string $state) use (&$states, $bankDates, $start): void {
            if ($bankDates[$identity] >= $start) {
                $states['bank ' . $identity] = $state;
            }
        };
        $line = static function (int $id, string $state) use (&$states, $lineDates, $start): void {
            if ($lineDates[$id] >= $start) {
                $states['line ' . $id] = $state;
            }
        };
        foreach ($result->pairs as $pair) {
            $bank($pair['bankIdentity'], 'pair ' . $pair['ledgerLineId'] . $pair['basis']);
            $line($pair['ledgerLineId'], 'pair ' . $pair['bankIdentity']);
        }
        foreach (['ambiguous' => $result->ambiguous, 'conflict' => $result->conflicts] as $state => $groups) {
            foreach ($groups as $group) {
                array_map(static fn(string $identity) => $bank($identity, $state), $group['bankIdentities']);
                array_map(static fn(int $id) => $line($id, $state), $group['ledgerLineIds']);
            }
        }
        foreach ($result->missingInLedger as $item) {
            $bank($item['bankIdentity'], 'missing');
        }
        foreach (['missing' => $result->missingInStatement, 'transit' => $result->inTransit, 'excluded' => $result->excluded] as $state => $items) {
            foreach ($items as $item) {
                if ($item['ledgerLineId'] !== null) {
                    $line($item['ledgerLineId'], $state);
                }
            }
        }
        ksort($states);
        return $states;
    }
}
