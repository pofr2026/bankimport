<?php
/**
 * Loads the Dolibarr of the disposable harness container in CLI mode.
 *
 * Shared by install-module.php and the integration bootstrap so the path to the Dolibarr root and
 * the CLI flags are written once. The module is mounted at htdocs/custom/bankimport, so the
 * Dolibarr root is four directories above this file unless BI_HARNESS_DOLIBARR_ROOT names it.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

if (!defined('NOSESSION')) {
    define('NOSESSION', '1');
}
if (!defined('NOREQUIREMENU')) {
    define('NOREQUIREMENU', '1');
}
if (!defined('NOREQUIREHTML')) {
    define('NOREQUIREHTML', '1');
}

// BI_HARNESS_DOLIBARR_ROOT: for scripts run from a module copy outside htdocs/custom (upgrade.sh).
$dolibarrRoot = getenv('BI_HARNESS_DOLIBARR_ROOT') ?: dirname(__DIR__, 4);
if (!is_file($dolibarrRoot . '/master.inc.php')) {
    fwrite(STDERR, "Dolibarr not found at $dolibarrRoot: run this inside the harness container.\n");
    exit(1);
}
require_once $dolibarrRoot . '/master.inc.php';
