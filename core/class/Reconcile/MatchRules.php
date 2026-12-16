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
