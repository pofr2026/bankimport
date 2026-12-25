<?php

namespace BankImport\Ebics;

/**
 * Jeden przebieg odbiornika naraz (§4.3, EB-08): wyłączna, nieblokująca blokada pliku. System
 * zwalnia ją także po nagłym końcu procesu.
 */
final class RunLock
{
    /** @var resource|null */
    private $handle = null;

    public function __construct(private string $file)
    {
    }

    public function acquire(): bool
    {
        $handle = DurableFile::openPrivate($this->file, 'c');
        if ($handle === false) {
            throw new \RuntimeException('lock_open_failed');
        }
        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);
            return false;
        }
        $this->handle = $handle;
        return true;
    }

    public function release(): void
    {
        if ($this->handle !== null) {
            flock($this->handle, LOCK_UN);
            fclose($this->handle);
            $this->handle = null;
        }
    }
}
