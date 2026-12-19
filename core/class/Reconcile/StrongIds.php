<?php

namespace BankImport\Reconcile;

require_once __DIR__ . '/ImmutableProperties.php';

/**
 * Silne identyfikatory jednej pozycji (banku albo linii Dolibarra), znormalizowane
 * w konstruktorze (docs/specs/tryb-uzgadniaj.md §7.4): bez białych znaków, wielkimi
 * literami, bez wartości zastępczych. Silnik nie wie, skąd identyfikatory pochodzą.
 *
 * @property-read ?string      $acctSvcrRef
 * @property-read list<string> $structuredRefs posortowane, bez powtórzeń
 * @property-read list<string> $endToEndIds    posortowane, bez powtórzeń
 */
final class StrongIds
{
    use ImmutableProperties;

    public const KIND_ACCT_SVCR_REF  = 'acct_svcr_ref';
    public const KIND_STRUCTURED_REF = 'structured_ref';
    public const KIND_END_TO_END_ID  = 'end_to_end_id';

    /** Rodzaje w kolejności pierwszeństwa z §7.4. */
    public const KINDS_BY_PRIORITY = [self::KIND_ACCT_SVCR_REF, self::KIND_STRUCTURED_REF, self::KIND_END_TO_END_ID];

    /** Rodzaje, których wartość wskazuje dokładnie jedną operację: powtórzenie jest konfliktem (§7.4). */
    public const UNIQUE_KINDS = [self::KIND_ACCT_SVCR_REF];

    /**
     * Rodzaje, które uczciwie się powtarzają (stałe zlecenie, raty jednej faktury): powtórzona
     * wartość zawęża kandydatów, ale nie wskazuje już jednej operacji (§7.4, decyzja P13).
     */
    public const REPEATABLE_KINDS = [self::KIND_STRUCTURED_REF, self::KIND_END_TO_END_ID];

    /** Wartości zastępcze, które bank wpisuje zamiast identyfikatora (po normalizacji). */
    public const PLACEHOLDERS = ['NOTPROVIDED'];

    public const RELATION_MATCH         = 'match';
    public const RELATION_CONTRADICTION = 'contradiction';
    public const RELATION_NONE          = 'none';

    private ?string $acctSvcrRef;
    /** @var list<string> */
    private array $structuredRefs;
    /** @var list<string> */
    private array $endToEndIds;

    /**
     * @param list<?string> $structuredRefs
     * @param list<?string> $endToEndIds
     */
    public function __construct(?string $acctSvcrRef, array $structuredRefs = [], array $endToEndIds = [])
    {
        $this->acctSvcrRef = self::normalizeAll([$acctSvcrRef])[0] ?? null;
        $this->structuredRefs = self::normalizeAll($structuredRefs);
        $this->endToEndIds = self::normalizeAll($endToEndIds);
    }

    /** @return list<string> wartości danego rodzaju */
    public function values(string $kind): array
    {
        switch ($kind) {
            case self::KIND_ACCT_SVCR_REF:
                return $this->acctSvcrRef === null ? [] : [$this->acctSvcrRef];
            case self::KIND_STRUCTURED_REF:
                return $this->structuredRefs;
            case self::KIND_END_TO_END_ID:
                return $this->endToEndIds;
            default:
                throw new \InvalidArgumentException('unknown_strong_id_kind');
        }
    }

    public function isEmpty(): bool
    {
        return $this->acctSvcrRef === null && $this->structuredRefs === [] && $this->endToEndIds === [];
    }

    /**
     * Relacja identyfikatorów pozycji banku i linii. Rozstrzyga pierwszy w kolejności
     * pierwszeństwa rodzaj, który niosą obie strony: wspólna wartość to zgodność, brak
     * wspólnej to sprzeczność. Niższy rodzaj nie uchyla wyższego.
     *
     * @return array{0: string, 1: ?string} [RELATION_*, rodzaj albo null]
     */
    public static function relation(self $bank, self $ledger): array
    {
        foreach (self::KINDS_BY_PRIORITY as $kind) {
            $bankValues = $bank->values($kind);
            $ledgerValues = $ledger->values($kind);
            if ($bankValues === [] || $ledgerValues === []) {
                continue;
            }
            return [array_intersect($bankValues, $ledgerValues) !== [] ? self::RELATION_MATCH : self::RELATION_CONTRADICTION, $kind];
        }
        return [self::RELATION_NONE, null];
    }

    /**
     * Identyfikatory wspólne obu stronom, we wszystkich rodzajach, jako klucze `key()`.
     * Inaczej niż `relation()` nie zatrzymuje się na pierwszym rodzaju: niższy rodzaj nie
     * uchyla wyższego, ale może wskazywać operację, gdy wyższy się powtarza (§7.4).
     *
     * @return list<string>
     */
    public static function sharedKeys(self $bank, self $ledger): array
    {
        $keys = [];
        foreach (self::KINDS_BY_PRIORITY as $kind) {
            foreach (array_intersect($bank->values($kind), $ledger->values($kind)) as $value) {
                $keys[] = self::key($kind, $value);
            }
        }
        return $keys;
    }

    /** Klucz identyfikatora w indeksach: rodzaj i wartość, bo ta sama wartość w dwóch rodzajach to dwa identyfikatory. */
    public static function key(string $kind, string $value): string
    {
        return $kind . '|' . $value;
    }

    /** @return array{acctSvcrRef: ?string, structuredRefs: list<string>, endToEndIds: list<string>} */
    public function toArray(): array
    {
        return [
            'acctSvcrRef'    => $this->acctSvcrRef,
            'structuredRefs' => $this->structuredRefs,
            'endToEndIds'    => $this->endToEndIds,
        ];
    }

    /**
     * Bez białych znaków, wielkimi literami. Wartość z bajtami spoza UTF-8 (możliwa po
     * stronie Dolibarra) jest czyszczona bajtowo i zostaje identyfikatorem: gdyby znikała,
     * sprzeczność identyfikatorów przestałaby być widoczna. Jedna normalizacja identyfikatorów
     * tekstowych trybu (IBAN ma własną postać kanoniczną w IbanPseudonymizer).
     */
    public static function normalize(string $value): string
    {
        $clean = preg_replace('/\s+/u', '', $value);
        if ($clean === null) {
            return strtoupper((string) preg_replace('/\s+/', '', $value));
        }
        return mb_strtoupper($clean, 'UTF-8');
    }

    /**
     * @param list<?string> $values
     * @return list<string>
     */
    private static function normalizeAll(array $values): array
    {
        $normalized = [];
        foreach ($values as $value) {
            $clean = self::normalize((string) $value);
            if ($clean !== '' && !in_array($clean, self::PLACEHOLDERS, true)) {
                $normalized[$clean] = $clean;
            }
        }
        $normalized = array_values($normalized);
        sort($normalized, SORT_STRING);
        return $normalized;
    }
}
