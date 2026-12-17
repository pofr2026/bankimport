<?php

namespace BankImport\Tests\Support;

/**
 * Odczyt wpisów camt.053 tak jak w imporcie na żywo (`BankImport::loadXml()`): usunięty domyślny
 * xmlns, SimpleXML bez sieci. Wspólny dla testów niezmienności planu importu (§19, §21).
 */
final class LiveCamt
{
    public static function entries(string $path): \SimpleXMLElement
    {
        $content = preg_replace('/\sxmlns="[^"]+"/', '', file_get_contents($path), 1);
        $xml = simplexml_load_string($content, 'SimpleXMLElement', LIBXML_NONET);
        if ($xml === false) {
            throw new \RuntimeException('Fixture is not well-formed XML: ' . $path);
        }
        return $xml->BkToCstmrStmt->Stmt->Ntry;
    }
}
