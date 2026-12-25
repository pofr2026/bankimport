<?php

namespace BankImport\Reconcile;

require_once __DIR__ . '/CalendarDate.php';
require_once __DIR__ . '/LedgerLine.php';
require_once __DIR__ . '/ReconcileEngine.php';
require_once __DIR__ . '/ReconcileOutcome.php';

/**
 * Potwierdzenie uzgodnienia w natywnym ekranie Dolibarra (docs/specs/tryb-uzgadniaj.md §10, §32):
 * proponowany numer wyciągu, stan „potwierdzone natywnie” z odczytu `rappro` i `num_releve` oraz
 * parametry odsyłacza do listy rdzenia `compta/bank/bankentries_list.php` w trybie `action=reconcile`.
 *
 * Czysta logika: moduł nigdy nie zapisuje `rappro` ani `num_releve` (§10 pkt 2); odsyłacz nie niesie
 * `confirm_reconcile` ani tokenu, więc jego otwarcie niczego nie zapisuje. Zapis wykonuje rdzeń, gdy
 * użytkownik z uprawnieniem `banque`/`consolidate` naciśnie tam „Uzgodnij”.
 */
final class NativeConfirmation
{
    /** Format numeru (ustawienie modułu): znaczniki TOKEN_* dnia końca okresu, reszta dosłownie. */
    public const SETTING_FORMAT = 'BANKIMPORT_RECONCILE_STATEMENT_FORMAT';
    /** Format przy pustym ustawieniu: rok i miesiąc końca okresu (§10 pkt 4). */
    public const DEFAULT_FORMAT = '{yyyy}{mm}';
    /** Ustawienie rdzenia: numer wyciągu dowolnym tekstem; bez niego pole przyjmuje tylko cyfry. */
    public const SETTING_FREE_NUMBER = 'NW_RECEIPTNUMBERFORMAT';
    /** Ustawienie rdzenia: wzorzec numeru wyciągu, sprawdzany przy zapisie uzgodnienia. */
    public const SETTING_NUMBER_RULE = 'BANK_STATEMENT_REGEX_RULE';
    /** Ustawienia, które klej czyta dla state(). */
    public const SETTINGS = [self::SETTING_FORMAT, self::SETTING_FREE_NUMBER, self::SETTING_NUMBER_RULE];

    /** Długość kolumny `llx_bank.num_releve`. */
    public const MAX_NUMBER_LENGTH = 50;

    /**
     * Najwięcej wierszy natywnej listy, przy których odsyłacz zaznacza linie: wszystkie na jednej
     * stronie (`limit`), a `rowid[]` mieści się w adresie. Powyżej odsyłacz niesie tylko filtry.
     */
    public const MAX_TICKED_ROWS = 100;

    /** Powody braku propozycji numeru. */
    public const NUMBER_EMPTY = 'statement_number_empty';
    public const NUMBER_TOO_LONG = 'statement_number_too_long';
    public const NUMBER_NOT_INTEGER = 'statement_number_not_integer';
    public const NUMBER_RULE_MISMATCH = 'statement_number_rule_mismatch';
    public const NUMBER_RULE_INVALID = 'statement_number_rule_invalid';
    public const NUMBER_ALTERED = 'statement_number_altered';

    /** Powody braku odsyłacza (§10 pkt 5). */
    public const LINK_NOT_COMPUTED = 'link_not_computed';
    public const LINK_FILE_ERROR = 'link_file_error';
    public const LINK_BLOCKING_CHECK = 'link_blocking_check';
    public const LINK_CONFLICTS = 'link_conflicts';
    public const LINK_AMBIGUOUS = 'link_ambiguous';
    public const LINK_NOTHING_PENDING = 'link_nothing_pending';

    /** Znaczniki formatu: rok czterocyfrowy, dwie ostatnie cyfry roku, miesiąc i dzień z zerem wiodącym. */
    private const TOKEN_YEAR = '{yyyy}';
    private const TOKEN_SHORT_YEAR = '{yy}';
    private const TOKEN_MONTH = '{mm}';
    private const TOKEN_DAY = '{dd}';

    /**
     * Znaki i sekwencje, które filtr wejścia rdzenia (GETPOST 'alpha'/'alphanohtml': znaczniki HTML, cudzysłów,
     * encje `&#…`, `../`, ukośnik wsteczny przed cyfrą) usunąłby z numeru wpisanego w pole: zapisany numer
     * różniłby się od proponowanego.
     */
    private const ALTERED_BY_CORE_FILTER = '/[<>"&\\\\]|\.\./';

    /**
     * Proponowany numer wyciągu dla okresu kończącego się $periodTo albo powód braku propozycji.
     *
     * @param array<string, string> $settings wartości SETTINGS (brak = puste)
     * @return array{0: ?string, 1: ?string} [numer, powód]
     */
    public static function proposeNumber(string $periodTo, array $settings): array
    {
        $format = (string) ($settings[self::SETTING_FORMAT] ?? '');
        $format = $format === '' ? self::DEFAULT_FORMAT : $format;
        [$year, $month, $day] = CalendarDate::parts($periodTo);
        $fullYear = sprintf('%04d', $year);
        $number = strtr($format, [
            self::TOKEN_YEAR => $fullYear, self::TOKEN_SHORT_YEAR => substr($fullYear, -2),
            self::TOKEN_MONTH => sprintf('%02d', $month), self::TOKEN_DAY => sprintf('%02d', $day),
        ]);

        if (trim($number) === '') {
            return [null, self::NUMBER_EMPTY];
        }
        if (strlen($number) > self::MAX_NUMBER_LENGTH) {
            return [null, self::NUMBER_TOO_LONG];
        }
        // Bez SETTING_FREE_NUMBER pole rdzenia przyjmuje cyfry, a wartość początkową czyta GETPOSTINT: numer
        // musi przejść przez (int) bez zmiany (bez zera wiodącego, w zakresie PHP_INT_MAX).
        if ((int) ($settings[self::SETTING_FREE_NUMBER] ?? 0) === 0 && (!ctype_digit($number) || (string) (int) $number !== $number)) {
            return [null, self::NUMBER_NOT_INTEGER];
        }
        if (trim($number) !== $number || preg_match(self::ALTERED_BY_CORE_FILTER, $number) === 1) {
            return [null, self::NUMBER_ALTERED];
        }
        $rule = (string) ($settings[self::SETTING_NUMBER_RULE] ?? '');
        if ($rule !== '') {
            // Jak rdzeń (account.class.php, update_conciliation()): wzorzec między ukośnikami, bez ucieczki.
            $matched = @preg_match('/' . $rule . '/', $number);
            if ($matched === false) {
                return [null, self::NUMBER_RULE_INVALID];
            }
            if ($matched !== 1) {
                return [null, self::NUMBER_RULE_MISMATCH];
            }
        }
        return [$number, null];
    }

    /**
     * Stan potwierdzenia przeliczenia.
     *
     * - `accepted`: linie par przyjętych (stan `confirmed`: przyjęcie, para i grupa ręczna), m;
     * - `confirmed`: z nich linie z `rappro = 1`, n (tylko odczyt, §10 pkt 6);
     * - `otherNumber`: linie potwierdzone pod numerem innym niż proponowany (ostrzeżenie, bez poprawiania);
     * - `pending`: linie przyjęte bez `rappro`, do zaznaczenia w natywnej liście;
     * - `number` / `numberRefusal`: proposeNumber() dla końca okresu;
     * - `linkRefusal`: powód braku odsyłacza albo null; `window`: [od, do] dat listy, gdy odsyłacz jest.
     *
     * @param array<int, LedgerLine>  $lines    linie rachunku po identyfikatorze (co najmniej linie par)
     * @param array<string, string>   $settings wartości SETTINGS
     * @return array{accepted: list<int>, confirmed: list<int>, otherNumber: array<int, string>, pending: list<int>,
     *               number: ?string, numberRefusal: ?string, linkRefusal: ?string, window: ?array{0: string, 1: string}}
     */
    public static function state(ReconcileOutcome $outcome, array $lines, array $settings): array
    {
        $state = [
            'accepted' => [], 'confirmed' => [], 'otherNumber' => [], 'pending' => [],
            'number' => null, 'numberRefusal' => null, 'linkRefusal' => self::LINK_NOT_COMPUTED, 'window' => null,
        ];
        if ($outcome->status !== ReconcileOutcome::STATUS_COMPUTED) {
            return $state;
        }
        $rules = $outcome->rules;
        $match = $outcome->match;
        [$state['number'], $state['numberRefusal']] = self::proposeNumber($rules->periodTo, $settings);

        $accepted = [];
        foreach ($match->pairs as $pair) {
            if ($pair['state'] === ReconcileEngine::STATE_CONFIRMED) {
                $accepted[$pair['ledgerLineId']] = $pair['ledgerLineId'];
            }
        }
        sort($accepted);
        $state['accepted'] = $accepted;
        $from = $rules->periodFrom;
        $to = $rules->periodTo;
        foreach ($state['accepted'] as $id) {
            $line = $lines[$id] ?? null;
            if (!$line instanceof LedgerLine) {
                // Linia usunięta po przeliczeniu: nie ma czego zaznaczyć.
                continue;
            }
            if ($line->reconciled) {
                $state['confirmed'][] = $id;
                // Bez numeru nie ma z czym porównać (rdzeń uzgadnia zawsze z numerem; tu tylko dane spoza ekranu).
                if ($state['number'] !== null && $line->statementNumber !== null && $line->statementNumber !== $state['number']) {
                    $state['otherNumber'][$id] = (string) $line->statementNumber;
                }
                continue;
            }
            $state['pending'][] = $id;
            $from = min($from, $line->operationDate);
            $to = max($to, $line->operationDate);
        }

        $state['linkRefusal'] = self::linkRefusal($outcome, $state['pending']);
        $state['window'] = $state['linkRefusal'] === null ? [$from, $to] : null;
        return $state;
    }

    /**
     * Parametry odsyłacza do natywnej listy (state() bez linkRefusal). $rows: linie rachunku z datą
     * operacji w oknie state()['window']; wierszami listy są te bez `rappro` (filtr `search_conciliated=0`).
     *
     * @param array{pending: list<int>, number: ?string, window: array{0: string, 1: string}} $state
     * @param list<LedgerLine> $rows
     * @return array{query: array<string, mixed>, ticked: bool} ticked = linie zaznaczone w odsyłaczu
     */
    public static function link(int $accountId, array $state, array $rows): array
    {
        [$from, $to] = $state['window'];
        [$fromYear, $fromMonth, $fromDay] = CalendarDate::parts($from);
        [$toYear, $toMonth, $toDay] = CalendarDate::parts($to);
        $query = [
            'action' => 'reconcile', 'id' => $accountId, 'search_account' => $accountId, 'search_conciliated' => 0,
            'search_start_dtday' => $fromDay, 'search_start_dtmonth' => $fromMonth, 'search_start_dtyear' => $fromYear,
            'search_end_dtday' => $toDay, 'search_end_dtmonth' => $toMonth, 'search_end_dtyear' => $toYear,
        ];
        if ($state['number'] !== null) {
            $query['num_releve'] = $state['number'];
        }
        $shown = count(array_filter($rows, static fn(LedgerLine $line): bool => !$line->reconciled
            && $line->operationDate >= $from && $line->operationDate <= $to));
        $ticked = $shown <= self::MAX_TICKED_ROWS;
        if ($ticked) {
            $query['limit'] = $shown;
            $query['rowid'] = $state['pending'];
        }
        return ['query' => $query, 'ticked' => $ticked];
    }

    /** @param list<int> $pending */
    private static function linkRefusal(ReconcileOutcome $outcome, array $pending): ?string
    {
        foreach ($outcome->files as $file) {
            if ($file['errors'] !== []) {
                return self::LINK_FILE_ERROR;
            }
        }
        foreach ($outcome->statements as $statement) {
            if ($statement['blocking']) {
                return self::LINK_BLOCKING_CHECK;
            }
        }
        if ($outcome->match->conflicts !== []) {
            return self::LINK_CONFLICTS;
        }
        if ($outcome->match->ambiguous !== []) {
            return self::LINK_AMBIGUOUS;
        }
        return $pending === [] ? self::LINK_NOTHING_PENDING : null;
    }
}
