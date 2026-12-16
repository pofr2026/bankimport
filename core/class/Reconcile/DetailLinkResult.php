<?php

namespace BankImport\Reconcile;

require_once __DIR__ . '/ImmutableProperties.php';
require_once __DIR__ . '/CanonicalStatement.php';

/**
 * Wynik CamtDetailLinker::link() (docs/specs/tryb-uzgadniaj.md §12.4). Każdy wpis awiza
 * trafia do dokładnie jednej z list `linked`, `unlinked`, `conflicts`.
 *
 * @property-read list<CanonicalStatement> $statements wyciągi camt.053 w kolejności wejścia;
 *                wpisy bez szczegółów, do których jednoznacznie trafiło awizo, mają jego szczegóły
 * @property-read list<array{notificationId: string, notificationEntryIndex: int, statementId: string, entryIndex: int, detailCount: int}> $linked
 * @property-read list<array{notificationId: string, notificationEntryIndex: int, reason: string}> $unlinked awiza niedopięte
 * @property-read list<array{type: string, notificationId: string, notificationEntryIndex: int, statementId: string, entryIndex: int}> $conflicts
 */
final class DetailLinkResult
{
    use ImmutableProperties;

    /** @var list<CanonicalStatement> */
    private array $statements;
    /** @var list<array<string, int|string>> */
    private array $linked;
    /** @var list<array<string, int|string>> */
    private array $unlinked;
    /** @var list<array<string, int|string>> */
    private array $conflicts;

    /**
     * @param list<CanonicalStatement>        $statements
     * @param list<array<string, int|string>> $linked
     * @param list<array<string, int|string>> $unlinked
     * @param list<array<string, int|string>> $conflicts
     */
    public function __construct(array $statements, array $linked, array $unlinked, array $conflicts)
    {
        $this->statements = array_values($statements);
        $this->linked = array_values($linked);
        $this->unlinked = array_values($unlinked);
        $this->conflicts = array_values($conflicts);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'statements' => array_map(static fn(CanonicalStatement $statement): array => $statement->toArray(), $this->statements),
            'linked'     => $this->linked,
            'unlinked'   => $this->unlinked,
            'conflicts'  => $this->conflicts,
        ];
    }
}
