<?php

namespace BankImport;

use BankImport\Reconcile\CamtParser;
use BankImport\Reconcile\CanonicalDocument;
use BankImport\Reconcile\LedgerAccount;
use BankImport\Reconcile\RunMemory;
use BankImport\Reconcile\StatementChecks;
use BankImport\Reconcile\StatementFingerprint;
use BankImport\Reconcile\StatementRegister;

require_once __DIR__ . '/DurableFile.php';
require_once __DIR__ . '/Reconcile/CamtParser.php';
require_once __DIR__ . '/Reconcile/RunMemory.php';
require_once __DIR__ . '/Reconcile/StatementChecks.php';
require_once __DIR__ . '/Reconcile/StatementFingerprint.php';
require_once __DIR__ . '/Reconcile/StatementRegister.php';
require_once __DIR__ . '/StatementContinuity.php';
require_once __DIR__ . '/StoredStatements.php';
require_once __DIR__ . '/RegisterSql.php';

/**
 * Archive of bank files and register of reconcile-mode statements (docs/specs/tryb-uzgadniaj.md
 * §5, §11, §25.4 2C, §29; W-4, W-5, UZG-60, UZG-63, P12).
 *
 * - Evidence: the file byte for byte in the module's document directory, named by its SHA-256,
 *   plus one row of facts about it per entity. Neither is ever changed; an archived file that does
 *   not hash to its name is reported, never overwritten.
 * - Sources: which statement of which file was loaded for which bank account, in loading order.
 * - Headers: one row per distinct statement (StatementFingerprint) of an account; derived from the
 *   sources and the archive (rebuild()), values from the first source.
 *
 * Loading is idempotent and safe to repeat after an interruption: the file is written (atomically,
 * by rename) before the rows, the rows in one transaction, and a reload completes whatever is
 * missing. Every operation requires an account of the current entity in reconcile mode
 * (DolibarrLedger::open()); callers check user rights (D2A-d), this class does not. Nothing here
 * writes outside the module's tables and archive, and nothing logs a file's content or account
 * number (UZG-63).
 */
final class EvidenceRegistry
{
    use RegisterSql;

    /** Table names without prefix. */
    public const EVIDENCE_TABLE = 'bankimport_evidence';
    public const SOURCE_TABLE = 'bankimport_stmt_source';
    public const HEADER_TABLE = 'bankimport_stmt_header';

    /** How a file arrived (`channel` column). */
    public const CHANNEL_UPLOAD = 'upload';
    public const CHANNEL_EBICS = 'ebics';
    public const CHANNELS = [self::CHANNEL_UPLOAD, self::CHANNEL_EBICS];

    /** Subdirectory of the module's document directory that holds the archived files. */
    public const ARCHIVE_DIR = 'evidence';

    /** Refusals of ingest() (besides DolibarrLedger::open() and StatementRegister codes). */
    public const REFUSED_UNKNOWN_CHANNEL = 'unknown_channel';
    /** The content is not a camt.053 or camt.054 message the parser accepts. */
    public const REFUSED_FILE_UNREADABLE = 'file_unreadable';
    /** No statement or notification of the file belongs to the account (account_match). */
    public const REFUSED_NO_STATEMENT_OF_ACCOUNT = 'no_statement_of_account';
    /** ingest() and rebuild(): the archived file is missing, unreadable or does not hash to its name. */
    public const REFUSED_ARCHIVE_MISMATCH = 'archive_mismatch';
    /**
     * rebuild(): an archived file no longer yields a registered statement for the account (e.g. the
     * account's IBAN in Dolibarr changed since the file was loaded).
     */
    public const REFUSED_SOURCE_UNMATCHED = 'source_unmatched';
    /**
     * ingest() and conflicts(): headers of the account were computed with another
     * StatementFingerprint::RECIPE; rebuild() first, or repeated statements would look new.
     */
    public const REFUSED_REBUILD_NEEDED = 'register_rebuild_needed';
    /**
     * ingest() and rebuild() called inside an open transaction: Dolibarr's nested rollback would
     * not undo their rows, so they refuse instead.
     */
    public const REFUSED_INSIDE_TRANSACTION = 'inside_transaction';
    /** contents(): an id that is not evidence registered for the account. */
    public const REFUSED_UNKNOWN_EVIDENCE = 'unknown_evidence';
    /** contents(): the reconcile run of these files would not fit into PHP's memory limit (RunMemory). */
    public const REFUSED_SCOPE_TOO_LARGE = 'scope_too_large';
    /** The archive directory cannot be determined or written. */
    public const REFUSED_ARCHIVE_UNWRITABLE = 'archive_unwritable';

    /** @var \DoliDB */
    private $db;

    /** @param \DoliDB $db */
    public function __construct($db)
    {
        $this->db = $db;
    }

    /**
     * Directory of the archive in the current entity's document directory of the module.
     */
    public function archiveDirectory(): string
    {
        global $conf;
        $root = $conf->bankimport->dir_output ?? '';
        return $root === '' ? '' : $root . '/' . self::ARCHIVE_DIR;
    }

    /**
     * Archive the file and register its statements for the account.
     *
     * @return array{refusal: ?string, evidence: ?int, statements: list<array{index: int, messageType: string,
     *               statementId: string, classification: string, registered: bool}>}
     *         `statementId` is masked (StatementRegister); `registered` is false for a statement of this
     *         file already registered for the account
     */
    public function ingest(int $accountId, string $content, string $channel, \User $user): array
    {
        if (!in_array($channel, self::CHANNELS, true)) {
            return self::refused(self::REFUSED_UNKNOWN_CHANNEL);
        }
        if (!empty($this->db->transaction_opened)) {
            return self::refused(self::REFUSED_INSIDE_TRANSACTION);
        }
        $document = CamtParser::parse($content)->document;
        if ($document === null) {
            return self::refused(self::REFUSED_FILE_UNREADABLE);
        }
        $account = $this->open($accountId);
        if (is_string($account)) {
            return self::refused($account);
        }
        $directory = $this->archiveDirectory();
        if ($directory === '') {
            return self::refused(self::REFUSED_ARCHIVE_UNWRITABLE);
        }

        $this->db->begin();
        // One load per account at a time: classification depends on the headers already there.
        $known = $this->lockAccount($accountId) ? $this->knownHeaders($accountId) : null;
        if ($known === null) {
            return $this->rollback(AccountModeStore::UNREADABLE);
        }
        if ($this->recipeOutdated($known)) {
            return $this->rollback(self::REFUSED_REBUILD_NEEDED);
        }
        try {
            $plan = StatementRegister::plan($document, $account, array_map(
                static fn(array $header): StatementFingerprint => StatementFingerprint::restore($header['period_key'], $header['fingerprint']),
                array_values($known)
            ));
        } catch (\InvalidArgumentException $e) {
            if ($e->getMessage() !== StatementRegister::REFUSED_FIELD_TOO_LONG) {
                throw $e;
            }
            return $this->rollback(StatementRegister::REFUSED_FIELD_TOO_LONG);
        }
        if ($plan === array()) {
            return $this->rollback(self::REFUSED_NO_STATEMENT_OF_ACCOUNT);
        }

        $sha = hash('sha256', $content);
        $evidence = $this->evidenceId($sha);
        if ($evidence === false) {
            return $this->rollback(AccountModeStore::UNREADABLE);
        }
        $archived = $this->archive($directory, $sha, $content);
        if ($archived !== null) {
            return $this->rollback($archived);
        }
        if ($evidence === null) {
            $evidence = $this->insertEvidence($sha, strlen($content), $document, $channel, $user);
            if ($evidence === null) {
                return $this->rollback(AccountModeStore::UNREADABLE);
            }
        }
        $registered = $this->sourceIndexes($accountId, $evidence);
        if ($registered === null) {
            return $this->rollback(AccountModeStore::UNREADABLE);
        }

        $statements = array();
        foreach ($plan as $item) {
            $new = !in_array($item['index'], $registered, true);
            if ($new && !$this->register($accountId, $evidence, $item, $known, $user)) {
                return $this->rollback(AccountModeStore::UNREADABLE);
            }
            $statements[] = array(
                'index'          => $item['index'],
                'messageType'    => $item['header']['message_type'],
                'statementId'    => $item['header']['statement_id'],
                'classification' => $item['classification'],
                'registered'     => $new,
            );
        }
        if (!$this->db->commit()) {
            $this->logError('commit');
            return self::refused(AccountModeStore::UNREADABLE);
        }
        return array('refusal' => null, 'evidence' => $evidence, 'statements' => $statements);
    }

    /**
     * Rebuild the account's headers from its sources and the archive (2C-4): in loading order, each
     * source's statement is read from its archived file, its fingerprint recomputed with the current
     * recipe (and corrected on the source), and the first source of each fingerprint gives the
     * header. All or nothing.
     *
     * @return string|null null on success, else a refusal
     */
    public function rebuild(int $accountId): ?string
    {
        if (!empty($this->db->transaction_opened)) {
            return self::REFUSED_INSIDE_TRANSACTION;
        }
        $account = $this->open($accountId);
        if (is_string($account)) {
            return $account;
        }
        $this->db->begin();
        if (!$this->lockAccount($accountId)) {
            return $this->rollback(AccountModeStore::UNREADABLE)['refusal'];
        }
        $sources = $this->select(
            'SELECT s.rowid, s.statement_index, s.fingerprint, e.rowid AS evidence, e.sha256 FROM ' . MAIN_DB_PREFIX . self::SOURCE_TABLE . ' AS s'
            . ' JOIN ' . MAIN_DB_PREFIX . self::EVIDENCE_TABLE . ' AS e ON e.rowid = s.fk_evidence'
            . ' WHERE s.fk_account = ' . $accountId . ' ORDER BY s.rowid'
        );
        if ($sources === null
            || !$this->db->query('DELETE FROM ' . MAIN_DB_PREFIX . self::HEADER_TABLE . ' WHERE fk_account = ' . $accountId)) {
            $this->logError('rebuild');
            return $this->rollback(AccountModeStore::UNREADABLE)['refusal'];
        }

        $plans = array();
        $headers = array();
        foreach ($sources as $source) {
            $evidence = (int) $source->evidence;
            if (!isset($plans[$evidence])) {
                $plans[$evidence] = $this->planFromArchive((string) $source->sha256, $account);
                if (is_string($plans[$evidence])) {
                    return $this->rollback($plans[$evidence])['refusal'];
                }
            }
            $header = $plans[$evidence][(int) $source->statement_index] ?? null;
            if ($header === null) {
                return $this->rollback(self::REFUSED_SOURCE_UNMATCHED)['refusal'];
            }
            $fingerprint = $header['fingerprint'];
            if ($fingerprint !== (string) $source->fingerprint && !$this->db->query(
                'UPDATE ' . MAIN_DB_PREFIX . self::SOURCE_TABLE . " SET fingerprint = '" . $this->db->escape($fingerprint) . "'"
                . ' WHERE rowid = ' . (int) $source->rowid
            )) {
                $this->logError('rebuild source');
                return $this->rollback(AccountModeStore::UNREADABLE)['refusal'];
            }
            $written = !isset($headers[$fingerprint])
                ? $this->insertHeader($accountId, $header)
                : (!StatementRegister::prefers($header, $headers[$fingerprint]) || $this->updateHeader($accountId, $header));
            if (!$written) {
                return $this->rollback(AccountModeStore::UNREADABLE)['refusal'];
            }
            if (!isset($headers[$fingerprint]) || StatementRegister::prefers($header, $headers[$fingerprint])) {
                $headers[$fingerprint] = $header;
            }
        }
        if (!$this->db->commit()) {
            $this->logError('commit');
            return AccountModeStore::UNREADABLE;
        }
        return null;
    }

    /**
     * Balance continuity of the account's statements from the register (P12, 2C-5): every
     * camt.053 header with a sequence number and both balances, except those in a content conflict
     * (which version is right is open), and, per currency, the last statement of the import-mode
     * table before the first registered one (W-4: the chain across import → reconcile).
     *
     * @return list<array<string, mixed>>|string StatementChecks continuity records, or a refusal
     */
    public function continuity(int $accountId)
    {
        $account = $this->open($accountId);
        if (is_string($account)) {
            return $account;
        }
        // A copy (CpyDplctInd) may carry a stand-in sequence number (999): only originals are links.
        $headers = $this->select(
            'SELECT statement_id, electronic_seq_nb, currency, opening_balance, closing_balance, period_key, date_from, date_to FROM '
            . MAIN_DB_PREFIX . self::HEADER_TABLE . ' WHERE fk_account = ' . $accountId
            . " AND message_type = '" . $this->db->escape(CanonicalDocument::TYPE_STATEMENT) . "'"
            . ' AND electronic_seq_nb IS NOT NULL AND opening_balance IS NOT NULL AND closing_balance IS NOT NULL'
            . ' AND copy_duplicate IS NULL ORDER BY rowid'
        );
        $conflicting = $this->conflictingPeriods($accountId);
        if ($headers === null || $conflicting === null) {
            return AccountModeStore::UNREADABLE;
        }
        $chain = array();
        $byCurrency = array();
        foreach ($headers as $row) {
            if ($row->period_key !== null && isset($conflicting[(string) $row->period_key])) {
                continue;
            }
            $link = array(
                'seq'      => (string) $row->electronic_seq_nb,
                'currency' => (string) $row->currency,
                'opening'  => (int) $row->opening_balance,
                'closing'  => (int) $row->closing_balance,
                'id'       => (string) $row->statement_id,
                'from'     => $row->date_from === null ? null : (string) $row->date_from,
                'to'       => $row->date_to === null ? null : (string) $row->date_to,
            );
            $chain[] = $link;
            $byCurrency[$link['currency']][] = $link;
        }
        $first = array_map(
            static fn(array $links): int => StatementContinuity::seqOrder(StatementContinuity::order($links)[0]['seq']),
            $byCurrency
        );
        $predecessors = $this->importPredecessors($account, $first);
        if ($predecessors === null) {
            return AccountModeStore::UNREADABLE;
        }
        return StatementChecks::continuityOfChain(array_merge($predecessors, $chain));
    }

    /**
     * Statements in a content conflict (2C-2): headers of the account sharing a period key.
     *
     * @return list<array{currency: string, date_from: ?string, date_to: ?string, headers: list<int>}>|string
     *         groups in order of their first header, or a refusal
     */
    public function conflicts(int $accountId)
    {
        $account = $this->open($accountId);
        if (is_string($account)) {
            return $account;
        }
        $known = $this->knownHeaders($accountId);
        if ($known === null) {
            return AccountModeStore::UNREADABLE;
        }
        if ($this->recipeOutdated($known)) {
            return self::REFUSED_REBUILD_NEEDED;
        }
        $rows = $this->select(
            'SELECT rowid, period_key, currency, date_from, date_to FROM ' . MAIN_DB_PREFIX . self::HEADER_TABLE
            . ' WHERE fk_account = ' . $accountId . ' AND period_key IS NOT NULL ORDER BY rowid'
        );
        if ($rows === null) {
            return AccountModeStore::UNREADABLE;
        }
        $groups = array();
        foreach ($rows as $row) {
            $key = (string) $row->period_key;
            if (!isset($groups[$key])) {
                $groups[$key] = array('currency' => (string) $row->currency, 'date_from' => $row->date_from, 'date_to' => $row->date_to, 'headers' => array());
            }
            $groups[$key]['headers'][] = (int) $row->rowid;
        }
        return array_values(array_filter($groups, static fn(array $group): bool => count($group['headers']) > 1));
    }

    /**
     * Files loaded for the account, newest first, with their registered statements (the scope choice
     * of the result screen, §31): statement ids masked as in the headers, period, sequence number.
     *
     * @return list<array{evidence: int, date: string, messageType: string, channel: string,
     *               statements: list<array{statementId: ?string, dateFrom: ?string, dateTo: ?string, seq: ?string,
     *               fingerprint: string}>}>|string
     *         or a refusal
     */
    public function loaded(int $accountId)
    {
        $account = $this->open($accountId);
        if (is_string($account)) {
            return $account;
        }
        $rows = $this->select(
            'SELECT e.rowid, e.date_creation, e.message_type, e.channel, s.fingerprint, h.statement_id, h.date_from, h.date_to, h.electronic_seq_nb FROM '
            . MAIN_DB_PREFIX . self::EVIDENCE_TABLE . ' AS e JOIN ' . MAIN_DB_PREFIX . self::SOURCE_TABLE . ' AS s ON s.fk_evidence = e.rowid'
            . ' LEFT JOIN ' . MAIN_DB_PREFIX . self::HEADER_TABLE . ' AS h ON h.fk_account = s.fk_account AND h.fingerprint = s.fingerprint'
            . ' WHERE s.fk_account = ' . $accountId . ' ORDER BY e.rowid DESC, s.statement_index'
        );
        if ($rows === null) {
            return AccountModeStore::UNREADABLE;
        }
        $files = array();
        foreach ($rows as $row) {
            $id = (int) $row->rowid;
            if (!isset($files[$id])) {
                $files[$id] = array('evidence' => $id, 'date' => (string) $row->date_creation, 'messageType' => (string) $row->message_type,
                    'channel' => (string) $row->channel, 'statements' => array());
            }
            $files[$id]['statements'][] = array(
                'statementId' => $row->statement_id === null ? null : (string) $row->statement_id,
                'dateFrom'    => $row->date_from === null ? null : substr((string) $row->date_from, 0, 10),
                'dateTo'      => $row->date_to === null ? null : substr((string) $row->date_to, 0, 10),
                'seq'         => $row->electronic_seq_nb === null ? null : (string) $row->electronic_seq_nb,
                'fingerprint' => (string) $row->fingerprint,
            );
        }
        return array_values($files);
    }

    /**
     * Scope of a reconcile run (D2E-c, DH2-e): the given evidence ids, or, when none are given, every
     * file loaded for the account (an empty list when nothing is loaded). For the
     * read facade; the screen has its own default, the last months (FilePeriods, §39.5).
     *
     * @param list<int>|null $evidenceIds
     * @return list<int>|string evidence ids, or a loaded() refusal
     */
    public function scope(int $accountId, ?array $evidenceIds)
    {
        if ($evidenceIds !== null && $evidenceIds !== array()) {
            return $evidenceIds;
        }
        $loaded = $this->loaded($accountId);
        return is_string($loaded) ? $loaded : array_column($loaded, 'evidence');
    }

    /**
     * Archived files of the account for a reconcile run with decisions (docs/specs/tryb-uzgadniaj.md
     * §30.2): every id must be evidence registered for the account, and every file must still hash to
     * its name. Files whose run would not fit into the memory limit are refused as soon as that is known.
     *
     * @param list<int> $evidenceIds
     * @return array<int, string>|string contents by evidence id in the order given, or a refusal
     */
    public function contents(int $accountId, array $evidenceIds)
    {
        $account = $this->open($accountId);
        if (is_string($account)) {
            return $account;
        }
        $ids = array_values(array_unique(array_map('intval', $evidenceIds)));
        if ($ids === array()) {
            return self::REFUSED_UNKNOWN_EVIDENCE;
        }
        $rows = $this->select(
            'SELECT DISTINCT e.rowid, e.sha256 FROM ' . MAIN_DB_PREFIX . self::EVIDENCE_TABLE . ' AS e'
            . ' JOIN ' . MAIN_DB_PREFIX . self::SOURCE_TABLE . ' AS s ON s.fk_evidence = e.rowid'
            . ' WHERE s.fk_account = ' . $accountId . ' AND e.rowid IN (' . implode(', ', $ids) . ')'
        );
        if ($rows === null) {
            return AccountModeStore::UNREADABLE;
        }
        $shas = array();
        foreach ($rows as $row) {
            $shas[(int) $row->rowid] = (string) $row->sha256;
        }
        $limit = RunMemory::limitBytes((string) ini_get('memory_limit'));
        $needed = 0;
        $contents = array();
        foreach ($ids as $id) {
            if (!isset($shas[$id])) {
                return self::REFUSED_UNKNOWN_EVIDENCE;
            }
            $content = $this->archived($shas[$id]);
            if (!is_string($content)) {
                return self::REFUSED_ARCHIVE_MISMATCH;
            }
            $contents[$id] = $content;
            $needed += RunMemory::needed($content);
            if ($limit !== null && memory_get_usage() + $needed > $limit) {
                return self::REFUSED_SCOPE_TOO_LARGE;
            }
        }
        return $contents;
    }

    /**
     * @return LedgerAccount|string the account, or a DolibarrLedger::open() refusal
     */
    private function open(int $accountId)
    {
        // Loaded here, not at the top: DolibarrLedger needs Dolibarr's Account class, and the
        // register's constants are read where Dolibarr is not loaded (unit tests). Every public
        // operation starts here, so DolibarrLedger is available to the methods after it.
        require_once __DIR__ . '/DolibarrLedger.php';
        $ledger = DolibarrLedger::open($this->db, $accountId);
        return is_string($ledger) ? $ledger : $ledger->account();
    }

    /**
     * Headers of the account, keyed by fingerprint, with what loading needs: the period key (for
     * classification), the copy indicator (StatementRegister::prefers()) and the recipe.
     *
     * @return array<string, array{fingerprint: string, period_key: ?string, copy_duplicate: ?string, fingerprint_recipe: string}>|null
     */
    private function knownHeaders(int $accountId): ?array
    {
        $rows = $this->select('SELECT fingerprint, period_key, copy_duplicate, fingerprint_recipe FROM ' . MAIN_DB_PREFIX . self::HEADER_TABLE
            . ' WHERE fk_account = ' . $accountId . ' ORDER BY rowid');
        if ($rows === null) {
            return null;
        }
        $headers = array();
        foreach ($rows as $row) {
            $headers[(string) $row->fingerprint] = array(
                'fingerprint'        => (string) $row->fingerprint,
                'period_key'         => $row->period_key === null ? null : (string) $row->period_key,
                'copy_duplicate'     => $row->copy_duplicate === null ? null : (string) $row->copy_duplicate,
                'fingerprint_recipe' => (string) $row->fingerprint_recipe,
            );
        }
        return $headers;
    }

    /** @param array<string, array{fingerprint_recipe: string}> $headers */
    private function recipeOutdated(array $headers): bool
    {
        foreach ($headers as $header) {
            if ($header['fingerprint_recipe'] !== StatementFingerprint::RECIPE) {
                return true;
            }
        }
        return false;
    }

    /**
     * Writes a statement of the file not yet registered for the account: its source, and its header
     * when the fingerprint is new, or new values when this source is an original replacing a copy.
     *
     * @param array{index: int, classification: string, header: array<string, mixed>} $item
     * @param array<string, array<string, mixed>> $known headers by fingerprint, kept up to date
     */
    private function register(int $accountId, int $evidence, array $item, array &$known, \User $user): bool
    {
        $header = $item['header'];
        $fingerprint = $header['fingerprint'];
        if (!$this->insertSource($accountId, $evidence, $item['index'], $fingerprint, $user)) {
            return false;
        }
        if (!isset($known[$fingerprint])) {
            $written = $this->insertHeader($accountId, $header);
        } elseif (StatementRegister::prefers($header, $known[$fingerprint])) {
            $written = $this->updateHeader($accountId, $header);
        } else {
            return true;
        }
        $known[$fingerprint] = $header;
        return $written;
    }

    /** @return int|null|false the evidence id, null when there is none, false on error */
    private function evidenceId(string $sha)
    {
        $rows = $this->select(
            'SELECT rowid FROM ' . MAIN_DB_PREFIX . self::EVIDENCE_TABLE
            . ' WHERE entity = ' . $this->entity() . " AND sha256 = '" . $this->db->escape($sha) . "'"
        );
        if ($rows === null) {
            return false;
        }
        return $rows === array() ? null : (int) $rows[0]->rowid;
    }

    /**
     * Puts the content into the archive unless it is there already. The archive is append-only: an
     * existing file must hash to its name, otherwise it is reported and left as it is.
     *
     * @return string|null null when the archive holds exactly $content, else a refusal
     */
    private function archive(string $directory, string $sha, string $content): ?string
    {
        $path = $directory . '/' . $sha;
        if (is_file($path)) {
            if (hash_file('sha256', $path) !== $sha) {
                return $this->archiveProblem('existing file does not match ' . $sha);
            }
            return DurableFile::syncExisting($path) ? null : $this->archiveProblem('cannot sync ' . $sha, self::REFUSED_ARCHIVE_UNWRITABLE);
        }
        if (!is_dir($directory) && dol_mkdir($directory, DOL_DATA_ROOT) < 0) {
            return $this->archiveProblem('cannot create directory', self::REFUSED_ARCHIVE_UNWRITABLE);
        }
        // A reader never sees half a file, and the row that names it is written only after the file is on the disk.
        if (!DurableFile::write($path, $content)) {
            return $this->archiveProblem('cannot write ' . $sha, self::REFUSED_ARCHIVE_UNWRITABLE);
        }
        dolChmod($path);
        return null;
    }

    /**
     * The register's plan of an archived file for the account, keyed by statement index.
     *
     * @return array<int, array<string, mixed>>|string header values by index, or a refusal
     */
    private function planFromArchive(string $sha, LedgerAccount $account)
    {
        $content = $this->archived($sha);
        if ($content === null) {
            return self::REFUSED_ARCHIVE_MISMATCH;
        }
        $document = CamtParser::parse($content)->document;
        if ($document === null) {
            return $this->archiveProblem('archived file unreadable: ' . $sha);
        }
        $headers = array();
        try {
            foreach (StatementRegister::plan($document, $account, array()) as $item) {
                $headers[$item['index']] = $item['header'];
            }
        } catch (\InvalidArgumentException $e) {
            // An intact file the current plan refuses (e.g. stricter limits): not an archive fault.
            dol_syslog(__CLASS__ . ' archived file refused by the plan: ' . $sha, LOG_ERR);
            return $e->getMessage();
        }
        return $headers;
    }

    /** The archived file, or null (logged) when it is missing or does not hash to its name. */
    private function archived(string $sha): ?string
    {
        $path = $this->archiveDirectory() . '/' . $sha;
        $content = is_file($path) ? file_get_contents($path) : false;
        if ($content === false || hash('sha256', $content) !== $sha) {
            $this->archiveProblem('archived file missing or changed: ' . $sha);
            return null;
        }
        return $content;
    }

    /**
     * Per currency of the chain, the import-mode statement (StoredStatements) with the highest
     * sequence number below the first registered one: the link across import → reconcile. Its id
     * was stored by import mode as the bank wrote it, so the account number is masked here too.
     * The import table has no dates, so this one link is still chosen by number.
     *
     * @param array<string, int> $first sequence number of the first registered statement per currency
     * @return list<array{seq: string, currency: string, opening: int, closing: int, id: string,
     *                    from: string, to: string}>|null
     */
    private function importPredecessors(LedgerAccount $account, array $first): ?array
    {
        if ($first === array()) {
            return array();
        }
        $rows = StoredStatements::read($this->db, $account->accountId);
        if ($rows === null) {
            return null;
        }
        $best = array();
        foreach ($rows as $row) {
            $currency = $row['currency'];
            $seq = StatementContinuity::seqOrder($row['seq']);
            if (isset($first[$currency]) && $seq < $first[$currency]
                && (!isset($best[$currency]) || $seq > StatementContinuity::seqOrder($best[$currency]['seq']))) {
                $best[$currency] = $row;
            }
        }
        $links = array();
        foreach ($best as $currency => $row) {
            try {
                $links[] = array(
                    'seq'      => $row['seq'],
                    'currency' => $currency,
                    'opening'  => DolibarrLedger::amountToMinor($row['opbd'], $currency),
                    'closing'  => DolibarrLedger::amountToMinor($row['clbd'], $currency),
                    'id'       => StatementRegister::mask($row['id'], $account->iban, $account->accountNumber),
                    // Before every registered statement (StatementContinuity::order()).
                    'from'     => '',
                    'to'       => '',
                );
            } catch (\InvalidArgumentException $e) {
                $this->logError('import statement ' . $row['seq'] . ' ' . $e->getMessage());
                return null;
            }
        }
        return $links;
    }

    /** @return array<string, true>|null period keys shared by more than one header of the account */
    private function conflictingPeriods(int $accountId): ?array
    {
        $rows = $this->select(
            'SELECT period_key FROM ' . MAIN_DB_PREFIX . self::HEADER_TABLE . ' WHERE fk_account = ' . $accountId
            . ' AND period_key IS NOT NULL GROUP BY period_key HAVING COUNT(*) > 1'
        );
        if ($rows === null) {
            return null;
        }
        $keys = array();
        foreach ($rows as $row) {
            $keys[(string) $row->period_key] = true;
        }
        return $keys;
    }

    /** @return list<int>|null statement indexes of the evidence already registered for the account */
    private function sourceIndexes(int $accountId, int $evidence): ?array
    {
        $rows = $this->select('SELECT statement_index FROM ' . MAIN_DB_PREFIX . self::SOURCE_TABLE
            . ' WHERE fk_account = ' . $accountId . ' AND fk_evidence = ' . $evidence);
        return $rows === null ? null : array_map(static fn($row): int => (int) $row->statement_index, $rows);
    }

    private function insertEvidence(string $sha, int $size, CanonicalDocument $document, string $channel, \User $user): ?int
    {
        $sql = 'INSERT INTO ' . MAIN_DB_PREFIX . self::EVIDENCE_TABLE
            . ' (entity, sha256, filesize, message_type, message_version, channel, fk_user_creat, date_creation) VALUES ('
            . $this->entity() . ", '" . $this->db->escape($sha) . "', " . $size . ', '
            . $this->quote($document->messageType) . ', ' . $this->quote($document->version) . ', ' . $this->quote($channel) . ', '
            . (int) $user->id . ', ' . $this->now() . ')';
        // Two accounts loading the same new file at the same moment: the second insert fails on the
        // unique key and that load is refused as unreadable; loading it again succeeds.
        if (!$this->db->query($sql)) {
            $this->logError('evidence');
            return null;
        }
        return (int) $this->db->last_insert_id(MAIN_DB_PREFIX . self::EVIDENCE_TABLE);
    }

    private function insertSource(int $accountId, int $evidence, int $index, string $fingerprint, \User $user): bool
    {
        $sql = 'INSERT INTO ' . MAIN_DB_PREFIX . self::SOURCE_TABLE
            . ' (entity, fk_account, fk_evidence, statement_index, fingerprint, fk_user_creat, date_creation) VALUES ('
            . $this->entity() . ', ' . $accountId . ', ' . $evidence . ', ' . $index . ', ' . $this->quote($fingerprint) . ', '
            . (int) $user->id . ', ' . $this->now() . ')';
        if (!$this->db->query($sql)) {
            $this->logError('source');
            return false;
        }
        return true;
    }

    /** @param array<string, mixed> $header StatementRegister plan header, keyed by column */
    private function insertHeader(int $accountId, array $header): bool
    {
        $values = array_map(fn(string $column): string => $this->value($header[$column]), StatementRegister::HEADER_COLUMNS);
        $sql = 'INSERT INTO ' . MAIN_DB_PREFIX . self::HEADER_TABLE
            . ' (entity, fk_account, ' . implode(', ', StatementRegister::HEADER_COLUMNS) . ') VALUES ('
            . $this->entity() . ', ' . $accountId . ', ' . implode(', ', $values) . ')';
        if (!$this->db->query($sql)) {
            $this->logError('header');
            return false;
        }
        return true;
    }

    /** @param array<string, mixed> $header new values of the account's header with the same fingerprint */
    private function updateHeader(int $accountId, array $header): bool
    {
        $assignments = array();
        foreach (StatementRegister::HEADER_COLUMNS as $column) {
            $assignments[] = $column . ' = ' . $this->value($header[$column]);
        }
        $sql = 'UPDATE ' . MAIN_DB_PREFIX . self::HEADER_TABLE . ' SET ' . implode(', ', $assignments)
            . ' WHERE fk_account = ' . $accountId . ' AND fingerprint = ' . $this->quote((string) $header['fingerprint']);
        if (!$this->db->query($sql)) {
            $this->logError('header update');
            return false;
        }
        return true;
    }

    /** @param mixed $value a header value: null, int or text */
    private function value($value): string
    {
        return $value === null ? 'NULL' : (is_int($value) ? (string) $value : $this->quote((string) $value));
    }

    /** @return array{refusal: string, evidence: null, statements: array{}} */
    private function rollback(string $refusal): array
    {
        $this->db->rollback();
        return self::refused($refusal);
    }

    /** @return array{refusal: string, evidence: null, statements: array{}} */
    private static function refused(string $refusal): array
    {
        return array('refusal' => $refusal, 'evidence' => null, 'statements' => array());
    }

    private function archiveProblem(string $reason, string $refusal = self::REFUSED_ARCHIVE_MISMATCH): string
    {
        dol_syslog(__CLASS__ . ' archive: ' . $reason, LOG_ERR);
        return $refusal;
    }
}
