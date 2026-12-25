<?php
/**
 * Bootstrap of the integration suite (phpunit.integration.xml).
 *
 * Dolibarr itself is already loaded in the global scope by tests/harness/run-integration.sh
 * (auto_prepend_file); here we only add the composer autoloader and log the harness administrator
 * in, as a web request would. Running this suite outside the harness container is an error.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

if (!defined('DOL_DOCUMENT_ROOT')) {
    fwrite(STDERR, "Integration tests run only through tests/harness/run-integration.sh.\n");
    exit(1);
}

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../../core/class/BankImport.class.php';

$login = getenv('BI_HARNESS_ADMIN_LOGIN');
if ($login === false || $GLOBALS['user']->fetch(0, $login) <= 0) {
    fwrite(STDERR, "Harness administrator could not be loaded.\n");
    exit(1);
}
$GLOBALS['user']->loadRights();
