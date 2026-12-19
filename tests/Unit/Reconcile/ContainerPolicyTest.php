<?php

namespace BankImport\Tests\Unit\Reconcile;

use BankImport\Reconcile\ContainerPolicy;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Kontrola listy plików kontenera ZIP z banku, zanim cokolwiek zostanie rozpakowane
 * (docs/specs/odbior-ebics.md §7.2 wiersz 1, EB-10 część J). Limity podaje wywołujący
 * (konfiguracja); polityka nie zna żadnej wartości domyślnej.
 */
class ContainerPolicyTest extends TestCase
{
    private const MAX_ENTRIES = 3;
    private const MAX_NAME_BYTES = 40;
    private const MAX_ENTRY_BYTES = 1000;
    private const MAX_TOTAL_BYTES = 1500;
    private const MAX_RATIO = 20;

    private static function policy(): ContainerPolicy
    {
        return new ContainerPolicy(self::MAX_ENTRIES, self::MAX_NAME_BYTES, self::MAX_ENTRY_BYTES, self::MAX_TOTAL_BYTES, self::MAX_RATIO);
    }

    /** @return array{name: string, size: int, compressedSize: int} */
    private static function entry(string $name, int $size = 400, int $compressedSize = 100): array
    {
        return ['name' => $name, 'size' => $size, 'compressedSize' => $compressedSize];
    }

    /** @return list<string> */
    private static function codes(array $entries): array
    {
        return array_map(static fn(array $problem): string => $problem['code'], self::policy()->check($entries));
    }

    public function test_flat_container_of_xml_files_within_limits_is_accepted(): void
    {
        $this->assertSame([], self::policy()->check([
            self::entry('camt053_20260105.xml'),
            self::entry('CAMT053 2026-01-06 (2).XML'),
        ]));
    }

    public function test_empty_container_is_rejected(): void
    {
        $this->assertSame([ContainerPolicy::EMPTY], self::codes([]));
    }

    /** @return array<string, array{string}> */
    public static function unsafeNames(): array
    {
        return [
            'parent directory'   => ['../camt.xml'],
            'nested parent'      => ['a/../../camt.xml'],
            'subdirectory'       => ['dir/camt.xml'],
            'backslash'          => ['dir\\camt.xml'],
            'absolute'           => ['/etc/camt.xml'],
            'drive letter'       => ['C:camt.xml'],
            'hidden file'        => ['.camt.xml'],
            'dot dot only'       => ['..'],
            'control character' => ["camt\x00.xml"],
            'empty name'         => [''],
            'non-ascii'          => ["wyci\xC4\x85g.xml"],
            'too long'           => [str_repeat('a', self::MAX_NAME_BYTES - 3) . '.xml'],
        ];
    }

    #[DataProvider('unsafeNames')]
    public function test_unsafe_entry_name_is_rejected(string $name): void
    {
        $this->assertContains(ContainerPolicy::UNSAFE_NAME, self::codes([self::entry($name)]));
    }

    public function test_non_xml_entry_is_rejected(): void
    {
        $this->assertSame([ContainerPolicy::NOT_XML], self::codes([self::entry('camt.xml.exe'), self::entry('ok.xml')]));
    }

    public function test_duplicate_name_is_rejected_case_insensitively(): void
    {
        $this->assertSame([ContainerPolicy::DUPLICATE_NAME], self::codes([self::entry('a.xml'), self::entry('A.XML')]));
    }

    public function test_limits_are_enforced_at_their_boundaries(): void
    {
        $atLimit = [self::entry('a.xml', self::MAX_ENTRY_BYTES, 50), self::entry('b.xml', self::MAX_TOTAL_BYTES - self::MAX_ENTRY_BYTES, 25)];
        $this->assertSame([], self::policy()->check($atLimit));
        $this->assertSame([], self::policy()->check(array_map(
            static fn(int $i): array => self::entry('f' . $i . '.xml', 10, 5),
            range(1, self::MAX_ENTRIES)
        )));
        $this->assertSame([], self::policy()->check([self::entry(str_repeat('a', self::MAX_NAME_BYTES - 4) . '.xml')]));

        $this->assertSame([ContainerPolicy::TOO_MANY_ENTRIES], self::codes(array_map(
            static fn(int $i): array => self::entry('f' . $i . '.xml', 10, 5),
            range(1, self::MAX_ENTRIES + 1)
        )));
        $this->assertSame([ContainerPolicy::ENTRY_TOO_LARGE], self::codes([self::entry('a.xml', self::MAX_ENTRY_BYTES + 1, 100)]));
        $this->assertSame([ContainerPolicy::TOTAL_TOO_LARGE], self::codes([
            self::entry('a.xml', 800, 100), self::entry('b.xml', self::MAX_TOTAL_BYTES - 800 + 1, 100),
        ]));
    }

    public function test_suspicious_compression_ratio_is_rejected(): void
    {
        $this->assertSame([], self::policy()->check([self::entry('a.xml', self::MAX_RATIO * 10, 10)]));
        $this->assertSame([ContainerPolicy::COMPRESSION_RATIO], self::codes([self::entry('a.xml', self::MAX_RATIO * 10 + 1, 10)]));
        $this->assertSame([ContainerPolicy::COMPRESSION_RATIO], self::codes([self::entry('a.xml', 50, 0)]));
    }

    public function test_problem_names_the_entry_position_not_its_content(): void
    {
        $problems = self::policy()->check([self::entry('ok.xml'), self::entry('../x.xml')]);

        $this->assertSame([['code' => ContainerPolicy::UNSAFE_NAME, 'entry' => 1]], $problems);
    }

    public function test_malformed_entry_description_is_rejected(): void
    {
        $this->assertSame([ContainerPolicy::MALFORMED_ENTRY], self::codes([['name' => 'a.xml', 'size' => -1, 'compressedSize' => 1]]));
        $this->assertSame([ContainerPolicy::MALFORMED_ENTRY], self::codes([['name' => 'a.xml']]));
        $this->assertSame([ContainerPolicy::MALFORMED_ENTRY], self::codes([['name' => 7, 'size' => 1, 'compressedSize' => 1]]));
        $this->assertSame([ContainerPolicy::MALFORMED_ENTRY], self::codes([['name' => 'a.xml', 'size' => '1', 'compressedSize' => 1]]));
        $this->assertSame([ContainerPolicy::MALFORMED_ENTRY], self::codes(['a.xml']));
        // Ujemny rozmiar zniekształconego wpisu nie może zaniżyć sumy i ukryć przekroczenia.
        $this->assertSame([ContainerPolicy::MALFORMED_ENTRY, ContainerPolicy::TOTAL_TOO_LARGE], self::codes([
            ['name' => 'a.xml', 'size' => -1000, 'compressedSize' => 1],
            self::entry('b.xml', 900, 100), self::entry('c.xml', 700, 100),
        ]));
    }

    public function test_limits_must_be_positive(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new ContainerPolicy(self::MAX_ENTRIES, 0, self::MAX_ENTRY_BYTES, self::MAX_TOTAL_BYTES, self::MAX_RATIO);
    }
}
