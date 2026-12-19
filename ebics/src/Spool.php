<?php

namespace BankImport\Ebics;

/**
 * Katalog przekazania między odbiornikiem a modułem (§4): `incoming/` z kopiami paczek do odczytu
 * przez moduł, `requests/` z żądaniami pobrania zapisanymi przez przycisk „Pobierz”.
 */
final class Spool
{
    private const REQUEST_EXTENSION = '.json';

    public function __construct(private string $incoming, private string $requests, private int $incomingMode)
    {
    }

    public function hasCopy(StoredPackage $package): bool
    {
        return is_file($this->incoming . '/' . basename($package->path()));
    }

    /**
     * Kopia paczki do `incoming/` (trwała, atomowa). Kopia o tej samej treści zostaje; kopia o innej
     * treści (uszkodzona) jest zastępowana. Treść archiwum musi zgadzać się z nazwą.
     */
    public function handOver(StoredPackage $package): void
    {
        $name = basename($package->path());
        $copy = $this->incoming . '/' . $name;
        if (is_file($copy) && PackageArchive::hashOfFile($copy) === $package->sha256()) {
            return;
        }
        $bytes = @file_get_contents($package->path());
        if ($bytes === false) {
            throw new ReceiverFailure('handover_read_failed');
        }
        if (PackageArchive::hashOf($bytes) !== $package->sha256()) {
            throw new ReceiverFailure('archive_content_mismatch');
        }
        DurableFile::write($this->incoming, $name, $bytes, $this->incomingMode, true);
    }

    public function removeLeftovers(): int
    {
        return DurableFile::removeLeftovers($this->incoming);
    }

    /** @return list<string> ścieżki żądań oczekujących w chwili wywołania */
    public function pendingRequests(): array
    {
        $requests = [];
        foreach (DurableFile::names($this->requests) as $name) {
            $path = $this->requests . '/' . $name;
            if (substr($name, -strlen(self::REQUEST_EXTENSION)) === self::REQUEST_EXTENSION && is_file($path)) {
                $requests[] = $path;
            }
        }
        return $requests;
    }

    /** @param list<string> $requests */
    public function markServed(array $requests): int
    {
        $served = 0;
        foreach ($requests as $request) {
            if (@unlink($request)) {
                $served++;
            }
        }
        return $served;
    }
}
