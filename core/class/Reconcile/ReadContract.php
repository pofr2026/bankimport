<?php

namespace BankImport\Reconcile;

require_once __DIR__ . '/ReconcileEngine.php';
require_once __DIR__ . '/ReconcileOutcome.php';

/**
 * Kontrakt odczytu dla innych modułów (docs/specs/tryb-uzgadniaj.md §35, W1; §36, H2b; K1 §4a, kolumna B → P):
 * pozycje banku jednego przeliczenia z faktami z pliku tylko w pamięci (opis, rachunek kontrahenta, kod
 * operacji, pola G-3), ich kategorią, źródłem i parą, linie Dolibarra przeliczenia, konflikty, grupy
 * niejednoznaczne i decyzje rejestru. Czysta projekcja ReconcileOutcome; prawo, rachunek i zakres sprawdza
 * fasada (Api\ReconcileReadApi). Wynik nie jest nigdzie utrwalany ani logowany.
 *
 * VERSION rośnie przy każdej zmianie niezgodnej (usunięcie pola, zmiana znaczenia albo typu); nowe pole
 * jej nie zmienia i jest dopisywane po istniejących (§36: pola H2b w wersji 1).
 *
 * `refusal` (wtedy wszystkie listy puste): `no_right` (fasada), kody DolibarrLedger::open() i
 * AccountModeStore (`account_unavailable`, `not_reconcile_mode`, `unreadable`), kody EvidenceRegistry (np.
 * `unknown_evidence`, `archive_mismatch`, `register_rebuild_needed`) i odmowy przeliczenia ReconcileService.
 *
 * Kategorie (każda pozycja i każda linia ma dokładnie jedną; konflikty DECISION_CONFLICTS opisują decyzję
 * i kategorii nie zmieniają): pozycja CATEGORY_PAIR, _AMBIGUOUS, _CONFLICT, _MISSING (brak w Dolibarrze),
 * _EXCLUDED, _EXPANDED (wpis paczki zastąpiony szczegółami), _IN_ENTRY (szczegół paczki pokazanej jako
 * jeden wpis); linia CATEGORY_PAIR, _AMBIGUOUS, _CONFLICT, _MISSING (brak na wyciągu), _IN_TRANSIT,
 * _RECONCILED_ELSEWHERE, _EXCLUDED. Pozycja wyjaśniona decyzją ma flagę `explained` (DH2b-h).
 *
 * `decisions` to wszystkie obowiązujące decyzje rachunku, także spoza zakresu (`unplaced`); ich identyfikatory
 * są też w `decisionIds` pozycji i linii, których dotyczą (DH2b-i).
 */
final class ReadContract
{
    public const VERSION = 1;

    public const CATEGORY_PAIR = 'pair';
    public const CATEGORY_AMBIGUOUS = 'ambiguous';
    public const CATEGORY_CONFLICT = 'conflict';
    public const CATEGORY_MISSING = 'missing';
    public const CATEGORY_EXCLUDED = 'excluded';
    public const CATEGORY_EXPANDED = 'expanded';
    public const CATEGORY_IN_ENTRY = 'in_entry';
    public const CATEGORY_IN_TRANSIT = 'in_transit';
    public const CATEGORY_RECONCILED_ELSEWHERE = 'reconciled_elsewhere';

    /** Rodzaj pary (DH2b-a): potwierdzona decyzją, propozycja uzgodniona natywnie w Dolibarrze, sama propozycja. */
    public const PAIRED_DECIDED = 'paired_decided';
    public const PAIRED_NATIVE = 'paired_native';
    public const PAIRED_PROPOSED = 'paired_proposed';

    /** Stan obowiązującej decyzji w przeliczeniu. */
    public const DECISION_APPLIED = 'applied';
    public const DECISION_CONFLICT = 'conflict';
    public const DECISION_UNPLACED = 'unplaced';

    /** Pola G-3 pozycji (H2c), w kolejności kontraktu; wartości z BankPositions::facts(). */
    private const G3_FIELDS = ['valueDate', 'reversal', 'additionalInfo', 'structuredRef', 'structuredRefType', 'invoiceRefToken', 'endToEndId'];

    /**
     * `counterpartyName`: the other party of the position, the debtor of a credit or the creditor of a debit
     * (`Pty/Nm` or `Nm`), else the initiating party (`InitgPty/Pty/Nm`), else ''. A detail of a batch has its own;
     * the entry has the first one of its details. A text to show, no identity: it decides neither a pair nor any key.
     *
     * @param list<array{id: int, user: int, note: ?string, date: string}> $history wiersze historii rejestru
     *        (DecisionRegister::history()) dla daty, użytkownika i notatki decyzji; bez nich te pola są null
     * @return array{contractVersion: int, refusal: ?string, positions: list<array{
     *     bankIdentity: string, level: string, amountMinor: int, currency: string, bookingDate: string,
     *     counterpartyName: string, remittanceText: string,
     *     counterpartyAccount: ?array{iban: ?string, otherId: ?string},
     *     bankTransactionCode: ?array{domain: ?string, family: ?string, subFamily: ?string, proprietary: ?string, proprietaryIssuer: ?string},
     *     ledgerLineIds: list<int>, pairState: ?string,
     *     entryIdentity: ?string, source: array{evidenceId: int, statementIndex: int, entryIndex: int, detailIndex: ?int},
     *     detailHash: ?string, category: string, exclusionReason: ?string, flags: list<string>, pairBasis: ?string,
     *     pairKind: ?string, decisionIds: list<int>, valueDate: ?string, reversal: bool, additionalInfo: ?string,
     *     structuredRef: ?string, structuredRefType: ?string, invoiceRefToken: ?string, endToEndId: ?string}>,
     *     ledgerLines: list<array{ledgerLineId: int, category: string, amountMinor: int, operationDate: string,
     *     reconciledNatively: bool, exclusionReason: ?string, flags: list<string>, bankIdentities: list<string>, decisionIds: list<int>}>,
     *     conflicts: list<array{type: string, bankIdentities: list<string>, ledgerLineIds: list<int>, attribute: ?string, deltaMinor: ?int, decisionId: ?int}>,
     *     ambiguous: list<array{bankIdentities: list<string>, ledgerLineIds: list<int>}>,
     *     decisions: list<array{decisionId: int, type: string, state: string, bankIdentities: list<string>, ledgerLineIds: list<int>,
     *     decidedAt: ?string, userId: ?int, note: ?string}>}
     */
    public static function of(ReconcileOutcome $outcome, array $history = []): array
    {
        if ($outcome->status !== ReconcileOutcome::STATUS_COMPUTED || $outcome->positions === null || $outcome->match === null) {
            return self::refused((string) $outcome->refusal);
        }
        $match = $outcome->match;
        $bank = [];
        $lines = [];
        self::categorize($match, $bank, $lines);
        $decisions = self::decisions($outcome, $history);
        $decisionsOf = ['bank' => [], 'line' => []];
        foreach ($decisions as $decision) {
            foreach ($decision['bankIdentities'] as $identity) {
                $decisionsOf['bank'][$identity][] = $decision['decisionId'];
            }
            foreach ($decision['ledgerLineIds'] as $lineId) {
                $decisionsOf['line'][$lineId][] = $decision['decisionId'];
            }
        }
        $ledgerLines = [];
        foreach ($outcome->ledgerLines as $line) {
            $ledgerLines[$line->id] = $line;
        }
        $pairs = [];
        foreach ($match->pairs as $pair) {
            $pairs[$pair['bankIdentity']]['lines'][] = $pair['ledgerLineId'];
            $pairs[$pair['bankIdentity']]['state'] = $pairs[$pair['bankIdentity']]['state'] ?? $pair['state'];
            $pairs[$pair['bankIdentity']]['basis'] = $pairs[$pair['bankIdentity']]['basis'] ?? $pair['basis'];
        }

        // Wpisy paczek, których szczegół ma własną kategorię (wynik pokazuje je szczegółami).
        $shownByDetails = [];
        foreach ($outcome->positions->all() as $position) {
            $owner = $outcome->positions->entryIdentity($position['identity']);
            if ($owner !== null && isset($bank[$position['identity']])) {
                $shownByDetails[$owner] = true;
            }
        }

        $positions = [];
        foreach ($outcome->positions->all() as $position) {
            $identity = $position['identity'];
            $facts = $outcome->positions->facts($identity);
            $entryIdentity = $outcome->positions->entryIdentity($identity);
            $pair = $pairs[$identity] ?? null;
            $category = $bank[$identity] ?? self::partOfBatch($identity, $entryIdentity, $bank, $shownByDetails);
            $positions[] = [
                'bankIdentity'        => $identity,
                'level'               => $position['level'],
                'amountMinor'         => $position['amountMinor'],
                'currency'            => $position['currency'],
                'bookingDate'         => $position['bookingDate'],
                'counterpartyName'    => $facts['name'],
                'remittanceText'      => $facts['text'],
                'counterpartyAccount' => $facts['counterpartyAccount'] === null ? null : $facts['counterpartyAccount']->toArray(),
                'bankTransactionCode' => $facts['bankTransactionCode'] === null ? null : $facts['bankTransactionCode']->toArray(),
                'ledgerLineIds'       => $pair['lines'] ?? [],
                'pairState'           => $pair['state'] ?? null,
                // §36 (H2b): dopisane po polach §35.
                'entryIdentity'       => $entryIdentity,
                'source'              => [
                    'evidenceId'     => $position['file'],
                    'statementIndex' => $position['statementIndex'],
                    'entryIndex'     => $position['entryIndex'],
                    'detailIndex'    => $position['detailIndex'],
                ],
                'detailHash'          => $position['detailHash'],
                'category'            => $category['category'],
                'exclusionReason'     => $category['reason'] ?? null,
                'flags'               => $category['flags'] ?? [],
                'pairBasis'           => $pair['basis'] ?? null,
                'pairKind'            => $pair === null ? null : self::pairKind($pair, $ledgerLines),
                'decisionIds'         => $decisionsOf['bank'][$identity] ?? [],
            ] + array_combine(self::G3_FIELDS, array_map(static fn(string $field) => $facts[$field], self::G3_FIELDS));
        }

        // Linie wyniku silnika: każda linia wejścia jest w dokładnie jednej liście, a każda linia list (poza
        // konfliktami decyzji, pominiętymi w categorize()) pochodzi z wejścia; kwota i data z linii wejścia.
        $lineRecords = [];
        foreach ($lines as $id => $category) {
            $line = $ledgerLines[$id];
            $lineRecords[$id] = [
                'ledgerLineId'       => $id,
                'category'           => $category['category'],
                'amountMinor'        => $line->amountMinor,
                'operationDate'      => $line->operationDate,
                'reconciledNatively' => $line->reconciled,
                'exclusionReason'    => $category['reason'] ?? null,
                'flags'              => $category['flags'] ?? [],
                'bankIdentities'     => $category['bankIdentities'] ?? [],
                'decisionIds'        => $decisionsOf['line'][$id] ?? [],
            ];
        }
        ksort($lineRecords);

        return self::envelope(null, $positions, array_values($lineRecords), $match->conflicts, $match->ambiguous, $decisions);
    }

    /**
     * Rachunek bez wczytanych plików: nic do pokazania, bez odmowy.
     *
     * @return array<string, mixed> koperta of() z pustymi listami
     */
    public static function withoutPositions(): array
    {
        return self::envelope(null);
    }

    /** @return array<string, mixed> koperta of() z odmową i pustymi listami */
    public static function refused(string $refusal): array
    {
        return self::envelope($refusal);
    }

    /**
     * Rachunki i zakresy dla prawa `reconcile` (§36, H2b; fasada ReconcileReadApi::accounts()). Rachunek
     * z Dolibarra (identyfikator, ref, etykieta, bez numerów), pliki jak EvidenceRegistry::loaded()
     * (identyfikatory wyciągów już maskowane), odmowa odczytu plików jednego rachunku przy tym rachunku.
     *
     * @param list<array{account: array{id: int, ref: string, label: string}, loaded: list<array<string, mixed>>|string}> $accounts
     * @return array{contractVersion: int, refusal: ?string, accounts: list<array<string, mixed>>}
     */
    public static function accounts(?string $refusal, array $accounts): array
    {
        $listed = [];
        foreach ($accounts as $item) {
            $loaded = $item['loaded'];
            $listed[] = [
                'accountId' => $item['account']['id'],
                'ref'       => $item['account']['ref'],
                'label'     => $item['account']['label'],
                'refusal'   => is_string($loaded) ? $loaded : null,
                'evidence'  => is_string($loaded) ? [] : array_map(static fn(array $file): array => [
                    'evidenceId'  => $file['evidence'],
                    'loadedAt'    => $file['date'],
                    'messageType' => $file['messageType'],
                    'channel'     => $file['channel'],
                    'statements'  => $file['statements'],
                ], $loaded),
            ];
        }
        return ['contractVersion' => self::VERSION, 'refusal' => $refusal, 'accounts' => $refusal === null ? $listed : []];
    }

    /**
     * Kategoria każdej pozycji i linii z list wyniku silnika (każda jest w dokładnie jednej; konflikty
     * DECISION_CONFLICTS pomijane, bo ich strony są jeszcze raz w swojej zwykłej kategorii).
     *
     * @param array<string, array<string, mixed>> $bank  tożsamość → {category, reason?, flags?}
     * @param array<int, array<string, mixed>>    $lines identyfikator → {category, reason?, flags?, bankIdentities?}
     */
    private static function categorize(MatchResult $match, array &$bank, array &$lines): void
    {
        foreach ($match->pairs as $pair) {
            $bank[$pair['bankIdentity']] = ['category' => self::CATEGORY_PAIR];
            $lines[$pair['ledgerLineId']]['category'] = self::CATEGORY_PAIR;
            $lines[$pair['ledgerLineId']]['bankIdentities'][] = $pair['bankIdentity'];
        }
        $groups = [self::CATEGORY_AMBIGUOUS => $match->ambiguous, self::CATEGORY_CONFLICT => array_filter(
            $match->conflicts,
            static fn(array $conflict): bool => !in_array($conflict['type'], ReconcileEngine::DECISION_CONFLICTS, true)
        )];
        foreach ($groups as $category => $records) {
            foreach ($records as $record) {
                foreach ($record['bankIdentities'] as $identity) {
                    $bank[$identity] = ['category' => $category];
                }
                foreach ($record['ledgerLineIds'] as $lineId) {
                    $lines[$lineId] = ['category' => $category];
                }
            }
        }
        foreach ($match->missingInLedger as $item) {
            $bank[$item['bankIdentity']] = ['category' => self::CATEGORY_MISSING, 'flags' => $item['flags']];
        }
        $lineLists = [
            self::CATEGORY_MISSING => $match->missingInStatement,
            self::CATEGORY_IN_TRANSIT => $match->inTransit,
            self::CATEGORY_RECONCILED_ELSEWHERE => $match->reconciledElsewhere,
        ];
        foreach ($lineLists as $category => $items) {
            foreach ($items as $item) {
                $lines[$item['ledgerLineId']] = ['category' => $category, 'flags' => $item['flags'] ?? []];
            }
        }
        foreach ($match->excluded as $item) {
            $record = ['category' => self::CATEGORY_EXCLUDED, 'reason' => $item['reason']];
            if ($item['bankIdentity'] !== null) {
                $bank[$item['bankIdentity']] = $record;
            } else {
                $lines[(int) $item['ledgerLineId']] = $record;
            }
        }
    }

    /**
     * Kategoria pozycji, której nie ma w żadnej liście silnika: wpis paczki zastąpiony szczegółami, gdy któryś
     * jego szczegół ma kategorię (CATEGORY_EXPANDED), albo szczegół paczki, którą wynik pokazuje jako wpis, gdy
     * ma ją wpis (CATEGORY_IN_ENTRY). Każda inna pozycja bez kategorii łamie niezmiennik MatchResult.
     *
     * @param array<string, array<string, mixed>> $bank
     * @param array<string, true>                 $shownByDetails wpisy, których szczegół ma kategorię
     * @return array{category: string}
     * @throws \LogicException pozycja bez kategorii
     */
    private static function partOfBatch(string $identity, ?string $entryIdentity, array $bank, array $shownByDetails): array
    {
        if ($entryIdentity !== null && isset($bank[$entryIdentity])) {
            return ['category' => self::CATEGORY_IN_ENTRY];
        }
        if ($entryIdentity === null && isset($shownByDetails[$identity])) {
            return ['category' => self::CATEGORY_EXPANDED];
        }
        throw new \LogicException('position_without_category');
    }

    /**
     * @param array{lines: list<int>, state: string} $pair
     * @param array<int, LedgerLine>                 $ledgerLines
     */
    private static function pairKind(array $pair, array $ledgerLines): string
    {
        if ($pair['state'] === ReconcileEngine::STATE_CONFIRMED) {
            return self::PAIRED_DECIDED;
        }
        foreach ($pair['lines'] as $lineId) {
            if (!$ledgerLines[$lineId]->reconciled) {
                return self::PAIRED_PROPOSED;
            }
        }
        return self::PAIRED_NATIVE;
    }

    /**
     * Obowiązujące decyzje podane przeliczeniu, rosnąco po identyfikatorze, ze stanem w tym przeliczeniu.
     *
     * @param list<array{id: int, user: int, note: ?string, date: string}> $history
     * @return list<array{decisionId: int, type: string, state: string, bankIdentities: list<string>, ledgerLineIds: list<int>,
     *              decidedAt: ?string, userId: ?int, note: ?string}>
     */
    private static function decisions(ReconcileOutcome $outcome, array $history): array
    {
        $rows = array_column($history, null, 'id');
        $inConflict = [];
        foreach ($outcome->match->conflicts as $conflict) {
            if ($conflict['decisionId'] !== null) {
                $inConflict[$conflict['decisionId']] = true;
            }
        }
        $decisions = [];
        foreach ($outcome->assignments as $assignment) {
            $id = $assignment->decisionId;
            $decisions[$id] = $decisions[$id] ?? [
                'decisionId'     => $id,
                'type'           => $assignment->type,
                'state'          => in_array($id, $outcome->unplaced, true)
                    ? self::DECISION_UNPLACED
                    : (isset($inConflict[$id]) ? self::DECISION_CONFLICT : self::DECISION_APPLIED),
                'bankIdentities' => [],
                'ledgerLineIds'  => array_column($assignment->ledgerLines, 'id'),
                'decidedAt'      => isset($rows[$id]) ? (string) $rows[$id]['date'] : null,
                'userId'         => isset($rows[$id]) ? (int) $rows[$id]['user'] : null,
                'note'           => $rows[$id]['note'] ?? null,
            ];
            $decisions[$id]['bankIdentities'][] = $assignment->bankIdentity;
        }
        ksort($decisions);
        return array_values($decisions);
    }

    /**
     * @param list<array<string, mixed>> $positions
     * @param list<array<string, mixed>> $ledgerLines
     * @param list<array<string, mixed>> $conflicts
     * @param list<array<string, mixed>> $ambiguous
     * @param list<array<string, mixed>> $decisions
     * @return array<string, mixed>
     */
    private static function envelope(?string $refusal, array $positions = [], array $ledgerLines = [], array $conflicts = [], array $ambiguous = [], array $decisions = []): array
    {
        return [
            'contractVersion' => self::VERSION,
            'refusal'         => $refusal,
            'positions'       => $positions,
            // §36 (H2b): dopisane po polach §35.
            'ledgerLines'     => $ledgerLines,
            'conflicts'       => $conflicts,
            'ambiguous'       => $ambiguous,
            'decisions'       => $decisions,
        ];
    }
}
