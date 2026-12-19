<?php

namespace BankImport\Reconcile;

/**
 * Kwoty trybu „uzgadniaj” jako liczby całkowite w jednostkach minimalnych waluty
 * (docs/specs/tryb-uzgadniaj.md §12.1).
 *
 * Zapis dziesiętny z pliku bankowego jest zamieniany działaniami na tekście: suma
 * kilkuset wpisów nie może zależeć od zaokrągleń binarnych, a kontrole wyciągu
 * porównują „co do centyma”. Tolerancja pół centa z BankImport\Amount zostaje
 * wyłącznie dla ścieżki importu; tutaj nie ma żadnej tolerancji.
 */
final class Money
{
    /** Wykładnik (liczba miejsc po przecinku) waluty, której nie ma w EXPONENT_EXCEPTIONS. */
    public const DEFAULT_EXPONENT = 2;

    /**
     * Waluty ISO 4217 o wykładniku innym niż domyślny: bez jednostki mniejszej (0)
     * i z trzema miejscami (3). Jedno miejsce prawdy dla precyzji kwot w tym trybie.
     */
    public const EXPONENT_EXCEPTIONS = [
        'BIF' => 0, 'CLP' => 0, 'DJF' => 0, 'GNF' => 0, 'ISK' => 0, 'JPY' => 0, 'KMF' => 0,
        'KRW' => 0, 'PYG' => 0, 'RWF' => 0, 'UGX' => 0, 'VND' => 0, 'VUV' => 0, 'XAF' => 0,
        'XOF' => 0, 'XPF' => 0,
        'BHD' => 3, 'IQD' => 3, 'JOD' => 3, 'KWD' => 3, 'LYD' => 3, 'OMR' => 3, 'TND' => 3,
    ];

    /**
     * Waluty o czterech miejscach po przecinku (jednostki rozliczeniowe). [do potwierdzenia]
     * Są odrzucane jako nieobsługiwane, zamiast być czytane z domyślnym wykładnikiem 2,
     * który po cichu zmieniałby ich kwoty.
     */
    public const UNSUPPORTED_CURRENCIES = ['CLF', 'UYW'];

    /**
     * Największa kwota (co do wartości bezwzględnej) w jednostkach minimalnych: dwanaście
     * cyfr, czyli niecałe dziesięć miliardów w walucie o dwóch miejscach.
     *
     * Limit istnieje po to, żeby żadna suma w tym trybie nie przepełniła 64-bitowego int
     * (PHP przeszedłby wtedy po cichu na liczbę zmiennoprzecinkową): do przepełnienia
     * trzeba ponad dziewięciu milionów pozycji o największej kwocie, a plik w granicach
     * CamtParser::MAX_CONTENT_BYTES nie pomieści nawet miliona wpisów. Każda kwota modelu
     * i każda linia Dolibarra przechodzi przez assertInRange().
     */
    public const MAX_MINOR = 999999999999;

    private const MAX_MINOR_DIGITS = 12;

    private const CURRENCY_PATTERN = '/\A[A-Z]{3}\z/';

    /** Cyfry z opcjonalną kropką i cyframi; bez znaku, spacji, wykładnika i separatorów. */
    private const DECIMAL_PATTERN = '/\A(\d+)(?:\.(\d+))?\z/';

    /**
     * @throws \InvalidArgumentException gdy kod waluty nie ma postaci trzech wielkich liter
     *         albo waluta jest na liście UNSUPPORTED_CURRENCIES
     */
    public static function exponent(string $currency): int
    {
        if (preg_match(self::CURRENCY_PATTERN, $currency) !== 1) {
            throw new \InvalidArgumentException('invalid_currency');
        }
        if (in_array($currency, self::UNSUPPORTED_CURRENCIES, true)) {
            throw new \InvalidArgumentException('unsupported_currency');
        }
        return self::EXPONENT_EXCEPTIONS[$currency] ?? self::DEFAULT_EXPONENT;
    }

    /**
     * Zamienia nieujemny zapis dziesiętny ("120.00", "5", "0.5") na jednostki minimalne.
     *
     * Zera końcowe ponad wykładnik waluty są tą samą wartością (`594.380` = `594.38` w CHF):
     * kwoty i sumy ISO 20022 to liczby dziesiętne XML, a bank może pisać więcej miejsc
     * (decyzja W-9, §26.3). Cyfra niezerowa ponad wykładnik zmieniałaby kwotę i jest odrzucana.
     * Tylko zera końcowe: inne zapisy `xs:decimal` (`+1.00`, `.5`, `5.`) nadal są odrzucane.
     *
     * Komunikat wyjątku jest stałym kodem i nigdy nie zawiera odrzuconej wartości:
     * pochodzi ona z niezaufanego pliku.
     *
     * @throws \InvalidArgumentException dla wartości ujemnej, niezgodnej z wzorcem,
     *         większej niż MAX_MINOR albo z cyfrą niezerową ponad wykładnik waluty
     */
    public static function toMinor(string $decimal, string $currency): int
    {
        $exponent = self::exponent($currency);

        if (preg_match(self::DECIMAL_PATTERN, $decimal, $parts) !== 1) {
            throw new \InvalidArgumentException('invalid_amount');
        }
        $integer  = ltrim($parts[1], '0');
        $fraction = $parts[2] ?? '';
        if (strlen($fraction) > $exponent && trim(substr($fraction, $exponent), '0') === '') {
            $fraction = substr($fraction, 0, $exponent);
        }

        if (strlen($fraction) > $exponent || strlen($integer) + $exponent > self::MAX_MINOR_DIGITS) {
            throw new \InvalidArgumentException('invalid_amount');
        }

        return (int) ($integer . str_pad($fraction, $exponent, '0'));
    }

    /**
     * Jak toMinor(), ale z jednym opcjonalnym minusem na początku: zapis kwoty ze znakiem,
     * np. kwota linii Dolibarra po zaokrągleniu funkcją Dolibarra (2B-2, §12.1). `-0` to zero.
     *
     * @throws \InvalidArgumentException jak toMinor(), także dla znaku innego niż jeden minus
     */
    public static function toMinorSigned(string $decimal, string $currency): int
    {
        $negative = strncmp($decimal, '-', 1) === 0;
        $minor = self::toMinor($negative ? substr($decimal, 1) : $decimal, $currency);
        return $negative ? -$minor : $minor;
    }

    /**
     * Jednostki minimalne → zapis dziesiętny z kropką i dokładnie tyloma miejscami, ile ma waluta
     * (do wyświetlenia, §31); odwrotność toMinorSigned(). Bez typu float.
     *
     * @throws \InvalidArgumentException gdy kwota jest poza zakresem MAX_MINOR albo waluta nieznana
     */
    public static function toDecimal(int $minor, string $currency): string
    {
        self::assertInRange($minor);
        $exponent = self::exponent($currency);
        $digits = str_pad((string) abs($minor), $exponent + 1, '0', STR_PAD_LEFT);
        $text = $exponent === 0 ? $digits : substr($digits, 0, -$exponent) . '.' . substr($digits, -$exponent);
        return ($minor < 0 ? '-' : '') . $text;
    }

    /** Czy kwota w jednostkach minimalnych mieści się w zakresie, w którym sumy są dokładne. */
    public static function isInRange(int $minor): bool
    {
        return $minor >= -self::MAX_MINOR && $minor <= self::MAX_MINOR;
    }

    /**
     * @throws \InvalidArgumentException gdy kwota jest poza zakresem MAX_MINOR
     */
    public static function assertInRange(?int $minor): void
    {
        if ($minor !== null && !self::isInRange($minor)) {
            throw new \InvalidArgumentException('amount_out_of_range');
        }
    }
}
