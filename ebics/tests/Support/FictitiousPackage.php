<?php

namespace BankImport\Ebics\Tests\Support;

/**
 * Fikcyjny kontener ZIP z jednym wyciągiem camt.053 (dane zmyślone; IBAN z fikcyjnym numerem banku
 * 99999, jak w testach rdzenia). Dla odbiornika liczą się tylko bajty; IBAN służy do sprawdzenia,
 * że treść paczki nie trafia do dziennika ani na stderr (EB-21).
 */
final class FictitiousPackage
{
    public const IBAN = 'CH4299999000000000001';

    public static function zip(string $statementId): string
    {
        $file = tempnam(sys_get_temp_dir(), 'bi-ebics-zip-');
        $zip = new \ZipArchive();
        $zip->open($file, \ZipArchive::OVERWRITE);
        $zip->addFromString('camt053_' . $statementId . '.xml', '<?xml version="1.0" encoding="UTF-8"?>'
            . '<Document xmlns="urn:iso:std:iso:20022:tech:xsd:camt.053.001.08"><BkToCstmrStmt>'
            . '<GrpHdr><MsgId>' . $statementId . '</MsgId><CreDtTm>2026-12-18T06:00:00</CreDtTm></GrpHdr>'
            . '<Stmt><Id>' . $statementId . '-S</Id><Acct><Id><IBAN>' . self::IBAN . '</IBAN></Id></Acct></Stmt>'
            . '</BkToCstmrStmt></Document>');
        $zip->close();
        $bytes = (string) file_get_contents($file);
        unlink($file);
        return $bytes;
    }
}
