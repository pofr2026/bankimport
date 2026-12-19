<?php

namespace BankImport\Reconcile;

require_once __DIR__ . '/ImmutableProperties.php';
require_once __DIR__ . '/MatchRules.php';
require_once __DIR__ . '/MatchResult.php';

/**
 * Wynik jednego przeliczenia ReconcileService (docs/specs/tryb-uzgadniaj.md §28): co z każdym
 * plikiem, kontrole każdego wyciągu i awiza, ciągłość, dopięcie camt.054, użyte reguły i wynik
 * silnika. Odmowa zachowuje wszystko, co policzono przed nią (np. kontrole wyciągów).
 * Bez numerów rachunku (UZG-63).
 *
 * @property-read string  $status     STATUS_COMPUTED albo STATUS_REFUSED
 * @property-read ?string $refusal    kod odmowy; null, gdy policzono
 * @property-read list<array{file: int, messageType: ?string, errors: list<array<string, int|string>>}> $files
 * @property-read list<array{file: int, messageType: string, statementId: string, blocking: bool, checks: list<array<string, mixed>>}> $statements
 * @property-read list<array<string, mixed>> $continuity rekordy StatementChecks::continuity()
 * @property-read ?array{linked: list<array<string, mixed>>, unlinked: list<array<string, mixed>>, conflicts: list<array<string, mixed>>} $link
 * @property-read ?MatchRules  $rules
 * @property-read ?MatchResult $match
 */
final class ReconcileOutcome
{
    use ImmutableProperties;

    public const STATUS_COMPUTED = 'computed';
    public const STATUS_REFUSED  = 'refused';

    private string $status;
    private ?string $refusal;
    private array $files;
    private array $statements;
    private array $continuity;
    private ?array $link;
    private ?MatchRules $rules;
    private ?MatchResult $match;

    public function __construct(
        ?string $refusal,
        array $files,
        array $statements,
        array $continuity,
        ?array $link,
        ?MatchRules $rules,
        ?MatchResult $match
    ) {
        $this->status = $refusal === null ? self::STATUS_COMPUTED : self::STATUS_REFUSED;
        $this->refusal = $refusal;
        $this->files = $files;
        $this->statements = $statements;
        $this->continuity = $continuity;
        $this->link = $link;
        $this->rules = $rules;
        $this->match = $match;
    }

    /** Odmowa przed odczytem plików (rachunek, tryb, konfiguracja sprawdzane przez klej). */
    public static function refused(string $refusal): self
    {
        return new self($refusal, [], [], [], null, null, null);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'status'     => $this->status,
            'refusal'    => $this->refusal,
            'files'      => $this->files,
            'statements' => $this->statements,
            'continuity' => $this->continuity,
            'link'       => $this->link,
            'rules'      => $this->rules === null ? null : $this->rules->toArray(),
            'match'      => $this->match === null ? null : $this->match->toArray(),
        ];
    }
}
