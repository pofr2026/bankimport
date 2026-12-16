<?php

namespace BankImport\Tests\Unit\Reconcile;

use BankImport\Reconcile\ReconciliationBridge;
use PHPUnit\Framework\TestCase;

/**
 * Mostek sald (docs/specs/tryb-uzgadniaj.md §8): CLBD + linie tylko w Dolibarrze
 * − wpisy tylko w banku = saldo Dolibarra. Kwoty w jednostkach minimalnych.
 */
class ReconciliationBridgeTest extends TestCase
{
    public function test_uzg53_spec_example_closes_with_zero_difference(): void
    {
        // CLBD 1 000,00; przelew −200,00 w drodze (tylko Dolibarr); opłata −5,00 tylko w banku.
        $bridge = ReconciliationBridge::compute(100000, 80500, -20000, -500);

        $this->assertSame(80500, $bridge['expectedLedgerMinor']);
        $this->assertSame(0, $bridge['differenceMinor']);
    }

    public function test_uzg53_difference_is_ledger_balance_minus_expected(): void
    {
        // Ta sama sytuacja bez linii −200,00 na wejściu: saldo Dolibarra nadal 805,00.
        $bridge = ReconciliationBridge::compute(100000, 80500, 0, -500);

        $this->assertSame(100500, $bridge['expectedLedgerMinor']);
        $this->assertSame(-20000, $bridge['differenceMinor']);
    }

    public function test_result_echoes_its_inputs_for_display(): void
    {
        $this->assertSame(
            [
                'closingBalanceMinor' => 1,
                'ledgerOnlyMinor'     => 20,
                'bankOnlyMinor'       => 300,
                'expectedLedgerMinor' => -279,
                'ledgerBalanceMinor'  => 4000,
                'differenceMinor'     => 4279,
            ],
            ReconciliationBridge::compute(1, 4000, 20, 300)
        );
    }
}
