<?php

namespace BankImport\Tests\Unit\Reconcile;

use BankImport\Reconcile\MatchRules;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * 2B-7 (docs/specs/tryb-uzgadniaj.md §7.2, §8, §25.4, §28): okno dat i `transitDays` pochodzą
 * z konfiguracji modułu (stałe Dolibarra), a wartości domyślne z MatchRules. Klej podaje surowe
 * teksty stałych; reguły ich odczytu i okno linii, które klej ma wczytać, są tu.
 */
final class MatchRulesSettingsTest extends TestCase
{
    private const FROM = '2026-01-01';
    private const TO = '2026-01-31';

    public function test_2b7_setting_names_are_module_constants(): void
    {
        $this->assertSame(
            ['BANKIMPORT_RECONCILE_DAYS_BEFORE', 'BANKIMPORT_RECONCILE_DAYS_AFTER', 'BANKIMPORT_RECONCILE_TRANSIT_DAYS'],
            MatchRules::SETTINGS
        );
    }

    public function test_2b7_missing_settings_give_the_named_defaults(): void
    {
        $rules = MatchRules::fromSettings([], self::FROM, self::TO);

        $this->assertSame([
            'daysBefore'  => MatchRules::DEFAULT_DAYS_BEFORE,
            'daysAfter'   => MatchRules::DEFAULT_DAYS_AFTER,
            'transitDays' => MatchRules::DEFAULT_TRANSIT_DAYS,
            'periodFrom'  => self::FROM,
            'periodTo'    => self::TO,
        ], $rules->toArray());
    }

    public function test_2b7_empty_text_is_a_missing_setting(): void
    {
        $settings = array_fill_keys(MatchRules::SETTINGS, '');

        $this->assertEquals(MatchRules::fromSettings([], self::FROM, self::TO), MatchRules::fromSettings($settings, self::FROM, self::TO));
    }

    public function test_2b7_configured_values_are_used(): void
    {
        $rules = MatchRules::fromSettings([
            MatchRules::SETTING_DAYS_BEFORE  => '2',
            MatchRules::SETTING_DAYS_AFTER   => ' 3 ',
            MatchRules::SETTING_TRANSIT_DAYS => '0',
        ], self::FROM, self::TO);

        $this->assertSame([2, 3, 0], [$rules->daysBefore, $rules->daysAfter, $rules->transitDays]);
    }

    /** §8: `transitDays` bez własnej wartości jest równe `daysAfter`, także skonfigurowanemu. */
    public function test_2b7_transit_days_follow_days_after_when_not_configured(): void
    {
        $rules = MatchRules::fromSettings([MatchRules::SETTING_DAYS_AFTER => '3'], self::FROM, self::TO);

        $this->assertSame(3, $rules->transitDays);
    }

    /** @return array<string, array{string}> */
    public static function invalidValues(): array
    {
        return [
            'ujemna'        => ['-1'],
            'tekst'         => ['abc'],
            'ułamek'        => ['1.5'],
            'wykładnik'     => ['1e2'],
            'ponad granicę' => [(string) (MatchRules::MAX_SETTING_DAYS + 1)],
            'bardzo długa'  => ['99999999999999999999999'],
        ];
    }

    /** Zła wartość nie jest po cichu zastępowana domyślną: przeliczenie się nie odbywa. */
    #[DataProvider('invalidValues')]
    public function test_2b7_invalid_value_is_refused(string $value): void
    {
        foreach (MatchRules::SETTINGS as $name) {
            try {
                MatchRules::fromSettings([$name => $value], self::FROM, self::TO);
                $this->fail('accepted ' . $name . ' = ' . $value);
            } catch (\InvalidArgumentException $e) {
                $this->assertSame(MatchRules::INVALID_SETTINGS, $e->getMessage());
            }
        }
    }

    public function test_2b7_the_upper_bound_itself_is_accepted(): void
    {
        $rules = MatchRules::fromSettings([MatchRules::SETTING_DAYS_BEFORE => (string) MatchRules::MAX_SETTING_DAYS], self::FROM, self::TO);

        $this->assertSame(MatchRules::MAX_SETTING_DAYS, $rules->daysBefore);
    }

    public function test_2b7_leading_zeros_are_the_same_number(): void
    {
        $rules = MatchRules::fromSettings([MatchRules::SETTING_DAYS_BEFORE => '0007', MatchRules::SETTING_DAYS_AFTER => '000'], self::FROM, self::TO);

        $this->assertSame([7, 0], [$rules->daysBefore, $rules->daysAfter]);
    }

    /**
     * §8: klej wczytuje linie, które mogą być parą wpisu okresu (od początku − `daysBefore`
     * do końca + `daysAfter`), i dalej o `transitDays` jako pozycje w drodze.
     */
    public function test_2b7_ledger_window_covers_the_date_window_and_transit_days(): void
    {
        $rules = new MatchRules(2, 3, 4, self::FROM, self::TO);

        $this->assertSame(['2025-12-30', '2026-02-07'], [$rules->ledgerFrom(), $rules->ledgerTo()]);
    }

    public function test_2b7_ledger_window_with_defaults(): void
    {
        $rules = MatchRules::fromSettings([], self::FROM, self::TO);

        $this->assertSame(['2025-12-27', '2026-02-10'], [$rules->ledgerFrom(), $rules->ledgerTo()]);
    }
}
