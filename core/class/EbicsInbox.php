<?php

namespace BankImport;

use BankImport\Reconcile\AccountModePolicy;
use BankImport\Reconcile\ContainerPolicy;
use BankImport\Reconcile\PackageCheck;
use BankImport\Reconcile\ReceiptJournalView;
use BankImport\Reconcile\StatementRegister;

require_once __DIR__ . '/AccountModeStore.php';
require_once __DIR__ . '/EvidenceRegistry.php';
require_once __DIR__ . '/RegisterSql.php';
require_once __DIR__ . '/Reconcile/AccountModePolicy.php';
require_once __DIR__ . '/Reconcile/ContainerPolicy.php';
require_once __DIR__ . '/Reconcile/PackageCheck.php';
require_once __DIR__ . '/Reconcile/ReceiptJournalView.php';
require_once __DIR__ . '/Reconcile/StatementRegister.php';

/**
 * Packages handed over by the EBICS receiver (docs/specs/odbior-ebics.md §4, §7, §21): the module
 * side of the spool. Reads `incoming/` (never writes or deletes there, D62-e), checks each container
 * (ContainerPolicy) and its files (PackageCheck), registers the files of a complete package for the
 * reconcile-mode accounts of the EBICS user (EvidenceRegistry::ingest(), channel `ebics`), and keeps
 * the module's state of every package (§21.1). Writes a fetch request into `requests/` for the
 * "Fetch" button; never talks to the bank. Reads the receiver's journal when it is configured.
 *
 * Callers check user rights and the CSRF token; this class checks the account side (entity, mode)
 * through DolibarrLedger and the register. Nothing logged or stored here holds a file's content,
 * a file name given by the bank or an account number (UZG-63, §8.6).
 */
final class EbicsInbox
{
    use RegisterSql;

    /** Table names without prefix. */
    public const PACKAGE_TABLE = 'bankimport_package';
    public const ENTRY_TABLE = 'bankimport_package_entry';
    public const TABLES = [self::PACKAGE_TABLE, self::ENTRY_TABLE];

    /** Right `bankimport` / RIGHT: fetch, process and reprocess packages (§11); module number + RIGHT_OFFSET. */
    public const RIGHT = 'ebics_fetch';
    public const RIGHT_OFFSET = 2;

    /** Module states of a package (§21.1); receiver states come from its journal. */
    public const STATE_PROCESSING = 'processing';
    public const STATE_REJECTED = 'rejected';
    public const STATES = [self::STATE_PROCESSING, PackageCheck::STATE_COMPLETE, PackageCheck::STATE_INCOMPLETE,
        PackageCheck::STATE_PARSE_FAILED, self::STATE_REJECTED];
    /** States "Reprocess" accepts (besides a stale `processing`, §21.2 pkt 8). */
    public const REPROCESSABLE = [PackageCheck::STATE_INCOMPLETE, PackageCheck::STATE_PARSE_FAILED, self::STATE_REJECTED];

    /** Reasons of a rejected container besides ContainerPolicy codes (§21.2 pkt 4). */
    public const REJECTED_CONTAINER_MISSING = 'container_missing';
    public const REJECTED_HASH_MISMATCH = 'container_hash_mismatch';
    public const REJECTED_UNREADABLE = 'container_unreadable';
    public const REJECTED_ENTRY_ENCRYPTED = 'entry_encrypted';
    public const REJECTED_ENTRY_SIZE_MISMATCH = 'entry_size_mismatch';
    /** A file read for the ordinary import does not hash to what processing recorded (G2D63-13). */
    public const REJECTED_ENTRY_HASH_MISMATCH = 'entry_hash_mismatch';

    /** Refusals of an action (nothing written). */
    public const REFUSED_NOT_CONFIGURED = 'ebics_not_configured';
    public const REFUSED_INCOMING_UNREADABLE = 'incoming_unreadable';
    public const REFUSED_REQUESTS_UNWRITABLE = 'requests_unwritable';
    public const REFUSED_ZIP_UNAVAILABLE = 'zip_unavailable';
    public const REFUSED_UNKNOWN_PACKAGE = 'unknown_package';
    public const REFUSED_NOT_REPROCESSABLE = 'package_not_reprocessable';
    public const REFUSED_BUSY = 'package_busy';
    public const REFUSED_NOT_FOR_IMPORT = 'entry_not_for_import';

    /** Settings (Dolibarr constants of the current entity, §21.2 pkt 1). */
    public const SETTING_INCOMING = 'BANKIMPORT_EBICS_INCOMING';
    public const SETTING_REQUESTS = 'BANKIMPORT_EBICS_REQUESTS';
    public const SETTING_JOURNAL = 'BANKIMPORT_EBICS_JOURNAL';
    public const SETTING_ACCOUNTS = 'BANKIMPORT_EBICS_ACCOUNTS';
    public const SETTING_CLAIM_MINUTES = 'BANKIMPORT_EBICS_CLAIM_MINUTES';
    public const SETTING_REQUEST_WARN_HOURS = 'BANKIMPORT_EBICS_REQUEST_WARN_HOURS';
    public const SETTING_MAX_ENTRIES = 'BANKIMPORT_EBICS_MAX_ENTRIES';
    public const SETTING_MAX_NAME_BYTES = 'BANKIMPORT_EBICS_MAX_NAME_BYTES';
    public const SETTING_MAX_ENTRY_BYTES = 'BANKIMPORT_EBICS_MAX_ENTRY_BYTES';
    public const SETTING_MAX_TOTAL_BYTES = 'BANKIMPORT_EBICS_MAX_TOTAL_BYTES';
    public const SETTING_MAX_RATIO = 'BANKIMPORT_EBICS_MAX_RATIO';
    /** Container limits in ContainerPolicy's argument order, with their defaults (D63-i); entry bytes default to the upload limit. */
    public const LIMIT_SETTINGS = [
        self::SETTING_MAX_ENTRIES     => 100,
        self::SETTING_MAX_NAME_BYTES  => 255,
        self::SETTING_MAX_ENTRY_BYTES => null,
        self::SETTING_MAX_TOTAL_BYTES => 50 * 1024 * 1024,
        self::SETTING_MAX_RATIO       => 200,
    ];
    /** Newest packages listed on the screen (§11); older ones stay in the table. */
    public const LIST_LIMIT = 50;
    public const DEFAULT_CLAIM_MINUTES = 30;
    /** One day of the daily schedule (E-P5) plus an hour of slack. */
    public const DEFAULT_REQUEST_WARN_HOURS = 25;
    /** Bytes of the receiver's journal read from its end. */
    public const JOURNAL_TAIL_BYTES = 262144;

    /** A package in `incoming/` is the receiver's `<sha256>.zip` (anything else is ignored). */
    private const PACKAGE_EXTENSION = '.zip';
    private const REQUEST_EXTENSION = '.json';
    /**
     * A request is written under this prefix and suffix and renamed: the receiver takes every `*.json`
     * (Spool::pendingRequests()), so a half-written request must not end in `.json`.
     */
    private const PARTIAL_PREFIX = '.partial-';
    private const PARTIAL_SUFFIX = '.tmp';
    private const RANDOM_BYTES = 6;

    /** @var \DoliDB */
    private $db;

    /** @param \DoliDB $db */
    public function __construct($db)
    {
        $this->db = $db;
    }

    /**
     * Every code a package or an entry may store as its reason (column sizes, texts): container and
     * package checks, rejections here and refusals of the register (ingest()).
     *
     * @return list<string>
     */
    public static function reasons(): array
    {
        // Public code constants (lower-case words) of a class whose names start with $prefix.
        $constants = static function (string $class, string $prefix): array {
            $values = array();
            foreach ((new \ReflectionClass($class))->getReflectionConstants(\ReflectionClassConstant::IS_PUBLIC) as $constant) {
                $value = $constant->getValue();
                if (strpos($constant->getName(), $prefix) === 0 && is_string($value) && preg_match('/\A[a-z]+(_[a-z]+)+\z/', $value) === 1) {
                    $values[] = $value;
                }
            }
            return $values;
        };
        return array_values(array_unique(array_merge(
            array(PackageCheck::OUTCOME_OK, PackageCheck::PARSE_FAILED, PackageCheck::ACCOUNT_UNKNOWN, PackageCheck::CURRENCY_MISMATCH,
                PackageCheck::ACCOUNT_MODE_UNSET, PackageCheck::STATEMENT_CHECKS_BLOCKING, StatementRegister::REFUSED_FIELD_TOO_LONG,
                AccountModeStore::UNREADABLE, AccountModeStore::ACCOUNT_UNAVAILABLE, AccountModePolicy::NOT_RECONCILE_MODE),
            $constants(ContainerPolicy::class, ''),
            $constants(self::class, 'REJECTED_'),
            $constants(EvidenceRegistry::class, 'REFUSED_')
        )));
    }

    /** Whether the module is configured to read packages (without it the screen has no EBICS section). */
    public static function configured(): bool
    {
        return getDolGlobalString(self::SETTING_INCOMING) !== '';
    }

    /**
     * "Fetch" (§4 pkt 2, EB-24): a request file for the receiver's next run, nothing else.
     *
     * @return string|null null on success, else a refusal
     */
    public function requestFetch(\User $user): ?string
    {
        global $conf;
        $directory = getDolGlobalString(self::SETTING_REQUESTS);
        if ($directory === '' || !is_dir($directory) || !is_writable($directory)) {
            return $directory === '' ? self::REFUSED_NOT_CONFIGURED : self::REFUSED_REQUESTS_UNWRITABLE;
        }
        $name = dol_print_date(dol_now(), '%Y%m%dT%H%M%S', 'gmt') . '-' . bin2hex(random_bytes(self::RANDOM_BYTES)) . self::REQUEST_EXTENSION;
        $body = json_encode(array('entity' => (int) $conf->entity, 'user' => (int) $user->id, 'requested_at' => dol_print_date(dol_now(), 'standard', 'gmt')));
        $partial = $directory . '/' . self::PARTIAL_PREFIX . $name . self::PARTIAL_SUFFIX;
        if (file_put_contents($partial, $body) !== strlen((string) $body) || !rename($partial, $directory . '/' . $name)) {
            @unlink($partial);
            dol_syslog(__CLASS__ . ' cannot write a fetch request', LOG_ERR);
            return self::REFUSED_REQUESTS_UNWRITABLE;
        }
        return null;
    }

    /**
     * Requests not yet served by the receiver (§11): how many, and the age of the oldest in hours.
     *
     * @return array{count: int, oldestHours: ?int, warn: bool}|string a refusal when the directory cannot be read
     */
    public function pendingRequests()
    {
        $directory = getDolGlobalString(self::SETTING_REQUESTS);
        $names = $directory === '' ? false : @scandir($directory);
        if ($names === false) {
            return $directory === '' ? self::REFUSED_NOT_CONFIGURED : self::REFUSED_REQUESTS_UNWRITABLE;
        }
        $oldest = null;
        $count = 0;
        foreach ($names as $name) {
            $path = $directory . '/' . $name;
            // The same rule as the receiver's Spool::pendingRequests(): every `*.json` file is a request.
            if (substr($name, -strlen(self::REQUEST_EXTENSION)) === self::REQUEST_EXTENSION && is_file($path)) {
                $count++;
                $oldest = min($oldest ?? PHP_INT_MAX, (int) filemtime($path));
            }
        }
        $hours = $oldest === null ? null : intdiv(max(0, dol_now() - $oldest), 3600);
        $warnAfter = self::positiveSetting(self::SETTING_REQUEST_WARN_HOURS, self::DEFAULT_REQUEST_WARN_HOURS);
        return array('count' => $count, 'oldestHours' => $hours, 'warn' => $hours !== null && $hours >= $warnAfter);
    }

    /**
     * Packages in `incoming/` without a row yet (§21.2 pkt 2).
     *
     * @return list<string>|string their SHA-256 in name order, or a refusal
     */
    public function newPackages()
    {
        $incoming = $this->incomingPackages();
        if (is_string($incoming)) {
            return $incoming;
        }
        $known = $this->select('SELECT sha256 FROM ' . MAIN_DB_PREFIX . self::PACKAGE_TABLE . ' WHERE entity = ' . $this->entity());
        if ($known === null) {
            return AccountModeStore::UNREADABLE;
        }
        return array_values(array_diff($incoming, array_map(static function ($row): string {
            return (string) $row->sha256;
        }, $known)));
    }

    /**
     * Process every new package (D63-d). A package claimed by another run meanwhile is skipped.
     *
     * @return array{refusal: ?string, processed: list<array{sha256: string, state: string, reason: ?string}>}
     */
    public function processNew(\User $user): array
    {
        $new = $this->newPackages();
        if (is_string($new)) {
            return array('refusal' => $new, 'processed' => array());
        }
        $accounts = $this->accounts();
        if (is_string($accounts)) {
            return array('refusal' => $accounts, 'processed' => array());
        }
        $processed = array();
        foreach ($new as $sha) {
            $result = $this->handle($sha, $user, false, $accounts);
            if (is_string($result)) {
                if ($result === self::REFUSED_BUSY) {
                    continue;
                }
                return array('refusal' => $result, 'processed' => $processed);
            }
            $processed[] = $result;
        }
        return array('refusal' => null, 'processed' => $processed);
    }

    /**
     * "Reprocess" (§7.3, EB-12): the same path on the local copy in `incoming/`, for a package that is
     * not complete or whose run was interrupted; no request file, no bank.
     *
     * @return array{sha256: string, state: string, reason: ?string}|string the new state, or a refusal
     */
    public function reprocess(string $sha, \User $user)
    {
        if (!self::isSha256($sha)) {
            return self::REFUSED_UNKNOWN_PACKAGE;
        }
        $accounts = $this->accounts();
        return is_string($accounts) ? $accounts : $this->handle($sha, $user, true, $accounts);
    }

    /**
     * The newest LIST_LIMIT packages of the current entity, newest first, with their entries (§11 list).
     *
     * @return list<array{id: int, sha256: string, state: string, reason: ?string, reasonEntry: ?int, received: string,
     *               processed: ?string, stale: bool, statements: int, entries: list<array{index: int, statements: int, outcome: string,
     *               manualImport: bool, evidence: ?int}>}>|string
     */
    public function packages()
    {
        $rows = $this->select('SELECT rowid, sha256, state, reason, reason_entry, date_creation, date_processed, date_claim FROM '
            . MAIN_DB_PREFIX . self::PACKAGE_TABLE . ' WHERE entity = ' . $this->entity() . ' ORDER BY rowid DESC' . $this->db->plimit(self::LIST_LIMIT));
        $ids = $rows === null ? array() : array_map(static function ($row): int {
            return (int) $row->rowid;
        }, $rows);
        $entries = $rows === null ? null : ($ids === array() ? array() : $this->select('SELECT fk_package, entry_index, statement_count, outcome, manual_import, fk_evidence FROM '
            . MAIN_DB_PREFIX . self::ENTRY_TABLE . ' WHERE fk_package IN (' . implode(', ', $ids) . ') ORDER BY fk_package, entry_index'));
        if ($entries === null) {
            return AccountModeStore::UNREADABLE;
        }
        $byPackage = array();
        foreach ($entries as $entry) {
            $byPackage[(int) $entry->fk_package][] = array(
                'index'        => (int) $entry->entry_index,
                'statements'   => (int) $entry->statement_count,
                'outcome'      => (string) $entry->outcome,
                'manualImport' => (int) $entry->manual_import === 1,
                'evidence'     => $entry->fk_evidence === null ? null : (int) $entry->fk_evidence,
            );
        }
        $stale = $this->staleBefore();
        $packages = array();
        foreach ($rows as $row) {
            $id = (int) $row->rowid;
            $packageEntries = $byPackage[$id] ?? array();
            $packages[] = array(
                'id'          => $id,
                'sha256'      => (string) $row->sha256,
                'state'       => (string) $row->state,
                'reason'      => $row->reason === null ? null : (string) $row->reason,
                'reasonEntry' => $row->reason_entry === null ? null : (int) $row->reason_entry,
                'received'    => (string) $row->date_creation,
                'processed'   => $row->date_processed === null ? null : (string) $row->date_processed,
                'stale'       => (string) $row->state === self::STATE_PROCESSING && $row->date_claim !== null && $this->db->jdate($row->date_claim) < $stale,
                'statements'  => array_sum(array_column($packageEntries, 'statements')),
                'entries'     => $packageEntries,
            );
        }
        return $packages;
    }

    /**
     * The receiver's journal (§21.2 pkt 10), when configured and readable.
     *
     * @return array<string, mixed>|null ReceiptJournalView::read(), or null without a readable journal
     */
    public function journal(): ?array
    {
        $path = getDolGlobalString(self::SETTING_JOURNAL);
        $size = $path === '' || !is_file($path) || !is_readable($path) ? false : filesize($path);
        if ($size === false) {
            return null;
        }
        $offset = max(0, $size - self::JOURNAL_TAIL_BYTES);
        $tail = @file_get_contents($path, false, null, $offset, self::JOURNAL_TAIL_BYTES);
        return $tail === false ? null : ReceiptJournalView::read($tail, $offset > 0);
    }

    /**
     * A file of a complete package that holds a statement of an import-mode account, for the ordinary
     * import with preview (§9, D63-e), read from the copy in `incoming/` and checked against its hash.
     *
     * @return string|array{content: string, sha256: string} the file, or a refusal
     */
    public function entryForImport(string $sha, int $index)
    {
        $rows = !self::isSha256($sha) ? array() : $this->select(
            'SELECT e.sha256, e.filesize FROM ' . MAIN_DB_PREFIX . self::ENTRY_TABLE . ' AS e JOIN ' . MAIN_DB_PREFIX . self::PACKAGE_TABLE . ' AS p'
            . ' ON p.rowid = e.fk_package WHERE p.entity = ' . $this->entity() . ' AND p.sha256 = ' . $this->quote($sha)
            . " AND p.state = '" . PackageCheck::STATE_COMPLETE . "' AND e.manual_import = 1 AND e.entry_index = " . $index
        );
        if ($rows === null) {
            return AccountModeStore::UNREADABLE;
        }
        if ($rows === array()) {
            return self::REFUSED_NOT_FOR_IMPORT;
        }
        if (!class_exists('ZipArchive')) {
            return self::REFUSED_ZIP_UNAVAILABLE;
        }
        $container = $this->openContainer($sha);
        if (is_string($container)) {
            return $container;
        }
        $content = $container->getFromIndex($index, (int) $rows[0]->filesize + 1);
        $container->close();
        if (!is_string($content) || hash('sha256', $content) !== (string) $rows[0]->sha256) {
            return self::REJECTED_ENTRY_HASH_MISMATCH;
        }
        return array('content' => $content, 'sha256' => (string) $rows[0]->sha256);
    }

    /**
     * One package: claim, check, register when complete, store the state (§21.2 pkt 3–7).
     *
     * @return array{sha256: string, state: string, reason: ?string}|string
     */
    /**
     * @param list<array{account: Reconcile\LedgerAccount, mode: string}> $accounts accounts(), read once per request
     */
    private function handle(string $sha, \User $user, bool $again, array $accounts)
    {
        if (!class_exists('ZipArchive')) {
            return self::REFUSED_ZIP_UNAVAILABLE;
        }
        if (getDolGlobalString(self::SETTING_INCOMING) === '') {
            return self::REFUSED_NOT_CONFIGURED;
        }
        // The moment of the claim identifies it: the end of the run writes only while it still holds it.
        $claimed = dol_now();
        $package = $again ? $this->reclaim($sha, $claimed) : $this->claim($sha, $user, $claimed);
        if (!is_int($package)) {
            return $package;
        }

        $examined = $this->examine($sha);
        $result = isset($examined['entries'])
            ? PackageCheck::check($examined['contents'], $accounts)
            : $examined + array('entries' => array());
        $evidence = array();
        if (PackageCheck::registers($result)) {
            $registered = $this->register($result, $examined['contents'], $user);
            $evidence = $registered['evidence'];
            if ($registered['refusal'] !== null) {
                $result = array_merge($result, array('state' => PackageCheck::STATE_INCOMPLETE,
                    'reason' => $registered['refusal'], 'reasonEntry' => $registered['entry']));
            }
        }
        $finished = $this->finish($package, $claimed, $result, $evidence, $user);
        if ($finished !== null) {
            return $finished;
        }
        return array('sha256' => $sha, 'state' => $result['state'], 'reason' => $result['reason']);
    }

    /**
     * Accounts of the EBICS user (setting), each of the current entity, with its mode. An account
     * that is not visible here is left out: its statements are then `account_unknown`.
     *
     * @return list<array{account: Reconcile\LedgerAccount, mode: string}>|string
     */
    private function accounts()
    {
        require_once __DIR__ . '/DolibarrLedger.php';
        $accounts = array();
        $ids = array_unique(array_filter(array_map('intval', explode(',', getDolGlobalString(self::SETTING_ACCOUNTS)))));
        foreach ($ids as $id) {
            $assigned = DolibarrLedger::assigned($this->db, $id);
            if ($assigned === AccountModeStore::UNREADABLE) {
                return $assigned;
            }
            if (is_array($assigned)) {
                $accounts[] = $assigned;
            }
        }
        return $accounts;
    }

    /**
     * The container read in memory: rejected (state, reason, entry) or its entries' contents.
     *
     * @return array{state: string, reason: string, reasonEntry: ?int}|array{entries: true, contents: array<int, string>}
     */
    private function examine(string $sha): array
    {
        $rejected = static function (string $reason, ?int $entry = null): array {
            return array('state' => self::STATE_REJECTED, 'reason' => $reason, 'reasonEntry' => $entry);
        };
        $limits = $this->limits();
        $path = $this->packagePath($sha);
        if (!is_file($path)) {
            return $rejected(self::REJECTED_CONTAINER_MISSING);
        }
        if ((int) filesize($path) > $limits[self::SETTING_MAX_TOTAL_BYTES]) {
            return $rejected(ContainerPolicy::TOTAL_TOO_LARGE);
        }
        $container = $this->openContainer($sha);
        if (is_string($container)) {
            return $rejected($container);
        }
        try {
            $list = array();
            // Checked before statIndex(): ContainerPolicy would say the same, but only after a list of any length was read.
            if ($container->numFiles > $limits[self::SETTING_MAX_ENTRIES]) {
                return $rejected(ContainerPolicy::TOO_MANY_ENTRIES);
            }
            for ($i = 0; $i < $container->numFiles; $i++) {
                $stat = $container->statIndex($i);
                if ($stat === false) {
                    return $rejected(self::REJECTED_UNREADABLE);
                }
                if (!empty($stat['encryption_method'])) {
                    return $rejected(self::REJECTED_ENTRY_ENCRYPTED, $i);
                }
                $list[] = array('name' => $stat['name'], 'size' => $stat['size'], 'compressedSize' => $stat['comp_size']);
            }
            $problems = (new ContainerPolicy(...array_values($limits)))->check($list);
            if ($problems !== array()) {
                return $rejected($problems[0]['code'], $problems[0]['entry'] ?? null);
            }
            // Read only after the list passed, never more than the declared size plus one byte.
            $contents = array();
            foreach ($list as $i => $entry) {
                $content = $container->getFromIndex($i, $entry['size'] + 1);
                if (!is_string($content) || strlen($content) !== $entry['size']) {
                    return $rejected(self::REJECTED_ENTRY_SIZE_MISMATCH, $i);
                }
                $contents[$i] = $content;
            }
            return array('entries' => true, 'contents' => $contents);
        } finally {
            $container->close();
        }
    }

    /**
     * The package from `incoming/`, opened read-only after its content was checked against its name.
     *
     * @return \ZipArchive|string
     */
    private function openContainer(string $sha)
    {
        $path = $this->packagePath($sha);
        if (!is_file($path) || !is_readable($path)) {
            return self::REJECTED_CONTAINER_MISSING;
        }
        if (hash_file('sha256', $path) !== $sha) {
            return self::REJECTED_HASH_MISMATCH;
        }
        $container = new \ZipArchive();
        if ($container->open($path, \ZipArchive::RDONLY | \ZipArchive::CHECKCONS) !== true) {
            return self::REJECTED_UNREADABLE;
        }
        return $container;
    }

    /**
     * Registers every file of a complete package for its reconcile-mode accounts (§21.2 pkt 6),
     * each load in its own transaction; stops at the first refusal.
     *
     * @param array<string, mixed>  $result   PackageCheck::check()
     * @param array<int, string>    $contents
     * @return array{refusal: ?string, entry: ?int, evidence: array<int, int>}
     */
    private function register(array $result, array $contents, \User $user): array
    {
        $registry = new EvidenceRegistry($this->db);
        $evidence = array();
        foreach ($result['entries'] as $index => $entry) {
            foreach ($entry['register'] as $accountId) {
                $loaded = $registry->ingest($accountId, $contents[$index], EvidenceRegistry::CHANNEL_EBICS, $user);
                if ($loaded['refusal'] !== null) {
                    return array('refusal' => $loaded['refusal'], 'entry' => $index, 'evidence' => $evidence);
                }
                $evidence[$index] = (int) $loaded['evidence'];
            }
        }
        return array('refusal' => null, 'entry' => null, 'evidence' => $evidence);
    }

    /** @return int|string the package id when this run owns it now, else a refusal */
    private function claim(string $sha, \User $user, int $claimed)
    {
        $path = $this->packagePath($sha);
        $sql = 'INSERT INTO ' . MAIN_DB_PREFIX . self::PACKAGE_TABLE
            . ' (entity, sha256, filesize, state, date_claim, date_creation, fk_user_creat) VALUES ('
            . $this->entity() . ', ' . $this->quote($sha) . ', ' . (int) @filesize($path) . ", '" . self::STATE_PROCESSING . "', "
            . $this->moment($claimed) . ', ' . $this->now() . ', ' . (int) $user->id . ')';
        if ($this->db->query($sql)) {
            return (int) $this->db->last_insert_id(MAIN_DB_PREFIX . self::PACKAGE_TABLE);
        }
        // A concurrent run inserted the same package first (unique key): that run owns it. Any other
        // failure leaves no row and is an error, not a busy package.
        $error = $this->db->lasterror();
        $rows = $this->select('SELECT rowid FROM ' . MAIN_DB_PREFIX . self::PACKAGE_TABLE
            . ' WHERE entity = ' . $this->entity() . ' AND sha256 = ' . $this->quote($sha));
        if ($rows === null || $rows === array()) {
            dol_syslog(__CLASS__ . ' package claim: ' . $error, LOG_ERR);
            return AccountModeStore::UNREADABLE;
        }
        return self::REFUSED_BUSY;
    }

    /** @return int|string the package id when this run owns it now, else a refusal */
    private function reclaim(string $sha, int $claimed)
    {
        $rows = $this->select('SELECT rowid, state FROM ' . MAIN_DB_PREFIX . self::PACKAGE_TABLE
            . ' WHERE entity = ' . $this->entity() . ' AND sha256 = ' . $this->quote($sha));
        if ($rows === null) {
            return AccountModeStore::UNREADABLE;
        }
        if ($rows === array()) {
            return self::REFUSED_UNKNOWN_PACKAGE;
        }
        $id = (int) $rows[0]->rowid;
        $states = "'" . implode("', '", self::REPROCESSABLE) . "'";
        $resql = $this->db->query('UPDATE ' . MAIN_DB_PREFIX . self::PACKAGE_TABLE . " SET state = '" . self::STATE_PROCESSING . "', date_claim = " . $this->moment($claimed)
            . ' WHERE rowid = ' . $id . ' AND (state IN (' . $states . ") OR (state = '" . self::STATE_PROCESSING . "' AND date_claim < "
            . $this->moment($this->staleBefore()) . '))');
        if (!$resql) {
            $this->logError('reclaim');
            return AccountModeStore::UNREADABLE;
        }
        if ($this->db->affected_rows($resql) !== 1) {
            return (string) $rows[0]->state === self::STATE_PROCESSING ? self::REFUSED_BUSY : self::REFUSED_NOT_REPROCESSABLE;
        }
        return $id;
    }

    /**
     * Stores the outcome in one transaction: the state (only while this run still holds its claim: a run
     * that outlived BANKIMPORT_EBICS_CLAIM_MINUTES may have been replaced, G2D63-1), then the entries.
     *
     * @param array<string, mixed> $result
     * @param array<int, int>      $evidence evidence id by entry index
     * @return string|null null when stored, REFUSED_BUSY when the claim was lost, else UNREADABLE
     */
    private function finish(int $package, int $claimed, array $result, array $evidence, \User $user): ?string
    {
        $this->db->begin();
        $resql = $this->db->query('UPDATE ' . MAIN_DB_PREFIX . self::PACKAGE_TABLE . ' SET state = ' . $this->quote($result['state'])
            . ', reason = ' . ($result['reason'] === null ? 'NULL' : $this->quote($result['reason']))
            . ', reason_entry = ' . ($result['reasonEntry'] === null ? 'NULL' : (int) $result['reasonEntry'])
            . ', date_processed = ' . $this->now() . ', fk_user_processed = ' . (int) $user->id . ', date_claim = NULL'
            . ' WHERE rowid = ' . $package . " AND state = '" . self::STATE_PROCESSING . "' AND date_claim = " . $this->moment($claimed));
        if ($resql && $this->db->affected_rows($resql) !== 1) {
            $this->db->rollback();
            dol_syslog(__CLASS__ . ' package claim lost: ' . $package, LOG_WARNING);
            return self::REFUSED_BUSY;
        }
        $ok = $resql && $this->db->query('DELETE FROM ' . MAIN_DB_PREFIX . self::ENTRY_TABLE . ' WHERE fk_package = ' . $package);
        foreach ($result['entries'] as $index => $entry) {
            $ok = $ok && $this->db->query('INSERT INTO ' . MAIN_DB_PREFIX . self::ENTRY_TABLE
                . ' (fk_package, entry_index, sha256, filesize, statement_count, outcome, manual_import, fk_evidence) VALUES ('
                . $package . ', ' . (int) $index . ', ' . $this->quote($entry['sha256']) . ', ' . (int) $entry['size'] . ', '
                . (int) $entry['statements'] . ', ' . $this->quote($entry['outcome']) . ', ' . ($entry['manualImport'] ? 1 : 0) . ', '
                . (isset($evidence[$index]) ? (int) $evidence[$index] : 'NULL') . ')');
        }
        if (!$ok || !$this->db->commit()) {
            $this->logError('package state');
            $this->db->rollback();
            return AccountModeStore::UNREADABLE;
        }
        return null;
    }

    /** @return list<string>|string SHA-256 of the packages in `incoming/`, or a refusal */
    private function incomingPackages()
    {
        $directory = getDolGlobalString(self::SETTING_INCOMING);
        if ($directory === '') {
            return self::REFUSED_NOT_CONFIGURED;
        }
        $names = @scandir($directory);
        if ($names === false) {
            return self::REFUSED_INCOMING_UNREADABLE;
        }
        $packages = array();
        foreach ($names as $name) {
            $sha = substr($name, 0, -strlen(self::PACKAGE_EXTENSION));
            if ($sha . self::PACKAGE_EXTENSION === $name && self::isSha256($sha) && is_file($directory . '/' . $name)) {
                $packages[] = $sha;
            }
        }
        return $packages;
    }

    private function packagePath(string $sha): string
    {
        return getDolGlobalString(self::SETTING_INCOMING) . '/' . $sha . self::PACKAGE_EXTENSION;
    }

    /** @return array<string, int> ContainerPolicy limits by setting, in its argument order; defaults where unset (D63-i) */
    private function limits(): array
    {
        require_once __DIR__ . '/BankImport.class.php';
        $limits = array();
        foreach (self::LIMIT_SETTINGS as $name => $default) {
            $limits[$name] = self::positiveSetting($name, $default ?? \BankImport::MAX_FILE_SIZE);
        }
        return $limits;
    }

    private static function isSha256(string $value): bool
    {
        return preg_match(ReceiptJournalView::SHA256, $value) === 1;
    }

    /** A moment (dol_now()) as an SQL literal. */
    private function moment(int $moment): string
    {
        return "'" . $this->db->idate($moment) . "'";
    }

    /** Moment before which a `processing` claim is stale (an interrupted run, §21.2 pkt 7). */
    private function staleBefore(): int
    {
        return dol_now() - 60 * self::positiveSetting(self::SETTING_CLAIM_MINUTES, self::DEFAULT_CLAIM_MINUTES);
    }

    /** A whole-number setting; unset, empty, zero or negative means the default. */
    private static function positiveSetting(string $name, int $default): int
    {
        $value = getDolGlobalInt($name);
        return $value > 0 ? $value : $default;
    }
}
