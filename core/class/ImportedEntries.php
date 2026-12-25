<?php

namespace BankImport;

require_once __DIR__ . '/RegisterSql.php';

/**
 * What the import already wrote to one bank account (docs/specs/poprawki-importu.md §3). Reads
 * `llx_bank` only; every write stays in BankImport::writePlan().
 *
 * The account scope is essential: a Revolut FX swap between the user's own accounts (e.g. "Main EUR
 * -> Main CHF") emits the SAME AcctSvcrRef on both legs, and both must be imported, each into its own
 * account. Without the account in the condition the second leg would be taken for the first.
 */
final class ImportedEntries
{
    use RegisterSql;

    /** @var \DoliDB */
    private $db;
    private int $accountId;

    /** @param \DoliDB $db */
    public function __construct($db, int $accountId)
    {
        $this->db = $db;
        $this->accountId = $accountId;
    }

    /**
     * Makes this transaction the only one that imports into the account until it ends. The same row is
     * locked first by every register of the reconcile mode and by a change of the account's mode, so
     * the module's own writes cannot deadlock each other (core pages lock lines without this row). Take it before the first read: the snapshot of the
     * transaction then begins after the previous import has been committed.
     */
    public function lock(): bool
    {
        return $this->lockAccount($this->accountId);
    }

    /** Whether the entry with this import key is in the account; null when the database did not answer. */
    public function has(string $importKey): ?bool
    {
        $rows = $this->select('SELECT rowid FROM ' . MAIN_DB_PREFIX . 'bank WHERE fk_account = ' . $this->accountId
            . ' AND import_key = ' . $this->quote($importKey));
        return $rows === null ? null : $rows !== [];
    }
}
