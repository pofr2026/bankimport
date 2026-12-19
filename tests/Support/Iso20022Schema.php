<?php

namespace BankImport\Tests\Support;

/**
 * Walidacja fikstur schematem ISO 20022 (docs/specs/tryb-uzgadniaj.md §25.7 W-10, kryterium 2P-6).
 *
 * Schematy nie są w repozytorium: warunków ich rozpowszechniania nie udało się sprawdzić, więc
 * według W-10 walidacja jest opcjonalna, a katalog z plikami `camt.053.001.08.xsd` itd. podaje
 * zmienna środowiskowa ENV. Bez niej test walidacji jest pomijany z komunikatem, nie zaliczany.
 *
 * Plik schematu wynika z przestrzeni nazw elementu głównego (ostatni człon URN plus `.xsd`),
 * a człon musi mieć postać identyfikatora komunikatu, więc nie wyprowadzi ścieżki poza katalog.
 * Bez sieci: `schemaValidate()` nie respektuje LIBXML_NONET, więc na czas walidacji działa
 * własny program ładujący encje, który wpuszcza tylko pliki z katalogu schematów; każdy błąd
 * libxml (także pominięty import) jest niepowodzeniem, nawet gdy walidacja zwróciła prawdę.
 * Komunikaty libxml dotyczą fikstur fikcyjnych, więc mogą trafić do wyniku testu.
 */
final class Iso20022Schema
{
    public const ENV = 'BANKIMPORT_ISO20022_XSD_DIR';

    private const NAMESPACE_PREFIX = 'urn:iso:std:iso:20022:tech:xsd:';
    private const SCHEMA_EXTENSION = '.xsd';
    /** Identyfikator komunikatu ISO 20022, np. `camt.053.001.08`. */
    private const MESSAGE_PATTERN = '/\A[a-z]{4}\.\d{3}\.\d{3}\.\d{2}\z/';

    /** Katalog schematów ze zmiennej ENV albo null, gdy jej nie ustawiono. */
    public static function directory(): ?string
    {
        $directory = getenv(self::ENV);
        return $directory === false || $directory === '' ? null : $directory;
    }

    /**
     * @return list<string> błędy walidacji („wiersz N: komunikat”), pusta lista = dokument zgodny
     */
    public static function validate(string $xml, string $directory): array
    {
        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();
        try {
            $document = new \DOMDocument();
            if (!$document->loadXML($xml, LIBXML_NONET)) {
                return self::collected('not_well_formed');
            }
            $namespace = (string) $document->documentElement->namespaceURI;
            $message = substr($namespace, strlen(self::NAMESPACE_PREFIX));
            if (strpos($namespace, self::NAMESPACE_PREFIX) !== 0 || preg_match(self::MESSAGE_PATTERN, $message) !== 1) {
                return ['unsupported_namespace: ' . $namespace];
            }
            $root = realpath($directory);
            $schema = $root === false ? false : realpath($root . '/' . $message . self::SCHEMA_EXTENSION);
            if ($schema === false) {
                return ['schema_missing: ' . $message . self::SCHEMA_EXTENSION];
            }
            libxml_set_external_entity_loader(static function (?string $public, string $system) use ($root): ?string {
                $path = realpath($system);
                return $path !== false && strpos($path, $root . DIRECTORY_SEPARATOR) === 0 ? $path : null;
            });
            // Schemat niepoprawny PHP zgłasza ostrzeżeniem obok błędów libxml: ono też jest wynikiem.
            $warnings = [];
            set_error_handler(static function (int $level, string $text) use (&$warnings): bool {
                $warnings[] = $text;
                return true;
            });
            try {
                $valid = $document->schemaValidate($schema);
            } finally {
                restore_error_handler();
            }
            return $valid && $warnings === [] && libxml_get_errors() === [] ? [] : array_merge(self::collected('schema_invalid'), $warnings);
        } finally {
            // Domyślny program ładujący; nic innego w repozytorium go nie zmienia.
            libxml_set_external_entity_loader(null);
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    /** @return list<string> */
    private static function collected(string $fallback): array
    {
        $messages = [];
        foreach (libxml_get_errors() as $error) {
            $messages[] = 'wiersz ' . $error->line . ': ' . trim($error->message);
        }
        return $messages === [] ? [$fallback] : $messages;
    }
}
