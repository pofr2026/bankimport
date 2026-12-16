<?php

namespace BankImport\Reconcile;

require_once __DIR__ . '/ImmutableProperties.php';

/**
 * Wynik ReconcileEngine::match() (docs/specs/tryb-uzgadniaj.md §12.6). Pary są
 * propozycjami albo potwierdzonymi decyzjami; moduł niczego nie zapisuje w Dolibarrze.
 *
 * Każda pozycja banku i każda linia z wejścia należy do dokładnie jednej kategorii
 * (pary, niejednoznaczne, konflikty, braki, w drodze, uzgodnione gdzie indziej,
 * wykluczone). Wyjątek: konflikty `stale_assignment` i `competing_assignment` opisują
 * decyzję, która przestała obowiązywać; jej pozycje są otwarte i występują jeszcze raz
 * w swojej zwykłej kategorii.
 *
 * Kolejność list jest stała: pozycje banku według (wyciąg, wpis, szczegół), linie
 * według identyfikatora.
 *
 * @property-read list<array{bankIdentity: string, level: string, ledgerLineId: int, basis: string, state: string, strongIdType: ?string, decisionId: ?int}> $pairs
 * @property-read list<array{bankIdentities: list<string>, ledgerLineIds: list<int>}> $ambiguous
 * @property-read list<array{type: string, bankIdentities: list<string>, ledgerLineIds: list<int>, attribute: ?string, deltaMinor: ?int, decisionId: ?int}> $conflicts
 * @property-read list<array{bankIdentity: string, level: string, entryIdentity: ?string, amountMinor: int, flags: list<string>}> $missingInLedger
 * @property-read list<array{ledgerLineId: int, amountMinor: int, flags: list<string>}> $missingInStatement
 * @property-read list<array{ledgerLineId: int, amountMinor: int, flags: list<string>}> $inTransit
 * @property-read list<array{ledgerLineId: int, amountMinor: int}> $reconciledElsewhere
 * @property-read list<array{bankIdentity: ?string, level: ?string, ledgerLineId: ?int, reason: string}> $excluded
 * @property-read list<array{bankIdentity: string, state: string, detailCount: int, pairedCount: int}> $batches
 * @property-read ?array<string, int> $bridge wynik ReconciliationBridge albo null
 * @property-read ?string $bridgeUnavailableReason dlaczego mostka nie ma (BRIDGE_*); null, gdy jest
 */
final class MatchResult
{
    use ImmutableProperties;

    public const BRIDGE_NO_LEDGER_BALANCE = 'no_ledger_balance';
    public const BRIDGE_NO_CLOSING_BALANCE = 'no_closing_balance';
    /** Ostatni wyciąg nie kończy się w dniu końca okresu: jego saldo zamknięcia nie jest saldem banku na ten dzień. */
    public const BRIDGE_PERIOD_END_MISMATCH = 'period_end_mismatch';

    private array $pairs;
    private array $ambiguous;
    private array $conflicts;
    private array $missingInLedger;
    private array $missingInStatement;
    private array $inTransit;
    private array $reconciledElsewhere;
    private array $excluded;
    private array $batches;
    private ?array $bridge;
    private ?string $bridgeUnavailableReason;

    public function __construct(
        array $pairs,
        array $ambiguous,
        array $conflicts,
        array $missingInLedger,
        array $missingInStatement,
        array $inTransit,
        array $reconciledElsewhere,
        array $excluded,
        array $batches,
        ?array $bridge,
        ?string $bridgeUnavailableReason = null
    ) {
        $this->pairs = array_values($pairs);
        $this->ambiguous = array_values($ambiguous);
        $this->conflicts = array_values($conflicts);
        $this->missingInLedger = array_values($missingInLedger);
        $this->missingInStatement = array_values($missingInStatement);
        $this->inTransit = array_values($inTransit);
        $this->reconciledElsewhere = array_values($reconciledElsewhere);
        $this->excluded = array_values($excluded);
        $this->batches = array_values($batches);
        $this->bridge = $bridge;
        $this->bridgeUnavailableReason = $bridgeUnavailableReason;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'pairs'               => $this->pairs,
            'ambiguous'           => $this->ambiguous,
            'conflicts'           => $this->conflicts,
            'missingInLedger'     => $this->missingInLedger,
            'missingInStatement'  => $this->missingInStatement,
            'inTransit'           => $this->inTransit,
            'reconciledElsewhere' => $this->reconciledElsewhere,
            'excluded'            => $this->excluded,
            'batches'             => $this->batches,
            'bridge'              => $this->bridge,
            'bridgeUnavailableReason' => $this->bridgeUnavailableReason,
        ];
    }
}
