<?php

namespace BankImport\Tests\Unit;

use BankImport\DurableFile;
use BankImport\Tests\Support\FsyncProbe;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../Support/FsyncProbe.php';

/**
 * Zapis pliku archiwum odporny na awarię zasilania (docs/specs/tryb-uzgadniaj.md §39.3).
 */
final class DurableFileTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/bi-durable-' . bin2hex(random_bytes(6));
        mkdir($this->directory);
        FsyncProbe::$synced = [];
    }

    protected function tearDown(): void
    {
        FsyncProbe::reset();
        array_map('unlink', glob($this->directory . '/*') ?: []);
        rmdir($this->directory);
    }

    public function test_the_content_reaches_the_disk_before_the_name_and_the_name_after_it(): void
    {
        $path = $this->directory . '/abc';

        $this->assertTrue(DurableFile::write($path, 'Fikcja'));

        $this->assertSame('Fikcja', file_get_contents($path));
        $this->assertCount(2, FsyncProbe::$synced);
        $this->assertStringStartsWith($path . DurableFile::TEMPORARY_SUFFIX, FsyncProbe::$synced[0][0], 'plik jeszcze pod nazwą tymczasową');
        $this->assertSame(strlen('Fikcja'), FsyncProbe::$synced[0][1], 'cała treść przed utrwaleniem');
        $this->assertSame($this->directory, FsyncProbe::$synced[1][0]);
        $this->assertSame([$path], glob($this->directory . '/*'), 'nic tymczasowego nie zostaje');
    }

    public function test_content_that_did_not_reach_the_disk_never_gets_the_name(): void
    {
        FsyncProbe::$failing = FsyncProbe::FILE;

        $this->assertFalse(DurableFile::write($this->directory . '/abc', 'Fikcja'));

        $this->assertSame([], glob($this->directory . '/*'));
    }

    /** Część systemów plików nie utrwala katalogu: treść jest już na dysku, więc zapis się liczy. */
    public function test_a_directory_that_cannot_be_synced_does_not_refuse_the_file(): void
    {
        FsyncProbe::$failing = FsyncProbe::DIRECTORY;

        $this->assertTrue(DurableFile::write($this->directory . '/abc', 'Fikcja'));

        $this->assertSame('Fikcja', file_get_contents($this->directory . '/abc'));
    }

    /** Zapis przerwany po nadaniu nazwy: ponowne wczytanie tego samego pliku utrwala go przed zapisem wiersza. */
    public function test_an_existing_file_is_brought_to_the_disk_with_its_name(): void
    {
        $path = $this->directory . '/abc';
        file_put_contents($path, 'Fikcja');

        $this->assertTrue(DurableFile::syncExisting($path));
        $this->assertSame([$path, $this->directory], array_column(FsyncProbe::$synced, 0));
        FsyncProbe::$failing = FsyncProbe::FILE;
        $this->assertFalse(DurableFile::syncExisting($path));
        $this->assertFalse(DurableFile::syncExisting($this->directory . '/missing'));
        $this->assertSame('Fikcja', file_get_contents($path));
    }

    public function test_a_directory_that_cannot_be_written_is_reported(): void
    {
        $this->assertFalse(DurableFile::write($this->directory . '/missing/abc', 'Fikcja'));
    }
}
