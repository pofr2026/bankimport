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
}
