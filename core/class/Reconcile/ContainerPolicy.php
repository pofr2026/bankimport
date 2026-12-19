<?php

namespace BankImport\Reconcile;

/**
 * Kontrola listy plików kontenera ZIP przysłanego przez bank, zanim cokolwiek zostanie
 * rozpakowane (docs/specs/odbior-ebics.md §7.2 wiersz 1, EB-10). Kontener jest niezaufany:
 * odrzucany w całości, gdy choć jeden plik ma niebezpieczną nazwę albo przekracza limit.
 *
 * Wejście to opis plików z katalogu centralnego ZIP (nazwa, rozmiar po rozpakowaniu, rozmiar
 * skompresowany), który czyta klej; polityka nie otwiera plików. Limity podaje wywołujący
 * z konfiguracji. Problemy wskazują pozycję pliku, nigdy jego nazwy ani treści (nazwa pochodzi
 * od banku i może zawierać dane).
 *
 * [do potwierdzenia] Kontener ma być płaski: każdy podkatalog jest odrzucany. Powód: kopia
 * lokalna i przetwarzanie nie potrzebują struktury katalogów, a ścieżka to główny wektor ataku
 * („zip slip”). Odrzucona alternatywa: dopuszczenie podkatalogów bez `..`. Próba S-2 na banku
 * pokaże, czy kontenery banku są płaskie.
 */
final class ContainerPolicy
{
    public const EMPTY = 'container_empty';
    public const TOO_MANY_ENTRIES = 'too_many_entries';
    public const TOTAL_TOO_LARGE = 'container_too_large';
    public const MALFORMED_ENTRY = 'entry_malformed';
    public const UNSAFE_NAME = 'entry_name_unsafe';
    public const NOT_XML = 'entry_not_xml';
    public const DUPLICATE_NAME = 'entry_name_duplicate';
    public const ENTRY_TOO_LARGE = 'entry_too_large';
    public const COMPRESSION_RATIO = 'entry_compression_ratio';

    /** Rozszerzenie pliku komunikatu camt (bez rozróżniania wielkości liter). */
    private const MESSAGE_EXTENSION = '.xml';
    /**
     * Nazwa bezpieczna: wyłącznie drukowalne ASCII, bez separatorów katalogów, dwukropka (litera
     * dysku, strumienie NTFS) i kropki na początku (pliki ukryte, `.`, `..`). Tylko ASCII, żeby
     * porównanie bez wielkości liter było pewne także na systemach plików, które je składają.
     */
    private const SAFE_NAME = '/\A[\x20-\x2D\x30-\x39\x3B-\x5B\x5D-\x7E][\x20-\x2E\x30-\x39\x3B-\x5B\x5D-\x7E]*\z/';

    private int $maxEntries;
    private int $maxNameBytes;
    private int $maxEntryBytes;
    private int $maxTotalBytes;
    private int $maxCompressionRatio;

    public function __construct(int $maxEntries, int $maxNameBytes, int $maxEntryBytes, int $maxTotalBytes, int $maxCompressionRatio)
    {
        foreach ([$maxEntries, $maxNameBytes, $maxEntryBytes, $maxTotalBytes, $maxCompressionRatio] as $limit) {
            if ($limit <= 0) {
                throw new \InvalidArgumentException('container_limit_not_positive');
            }
        }
        $this->maxEntries = $maxEntries;
        $this->maxNameBytes = $maxNameBytes;
        $this->maxEntryBytes = $maxEntryBytes;
        $this->maxTotalBytes = $maxTotalBytes;
        $this->maxCompressionRatio = $maxCompressionRatio;
    }

    /**
     * @param list<mixed> $entries opisy plików: array{name: string, size: int, compressedSize: int}
     * @return list<array{code: string, entry?: int}> pusta lista: kontener przyjęty
     */
    public function check(array $entries): array
    {
        if ($entries === []) {
            return [['code' => self::EMPTY]];
        }
        if (count($entries) > $this->maxEntries) {
            // Dalsze kontrole nie mają sensu: nie przeglądamy dowolnie długiej listy.
            return [['code' => self::TOO_MANY_ENTRIES]];
        }

        $problems = [];
        $seen = [];
        $total = 0;
        foreach (array_values($entries) as $position => $entry) {
            $code = $this->entryProblem($entry, $seen);
            if ($code !== null) {
                $problems[] = ['code' => $code, 'entry' => $position];
            }
            if ($code !== self::MALFORMED_ENTRY) {
                $total += $entry['size'];
            }
        }
        if ($total > $this->maxTotalBytes) {
            $problems[] = ['code' => self::TOTAL_TOO_LARGE];
        }
        return $problems;
    }

    /**
     * Pierwszy problem pliku albo null.
     *
     * @param mixed $entry
     * @param array<string, true> $seen nazwy już widziane (małymi literami)
     */
    private function entryProblem($entry, array &$seen): ?string
    {
        if (!is_array($entry)) {
            return self::MALFORMED_ENTRY;
        }
        $name = $entry['name'] ?? null;
        $size = $entry['size'] ?? null;
        $compressed = $entry['compressedSize'] ?? null;
        if (!is_string($name) || !is_int($size) || !is_int($compressed) || $size < 0 || $compressed < 0) {
            return self::MALFORMED_ENTRY;
        }
        if (strlen($name) > $this->maxNameBytes || preg_match(self::SAFE_NAME, $name) !== 1) {
            return self::UNSAFE_NAME;
        }
        $folded = strtolower($name);
        if (substr($folded, -strlen(self::MESSAGE_EXTENSION)) !== self::MESSAGE_EXTENSION) {
            return self::NOT_XML;
        }
        if (isset($seen[$folded])) {
            return self::DUPLICATE_NAME;
        }
        $seen[$folded] = true;
        if ($size > $this->maxEntryBytes) {
            return self::ENTRY_TOO_LARGE;
        }
        // Rozmiar po rozpakowaniu ograniczony krotnością rozmiaru skompresowanego (bomba ZIP);
        // porównanie mnożeniem, bez dzielenia przez zero i bez liczb zmiennoprzecinkowych.
        if ($size > $compressed * $this->maxCompressionRatio) {
            return self::COMPRESSION_RATIO;
        }
        return null;
    }
}
