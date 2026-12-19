<?php

namespace BankImport\Reconcile;

require_once __DIR__ . '/ImmutableProperties.php';
require_once __DIR__ . '/CanonicalStatement.php';
require_once __DIR__ . '/CanonicalHash.php';

/**
 * Odcisk treści ekonomicznej wyciągu (docs/specs/odbior-ebics.md §7.4): pozwala rozpoznać ten
 * sam wyciąg przysłany drugi raz — dokument powtórny (DUPL, numer 999), nakładający się eksport,
 * ten sam plik z innego kanału — bez opierania się na bajtach pliku ani na numerze wyciągu.
 *
 * - `periodKey`: rachunek, waluta i okres (`dateFrom`, `dateTo`); wyciągi o tym samym kluczu
 *   opisują ten sam okres tego samego rachunku. Wyciąg bez okresu (brak `FrToDt`) nie ma
 *   klucza okresu i nigdy nie jest w konflikcie z innym wyciągiem przez sam okres.
 * - `content`: rachunek, waluta, okres, saldo otwarcia i zamknięcia oraz wielozbiór wpisów:
 *   `AcctSvcrRef`, `NtryRef`, kwota ze znakiem, uznanie/obciążenie, waluta, status, storno,
 *   data księgowania i data waluty. Wielozbiór (posortowana lista) nie zależy od kolejności
 *   wpisów w pliku. Nie używa `EntryIdentity`, bo tożsamość złożona zawiera numer kolejny
 *   w pliku, który zmienia się z kolejnością wpisów o równych atrybutach.
 *
 * Poza odciskiem zostają: identyfikator i numery wyciągu, `CpyDplctInd`, MsgId, wersja komunikatu,
 * IBAN (klucz rachunku podaje wywołujący) i szczegóły wpisów (`TxDtls`), bo dokument powtórny
 * może przyjść z inną szczegółowością przy tych samych ruchach pieniędzy.
 *
 * @property-read ?string $periodKey SHA-256 albo null, gdy wyciąg nie ma okresu
 * @property-read string  $content   SHA-256, 64 znaki szesnastkowe
 */
final class StatementFingerprint
{
    use ImmutableProperties;

    /** Wynik classify(): wyciąg nieznany. */
    public const NEW = 'new';
    /** Wynik classify(): ten sam wyciąg już jest (dopiąć jako dodatkowe źródło). */
    public const DUPLICATE = 'duplicate';
    /** Wynik classify(): ten sam rachunek i okres, inna treść; nic nie nadpisywać. */
    public const CONTENT_CONFLICT = 'statement_content_conflict';

    /**
     * Wersja przepisu na odcisk: zmiana przepisu nie może dać kolizji ze starymi odciskami.
     * Rejestr wyciągów zapisuje ją obok odcisku (2C), żeby było widać, którym przepisem go liczono.
     */
    public const RECIPE = 'statement-fingerprint-1';

    private ?string $periodKey;
    private string $content;

    private function __construct(?string $periodKey, string $content)
    {
        $this->periodKey = $periodKey;
        $this->content = $content;
    }

    public static function of(string $accountKey, CanonicalStatement $statement): self
    {
        $period = [self::RECIPE, $accountKey, $statement->accountCurrency, $statement->dateFrom, $statement->dateTo];

        $entries = [];
        foreach ($statement->entries as $entry) {
            $entries[] = [
                $entry->acctSvcrRef,
                $entry->ntryRef,
                $entry->amountMinor,
                $entry->creditDebit,
                $entry->currency,
                $entry->status,
                $entry->reversal,
                $entry->bookingDate,
                $entry->valueDate,
            ];
        }
        sort($entries);

        $hasPeriod = $statement->dateFrom !== null && $statement->dateTo !== null;
        return new self(
            $hasPeriod ? CanonicalHash::of($period) : null,
            CanonicalHash::of([$period, $statement->openingBalanceMinor, $statement->closingBalanceMinor, $entries])
        );
    }

    /**
     * Odcisk zapisany wcześniej (rejestr wyciągów, 2C): te same dwa skróty, które dało of().
     * Pusty klucz okresu oznacza wyciąg, który nie może być w konflikcie przez sam okres.
     */
    public static function restore(?string $periodKey, string $content): self
    {
        return new self($periodKey, $content);
    }

    /**
     * Ten sam odcisk treści bez klucza okresu: dokument, który nigdy nie jest w konflikcie z innym
     * przez sam okres (awizo camt.054, kilka awiz tego samego dnia jest dozwolonych).
     */
    public function withoutPeriod(): self
    {
        return new self(null, $this->content);
    }

    /**
     * Czy ten wyciąg jest nowy, jest powtórzeniem znanego, czy przeczy znanemu o tym samym
     * rachunku i okresie. Równa treść wygrywa: znana wcześniej sprzeczna wersja nie zmienia tego,
     * że ta jest już zarejestrowana (konflikt tamtej został zgłoszony, gdy przyszła).
     *
     * @param list<self> $known odciski wyciągów już zarejestrowanych
     */
    public function classify(array $known): string
    {
        $samePeriod = false;
        foreach ($known as $other) {
            if ($other->content === $this->content) {
                return self::DUPLICATE;
            }
            $samePeriod = $samePeriod || ($this->periodKey !== null && $other->periodKey === $this->periodKey);
        }
        return $samePeriod ? self::CONTENT_CONFLICT : self::NEW;
    }
}
