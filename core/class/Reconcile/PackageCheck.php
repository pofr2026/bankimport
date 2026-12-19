<?php

namespace BankImport\Reconcile;

require_once __DIR__ . '/AccountMatch.php';
require_once __DIR__ . '/AccountModePolicy.php';
require_once __DIR__ . '/CamtParser.php';
require_once __DIR__ . '/ContainerPolicy.php';
require_once __DIR__ . '/LedgerAccount.php';
require_once __DIR__ . '/StatementChecks.php';
require_once __DIR__ . '/StatementRegister.php';

/**
 * Kontrola paczki EBICS w pamięci, po przyjęciu listy plików kontenera przez ContainerPolicy
 * (docs/specs/odbior-ebics.md §7.2, §21.2 pkt 5): każdy plik parsowany CamtParser, każdy wyciąg
 * przypisany do rachunku Dolibarra użytkownika EBICS (AccountMatch), kontrole wyciągu te same co
 * dla wgranego pliku (StatementChecks z rekordem account_match, jak ReconcileService), dla rachunku
 * w trybie `reconcile` plan rejestru (StatementRegister). Paczka jest kompletna tylko, gdy przeszły
 * wszystkie pliki (D63-b): wtedy klej rejestruje pliki dla rachunków `reconcile`, a pliki rachunków
 * `import` są wyłącznie do ręcznego importu (§9).
 *
 * Wynik niesie kody i pozycje plików, nigdy numer rachunku ani tekst z pliku.
 */
final class PackageCheck
{
    public const STATE_COMPLETE = 'complete';
    public const STATE_INCOMPLETE = 'incomplete';
    public const STATE_PARSE_FAILED = 'parse_failed';

    /** Wynik pliku bez problemu. */
    public const OUTCOME_OK = 'ok';

    /** Plik nie jest komunikatem camt przyjętym przez parser (§7.3). */
    public const PARSE_FAILED = 'parse_failed';
    /** Wyciąg rachunku, którego nie ma wśród rachunków użytkownika EBICS. */
    public const ACCOUNT_UNKNOWN = 'account_unknown';
    /** Numer rachunku zgodny z rachunkiem użytkownika EBICS, waluta inna. */
    public const CURRENCY_MISMATCH = 'currency_mismatch';
    /** Wyciąg rachunku bez wybranego trybu (D63-f): administrator wybiera tryb, potem ponowne przetworzenie. */
    public const ACCOUNT_MODE_UNSET = 'account_mode_unset';
    /** Kontrola blokująca wyciągu (§6), np. równanie sald. */
    public const STATEMENT_CHECKS_BLOCKING = 'statement_checks_blocking';

    /**
     * @param array<int, string> $contents treść każdego pliku według pozycji w kontenerze
     * @param list<array{account: LedgerAccount, mode: string}> $accounts rachunki Dolibarra użytkownika EBICS
     * @return array{state: string, reason: ?string, reasonEntry: ?int, entries: array<int, array{sha256: string, size: int,
     *               statements: int, outcome: string, register: list<int>, manualImport: bool}>}
     *         `register`: rachunki `reconcile`, dla których plik ma wyciąg; `manualImport`: plik ma wyciąg rachunku `import`
     */
    public static function check(array $contents, array $accounts): array
    {
        ksort($contents);
        $entries = [];
        $state = $contents === [] ? self::STATE_INCOMPLETE : self::STATE_COMPLETE;
        $reason = $contents === [] ? ContainerPolicy::EMPTY : null;
        $reasonEntry = null;
        foreach ($contents as $index => $content) {
            $entry = self::entry($content, $accounts);
            $entries[$index] = $entry;
            if ($entry['outcome'] === self::OUTCOME_OK) {
                continue;
            }
            // Błąd parsera ma pierwszeństwo (§7.3: paczka do ponownego przetworzenia po poprawce modułu).
            if ($entry['outcome'] === self::PARSE_FAILED && $state !== self::STATE_PARSE_FAILED) {
                [$state, $reason, $reasonEntry] = [self::STATE_PARSE_FAILED, self::PARSE_FAILED, $index];
            } elseif ($state === self::STATE_COMPLETE) {
                [$state, $reason, $reasonEntry] = [self::STATE_INCOMPLETE, $entry['outcome'], $index];
            }
        }
        return ['state' => $state, 'reason' => $reason, 'reasonEntry' => $reasonEntry, 'entries' => $entries];
    }

    /** Czy wynik pozwala zarejestrować pliki paczki (całość albo nic, D63-b). */
    public static function registers(array $result): bool
    {
        return $result['state'] === self::STATE_COMPLETE;
    }

    /**
     * @param list<array{account: LedgerAccount, mode: string}> $accounts
     * @return array{sha256: string, size: int, statements: int, outcome: string, register: list<int>, manualImport: bool}
     */
    private static function entry(string $content, array $accounts): array
    {
        $entry = ['sha256' => hash('sha256', $content), 'size' => strlen($content), 'statements' => 0,
            'outcome' => self::OUTCOME_OK, 'register' => [], 'manualImport' => false];
        $document = CamtParser::parse($content)->document;
        if ($document === null) {
            $entry['outcome'] = self::PARSE_FAILED;
            return $entry;
        }
        $entry['statements'] = count($document->statements);
        foreach ($document->statements as $statement) {
            $problem = self::statementProblem($statement, $accounts, $entry);
            if ($problem !== null) {
                $entry['outcome'] = $problem;
                return $entry;
            }
        }
        // Plan rejestru (bez znanych odcisków) odmawia tak samo, jak odmówiłby ingest() (np. za długie pole).
        foreach ($accounts as $assigned) {
            if (in_array($assigned['account']->accountId, $entry['register'], true)) {
                try {
                    StatementRegister::plan($document, $assigned['account'], []);
                } catch (\InvalidArgumentException $e) {
                    // Only the refusal ingest() turns into a refusal too; anything else is a fault, as there.
                    if ($e->getMessage() !== StatementRegister::REFUSED_FIELD_TOO_LONG) {
                        throw $e;
                    }
                    $entry['outcome'] = StatementRegister::REFUSED_FIELD_TOO_LONG;
                    return $entry;
                }
            }
        }
        return $entry;
    }

    /**
     * Pierwszy problem wyciągu albo null; przypisane rachunki dopisywane do $entry.
     *
     * @param list<array{account: LedgerAccount, mode: string}> $accounts
     * @param array{register: list<int>, manualImport: bool} $entry
     */
    private static function statementProblem(CanonicalStatement $statement, array $accounts, array &$entry): ?string
    {
        $matched = false;
        $currencyOnly = false;
        foreach ($accounts as $assigned) {
            $account = $assigned['account'];
            $match = AccountMatch::check($statement, $account->currency, $account->iban, $account->accountNumber);
            if ($match['status'] !== StatementChecks::STATUS_OK) {
                $currencyOnly = $currencyOnly || $match['detail'] === AccountMatch::DETAIL_CURRENCY_MISMATCH;
                continue;
            }
            $matched = true;
            if (StatementChecks::isBlocking(array_merge(StatementChecks::run($statement), [$match]))) {
                return self::STATEMENT_CHECKS_BLOCKING;
            }
            $mode = AccountModePolicy::normalize($assigned['mode']);
            if ($mode === AccountModePolicy::MODE_RECONCILE) {
                if (!in_array($account->accountId, $entry['register'], true)) {
                    $entry['register'][] = $account->accountId;
                }
            } elseif ($mode === AccountModePolicy::MODE_IMPORT) {
                $entry['manualImport'] = true;
            } else {
                return self::ACCOUNT_MODE_UNSET;
            }
        }
        if (!$matched) {
            return $currencyOnly ? self::CURRENCY_MISMATCH : self::ACCOUNT_UNKNOWN;
        }
        return null;
    }
}
