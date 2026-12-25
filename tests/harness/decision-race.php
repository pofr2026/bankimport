<?php
/**
 * One side of the 2D-5 race (tests/Integration/DecisionRegisterTest.php): waits until the start file
 * exists, records one decision through DecisionRegister::record() and writes the result as JSON.
 * Started twice at once by the test, in the harness container, with Dolibarr loaded by
 * auto_prepend_file (tests/harness/dolibarr.php), as the harness administrator.
 *
 * Usage: php -d auto_prepend_file=…/dolibarr.php decision-race.php <account> <evidence> <type>
 *        <bank identity> <line id> <start file> <result file>
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../../core/class/DecisionRegister.php';

/** Seconds to wait for the start file before giving up. */
const RACE_START_TIMEOUT = 20;
/** Microseconds between checks for the start file. */
const RACE_POLL_MICROSECONDS = 200;

[, $account, $evidence, $type, $identity, $line, $start, $out] = $argv;
global $db, $user;
if ($user->fetch(0, (string) getenv('BI_HARNESS_ADMIN_LOGIN')) <= 0) {
    file_put_contents($out, json_encode(array('refusal' => 'no harness administrator')));
    exit(1);
}
$deadline = microtime(true) + RACE_START_TIMEOUT;
while (!is_file($start) && microtime(true) < $deadline) {
    usleep(RACE_POLL_MICROSECONDS);
}
$result = (new \BankImport\DecisionRegister($db))->record((int) $account, array((int) $evidence), $type, array($identity), array((int) $line), '', $user);
// Written beside and renamed: the test polls for the file and must never read half of it.
file_put_contents($out . '.tmp', json_encode($result));
rename($out . '.tmp', $out);
