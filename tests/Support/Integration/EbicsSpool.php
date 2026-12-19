<?php

namespace BankImport\Tests\Support\Integration;

use BankImport\EbicsInbox;

/**
 * The receiver's side of the spool for harness tests (docs/specs/odbior-ebics.md §4, §21): a fresh
 * `incoming/` and `requests/` under the system temp directory (shared by the tests and the web server
 * in the Dolibarr container), containers built with ZipArchive and handed over as `<sha256>.zip`, and
 * the module settings that point at them. Everything fictitious; no receiver code runs.
 */
final class EbicsSpool
{
    public string $root;
    public string $incoming;
    public string $requests;
    public string $journal;

    public function __construct()
    {
        $this->root = sys_get_temp_dir() . '/bi-ebics-' . bin2hex(random_bytes(6));
        $this->incoming = $this->root . '/incoming';
        $this->requests = $this->root . '/requests';
        $this->journal = $this->root . '/journal.jsonl';
        foreach ([$this->root, $this->incoming, $this->requests] as $directory) {
            if (!mkdir($directory, 0775)) {
                throw new \RuntimeException('No spool directory');
            }
        }
    }

    /**
     * A container with $files (name in the container => content) handed over into `incoming/`.
     *
     * @param array<string, string> $files
     * @param ?callable(\ZipArchive): void $tamper changes the archive before it is closed
     * @return string the container's SHA-256
     */
    public function put(array $files, ?callable $tamper = null): string
    {
        return $this->handOver($this->zip($files, $tamper));
    }

    /** Bytes handed over under the name of their SHA-256 (or of $sha, to break the name). */
    public function handOver(string $bytes, ?string $sha = null): string
    {
        $sha = $sha ?? hash('sha256', $bytes);
        if (file_put_contents($this->incoming . '/' . $sha . '.zip', $bytes) !== strlen($bytes)) {
            throw new \RuntimeException('Package not handed over');
        }
        return $sha;
    }

    /**
     * @param array<string, string> $files
     * @param ?callable(\ZipArchive): void $tamper
     */
    public function zip(array $files, ?callable $tamper = null): string
    {
        $path = $this->root . '/build-' . bin2hex(random_bytes(4)) . '.zip';
        $zip = new \ZipArchive();
        if ($zip->open($path, \ZipArchive::CREATE | \ZipArchive::EXCL) !== true) {
            throw new \RuntimeException('No container');
        }
        foreach ($files as $name => $content) {
            $zip->addFromString($name, $content);
        }
        if ($tamper !== null) {
            $tamper($zip);
        }
        $zip->close();
        $bytes = (string) file_get_contents($path);
        unlink($path);
        return $bytes;
    }

    /** Settings of the module for this spool and the accounts of the EBICS user. */
    public function settings(array $accountIds, array $more = []): array
    {
        return $more + [
            EbicsInbox::SETTING_INCOMING => $this->incoming,
            EbicsInbox::SETTING_REQUESTS => $this->requests,
            EbicsInbox::SETTING_JOURNAL  => $this->journal,
            EbicsInbox::SETTING_ACCOUNTS => implode(',', $accountIds),
        ];
    }

    /** Runs $run with the module set up for this spool and accounts (constants restored after). */
    public function with(array $accountIds, callable $run, array $more = []): void
    {
        HarnessFixtures::withConstants(array_map('strval', $this->settings($accountIds, $more)), $run);
    }

    /** @return array<string, string> name => SHA-256 of every file in $directory (dot files too) */
    public static function listing(string $directory): array
    {
        $files = [];
        foreach (scandir($directory) ?: [] as $name) {
            if ($name !== '.' && $name !== '..') {
                $path = $directory . '/' . $name;
                $files[$name] = is_file($path) ? (string) hash_file('sha256', $path) : 'dir';
            }
        }
        ksort($files);
        return $files;
    }

    /** @return list<array<string, mixed>> decoded request files */
    public function requestFiles(): array
    {
        $requests = [];
        foreach (self::listing($this->requests) as $name => $hash) {
            $requests[$name] = json_decode((string) file_get_contents($this->requests . '/' . $name), true);
        }
        return $requests;
    }
}
