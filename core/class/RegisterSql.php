<?php

namespace BankImport;

/**
 * SQL helpers shared by the module's own readers and registers (docs/specs/tryb-uzgadniaj.md §29,
 * §30; the EBICS inbox; the import, docs/specs/poprawki-importu.md §3). The using class holds Dolibarr's database handler in
 * `$this->db`. Errors are logged with the database message only: never a file's content or an
 * account number (UZG-63).
 */
trait RegisterSql
{
    /** @return list<object>|null rows, or null on a database error (logged) */
    private function select(string $sql): ?array
    {
        $resql = $this->db->query($sql);
        if (!$resql) {
            $this->logError('read');
            return null;
        }
        $rows = array();
        while ($obj = $this->db->fetch_object($resql)) {
            $rows[] = $obj;
        }
        return $rows;
    }

    /**
     * Locks the account row until the end of the open transaction: one write per account at a time,
     * and every later read of the transaction sees the previous writer's commit.
     */
    private function lockAccount(int $accountId): bool
    {
        return $this->select('SELECT rowid FROM ' . MAIN_DB_PREFIX . 'bank_account WHERE rowid = ' . $accountId . ' FOR UPDATE') !== null;
    }

    /** Entity of the register rows: the current one, whose document directory holds the archive. */
    private function entity(): int
    {
        global $conf;
        return (int) $conf->entity;
    }

    private function quote(string $value): string
    {
        return "'" . $this->db->escape($value) . "'";
    }

    /** The current moment as an SQL literal. */
    private function now(): string
    {
        return self::sqlNow($this->db);
    }

    /**
     * The current moment as an SQL literal, for static callers (the delete trigger).
     *
     * @param \DoliDB $db
     */
    private static function sqlNow($db): string
    {
        return "'" . $db->idate(dol_now()) . "'";
    }

    private function logError(string $what): void
    {
        dol_syslog(__CLASS__ . ' ' . $what . ': ' . $this->db->lasterror(), LOG_ERR);
    }
}
