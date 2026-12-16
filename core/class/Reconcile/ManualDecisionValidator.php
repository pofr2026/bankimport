<?php

namespace BankImport\Reconcile;

require_once __DIR__ . '/LedgerLine.php';
require_once __DIR__ . '/Money.php';
require_once __DIR__ . '/PriorAssignment.php';

/**
 * Sprawdza decyzję ręczną, zanim klej zapisze ją w rejestrze (docs/specs/tryb-uzgadniaj.md
 * §7.6). Decyzja nigdy nie łączy pozycji o różnym podmiocie, rachunku, walucie ani znaku,
 * a suma grupy musi być równa kwocie drugiej strony co do jednostki minimalnej.
 *
 * Poza zakresem tej klasy, po stronie kleju: uprawnienie i token CSRF, obowiązkowy opis
 * decyzji `explained`, istnienie decyzji cofanej przez `revoke` oraz to, czy przyjmowana
 * propozycja (`accept`) jest nadal aktualna (ponowne przeliczenie silnikiem).
 */
final class ManualDecisionValidator
{
    public const ERROR_UNKNOWN_TYPE         = 'unknown_type';
    public const ERROR_INVALID_BANK_ITEM    = 'invalid_bank_item';
    public const ERROR_INVALID_CARDINALITY  = 'invalid_cardinality';
    public const ERROR_ENTITY_MISMATCH      = 'entity_mismatch';
    public const ERROR_ACCOUNT_MISMATCH     = 'account_mismatch';
    public const ERROR_CURRENCY_MISMATCH    = 'currency_mismatch';
    public const ERROR_ZERO_AMOUNT          = 'zero_amount';
    public const ERROR_SIGN_MISMATCH        = 'sign_mismatch';
    public const ERROR_AMOUNT_MISMATCH      = 'amount_mismatch';
    public const ERROR_SUM_MISMATCH         = 'sum_mismatch';
    public const ERROR_COMPETING_ASSIGNMENT = 'competing_assignment';

    /** Najmniejsza liczność „wielu” w grupie: jedna pozycja z co najmniej dwiema liniami albo odwrotnie. */
    private const GROUP_MIN_MEMBERS = 2;

    /**
     * @param string $type jedna z PriorAssignment::TYPES
     * @param list<array{identity: string, entity: int, accountId: int, currency: string, amountMinor: int}> $bankItems
     *        pozycje banku (wpisy albo szczegóły) z rejestru
     * @param list<LedgerLine>      $ledgerLines linie Dolibarra odczytane w chwili decyzji
     * @param list<PriorAssignment> $assignments obowiązujące decyzje rachunku
     * @return list<string> kody błędów w stałej kolejności; pusta lista = decyzja dozwolona
     */
    public static function validate(string $type, array $bankItems, array $ledgerLines, array $assignments): array
    {
        if (!in_array($type, PriorAssignment::TYPES, true)) {
            return [self::ERROR_UNKNOWN_TYPE];
        }
        foreach ($bankItems as $item) {
            if (
                !is_array($item) || !is_string($item['identity'] ?? null) || !is_int($item['entity'] ?? null)
                || !is_int($item['accountId'] ?? null) || !is_string($item['currency'] ?? null) || !is_int($item['amountMinor'] ?? null)
                || !Money::isInRange($item['amountMinor'])
            ) {
                return [self::ERROR_INVALID_BANK_ITEM];
            }
        }
        $identities = array_column($bankItems, 'identity');
        $lineIds = array_map(static fn(LedgerLine $line): int => $line->id, $ledgerLines);
        if (!self::cardinalityAllowed($type, $identities, $lineIds)) {
            return [self::ERROR_INVALID_CARDINALITY];
        }
        if ($type === PriorAssignment::TYPE_REJECT) {
            // Odrzucenie niczego nie łączy i nie zajmuje żadnej strony.
            return [];
        }

        $errors = $type === PriorAssignment::TYPE_EXPLAINED ? [] : self::attributeErrors($type, $bankItems, $ledgerLines);
        if (self::isTaken($identities, $lineIds, $assignments)) {
            $errors[] = self::ERROR_COMPETING_ASSIGNMENT;
        }
        return $errors;
    }

    /**
     * @param list<string> $identities
     * @param list<int>    $lineIds
     */
    private static function cardinalityAllowed(string $type, array $identities, array $lineIds): bool
    {
        if (count(array_unique($identities)) !== count($identities) || count(array_unique($lineIds)) !== count($lineIds)) {
            return false;
        }
        $bank = count($identities);
        $lines = count($lineIds);
        switch ($type) {
            case PriorAssignment::TYPE_EXPLAINED:
                return $bank === 1 && $lines === 0;
            case PriorAssignment::TYPE_MANUAL_GROUP:
                return ($bank === 1 && $lines >= self::GROUP_MIN_MEMBERS) || ($bank >= self::GROUP_MIN_MEMBERS && $lines === 1);
            default:
                return $bank === 1 && $lines === 1;
        }
    }

    /**
     * R1–R5 dla decyzji wiążącej: jeden podmiot, rachunek i waluta dla wszystkich stron,
     * żadnej kwoty zerowej, jeden znak, równa kwota (para) albo równe sumy (grupa).
     *
     * @param list<array{identity: string, entity: int, accountId: int, currency: string, amountMinor: int}> $bankItems
     * @param list<LedgerLine> $ledgerLines
     * @return list<string>
     */
    private static function attributeErrors(string $type, array $bankItems, array $ledgerLines): array
    {
        $members = $bankItems;
        foreach ($ledgerLines as $line) {
            $members[] = ['entity' => $line->entity, 'accountId' => $line->accountId, 'currency' => $line->currency, 'amountMinor' => $line->amountMinor];
        }
        $first = $members[0];
        $found = [];
        $hasZero = false;
        $signs = [];
        foreach ($members as $member) {
            $found[self::ERROR_ENTITY_MISMATCH] = ($found[self::ERROR_ENTITY_MISMATCH] ?? false) || $member['entity'] !== $first['entity'];
            $found[self::ERROR_ACCOUNT_MISMATCH] = ($found[self::ERROR_ACCOUNT_MISMATCH] ?? false) || $member['accountId'] !== $first['accountId'];
            $found[self::ERROR_CURRENCY_MISMATCH] = ($found[self::ERROR_CURRENCY_MISMATCH] ?? false) || $member['currency'] !== $first['currency'];
            $hasZero = $hasZero || $member['amountMinor'] === 0;
            $signs[$member['amountMinor'] > 0 ? 1 : -1] = true;
        }
        $errors = array_keys(array_filter($found));
        if ($hasZero) {
            // Kwota zerowa nigdy nie tworzy pary (R4); dalsze porównania kwot nic by nie znaczyły.
            $errors[] = self::ERROR_ZERO_AMOUNT;
            return $errors;
        }
        if (count($signs) > 1) {
            $errors[] = self::ERROR_SIGN_MISMATCH;
        }
        $bankSum = array_sum(array_column($bankItems, 'amountMinor'));
        $ledgerSum = array_sum(array_map(static fn(LedgerLine $line): int => $line->amountMinor, $ledgerLines));
        if ($bankSum !== $ledgerSum) {
            $errors[] = $type === PriorAssignment::TYPE_MANUAL_GROUP ? self::ERROR_SUM_MISMATCH : self::ERROR_AMOUNT_MISMATCH;
        }
        return $errors;
    }

    /**
     * R9: czy któraś pozycja banku albo linia jest już związana obowiązującą decyzją.
     *
     * @param list<string>          $identities
     * @param list<int>             $lineIds
     * @param list<PriorAssignment> $assignments
     */
    private static function isTaken(array $identities, array $lineIds, array $assignments): bool
    {
        foreach ($assignments as $assignment) {
            if (!$assignment->isBinding()) {
                continue;
            }
            if (in_array($assignment->bankIdentity, $identities, true) || array_intersect($assignment->ledgerLineIds(), $lineIds) !== []) {
                return true;
            }
        }
        return false;
    }
}
