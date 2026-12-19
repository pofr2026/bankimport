<?php

namespace BankImport\Reconcile;

require_once __DIR__ . '/ImmutableProperties.php';
require_once __DIR__ . '/CalendarDate.php';

/**
 * Obowiązująca decyzja z rejestru, podana silnikowi przez klej (docs/specs/tryb-uzgadniaj.md
 * §7.6, §12.6). Decyzje cofnięte (`revoke`) klej odfiltrowuje; silnik ich nie widzi.
 * Migawka kwoty i daty każdej linii pozwala wykryć późniejszą zmianę linii (§7.5).
 *
 * Decyzję „kilka pozycji banku z jedną linią” klej podaje jako kilka obiektów z tym samym
 * `decisionId` i tą samą linią.
 *
 * `resolved` = false: klej nie umiał wskazać pozycji banku decyzji jednoznacznie (zapis pod innym
 * przepisem tożsamości, §30.2, 2D-3); silnik zgłasza wtedy `stale_assignment` i niczego z decyzji
 * nie stosuje.
 *
 * @property-read int    $decisionId
 * @property-read string $type         jedna z TYPES
 * @property-read string $bankIdentity tożsamość wpisu albo szczegółu z EntryIdentity
 * @property-read list<array{id: int, amountMinorSnapshot: int, operationDateSnapshot: string}> $ledgerLines
 * @property-read bool   $resolved
 */
final class PriorAssignment
{
    use ImmutableProperties;

    public const TYPE_ACCEPT       = 'accept';
    public const TYPE_REJECT       = 'reject';
    public const TYPE_MANUAL_PAIR  = 'manual_pair';
    public const TYPE_MANUAL_GROUP = 'manual_group';
    public const TYPE_EXPLAINED    = 'explained';

    public const TYPES = [
        self::TYPE_ACCEPT, self::TYPE_REJECT, self::TYPE_MANUAL_PAIR, self::TYPE_MANUAL_GROUP, self::TYPE_EXPLAINED,
    ];

    /** Typy, które wiążą pozycję banku z liniami i zajmują obie strony (R9). */
    public const BINDING_TYPES = [self::TYPE_ACCEPT, self::TYPE_MANUAL_PAIR, self::TYPE_MANUAL_GROUP];

    private int $decisionId;
    private string $type;
    private string $bankIdentity;
    /** @var list<array{id: int, amountMinorSnapshot: int, operationDateSnapshot: string}> */
    private array $ledgerLines;
    private bool $resolved;

    /**
     * @param list<array{id: int, amountMinorSnapshot: int, operationDateSnapshot: string}> $ledgerLines
     * @throws \InvalidArgumentException dla nieznanego typu albo niepełnej migawki linii
     */
    public function __construct(int $decisionId, string $type, string $bankIdentity, array $ledgerLines = [], bool $resolved = true)
    {
        if (!in_array($type, self::TYPES, true)) {
            throw new \InvalidArgumentException('unknown_decision_type');
        }
        $lines = [];
        foreach ($ledgerLines as $line) {
            if (
                !is_array($line) || !is_int($line['id'] ?? null) || !is_int($line['amountMinorSnapshot'] ?? null)
                || !is_string($line['operationDateSnapshot'] ?? null) || !CalendarDate::isValid($line['operationDateSnapshot'])
            ) {
                throw new \InvalidArgumentException('invalid_ledger_line_snapshot');
            }
            $lines[] = [
                'id'                    => $line['id'],
                'amountMinorSnapshot'   => $line['amountMinorSnapshot'],
                'operationDateSnapshot' => $line['operationDateSnapshot'],
            ];
        }
        $this->decisionId = $decisionId;
        $this->type = $type;
        $this->bankIdentity = $bankIdentity;
        $this->ledgerLines = $lines;
        $this->resolved = $resolved;
    }

    public function isBinding(): bool
    {
        return in_array($this->type, self::BINDING_TYPES, true);
    }

    /** @return list<int> */
    public function ledgerLineIds(): array
    {
        return array_column($this->ledgerLines, 'id');
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'decisionId'   => $this->decisionId,
            'type'         => $this->type,
            'bankIdentity' => $this->bankIdentity,
            'ledgerLines'  => $this->ledgerLines,
            'resolved'     => $this->resolved,
        ];
    }
}
