<?php

namespace BankImport\Reconcile;

require_once __DIR__ . '/AccountMatch.php';
require_once __DIR__ . '/CamtDetailLinker.php';
require_once __DIR__ . '/CamtParser.php';
require_once __DIR__ . '/CanonicalDocument.php';
require_once __DIR__ . '/LedgerAccount.php';
require_once __DIR__ . '/LedgerSource.php';
require_once __DIR__ . '/MatchInput.php';
require_once __DIR__ . '/MatchRules.php';
require_once __DIR__ . '/ReconcileEngine.php';
require_once __DIR__ . '/ReconcileOutcome.php';
require_once __DIR__ . '/StatementChecks.php';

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
 */
final class ReconcileService
{
    /** Żaden wyciąg camt.053 nie przeszedł odczytu i kontroli blokujących. */
    public const REFUSED_NO_USABLE_STATEMENT = 'no_usable_statement';

    /**
     * @param list<string>          $contents treści plików camt.053 i camt.054 w kolejności podania
     * @param array<string, string> $settings surowe teksty stałych modułu (MatchRules::SETTINGS)
     */
    public static function run(LedgerAccount $account, LedgerSource $ledger, array $contents, array $settings): ReconcileOutcome
    {
        $files = [];
        $checked = [];
        $usable = [CanonicalDocument::TYPE_STATEMENT => [], CanonicalDocument::TYPE_NOTIFICATION => []];
        $ofAccount = [];
        foreach (array_values($contents) as $file => $content) {
            $parsed = CamtParser::parse($content);
            $document = $parsed->document;
            $files[] = ['file' => $file, 'messageType' => $document === null ? null : $document->messageType, 'errors' => $parsed->errors];
            foreach ($document === null ? [] : $document->statements as $statement) {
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
                }
            }
        }
        $continuity = StatementChecks::continuity($ofAccount);
        $refused = static fn(string $code, ?array $link = null, ?MatchRules $rules = null): ReconcileOutcome
            => new ReconcileOutcome($code, $files, $checked, $continuity, $link, $rules, null);

        if ($usable[CanonicalDocument::TYPE_STATEMENT] === []) {
            return $refused(self::REFUSED_NO_USABLE_STATEMENT);
        }
        $linked = CamtDetailLinker::link($usable[CanonicalDocument::TYPE_STATEMENT], $usable[CanonicalDocument::TYPE_NOTIFICATION]);
        // Wyciągi po dopięciu idą do silnika; w wyniku zostaje tylko raport dopięcia.
        $link = array_diff_key($linked->toArray(), ['statements' => true]);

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
            return $refused(MatchRules::INVALID_SETTINGS, $link);
        }

        try {
            $lines = $ledger->lines($rules->ledgerFrom(), $rules->ledgerTo());
            $balance = $ledger->balanceAt($rules->periodTo);
        } catch (\RuntimeException $e) {
            return $refused(LedgerSource::UNREADABLE, $link, $rules);
        }

        try {
            $input = new MatchInput($account->entity, $account->accountId, $account->currency, $linked->statements, $lines, [], $rules, $balance);
        } catch (\InvalidArgumentException $e) {
            // MatchInput::MIXED_ACCOUNTS: wyciągi zgodne z rachunkiem, ale zapisane różnie
            // (np. wielkość liter IBAN); DUPLICATE_LEDGER_LINE_ID: strona Dolibarra niespójna.
            return $refused($e->getMessage(), $link, $rules);
        }
        return new ReconcileOutcome(null, $files, $checked, $continuity, $link, $rules, ReconcileEngine::match($input));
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
