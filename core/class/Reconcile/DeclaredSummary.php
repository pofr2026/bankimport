<?php

namespace BankImport\Reconcile;

require_once __DIR__ . '/ImmutableProperties.php';

/**
 * Podsumowanie zadeklarowane przez bank w `TxsSummry` (docs/specs/tryb-uzgadniaj.md §12.2).
 * Pole nieobecne w pliku jest `null`, nigdy zerem: brak deklaracji to nie deklaracja zera.
 *
 * @property-read ?int $entryCount
 * @property-read ?int $creditCount
 * @property-read ?int $creditSumMinor bez znaku
 * @property-read ?int $debitCount
 * @property-read ?int $debitSumMinor  bez znaku
 * @property-read ?int $netMinor       ze znakiem z `CdtDbtInd`
 */
final class DeclaredSummary
{
    use ImmutableProperties;

    private ?int $entryCount;
    private ?int $creditCount;
    private ?int $creditSumMinor;
    private ?int $debitCount;
    private ?int $debitSumMinor;
    private ?int $netMinor;

    public function __construct(
        ?int $entryCount,
        ?int $creditCount,
        ?int $creditSumMinor,
        ?int $debitCount,
        ?int $debitSumMinor,
        ?int $netMinor
    ) {
        $this->entryCount = $entryCount;
        $this->creditCount = $creditCount;
        $this->creditSumMinor = $creditSumMinor;
        $this->debitCount = $debitCount;
        $this->debitSumMinor = $debitSumMinor;
        $this->netMinor = $netMinor;
    }

    /** @return array<string, ?int> */
    public function toArray(): array
    {
        return [
            'entryCount'     => $this->entryCount,
            'creditCount'    => $this->creditCount,
            'creditSumMinor' => $this->creditSumMinor,
            'debitCount'     => $this->debitCount,
            'debitSumMinor'  => $this->debitSumMinor,
            'netMinor'       => $this->netMinor,
        ];
    }
}
