<?php

namespace BankImport\Tests\Unit;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../core/modules/BankImportHelper.php';

/**
 * The release package (docs/specs/obrona-stron.md §4): build/package.sh, which release.yml zips. It names
 * what an installation needs, so a new working file stays out by itself.
 */
final class ReleasePackageTest extends TestCase
{
    private const ROOT = __DIR__ . '/../../';
    private const VERSION = '9.8.7';

    private const CONTENT = [
        'ChangeLog.md', 'INSTALL.md', 'License.txt', 'PERMISSIONS.md', 'README.md', 'SETUP_GUIDE.md',
        'admin', 'core', 'img', 'import.php', 'langs', 'module_descriptor.json', 'reconcile.php', 'sql',
    ];

    private string $target;

    protected function setUp(): void
    {
        $this->target = sys_get_temp_dir() . '/bi-package-' . bin2hex(random_bytes(6));
        [$status, $output] = $this->package();
        $this->assertSame(0, $status, $output);
    }

    /** @return array{0: int, 1: string} exit code and output of build/package.sh */
    private function package(): array
    {
        exec('bash ' . escapeshellarg(self::ROOT . 'build/package.sh') . ' ' . self::VERSION . ' ' . escapeshellarg($this->target) . ' 2>&1', $output, $status);
        return [$status, implode("\n", $output)];
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->target) . '*');
    }

    public function test_it_holds_exactly_what_an_installation_needs(): void
    {
        $this->assertSame(self::CONTENT, array_values(array_diff((array) scandir($this->target . '/bankimport'), ['.', '..'])));
    }

    /** A working file left inside a packaged directory is not part of the release. */
    public function test_a_file_git_does_not_know_stays_out(): void
    {
        $stray = self::ROOT . 'core/class/' . basename($this->target) . '.orig';
        $this->assertNotFalse(file_put_contents($stray, ''));
        try {
            $this->target .= '-stray';
            $this->assertSame(0, $this->package()[0]);
            $this->assertFileDoesNotExist($this->target . '/bankimport/core/class/' . basename($stray));
        } finally {
            unlink($stray);
        }
    }

    public function test_it_does_not_mix_with_an_older_package(): void
    {
        $this->assertNotSame(0, $this->package()[0]);
    }

    /** Every file a packaged file loads by its own path is packaged too. */
    public function test_every_file_it_loads_is_inside(): void
    {
        $loaded = 0;
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->target, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }
            preg_match_all('/(?:require|include)(?:_once)?\s*\(?\s*__DIR__\s*\.\s*\'([^\']+)\'/', (string) file_get_contents($file->getPathname()), $found);
            foreach ($found[1] as $path) {
                $loaded++;
                $this->assertFileExists($file->getPath() . $path, $file->getFilename());
            }
        }
        $this->assertGreaterThan(0, $loaded);
    }

    public function test_the_module_reads_its_version_from_the_package(): void
    {
        $this->assertSame(self::VERSION, \BankImportHelper::releasedVersion($this->target . '/bankimport', '0.0.1'));
    }

    public function test_release_workflow_zips_this_package(): void
    {
        $workflow = (string) file_get_contents(self::ROOT . '.github/workflows/release.yml');
        $this->assertStringContainsString('build/package.sh "$VERSION" dist', $workflow);
    }
}
