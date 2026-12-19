<?php

namespace BankImport\Reconcile;

use BankImport\EntryText;

require_once __DIR__ . '/../EntryText.php';
require_once __DIR__ . '/ImmutableProperties.php';
require_once __DIR__ . '/IsoText.php';

/**
 * Kod operacji banku `BkTxCd` wpisu albo szczegółu (docs/specs/tryb-uzgadniaj.md §35, W1, W2):
 * `Domn/Cd`, `Domn/Fmly/Cd`, `Domn/Fmly/SubFmlyCd`, `Prtry/Cd`, `Prtry/Issr`. Tylko w pamięci, dla
 * fasady odczytu: nie wchodzi do toArray() modelu, tożsamości, odcisków, skrótów, tabel ani logów.
 *
 * Wartość z pliku jest niezaufana: pole dłuższe niż jego typ ISO jest pomijane bez błędu pliku
 * (DH2-d); struktury (np. `Fmly` bez `Domn`) się nie sprawdza.
 *
 * @property-read ?string $domain
 * @property-read ?string $family
 * @property-read ?string $subFamily
 * @property-read ?string $proprietary
 * @property-read ?string $proprietaryIssuer
 */
final class BankTransactionCode
{
    use ImmutableProperties;

    private ?string $domain;
    private ?string $family;
    private ?string $subFamily;
    private ?string $proprietary;
    private ?string $proprietaryIssuer;

    private function __construct(?string $domain, ?string $family, ?string $subFamily, ?string $proprietary, ?string $proprietaryIssuer)
    {
        $this->domain = $domain;
        $this->family = $family;
        $this->subFamily = $subFamily;
        $this->proprietary = $proprietary;
        $this->proprietaryIssuer = $proprietaryIssuer;
    }

    /** Kod z pliku; null, gdy po walidacji wszystkie pola są puste. */
    public static function fromFile(?string $domain, ?string $family, ?string $subFamily, ?string $proprietary, ?string $proprietaryIssuer): ?self
    {
        $code = new self(
            IsoText::bounded($domain, IsoText::MAX4),
            IsoText::bounded($family, IsoText::MAX4),
            IsoText::bounded($subFamily, IsoText::MAX4),
            IsoText::bounded($proprietary, IsoText::MAX35),
            IsoText::bounded($proprietaryIssuer, IsoText::MAX35)
        );
        return array_filter($code->toArray(), static fn(?string $value): bool => $value !== null) === [] ? null : $code;
    }

    /** @return array{domain: ?string, family: ?string, subFamily: ?string, proprietary: ?string, proprietaryIssuer: ?string} */
    public function toArray(): array
    {
        return [
            'domain'            => $this->domain,
            'family'            => $this->family,
            'subFamily'         => $this->subFamily,
            'proprietary'       => $this->proprietary,
            'proprietaryIssuer' => $this->proprietaryIssuer,
        ];
    }

    /**
     * Zrzut obiektu pokazuje tylko, które pola są (W1: kod operacji poza logami, jak rachunek kontrahenta).
     *
     * @return array<string, ?string>
     */
    public function __debugInfo(): array
    {
        return array_map(static fn(?string $value): ?string => $value === null ? null : EntryText::MASK, $this->toArray());
    }
}
