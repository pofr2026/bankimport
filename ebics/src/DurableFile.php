<?php

namespace BankImport\Ebics;

/**
 * Zapis pliku, który po powrocie przetrwa awarię zasilania: plik tymczasowy w katalogu docelowym,
 * `fsync` pliku, uprawnienia, potem nazwa docelowa i `fsync` katalogu. Wspólny dla archiwum
 * i katalogu przekazania. Przerwanie w dowolnym miejscu zostawia najwyżej plik tymczasowy
 * z przedrostkiem TEMP_PREFIX, nigdy niepełny plik docelowy. Wymaga PHP 8.1 (`fsync`).
 *
 * Bez `$replace` istniejący plik docelowy nigdy nie jest zastępowany: nazwa powstaje przez `link()`,
 * który odmawia przy istniejącym celu (w przeciwieństwie do `rename()`), także gdy dwa procesy
 * piszą naraz.
 */
final class DurableFile
{
    /** Przedrostek plików tymczasowych; pliki z nim nie są paczkami. */
    public const TEMP_PREFIX = '.partial-';
    private const RANDOM_BYTES = 8;
    /** Nowy plik bez praw dla grupy i innych; szersze prawa nadaje dopiero jawny `chmod`. */
    private const PRIVATE_UMASK = 0077;

    /**
     * `fopen()`, przy którym nowy plik od utworzenia ma prawa tylko dla właściciela, także gdy proces
     * działa z innym umask niż `bin/receive`.
     *
     * @return resource|false
     */
    public static function openPrivate(string $path, string $mode)
    {
        $previous = umask(self::PRIVATE_UMASK);
        try {
            return @fopen($path, $mode);
        } finally {
            umask($previous);
        }
    }

    /** @throws ReceiverFailure gdy którykolwiek krok się nie powiódł (plik tymczasowy usunięty) */
    public static function write(string $directory, string $name, string $bytes, int $mode, bool $replace = false): void
    {
        $temp = $directory . '/' . self::TEMP_PREFIX . bin2hex(random_bytes(self::RANDOM_BYTES));
        $target = $directory . '/' . $name;
        $handle = self::openPrivate($temp, 'xb');
        if ($handle === false) {
            throw new ReceiverFailure('durable_write_open_failed');
        }
        $written = fwrite($handle, $bytes) === strlen($bytes) && fflush($handle) && fsync($handle);
        fclose($handle);
        try {
            if (!$written || !@chmod($temp, $mode)) {
                throw new ReceiverFailure('durable_write_failed');
            }
            if ($replace) {
                if (!@rename($temp, $target)) {
                    throw new ReceiverFailure('durable_write_rename_failed');
                }
            } elseif (!@link($temp, $target)) {
                throw new ReceiverFailure(file_exists($target) ? 'durable_write_target_exists' : 'durable_write_link_failed');
            }
        } finally {
            if (is_file($temp)) {
                @unlink($temp);
            }
        }
        self::syncDirectory($directory);
    }

    /** Ponowne utrwalenie istniejącego pliku i jego wpisu w katalogu (np. po przerwanym zapisie). */
    public static function syncExisting(string $path): void
    {
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            throw new ReceiverFailure('durable_sync_open_failed');
        }
        $synced = fsync($handle);
        fclose($handle);
        if (!$synced) {
            throw new ReceiverFailure('durable_sync_failed');
        }
        self::syncDirectory(dirname($path));
    }

    /** Usuwa pliki tymczasowe po przerwanych zapisach; zwraca ich liczbę. */
    public static function removeLeftovers(string $directory): int
    {
        $removed = 0;
        foreach (self::names($directory) as $name) {
            if (strpos($name, self::TEMP_PREFIX) === 0 && is_file($directory . '/' . $name) && @unlink($directory . '/' . $name)) {
                $removed++;
            }
        }
        return $removed;
    }

    /**
     * Nazwy plików w katalogu (bez `glob`, który traktuje `[` i `*` w ścieżce jako wzorzec).
     *
     * @return list<string>
     */
    public static function names(string $directory): array
    {
        $names = @scandir($directory);
        return $names === false ? [] : array_values(array_diff($names, ['.', '..']));
    }

    private static function syncDirectory(string $directory): void
    {
        $handle = @fopen($directory, 'r');
        if ($handle === false) {
            throw new ReceiverFailure('durable_directory_open_failed');
        }
        $synced = fsync($handle);
        fclose($handle);
        if (!$synced) {
            throw new ReceiverFailure('durable_directory_sync_failed');
        }
    }
}
