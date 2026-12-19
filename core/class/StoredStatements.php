<?php

namespace BankImport;

/**
 * Reader of the statement balances that import mode persists in llx_bankimport_statement (one row
 * per imported camt.053 statement, BankImport::persistStatementBalances()). One definition of the
 * table and of its projection into the rows StatementContinuity::check() consumes, shared by the
 * import's continuity check and by the register's chain across import → reconcile (§29, P12).
 */
final class StoredStatements
{
    /** Table name without prefix (published, W-4: unchanged by reconcile mode). */
    public const TABLE = 'bankimport_statement';

    /**
     * @param \DoliDB $db
     * @return list<array{seq: string, currency: string, opbd: float, clbd: float, id: string}>|null
     *         unordered; null when the query fails (logged)
     */
    public static function read($db, int $accountId): ?array
    {
        $sql = 'SELECT electronic_seq_nb, num_releve, currency, opbd, clbd FROM ' . MAIN_DB_PREFIX . self::TABLE
            . ' WHERE fk_account = ' . $accountId;
        $resql = $db->query($sql);
        if (!$resql) {
            dol_syslog(__METHOD__ . ' ' . $db->lasterror(), LOG_ERR);
            return null;
        }
        $rows = array();
        while ($obj = $db->fetch_object($resql)) {
            $rows[] = array(
                'seq'      => (string) $obj->electronic_seq_nb,
                'currency' => (string) $obj->currency,
                'opbd'     => (float) $obj->opbd,
                'clbd'     => (float) $obj->clbd,
                'id'       => (string) $obj->num_releve,
            );
        }
        return $rows;
    }
}
