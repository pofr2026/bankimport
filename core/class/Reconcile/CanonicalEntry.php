<?php

namespace BankImport\Reconcile;

require_once __DIR__ . '/EntryStatus.php';
require_once __DIR__ . '/../EntryText.php';
require_once __DIR__ . '/ImmutableProperties.php';
require_once __DIR__ . '/CanonicalDetail.php';
require_once __DIR__ . '/Money.php';
require_once __DIR__ . '/BankTransactionCode.php';

/**
 * Wpis wyciągu: jeden `Ntry` (docs/specs/tryb-uzgadniaj.md §5, §12.2).
 *
 * @property-read int     $entryIndex  od 0, kolejność w pliku
 * @property-read ?string $ntryRef
 * @property-read ?string $acctSvcrRef
 * @property-read int     $amountMinor ze znakiem: uznanie dodatnie, obciążenie ujemne
 * @property-read string  $creditDebit CREDIT albo DEBIT; potrzebne, bo znak kwoty zerowej
 *                                     nie mówi, do której sumy z `TxsSummry` należy wpis
 * @property-read string  $currency
 * @property-read string  $status      kod z pliku (np. BOOK, PDNG)
 * @property-read bool    $reversal    `RvslInd`; tylko zapisywany, nie zmienia znaku
 * @property-read string  $bookingDate RRRR-MM-DD, tak jak w pliku
 * @property-read ?string $valueDate
 * @property-read ?int    $batchCount  `NtryDtls/Btch/NbOfTxs`
 * @property-read list<CanonicalDetail> $details
 * @property-read string  $additionalInfo `AddtlNtryInf`; tylko w pamięci, do opisu pozycji na ekranie
 *                                        (W-7, §31), poza toArray() i zrzutem obiektu
 * @property-read ?BankTransactionCode $bankTransactionCode `Ntry/BkTxCd`; tylko w pamięci, dla fasady
 *                                        odczytu (W1, §35), poza toArray() i zrzutem obiektu
 */
final class CanonicalEntry
{
    use ImmutableProperties;

    public const CREDIT = \BankImport\EntryText::CREDIT;
    public const DEBIT  = 'DBIT';

    /** Jedyny status wpisu, który bierze udział w saldzie księgowym i w parowaniu (R7). */
    public const STATUS_BOOKED = EntryStatus::BOOKED;

    private int $entryIndex;
    private ?string $ntryRef;
    private ?string $acctSvcrRef;
    private int $amountMinor;
    private string $creditDebit;
    private string $currency;
    private string $status;
    private bool $reversal;
    private string $bookingDate;
    private ?string $valueDate;
    private ?int $batchCount;
    /** @var list<CanonicalDetail> */
    private array $details;
    private string $additionalInfo;
    private ?BankTransactionCode $bankTransactionCode;

    /**
     * @param list<CanonicalDetail> $details
     * @throws \InvalidArgumentException gdy kwota jest poza zakresem Money::MAX_MINOR
     */
    public function __construct(
        int $entryIndex,
        ?string $ntryRef,
        ?string $acctSvcrRef,
        int $amountMinor,
        string $creditDebit,
        string $currency,
        string $status,
        bool $reversal,
        string $bookingDate,
        ?string $valueDate = null,
        ?int $batchCount = null,
        array $details = [],
        string $additionalInfo = '',
        ?BankTransactionCode $bankTransactionCode = null
    ) {
        Money::assertInRange($amountMinor);
        $this->entryIndex = $entryIndex;
        $this->ntryRef = $ntryRef;
        $this->acctSvcrRef = $acctSvcrRef;
        $this->amountMinor = $amountMinor;
        $this->creditDebit = $creditDebit;
        $this->currency = $currency;
        $this->status = $status;
        $this->reversal = $reversal;
        $this->bookingDate = $bookingDate;
        $this->valueDate = $valueDate;
        $this->batchCount = $batchCount;
        $this->details = array_values($details);
        $this->additionalInfo = $additionalInfo;
        $this->bankTransactionCode = $bankTransactionCode;
    }

    public function isBooked(): bool
    {
        return $this->status === self::STATUS_BOOKED;
    }

    /**
     * Kopia wpisu z innymi szczegółami (dopięcie camt.054); oryginał zostaje bez zmian.
     *
     * @param list<CanonicalDetail> $details
     */
    public function withDetails(array $details): self
    {
        $copy = clone $this;
        $copy->details = array_values($details);
        return $copy;
    }

    /**
     * Zrzut obiektu (`print_r`, `var_dump`) pokazuje to samo co toArray(), bez tekstów kontrahenta
     * i bez kodu operacji.
     *
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return $this->toArray();
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'entryIndex'  => $this->entryIndex,
            'ntryRef'     => $this->ntryRef,
            'acctSvcrRef' => $this->acctSvcrRef,
            'amountMinor' => $this->amountMinor,
            'creditDebit' => $this->creditDebit,
            'currency'    => $this->currency,
            'status'      => $this->status,
            'reversal'    => $this->reversal,
            'bookingDate' => $this->bookingDate,
            'valueDate'   => $this->valueDate,
            'batchCount'  => $this->batchCount,
            'details'     => array_map(static fn(CanonicalDetail $detail): array => $detail->toArray(), $this->details),
        ];
    }
}
