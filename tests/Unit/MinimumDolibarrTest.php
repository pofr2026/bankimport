<?php

namespace BankImport\Tests\Unit;

use BankImport\Tests\Support\PhpSource;
use BankImport\Tests\Support\ReleaseDescriptor;
use PHPUnit\Framework\TestCase;

/**
 * The minimum Dolibarr version (docs/specs/tryb-uzgadniaj.md §37, §38): the module descriptor is the source,
 * because Dolibarr enforces it on activation; every other place that names a minimum repeats it.
 * The versions named as tested are that minimum and the one the harness runs.
 */
final class MinimumDolibarrTest extends TestCase
{
    private const ROOT = __DIR__ . '/../../';

    /** Files that must name the minimum; other guides and languages are checked when they do. */
    private const MUST_NAME = ['README.md', 'INSTALL.md', 'SETUP_GUIDE.md', 'langs/de_DE/bankimport.lang', 'langs/en_US/bankimport.lang'];

    /** Past versions are history, not a statement about this one. */
    private const HISTORY = 'ChangeLog.md';

    /**
     * How the guides write a minimum: a word or sign before the version ("Dolibarr-Version (mindestens
     * 1.2)", "ab Dolibarr 1.2", "Dolibarr >= 1.2") or after it ("**Dolibarr**: 1.2 oder höher", "1.2+").
     * A version without one ("getestet auf 1.2.3") is no minimum.
     */
    private const STATEMENT = '/(?|(?:ab|from)\s+Dolibarr\s+(\d+(?:\.\d+)*)'
        . '|Dolibarr(?:-Version)?[*:\s(]*(?:mindestens\s+|at least\s+|ab\s+|>=\s*|≥\s*)(\d+(?:\.\d+)*)'
        . '|Dolibarr(?:-Version)?[*:\s(]*(\d+(?:\.\d+)*)(?=\+|\s+(?:oder|or)\s+(?:höher|neuer|higher|newer|later)))/u';

    public function test_every_stated_minimum_is_the_one_the_descriptor_declares(): void
    {
        $minimum = self::declaredMinimum();
        $files = array_unique(array_merge(self::MUST_NAME, array_map(
            static fn (string $path): string => substr($path, strlen(self::ROOT)),
            array_merge((array) glob(self::ROOT . '*.md'), (array) glob(self::ROOT . 'langs/*/bankimport.lang'))
        )));
        foreach (array_diff($files, [self::HISTORY]) as $file) {
            preg_match_all(self::STATEMENT, (string) file_get_contents(self::ROOT . $file), $found);
            if (in_array($file, self::MUST_NAME, true)) {
                $this->assertNotSame([], $found[1], $file . ' names no minimum Dolibarr version');
            }
            foreach ($found[1] as $stated) {
                $this->assertSame($minimum, $stated, $file);
            }
        }
    }

    public function test_the_pattern_tells_a_minimum_from_a_tested_version(): void
    {
        $minimums = ['Dolibarr 1.2 oder höher', '**Dolibarr**: 1.2 or higher', 'Dolibarr-Version (mindestens 1.2)', 'ab Dolibarr 1.2', 'Dolibarr >= 1.2', 'Dolibarr 1.2+', 'Dolibarr 1.2 oder neuer'];
        foreach ($minimums as $text) {
            $this->assertSame(1, preg_match(self::STATEMENT, $text, $m), $text);
            $this->assertSame('1.2', $m[1], $text);
        }
        foreach (['(geprüft mit Dolibarr 1.2.3)', 'getestet auf Dolibarr 1.2.3 und 2.0.4'] as $text) {
            $this->assertSame(0, preg_match(self::STATEMENT, $text), $text);
        }
    }

    public function test_the_release_descriptor_states_the_same_minimum(): void
    {
        $release = ReleaseDescriptor::read();
        $this->assertSame(self::declaredMinimum(), $release['dolibarr_min']);
    }

    /** The newest version is the harness image; "tested on" and the CI job name the minimum and that newest version. */
    public function test_tested_versions_are_the_minimum_and_the_one_the_harness_runs(): void
    {
        $this->assertSame(1, preg_match('/dolibarr\/dolibarr:(\d+(?:\.\d+)+)\}/', (string) file_get_contents(self::ROOT . 'tests/harness/harness.env'), $image));
        $release = ReleaseDescriptor::read();
        $this->assertSame($image[1], $release['dolibarr_max']);
        foreach (['README.md', 'INSTALL.md'] as $file) {
            $this->assertSame(1, preg_match('/getestet auf ([^)]+)\)/', (string) file_get_contents(self::ROOT . $file), $tested), $file);
            $this->assertSame(self::declaredMinimum() . ' und ' . $image[1], $tested[1], $file);
        }
        $this->assertSame(1, preg_match('/^\s+dolibarr: \[(.+)\]/m', (string) file_get_contents(self::ROOT . '.github/workflows/ci.yml'), $matrix), 'Dolibarr versions of the CI job');
        $this->assertSame("'" . self::declaredMinimum() . "', '" . $image[1] . "'", $matrix[1], 'CI runs the versions named as tested');
    }

    /** need_dolibarr_version of the descriptor, written as in the guides ("1.2.3"). */
    private static function declaredMinimum(): string
    {
        $code = PhpSource::withoutComments((string) file_get_contents(self::ROOT . 'core/modules/modBankImport.class.php'));
        self::assertSame(1, preg_match('/\$this->need_dolibarr_version\s*=\s*array\((\d+(?:,\s*\d+)+)\);/', $code, $m), 'the descriptor declares need_dolibarr_version');
        return (string) preg_replace('/,\s*/', '.', $m[1]);
    }
}
