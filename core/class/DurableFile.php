<?php

namespace BankImport;

/**
 * Writes a file that survives a power failure (docs/specs/tryb-uzgadniaj.md §39.3): the content reaches the disk
 * under a temporary name first, then the file gets its name, then the directory entry reaches the disk. Without
 * the first step a failure can leave a file with its final name and no content.
 *
 * The EBICS receiver has its own BankImport\Ebics\DurableFile: it is installed separately, without the module.
 */
final class DurableFile
{
    /** Added to the target name, followed by random characters. */
    public const TEMPORARY_SUFFIX = '.tmp-';
    private const RANDOM_BYTES = 6;

    /** @return bool false when the content could not be written or named; nothing is left behind then */
    public static function write(string $path, string $content): bool
    {
        $temporary = $path . self::TEMPORARY_SUFFIX . bin2hex(random_bytes(self::RANDOM_BYTES));
        $handle = @fopen($temporary, 'xb');
        if ($handle === false) {
            return false;
        }
        $written = fwrite($handle, $content) === strlen($content) && fflush($handle) && self::sync($handle);
        fclose($handle);
        if (!$written || !@rename($temporary, $path)) {
            @unlink($temporary);
            return false;
        }
        self::syncDirectory(dirname($path));
        return true;
    }

    /**
     * Brings a file that is already there to the disk, with its name: its writer may have been interrupted, or
     * was a version that did not sync.
     */
    public static function syncExisting(string $path): bool
    {
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return false;
        }
        $synced = self::sync($handle);
        fclose($handle);
        self::syncDirectory(dirname($path));
        return $synced;
    }

    /** Not every file system can sync a directory: the content is safe then, only the name may be lost. */
    private static function syncDirectory(string $path): void
    {
        $directory = @fopen($path, 'r');
        if ($directory !== false) {
            @self::sync($directory);
            fclose($directory);
        }
    }

    /** @param resource $handle */
    private static function sync($handle): bool
    {
        // fsync() came with PHP 8.1; on 8.0 the file is written without it, as before.
        return !function_exists('fsync') || fsync($handle);
    }
}
