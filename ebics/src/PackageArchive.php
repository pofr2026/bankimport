<?php

namespace BankImport\Ebics;

/**
 * Archiwum odbiornika (docs/specs/odbior-ebics.md §5 krok 4, §6): każda paczka raz, pod nazwą
 * `<sha256>.zip`, zapisana trwale (DurableFile) przed pozytywnym potwierdzeniem. Pliki w archiwum
 * są niezmienne; te same bajty drugi raz nie tworzą drugiego pliku. Archiwum jest źródłem prawdy:
 * katalog przekazania daje się z niego odtworzyć (packages()).
 */
final class PackageArchive
{
    private const EXTENSION = '.zip';
    private const HASH = 'sha256';
    private const NAME_PATTERN = '/\A[0-9a-f]{64}\.zip\z/';
    /** Archiwum czyta tylko użytkownik odbiornika (§8.1). */
    private const FILE_MODE = 0600;

    public function __construct(private string $directory)
    {
    }

    public static function fileName(string $sha256): string
    {
        return $sha256 . self::EXTENSION;
    }

    /** @throws ReceiverFailure gdy zapis się nie powiódł; w archiwum nie zostaje nic nowego */
    public function store(string $bytes): StoredPackage
    {
        $sha256 = self::hashOf($bytes);
        $path = $this->directory . '/' . self::fileName($sha256);
        if (!is_file($path)) {
            try {
                DurableFile::write($this->directory, self::fileName($sha256), $bytes, self::FILE_MODE);
                return new StoredPackage($sha256, strlen($bytes), $path, false);
            } catch (ReceiverFailure $failure) {
                if ($failure->reason() !== 'durable_write_target_exists') {
                    throw $failure;
                }
                // Inny proces zapisał w międzyczasie: sprawdzamy jego plik jak każdy istniejący.
            }
        }
        if (self::hashOfFile($path) !== $sha256) {
            // Plik o tej nazwie z inną treścią: archiwum uszkodzone; niczego nie nadpisujemy.
            throw new ReceiverFailure('archive_content_mismatch');
        }
        // Plik mógł zostać po przebiegu przerwanym przed utrwaleniem katalogu: utrwalamy ponownie.
        DurableFile::syncExisting($path);
        return new StoredPackage($sha256, strlen($bytes), $path, true);
    }

    /**
     * Paczki obecne w archiwum (bez czytania treści).
     *
     * @return list<StoredPackage>
     */
    public function packages(): array
    {
        $packages = [];
        foreach (DurableFile::names($this->directory) as $name) {
            $path = $this->directory . '/' . $name;
            if (preg_match(self::NAME_PATTERN, $name) === 1 && is_file($path)) {
                $packages[] = new StoredPackage(substr($name, 0, -strlen(self::EXTENSION)), (int) filesize($path), $path, true);
            }
        }
        return $packages;
    }

    /** Sprzątanie po przerwanych zapisach (przed przebiegiem). */
    public function removeLeftovers(): int
    {
        return DurableFile::removeLeftovers($this->directory);
    }

    public static function hashOf(string $bytes): string
    {
        return hash(self::HASH, $bytes);
    }

    public static function hashOfFile(string $path): ?string
    {
        $hash = @hash_file(self::HASH, $path);
        return $hash === false ? null : $hash;
    }
}
