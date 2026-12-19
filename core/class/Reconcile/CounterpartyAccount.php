<?php

namespace BankImport\Reconcile;

use BankImport\EntryText;
use BankImport\IbanPseudonymizer;

require_once __DIR__ . '/../EntryText.php';
require_once __DIR__ . '/../IbanPseudonymizer.php';
require_once __DIR__ . '/ImmutableProperties.php';
require_once __DIR__ . '/IsoText.php';

/**
 * Rachunek kontrahenta z `RltdPties/{Dbtr|Cdtr}Acct/Id` (docs/specs/tryb-uzgadniaj.md §35, W1): IBAN
 * albo `Othr/Id`. Tylko w pamięci, dla fasady odczytu innych modułów: nie wchodzi do toArray() modelu,
 * tożsamości, odcisków, skrótów, tabel ani logów. Zrzut obiektu nie pokazuje numeru.
 *
 * Wartość z pliku jest niezaufana: IBAN w postaci kanonicznej i tylko poprawny regułą
 * EntryText::isIban() (kraj, długość, suma kontrolna; ta sama co przy maskowaniu), `Othr/Id` tylko do
 * długości `Max34Text`; inna wartość jest pomijana bez błędu pliku (pole opisowe, DH2-d).
 *
 * `var_export()` i `serialize()` pomijają __debugInfo(): tak jak numeru rachunku wyciągu
 * (CanonicalStatement), obiektu nie wolno tak zrzucać (czysta logika nie zna `var_export()`,
 * ReconcilePurityContractTest).
 *
 * @property-read ?string $iban    wielkie litery, bez separatorów
 * @property-read ?string $otherId przycięty, gdy rachunek nie ma IBAN
 */
final class CounterpartyAccount
{
    use ImmutableProperties;

    private ?string $iban;
    private ?string $otherId;

    private function __construct(?string $iban, ?string $otherId)
    {
        $this->iban = $iban;
        $this->otherId = $otherId;
    }

    /** Rachunek z pliku; null, gdy po walidacji nic nie zostaje. IBAN ma pierwszeństwo (wybór ISO). */
    public static function fromFile(?string $iban, ?string $otherId): ?self
    {
        $canonical = IbanPseudonymizer::canonicalize((string) $iban);
        if (EntryText::isIban($canonical)) {
            return new self($canonical, null);
        }
        $other = IsoText::bounded($otherId, IsoText::MAX34);
        return $other === null ? null : new self(null, $other);
    }

    /**
     * Rachunek wspólny wszystkich podanych (null pomijane): dokładnie jeden różny albo null. Dla wpisu
     * z kilkoma szczegółami: rachunek jednego płatnika nie jest podpowiedzią dla całej paczki (DH2-b).
     *
     * @param list<?self> $accounts
     */
    public static function common(array $accounts): ?self
    {
        $found = null;
        foreach ($accounts as $account) {
            if ($account === null) {
                continue;
            }
            if ($found !== null && $found->toArray() !== $account->toArray()) {
                return null;
            }
            $found = $account;
        }
        return $found;
    }

    /** @return array{iban: ?string, otherId: ?string} postać kontraktu odczytu (ReadContract) */
    public function toArray(): array
    {
        return ['iban' => $this->iban, 'otherId' => $this->otherId];
    }

    /** @return array{iban: ?string, otherId: ?string} tylko to, które pole jest, nigdy numer */
    public function __debugInfo(): array
    {
        return [
            'iban'    => $this->iban === null ? null : EntryText::MASK,
            'otherId' => $this->otherId === null ? null : EntryText::MASK,
        ];
    }
}
