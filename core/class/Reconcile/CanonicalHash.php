<?php

namespace BankImport\Reconcile;

/**
 * Jeden przepis na skrót SHA-256 ze struktury danych (tożsamość wpisu, odcisk wyciągu, klucz
 * porządkowy silnika): JSON bez ucieczek Unicode i ukośników, potem SHA-256. JSON rozgranicza
 * pola jednoznacznie: przesunięcie znaku między polami zmienia skrót.
 *
 * Błąd kodowania JSON (np. niepoprawne UTF-8 w kluczu podanym przez wywołującego) jest wyjątkiem,
 * a nie pustym tekstem: pusty tekst dałby wszystkim takim danym ten sam skrót i scaliłby po cichu
 * różne pozycje albo wyciągi.
 */
final class CanonicalHash
{
    private const ALGORITHM = 'sha256';
    private const JSON_FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;

    /** @param array<int|string, mixed> $parts */
    public static function of(array $parts): string
    {
        return hash(self::ALGORITHM, json_encode($parts, self::JSON_FLAGS));
    }
}
