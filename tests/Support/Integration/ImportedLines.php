<?php

namespace BankImport\Tests\Support\Integration;

/**
 * The bank lines of one account as stored, in the order they were written, without the opening balance
 * line Dolibarr adds to a new account.
 */
final class ImportedLines
{
    /** `fk_type` of the opening balance line (Account::create()). */
    private const OPENING_BALANCE_TYPE = 'SOLD';

    /**
     * @param \DoliDB $db
     * @return list<array{id: int, amount: float, label: string, owner: string, dateo: string, datev: string, num_chq: string, num_releve: string, import_key: string}>
     */
    public static function ofAccount($db, int $accountId): array
    {
        $resql = $db->query('SELECT rowid, amount, label, emetteur, dateo, datev, num_chq, num_releve, import_key FROM '
            . MAIN_DB_PREFIX . 'bank WHERE fk_account = ' . $accountId . " AND fk_type <> '" . self::OPENING_BALANCE_TYPE . "' ORDER BY rowid");
        if (!$resql) {
            throw new \RuntimeException('Lines not read: ' . $db->lasterror());
        }
        $lines = [];
        while ($row = $db->fetch_object($resql)) {
            $lines[] = [
                'id' => (int) $row->rowid, 'amount' => (float) $row->amount, 'label' => (string) $row->label,
                'owner' => (string) $row->emetteur, 'dateo' => (string) $row->dateo, 'datev' => (string) $row->datev,
                'num_chq' => (string) $row->num_chq, 'num_releve' => (string) $row->num_releve, 'import_key' => (string) $row->import_key,
            ];
        }
        return $lines;
    }
}
