<?php

namespace BankImport\Reconcile;

require_once __DIR__ . '/AccountMatch.php';
require_once __DIR__ . '/BankPositions.php';
require_once __DIR__ . '/CamtDetailLinker.php';
require_once __DIR__ . '/CamtParser.php';
require_once __DIR__ . '/CanonicalDocument.php';
require_once __DIR__ . '/LedgerAccount.php';
require_once __DIR__ . '/LedgerSource.php';
require_once __DIR__ . '/MatchInput.php';
require_once __DIR__ . '/MatchRules.php';
require_once __DIR__ . '/ReconcileEngine.php';
require_once __DIR__ . '/ReconcileOutcome.php';
require_once __DIR__ . '/RecordedDecision.php';
require_once __DIR__ . '/StatementChecks.php';
require_once __DIR__ . '/StatementRegister.php';

/**
 * Jedno przeliczenie uzgodnienia z podanych treści plików (docs/specs/tryb-uzgadniaj.md §25.3
 * E11, E14; §28): parser, kontrole wyciągu z `account_match`, ciągłość, dopięcie camt.054,
 * okres i reguły z konfiguracji, linie i saldo Dolibarra, silnik. Niczego nie zapisuje
 * i niczego nie buforuje; stronę Dolibarra dostaje przez LedgerSource, a rachunek, tryb
 * i konfigurację sprawdza klej przed wywołaniem.
 *
 * Wyciąg albo awizo, które nie przeszło `account_match` albo innej kontroli blokującej (§6),
 * jest w wyniku z kontrolami i nie bierze udziału w parowaniu; plik, którego nie da się
 * odczytać, jest w wyniku z kodami błędów. Przeliczenie odbywa się, gdy zostaje choć jeden
 * wyciąg camt.053; wtedy strona Dolibarra jest czytana raz, w oknie wynikającym z reguł.
 * Linie i saldo to dwa odczyty bez wspólnej transakcji: linia dopisana między nimi daje
 * chwilową różnicę mostka, którą usuwa następne przeliczenie (bez bufora, §7.5).
 *
 * Zapisane decyzje (§30.2) przekłada BankPositions; do silnika idą tylko te, które dotyczą
 * przeliczenia (pozycja banku w zakresie albo linia w oknie dat), a ich linie spoza okna są
 * doczytywane po identyfikatorze: decyzja `manual_pair` może łączyć linię spoza okna (§7.6),
 * a brak linii w odczycie silnik uznaje za usunięcie (`stale_assignment`).
 */
final class ReconcileService
{
    /**
     * Pola wyniku z identyfikatorem wyciągu albo awiza z pliku, który bywa numerem rachunku
     * (np. IBAN w `Stmt/Id`): maskowane jak w rejestrze (StatementRegister::mask(), UZG-63).
     * Rekordy ciągłości niosą identyfikator poprzednika także w `detail`.
     */
    private const ID_FIELDS = ['statementId', 'stmt', 'notificationId'];
    private const CONTINUITY_ID_FIELDS = ['stmt', 'detail'];

    /** Żaden wyciąg camt.053 nie przeszedł odczytu i kontroli blokujących. */
    public const REFUSED_NO_USABLE_STATEMENT = 'no_usable_statement';

    /**
     * @param array<int, string>     $contents  treści plików camt.053 i camt.054 w kolejności podania; klucz
     *                                         to klucz pliku w wyniku i we współrzędnych decyzji (w kleju
     *                                         identyfikator dowodu)
     * @param array<string, string>  $settings  surowe teksty stałych modułu (MatchRules::SETTINGS)
     * @param list<RecordedDecision> $decisions obowiązujące decyzje rachunku
     */
    public static function run(LedgerAccount $account, LedgerSource $ledger, array $contents, array $settings, array $decisions = []): ReconcileOutcome
    {
        $files = [];
        $checked = [];
        $usable = [CanonicalDocument::TYPE_STATEMENT => [], CanonicalDocument::TYPE_NOTIFICATION => []];
        $ofAccount = [];
        $sources = [];
        // Numery rachunku do maskowania: rachunek Dolibarra i rachunek każdego wyciągu z plików.
        $numbers = [$account->iban . '|' . $account->accountNumber => [$account->iban, $account->accountNumber]];
        foreach ($contents as $file => $content) {
            $parsed = CamtParser::parse($content);
            $document = $parsed->document;
            $files[] = ['file' => $file, 'messageType' => $document === null ? null : $document->messageType, 'errors' => $parsed->errors];
            foreach ($document === null ? [] : $document->statements as $statementIndex => $statement) {
                $numbers[$statement->accountIban . '|' . $statement->accountOtherId] = [$statement->accountIban, $statement->accountOtherId];
                $records = StatementChecks::run($statement);
                $accountMatch = AccountMatch::check($statement, $account->currency, $account->iban, $account->accountNumber);
                $records[] = $accountMatch;
                $blocking = StatementChecks::isBlocking($records);
                $checked[] = [
                    'file'        => $file,
                    'messageType' => $document->messageType,
                    'statementId' => $statement->statementId,
                    'blocking'    => $blocking,
                    'checks'      => $records,
                ];
                $isStatement = $document->messageType === CanonicalDocument::TYPE_STATEMENT;
                if ($isStatement && $accountMatch['status'] === StatementChecks::STATUS_OK) {
                    $ofAccount[] = $statement;
                }
                if (!$blocking) {
                    $usable[$document->messageType][] = $statement;
                    if ($isStatement) {
                        $sources[] = ['file' => $file, 'statementIndex' => $statementIndex];
                    }
                }
            }
        }
        $continuity = self::withoutNumbers(StatementChecks::continuity($ofAccount, (string) $account->accountId), self::CONTINUITY_ID_FIELDS, $numbers);
        $checked = self::withoutNumbers($checked, self::ID_FIELDS, $numbers);
        $refused = static fn(string $code, ?array $link = null, ?MatchRules $rules = null, ?BankPositions $positions = null, array $assignments = [], array $unplaced = []): ReconcileOutcome
            => new ReconcileOutcome($code, $files, $checked, $continuity, $link, $rules, null, $positions, $assignments, $unplaced);

        if ($usable[CanonicalDocument::TYPE_STATEMENT] === []) {
            return $refused(self::REFUSED_NO_USABLE_STATEMENT);
        }
        $linked = CamtDetailLinker::link($usable[CanonicalDocument::TYPE_STATEMENT], $usable[CanonicalDocument::TYPE_NOTIFICATION]);
        // Wyciągi po dopięciu idą do silnika; w wyniku zostaje tylko raport dopięcia.
        $link = self::withoutNumbers(array_diff_key($linked->toArray(), ['statements' => true]), self::ID_FIELDS, $numbers);
        // Dopięcie zachowuje kolejność wyciągów, więc współrzędne idą za nimi pozycja w pozycję.
        foreach ($linked->statements as $position => $statement) {
            $sources[$position]['statement'] = $statement;
        }
        $positions = BankPositions::of((string) $account->accountId, $account->currency, $sources);
        $translated = array_map(static fn(RecordedDecision $decision): array => $positions->translate($decision), $decisions);
        $assignments = array_merge([], ...array_column($translated, 'assignments'));
        $unplaced = [];
        foreach ($translated as $index => $translation) {
            if (!$translation['inScope'] || !$translation['assignments'][0]->resolved) {
                $unplaced[] = $decisions[$index]->decisionId;
            }
        }

        [$periodFrom, $periodTo] = self::period($linked->statements);
        if ($periodFrom === null) {
            return $refused(self::REFUSED_NO_USABLE_STATEMENT, $link);
        }
        try {
            $rules = MatchRules::fromSettings($settings, $periodFrom, $periodTo);
        } catch (\InvalidArgumentException $e) {
            if ($e->getMessage() !== MatchRules::INVALID_SETTINGS) {
                throw $e;
            }
            return $refused(MatchRules::INVALID_SETTINGS, $link, null, $positions, $assignments, $unplaced);
        }

        try {
            $lines = $ledger->lines($rules->ledgerFrom(), $rules->ledgerTo());
            [$relevant, $missing] = self::relevantDecisions($translated, $decisions, $lines);
            if ($missing !== []) {
                $lines = array_merge($lines, $ledger->linesById($missing));
            }
            $balance = $ledger->balanceAt($rules->periodTo);
        } catch (\RuntimeException $e) {
            return $refused(LedgerSource::UNREADABLE, $link, $rules, $positions, $assignments, $unplaced);
        }

        try {
            $input = new MatchInput($account->entity, $account->accountId, $account->currency, $linked->statements, $lines, $relevant, $rules, $balance);
        } catch (\InvalidArgumentException $e) {
            // MatchInput::MIXED_ACCOUNTS: wyciągi zgodne z rachunkiem, ale zapisane różnie
            // (np. wielkość liter IBAN); DUPLICATE_LEDGER_LINE_ID: strona Dolibarra niespójna.
            return $refused($e->getMessage(), $link, $rules, $positions, $assignments, $unplaced);
        }
        return new ReconcileOutcome(null, $files, $checked, $continuity, $link, $rules, ReconcileEngine::match($input), $positions, $assignments, $unplaced, $lines);
    }

    /**
     * $records z polami $fields (na każdym poziomie) bez numerów rachunku z $numbers.
     *
     * @param array<mixed>                       $records
     * @param list<string>                       $fields
     * @param list<array{0: ?string, 1: ?string}> $numbers IBAN i `Othr/Id`
     * @return array<mixed>
     */
    private static function withoutNumbers(array $records, array $fields, array $numbers): array
    {
        foreach ($records as $key => $value) {
            if (is_array($value)) {
                $records[$key] = self::withoutNumbers($value, $fields, $numbers);
            } elseif (is_string($value) && in_array($key, $fields, true)) {
                foreach ($numbers as [$iban, $otherId]) {
                    $value = StatementRegister::mask($value, $iban, $otherId);
                }
                $records[$key] = $value;
            }
        }
        return $records;
    }

    /**
     * Przypisania decyzji dotyczących przeliczenia (pozycja banku w zakresie albo linia wczytana
     * w oknie) i identyfikatory ich linii, których nie ma w oknie.
     *
     * @param list<array{assignments: list<PriorAssignment>, inScope: bool}> $translated
     * @param list<RecordedDecision> $decisions
     * @param list<LedgerLine>       $lines
     * @return array{0: list<PriorAssignment>, 1: list<int>}
     */
    private static function relevantDecisions(array $translated, array $decisions, array $lines): array
    {
        $loaded = array_flip(array_map(static fn(LedgerLine $line): int => $line->id, $lines));
        $relevant = [];
        $missing = [];
        foreach ($decisions as $index => $decision) {
            $lineIds = $decision->ledgerLineIds();
            if (!$translated[$index]['inScope'] && array_intersect_key(array_flip($lineIds), $loaded) === []) {
                continue;
            }
            $relevant[] = $translated[$index]['assignments'];
            foreach ($lineIds as $lineId) {
                if (!isset($loaded[$lineId])) {
                    $missing[$lineId] = $lineId;
                }
            }
        }
        sort($missing);
        return [array_merge([], ...$relevant), array_values($missing)];
    }

    /**
     * Okres uzgodnienia: suma okresów `FrToDt` wyciągów (§8); wyciąg bez `FrToDt` wnosi daty
     * księgowania swoich wpisów (pole jest w standardzie opcjonalne).
     *
     * @param list<CanonicalStatement> $statements
     * @return array{0: ?string, 1: ?string} [od, do]; oba null, gdy nie ma żadnej daty
     */
    private static function period(array $statements): array
    {
        $dates = [];
        foreach ($statements as $statement) {
            $bookingDates = array_map(static fn(CanonicalEntry $entry): string => $entry->bookingDate, $statement->entries);
            $dates[] = $statement->dateFrom ?? ($bookingDates === [] ? null : min($bookingDates));
            $dates[] = $statement->dateTo ?? ($bookingDates === [] ? null : max($bookingDates));
        }
        $dates = array_filter($dates, static fn(?string $date): bool => $date !== null);
        return $dates === [] ? [null, null] : [min($dates), max($dates)];
    }
}
