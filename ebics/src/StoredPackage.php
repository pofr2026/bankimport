<?php

namespace BankImport\Ebics;

/**
 * Paczka zapisana w archiwum: skrót, rozmiar, ścieżka i to, czy te bajty już tam były.
 * Składnia PHP 8.0 (bez `readonly`), bo CI sprawdza całe repozytorium na deklarowanym minimum.
 */
final class StoredPackage
{
    public function __construct(
        private string $sha256,
        private int $size,
        private string $path,
        private bool $alreadyArchived
    ) {
    }

    public function sha256(): string
    {
        return $this->sha256;
    }

    public function size(): int
    {
        return $this->size;
    }

    public function path(): string
    {
        return $this->path;
    }

    public function alreadyArchived(): bool
    {
        return $this->alreadyArchived;
    }
}
