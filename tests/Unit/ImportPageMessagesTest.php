<?php

namespace BankImport\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Dolibarr prints event messages as HTML. The import page hands over either a language text filled with
 * numbers, or a text that $showTexts escapes (docs/specs/obrona-stron.md §5).
 */
final class ImportPageMessagesTest extends TestCase
{
    private const LANGUAGE_TEXT = '/\GsetEventMessages\(\$langs->trans\("\w+"(?:, (?:count\(\$\w+\[\'\w+\'\]\)|\$\w+Count|\$result\[\'(?:success|skipped)\'\]))?\), null, \'\w+\'\);/';
    private const ESCAPED_TEXT = '/\GsetEventMessages\(dol_escape_htmltag\(\$text\), null, \$style\);/';

    public function test_every_message_is_a_language_text_with_numbers_or_escaped(): void
    {
        $page = file_get_contents(__DIR__ . '/../../import.php');
        preg_match_all('/setEventMessages?\(/', $page, $calls, PREG_OFFSET_CAPTURE);
        $this->assertNotEmpty($calls[0]);

        $escaped = 0;
        foreach ($calls[0] as [, $offset]) {
            $isEscaped = preg_match(self::ESCAPED_TEXT, $page, $match, 0, $offset) === 1;
            $escaped += (int) $isEscaped;
            $this->assertTrue(
                $isEscaped || preg_match(self::LANGUAGE_TEXT, $page, $match, 0, $offset) === 1,
                'line ' . (substr_count($page, "\n", 0, $offset) + 1)
            );
        }
        $this->assertSame(1, $escaped, 'one place escapes');
    }
}
