<?php

namespace BankImport\Tests\Unit\Reconcile;

use BankImport\Reconcile\AccountModePolicy;
use PHPUnit\Framework\TestCase;

/**
 * UZG-01: zapis tylko dla `import`, uzgadnianie tylko dla `reconcile`,
 * wartość nieznana i pusta jak `unset` (docs/specs/tryb-uzgadniaj.md §4.1, §12.6).
 */
class AccountModePolicyTest extends TestCase
{
    public function test_uzg01_write_is_allowed_only_in_import_mode(): void
    {
        $this->assertTrue(AccountModePolicy::allowsWrite(AccountModePolicy::MODE_IMPORT));
        $this->assertFalse(AccountModePolicy::allowsWrite(AccountModePolicy::MODE_RECONCILE));
        $this->assertFalse(AccountModePolicy::allowsWrite(AccountModePolicy::MODE_UNSET));
    }

    public function test_uzg01_reconcile_is_allowed_only_in_reconcile_mode(): void
    {
        $this->assertTrue(AccountModePolicy::allowsReconcile(AccountModePolicy::MODE_RECONCILE));
        $this->assertFalse(AccountModePolicy::allowsReconcile(AccountModePolicy::MODE_IMPORT));
        $this->assertFalse(AccountModePolicy::allowsReconcile(AccountModePolicy::MODE_UNSET));
    }

    public function test_uzg01_unknown_and_empty_values_behave_like_unset(): void
    {
        foreach (['', 'IMPORT', ' import', 'reconcile ', 'write', '1'] as $mode) {
            $this->assertFalse(AccountModePolicy::isKnown($mode), $mode);
            $this->assertFalse(AccountModePolicy::allowsWrite($mode), $mode);
            $this->assertFalse(AccountModePolicy::allowsReconcile($mode), $mode);
            $this->assertSame(AccountModePolicy::MODE_UNSET, AccountModePolicy::normalize($mode), $mode);
        }
    }

    public function test_known_modes_are_exactly_the_three_constants(): void
    {
        $this->assertSame(['unset', 'import', 'reconcile'], [
            AccountModePolicy::MODE_UNSET, AccountModePolicy::MODE_IMPORT, AccountModePolicy::MODE_RECONCILE,
        ]);
        foreach (['unset', 'import', 'reconcile'] as $mode) {
            $this->assertTrue(AccountModePolicy::isKnown($mode));
            $this->assertSame($mode, AccountModePolicy::normalize($mode));
        }
    }

    /**
     * UZG-04, P2 (§4.1, §16a; K1 §2.2): reguły zmiany trybu. `unset → cokolwiek` i `import → reconcile`
     * zawsze, `reconcile` tylko dla rachunku, który Dolibarr pozwala uzgadniać, `reconcile → import`
     * nigdy, także przez `unset`: rachunek, który był kiedyś w trybie `reconcile`, nie wraca do importu.
     */
    public function test_uzg04_change_rules(): void
    {
        $u = AccountModePolicy::MODE_UNSET;
        $i = AccountModePolicy::MODE_IMPORT;
        $r = AccountModePolicy::MODE_RECONCILE;
        $cases = [
            // from, to, canBeConciliated, everReconcile => refusal
            [$u, $i, true, false, null],
            [$u, $r, true, false, null],
            [$i, $r, true, false, null],
            [$i, $u, true, false, null],
            [$r, $u, true, true, null],
            [$u, $i, false, false, null],
            [$u, $r, false, false, AccountModePolicy::REFUSE_NOT_CONCILIABLE],
            [$i, $r, false, false, AccountModePolicy::REFUSE_NOT_CONCILIABLE],
            [$r, $i, true, true, AccountModePolicy::REFUSE_RECONCILE_TO_IMPORT],
            [$r, $i, true, false, AccountModePolicy::REFUSE_RECONCILE_TO_IMPORT],
            [$u, $i, true, true, AccountModePolicy::REFUSE_RECONCILE_TO_IMPORT],
            [$u, 'IMPORT', true, false, AccountModePolicy::REFUSE_UNKNOWN_MODE],
            [$u, '', true, false, AccountModePolicy::REFUSE_UNKNOWN_MODE],
        ];
        foreach ($cases as [$from, $to, $conciliable, $ever, $expected]) {
            $this->assertSame(
                $expected,
                AccountModePolicy::changeRefusal($from, $to, $conciliable, $ever),
                "$from -> $to, conciliable=" . var_export($conciliable, true) . ', ever=' . var_export($ever, true)
            );
        }
    }

    public function test_an_unknown_stored_mode_changes_like_unset(): void
    {
        $this->assertNull(AccountModePolicy::changeRefusal('garbage', AccountModePolicy::MODE_IMPORT, true, false));
    }

    public function test_refusal_codes_are_distinct_and_named(): void
    {
        $codes = [
            AccountModePolicy::REFUSE_UNKNOWN_MODE,
            AccountModePolicy::REFUSE_NOT_CONCILIABLE,
            AccountModePolicy::REFUSE_RECONCILE_TO_IMPORT,
        ];
        $this->assertSame($codes, array_values(array_unique($codes)));
        foreach ($codes as $code) {
            $this->assertMatchesRegularExpression('/^[a-z_]+$/', $code);
        }
    }

    /** Lista trybów dla ekranu i fikstur: dokładnie stałe MODE_*, w stałej kolejności. */
    public function test_modes_lists_the_three_constants(): void
    {
        $this->assertSame(['unset', 'import', 'reconcile'], AccountModePolicy::modes());
    }
}
