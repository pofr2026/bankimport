<?php

namespace BankImport\Tests\Unit\Reconcile;

use BankImport\Reconcile\CommonValue;
use PHPUnit\Framework\TestCase;

/** Wartość wspólna wartości z pliku (docs/specs/tryb-uzgadniaj.md §35 DH2-b, §36 DH2b-b). */
final class CommonValueTest extends TestCase
{
    public function test_of_skips_missing_values_and_needs_exactly_one_distinct(): void
    {
        $this->assertNull(CommonValue::of([]));
        $this->assertNull(CommonValue::of([null, null]));
        $this->assertSame('A', CommonValue::of(['A']));
        $this->assertSame('A', CommonValue::of([null, 'A', 'A']));
        $this->assertNull(CommonValue::of(['A', 'B']));
        $this->assertNull(CommonValue::of(['A', null, 'B']));
    }

    public function test_of_all_needs_the_value_in_every_item(): void
    {
        $this->assertNull(CommonValue::ofAll([]));
        $this->assertSame('A', CommonValue::ofAll(['A', 'A']));
        $this->assertNull(CommonValue::ofAll(['A', 'A', null]));
        $this->assertNull(CommonValue::ofAll(['A', 'B']));
        // Referencja i jej typ jako para: ta sama referencja z innym typem nie jest wspólna.
        $this->assertNull(CommonValue::ofAll([['RF18', 'SCOR'], ['RF18', 'QRR']]));
        $this->assertSame(['RF18', 'SCOR'], CommonValue::ofAll([['RF18', 'SCOR'], ['RF18', 'SCOR']]));
    }

    public function test_the_key_compares_and_the_first_value_is_returned(): void
    {
        $first = (object) ['n' => 1];
        $second = (object) ['n' => 1];
        $this->assertSame($first, CommonValue::of([$first, null, $second], static fn(object $o): int => $o->n));
        $this->assertNull(CommonValue::of([$first, (object) ['n' => 2]], static fn(object $o): int => $o->n));
    }
}
