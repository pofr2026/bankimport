<?php

namespace BankImport\Tests\Support;

use BankImport\Reconcile\LedgerLine;
use BankImport\Reconcile\LedgerSource;

/**
 * Strona Dolibarra w pamięci dla testów jednostkowych ReconcileService: zwraca podane linie
 * z żądanego zakresu dat i zapisuje każde zapytanie, żeby test widział, co i czy w ogóle
 * zostało wczytane. Dane fikcyjne.
 */
final class InMemoryLedger implements LedgerSource
{
    /** @var list<array{string, string, string}> wywołania: ['lines', od, do], ['linesById', identyfikatory, ''] albo ['balanceAt', dzień, ''] */
    public array $calls = [];

    /** @param list<LedgerLine> $lines */
    public function __construct(private array $lines = [], private int $balance = 0, private bool $broken = false)
    {
    }

    public function lines(string $from, string $to): array
    {
        $this->calls[] = ['lines', $from, $to];
        if ($this->broken) {
            throw new \RuntimeException(LedgerSource::UNREADABLE);
        }
        return array_values(array_filter(
            $this->lines,
            static fn(LedgerLine $line): bool => $line->operationDate >= $from && $line->operationDate <= $to
        ));
    }

    public function linesById(array $ids): array
    {
        $this->calls[] = ['linesById', implode(',', $ids), ''];
        if ($this->broken) {
            throw new \RuntimeException(LedgerSource::UNREADABLE);
        }
        return array_values(array_filter($this->lines, static fn(LedgerLine $line): bool => in_array($line->id, $ids, true)));
    }

    public function balanceAt(string $date): int
    {
        $this->calls[] = ['balanceAt', $date, ''];
        if ($this->broken) {
            throw new \RuntimeException(LedgerSource::UNREADABLE);
        }
        return $this->balance;
    }
}
