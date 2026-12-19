<?php

namespace BankImport\Reconcile;

use BankImport\EntryText;

require_once __DIR__ . '/../EntryText.php';
require_once __DIR__ . '/CanonicalHash.php';
require_once __DIR__ . '/CanonicalStatement.php';
require_once __DIR__ . '/CommonValue.php';
require_once __DIR__ . '/CounterpartyAccount.php';
require_once __DIR__ . '/BankTransactionCode.php';
require_once __DIR__ . '/EntryIdentity.php';
require_once __DIR__ . '/PriorAssignment.php';
require_once __DIR__ . '/ReconcileEngine.php';
require_once __DIR__ . '/RecordedDecision.php';

/**
 * Pozycje banku jednego przeliczenia z ich współrzędnymi źródła (docs/specs/tryb-uzgadniaj.md
 * §30.2; W-5 B, N-1, 2D-3). Pozycje są te same co w silniku: każdy wpis i każdy szczegół paczki
 * (wpisu z więcej niż jednym szczegółem, §9.2, niewykluczonego regułą ReconcileEngine::entryExclusion()),
 * tożsamości z EntryIdentity dla tego samego klucza rachunku. Szczegół bez kwoty nie jest pozycją,
 * którą decyzja może związać (silnik wyklucza go jako kwotę zerową), więc go tu nie ma. Ten sam wpis w kilku plikach (nakładające się eksporty) ma jedną tożsamość
 * i współrzędne pierwszego pliku; at() znajduje go pod współrzędnymi każdego z nich.
 *
 * translate() przekłada zapisaną decyzję na przypisania silnika: przy bieżącym przepisie
 * tożsamości tożsamość zapisana, przy innym pozycja pod współrzędnymi. Migawka strony banku musi
 * się zgadzać (dla szczegółu także skrót treści: szczegóły dopięte z camt.054 mają pozycję wynikającą
 * z dopięcia, więc paczka równych kwot inaczej wskazałaby innego płatnika); niezgodna migawka albo
 * dwie pozycje decyzji w jednej tożsamości = decyzja nierozstrzygnięta. Pozycja spoza zakresu
 * zostaje przy tożsamości zapisanej (przy innym przepisie rozłącznej z bieżącymi, bo wersja
 * przepisu jest pierwszym polem skrótu): linie decyzji są zajęte, pary nie ma.
 */
final class BankPositions
{
    /** @var array<string, array<string, mixed>> tożsamość → pozycja (współrzędne pierwszego pliku) */
    private array $byIdentity = [];
    /** @var array<string, string> klucz współrzędnych → tożsamość */
    private array $byCoordinates = [];
    /**
     * @var array<string, array<string, mixed>> tożsamość → fakty z pliku tylko w pamięci (opis W-7, rachunek
     *      kontrahenta i kod operacji W1, pola G-3 §36); kształt jak facts()
     */
    private array $facts = [];
    /** @var array<string, string> tożsamość szczegółu → tożsamość jego wpisu */
    private array $entryOf = [];

    private function __construct()
    {
    }

    /**
     * @param string $accountKey      klucz rachunku tożsamości (jak w silniku: identyfikator rachunku Dolibarra)
     * @param string $accountCurrency waluta rachunku (wykluczenie wpisu w innej walucie)
     * @param list<array{file: int, statementIndex: int, statement: CanonicalStatement}> $sources wyciągi
     *        biorące udział w przeliczeniu, po dopięciu camt.054, w kolejności plików
     */
    public static function of(string $accountKey, string $accountCurrency, array $sources): self
    {
        $positions = new self();
        foreach ($sources as $source) {
            $statement = $source['statement'];
            foreach (EntryIdentity::forStatement($accountKey, $statement) as $position => $identities) {
                $entry = $statement->entries[$position];
                $positions->add($identities['entry'], RecordedDecision::LEVEL_ENTRY, $source, $entry, null, (int) $entry->amountMinor);
                if (count($entry->details) <= 1 || ReconcileEngine::entryExclusion($entry, $accountCurrency) !== null) {
                    continue;
                }
                foreach ($identities['details'] as $detailPosition => $identity) {
                    $detail = $entry->details[$detailPosition];
                    if ($detail->amountMinor !== null) {
                        $positions->add($identity, RecordedDecision::LEVEL_DETAIL, $source, $entry, $detail, $detail->amountMinor);
                        $positions->entryOf[$identity] = $identities['entry'];
                    }
                }
            }
        }
        return $positions;
    }

    /** Skrót treści szczegółu: migawka, która odróżnia szczegóły paczki o równych kwotach. */
    public static function detailHash(CanonicalDetail $detail): string
    {
        return CanonicalHash::of($detail->toArray());
    }

    /**
     * @return array{identity: string, level: string, file: int, statementIndex: int, entryIndex: int, detailIndex: ?int,
     *               amountMinor: int, currency: string, bookingDate: string, detailHash: ?string}|null
     */
    public function find(string $identity): ?array
    {
        return $this->byIdentity[$identity] ?? null;
    }

    /**
     * Opis pozycji do ekranu wyniku (W-7, §31): nazwa kontrahenta i tytuł płatności z pliku, tylko
     * w pamięci. Wpis: sklejenie jego szczegółów regułą EntryText::combine() (bez tytułu szczegółów
     * `AddtlNtryInf`); szczegół: własny. Świadoma różnica wobec etykiety importu: parser trybu czyta
     * szczegóły ze wszystkich bloków `NtryDtls` i kierunek każdego szczegółu z jego `CdtDbtInd` (import:
     * pierwszy blok, kierunek wpisu). Null dla tożsamości spoza przeliczenia.
     *
     * @return array{name: string, text: string}|null
     */
    public function description(string $identity): ?array
    {
        $facts = $this->facts($identity);
        return $facts === null ? null : ['name' => $facts['name'], 'text' => $facts['text']];
    }

    /**
     * Fakty pozycji z pliku tylko w pamięci, dla kontraktu odczytu innych modułów (W1, §35; G-3, §36): opis
     * jak description(), rachunek kontrahenta, kod operacji i pola G-3. Wpis: rachunek wspólny szczegółów, które
     * go podają (CommonValue::of(), DH2-b), referencje wspólne wszystkich szczegółów (CommonValue::ofAll(), DH2b-b;
     * referencja strukturalna i jej typ jako para; wpis bez szczegółów nie ma referencji), kod wpisu;
     * szczegół: własny rachunek, własne referencje, własny kod albo kod wpisu (DH2-c). Data waluty, storno
     * i `AddtlNtryInf` zawsze z wpisu (DH2b-c). Null dla tożsamości spoza przeliczenia.
     *
     * @return array{name: string, text: string, counterpartyAccount: ?CounterpartyAccount, bankTransactionCode: ?BankTransactionCode,
     *               valueDate: ?string, reversal: bool, additionalInfo: ?string, structuredRef: ?string, structuredRefType: ?string,
     *               invoiceRefToken: ?string, endToEndId: ?string}|null
     */
    public function facts(string $identity): ?array
    {
        return $this->facts[$identity] ?? null;
    }

    /**
     * Zrzut obiektu (`print_r`, `var_dump`) bez faktów z pliku (nazwa, tytuł, rachunek kontrahenta,
     * `AddtlNtryInf`): tylko pozycje ze współrzędnymi.
     *
     * @return array{positions: list<array<string, mixed>>}
     */
    public function __debugInfo(): array
    {
        return ['positions' => $this->all()];
    }

    /** Tożsamość wpisu, do którego należy szczegół; null dla wpisu i tożsamości spoza przeliczenia. */
    public function entryIdentity(string $identity): ?string
    {
        return $this->entryOf[$identity] ?? null;
    }

    /**
     * Pozycje w kolejności przeliczenia (plik, wyciąg, wpis, szczegół), każda raz.
     *
     * @return list<array<string, mixed>> jak find()
     */
    public function all(): array
    {
        return array_values($this->byIdentity);
    }

    /** Pozycja pod współrzędnymi; null, gdy plik albo pozycja nie należy do przeliczenia. */
    public function at(int $file, int $statementIndex, int $entryIndex, ?int $detailIndex): ?array
    {
        $identity = $this->byCoordinates[self::key($file, $statementIndex, $entryIndex, $detailIndex)] ?? null;
        return $identity === null ? null : $this->byIdentity[$identity];
    }

    /**
     * @return array{assignments: list<PriorAssignment>, inScope: bool} przypisania silnika (jedno na
     *         pozycję banku decyzji) i to, czy którakolwiek pozycja decyzji należy do przeliczenia
     */
    public function translate(RecordedDecision $decision): array
    {
        $identities = [];
        $seen = [];
        $resolved = true;
        $inScope = false;
        foreach ($decision->bankItems as $item) {
            $position = $item['recipe'] === EntryIdentity::RECIPE
                ? $this->find($item['identity'])
                : $this->at($item['file'], $item['statementIndex'], $item['entryIndex'], $item['detailIndex']);
            $identity = $item['identity'];
            if ($position !== null) {
                $inScope = true;
                $identity = $position['identity'];
                $resolved = $resolved && self::sameSnapshot($item, $position);
            }
            $resolved = $resolved && !isset($seen[$identity]);
            $seen[$identity] = true;
            $identities[] = $identity;
        }
        $assignments = [];
        foreach ($identities as $identity) {
            $assignments[] = new PriorAssignment($decision->decisionId, $decision->type, $identity, $decision->ledgerLines, $resolved);
        }
        return ['assignments' => $assignments, 'inScope' => $inScope];
    }

    /**
     * @param array<string, mixed> $item
     * @param array<string, mixed> $position
     */
    private static function sameSnapshot(array $item, array $position): bool
    {
        foreach (['level', 'amountMinor', 'currency', 'bookingDate', 'detailHash'] as $field) {
            if ($item[$field] !== $position[$field]) {
                return false;
            }
        }
        return true;
    }

    /** @param array{file: int, statementIndex: int} $source */
    private function add(string $identity, string $level, array $source, CanonicalEntry $entry, ?CanonicalDetail $detail, int $amountMinor): void
    {
        $detailIndex = $detail === null ? null : $detail->detailIndex;
        $this->byCoordinates[self::key($source['file'], $source['statementIndex'], $entry->entryIndex, $detailIndex)] = $identity;
        if (isset($this->byIdentity[$identity])) {
            return;
        }
        $entryFacts = [
            'valueDate'      => $entry->valueDate,
            'reversal'       => $entry->reversal,
            'additionalInfo' => $entry->additionalInfo === '' ? null : $entry->additionalInfo,
        ];
        if ($detail === null) {
            $text = EntryText::combine(array_map(
                static fn(CanonicalDetail $d): array => ['text' => $d->remittanceText, 'name' => $d->counterpartyName],
                $entry->details
            ), $entry->additionalInfo);
            $common = static fn(callable $field) => CommonValue::ofAll(array_map($field, $entry->details));
            $reference = $common(static fn(CanonicalDetail $d): ?array => $d->structuredRef === null ? null : [$d->structuredRef, $d->structuredRefType]);
            $this->facts[$identity] = [
                'name'                => $text['owner'],
                'text'                => $text['label'],
                'counterpartyAccount' => CounterpartyAccount::common(array_map(
                    static fn(CanonicalDetail $d): ?CounterpartyAccount => $d->counterpartyAccount,
                    $entry->details
                )),
                'bankTransactionCode' => $entry->bankTransactionCode,
            ] + $entryFacts + [
                'structuredRef'     => $reference[0] ?? null,
                'structuredRefType' => $reference[1] ?? null,
                'invoiceRefToken'   => $common(static fn(CanonicalDetail $d): ?string => $d->invoiceRefToken),
                'endToEndId'        => $common(static fn(CanonicalDetail $d): ?string => $d->endToEndId),
            ];
        } else {
            $this->facts[$identity] = [
                'name'                => $detail->counterpartyName,
                'text'                => $detail->remittanceText,
                'counterpartyAccount' => $detail->counterpartyAccount,
                'bankTransactionCode' => $detail->bankTransactionCode ?? $entry->bankTransactionCode,
            ] + $entryFacts + [
                'structuredRef'     => $detail->structuredRef,
                'structuredRefType' => $detail->structuredRefType,
                'invoiceRefToken'   => $detail->invoiceRefToken,
                'endToEndId'        => $detail->endToEndId,
            ];
        }
        $this->byIdentity[$identity] = [
            'identity'       => $identity,
            'level'          => $level,
            'file'           => $source['file'],
            'statementIndex' => $source['statementIndex'],
            'entryIndex'     => $entry->entryIndex,
            'detailIndex'    => $detailIndex,
            'amountMinor'    => $amountMinor,
            'currency'       => $detail === null ? $entry->currency : $detail->currency,
            'bookingDate'    => $entry->bookingDate,
            'detailHash'     => $detail === null ? null : self::detailHash($detail),
        ];
    }

    private static function key(int $file, int $statementIndex, int $entryIndex, ?int $detailIndex): string
    {
        return $file . ':' . $statementIndex . ':' . $entryIndex . ':' . ($detailIndex ?? '-');
    }
}
