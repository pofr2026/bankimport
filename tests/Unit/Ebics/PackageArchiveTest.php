<?php

namespace BankImport\Tests\Unit\Ebics;

use BankImport\Ebics\DurableFile;
use BankImport\Ebics\PackageArchive;
use BankImport\Ebics\Spool;
use BankImport\Tests\Support\Ebics\ReceiverWorkspace;
use PHPUnit\Framework\TestCase;

/** Archiwum i przekazanie (docs/specs/odbior-ebics.md §6, §8.1): niezmienność i uprawnienia plików. */
class PackageArchiveTest extends TestCase
{
    private ReceiverWorkspace $ws;

    protected function setUp(): void
    {
        $this->ws = new ReceiverWorkspace();
    }

    protected function tearDown(): void
    {
        $this->ws->remove();
    }

    public function test_file_under_the_hash_name_with_other_content_is_never_overwritten(): void
    {
        $bytes = 'fikcyjna paczka';
        $path = $this->ws->archive . '/' . PackageArchive::fileName(hash('sha256', $bytes));
        file_put_contents($path, 'uszkodzona treść');

        try {
            (new PackageArchive($this->ws->archive))->store($bytes);
            $this->fail('expected archive_content_mismatch');
        } catch (\RuntimeException $error) {
            $this->assertSame('archive_content_mismatch', $error->getMessage());
        }
        $this->assertSame('uszkodzona treść', file_get_contents($path));
    }

    public function test_archive_is_private_and_incoming_copy_has_the_configured_mode(): void
    {
        $stored = (new PackageArchive($this->ws->archive))->store('fikcyjna paczka');
        (new Spool($this->ws->incoming, $this->ws->requests, ReceiverWorkspace::FILE_MODE))->handOver($stored);

        clearstatcache();
        $this->assertSame(0600, fileperms($stored->path()) & 0777);
        $this->assertSame(ReceiverWorkspace::FILE_MODE, fileperms($this->ws->incoming . '/' . basename($stored->path())) & 0777);
        $this->assertFalse($stored->alreadyArchived());
        $this->assertTrue((new PackageArchive($this->ws->archive))->store('fikcyjna paczka')->alreadyArchived());
    }

    /** G2-2: zapis trwały nigdy nie zastępuje istniejącego pliku docelowego i nie zostawia pliku tymczasowego. */
    public function test_durable_write_never_replaces_an_existing_target(): void
    {
        file_put_contents($this->ws->archive . '/target.zip', 'pierwszy');

        try {
            DurableFile::write($this->ws->archive, 'target.zip', 'drugi', 0600);
            $this->fail('expected durable_write_target_exists');
        } catch (\RuntimeException $error) {
            $this->assertSame('durable_write_target_exists', $error->getMessage());
        }
        $this->assertSame('pierwszy', file_get_contents($this->ws->archive . '/target.zip'));
        $this->assertSame(['target.zip'], ReceiverWorkspace::files($this->ws->archive));
    }

    /** E-4: plik odbiornika jest prywatny od utworzenia, także przy umask, który dałby prawa innym. */
    public function test_e4_new_file_is_private_from_its_creation_whatever_the_umask(): void
    {
        $previous = umask(0);
        try {
            fclose(DurableFile::openPrivate($this->ws->archive . '/new', 'xb'));
            $this->assertSame(0, umask(), 'the process umask is unchanged');
        } finally {
            umask($previous);
        }

        $this->assertSame(0600, fileperms($this->ws->archive . '/new') & 0777);
    }

    /** G2-11: kopia w `incoming/` o innej treści niż archiwum jest zastępowana poprawną. */
    public function test_damaged_incoming_copy_is_replaced_from_the_archive(): void
    {
        $stored = (new PackageArchive($this->ws->archive))->store('fikcyjna paczka');
        $copy = $this->ws->incoming . '/' . basename($stored->path());
        file_put_contents($copy, 'obcięta');

        (new Spool($this->ws->incoming, $this->ws->requests, ReceiverWorkspace::FILE_MODE))->handOver($stored);

        $this->assertSame('fikcyjna paczka', file_get_contents($copy));
    }
}
