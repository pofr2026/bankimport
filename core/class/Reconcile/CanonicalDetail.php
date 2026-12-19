<?php

namespace BankImport\Reconcile;

require_once __DIR__ . '/ImmutableProperties.php';
require_once __DIR__ . '/Money.php';

/**
 * Szczegół wpisu: jeden `NtryDtls/TxDtls` (docs/specs/tryb-uzgadniaj.md §5, §12.2).
 * Szczegóły paczki są zachowane osobno, nic nie jest sklejane.
 *
 * @property-read int     $detailIndex       od 0, kolejność w pliku
 * @property-read ?int    $amountMinor       ze znakiem; null, gdy szczegół nie ma `Amt`
 * @property-read string  $currency
 * @property-read ?string $acctSvcrRef
 * @property-read ?string $endToEndId
 * @property-read ?string $txId
 * @property-read ?string $uetr
 * @property-read ?string $structuredRef     z `RemittanceRef::parseTxDtls()` (§12.5)
 * @property-read ?string $structuredRefType z `RemittanceRef::parseTxDtls()` (§12.5)
 * @property-read ?string $invoiceRefToken   z `RemittanceRef::parseTxDtls()` (§12.5)
 * @property-read string  $counterpartyName  z `EntryText::ofDetail()`; tylko w pamięci, do opisu pozycji
 *                                           na ekranie (W-7, §31), poza toArray() i zrzutem obiektu
 * @property-read string  $remittanceText    jak wyżej: tytuł płatności (`Ustrd`, inaczej `AddtlTxInf`)
 */
final class CanonicalDetail
{
    use ImmutableProperties;

    private int $detailIndex;
    private ?int $amountMinor;
    private string $currency;
    private ?string $acctSvcrRef;
    private ?string $endToEndId;
    private ?string $txId;
    private ?string $uetr;
    private ?string $structuredRef;
    private ?string $structuredRefType;
    private ?string $invoiceRefToken;
    private string $counterpartyName;
    private string $remittanceText;

    /** @throws \InvalidArgumentException gdy kwota jest poza zakresem Money::MAX_MINOR */
    public function __construct(
        int $detailIndex,
        ?int $amountMinor,
        string $currency,
        ?string $acctSvcrRef = null,
        ?string $endToEndId = null,
        ?string $txId = null,
        ?string $uetr = null,
        ?string $structuredRef = null,
        ?string $structuredRefType = null,
        ?string $invoiceRefToken = null,
        string $counterpartyName = '',
        string $remittanceText = ''
    ) {
        Money::assertInRange($amountMinor);
        $this->detailIndex = $detailIndex;
        $this->amountMinor = $amountMinor;
        $this->currency = $currency;
        $this->acctSvcrRef = $acctSvcrRef;
        $this->endToEndId = $endToEndId;
        $this->txId = $txId;
        $this->uetr = $uetr;
        $this->structuredRef = $structuredRef;
        $this->structuredRefType = $structuredRefType;
        $this->invoiceRefToken = $invoiceRefToken;
        $this->counterpartyName = $counterpartyName;
        $this->remittanceText = $remittanceText;
    }

    /**
     * Zrzut obiektu (`print_r`, `var_dump`) pokazuje to samo co toArray(), bez tekstów kontrahenta.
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
            'detailIndex'       => $this->detailIndex,
            'amountMinor'       => $this->amountMinor,
            'currency'          => $this->currency,
            'acctSvcrRef'       => $this->acctSvcrRef,
            'endToEndId'        => $this->endToEndId,
            'txId'              => $this->txId,
            'uetr'              => $this->uetr,
            'structuredRef'     => $this->structuredRef,
            'structuredRefType' => $this->structuredRefType,
            'invoiceRefToken'   => $this->invoiceRefToken,
        ];
    }
}
