<?php

namespace BankImport\Reconcile;

/**
 * Granice typów tekstowych ISO 20022 używanych przez moduł i jedno przycięcie pola opisowego z pliku
 * (docs/specs/tryb-uzgadniaj.md §29, §35). Pole dłuższe niż jego typ jest pomijane, nie skracane:
 * skrócony kod albo numer rachunku byłby innym kodem albo numerem.
 */
final class IsoText
{
    /** `Max4Text` (np. kody rodzin `BkTxCd`, `CpyDplctInd`). */
    public const MAX4 = 4;
    /** `Max34Text` (`GenericAccountIdentification1/Id`). */
    public const MAX34 = 34;
    /** `Max35Text` (np. `Stmt/Id`, `Prtry/Cd`, `Prtry/Issr`). */
    public const MAX35 = 35;

    /** Tekst przycięty; null, gdy pusty albo dłuższy niż $maxLength znaków. */
    public static function bounded(?string $value, int $maxLength): ?string
    {
        $value = trim((string) $value);
        return $value === '' || mb_strlen($value, 'UTF-8') > $maxLength ? null : $value;
    }
}
