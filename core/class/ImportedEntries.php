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
 *
 * `import_key` and `num_chq` have no index, so asking for them would read the lines of the account for
 * every entry of a file. The keys are therefore read once and kept, and every question first reads the
 * lines added since. Every import writes under lock(), so under lock() that is all another import has
 * written: its lines are committed, and later ones get a higher rowid. That holds only for an object whose
 * every read is made under lock(). The lines a key leads to are read again each time, by rowid, so a new
 * amount or day and a deletion count at once; a number typed into a line already read, or a line moved
 * here from another account, does not (poprawki-importu.md §8, PI-y).
 */
final class ImportedEntries
{
    use RegisterSql;

    /** Lines read at once; a large account must not be held in memory with all its rows. */
    private const LINES_PER_READ = 10000;

    /** @var \DoliDB */
    private $db;
    private int $accountId;
    /** Highest rowid of the account read so far. */
    private int $lastId = 0;
    /** @var array<string, string> rowids of the lines, comma separated, by import key */
    private array $idsByKey = array();
    /** @var array<string, string> the same by number (cheque/transfer number) in the form of BankLineText::reference() */
    private array $idsByNumber = array();
    /** @var array<int, int> rowid of the fee line by that of the line before it, for entries with the placeholder "0" as reference */
    private array $nextFees = array();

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
     * Lines of the account that the plan may be about: with one of its import keys, for an entry with
     * a bank reference with that reference as their number, for one with the placeholder "0" without an
     * import key on its day (EntryRecognition decides).
     *
     * @param array $plan plan as described in EntryRecognition
     * @return list<array{id: int, amount: float, date: string, import_key: string, num_chq: string, owner: string,
     *         next_fee?: array{id: int, amount: float}}>|null
     *         oldest first, those without a key last; null when the database did not answer
     */
    public function linesOf(array $plan): ?array
    {
        if (!$this->readNewLines()) {
            return null;
        }
        $ids = array_intersect_key($this->idsByKey, array_flip(EntryRecognition::keysOf($plan)));
        $number = BankLineText::reference($plan['bank_ref']);
        if (isset($this->idsByNumber[$number])) {
            $ids[] = $this->idsByNumber[$number];
        }
        $lines = $ids === array() ? array() : $this->readLines($ids);
        $withoutKey = isset($plan['split_keys']) ? $this->readLinesWithoutKey($plan['days']) : array();
        if ($lines === null || $withoutKey === null) {
            return null;
        }
        $fees = array();
        foreach (array_keys($lines) as $id) {
            if (isset($this->nextFees[$id])) {
                $fees[$id] = $this->nextFees[$id];
            }
        }
        $feeLines = $fees === array() ? array() : $this->readLines($fees);
        if ($feeLines === null) {
            return null;
        }
        foreach ($fees as $id => $fee) {
            // Read again like every line: a fee line deleted or changed since is none, or another amount.
            if (isset($feeLines[$fee])) {
                $lines[$id]['next_fee'] = array('id' => $fee, 'amount' => $feeLines[$fee]['amount']);
            }
        }
        return array_merge(array_values($lines), array_values($withoutKey));
    }

    /**
     * @param array<int|string> $ids rowids, also several in one text, comma separated
     * @return array<int, array<string, mixed>>|null see readLinesWhere()
     */
    private function readLines(array $ids): ?array
    {
        return $this->readLinesWhere('rowid IN (' . implode(',', array_unique(explode(',', implode(',', $ids)))) . ')');
    }

    /**
     * Read each time, as anyone may add such a line without lock().
     *
     * @param list<string> $days
     * @return array<int, array<string, mixed>>|null see readLinesWhere()
     */
    private function readLinesWithoutKey(array $days): ?array
    {
        return $this->readLinesWhere("dateo IN ('" . implode("', '", array_map(array($this->db, 'escape'), $days)) . "') AND (import_key IS NULL OR import_key = '')");
    }

    /** @return array<int, array<string, mixed>>|null lines by rowid, oldest first; null when the database did not answer */
    private function readLinesWhere(string $condition): ?array
    {
        $rows = $this->select('SELECT rowid, amount, dateo, import_key, num_chq, emetteur FROM ' . MAIN_DB_PREFIX . 'bank'
            . ' WHERE fk_account = ' . $this->accountId . ' AND ' . $condition
            . ' ORDER BY rowid');
        if ($rows === null) {
            return null;
        }
        $lines = array();
        foreach ($rows as $row) {
            $lines[(int) $row->rowid] = array(
                'id' => (int) $row->rowid,
                'amount' => (float) $row->amount,
                'date' => (string) $row->dateo,
                'import_key' => (string) $row->import_key,
                'num_chq' => (string) $row->num_chq,
                'owner' => (string) $row->emetteur,
            );
        }
        return $lines;
    }

    /** Adds the lines written since the last call to the keys. @return bool false when the database did not answer */
    private function readNewLines(): bool
    {
        $feeKey = EntryRecognition::placeholderFeeKey();
        do {
            $rows = $this->select('SELECT rowid, import_key, num_chq FROM ' . MAIN_DB_PREFIX . 'bank'
                . ' WHERE fk_account = ' . $this->accountId . ' AND rowid > ' . $this->lastId
                . ' ORDER BY rowid' . $this->db->plimit(self::LINES_PER_READ));
            if ($rows === null) {
                return false;
            }
            foreach ($rows as $row) {
                // The import writes a fee line right after its main line (since the lock of the account, nothing comes between).
                if ($row->import_key === $feeKey) {
                    $this->nextFees[$this->lastId] = (int) $row->rowid;
                }
                $this->lastId = (int) $row->rowid;
                self::remember($this->idsByKey, (string) $row->import_key, $this->lastId);
                self::remember($this->idsByNumber, BankLineText::reference((string) $row->num_chq), $this->lastId);
            }
            $read = count($rows);
            unset($rows); // not two portions in memory at once
        } while ($read === self::LINES_PER_READ);
        return true;
    }

    /** @param array<string, string> $ids */
    private static function remember(array &$ids, string $key, int $id): void
    {
        if ($key === '') {
            return;
        }
        if (isset($ids[$key])) {
            $ids[$key] .= ',' . $id;
        } else {
            $ids[$key] = (string) $id;
        }
    }
}
