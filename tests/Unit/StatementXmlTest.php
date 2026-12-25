<?php

namespace BankImport\Tests\Unit;

use BankImport\Reconcile\CamtParser;
use BankImport\StatementXml;
use BankImport\Tests\Support\CamtFixtureBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** What both readers of a camt file refuse before parsing it (docs/specs/obrona-stron.md §5). */
final class StatementXmlTest extends TestCase
{
    private static function statement(string $additionalInfo = ''): string
    {
        return (new CamtFixtureBuilder())->statement([
            'opening' => '0.00', 'entries' => [['amount' => '10.00', 'cd' => 'CRDT', 'additionalInfo' => $additionalInfo]],
        ])->toXml();
    }

    private static function attributes(int $count, string $value): string
    {
        $text = '';
        for ($i = 0; $i < $count; $i++) {
            $text .= ' a' . $i . '=' . $value;
        }
        return $text;
    }

    public function test_an_ordinary_statement_is_not_refused(): void
    {
        foreach ([self::statement(), self::statement(str_repeat('=', 500)), "\xEF\xBB\xBF" . self::statement()] as $xml) {
            $this->assertNull(StatementXml::refusal($xml));
            $this->assertSame([], CamtParser::parse($xml)->errors);
        }
    }

    public static function crowdedElements(): array
    {
        $many = StatementXml::MAX_ATTRIBUTES + 1;
        return [
            'first element'          => ['<Document' . self::attributes($many, '""') . '/>'],
            'inner element'          => ['<Document><Ntry' . self::attributes($many, "''") . '></Ntry></Document>'],
            'closing sign in values' => ['<Document' . self::attributes($many, '">"') . '/>'],
            'equal sign in values'   => ['<Document' . self::attributes($many, '"="') . '/>'],
        ];
    }

    #[DataProvider('crowdedElements')]
    public function test_an_element_with_too_many_attributes_is_refused_by_both_readers(string $xml): void
    {
        $this->assertSame(StatementXml::TOO_MANY_ATTRIBUTES, StatementXml::refusal($xml));
        $this->assertSame([['code' => StatementXml::TOO_MANY_ATTRIBUTES]], CamtParser::parse($xml)->errors);
    }

    public function test_attributes_are_counted_per_element(): void
    {
        $element = '<Ntry' . self::attributes(StatementXml::MAX_ATTRIBUTES, '""') . '/>';

        $this->assertNull(StatementXml::refusal('<Document>' . $element . $element . '</Document>'));
    }

    public static function encodings(): array
    {
        $declared = static fn(string $name): string => '<?xml version="1.0" encoding="' . $name . '"?><Document/>';
        return [
            'UTF-8'            => [$declared('utf-8'), null],
            'Latin 1'          => [str_replace('"', "'", $declared('ISO-8859-1')), null],
            'Windows'          => [$declared('windows-1252'), null],
            'none declared'    => ['<?xml version="1.0"?><Document a="encoding=\'UTF-7\'"/>', null],
            'UTF-7'            => [$declared('UTF-7'), StatementXml::UNSUPPORTED_ENCODING],
            'shifting'         => [$declared('ISO-2022-JP'), StatementXml::UNSUPPORTED_ENCODING],
            'spaces around ='  => ["\xEF\xBB\xBF<?xml version='1.0'\nencoding = 'UTF-7' ?><Document/>", StatementXml::UNSUPPORTED_ENCODING],
            'UTF-16'           => ["\xFF\xFE" . mb_convert_encoding($declared('UTF-16'), 'UTF-16LE', 'UTF-8'), StatementXml::UNSUPPORTED_ENCODING],
            'UTF-16, no mark'  => [mb_convert_encoding('<Document/>', 'UTF-16BE', 'UTF-8'), StatementXml::UNSUPPORTED_ENCODING],
            'EBCDIC'           => ["\x4C\x6F\xA7\x94\x93", StatementXml::UNSUPPORTED_ENCODING],
        ];
    }

    /** Another encoding could hide from the two checks what the parser then reads. */
    #[DataProvider('encodings')]
    public function test_only_encodings_that_write_markup_as_ascii_are_read(string $xml, ?string $refusal): void
    {
        $this->assertSame($refusal, StatementXml::refusal($xml));
    }

    public function test_a_document_type_is_refused_in_any_spelling_of_the_word(): void
    {
        $this->assertSame(StatementXml::DOCTYPE_FORBIDDEN, StatementXml::refusal('<?xml version="1.0"?><!DOCTYPE d><Document/>'));
        $this->assertSame(StatementXml::DOCTYPE_FORBIDDEN, StatementXml::refusal('<!doctype d><Document/>'));
    }
}
