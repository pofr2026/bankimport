<?php

namespace BankImport\Tests\Unit;

use BankImport\ReconcileScreen;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../core/class/ReconcileScreen.php';

/**
 * Opis pozycji banku na ekranie wyniku (docs/specs/tryb-uzgadniaj.md §31, G2E-1): nazwa i tekst
 * kontrahenta złączone separatorem, bez pustych części i bez psucia znaków wielobajtowych UTF-8.
 */
final class ReconcileScreenTest extends TestCase
{
    /** @return array<string, array{string, string, string}> */
    public static function descriptions(): array
    {
        return [
            'both'                         => ['Fikcja AG', 'Rechnung 1', 'Fikcja AG · Rechnung 1'],
            'name only'                    => ['Fikcja AG', '', 'Fikcja AG'],
            'text only'                    => ['', 'Rechnung 1', 'Rechnung 1'],
            'neither'                      => ['', '', ''],
            'text starting with « (0xC2)'  => ['', '«Miete» Mai', '«Miete» Mai'],
            'text ending with з (0xB7)'    => ['', 'Оплата за', 'Оплата за'],
            'name ending with ÷ (0xB7)'    => ['Fikcja ÷', 'Text', 'Fikcja ÷ · Text'],
        ];
    }

    #[DataProvider('descriptions')]
    public function test_g2e1_description_joins_name_and_text_without_breaking_utf8(string $name, string $text, string $expected): void
    {
        $described = ReconcileScreen::describe($name, $text);
        $this->assertSame($expected, $described);
        $this->assertTrue(mb_check_encoding($described, 'UTF-8'));
    }
}
