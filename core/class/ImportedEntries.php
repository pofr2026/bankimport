<?php

namespace BankImport;

require_once __DIR__ . '/BankLineText.php';
require_once __DIR__ . '/EntryRecognition.php';
require_once __DIR__ . '/RegisterSql.php';

/**
 * What the import already wrote to one bank account (docs/specs/poprawki-importu.md §3, §4). Reads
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

    /**
     * Lines of the account that the plan may be about: with one of its import keys or, for an entry with
     * a bank reference, with that reference as their number (EntryRecognition decides).
     *
     * @param array $plan plan as described in EntryRecognition
     * @return list<array{id: int, amount: float, date: string, import_key: string, num_chq: string}>|null
     *         oldest first; null when the database did not answer
     */
    public function linesOf(array $plan): ?array
    {
        $list = fn(array $values): string => implode(', ', array_map(fn(string $value): string => $this->quote($value), $values));
        // As stored by the import, or as in the file: by an earlier version or by hand.
        $references = array_filter(array($plan['bank_ref'], BankLineText::reference($plan['bank_ref'])), static fn(string $value): bool => $value !== '');
        $rows = $this->select('SELECT rowid, amount, dateo, import_key, num_chq FROM ' . MAIN_DB_PREFIX . 'bank'
            . ' WHERE fk_account = ' . $this->accountId . ' AND (import_key IN (' . $list(EntryRecognition::keysOf($plan)) . ')'
            . ($references === array() ? '' : ' OR num_chq IN (' . $list($references) . ')') . ')'
            . ' ORDER BY rowid');
        return $rows === null ? null : array_map(static fn(object $row): array => array(
            'id' => (int) $row->rowid,
            'amount' => (float) $row->amount,
            'date' => (string) $row->dateo,
            'import_key' => (string) $row->import_key,
            'num_chq' => (string) $row->num_chq,
        ), $rows);
    }
}
