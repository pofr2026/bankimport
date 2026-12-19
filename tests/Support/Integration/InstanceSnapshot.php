<?php

namespace BankImport\Tests\Support\Integration;

/**
 * Everything a run could leave behind in the disposable Dolibarr: the checksum of every table of the
 * database (listed from the database, not written out, so a table added later is covered too) and
 * every file below Dolibarr's document root (path, size, SHA-256). R2-B1 (docs/specs/tryb-uzgadniaj.md
 * §15, §33): in reconcile mode only the module's own tables and its document directory may change.
 *
 * FinancialSnapshot stays the readable account of the financial tables; this one answers "what else
 * changed at all".
 */
final class InstanceSnapshot
{
    /** Table name prefix (after MAIN_DB_PREFIX) and document directory of the module. */
    public const MODULE_TABLE_PREFIX = 'bankimport_';
    public const MODULE_DIRECTORY = 'bankimport';

    /**
     * @param array<string, array{n: string, checksum: ?string}> $tables
     * @param array<string, string>                              $files relative path => "size:sha256"
     */
    private function __construct(private array $tables, private array $files)
    {
    }

    /** @param \DoliDB $db */
    public static function capture($db): self
    {
        return new self(FinancialSnapshot::tableChecksums($db, self::tables($db)), self::files(DOL_DATA_ROOT));
    }

    /**
     * Every table of the instance (without MAIN_DB_PREFIX), or only the module's own ones.
     *
     * @param \DoliDB $db
     * @return list<string>
     */
    public static function tables($db, bool $moduleOnly = false): array
    {
        $prefix = MAIN_DB_PREFIX . ($moduleOnly ? self::MODULE_TABLE_PREFIX : '');
        $resql = $db->query("SHOW TABLES LIKE '" . $db->escape(addcslashes($prefix, '_%')) . "%'");
        if (!$resql) {
            throw new \RuntimeException('Tables not listed: ' . $db->lasterror());
        }
        $tables = [];
        while ($row = $db->fetch_row($resql)) {
            $tables[] = substr((string) $row[0], strlen(MAIN_DB_PREFIX));
        }
        if ($tables === []) {
            // An empty list would compare equal before and after and hide every change.
            throw new \RuntimeException('No tables listed for prefix ' . $prefix);
        }
        return $tables;
    }

    /**
     * What differs in $after, outside the module's own tables and directory: "table <name>" and
     * "file <path>" entries (an empty list when the module was the only writer).
     *
     * @return list<string>
     */
    public function changesOutsideTheModule(self $after): array
    {
        $changes = [];
        foreach (self::differingKeys($this->tables, $after->tables) as $table) {
            if (strpos($table, self::MODULE_TABLE_PREFIX) !== 0) {
                $changes[] = 'table ' . $table;
            }
        }
        foreach (self::differingKeys($this->files, $after->files) as $path) {
            if (strpos($path, self::MODULE_DIRECTORY . '/') !== 0) {
                $changes[] = 'file ' . $path;
            }
        }
        return $changes;
    }

    /**
     * Module tables and module files that changed (the run must have left a trace there, otherwise
     * the comparison would not prove that it ran).
     *
     * @return list<string>
     */
    public function changesInsideTheModule(self $after): array
    {
        $changes = [];
        foreach (self::differingKeys($this->tables, $after->tables) as $table) {
            if (strpos($table, self::MODULE_TABLE_PREFIX) === 0) {
                $changes[] = 'table ' . $table;
            }
        }
        foreach (self::differingKeys($this->files, $after->files) as $path) {
            if (strpos($path, self::MODULE_DIRECTORY . '/') === 0) {
                $changes[] = 'file ' . $path;
            }
        }
        return $changes;
    }

    /** @return list<string> */
    private static function differingKeys(array $before, array $after): array
    {
        $keys = array_unique(array_merge(array_keys($before), array_keys($after)));
        $differing = array_filter($keys, static fn($key): bool => ($before[$key] ?? null) !== ($after[$key] ?? null));
        sort($differing);
        return array_values(array_map('strval', $differing));
    }

    /** @return array<string, string> */
    private static function files(string $root): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if (!$file->isFile()) {
                continue;
            }
            $path = substr($file->getPathname(), strlen(rtrim($root, '/')) + 1);
            // A file the test process may not read still counts, by size and modification time.
            $content = $file->isReadable() ? hash_file('sha256', $file->getPathname()) : 'unreadable@' . $file->getMTime();
            $files[$path] = $file->getSize() . ':' . $content;
        }
        return $files;
    }
}
