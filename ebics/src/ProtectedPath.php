<?php

namespace BankImport\Ebics;

/**
 * Pliki i katalogi, które może zmieniać tylko użytkownik odbiornika (docs/specs/odbior-ebics.md §8.1,
 * §22): klucze, archiwum, `incoming/`, konfiguracja i poświadczenie. Prawo zapisu do katalogu wystarcza,
 * żeby podmienić plik, a dowiązanie prowadzi do miejsca, którego praw nikt tu nie sprawdza. Prawo
 * odczytu dla grupy jest dozwolone: tak serwer WWW czyta `incoming/`. Katalogu `requests/` to nie
 * dotyczy, bo pisze do niego serwer WWW. Kod odmowy zawiera klucz konfiguracji, nigdy ścieżkę.
 */
final class ProtectedPath
{
    /** Prawo zapisu dla grupy albo innych. */
    public const FOREIGN_WRITE = 0022;
    /** Jakiekolwiek prawo dla innych; prawa grupy zostają, bo tak systemd udostępnia poświadczenie. */
    private const OTHERS = 0007;

    /** @throws ReceiverFailure gdy plik albo jego katalog może zmienić ktoś inny */
    public static function checkFile(string $path, string $key): void
    {
        self::check($path, $key);
        self::check(dirname($path), $key);
    }

    /** @throws ReceiverFailure gdy tajny plik może zmienić ktoś inny albo odczytać każdy */
    public static function checkSecretFile(string $path, string $key): void
    {
        self::checkFile($path, $key);
        if ((fileperms($path) & self::OTHERS) !== 0) {
            throw new ReceiverFailure('path_readable_by_others:' . $key);
        }
    }

    /** @throws ReceiverFailure gdy zawartość pod tą ścieżką może zmienić ktoś inny */
    public static function check(string $path, string $key): void
    {
        // Z ukośnikiem na końcu is_link() patrzyłby na cel dowiązania.
        if (is_link(rtrim($path, '/'))) {
            throw new ReceiverFailure('path_is_link:' . $key);
        }
        if ((fileperms($path) & self::FOREIGN_WRITE) !== 0) {
            throw new ReceiverFailure('path_writable_by_others:' . $key);
        }
    }
}
