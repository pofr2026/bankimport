<?php

namespace BankImport\Reconcile;

require_once __DIR__ . '/ImmutableProperties.php';
require_once __DIR__ . '/MatchRules.php';
require_once __DIR__ . '/MatchResult.php';
require_once __DIR__ . '/BankPositions.php';
require_once __DIR__ . '/LedgerLine.php';
require_once __DIR__ . '/PriorAssignment.php';

/**
 * Wynik jednego przeliczenia ReconcileService (docs/specs/tryb-uzgadniaj.md §28): co z każdym
 * plikiem, kontrole każdego wyciągu i awiza, ciągłość, dopięcie camt.054, użyte reguły i wynik
 * silnika. Odmowa zachowuje wszystko, co policzono przed nią (np. kontrole wyciągów).
 * Bez numerów rachunku (UZG-63).
 *
 * Pozycje banku ze współrzędnymi, przełożenie każdej podanej decyzji na przypisania silnika i lista
 * decyzji, których nie da się umieścić w przeliczeniu, są dla kleju rejestru decyzji (§30.2, §30.3);
 * linie Dolibarra podane silnikowi są dla kontraktu odczytu (`rappro`, ReadContract, §36). Nie wchodzą
 * do toArray().
 *
 * @property-read string  $status     STATUS_COMPUTED albo STATUS_REFUSED
 * @property-read ?string $refusal    kod odmowy; null, gdy policzono
 * @property-read list<array{file: int, messageType: ?string, errors: list<array<string, int|string>>}> $files
 * @property-read list<array{file: int, messageType: string, statementId: string, blocking: bool, checks: list<array<string, mixed>>}> $statements
 * @property-read list<array<string, mixed>> $continuity rekordy StatementChecks::continuity()
 * @property-read ?array{linked: list<array<string, mixed>>, unlinked: list<array<string, mixed>>, conflicts: list<array<string, mixed>>} $link
 * @property-read ?MatchRules  $rules
 * @property-read ?MatchResult $match
 * @property-read ?BankPositions $positions pozycje banku przeliczenia; null przy odmowie przed dopięciem
 * @property-read list<PriorAssignment> $assignments przełożenie każdej podanej decyzji (także spoza przeliczenia)
 * @property-read list<int> $unplaced decyzje, których żadnej pozycji nie ma w przeliczeniu albo których
 *                pozycji nie da się wskazać jednoznacznie
 * @property-read list<LedgerLine> $ledgerLines linie Dolibarra podane silnikowi; puste, gdy silnik nie liczył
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
    private ?BankPositions $positions;
    private array $assignments;
    private array $unplaced;
    /** @var list<LedgerLine> */
    private array $ledgerLines;

    public function __construct(
        ?string $refusal,
        array $files,
        array $statements,
        array $continuity,
        ?array $link,
        ?MatchRules $rules,
        ?MatchResult $match,
        ?BankPositions $positions = null,
        array $assignments = [],
        array $unplaced = [],
        array $ledgerLines = []
    ) {
        $this->status = $refusal === null ? self::STATUS_COMPUTED : self::STATUS_REFUSED;
        $this->refusal = $refusal;
        $this->files = $files;
        $this->statements = $statements;
        $this->continuity = $continuity;
        $this->link = $link;
        $this->rules = $rules;
        $this->match = $match;
        $this->positions = $positions;
        $this->assignments = $assignments;
        $this->unplaced = $unplaced;
        $this->ledgerLines = array_values($ledgerLines);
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
