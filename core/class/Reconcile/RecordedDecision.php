<?php

namespace BankImport\Reconcile;

require_once __DIR__ . '/ImmutableProperties.php';
require_once __DIR__ . '/CalendarDate.php';
require_once __DIR__ . '/PriorAssignment.php';
require_once __DIR__ . '/ReconcileEngine.php';

/**
 * Obowiązująca decyzja tak, jak zapisano ją w rejestrze (docs/specs/tryb-uzgadniaj.md §30.1;
 * W-5 B): strona banku jako tożsamość z wersją przepisu, współrzędne źródła i migawka, strona
 * Dolibarra jako linie z migawką. BankPositions przekłada ją na przypisania silnika.
 *
 * Współrzędne: `file` (klucz pliku w zakresie przeliczenia; w kleju identyfikator dowodu),
 * `statementIndex` (pozycja wyciągu w pliku), `entryIndex` (CanonicalEntry::entryIndex),
 * `detailIndex` (CanonicalDetail::detailIndex; null dla wpisu). Migawka: poziom, kwota, waluta,
 * data księgowania, a dla szczegółu skrót jego treści (`detailHash`, BankPositions::detailHash()),
 * bo kwota szczegółu w paczce równych kwot nie wskazuje płatnika.
 *
 * @property-read int    $decisionId
 * @property-read string $type       jedna z PriorAssignment::TYPES
 * @property-read list<array{identity: string, recipe: string, level: string, file: int, statementIndex: int,
 *                entryIndex: int, detailIndex: ?int, amountMinor: int, currency: string, bookingDate: string,
 *                detailHash: ?string}> $bankItems
 * @property-read list<array{id: int, amountMinorSnapshot: int, operationDateSnapshot: string}> $ledgerLines
 */
final class RecordedDecision
{
    use ImmutableProperties;

    public const LEVEL_ENTRY = ReconcileEngine::LEVEL_ENTRY;
    public const LEVEL_DETAIL = ReconcileEngine::LEVEL_DETAIL;

    public const INVALID = 'invalid_recorded_decision';

    private int $decisionId;
    private string $type;
    private array $bankItems;
    private array $ledgerLines;

    /**
     * @param list<array<string, mixed>> $bankItems
     * @param list<array{id: int, amountMinorSnapshot: int, operationDateSnapshot: string}> $ledgerLines
     * @throws \InvalidArgumentException INVALID
     */
    public function __construct(int $decisionId, string $type, array $bankItems, array $ledgerLines)
    {
        if (!in_array($type, PriorAssignment::TYPES, true) || $bankItems === []) {
            throw new \InvalidArgumentException(self::INVALID);
        }
        $items = [];
        foreach ($bankItems as $item) {
            $items[] = self::item($item);
        }
        try {
            // Ten sam kształt migawki linii co w PriorAssignment; jedna kontrola.
            $lines = (new PriorAssignment($decisionId, $type, '', $ledgerLines))->ledgerLines;
        } catch (\InvalidArgumentException $e) {
            throw new \InvalidArgumentException(self::INVALID);
        }
        $this->decisionId = $decisionId;
        $this->type = $type;
        $this->bankItems = $items;
        $this->ledgerLines = $lines;
    }

    /** @return list<int> */
    public function ledgerLineIds(): array
    {
        return array_column($this->ledgerLines, 'id');
    }

    /**
     * @param mixed $item
     * @return array<string, mixed>
     */
    private static function item($item): array
    {
        $ints = ['file', 'statementIndex', 'entryIndex', 'amountMinor'];
        $valid = is_array($item)
            && is_string($item['identity'] ?? null) && is_string($item['recipe'] ?? null) && is_string($item['currency'] ?? null)
            && in_array($item['level'] ?? null, [self::LEVEL_ENTRY, self::LEVEL_DETAIL], true)
            && is_string($item['bookingDate'] ?? null) && CalendarDate::isValid($item['bookingDate'])
            && count(array_filter($ints, static fn(string $key): bool => is_int($item[$key] ?? null))) === count($ints);
        if ($valid) {
            $detail = $item['level'] === self::LEVEL_DETAIL;
            $valid = $detail
                ? is_int($item['detailIndex'] ?? null) && is_string($item['detailHash'] ?? null)
                : ($item['detailIndex'] ?? null) === null && ($item['detailHash'] ?? null) === null;
        }
        if (!$valid) {
            throw new \InvalidArgumentException(self::INVALID);
        }
        return [
            'identity'       => $item['identity'],
            'recipe'         => $item['recipe'],
            'level'          => $item['level'],
            'file'           => $item['file'],
            'statementIndex' => $item['statementIndex'],
            'entryIndex'     => $item['entryIndex'],
            'detailIndex'    => $item['detailIndex'] ?? null,
            'amountMinor'    => $item['amountMinor'],
            'currency'       => $item['currency'],
            'bookingDate'    => $item['bookingDate'],
            'detailHash'     => $item['detailHash'] ?? null,
        ];
    }
}
