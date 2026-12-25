<?php

namespace BankImport\Reconcile;

require_once __DIR__ . '/ImmutableProperties.php';
require_once __DIR__ . '/CalendarDate.php';

/**
 * Reguły jednego przeliczenia: okno dat R6, margines pozycji w drodze i okres uzgodnienia
 * (docs/specs/tryb-uzgadniaj.md §7.2, §8). Wartości podaje klej z konfiguracji modułu;
 * stałe DEFAULT_* są tylko wartościami domyślnymi tej konfiguracji.
 *
 * @property-read int    $daysBefore  o ile dni data linii może poprzedzać datę księgowania
 * @property-read int    $daysAfter   o ile dni data linii może być późniejsza
 * @property-read int    $transitDays ile ostatnich dni okresu to jeszcze „w drodze”
 * @property-read string $periodFrom  RRRR-MM-DD
 * @property-read string $periodTo    RRRR-MM-DD; dzień, na który liczony jest mostek sald
 */
final class MatchRules
{
    use ImmutableProperties;

    /** [do potwierdzenia, P11] Człowiek wpisuje płatność do kilku dni przed zaksięgowaniem przez bank. */
    public const DEFAULT_DAYS_BEFORE = 5;
    public const DEFAULT_DAYS_AFTER = 5;
    public const DEFAULT_TRANSIT_DAYS = self::DEFAULT_DAYS_AFTER;

    /**
     * Nazwy stałych Dolibarra modułu, z których klej czyta reguły (2B-7, E17). Brak stałej albo
     * pusty tekst = wartość domyślna; `transitDays` bez własnej wartości równa się `daysAfter` (§8).
     */
    public const SETTING_DAYS_BEFORE  = 'BANKIMPORT_RECONCILE_DAYS_BEFORE';
    public const SETTING_DAYS_AFTER   = 'BANKIMPORT_RECONCILE_DAYS_AFTER';
    public const SETTING_TRANSIT_DAYS = 'BANKIMPORT_RECONCILE_TRANSIT_DAYS';
    public const SETTINGS = [self::SETTING_DAYS_BEFORE, self::SETTING_DAYS_AFTER, self::SETTING_TRANSIT_DAYS];

    /**
     * [do potwierdzenia, D2B] Górna granica każdej z trzech wartości: rok. Szersze okno nie ma
     * sensu przy uzgadnianiu wyciągów, a granica trzyma okno linii w rozsądnym zakresie dat.
     */
    public const MAX_SETTING_DAYS = 366;

    /** Kod wyjątku dla wartości konfiguracji, która nie jest liczbą dni w granicach. */
    public const INVALID_SETTINGS = 'invalid_settings';

    private const SETTING_PATTERN = '/\A\d+\z/';

    private int $daysBefore;
    private int $daysAfter;
    private int $transitDays;
    private string $periodFrom;
    private string $periodTo;

    /** @throws \InvalidArgumentException dla liczby ujemnej, niepoprawnej daty albo okresu o końcu przed początkiem */
    public function __construct(int $daysBefore, int $daysAfter, int $transitDays, string $periodFrom, string $periodTo)
    {
        if ($daysBefore < 0 || $daysAfter < 0 || $transitDays < 0) {
            throw new \InvalidArgumentException('negative_days');
        }
        if (!CalendarDate::isValid($periodFrom) || !CalendarDate::isValid($periodTo) || $periodFrom > $periodTo) {
            throw new \InvalidArgumentException('invalid_period');
        }
        $this->daysBefore = $daysBefore;
        $this->daysAfter = $daysAfter;
        $this->transitDays = $transitDays;
        $this->periodFrom = $periodFrom;
        $this->periodTo = $periodTo;
    }

    /**
     * Reguły z surowych tekstów stałych modułu (nazwa z SETTINGS → wartość). Wartość zła nie jest
     * po cichu zastępowana domyślną: przeliczenie z nieznanymi regułami się nie odbywa.
     *
     * @param array<string, string> $settings
     * @throws \InvalidArgumentException INVALID_SETTINGS dla wartości spoza 0…MAX_SETTING_DAYS;
     *         jak konstruktor dla okresu
     */
    public static function fromSettings(array $settings, string $periodFrom, string $periodTo): self
    {
        $daysBefore = self::setting($settings, self::SETTING_DAYS_BEFORE) ?? self::DEFAULT_DAYS_BEFORE;
        $daysAfter = self::setting($settings, self::SETTING_DAYS_AFTER) ?? self::DEFAULT_DAYS_AFTER;
        $transitDays = self::setting($settings, self::SETTING_TRANSIT_DAYS) ?? $daysAfter;
        return new self($daysBefore, $daysAfter, $transitDays, $periodFrom, $periodTo);
    }

    /**
     * Pierwszy dzień linii Dolibarra potrzebnych przeliczeniu: linia może poprzedzać
     * księgowanie pierwszego dnia okresu o `daysBefore` (R6, §8).
     */
    public function ledgerFrom(): string
    {
        return CalendarDate::shift($this->periodFrom, -$this->daysBefore);
    }

    /**
     * Ostatni dzień linii potrzebnych przeliczeniu: para z księgowaniem ostatniego dnia okresu
     * sięga `daysAfter` dni dalej, a za nią jeszcze `transitDays` dni pozycji w drodze (§8).
     */
    public function ledgerTo(): string
    {
        return CalendarDate::shift($this->periodTo, $this->daysAfter + $this->transitDays);
    }

    /**
     * O ile dni od granicy zakresu wyciągów sięga jej wpływ na wynik (§39.5): para zależy od linii w oknie dat
     * wpisu, linia od wpisów w swoim oknie, a wpis obok może być zajęty przez identyfikator linii ze swojego okna.
     * To najwyżej dwa pełne okna w jedną stronę. Dla złych ustawień przeliczenie jest odmową (INVALID_SETTINGS),
     * więc wystarczą wartości domyślne.
     *
     * @param array<string, string> $settings
     */
    public static function edgeDays(array $settings): int
    {
        try {
            $before = self::setting($settings, self::SETTING_DAYS_BEFORE);
            $after = self::setting($settings, self::SETTING_DAYS_AFTER);
        } catch (\InvalidArgumentException $e) {
            $before = null;
            $after = null;
        }
        return 2 * (($before ?? self::DEFAULT_DAYS_BEFORE) + ($after ?? self::DEFAULT_DAYS_AFTER));
    }

    /** @param array<string, string> $settings */
    private static function setting(array $settings, string $name): ?int
    {
        $value = trim((string) ($settings[$name] ?? ''));
        if ($value === '') {
            return null;
        }
        // Długość cyfr znaczących przed rzutowaniem: (int) bardzo długiej liczby nie przepełnia się po cichu.
        $significant = ltrim($value, '0');
        if (
            preg_match(self::SETTING_PATTERN, $value) !== 1
            || strlen($significant) > strlen((string) self::MAX_SETTING_DAYS)
            || (int) $significant > self::MAX_SETTING_DAYS
        ) {
            throw new \InvalidArgumentException(self::INVALID_SETTINGS);
        }
        return (int) $value;
    }

    /** @return array<string, int|string> */
    public function toArray(): array
    {
        return [
            'daysBefore'  => $this->daysBefore,
            'daysAfter'   => $this->daysAfter,
            'transitDays' => $this->transitDays,
            'periodFrom'  => $this->periodFrom,
            'periodTo'    => $this->periodTo,
        ];
    }
}
