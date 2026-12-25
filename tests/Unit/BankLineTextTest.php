<?php

namespace BankImport\Tests\Unit;

use BankImport\BankLineText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Reference and statement number of a new bank line (docs/specs/obrona-stron.md §6). */
final class BankLineTextTest extends TestCase
{
    public function test_every_character_but_three_stays(): void
    {
        $removed = ['<', '>', '"'];
        for ($byte = 0; $byte < 256; $byte++) {
            $value = ' A' . chr($byte) . chr($byte) . '1 ';
            $this->assertSame(in_array(chr($byte), $removed, true) ? ' A1 ' : $value, BankLineText::reference($value), 'byte ' . $byte);
        }
    }

    public static function values(): array
    {
        return [
            'longer than one field'  => ['MUSTER & SOHN  12345 \\12 ../7', 'MUSTER & SOHN  12345 \\12 ../7'],
            'entity is text already' => ['&lt;b&gt; &#34;', '&lt;b&gt; &#34;'],
            'only in brackets'       => ['<12345>', '12345'],
            'nothing left'           => ['<">', ''],
        ];
    }

    #[DataProvider('values')]
    public function test_the_stored_value_and_its_repetition(string $value, string $stored): void
    {
        $this->assertSame($stored, BankLineText::reference($value));
        $this->assertSame($stored, BankLineText::reference($stored));
    }

    public function test_a_name_keeps_everything_but_angle_brackets(): void
    {
        $this->assertSame('"Muster" & Söhne  bGmbH/b', BankLineText::name('"Muster" & Söhne  <b>GmbH</b>'));
    }

    public function test_a_title_keeps_its_quotes_unless_it_is_all_in_brackets(): void
    {
        $this->assertSame('Rechnung "A" (Teil "2")', BankLineText::title('Rechnung "A" (Teil "2")<>'));
        $this->assertSame(' (A B) ', BankLineText::title(' (A" B) '));
        $this->assertSame('(A B)', BankLineText::title('<(A" B)>'));
    }
}
