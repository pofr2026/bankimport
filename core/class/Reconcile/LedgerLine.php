<?php

namespace BankImport\Reconcile;

require_once __DIR__ . '/ImmutableProperties.php';
require_once __DIR__ . '/CalendarDate.php';
require_once __DIR__ . '/Money.php';
require_once __DIR__ . '/StrongIds.php';

/**
 * Linia bankowa Dolibarra (`llx_bank`) w postaci, którą klej podaje silnikowi
 * (docs/specs/tryb-uzgadniaj.md §12.6). Tylko do odczytu: tryb „uzgadniaj” nigdy nie
 * zapisuje linii.
 *
 * @property-read int       $id              `llx_bank.rowid`
 * @property-read int       $entity          podmiot rachunku linii
 * @property-read int       $accountId
 * @property-read string    $currency        waluta rachunku linii
 * @property-read int       $amountMinor     ze znakiem
 * @property-read string    $operationDate   RRRR-MM-DD, z `dateo`
 * @property-read bool      $reconciled      `rappro`
 * @property-read ?string   $statementNumber `num_releve`
 * @property-read StrongIds $strongIds
 */
final class LedgerLine
{
    use ImmutableProperties;

    private int $id;
    private int $entity;
    private int $accountId;
    private string $currency;
    private int $amountMinor;
    private string $operationDate;
    private bool $reconciled;
    private ?string $statementNumber;
    private StrongIds $strongIds;

    /**
     * @throws \InvalidArgumentException gdy data operacji nie jest poprawną datą RRRR-MM-DD
     *         albo kwota jest poza zakresem Money::MAX_MINOR
     */
    public function __construct(
        int $id,
        int $entity,
        int $accountId,
        string $currency,
        int $amountMinor,
        string $operationDate,
        bool $reconciled = false,
        ?string $statementNumber = null,
        ?StrongIds $strongIds = null
    ) {
        if (!CalendarDate::isValid($operationDate)) {
            throw new \InvalidArgumentException('invalid_date');
        }
        Money::assertInRange($amountMinor);
        $this->id = $id;
        $this->entity = $entity;
        $this->accountId = $accountId;
        $this->currency = $currency;
        $this->amountMinor = $amountMinor;
        $this->operationDate = $operationDate;
        $this->reconciled = $reconciled;
        $this->statementNumber = $statementNumber;
        $this->strongIds = $strongIds ?? new StrongIds(null);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id'              => $this->id,
            'entity'          => $this->entity,
            'accountId'       => $this->accountId,
            'currency'        => $this->currency,
            'amountMinor'     => $this->amountMinor,
            'operationDate'   => $this->operationDate,
            'reconciled'      => $this->reconciled,
            'statementNumber' => $this->statementNumber,
            'strongIds'       => $this->strongIds->toArray(),
        ];
    }
}
