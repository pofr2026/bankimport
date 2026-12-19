<?php

namespace BankImport\Tests\Support\Integration;

/**
 * The Dolibarr debug log of web requests (UZG-63 for pages, docs/specs/tryb-uzgadniaj.md §31): the
 * syslog module is off in the harness, so it is switched on in the database for the duration of
 * $run, writing to a scratch file, and switched off again. LedgerFixture::debugLog() does the same
 * for code run inside the test process.
 */
final class HttpDebugLog
{
    private const SETTINGS = ['MAIN_MODULE_SYSLOG', 'SYSLOG_HANDLERS', 'SYSLOG_FILE', 'SYSLOG_LEVEL'];

    public static function capture(callable $run): string
    {
        global $db, $conf;
        require_once DOL_DOCUMENT_ROOT . '/core/lib/admin.lib.php';
        $file = DOL_DATA_ROOT . '/bankimport-2e-' . bin2hex(random_bytes(4)) . '.log';
        $values = ['1', '["mod_syslog_file"]', $file, (string) LOG_DEBUG];
        foreach (array_combine(self::SETTINGS, $values) as $name => $value) {
            dolibarr_set_const($db, $name, $value, 'chaine', 0, '', $conf->entity);
        }
        try {
            $run();
        } finally {
            foreach (self::SETTINGS as $name) {
                dolibarr_del_const($db, $name, $conf->entity);
            }
        }
        return self::take($file);
    }

    /** The content of a captured log file, which is removed; an empty capture is a broken capture. */
    public static function take(string $file): string
    {
        $log = is_file($file) ? (string) file_get_contents($file) : '';
        @unlink($file);
        if ($log === '') {
            throw new \RuntimeException('Debug log stayed empty: the capture does not work.');
        }
        return $log;
    }
}
