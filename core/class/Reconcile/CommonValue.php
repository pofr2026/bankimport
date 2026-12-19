<?php

namespace BankImport\Reconcile;

/**
 * Wartość wspólna kilku wartości z pliku (docs/specs/tryb-uzgadniaj.md §35 DH2-b, §36 DH2b-b): dokładnie
 * jedna różna wartość wśród podanych (null pomijane), inaczej null. Dla wpisu paczki: wartość jednego
 * szczegółu nie jest faktem całego wpisu, wspólna wartość wszystkich szczegółów jest.
 */
final class CommonValue
{
    /**
     * @template T
     * @param list<T|null>              $values
     * @param (callable(T): mixed)|null $key    postać porównywana (np. toArray() obiektu wartości); bez niej wartość
     * @return T|null pierwsza z wartości równych sobie albo null
     */
    public static function of(array $values, ?callable $key = null)
    {
        $found = null;
        $foundKey = null;
        foreach ($values as $value) {
            if ($value === null) {
                continue;
            }
            $valueKey = $key === null ? $value : $key($value);
            if ($found !== null && $foundKey !== $valueKey) {
                return null;
            }
            if ($found === null) {
                $found = $value;
                $foundKey = $valueKey;
            }
        }
        return $found;
    }

    /**
     * Jak of(), ale wartość musi podać każda z podanych (brak w którejkolwiek = null): dla referencji wpisu
     * paczki, gdzie referencja części szczegółów nie jest referencją całego wpisu (DH2b-b).
     *
     * @template T
     * @param list<T|null>              $values
     * @param (callable(T): mixed)|null $key
     * @return T|null
     */
    public static function ofAll(array $values, ?callable $key = null)
    {
        return in_array(null, $values, true) ? null : self::of($values, $key);
    }
}
