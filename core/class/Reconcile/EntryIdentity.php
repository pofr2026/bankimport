<?php

namespace BankImport\Reconcile;

require_once __DIR__ . '/CanonicalStatement.php';
require_once __DIR__ . '/CanonicalHash.php';

/**
 * Tożsamość wpisu i szczegółu w rejestrze trybu „uzgadniaj” (docs/specs/tryb-uzgadniaj.md
 * §5, §12.4): 64 znaki szesnastkowe SHA-256.
 *
 * To nie jest `ImportKey`: tamten klucz ma 14 znaków pod `llx_bank.import_key` i jego
 * znaczenia nie wolno zmieniać. Tożsamość nie trafia do tabel Dolibarra.
 *
 * Klucz rachunku podaje wywołujący (identyfikator rachunku Dolibarra); IBAN nigdy nie
 * wchodzi do skrótu.
 *
 * Wpis z `AcctSvcrRef` niepowtarzalnym w swoim wyciągu: skrót z (rachunek, waluta,
 * referencja), stabilny między nakładającymi się eksportami. W przeciwnym razie tożsamość
 * złożona z atrybutów wpisu i numeru kolejnego wśród identycznych pozycji tego wyciągu;
 * jest stabilna tylko w obrębie tego samego wyciągu. Referencja powtórzona w jednym
 * wyciągu nie może skleić dwóch wpisów w jeden, dlatego taki wpis dostaje tożsamość
 * złożoną (kontrola `duplicate_reference` pokazuje powód).
 *
 * Dla szczegółu dochodzi jego `AcctSvcrRef`, o ile nie powtarza się wśród szczegółów
 * wpisu, a gdy go brak albo się powtarza, pozycja szczegółu.
 *
 * Każdy skrót zaczyna się od wersji przepisu (RECIPE, §25.2 N-1): stabilność `AcctSvcrRef`
 * u danego banku jest założeniem, więc zmiana przepisu musi dawać tożsamości rozłączne ze
 * starymi, a klej ma zapisywać wersję obok tożsamości, żeby wiedzieć, którym przepisem ją policzono.
 */
final class EntryIdentity
{
    /**
     * Wersja przepisu na tożsamość. Zmiana pól skrótu wymaga nowej wersji (test GOLDEN
     * w EntryIdentityTest pilnuje, że nie dzieje się to po cichu).
     */
    public const RECIPE = 'entry-identity-1';

    /** Znaczniki wariantu w skrócie: rozdzielają tożsamość z referencji banku od złożonej. */
    private const KIND_REFERENCE = 'ref';
    private const KIND_COMPOSITE = 'composite';

    /**
     * Tożsamość jednego wpisu albo szczegółu. Przegląda cały wyciąg, więc do policzenia
     * wszystkich wpisów wyciągu służy forStatement().
     */
    public static function of(
        string $accountKey,
        CanonicalStatement $statement,
        CanonicalEntry $entry,
        ?CanonicalDetail $detail = null
    ): string {
        $carriers = 0;
        if ($entry->acctSvcrRef !== null) {
            foreach ($statement->entries as $other) {
                $carriers += $other->acctSvcrRef === $entry->acctSvcrRef ? 1 : 0;
            }
        }
        // Numer kolejny jest potrzebny tylko tożsamości złożonej.
        $ordinal = 0;
        if ($carriers !== 1) {
            $attributes = self::compositeAttributes($entry);
            foreach ($statement->entries as $other) {
                $ordinal += $other->entryIndex < $entry->entryIndex && self::compositeAttributes($other) === $attributes ? 1 : 0;
            }
        }
        $parts = self::entryParts($accountKey, $entry, $carriers <= 1, $ordinal);
        if ($detail === null) {
            return CanonicalHash::of($parts);
        }
        foreach ($entry->details as $position => $candidate) {
            if ($candidate === $detail) {
                return self::detailIdentities($parts, $entry)[$position];
            }
        }
        throw new \InvalidArgumentException('detail_not_in_entry');
    }

    /**
     * Tożsamości wszystkich wpisów i szczegółów wyciągu w jednym przejściu; wynik jest
     * identyczny z wywołaniami of() dla każdej pozycji z osobna.
     *
     * @return list<array{entry: string, details: list<string>}> w kolejności `entries`;
     *         `details` w kolejności szczegółów wpisu
     */
    public static function forStatement(string $accountKey, CanonicalStatement $statement): array
    {
        $carriers = [];
        foreach ($statement->entries as $entry) {
            if ($entry->acctSvcrRef !== null) {
                $carriers[$entry->acctSvcrRef] = ($carriers[$entry->acctSvcrRef] ?? 0) + 1;
            }
        }
        // Numer kolejny wśród identycznych pozycji liczy się według `entryIndex`, nie miejsca na liście.
        $byIndex = $statement->entries;
        usort($byIndex, static fn(CanonicalEntry $a, CanonicalEntry $b): int => $a->entryIndex <=> $b->entryIndex);
        $total = [];     // klucz atrybutów → liczba dotąd widzianych identycznych pozycji
        $lastIndex = []; // klucz atrybutów → `entryIndex` ostatniej z nich
        $atLast = [];    // klucz atrybutów → ile z nich ma ten sam `entryIndex` co ostatnia
        $ordinals = [];
        foreach ($byIndex as $entry) {
            $key = self::compositeKey($entry);
            if (($lastIndex[$key] ?? null) !== $entry->entryIndex) {
                $lastIndex[$key] = $entry->entryIndex;
                $atLast[$key] = 0;
            }
            // Liczą się tylko pozycje o ściśle mniejszym `entryIndex`, jak w of().
            $ordinals[spl_object_id($entry)] = ($total[$key] ?? 0) - $atLast[$key];
            $total[$key] = ($total[$key] ?? 0) + 1;
            $atLast[$key]++;
        }

        $identities = [];
        foreach ($statement->entries as $entry) {
            $unique = $entry->acctSvcrRef === null || $carriers[$entry->acctSvcrRef] <= 1;
            $parts = self::entryParts($accountKey, $entry, $unique, $ordinals[spl_object_id($entry)]);
            $identities[] = ['entry' => CanonicalHash::of($parts), 'details' => self::detailIdentities($parts, $entry)];
        }
        return $identities;
    }

    /**
     * @return list<mixed> pola skrótu wpisu; pierwsze jest zawsze RECIPE, a skrót szczegółu
     *         zaczyna się od pól wpisu, więc wersja przepisu wchodzi do każdej tożsamości
     */
    private static function entryParts(string $accountKey, CanonicalEntry $entry, bool $referenceIsUnique, int $ordinal): array
    {
        if ($entry->acctSvcrRef !== null && $referenceIsUnique) {
            return [self::RECIPE, self::KIND_REFERENCE, $accountKey, $entry->currency, $entry->acctSvcrRef];
        }
        return array_merge([self::RECIPE, self::KIND_COMPOSITE, $accountKey], self::compositeAttributes($entry), [$ordinal]);
    }

    /** @return list<mixed> */
    private static function compositeAttributes(CanonicalEntry $entry): array
    {
        return [$entry->currency, $entry->bookingDate, $entry->valueDate, $entry->amountMinor, $entry->ntryRef, $entry->acctSvcrRef];
    }

    private static function compositeKey(CanonicalEntry $entry): string
    {
        return (string) json_encode(self::compositeAttributes($entry), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /**
     * @param list<mixed> $entryParts
     * @return list<string> tożsamości szczegółów w kolejności listy
     */
    private static function detailIdentities(array $entryParts, CanonicalEntry $entry): array
    {
        $carriers = [];
        foreach ($entry->details as $detail) {
            if ($detail->acctSvcrRef !== null) {
                $carriers[$detail->acctSvcrRef] = ($carriers[$detail->acctSvcrRef] ?? 0) + 1;
            }
        }
        $identities = [];
        foreach ($entry->details as $detail) {
            $part = $detail->acctSvcrRef !== null && $carriers[$detail->acctSvcrRef] <= 1
                ? [self::KIND_REFERENCE, $detail->acctSvcrRef]
                : [self::KIND_COMPOSITE, $detail->detailIndex];
            $identities[] = CanonicalHash::of(array_merge($entryParts, [$part]));
        }
        return $identities;
    }
}
