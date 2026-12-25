<?php

namespace BankImport\Reconcile;

require_once __DIR__ . '/ImmutableProperties.php';
require_once __DIR__ . '/Money.php';
require_once __DIR__ . '/CounterpartyAccount.php';
require_once __DIR__ . '/BankTransactionCode.php';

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
 * @property-read string  $counterpartyName  nazwa kontrahenta szczegółu (`Pty/Nm` albo `Nm`), a bez niej zlecający
 *                                           (`InitgPty/Pty/Nm`, §41); tylko w pamięci, do opisu pozycji
 *                                           (W-7, §31), poza toArray() i zrzutem obiektu
 * @property-read string  $remittanceText    jak wyżej: tytuł płatności (`Ustrd`, inaczej `AddtlTxInf`)
 * @property-read ?CounterpartyAccount $counterpartyAccount rachunek kontrahenta (strona według kierunku, jak
 *                                           nazwa); tylko w pamięci, dla fasady odczytu (W1, §35), poza
 *                                           toArray() i zrzutem obiektu
 * @property-read ?BankTransactionCode $bankTransactionCode `TxDtls/BkTxCd`; jak wyżej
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
    private ?CounterpartyAccount $counterpartyAccount;
    private ?BankTransactionCode $bankTransactionCode;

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
        string $remittanceText = '',
        ?CounterpartyAccount $counterpartyAccount = null,
        ?BankTransactionCode $bankTransactionCode = null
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
        $this->counterpartyAccount = $counterpartyAccount;
        $this->bankTransactionCode = $bankTransactionCode;
    }

    /**
     * Zrzut obiektu (`print_r`, `var_dump`) pokazuje to samo co toArray(), bez tekstów i rachunku
     * kontrahenta i bez kodu operacji.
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
