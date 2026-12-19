<?php

namespace BankImport\Reconcile;

require_once __DIR__ . '/AccountMatch.php';
require_once __DIR__ . '/CanonicalDocument.php';
require_once __DIR__ . '/LedgerAccount.php';
require_once __DIR__ . '/StatementChecks.php';
require_once __DIR__ . '/StatementFingerprint.php';
require_once __DIR__ . '/StrongIds.php';
require_once __DIR__ . '/../IbanPseudonymizer.php';

use BankImport\IbanPseudonymizer;

/**
 * Czysta część rejestru wyciągów trybu `reconcile` (docs/specs/tryb-uzgadniaj.md §25.4 2C, §29;
 * W-4, W-5): z jednego pliku wybiera wyciągi i awiza rachunku Dolibarra, wylicza wartości ich
 * nagłówków i odcisk oraz rozstrzyga, czy każdy jest nowy, powtórzony, czy w konflikcie z już
 * zarejestrowanymi. Bazy i pliku nie dotyka; zapisuje klej (EvidenceRegistry).
 *
 * - Należy do rachunku tylko to, co przechodzi `account_match` (AccountMatch, ta sama kontrola co
 *   przy przeliczeniu): wyciąg innego rachunku albo waluty nie zostawia w bazie śladu, bo zapisanie
 *   go wymagałoby numeru rachunku z pliku (UZG-63).
 * - Nagłówek nie zawiera numeru rachunku. Identyfikator wyciągu (`Stmt/Id`, wolny tekst banku)
 *   może go zawierać; każde wystąpienie IBAN albo `Othr/Id` rachunku z pliku (w zapisie, który
 *   AccountMatch uznaje za ten sam numer) zastępuje MASK.
 * - Odcisk to StatementFingerprint dla klucza rachunku Dolibarra. Awizo (camt.054) nie ma klucza
 *   okresu: kilka awiz z tego samego okna to zwykły przypadek, nie sprzeczność.
 * - Kolejne wyciągi tego samego pliku są porównywane także ze sobą (ten sam wyciąg dwa razy
 *   w jednym pliku to powtórzenie).
 */
final class StatementRegister
{
    /** Zastępuje numer rachunku w identyfikatorze wyciągu; jeden znak, więc tekst się nie wydłuża. */
    public const MASK = '*';

    /** Tekst nagłówka dłuższy niż granica ISO 20022 (kolumny mają dokładnie te długości). */
    public const REFUSED_FIELD_TOO_LONG = 'statement_field_too_long';

    /**
     * Granice tekstów nagłówka: `Stmt/Id` Max35Text, numery kolejne Number (18 cyfr), kod
     * `CpyDplctInd` i waluta. Długości kolumn w SQL są im równe (RegisterSchemaTest).
     */
    public const FIELD_LIMITS = [
        'statement_id'      => 35,
        'electronic_seq_nb' => 18,
        'legal_seq_nb'      => 18,
        'copy_duplicate'    => 4,
        'currency'          => 3,
    ];

    /** Kolumny nagłówka w kolejności wartości plan()['header']. */
    public const HEADER_COLUMNS = [
        'message_type', 'statement_id', 'electronic_seq_nb', 'legal_seq_nb', 'copy_duplicate', 'currency',
        'date_from', 'date_to', 'opening_balance', 'closing_balance', 'entry_count',
        'fingerprint', 'period_key', 'fingerprint_recipe',
    ];

    /**
     * @param list<StatementFingerprint> $known odciski wyciągów rachunku już zarejestrowanych
     * @return list<array{index: int, classification: string, fingerprint: StatementFingerprint, header: array<string, mixed>}>
     *         `index` to pozycja wyciągu albo awiza w pliku (współrzędne źródła); wyciągi innych
     *         rachunków nie występują
     * @throws \InvalidArgumentException REFUSED_FIELD_TOO_LONG
     */
    public static function plan(CanonicalDocument $document, LedgerAccount $account, array $known): array
    {
        $plan = [];
        foreach ($document->statements as $index => $statement) {
            $match = AccountMatch::check($statement, $account->currency, $account->iban, $account->accountNumber);
            if ($match['status'] !== StatementChecks::STATUS_OK) {
                continue;
            }
            $fingerprint = StatementFingerprint::of((string) $account->accountId, $statement);
            if ($document->messageType === CanonicalDocument::TYPE_NOTIFICATION) {
                $fingerprint = $fingerprint->withoutPeriod();
            }
            $header = array_combine(self::HEADER_COLUMNS, [
                $document->messageType,
                self::masked($statement),
                $statement->electronicSeqNb,
                $statement->legalSeqNb,
                $statement->copyDuplicateIndicator,
                $statement->accountCurrency,
                $statement->dateFrom,
                $statement->dateTo,
                $statement->openingBalanceMinor,
                $statement->closingBalanceMinor,
                count($statement->entries),
                $fingerprint->content,
                $fingerprint->periodKey,
                StatementFingerprint::RECIPE,
            ]);
            foreach (self::FIELD_LIMITS as $column => $limit) {
                if ($header[$column] !== null && mb_strlen($header[$column], 'UTF-8') > $limit) {
                    throw new \InvalidArgumentException(self::REFUSED_FIELD_TOO_LONG);
                }
            }
            $plan[] = [
                'index'          => $index,
                'classification' => $fingerprint->classify($known),
                'fingerprint'    => $fingerprint,
                'header'         => $header,
            ];
            $known[] = $fingerprint;
        }
        return $plan;
    }

    /** Identyfikator wyciągu bez numeru rachunku z pliku. */
    private static function masked(CanonicalStatement $statement): string
    {
        $patterns = [];
        // Ten sam numer w zapisie, który AccountMatch uznaje za równy: IBAN bez znaków spoza liter
        // i cyfr, `Othr/Id` bez białych znaków; wielkość liter bez znaczenia.
        if ($statement->accountIban !== null) {
            $patterns[] = self::spread(IbanPseudonymizer::canonicalize($statement->accountIban), '[^A-Za-z0-9]*');
        }
        if ($statement->accountOtherId !== null) {
            $patterns[] = self::spread(StrongIds::normalize($statement->accountOtherId), '\s*');
        }
        $text = $statement->statementId;
        foreach (array_filter($patterns) as $pattern) {
            $text = (string) preg_replace($pattern, self::MASK, $text);
        }
        return $text;
    }

    /** Wzorzec znaków $value w kolejności, z dowolnym $separator między nimi; null dla pustej. */
    private static function spread(string $value, string $separator): ?string
    {
        if ($value === '') {
            return null;
        }
        $characters = preg_split('//u', $value, -1, PREG_SPLIT_NO_EMPTY);
        return '/' . implode($separator, array_map(static fn(string $c): string => preg_quote($c, '/'), $characters)) . '/iu';
    }
}
