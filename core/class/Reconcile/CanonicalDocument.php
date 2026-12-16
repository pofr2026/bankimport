<?php

namespace BankImport\Reconcile;

require_once __DIR__ . '/ImmutableProperties.php';
require_once __DIR__ . '/CanonicalStatement.php';

/**
 * Jeden plik camt w modelu kanonicznym (docs/specs/tryb-uzgadniaj.md §12.2).
 *
 * @property-read string  $messageType      TYPE_STATEMENT albo TYPE_NOTIFICATION
 * @property-read string  $version          '04' albo '08'
 * @property-read ?string $messageId
 * @property-read ?string $creationDateTime tekst z pliku, bez interpretacji
 * @property-read list<CanonicalStatement> $statements w kolejności z pliku
 */
final class CanonicalDocument
{
    use ImmutableProperties;

    public const TYPE_STATEMENT    = 'camt.053';
    public const TYPE_NOTIFICATION = 'camt.054';

    private string $messageType;
    private string $version;
    private ?string $messageId;
    private ?string $creationDateTime;
    /** @var list<CanonicalStatement> */
    private array $statements;

    /** @param list<CanonicalStatement> $statements */
    public function __construct(
        string $messageType,
        string $version,
        ?string $messageId,
        ?string $creationDateTime,
        array $statements
    ) {
        $this->messageType = $messageType;
        $this->version = $version;
        $this->messageId = $messageId;
        $this->creationDateTime = $creationDateTime;
        $this->statements = array_values($statements);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'messageType'      => $this->messageType,
            'version'          => $this->version,
            'messageId'        => $this->messageId,
            'creationDateTime' => $this->creationDateTime,
            'statements'       => array_map(static fn(CanonicalStatement $statement): array => $statement->toArray(), $this->statements),
        ];
    }
}
