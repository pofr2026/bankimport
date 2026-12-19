<?php

namespace BankImport\Reconcile;

require_once __DIR__ . '/ImmutableProperties.php';
require_once __DIR__ . '/DeclaredSummary.php';
require_once __DIR__ . '/CanonicalEntry.php';
require_once __DIR__ . '/Money.php';

/**
 * Wyciąg (`Stmt`, camt.053) albo awizo (`Ntfctn`, camt.054) w modelu kanonicznym
 * (docs/specs/tryb-uzgadniaj.md §5, §12.2). Awizo nie ma sald ani podsumowania.
 *
 * @property-read string  $statementId
 * @property-read ?string $electronicSeqNb
 * @property-read ?string $legalSeqNb
 * @property-read ?string $copyDuplicateIndicator `CpyDplctInd` (COPY, CODU, DUPL) albo null; zapisywane;
 *                                             nie wchodzi do tożsamości wpisu ani odcisku wyciągu
 *                                             (wchodzi tylko przez toArray() do rozstrzygnięcia
 *                                             kolejności w ReconcileEngine::statementKey())
 * @property-read ?string $accountIban         tylko w pamięci, do porównania z rachunkiem
 *                                             Dolibarra; nie trafia do toArray()
 * @property-read ?string $accountOtherId      `Acct/Id/Othr/Id`, gdy plik opisuje rachunek bez IBAN
 *                                             (§25.2 N-9); tylko w pamięci, jak IBAN
 * @property-read string  $accountCurrency
 * @property-read ?string $dateFrom            RRRR-MM-DD
 * @property-read ?string $dateTo              RRRR-MM-DD
 * @property-read ?int    $openingBalanceMinor ze znakiem
 * @property-read ?int    $closingBalanceMinor ze znakiem
 * @property-read ?DeclaredSummary $summary
 * @property-read list<CanonicalEntry> $entries
 */
final class CanonicalStatement
{
    use ImmutableProperties;

    private string $statementId;
    private ?string $electronicSeqNb;
    private ?string $legalSeqNb;
    private ?string $copyDuplicateIndicator;
    private ?string $accountIban;
    private ?string $accountOtherId;
    private string $accountCurrency;
    private ?string $dateFrom;
    private ?string $dateTo;
    private ?int $openingBalanceMinor;
    private ?int $closingBalanceMinor;
    private ?DeclaredSummary $summary;
    /** @var list<CanonicalEntry> */
    private array $entries;

    /**
     * @param list<CanonicalEntry> $entries
     * @throws \InvalidArgumentException gdy saldo jest poza zakresem Money::MAX_MINOR
     */
    public function __construct(
        string $statementId,
        ?string $electronicSeqNb,
        ?string $legalSeqNb,
        ?string $accountIban,
        string $accountCurrency,
        ?string $dateFrom,
        ?string $dateTo,
        ?int $openingBalanceMinor,
        ?int $closingBalanceMinor,
        ?DeclaredSummary $summary,
        array $entries,
        ?string $copyDuplicateIndicator = null,
        ?string $accountOtherId = null
    ) {
        Money::assertInRange($openingBalanceMinor);
        Money::assertInRange($closingBalanceMinor);
        $this->statementId = $statementId;
        $this->electronicSeqNb = $electronicSeqNb;
        $this->legalSeqNb = $legalSeqNb;
        $this->copyDuplicateIndicator = $copyDuplicateIndicator;
        $this->accountIban = $accountIban;
        $this->accountOtherId = $accountOtherId;
        $this->accountCurrency = $accountCurrency;
        $this->dateFrom = $dateFrom;
        $this->dateTo = $dateTo;
        $this->openingBalanceMinor = $openingBalanceMinor;
        $this->closingBalanceMinor = $closingBalanceMinor;
        $this->summary = $summary;
        $this->entries = array_values($entries);
    }

    /**
     * Czy oba dokumenty opisują ten sam rachunek według pliku: ten sam IBAN i ten sam numer
     * `Othr/Id`, porównane dokładnie i tylko w pamięci. Jedna definicja dla każdego porównania
     * plik–plik (MatchInput, CamtDetailLinker). Waluty nie porównuje: wyciągi jednego rachunku
     * w kilku walutach są dozwolone, a CamtDetailLinker porównuje walutę osobno.
     * Zgodność pliku z rachunkiem Dolibarra to osobna kontrola (AccountMatch).
     */
    public function sameAccountAs(self $other): bool
    {
        return $this->accountIban === $other->accountIban && $this->accountOtherId === $other->accountOtherId;
    }

    /**
     * Kopia wyciągu z innymi wpisami (dopięcie camt.054); oryginał zostaje bez zmian.
     *
     * @param list<CanonicalEntry> $entries
     */
    public function withEntries(array $entries): self
    {
        $copy = clone $this;
        $copy->entries = array_values($entries);
        return $copy;
    }

    /**
     * Zrzut obiektu (`print_r`, `var_dump`) pokazuje to samo co toArray(), a nie pola prywatne:
     * numer rachunku nie może trafić do logu przez zrzut modelu (§18.5 B1-10).
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return $this->toArray();
    }

    /**
     * Postać do porównań, zapisu i wyświetlenia. Celowo bez IBAN i `Othr/Id` rachunku: numer
     * rachunku nie może trafić do bazy, logu ani notatki (§11, UZG-63).
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'statementId'             => $this->statementId,
            'electronicSeqNb'         => $this->electronicSeqNb,
            'legalSeqNb'              => $this->legalSeqNb,
            'copyDuplicateIndicator'  => $this->copyDuplicateIndicator,
            'accountCurrency'         => $this->accountCurrency,
            'dateFrom'                => $this->dateFrom,
            'dateTo'                  => $this->dateTo,
            'openingBalanceMinor'     => $this->openingBalanceMinor,
            'closingBalanceMinor'     => $this->closingBalanceMinor,
            'summary'                 => $this->summary === null ? null : $this->summary->toArray(),
            'entries'                 => array_map(static fn(CanonicalEntry $entry): array => $entry->toArray(), $this->entries),
        ];
    }
}
