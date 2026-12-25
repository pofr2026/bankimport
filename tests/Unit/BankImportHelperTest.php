<?php

namespace BankImport\Tests\Unit;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../core/modules/BankImportHelper.php';

/**
 * The version the module shows (docs/specs/obrona-stron.md §4): the one written into the release package,
 * otherwise the descriptor's own.
 */
final class BankImportHelperTest extends TestCase
{
    private const DEFAULT = '0.0.13';

    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/bi-version-' . bin2hex(random_bytes(6));
        mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->directory . '/*') ?: []);
        rmdir($this->directory);
    }

    public function test_without_a_release_file_the_default_is_used(): void
    {
        $this->assertSame(self::DEFAULT, \BankImportHelper::releasedVersion($this->directory, self::DEFAULT));
    }

    public function test_the_version_of_the_release_file_is_used(): void
    {
        file_put_contents($this->directory . '/module_descriptor.json', '{"version": "0.0.99"}');
        $this->assertSame('0.0.99', \BankImportHelper::releasedVersion($this->directory, self::DEFAULT));
    }

    /** A broken file must not take the Modules page down with it. */
    public function test_a_release_file_without_a_version_is_ignored(): void
    {
        foreach (['', '{"version": ', '"text"', '{"name": "BankImport"}', '{"version": ["0.0.99"]}', '{"version": ""}'] as $content) {
            file_put_contents($this->directory . '/module_descriptor.json', $content);
            $this->assertSame(self::DEFAULT, \BankImportHelper::releasedVersion($this->directory, self::DEFAULT), $content);
        }
    }

    /** The web server's environment says nothing about the module. */
    public function test_an_environment_variable_does_not_change_the_version(): void
    {
        putenv('VERSION=0.0.77');
        try {
            $this->assertSame(self::DEFAULT, \BankImportHelper::releasedVersion($this->directory, self::DEFAULT));
        } finally {
            putenv('VERSION');
        }
    }
}
