<?php

namespace BankImport\Tests\Unit;

use BankImport\FileScope;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Zwarty zakres plików w adresie i formularzach (docs/specs/tryb-uzgadniaj.md §39.4, WY-4, WY-5).
 * $files: pliki rachunku od najnowszego, jak daje je EvidenceRegistry::loaded(); numery z lukami, bo dowody
 * innych rachunków mają numery pomiędzy.
 */
final class FileScopeTest extends TestCase
{
    private const FILES = [90, 41, 40, 30, 12, 7];
    /** Zakres domyślny ekranu: najnowsze pliki. */
    private const RECENT = [90, 41, 40];

    /** @return array<string, array{list<int>, string}> */
    public static function scopes(): array
    {
        return [
            'jeden plik'                => [[41], '41'],
            'sąsiednie pliki rachunku'  => [[41, 40, 30], '30-41'],
            'zakresy i pojedyncze'      => [[90, 40, 30, 7], '7.30-40.90'],
            'wszystkie'                 => [self::FILES, '7-90'],
            'żaden'                     => [[], FileScope::NONE],
        ];
    }

    /** @param list<int> $ids */
    #[DataProvider('scopes')]
    public function test_wy4_a_scope_is_written_as_ranges_and_read_back(array $ids, string $text): void
    {
        $this->assertSame($text, FileScope::encode($ids, self::FILES));
        $this->assertSame($text, FileScope::encode(array_reverse($ids), self::FILES), 'kolejność wejścia bez znaczenia');
        $this->assertSame($ids, FileScope::decode($text, self::FILES), 'w kolejności listy plików');
    }

    public function test_wy4_years_of_files_stay_short(): void
    {
        $files = range(5000, 1);
        $this->assertSame('1201-1565', FileScope::encode(range(1565, 1201), $files));
    }

    /** @return array<string, array{string}> */
    public static function foreign(): array
    {
        return [
            'plik innego rachunku' => ['8'], 'koniec zakresu spoza rachunku' => ['7-89'], 'odwrócony zakres' => ['41-7'],
            'nie liczby' => ['7,12'], 'puste' => [''], 'niepełny zakres' => ['7-'], 'reszta po zakresie' => ["7\n"],
            'liczba ponad zakres int' => ['99999999999999999999'], 'zero w zakresie' => ['0-7'],
        ];
    }

    #[DataProvider('foreign')]
    public function test_wy4_anything_but_files_of_the_account_is_refused(string $text): void
    {
        $this->assertNull(FileScope::decode($text, self::FILES));
    }

    /** @return array<string, array{list<int>|null, array{files?: string, shown?: string, ticked?: list<int>, submitted?: bool}}> */
    public static function requests(): array
    {
        return [
            'bez wyboru: zakres domyślny (D2E-c)'           => [self::RECENT, []],
            'jawnie wszystkie'                              => [self::FILES, ['files' => FileScope::ALL]],
            'strona listy przy jawnie wszystkich'           => [[90, 41, 40, 7], ['files' => FileScope::ALL, 'shown' => '7-30', 'ticked' => [7], 'submitted' => true]],
            'zwarty zakres'                                 => [[40, 30], ['files' => '30-40']],
            'dawny odsyłacz evidence[]'                     => [[41, 7], ['ticked' => [7, 41]]],
            'dawny formularz bez zaznaczenia: żaden'        => [[], ['submitted' => true]],
            'strona listy: reszta zakresu zostaje'          => [[90, 41, 12], ['files' => '7-12.41', 'shown' => '7.90', 'ticked' => [90], 'submitted' => true]],
            'strona listy przy zakresie domyślnym'          => [[90, 41, 7], ['shown' => '7-40', 'ticked' => [7], 'submitted' => true]],
            'strona listy bez zaznaczenia, nic poza nią'    => [[], ['files' => '40-90', 'shown' => '40-90', 'submitted' => true]],
            'plik innego rachunku w evidence[]'             => [null, ['ticked' => [7, 8]]],
            'plik innego rachunku w zakresie'               => [null, ['files' => '8']],
            'nieczytelna strona listy'                      => [null, ['files' => '7', 'shown' => 'x', 'submitted' => true]],
        ];
    }

    /** @param list<int>|null $expected */
    #[DataProvider('requests')]
    public function test_wy4_the_scope_of_a_request(?array $expected, array $request): void
    {
        $request += ['files' => '', 'shown' => '', 'ticked' => [], 'submitted' => false];
        $this->assertSame($expected, FileScope::requested(self::FILES, self::RECENT, $request['files'], $request['shown'], $request['ticked'], $request['submitted']));
    }
}
