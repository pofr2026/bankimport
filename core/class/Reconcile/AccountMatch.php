<?php

namespace BankImport\Reconcile;

require_once __DIR__ . '/CanonicalStatement.php';
require_once __DIR__ . '/StatementChecks.php';
require_once __DIR__ . '/StrongIds.php';
require_once __DIR__ . '/../IbanPseudonymizer.php';

use BankImport\IbanPseudonymizer;

/**
 * Kontrola `account_match` (docs/specs/tryb-uzgadniaj.md §6, UZG-27, §26): czy wyciąg z pliku
 * należy do rachunku Dolibarra, dla którego liczy się uzgodnienie. Czysta klasa: dane rachunku
 * Dolibarra (waluta, IBAN, numer rachunku) podaje klej; porównanie odbywa się w pamięci,
 * a rekord nie zawiera żadnego identyfikatora rachunku, tylko kod powodu.
 *
 * Porównanie identyfikatora tego rodzaju, który niesie plik: IBAN z IBAN w postaci kanonicznej
 * (IbanPseudonymizer::canonicalize(): same litery i cyfry, bo tylko z nich składa się IBAN),
 * `Othr/Id` z numerem rachunku Dolibarra bez białych znaków i wielkimi literami
 * (StrongIds::normalize(); to dowolny tekst, więc interpunkcja zostaje).
 * Brak identyfikatora po którejkolwiek stronie blokuje, bo bez porównania plik obcego rachunku
 * przeszedłby jak własny. Identyfikator jest sprawdzany przed walutą: rekord niesie jeden powód.
 */
final class AccountMatch
{
    public const CHECK = 'account_match';

    public const DETAIL_FILE_ACCOUNT_ID_MISSING   = 'file_account_id_missing';
    public const DETAIL_LEDGER_ACCOUNT_ID_MISSING = 'ledger_account_id_missing';
    public const DETAIL_ACCOUNT_ID_MISMATCH       = 'account_id_mismatch';
    public const DETAIL_CURRENCY_MISMATCH         = 'currency_mismatch';

    /**
     * @param string  $ledgerCurrency      waluta rachunku Dolibarra
     * @param ?string $ledgerIban          IBAN rachunku Dolibarra w dowolnym zapisie
     * @param ?string $ledgerAccountNumber numer rachunku Dolibarra (dla pliku z `Othr/Id`)
     * @return array{check: string, stmt: ?string, status: string, ref: ?string, expected: mixed, actual: mixed, detail: string}
     */
    public static function check(
        CanonicalStatement $statement,
        string $ledgerCurrency,
        ?string $ledgerIban,
        ?string $ledgerAccountNumber
    ): array {
        $detail = self::identifierProblem($statement, $ledgerIban, $ledgerAccountNumber);
        if ($detail !== null) {
            return self::mismatch($statement, $detail, null, null);
        }
        if ($statement->accountCurrency !== $ledgerCurrency) {
            return self::mismatch($statement, self::DETAIL_CURRENCY_MISMATCH, $ledgerCurrency, $statement->accountCurrency);
        }
        return StatementChecks::record(self::CHECK, $statement->statementId, StatementChecks::STATUS_OK, null, null, null, '');
    }

    /** Kod powodu niezgodności identyfikatora; null, gdy identyfikatory są zgodne. */
    private static function identifierProblem(CanonicalStatement $statement, ?string $ledgerIban, ?string $ledgerAccountNumber): ?string
    {
        if ($statement->accountIban !== null) {
            $fileId = IbanPseudonymizer::canonicalize($statement->accountIban);
            $ledgerId = IbanPseudonymizer::canonicalize((string) $ledgerIban);
        } else {
            $fileId = StrongIds::normalize((string) $statement->accountOtherId);
            $ledgerId = StrongIds::normalize((string) $ledgerAccountNumber);
        }
        if ($fileId === '') {
            return self::DETAIL_FILE_ACCOUNT_ID_MISSING;
        }
        if ($ledgerId === '') {
            return self::DETAIL_LEDGER_ACCOUNT_ID_MISSING;
        }
        return $fileId === $ledgerId ? null : self::DETAIL_ACCOUNT_ID_MISMATCH;
    }

    /** @return array{check: string, stmt: ?string, status: string, ref: ?string, expected: mixed, actual: mixed, detail: string} */
    private static function mismatch(CanonicalStatement $statement, string $detail, ?string $expected, ?string $actual): array
    {
        return StatementChecks::record(self::CHECK, $statement->statementId, StatementChecks::STATUS_MISMATCH, null, $expected, $actual, $detail);
    }
}
