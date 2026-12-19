<?php

namespace BankImport\Ebics;

/** Wynik DownloadTransport::downloadOne(): brak danych w banku albo obsłużona transakcja. */
final class DownloadResult
{
    private function __construct(private bool $hadData, private ?string $transactionId)
    {
    }

    public static function noData(): self
    {
        return new self(false, null);
    }

    public static function handled(string $transactionId): self
    {
        return new self(true, $transactionId);
    }

    public function hadData(): bool
    {
        return $this->hadData;
    }

    public function transactionId(): ?string
    {
        return $this->transactionId;
    }
}
