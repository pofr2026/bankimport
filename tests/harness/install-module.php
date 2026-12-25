<?php
/**
 * Activates the module in the harness Dolibarr exactly as the Modules page does (activateModule
 * runs init(): own tables from sql/, rights, menus, triggers) and fails loudly when it does not.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

require __DIR__ . '/dolibarr.php';
require_once __DIR__ . '/../../vendor/autoload.php';
require_once DOL_DOCUMENT_ROOT . '/core/lib/admin.lib.php';

$result = activateModule('modBankImport');
if (!empty($result['errors'])) {
    fwrite(STDERR, 'activateModule(modBankImport) failed: ' . implode('; ', $result['errors']) . "\n");
    exit(1);
}

foreach (\BankImport\Tests\Support\Integration\HarnessFixtures::MODULE_TABLES as $table) {
    $resql = $db->query("SHOW TABLES LIKE '" . MAIN_DB_PREFIX . $table . "'");
    if (!$resql || $db->num_rows($resql) !== 1) {
        fwrite(STDERR, "Table " . MAIN_DB_PREFIX . "$table missing after activation.\n");
        exit(1);
    }
}

echo "modBankImport activated.\n";
