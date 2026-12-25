<?php

namespace BankImport\Reconcile;

require_once __DIR__ . '/CalendarDate.php';
require_once __DIR__ . '/CanonicalHash.php';
require_once __DIR__ . '/EntryIdentity.php';
require_once __DIR__ . '/MatchInput.php';
require_once __DIR__ . '/MatchResult.php';
require_once __DIR__ . '/StrongIds.php';
require_once __DIR__ . '/StatementChecks.php';
require_once __DIR__ . '/ReconciliationBridge.php';

/**
 * Silnik parowania trybu „uzgadniaj” (docs/specs/tryb-uzgadniaj.md §7 do §9, §12.6).
 *
 * Czysta funkcja: ten sam obiekt wejściowy daje ten sam wynik, niezależnie od kolejności
 * list na wejściu. Nie czyta bazy, zegara ani konfiguracji i niczego nie zapisuje; pary
 * są propozycjami, a związek z Dolibarrem utrwala dopiero decyzja człowieka w rejestrze.
 *
 * Stała kolejność działania:
 *  1. pozycje banku z wyciągów (ten sam wpis w nakładających się eksportach to jedna
 *     pozycja) i odrzucenie wykluczonych (R7, R3, kwota zerowa);
 *  2. obowiązujące decyzje z kontrolą migawek linii;
 *  3. przebieg na poziomie wpisu: duplikaty referencji banku, kandydaci R1–R6, konflikty
 *     i sprzeczności identyfikatorów (identyfikator powtórzony tylko zawęża kandydatów),
 *     rozstrzyganie przez silny identyfikator, jednoznaczność w obie strony (R8);
 *  4. ten sam przebieg na poziomie szczegółów dla paczek, które nie znalazły pary jako całość;
 *  5. klasyfikacja pozostałych pozycji i linii, mostek sald.
 *
 * Silnik nigdy nie wybiera „pierwszego z brzegu” i nigdy nie paruje kwot zbliżonych:
 * wszystko, czego nie da się rozstrzygnąć jednoznacznie, zostaje otwarte z nazwanym powodem.
 */
final class ReconcileEngine
{
    public const LEVEL_ENTRY  = 'entry';
    public const LEVEL_DETAIL = 'detail';

    public const BASIS_STRONG_ID  = 'strong_id';
    public const BASIS_ATTRIBUTES = 'attributes';
    public const BASIS_MANUAL     = 'manual';

    public const STATE_PROPOSED  = 'proposed';
    public const STATE_CONFIRMED = 'confirmed';

    public const CONFLICT_ATTRIBUTE_MISMATCH   = 'strong_id_attribute_mismatch';
    public const CONFLICT_DATE_OUTSIDE_WINDOW  = 'strong_id_date_outside_window';
    public const CONFLICT_DUPLICATE_BANK       = 'strong_id_duplicate_bank';
    public const CONFLICT_DUPLICATE_LEDGER     = 'strong_id_duplicate_ledger';
    public const CONFLICT_STALE_ASSIGNMENT     = 'stale_assignment';
    /** Dwie obowiązujące decyzje sięgają po tę samą pozycję albo linię; późniejsza nie jest stosowana. */
    public const CONFLICT_COMPETING_ASSIGNMENT = 'competing_assignment';
    /**
     * Przyczyna `stale_assignment` po stronie Dolibarra (pole `attribute`): linii decyzji nie ma, należy
     * do innego rachunku albo zmieniła kwotę lub datę (§7.5). Tylko taka nieaktualność jest faktem
     * trwałym, który rejestr utrwala unieważnieniem (§30.3); pozostałe przyczyny (`attribute` null:
     * pozycja banku w konflikcie, paczka się nie sumuje, pozycja nierozstrzygnięta) zależą od zakresu
     * przeliczenia i mogą minąć.
     */
    public const STALE_LEDGER_LINE = 'ledger_line';
    /** Ta sama tożsamość w dwóch wyciągach, ale z inną kwotą, datą albo walutą. */
    public const CONFLICT_IDENTITY_MISMATCH    = 'identity_attribute_mismatch';
    /**
     * Konflikty, które opisują decyzję, a nie pozycje: ich pozycje i linie są otwarte i występują jeszcze
     * raz w swojej zwykłej kategorii (MatchResult).
     */
    public const DECISION_CONFLICTS = [self::CONFLICT_STALE_ASSIGNMENT, self::CONFLICT_COMPETING_ASSIGNMENT];

    public const REASON_NOT_BOOKED        = 'not_booked';
    public const REASON_CURRENCY_MISMATCH = 'currency_mismatch';
    public const REASON_ZERO_AMOUNT       = 'zero_amount';
    public const REASON_ENTITY_MISMATCH   = 'entity_mismatch';
    public const REASON_ACCOUNT_MISMATCH  = 'account_mismatch';
    /** Linia sprzed okresu bez pary: należy do wcześniejszego uzgodnienia, nie do braków tego okresu. */
    public const REASON_BEFORE_PERIOD     = 'before_period';

    public const FLAG_STRONG_ID_CONTRADICTION = 'strong_id_contradiction';
    /** Powtórzony identyfikator został bez pary po obu stronach: możliwa nadpłata albo niedopłata raty. */
    public const FLAG_REPEATED_NO_CANDIDATE   = 'strong_id_repeated_no_candidate';
    public const FLAG_BATCH_DETAILS_UNUSABLE  = 'batch_details_unusable';
    public const FLAG_EXPLAINED               = 'explained';

    public const BATCH_COMPLETE = 'batch_complete';
    public const BATCH_PARTIAL  = 'batch_partial';

    public const ATTRIBUTE_SIGN   = 'sign';
    public const ATTRIBUTE_AMOUNT = 'amount';

    /** Powód wykluczenia linii → nazwa atrybutu w konflikcie silnego identyfikatora. */
    private const FOREIGN_LINE_ATTRIBUTES = [
        self::REASON_ENTITY_MISMATCH   => 'entity',
        self::REASON_ACCOUNT_MISMATCH  => 'account',
        self::REASON_CURRENCY_MISMATCH => 'currency',
    ];

    /** Kategorie, w których pozycja albo linia przestaje być otwarta. */
    private const SETTLED_PAIR      = 'pair';
    private const SETTLED_AMBIGUOUS = 'ambiguous';
    private const SETTLED_CONFLICT  = 'conflict';
    private const SETTLED_EXCLUDED  = 'excluded';
    /** Wpis zastąpiony w wyniku przez swoje szczegóły. */
    private const SETTLED_EXPANDED  = 'expanded';
    /** Linia związana decyzją z pozycją banku spoza wczytanych wyciągów. */
    private const SETTLED_ELSEWHERE = 'elsewhere';

    /** Miejsce w kolejności wyniku dla tożsamości, której nie ma wśród wczytanych pozycji. */
    private const ORDER_UNKNOWN = [PHP_INT_MAX, 0, 0];

    private MatchInput $input;
    private string $accountKey;

    /**
     * Pozycje banku według tożsamości: wpisy oraz szczegóły wpisów rozwiniętych.
     *
     * @var array<string, array{identity: string, level: string, order: array{0: int, 1: int, 2: int, 3: string},
     *            amountMinor: int, currency: string, bookingDate: string, strongIds: StrongIds,
     *            entryIdentity: ?string, entry: ?CanonicalEntry}>
     */
    private array $positions = [];
    /** @var array<int, LedgerLine> linie według identyfikatora, rosnąco */
    private array $lines = [];
    /** @var array<int, string> linie innego podmiotu, rachunku albo waluty: identyfikator → powód */
    private array $foreignLines = [];
    /** @var array<string, string> tożsamość → kategoria SETTLED_* */
    private array $bankSettled = [];
    /** @var array<int, string> identyfikator linii → kategoria SETTLED_* */
    private array $lineSettled = [];
    /** @var array<string, array<string, true>> */
    private array $bankFlags = [];
    /** @var array<int, array<string, true>> */
    private array $lineFlags = [];
    /** @var array<string, array<int, true>> pary odrzucone decyzją `reject`: tożsamość → linie */
    private array $rejected = [];
    /** @var array<string, array{0: string, 1: int}> tożsamość szczegółu → [tożsamość wpisu, miejsce szczegółu na liście] */
    private array $detailOwners = [];
    /** @var array<string, array<int, string>> tożsamość wpisu z paczką → [miejsce szczegółu na liście → tożsamość] */
    private array $detailsOf = [];
    /** @var array<string, list<string>> tożsamość rozwiniętego wpisu → tożsamości jego szczegółów */
    private array $expanded = [];
    /** @var list<array{bank: list<string>, lines: list<int>}> strony każdej pary i grupy, do mostka */
    private array $pairGroups = [];
    /** @var array<string, int> */
    private array $dayNumbers = [];
    private ?CanonicalStatement $lastStatement = null;

    private array $pairs = [];
    private array $ambiguous = [];
    private array $conflicts = [];
    private array $excluded = [];
    private array $batches = [];

    private function __construct(MatchInput $input)
    {
        $this->input = $input;
        $this->accountKey = (string) $input->accountId;
    }

    public static function match(MatchInput $input): MatchResult
    {
        return (new self($input))->run();
    }

    private function run(): MatchResult
    {
        $this->collectPositions();
        $this->collectLines();
        $this->applyAssignments();
        $this->pass($this->openPositions(self::LEVEL_ENTRY));
        $this->detailPass();
        return $this->result();
    }

    // --- 1. Pozycje banku i linie -------------------------------------------------------

    private function collectPositions(): void
    {
        // Klucz (ze skrótem całej treści) liczony raz na wyciąg, nie przy każdym porównaniu sortowania.
        $keys = array_map([self::class, 'statementKey'], $this->input->statements);
        asort($keys);

        foreach (array_keys($keys) as $statementOrder => $index) {
            $statement = $this->input->statements[$index];
            if ($statement->accountCurrency === $this->input->accountCurrency) {
                $this->lastStatement = $statement;
            }
            $identities = EntryIdentity::forStatement($this->accountKey, $statement);
            foreach ($statement->entries as $position => $entry) {
                $identity = $identities[$position]['entry'];
                if (isset($this->positions[$identity])) {
                    $this->sameEntryAgain($identity, $entry);
                    continue;
                }
                $this->positions[$identity] = [
                    'identity'      => $identity,
                    'level'         => self::LEVEL_ENTRY,
                    'order'         => [$statementOrder, $entry->entryIndex, -1, $identity],
                    'amountMinor'   => $entry->amountMinor,
                    'currency'      => $entry->currency,
                    'bookingDate'   => $entry->bookingDate,
                    'strongIds'     => self::entryStrongIds($entry),
                    'entryIdentity' => null,
                    'entry'         => $entry,
                ];
                $reason = $this->exclusionReason($entry);
                if ($reason !== null) {
                    $this->bankSettled[$identity] = self::SETTLED_EXCLUDED;
                    $this->excluded[] = ['bankIdentity' => $identity, 'level' => self::LEVEL_ENTRY, 'ledgerLineId' => null, 'reason' => $reason];
                    continue;
                }
                if (count($entry->details) > 1) {
                    foreach ($identities[$position]['details'] as $detailPosition => $detailIdentity) {
                        $this->detailOwners[$detailIdentity] = [$identity, $detailPosition];
                        $this->detailsOf[$identity][$detailPosition] = $detailIdentity;
                    }
                }
            }
        }
    }

    /**
     * Stały klucz porządkowy wyciągu: okres, numer kolejny, identyfikator i na końcu skrót
     * treści, żeby kolejność nie zależała od kolejności wejścia nawet dla wyciągów
     * nierozróżnialnych po nagłówku.
     *
     * @return list<int|string>
     */
    private static function statementKey(CanonicalStatement $statement): array
    {
        return [
            (string) $statement->dateFrom,
            (string) $statement->dateTo,
            (int) $statement->electronicSeqNb,
            (string) $statement->electronicSeqNb,
            $statement->statementId,
            CanonicalHash::of($statement->toArray()),
        ];
    }

    /**
     * Ten sam wpis w drugim, nakładającym się eksporcie nie jest duplikatem: ma jedną
     * tożsamość i dwa dowody (§7.4). Jeśli jednak pod tą samą tożsamością przyszła inna
     * kwota, data albo waluta, niczego nie scalamy po cichu.
     */
    private function sameEntryAgain(string $identity, CanonicalEntry $entry): void
    {
        $known = $this->positions[$identity];
        $same = $known['amountMinor'] === $entry->amountMinor
            && $known['bookingDate'] === $entry->bookingDate
            && $known['currency'] === $entry->currency;
        if (!$same && !isset($this->bankSettled[$identity])) {
            $this->bankSettled[$identity] = self::SETTLED_CONFLICT;
            $this->conflicts[] = self::conflict(self::CONFLICT_IDENTITY_MISMATCH, [$identity], []);
        }
    }

    /**
     * Silne identyfikatory wpisu jako całości. Wpis z jednym szczegółem jest traktowany
     * jak wpis bez paczki: identyfikatory szczegółu są identyfikatorami wpisu (§9.2).
     */
    private static function entryStrongIds(CanonicalEntry $entry): StrongIds
    {
        if (count($entry->details) !== 1) {
            return new StrongIds($entry->acctSvcrRef);
        }
        $detail = $entry->details[0];
        return new StrongIds($entry->acctSvcrRef ?? $detail->acctSvcrRef, [$detail->structuredRef], [$detail->endToEndId]);
    }

    private function exclusionReason(CanonicalEntry $entry): ?string
    {
        return self::entryExclusion($entry, $this->input->accountCurrency);
    }

    /**
     * Powód wykluczenia wpisu z parowania (R7, R3, kwota zerowa) albo null. Jedna reguła dla silnika
     * i dla BankPositions: szczegóły wpisu wykluczonego nie są pozycjami.
     */
    public static function entryExclusion(CanonicalEntry $entry, string $accountCurrency): ?string
    {
        if (!$entry->isBooked()) {
            return self::REASON_NOT_BOOKED;
        }
        if ($entry->currency !== $accountCurrency) {
            return self::REASON_CURRENCY_MISMATCH;
        }
        return $entry->amountMinor === 0 ? self::REASON_ZERO_AMOUNT : null;
    }

    private function collectLines(): void
    {
        $lines = $this->input->ledgerLines;
        usort($lines, static fn(LedgerLine $a, LedgerLine $b): int => $a->id <=> $b->id);

        foreach ($lines as $line) {
            $this->lines[$line->id] = $line;
            if ($line->entity !== $this->input->entity) {
                $this->foreignLines[$line->id] = self::REASON_ENTITY_MISMATCH;
            } elseif ($line->accountId !== $this->input->accountId) {
                $this->foreignLines[$line->id] = self::REASON_ACCOUNT_MISMATCH;
            } elseif ($line->currency !== $this->input->accountCurrency) {
                $this->foreignLines[$line->id] = self::REASON_CURRENCY_MISMATCH;
            } elseif ($line->amountMinor === 0) {
                $this->lineSettled[$line->id] = self::SETTLED_EXCLUDED;
                $this->excluded[] = ['bankIdentity' => null, 'level' => null, 'ledgerLineId' => $line->id, 'reason' => self::REASON_ZERO_AMOUNT];
            }
        }
    }

    // --- 2. Obowiązujące decyzje --------------------------------------------------------

    private function applyAssignments(): void
    {
        $decisions = [];
        foreach ($this->input->assignments as $assignment) {
            $decisions[$assignment->decisionId][] = $assignment;
        }
        ksort($decisions);

        foreach ($decisions as $decisionId => $parts) {
            $identities = [];
            $snapshots = [];
            $type = $parts[0]->type;
            $consistent = true;
            foreach ($parts as $part) {
                $identities[$part->bankIdentity] = $part->bankIdentity;
                // Pozycji nie wskazano jednoznacznie (§30.2): decyzja jak niespójna, nic się z niej nie stosuje.
                $consistent = $consistent && $part->type === $type && $part->resolved;
                foreach ($part->ledgerLines as $line) {
                    $consistent = $consistent && ($snapshots[$line['id']] ?? $line) === $line;
                    $snapshots[$line['id']] = $line;
                }
            }
            $identities = $this->orderedIdentities(array_values($identities));
            ksort($snapshots);

            if (!$consistent) {
                // Części jednej decyzji różnią się typem albo migawką tej samej linii: rejestr jest
                // niespójny, więc decyzja nie obowiązuje w wyniku i niczego się z niej nie stosuje.
                $this->conflicts[] = self::conflict(self::CONFLICT_STALE_ASSIGNMENT, $identities, array_keys($snapshots), null, null, $decisionId);
            } elseif ($type === PriorAssignment::TYPE_REJECT) {
                foreach ($identities as $identity) {
                    foreach (array_keys($snapshots) as $lineId) {
                        $this->rejected[$identity][$lineId] = true;
                    }
                }
            } elseif ($type === PriorAssignment::TYPE_EXPLAINED) {
                foreach ($identities as $identity) {
                    $this->bankFlags[$identity][self::FLAG_EXPLAINED] = true;
                }
            } else {
                $this->applyBinding($decisionId, $type, $identities, $snapshots);
            }
        }
    }

    /**
     * Decyzja wiążąca pozycje banku z liniami (accept, manual_pair, manual_group) wraca
     * jako para `confirmed`, o ile nadal jest prawdziwa. Zanim cokolwiek zmieni, przechodzi
     * wszystkie kontrole; decyzja, która ich nie przechodzi, nie obowiązuje w wyniku,
     * a jej pozycje i linie zostają otwarte (§7.4 `stale_assignment`).
     *
     * @param list<string> $identities
     * @param array<int, array{id: int, amountMinorSnapshot: int, operationDateSnapshot: string}> $snapshots
     */
    private function applyBinding(int $decisionId, string $type, array $identities, array $snapshots): void
    {
        $lineIds = array_keys($snapshots);
        $stale = self::conflict(self::CONFLICT_STALE_ASSIGNMENT, $identities, $lineIds, null, null, $decisionId);

        // Migawka: linii nie ma, należy do innego rachunku albo zmieniła kwotę lub datę (§7.5).
        $lineSum = 0;
        foreach ($snapshots as $lineId => $snapshot) {
            $line = $this->lines[$lineId] ?? null;
            if (
                $line === null || isset($this->foreignLines[$lineId])
                || $line->amountMinor !== $snapshot['amountMinorSnapshot']
                || $line->operationDate !== $snapshot['operationDateSnapshot']
            ) {
                $this->conflicts[] = self::conflict(self::CONFLICT_STALE_ASSIGNMENT, $identities, $lineIds, self::STALE_LEDGER_LINE, null, $decisionId);
                return;
            }
            $lineSum += $line->amountMinor;
        }
        // Decyzja bez linii albo łącząca wiele pozycji z wieloma liniami nie jest żadnym
        // z dozwolonych kształtów (§7.6).
        if ($lineIds === [] || (count($identities) > 1 && count($lineIds) > 1)) {
            $this->conflicts[] = $stale;
            return;
        }

        $known = [];
        $bankSum = 0;
        $problem = null;
        foreach ($identities as $identity) {
            $amount = $this->bindableAmount($identity, $problem);
            if ($amount === null) {
                continue;
            }
            $known[] = $identity;
            $bankSum += $amount;
        }
        foreach ($lineIds as $lineId) {
            // Na tym etapie zamknięta jest tylko linia o kwocie zerowej albo zajęta wcześniejszą decyzją.
            if (isset($this->lineSettled[$lineId])) {
                $problem = $problem ?? ($this->lineSettled[$lineId] === self::SETTLED_EXCLUDED
                    ? self::CONFLICT_STALE_ASSIGNMENT
                    : self::CONFLICT_COMPETING_ASSIGNMENT);
            }
        }
        if ($problem !== null) {
            $this->conflicts[] = self::conflict($problem, $identities, $lineIds, null, null, $decisionId);
            return;
        }
        if ($known === []) {
            // Pozycja banku spoza wczytanych wyciągów: linia jest zajęta (R9), ale to nie
            // jest para tego przeliczenia.
            foreach ($lineIds as $lineId) {
                $this->lineSettled[$lineId] = self::SETTLED_ELSEWHERE;
            }
            return;
        }
        // Sumy da się porównać tylko wtedy, gdy wszystkie pozycje decyzji są wczytane.
        if (count($known) === count($identities) && $bankSum !== $lineSum) {
            $this->conflicts[] = $stale;
            return;
        }

        foreach ($known as $identity) {
            if (isset($this->detailOwners[$identity])) {
                $this->expand($this->detailOwners[$identity][0]);
            }
        }
        $basis = self::BASIS_MANUAL;
        $strongIdType = null;
        if ($type === PriorAssignment::TYPE_ACCEPT) {
            [$relation, $kind] = StrongIds::relation($this->positions[$known[0]]['strongIds'], $this->lines[$lineIds[0]]->strongIds);
            $strongIdType = $relation === StrongIds::RELATION_MATCH ? $kind : null;
            $basis = $strongIdType === null ? self::BASIS_ATTRIBUTES : self::BASIS_STRONG_ID;
        }
        $this->addPairs($known, $lineIds, $basis, self::STATE_CONFIRMED, $strongIdType, $decisionId);
    }

    /**
     * Kwota pozycji, którą decyzja może związać; null dla tożsamości spoza wczytanych
     * wyciągów. W $problem zostawia typ konfliktu, gdy pozycji nie da się związać: zajęta
     * wcześniejszą decyzją (`competing_assignment`) albo nie do użycia, bo wykluczona,
     * sprzeczna między eksportami lub jej paczka się nie sumuje (`stale_assignment`).
     */
    private function bindableAmount(string $identity, ?string &$problem): ?int
    {
        // Przed przebiegami zamknięcie inne niż wykluczenie i konflikt tożsamości pochodzi z wcześniejszej decyzji.
        $unusable = [self::SETTLED_EXCLUDED, self::SETTLED_CONFLICT];
        $problemOf = static fn(?string $settled): ?string => $settled === null
            ? null
            : (in_array($settled, $unusable, true) ? self::CONFLICT_STALE_ASSIGNMENT : self::CONFLICT_COMPETING_ASSIGNMENT);

        if (isset($this->positions[$identity])) {
            $problem = $problem ?? $problemOf($this->bankSettled[$identity] ?? null);
            return $this->positions[$identity]['amountMinor'];
        }
        if (!isset($this->detailOwners[$identity])) {
            return null;
        }
        [$entryIdentity, $detailIndex] = $this->detailOwners[$identity];
        $entry = $this->positions[$entryIdentity]['entry'];
        $detail = $entry->details[$detailIndex];
        if (StatementChecks::detailSumStatus($entry) !== StatementChecks::STATUS_OK || $detail->amountMinor === 0) {
            $problem = $problem ?? self::CONFLICT_STALE_ASSIGNMENT;
        }
        // Szczegół paczki już rozwiniętej jest pozycją i trafia w gałąź wyżej; tu paczka jest jeszcze wpisem.
        $problem = $problem ?? $problemOf($this->bankSettled[$entryIdentity] ?? null);
        return (int) $detail->amountMinor;
    }

    // --- 3. Przebieg parowania (wspólny dla wpisów i szczegółów) ------------------------

    /** @param list<string> $identities otwarte pozycje banku jednego poziomu */
    private function pass(array $identities): void
    {
        $this->barDuplicateBankIds($identities);
        $this->barDuplicateLedgerIds();
        $repeated = $this->repeatedIds($identities);
        [$candidates, $plainLinks] = $this->candidates($identities, $repeated);
        $candidates = $this->pairByStrongId($candidates);
        $this->pairOrGroup($candidates, $plainLinks);
        $this->flagRepeatedLeftOpen($identities, $repeated);
    }

    /**
     * Ta sama referencja banku na dwóch różnych pozycjach banku: żadna z nich nie paruje
     * się ani przez identyfikator, ani przez atrybuty (§7.4).
     *
     * @param list<string> $identities
     */
    private function barDuplicateBankIds(array $identities): void
    {
        foreach (self::duplicateGroups($this->bankCarriers($identities)) as [$kind, $group]) {
            foreach ($group as $identity) {
                $this->bankSettled[$identity] = self::SETTLED_CONFLICT;
            }
            $this->conflicts[] = self::conflict(self::CONFLICT_DUPLICATE_BANK, $group, [], $kind);
        }
    }

    /** Ta sama referencja banku na dwóch liniach Dolibarra (§7.4). */
    private function barDuplicateLedgerIds(): void
    {
        foreach (self::duplicateGroups($this->ledgerCarriers()) as [$kind, $group]) {
            foreach ($group as $lineId) {
                $this->lineSettled[$lineId] = self::SETTLED_CONFLICT;
            }
            $this->conflicts[] = self::conflict(self::CONFLICT_DUPLICATE_LEDGER, [], $group, $kind);
        }
    }

    /**
     * Otwarte pozycje banku przebiegu z ich identyfikatorami, w kolejności wyniku.
     *
     * @param list<string> $identities
     * @return array<string, StrongIds>
     */
    private function bankCarriers(array $identities): array
    {
        $carriers = [];
        foreach ($identities as $identity) {
            if (!isset($this->bankSettled[$identity])) {
                $carriers[$identity] = $this->positions[$identity]['strongIds'];
            }
        }
        return $carriers;
    }

    /**
     * Otwarte linie tego rachunku z ich identyfikatorami, rosnąco.
     *
     * @return array<int, StrongIds>
     */
    private function ledgerCarriers(): array
    {
        $carriers = [];
        foreach ($this->lines as $lineId => $line) {
            if (!isset($this->lineSettled[$lineId]) && !isset($this->foreignLines[$lineId])) {
                $carriers[$lineId] = $line->strongIds;
            }
        }
        return $carriers;
    }

    /**
     * Identyfikatory rodzajów powtarzalnych, które niesie więcej niż jedna otwarta pozycja
     * banku przebiegu albo więcej niż jedna otwarta linia. Taki identyfikator nie wskazuje
     * jednej operacji: nadal zawęża kandydatów (zgodność i sprzeczność), ale jego zgodność
     * przy niezgodnym atrybucie nie jest konfliktem (§7.4, decyzja P13).
     *
     * @param list<string> $identities
     * @return array<string, true> zbiór kluczy `StrongIds::key()`
     */
    private function repeatedIds(array $identities): array
    {
        $repeated = [];
        foreach ([$this->bankCarriers($identities), $this->ledgerCarriers()] as $side) {
            $seen = [];
            foreach ($side as $ids) {
                foreach (self::repeatableKeys($ids) as $key) {
                    if (isset($seen[$key])) {
                        $repeated[$key] = true;
                    }
                    $seen[$key] = true;
                }
            }
        }
        return $repeated;
    }

    /** @return list<string> klucze `StrongIds::key()` wartości rodzajów powtarzalnych */
    private static function repeatableKeys(StrongIds $ids): array
    {
        $keys = [];
        foreach (StrongIds::REPEATABLE_KINDS as $kind) {
            foreach ($ids->values($kind) as $value) {
                $keys[] = StrongIds::key($kind, $value);
            }
        }
        return $keys;
    }

    /**
     * Identyfikator powtórzony nie daje konfliktu niezgodności, więc nadpłacona rata i jej
     * linia trafiłyby do braków bez śladu związku. Gdy po przebiegu ten sam powtórzony
     * identyfikator zostaje otwarty po obu stronach, obie dostają oznaczenie; sama linia
     * następnego miesiąca albo sam wpis bez linii oznaczenia nie dostają.
     *
     * @param list<string>        $identities
     * @param array<string, true> $repeated
     */
    private function flagRepeatedLeftOpen(array $identities, array $repeated): void
    {
        if ($repeated === []) {
            return;
        }
        $openKeys = static function (array $carriers) use ($repeated): array {
            $byCarrier = [];
            foreach ($carriers as $carrier => $ids) {
                $byCarrier[$carrier] = array_intersect_key(array_flip(self::repeatableKeys($ids)), $repeated);
            }
            return $byCarrier;
        };
        $bank = $openKeys($this->bankCarriers($identities));
        $ledger = $openKeys($this->ledgerCarriers());
        $onBothSides = array_intersect_key(array_merge([], ...array_values($bank)), array_merge([], ...array_values($ledger)));

        foreach ($bank as $identity => $keys) {
            if (array_intersect_key($keys, $onBothSides) !== []) {
                $this->bankFlags[$identity][self::FLAG_REPEATED_NO_CANDIDATE] = true;
            }
        }
        foreach ($ledger as $lineId => $keys) {
            if (array_intersect_key($keys, $onBothSides) !== []) {
                $this->lineFlags[$lineId][self::FLAG_REPEATED_NO_CANDIDATE] = true;
            }
        }
    }

    /**
     * Grupy nośników, które dzielą co najmniej jedną wartość rodzaju niepowtarzalnego.
     * Nośniki połączone łańcuchem wspólnych identyfikatorów tworzą jedną grupę, żeby każdy
     * trafił do dokładnie jednego konfliktu.
     *
     * @param array<int|string, StrongIds> $carriers w kolejności wyniku
     * @return list<array{0: string, 1: list<int|string>}> [rodzaj o najwyższym pierwszeństwie, nośniki]
     */
    private static function duplicateGroups(array $carriers): array
    {
        $edges = [];
        $kindOf = [];
        foreach (StrongIds::UNIQUE_KINDS as $kind) {
            $byValue = [];
            foreach ($carriers as $key => $ids) {
                foreach ($ids->values($kind) as $value) {
                    $byValue[$value][] = $key;
                }
            }
            foreach ($byValue as $keys) {
                for ($i = 1, $n = count($keys); $i < $n; $i++) {
                    $edges[] = [$keys[0], $keys[$i]];
                    $kindOf[$keys[0]] = $kindOf[$keys[0]] ?? $kind;
                    $kindOf[$keys[$i]] = $kindOf[$keys[$i]] ?? $kind;
                }
            }
        }
        $groups = [];
        foreach (self::components(array_keys($carriers), $edges) as $component) {
            if (count($component) > 1) {
                $kinds = array_map(static fn($key): string => $kindOf[$key], $component);
                $groups[] = [self::firstByPriority($kinds), $component];
            }
        }
        return $groups;
    }

    /** @param list<string> $kinds */
    private static function firstByPriority(array $kinds): string
    {
        foreach (StrongIds::KINDS_BY_PRIORITY as $kind) {
            if (in_array($kind, $kinds, true)) {
                return $kind;
            }
        }
        return StrongIds::KINDS_BY_PRIORITY[0];
    }

    /**
     * Kandydaci: pary (pozycja, linia) spełniające R1–R6. Linie innego podmiotu, rachunku
     * i waluty (R1–R3) oraz wpisy niezaksięgowane (R7) nie dochodzą tu w ogóle.
     *
     * Zgodny silny identyfikator nigdy nie uchyla warunków: przy niezgodnym atrybucie
     * daje konflikt, a obie strony przestają być kandydatami dla kogokolwiek (§7.4).
     * Wyjątkiem jest identyfikator powtórzony (`repeatedIds()`): tam niezgodny atrybut
     * oznacza po prostu inną ratę albo inny miesiąc, więc linia nie jest kandydatem.
     *
     * Linia bez identyfikatorów o tej samej kwocie i z dniem w oknie jest kandydatem zawsze, poza parą
     * odrzuconą. Takie linie nie są rozwijane w pary: pozycja dostaje połączenia z całymi dniami, więc
     * wiele równych wpłat jednego dnia zajmuje pamięć liniowo, nie z kwadratem ich liczby (WY-6). Tylko
     * pozycja z odrzuconą linią danego dnia ma z pozostałymi liniami tego dnia zwykłe pary.
     *
     * @param list<string>        $identities
     * @param array<string, true> $repeated   wynik `repeatedIds()`
     * @return array{0: list<array{bank: string, line: int, strong: ?string}>, 1: array<string, array<string, list<int>>>}
     *         [pary, tożsamość → klucz dnia "kwota|dzień" → wszystkie linie bez identyfikatorów tego dnia]
     */
    private function candidates(array $identities, array $repeated): array
    {
        $candidates = [];
        $plainLinks = [];
        $found = [];
        [$plain, $identified, $byStrongId] = $this->lineIndex();
        foreach ($identities as $identity) {
            if (isset($this->bankSettled[$identity])) {
                continue;
            }
            $position = $this->positions[$identity];
            $rejected = $this->rejected[$identity] ?? [];
            foreach ($this->daysInWindow($plain[$position['amountMinor']] ?? [], $position['bookingDate']) as $day => $lineIds) {
                $allowed = array_diff($lineIds, array_keys($rejected));
                if (count($allowed) === count($lineIds)) {
                    $plainLinks[$identity][$position['amountMinor'] . '|' . $day] = $lineIds;
                    continue;
                }
                foreach ($allowed as $lineId) {
                    $candidates[] = ['bank' => $identity, 'line' => $lineId, 'strong' => null];
                }
            }
            foreach ($this->linesWorthComparing($position, $identified, $byStrongId, $repeated) as $lineId) {
                $line = $this->lines[$lineId];
                if (isset($rejected[$lineId])) {
                    continue;
                }
                [$relation, $kind] = StrongIds::relation($position['strongIds'], $line->strongIds);
                // Zgodność wskazuje tę jedną operację, gdy choć jedna wspólna wartość dowolnego rodzaju nie
                // jest powtórzona: przy powtórzonej RF własny EndToEndId raty nadal ją identyfikuje.
                $identifies = $relation === StrongIds::RELATION_MATCH
                    && array_diff_key(array_flip(StrongIds::sharedKeys($position['strongIds'], $line->strongIds)), $repeated) !== [];
                if (isset($this->foreignLines[$lineId])) {
                    if ($identifies) {
                        $attribute = self::FOREIGN_LINE_ATTRIBUTES[$this->foreignLines[$lineId]];
                        $found[] = self::conflict(self::CONFLICT_ATTRIBUTE_MISMATCH, [$identity], [$lineId], $attribute);
                    }
                    continue;
                }
                // Kwota zerowa nie dochodzi do tego miejsca, więc równa kwota oznacza też równy znak (R4, R5).
                $sameAmount = $position['amountMinor'] === $line->amountMinor;
                $inWindow = $this->inWindow($position['bookingDate'], $line->operationDate);
                if ($identifies && !$sameAmount) {
                    $sameSign = ($position['amountMinor'] > 0) === ($line->amountMinor > 0);
                    $found[] = $sameSign
                        ? self::conflict(self::CONFLICT_ATTRIBUTE_MISMATCH, [$identity], [$lineId], self::ATTRIBUTE_AMOUNT, $position['amountMinor'] - $line->amountMinor)
                        : self::conflict(self::CONFLICT_ATTRIBUTE_MISMATCH, [$identity], [$lineId], self::ATTRIBUTE_SIGN);
                    continue;
                }
                if ($identifies && !$inWindow) {
                    $found[] = self::conflict(self::CONFLICT_DATE_OUTSIDE_WINDOW, [$identity], [$lineId]);
                    continue;
                }
                if (!$sameAmount || !$inWindow) {
                    continue;
                }
                if ($relation === StrongIds::RELATION_CONTRADICTION) {
                    // Obie strony niosą identyfikator tego samego rodzaju o różnych wartościach:
                    // to nie ta sama operacja, mimo zgodnych atrybutów.
                    $this->bankFlags[$identity][self::FLAG_STRONG_ID_CONTRADICTION] = true;
                    $this->lineFlags[$lineId][self::FLAG_STRONG_ID_CONTRADICTION] = true;
                    continue;
                }
                $candidates[] = ['bank' => $identity, 'line' => $lineId, 'strong' => $relation === StrongIds::RELATION_MATCH ? $kind : null];
            }
        }

        foreach ($found as $conflict) {
            $this->conflicts[] = $conflict;
            $this->bankSettled[$conflict['bankIdentities'][0]] = self::SETTLED_CONFLICT;
            $this->lineSettled[$conflict['ledgerLineIds'][0]] = self::SETTLED_CONFLICT;
        }
        return [$this->stillOpen($candidates), $plainLinks];
    }

    /**
     * Indeks otwartych linii według kwoty i dnia oraz według silnego identyfikatora. Pozycję banku
     * trzeba porównać tylko z liniami o tej samej kwocie w oknie dat (kandydaci) i z liniami niosącymi
     * jej identyfikator (pary albo konflikty); reszta nie może dać ani jednego, ani drugiego.
     * Bez indeksu przebieg jest iloczynem liczby pozycji i linii; sama kwota nie wystarcza, bo stałe
     * ceny powtarzają się przez całe lata (WY-1). Linie bez identyfikatorów są osobno: candidates()
     * nie musi ich porównywać pojedynczo.
     *
     * @return array{0: array<int, array<int, list<int>>>, 1: array<int, array<int, list<int>>>, 2: array<string, list<int>>}
     *         [bez identyfikatorów, z identyfikatorami: kwota → numer dnia → linie rosnąco; identyfikator → linie]
     */
    private function lineIndex(): array
    {
        $plain = [];
        $identified = [];
        $byStrongId = [];
        foreach ($this->lines as $lineId => $line) {
            if (isset($this->lineSettled[$lineId])) {
                continue;
            }
            if (!isset($this->foreignLines[$lineId])) {
                $day = $this->dayNumber($line->operationDate);
                if ($line->strongIds->isEmpty()) {
                    $plain[$line->amountMinor][$day][] = $lineId;
                } else {
                    $identified[$line->amountMinor][$day][] = $lineId;
                }
            }
            foreach (StrongIds::KINDS_BY_PRIORITY as $kind) {
                foreach ($line->strongIds->values($kind) as $value) {
                    $byStrongId[StrongIds::key($kind, $value)][] = $lineId;
                }
            }
        }
        return [$plain, $identified, $byStrongId];
    }

    /**
     * Dni z indeksu, które mieszczą się w oknie R6 księgowania.
     *
     * @param array<int, list<int>> $byDay numer dnia → linie
     * @return array<int, list<int>>
     */
    private function daysInWindow(array $byDay, string $bookingDate): array
    {
        [$from, $to] = $this->window($bookingDate);
        // Przegląd krótszej strony: dni okna albo dni, w których ta kwota w ogóle wystąpiła.
        if (count($byDay) <= $to - $from) {
            return array_filter($byDay, static fn(int $day): bool => $day >= $from && $day <= $to, ARRAY_FILTER_USE_KEY);
        }
        $inWindow = [];
        for ($day = $from; $day <= $to; $day++) {
            if (isset($byDay[$day])) {
                $inWindow[$day] = $byDay[$day];
            }
        }
        return $inWindow;
    }

    /**
     * Linie z identyfikatorami, które trzeba porównać z pozycją.
     *
     * @param array<string, mixed>                 $position
     * @param array<int, array<int, list<int>>>    $identified z lineIndex()
     * @param array<string, list<int>>             $byStrongId z lineIndex()
     * @param array<string, true>                  $repeated   wynik `repeatedIds()`
     * @return list<int> identyfikatory linii rosnąco
     */
    private function linesWorthComparing(array $position, array $identified, array $byStrongId, array $repeated): array
    {
        $lineIds = [];
        foreach ($this->daysInWindow($identified[$position['amountMinor']] ?? [], $position['bookingDate']) as $ofDay) {
            $lineIds += array_fill_keys($ofDay, true);
        }
        foreach (StrongIds::KINDS_BY_PRIORITY as $kind) {
            foreach ($position['strongIds']->values($kind) as $value) {
                $key = StrongIds::key($kind, $value);
                // Identyfikator powtórzony nie daje konfliktu, więc linia o innej kwocie nic nie wniesie;
                // bez tego wartość wpisana przez bank wszędzie robi z przebiegu iloczyn pozycji i linii.
                if (!isset($repeated[$key])) {
                    $lineIds += array_fill_keys($byStrongId[$key] ?? [], true);
                }
            }
        }
        $lineIds = array_keys($lineIds);
        sort($lineIds);
        return $lineIds;
    }

    /** R6: data linii w oknie [księgowanie − daysBefore, księgowanie + daysAfter], w dniach kalendarzowych. */
    private function inWindow(string $bookingDate, string $operationDate): bool
    {
        [$from, $to] = $this->window($bookingDate);
        $day = $this->dayNumber($operationDate);
        return $day >= $from && $day <= $to;
    }

    /** @return array{0: int, 1: int} numery pierwszego i ostatniego dnia okna R6 */
    private function window(string $bookingDate): array
    {
        $day = $this->dayNumber($bookingDate);
        return [$day - $this->input->rules->daysBefore, $day + $this->input->rules->daysAfter];
    }

    private function dayNumber(string $date): int
    {
        return $this->dayNumbers[$date] ?? ($this->dayNumbers[$date] = CalendarDate::dayNumber($date));
    }

    /**
     * @param list<array{bank: string, line: int, strong: ?string}> $candidates
     * @return list<array{bank: string, line: int, strong: ?string}>
     */
    private function stillOpen(array $candidates): array
    {
        return array_values(array_filter(
            $candidates,
            fn(array $candidate): bool => !isset($this->bankSettled[$candidate['bank']]) && !isset($this->lineSettled[$candidate['line']])
        ));
    }

    /**
     * Silny identyfikator rozstrzyga tylko wtedy, gdy wskazuje dokładnie jedną parę:
     * pozycja ma jednego kandydata ze zgodnym identyfikatorem i ta linia też tylko jego
     * (§7.3). Po zdjęciu takich par reszta jest liczona od nowa bez nich.
     *
     * @param list<array{bank: string, line: int, strong: ?string}> $candidates
     * @return list<array{bank: string, line: int, strong: ?string}> kandydaci, którzy zostali
     */
    private function pairByStrongId(array $candidates): array
    {
        do {
            $perBank = [];
            $perLine = [];
            foreach ($candidates as $candidate) {
                if ($candidate['strong'] !== null) {
                    $perBank[$candidate['bank']] = ($perBank[$candidate['bank']] ?? 0) + 1;
                    $perLine[$candidate['line']] = ($perLine[$candidate['line']] ?? 0) + 1;
                }
            }
            $paired = false;
            foreach ($candidates as $candidate) {
                if ($candidate['strong'] !== null && $perBank[$candidate['bank']] === 1 && $perLine[$candidate['line']] === 1) {
                    $this->addPairs([$candidate['bank']], [$candidate['line']], self::BASIS_STRONG_ID, self::STATE_PROPOSED, $candidate['strong'], null);
                    $paired = true;
                }
            }
            $candidates = $this->stillOpen($candidates);
        } while ($paired);

        return $candidates;
    }

    /**
     * R8: para powstaje tylko przy jednoznaczności w obie strony. Każda większa spójna
     * grupa kandydatów zostaje w całości otwarta jako niejednoznaczna.
     *
     * @param list<array{bank: string, line: int, strong: ?string}> $candidates
     * @param array<string, array<string, list<int>>> $plainLinks z candidates(); dzień jest w grafie jednym
     *        węzłem między pozycjami i liniami: spójne składowe są te same co przy wszystkich parach
     */
    private function pairOrGroup(array $candidates, array $plainLinks): void
    {
        $nodes = [];
        $edges = [];
        // Bez pozycji zamkniętych po zebraniu kandydatów: konfliktem albo parą po identyfikatorze.
        foreach (array_diff_key($plainLinks, $this->bankSettled) as $identity => $days) {
            $bankNode = 'b:' . $identity;
            $nodes[$bankNode] = $bankNode;
            foreach ($days as $dayKey => $lineIds) {
                $dayNode = 'd:' . $dayKey;
                $edges[] = [$bankNode, $dayNode];
                if (isset($nodes[$dayNode])) {
                    continue;
                }
                $nodes[$dayNode] = $dayNode;
                foreach ($lineIds as $lineId) {
                    // Linia bez identyfikatorów jest tu nadal otwarta: konflikty i pary po identyfikatorze jej nie dotyczą.
                    $edges[] = [$dayNode, 'l:' . $lineId];
                }
            }
        }
        foreach ($candidates as $candidate) {
            $bankNode = 'b:' . $candidate['bank'];
            $lineNode = 'l:' . $candidate['line'];
            $nodes[$bankNode] = $bankNode;
            $nodes[$lineNode] = $lineNode;
            $edges[] = [$bankNode, $lineNode];
        }
        foreach (self::components(array_values($nodes), $edges) as $component) {
            $identities = [];
            $lineIds = [];
            foreach ($component as $node) {
                if ($node[0] === 'b') {
                    $identities[] = substr($node, 2);
                } elseif ($node[0] === 'l') {
                    $lineIds[] = (int) substr($node, 2);
                }
            }
            $identities = $this->orderedIdentities($identities);
            sort($lineIds);
            if (count($identities) === 1 && count($lineIds) === 1) {
                $this->addPairs($identities, $lineIds, self::BASIS_ATTRIBUTES, self::STATE_PROPOSED, null, null);
                continue;
            }
            foreach ($identities as $identity) {
                $this->bankSettled[$identity] = self::SETTLED_AMBIGUOUS;
            }
            foreach ($lineIds as $lineId) {
                $this->lineSettled[$lineId] = self::SETTLED_AMBIGUOUS;
            }
            $this->ambiguous[] = ['bankIdentities' => $identities, 'ledgerLineIds' => $lineIds];
        }
    }

    /**
     * Spójne składowe grafu, w kolejności pierwszego węzła na liście.
     *
     * @param list<int|string>                          $nodes
     * @param list<array{0: int|string, 1: int|string}> $edges
     * @return list<list<int|string>>
     */
    private static function components(array $nodes, array $edges): array
    {
        $neighbours = [];
        foreach ($edges as [$a, $b]) {
            $neighbours[$a][] = $b;
            $neighbours[$b][] = $a;
        }
        $seen = [];
        $components = [];
        foreach ($nodes as $start) {
            if (isset($seen[$start])) {
                continue;
            }
            $seen[$start] = true;
            $component = [];
            $queue = [$start];
            // Indeks głowy zamiast zdejmowania z początku tablicy, które kopiuje ją przy każdym kroku.
            for ($head = 0; $head < count($queue); $head++) {
                $node = $queue[$head];
                $component[] = $node;
                foreach ($neighbours[$node] ?? [] as $next) {
                    if (!isset($seen[$next])) {
                        $seen[$next] = true;
                        $queue[] = $next;
                    }
                }
            }
            $components[] = $component;
        }
        return $components;
    }

    /**
     * Zapisuje parę 1:1 albo grupę (jedna pozycja z wieloma liniami lub odwrotnie) jako
     * rekordy par i zamyka obie strony.
     *
     * @param list<string> $identities
     * @param list<int>    $lineIds
     */
    private function addPairs(array $identities, array $lineIds, string $basis, string $state, ?string $strongIdType, ?int $decisionId): void
    {
        foreach ($identities as $identity) {
            $this->bankSettled[$identity] = self::SETTLED_PAIR;
            foreach ($lineIds as $lineId) {
                $this->lineSettled[$lineId] = self::SETTLED_PAIR;
                $this->pairs[] = [
                    'bankIdentity' => $identity,
                    'level'        => $this->positions[$identity]['level'],
                    'ledgerLineId' => $lineId,
                    'basis'        => $basis,
                    'state'        => $state,
                    'strongIdType' => $strongIdType,
                    'decisionId'   => $decisionId,
                ];
            }
        }
        $this->pairGroups[] = ['bank' => $identities, 'lines' => $lineIds];
    }

    // --- 4. Paczki: przebieg na poziomie szczegółów -------------------------------------

    /**
     * Tylko dla wpisów, które jako całość nie mają pary, nie są w grupie niejednoznacznej
     * ani w konflikcie, mają co najmniej dwa szczegóły i których szczegóły sumują się do
     * kwoty wpisu (§9.2). Wynik liczy zawsze kwotę wpisu albo jego szczegółów, nigdy obie.
     */
    private function detailPass(): void
    {
        foreach ($this->openPositions(self::LEVEL_ENTRY) as $identity) {
            $entry = $this->positions[$identity]['entry'];
            if (count($entry->details) < 2) {
                continue;
            }
            if (StatementChecks::detailSumStatus($entry) === StatementChecks::STATUS_OK) {
                $this->expand($identity);
            } else {
                $this->bankFlags[$identity][self::FLAG_BATCH_DETAILS_UNUSABLE] = true;
            }
        }

        $this->pass($this->openPositions(self::LEVEL_DETAIL));

        foreach ($this->expanded as $entryIdentity => $detailIdentities) {
            $paired = 0;
            $payable = 0;
            $touched = false;
            foreach ($detailIdentities as $detailIdentity) {
                $settled = $this->bankSettled[$detailIdentity] ?? null;
                $payable += $settled === self::SETTLED_EXCLUDED ? 0 : 1;
                $paired += $settled === self::SETTLED_PAIR ? 1 : 0;
                $touched = $touched || in_array($settled, [self::SETTLED_PAIR, self::SETTLED_AMBIGUOUS, self::SETTLED_CONFLICT], true);
            }
            if (!$touched) {
                $this->collapse($entryIdentity);
                continue;
            }
            foreach ($detailIdentities as $detailIdentity) {
                if (($this->bankSettled[$detailIdentity] ?? null) === self::SETTLED_EXCLUDED) {
                    $this->excluded[] = ['bankIdentity' => $detailIdentity, 'level' => self::LEVEL_DETAIL, 'ledgerLineId' => null, 'reason' => self::REASON_ZERO_AMOUNT];
                }
            }
            if ($paired > 0) {
                $this->batches[] = [
                    'bankIdentity' => $entryIdentity,
                    'state'        => $paired === $payable ? self::BATCH_COMPLETE : self::BATCH_PARTIAL,
                    'detailCount'  => count($detailIdentities),
                    'pairedCount'  => $paired,
                ];
            }
        }
    }

    /** Zastępuje wpis jego szczegółami: każdy szczegół staje się pozycją banku (§9.2). */
    private function expand(string $entryIdentity): void
    {
        if (isset($this->expanded[$entryIdentity])) {
            return;
        }
        $owner = $this->positions[$entryIdentity];
        $byIndex = $this->detailsOf[$entryIdentity];

        foreach ($byIndex as $detailIndex => $detailIdentity) {
            $detail = $owner['entry']->details[$detailIndex];
            $this->positions[$detailIdentity] = [
                'identity'      => $detailIdentity,
                'level'         => self::LEVEL_DETAIL,
                'order'         => [$owner['order'][0], $owner['order'][1], $detailIndex, $detailIdentity],
                'amountMinor'   => (int) $detail->amountMinor,
                'currency'      => $detail->currency,
                'bookingDate'   => $owner['bookingDate'],
                'strongIds'     => new StrongIds($detail->acctSvcrRef, [$detail->structuredRef], [$detail->endToEndId]),
                'entryIdentity' => $entryIdentity,
                'entry'         => null,
            ];
            if ($detail->amountMinor === 0) {
                $this->bankSettled[$detailIdentity] = self::SETTLED_EXCLUDED;
            }
        }
        $this->expanded[$entryIdentity] = array_values($byIndex);
        $this->bankSettled[$entryIdentity] = self::SETTLED_EXPANDED;
    }

    /**
     * Żaden szczegół nie znalazł pary, grupy ani konfliktu: paczka wraca do wyniku jako
     * jeden wpis, żeby brak był pokazany raz, kwotą wpisu.
     */
    private function collapse(string $entryIdentity): void
    {
        foreach ($this->expanded[$entryIdentity] as $detailIdentity) {
            foreach ($this->bankFlags[$detailIdentity] ?? [] as $flag => $set) {
                $this->bankFlags[$entryIdentity][$flag] = true;
            }
            unset($this->positions[$detailIdentity], $this->bankSettled[$detailIdentity], $this->bankFlags[$detailIdentity]);
        }
        unset($this->expanded[$entryIdentity], $this->bankSettled[$entryIdentity]);
    }

    // --- 5. Klasyfikacja pozostałych i wynik --------------------------------------------

    private function result(): MatchResult
    {
        $missingInLedger = [];
        foreach ($this->openPositions(null) as $identity) {
            $position = $this->positions[$identity];
            $missingInLedger[] = [
                'bankIdentity'  => $identity,
                'level'         => $position['level'],
                'entryIdentity' => $position['entryIdentity'],
                'amountMinor'   => $position['amountMinor'],
                'flags'         => self::flagNames($this->bankFlags[$identity] ?? []),
            ];
        }

        $missingInStatement = [];
        $inTransit = [];
        $reconciledElsewhere = [];
        foreach ($this->lines as $lineId => $line) {
            $settled = $this->lineSettled[$lineId] ?? null;
            $record = ['ledgerLineId' => $lineId, 'amountMinor' => $line->amountMinor];
            $flagged = $record + ['flags' => self::flagNames($this->lineFlags[$lineId] ?? [])];
            if ($settled === self::SETTLED_ELSEWHERE) {
                $reconciledElsewhere[] = $record;
            } elseif ($settled !== null) {
                continue;
            } elseif (isset($this->foreignLines[$lineId])) {
                $this->excluded[] = ['bankIdentity' => null, 'level' => null, 'ledgerLineId' => $lineId, 'reason' => $this->foreignLines[$lineId]];
            } elseif ($line->reconciled) {
                // Uzgodniona natywnie i bez pary w tym przeliczeniu: należy do innego okresu (§8).
                $reconciledElsewhere[] = $record;
            } elseif ($line->operationDate < $this->input->rules->periodFrom) {
                $this->excluded[] = ['bankIdentity' => null, 'level' => null, 'ledgerLineId' => $lineId, 'reason' => self::REASON_BEFORE_PERIOD];
            } elseif ($this->isInTransit($line->operationDate)) {
                $inTransit[] = $flagged;
            } else {
                $missingInStatement[] = $flagged;
            }
        }

        [$bridge, $bridgeUnavailableReason] = $this->bridge($missingInStatement, $inTransit);

        return new MatchResult(
            $this->sortedByBank($this->pairs, 'bankIdentity', 'ledgerLineId'),
            $this->sortedGroups($this->ambiguous),
            $this->sortedGroups($this->conflicts),
            $missingInLedger,
            $missingInStatement,
            $inTransit,
            $reconciledElsewhere,
            $this->sortedByBank($this->excluded, 'bankIdentity', 'ledgerLineId'),
            $this->sortedByBank($this->batches, 'bankIdentity', 'pairedCount'),
            $bridge,
            $bridgeUnavailableReason
        );
    }

    /**
     * Pozycja w drodze: linia z ostatnich `transitDays` dni okresu albo po jego końcu.
     * Bank mógł jej jeszcze nie zaksięgować, więc nie jest liczona jako brak (§8).
     */
    private function isInTransit(string $operationDate): bool
    {
        return $this->dayNumber($operationDate) > $this->dayNumber($this->input->rules->periodTo) - $this->input->rules->transitDays;
    }

    /**
     * Mostek sald na dzień końca okresu (§8). Po stronie Dolibarra liczone są linie do
     * tego dnia, które nie mają zamkniętej pary: braki, pozycje w drodze oraz linie
     * z grup niejednoznacznych i konfliktów. Po stronie banku: braki, niejednoznaczne
     * i konflikty. Para, której jedna strona wypada po dniu końca okresu, wnosi tę
     * stronę, która mieści się w okresie.
     *
     * @param list<array{ledgerLineId: int, amountMinor: int}> $missingInStatement
     * @param list<array{ledgerLineId: int, amountMinor: int}> $inTransit
     * Mostek powstaje tylko wtedy, gdy ostatni wyciąg kończy się dokładnie w dniu końca
     * okresu: inaczej jego saldo zamknięcia nie jest saldem banku na ten dzień i różnica
     * mostka nic by nie znaczyła.
     *
     * @return array{0: ?array<string, int>, 1: ?string} [mostek, powód jego braku]
     */
    private function bridge(array $missingInStatement, array $inTransit): array
    {
        $ledgerBalance = $this->input->ledgerBalanceMinor;
        $end = $this->input->rules->periodTo;
        if ($ledgerBalance === null) {
            return [null, MatchResult::BRIDGE_NO_LEDGER_BALANCE];
        }
        if ($this->lastStatement === null || $this->lastStatement->closingBalanceMinor === null) {
            return [null, MatchResult::BRIDGE_NO_CLOSING_BALANCE];
        }
        if ($this->lastStatement->dateTo !== $end) {
            return [null, MatchResult::BRIDGE_PERIOD_END_MISMATCH];
        }
        $open = [null, self::SETTLED_AMBIGUOUS, self::SETTLED_CONFLICT];

        $bankOnly = 0;
        foreach ($this->positions as $identity => $position) {
            if ($position['bookingDate'] <= $end && in_array($this->bankSettled[$identity] ?? null, $open, true)) {
                $bankOnly += $position['amountMinor'];
            }
        }

        $ledgerOnly = 0;
        foreach (array_merge($missingInStatement, $inTransit) as $record) {
            if ($this->lines[$record['ledgerLineId']]->operationDate <= $end) {
                $ledgerOnly += $record['amountMinor'];
            }
        }
        foreach ($this->lines as $lineId => $line) {
            $settled = $this->lineSettled[$lineId] ?? null;
            if (
                $line->operationDate <= $end && !isset($this->foreignLines[$lineId])
                && ($settled === self::SETTLED_AMBIGUOUS || $settled === self::SETTLED_CONFLICT)
            ) {
                $ledgerOnly += $line->amountMinor;
            }
        }

        foreach ($this->pairGroups as $group) {
            $bankInside = 0;
            $ledgerInside = 0;
            $straddles = false;
            foreach ($group['bank'] as $identity) {
                $inside = $this->positions[$identity]['bookingDate'] <= $end;
                $bankInside += $inside ? $this->positions[$identity]['amountMinor'] : 0;
                $straddles = $straddles || !$inside;
            }
            foreach ($group['lines'] as $lineId) {
                $inside = $this->lines[$lineId]->operationDate <= $end;
                $ledgerInside += $inside ? $this->lines[$lineId]->amountMinor : 0;
                $straddles = $straddles || !$inside;
            }
            if ($straddles) {
                $bankOnly += $bankInside;
                $ledgerOnly += $ledgerInside;
            }
        }

        return [ReconciliationBridge::compute($this->lastStatement->closingBalanceMinor, $ledgerBalance, $ledgerOnly, $bankOnly), null];
    }

    // --- Pomocnicze: kolejność i rekordy ------------------------------------------------

    /**
     * Otwarte pozycje banku w kolejności wyniku.
     *
     * @return list<string>
     */
    private function openPositions(?string $level): array
    {
        $open = [];
        foreach ($this->positions as $identity => $position) {
            if (!isset($this->bankSettled[$identity]) && ($level === null || $position['level'] === $level)) {
                $open[] = $identity;
            }
        }
        return $this->orderedIdentities($open);
    }

    /**
     * @param list<string> $identities
     * @return list<string> według (wyciąg, wpis, szczegół); nieznane na końcu, alfabetycznie
     */
    private function orderedIdentities(array $identities): array
    {
        usort($identities, fn(string $a, string $b): int => $this->orderOf($a) <=> $this->orderOf($b));
        return $identities;
    }

    /** @return list<int|string> */
    private function orderOf(?string $identity): array
    {
        // Gotowy klucz pozycji: ta metoda jest wołana przy każdym porównaniu sortowania. Rekord bez pozycji
        // banku ma tożsamość null, a null jako klucz tablicy jest od PHP 8.5 przestarzały.
        $identity = (string) $identity;
        return $this->positions[$identity]['order'] ?? array_merge(self::ORDER_UNKNOWN, [$identity]);
    }

    /**
     * @param list<array<string, mixed>> $records
     * @return list<array<string, mixed>>
     */
    private function sortedByBank(array $records, string $identityKey, string $secondKey): array
    {
        usort($records, fn(array $a, array $b): int => [$this->orderOf($a[$identityKey]), $a[$secondKey]] <=> [$this->orderOf($b[$identityKey]), $b[$secondKey]]);
        return $records;
    }

    /**
     * Grupy niejednoznaczne i konflikty: według pierwszej pozycji banku, potem linii.
     *
     * @param list<array<string, mixed>> $records
     * @return list<array<string, mixed>>
     */
    private function sortedGroups(array $records): array
    {
        $key = fn(array $record): array => [
            $this->orderOf($record['bankIdentities'][0] ?? null),
            $record['ledgerLineIds'],
            $record['type'] ?? '',
            $record['decisionId'] ?? 0,
        ];
        usort($records, static fn(array $a, array $b): int => $key($a) <=> $key($b));
        return $records;
    }

    /**
     * @param list<string> $bankIdentities
     * @param list<int>    $ledgerLineIds
     * @return array{type: string, bankIdentities: list<string>, ledgerLineIds: list<int>, attribute: ?string, deltaMinor: ?int, decisionId: ?int}
     */
    private static function conflict(
        string $type,
        array $bankIdentities,
        array $ledgerLineIds,
        ?string $attribute = null,
        ?int $deltaMinor = null,
        ?int $decisionId = null
    ): array {
        return [
            'type'           => $type,
            'bankIdentities' => array_values($bankIdentities),
            'ledgerLineIds'  => array_values($ledgerLineIds),
            'attribute'      => $attribute,
            'deltaMinor'     => $deltaMinor,
            'decisionId'     => $decisionId,
        ];
    }

    /**
     * @param array<string, true> $flags
     * @return list<string>
     */
    private static function flagNames(array $flags): array
    {
        $names = array_keys($flags);
        sort($names, SORT_STRING);
        return $names;
    }
}
