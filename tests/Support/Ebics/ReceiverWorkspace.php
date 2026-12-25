<?php

namespace BankImport\Tests\Support\Ebics;

use BankImport\Ebics\DownloadTransport;
use BankImport\Ebics\PackageArchive;
use BankImport\Ebics\ReceiptJournal;
use BankImport\Ebics\Receiver;
use BankImport\Ebics\RunLock;
use BankImport\Ebics\Spool;

/**
 * Katalogi odbiornika w katalogu tymczasowym testu (archiwum, dziennik, blokada, spool) i odbiornik
 * złożony z nich. Usuwa wszystko w remove().
 */
final class ReceiverWorkspace
{
    public const CLOCK = '2026-12-19T06:00:00+00:00';
    public const RUN_ID = 'run-test';
    public const MAX_PACKAGES = 3;
    public const FILE_MODE = 0640;

    public string $root;
    public string $archive;
    public string $incoming;
    public string $requests;
    public string $journalFile;
    public string $lockFile;

    public function __construct()
    {
        $this->root = sys_get_temp_dir() . '/bi-ebics-' . bin2hex(random_bytes(6));
        $this->archive = $this->root . '/archive';
        $this->incoming = $this->root . '/spool/incoming';
        $this->requests = $this->root . '/spool/requests';
        foreach ([$this->archive, $this->incoming, $this->requests] as $dir) {
            mkdir($dir, 0700, true);
        }
        $this->journalFile = $this->root . '/journal.jsonl';
        $this->lockFile = $this->root . '/receiver.lock';
    }

    /** @param (callable(): string)|null $clock zegar dziennika; domyślnie stały CLOCK */
    public function receiver(DownloadTransport $transport, int $maxPackages = self::MAX_PACKAGES, ?callable $clock = null): Receiver
    {
        return new Receiver(
            $transport,
            new PackageArchive($this->archive),
            new ReceiptJournal($this->journalFile, $clock ?? static fn(): string => self::CLOCK, self::RUN_ID, self::FILE_MODE),
            new RunLock($this->lockFile),
            new Spool($this->incoming, $this->requests, self::FILE_MODE),
            $maxPackages
        );
    }

    /** Zastępuje katalog archiwum pustym plikiem: każdy zapis do archiwum się nie powiedzie. */
    public function breakArchive(): void
    {
        rmdir($this->archive);
        touch($this->archive);
    }

    /** @return list<array<string, mixed>> */
    public function journal(): array
    {
        if (!is_file($this->journalFile)) {
            return [];
        }
        $lines = array_filter(explode("\n", (string) file_get_contents($this->journalFile)));
        return array_values(array_map(static fn(string $line): array => json_decode($line, true, 512, JSON_THROW_ON_ERROR), $lines));
    }

    /** @return list<string> */
    public function events(): array
    {
        return array_map(static fn(array $row): string => $row['event'], $this->journal());
    }

    /** @return list<string> nazwy plików w katalogu, posortowane, bez . i .. */
    public static function files(string $dir): array
    {
        $names = array_values(array_diff((array) scandir($dir), ['.', '..']));
        sort($names);
        return $names;
    }

    public function remove(): void
    {
        if (!is_dir($this->root)) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $item) {
            $item->isDir() && !$item->isLink() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($this->root);
    }
}
