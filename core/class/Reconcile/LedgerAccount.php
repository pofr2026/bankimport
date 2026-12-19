<?php

namespace BankImport\Reconcile;

require_once __DIR__ . '/ImmutableProperties.php';

/**
 * Rachunek Dolibarra, dla którego liczy się uzgodnienie (docs/specs/tryb-uzgadniaj.md §7.1, §28):
 * podmiot, identyfikator, waluta i numery do kontroli `account_match`. Numery tylko w pamięci:
 * zrzut obiektu ich nie pokazuje (UZG-63).
 *
 * @property-read int     $entity        podmiot rachunku (`llx_bank_account.entity`)
 * @property-read int     $accountId     `llx_bank_account.rowid`
 * @property-read string  $currency      `llx_bank_account.currency_code`
 * @property-read ?string $iban          tylko w pamięci
 * @property-read ?string $accountNumber tylko w pamięci; porównywany z `Othr/Id` pliku
 */
final class LedgerAccount
{
    use ImmutableProperties;

    private int $entity;
    private int $accountId;
    private string $currency;
    private ?string $iban;
    private ?string $accountNumber;

    public function __construct(int $entity, int $accountId, string $currency, ?string $iban, ?string $accountNumber)
    {
        $this->entity = $entity;
        $this->accountId = $accountId;
        $this->currency = $currency;
        $this->iban = $iban;
        $this->accountNumber = $accountNumber;
    }

    /** @return array{entity: int, accountId: int, currency: string} bez numerów rachunku */
    public function __debugInfo(): array
    {
        return ['entity' => $this->entity, 'accountId' => $this->accountId, 'currency' => $this->currency];
    }
}
