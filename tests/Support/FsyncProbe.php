<?php

namespace BankImport\Tests\Support {

    /**
     * Podgląd i awaria `fsync()` w przestrzeni nazw modułu (docs/specs/tryb-uzgadniaj.md §39.3): DurableFile
     * woła funkcję bez ukośnika, więc trafia do tej poniżej; bez włączonej próby działa zwykły `fsync()`.
     */
    final class FsyncProbe
    {
        /** @var list<array{0: string, 1: int}>|null ścieżka i rozmiar w kolejności utrwalania; null = próba wyłączona */
        public static ?array $synced = null;
        /** Rodzaj uchwytu, dla którego utrwalenie ma zawieść: FILE, DIRECTORY albo null. */
        public static ?string $failing = null;

        public const FILE = 'file';
        public const DIRECTORY = 'dir';

        public static function reset(): void
        {
            self::$synced = null;
            self::$failing = null;
        }
    }
}

namespace BankImport {

    use BankImport\Tests\Support\FsyncProbe;

    /** @param resource $stream */
    function fsync($stream): bool
    {
        if (FsyncProbe::$synced === null) {
            return \fsync($stream);
        }
        $path = stream_get_meta_data($stream)['uri'];
        $directory = is_dir($path);
        clearstatcache();
        FsyncProbe::$synced[] = [$path, $directory ? 0 : (int) filesize($path)];
        return FsyncProbe::$failing !== ($directory ? FsyncProbe::DIRECTORY : FsyncProbe::FILE);
    }
}
