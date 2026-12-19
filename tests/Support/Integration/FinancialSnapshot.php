<?php

namespace BankImport\Tests\Support\Integration;

/**
 * Snapshot of Dolibarr's financial tables, compared before and after a run (R2-B1,
 * docs/specs/tryb-uzgadniaj.md §15; D4 in melody-meads-ops).
 *
 * For each table: row count, sum of its amount column(s), highest rowid and the MariaDB table
 * checksum. The checksum covers every column of every row, so an UPDATE that leaves counts and
 * sums untouched (e.g. BankImport::updateImportKey(), a changed note or reconciliation flag) still
 * shows up. Bank lines are additionally split as in R2-B1 (all, rappro = 1, with num_releve) and
 * the balance of every account is recorded.
 *
 * Only tables of Dolibarr itself are listed: the module's own llx_bankimport_* tables and its
 * document directory are the one place where reconcile mode may write (§3).
 */
final class FinancialSnapshot
{
    /** Table (without prefix) => amount columns summed for a readable diff. */
    public const TABLES = [
        'bank'                           => ['amount'],
        'bank_url'                       => [],
        'paiement'                       => ['amount'],
        'paiement_facture'               => ['amount'],
        'paiementfourn'                  => ['amount'],
        'paiementfourn_facturefourn'     => ['amount'],
        'payment_various'                => ['amount'],
        'accounting_bookkeeping'         => ['debit', 'credit'],
        'category_bankline'              => [],
    ];

    /**
     * Rows that Dolibarr's own "Reconcile" changes (rappro, num_releve of the ticked lines): the bank
     * table's checksum and the two flag subsets (2F-5, R2-B4 (e)).
     */
    public const RECONCILE_FLAG_ROWS = ['bank', 'bank[rappro=1]', 'bank[num_releve]'];

    /** Link tables keyed by their foreign keys only. */
    private const TABLES_WITHOUT_ROWID = ['category_bankline'];

    /** Bank-line subsets that R2-B1 lists separately. */
    private const BANK_SUBSETS = [
        'bank[rappro=1]'     => 'rappro = 1',
        'bank[num_releve]'   => "num_releve IS NOT NULL AND num_releve <> ''",
    ];

    private function __construct(private array $data)
    {
    }

    /** A snapshot saved earlier with toArray() (e.g. before an upgrade, in another process). */
    public static function fromArray(array $data): self
    {
        return new self($data);
    }

    /** @param \DoliDB $db */
    public static function capture($db): self
    {
        $data = [];
        foreach (self::TABLES as $table => $amountColumns) {
            $data[$table] = self::describeTable($db, $table, $amountColumns, '');
        }
        foreach (self::BANK_SUBSETS as $label => $where) {
            $data[$label] = self::describeTable($db, 'bank', ['amount'], $where);
        }
        $data['balances'] = self::balances($db);
        return new self($data);
    }

    /**
     * Row count and checksum of each listed table that exists (a missing table is left out), for
     * tables outside the snapshot, e.g. the module's own ones across an upgrade (2A-7).
     *
     * @param \DoliDB $db
     * @param list<string> $tables without prefix
     * @return array<string, array{n: string, checksum: ?string}>
     */
    public static function tableChecksums($db, array $tables): array
    {
        $state = [];
        foreach ($tables as $table) {
            $name = MAIN_DB_PREFIX . $table;
            if ($db->num_rows(self::query($db, "SHOW TABLES LIKE '" . $db->escape($name) . "'")) === 0) {
                continue;
            }
            $count = self::fetchRow($db, 'SELECT COUNT(*) AS n FROM ' . $name);
            $checksum = self::fetchRow($db, 'CHECKSUM TABLE ' . $name);
            $state[$table] = ['n' => $count['n'], 'checksum' => $checksum['Checksum'] ?? null];
        }
        return $state;
    }

    public function toArray(): array
    {
        return $this->data;
    }

    /**
     * Human-readable differences (empty when nothing changed). Used as the assertion message, so
     * a failing test names the table and the value that moved.
     *
     * @return list<string>
     */
    public function diff(self $after): array
    {
        $changes = [];
        $keys = array_unique(array_merge(array_keys($this->data), array_keys($after->data)));
        foreach ($keys as $key) {
            $before = $this->data[$key] ?? null;
            $now = $after->data[$key] ?? null;
            if ($before !== $now) {
                $changes[] = $key . ': ' . json_encode($before) . ' -> ' . json_encode($now);
            }
        }
        return $changes;
    }

    /**
     * Keys (table or subset) whose values differ in $after.
     *
     * @return list<string>
     */
    public function changedKeys(self $after): array
    {
        $keys = array_unique(array_merge(array_keys($this->data), array_keys($after->data)));
        return array_values(array_filter($keys, fn(string $key): bool => ($this->data[$key] ?? null) !== ($after->data[$key] ?? null)));
    }

    /**
     * What differs in $after beyond the reconcile flags of existing lines: any other table or subset,
     * the bank table's count, sum or largest rowid (a line added or removed), any balance. Empty when
     * only Dolibarr's own "Reconcile" ran (R2-B4 (e)).
     *
     * @return list<string>
     */
    public function changesBeyondReconcileFlags(self $after): array
    {
        $changes = array_values(array_diff($this->changedKeys($after), self::RECONCILE_FLAG_ROWS));
        $withoutChecksum = static fn(self $s): array => array_diff_key($s->data['bank'], ['checksum' => true]);
        if ($withoutChecksum($this) !== $withoutChecksum($after)) {
            $changes[] = 'bank: ' . json_encode($withoutChecksum($this)) . ' -> ' . json_encode($withoutChecksum($after));
        }
        return $changes;
    }

    /** @param \DoliDB $db */
    private static function describeTable($db, string $table, array $amountColumns, string $where): array
    {
        $name = MAIN_DB_PREFIX . $table;
        $exists = $db->query("SHOW TABLES LIKE '" . $db->escape($name) . "'");
        if (!$exists || $db->num_rows($exists) === 0) {
            // A missing table would compare equal before and after and hide every change to it.
            throw new \RuntimeException('Snapshot table missing: ' . $name);
        }

        $select = 'COUNT(*) AS n';
        if (!in_array($table, self::TABLES_WITHOUT_ROWID, true)) {
            $select .= ', MAX(rowid) AS max_rowid';
        }
        foreach ($amountColumns as $column) {
            $select .= ', SUM(' . $column . ') AS sum_' . $column;
        }
        $sql = 'SELECT ' . $select . ' FROM ' . $name . ($where !== '' ? ' WHERE ' . $where : '');
        $row = self::fetchRow($db, $sql);

        if ($where === '') {
            $checksum = self::fetchRow($db, 'CHECKSUM TABLE ' . $name);
            $row['checksum'] = $checksum['Checksum'] ?? null;
        }
        return $row;
    }

    /** @param \DoliDB $db */
    private static function balances($db): array
    {
        $balances = [];
        $resql = self::query($db, 'SELECT a.rowid, COALESCE(SUM(b.amount), 0) AS balance'
            . ' FROM ' . MAIN_DB_PREFIX . 'bank_account AS a'
            . ' LEFT JOIN ' . MAIN_DB_PREFIX . 'bank AS b ON b.fk_account = a.rowid'
            . ' GROUP BY a.rowid ORDER BY a.rowid');
        while ($obj = $db->fetch_array($resql)) {
            $balances[(string) $obj['rowid']] = (string) $obj['balance'];
        }
        return $balances;
    }

    /** @param \DoliDB $db */
    private static function fetchRow($db, string $sql): array
    {
        $row = $db->fetch_array(self::query($db, $sql));
        $values = [];
        foreach ((array) $row as $column => $value) {
            if (!is_int($column)) {
                $values[$column] = $value === null ? null : (string) $value;
            }
        }
        return $values;
    }

    /** @param \DoliDB $db */
    private static function query($db, string $sql)
    {
        $resql = $db->query($sql);
        if (!$resql) {
            throw new \RuntimeException('Snapshot query failed: ' . $db->lasterror());
        }
        return $resql;
    }
}
