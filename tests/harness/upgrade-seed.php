<?php
/**
 * Seed step of upgrade.sh (2A-7): runs against the OLDER module installed in htdocs/custom, from
 * the working tree staged elsewhere. Activates the older module exactly as the Modules page does,
 * imports the fixtures with the older code (one fictional account each), and saves what the
 * upgrade test compares after the update: the financial snapshot, the module's tables that exist
 * now, and the accounts with their fixture and number of imported entries.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit;
}

require __DIR__ . '/dolibarr.php';
require_once DOL_DOCUMENT_ROOT . '/core/lib/admin.lib.php';
// The older module's class and autoloader first, so its own code defines every class it uses
// (both trees carry the same Composer autoloader class, so only one of them may be loaded).
require_once DOL_DOCUMENT_ROOT . '/custom/bankimport/core/class/BankImport.class.php';
require_once DOL_DOCUMENT_ROOT . '/custom/bankimport/vendor/autoload.php';
// Works by load order: the older trees this script supports have no AccountModeStore and no
// AccountModePolicy loaded before the staged ones, so the staged require_once never redeclares.
// Test support always from the staged tree (an older tree may carry an older copy of it), and
// new production classes the older tree lacks, after its own autoloader.
$stagedLoader = function (string $prefix, string $dir): callable {
    return function (string $class) use ($prefix, $dir): void {
        if (strpos($class, $prefix) === 0) {
            $file = $dir . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
            if (is_file($file)) {
                require $file;
            }
        }
    };
};
spl_autoload_register($stagedLoader('BankImport\\Tests\\', __DIR__ . '/../'), true, true);
spl_autoload_register($stagedLoader('BankImport\\', __DIR__ . '/../../core/class/'));

use BankImport\Reconcile\AccountModePolicy;
use BankImport\Tests\Support\Integration\AccountModeFixture;
use BankImport\Tests\Support\Integration\FinancialSnapshot;
use BankImport\Tests\Support\Integration\HarnessFixtures;
use BankImport\Tests\Support\Integration\ImportRunner;

function fail(string $message): void
{
    fwrite(STDERR, $message . "\n");
    exit(1);
}

if ($user->fetch(0, (string) getenv('BI_HARNESS_ADMIN_LOGIN')) <= 0) {
    fail('Harness administrator could not be loaded.');
}
$user->loadRights();

$activation = activateModule('modBankImport');
if (!empty($activation['errors'])) {
    fail('activateModule(modBankImport) failed: ' . implode('; ', $activation['errors']));
}

// A tree from 2A on blocks import until an account has a mode: choose `import` with its own code.
$moduleTables = FinancialSnapshot::tableChecksums($db, HarnessFixtures::MODULE_TABLES);
$hasModes = isset($moduleTables[\BankImport\AccountModeStore::TABLE]);

$accounts = [];
foreach ([HarnessFixtures::CAMT053_FILE => false, HarnessFixtures::CSV_FILE => false, HarnessFixtures::CHARGES_FILE => true, HarnessFixtures::PARTIES_FILE => false] as $fixture => $splitFees) {
    $accountId = HarnessFixtures::createBankAccount($db, $user);
    if ($hasModes) {
        AccountModeFixture::set($db, $accountId, AccountModePolicy::MODE_IMPORT);
    }
    $result = ImportRunner::processWith(ImportRunner::importer($db, $accountId, $splitFees), $fixture);
    if (!empty($result['errors']) || $result['success'] === 0) {
        fail('Older module did not import ' . $fixture . ': ' . json_encode($result['errors']));
    }
    $accounts[(string) $accountId] = ['fixture' => $fixture, 'split_fees' => $splitFees, 'imported' => $result['success']];
}

// A user created while the older module was active, with the rights it granted by default.
[$member] = HarnessFixtures::createNonAdminUser($db, $user);

// Rights the older descriptor created (2E added `reconcile`, D6-3 `ebics_fetch`): the test compares them after the update.
$rights = HarnessFixtures::moduleRights($db);

$state = [
    'from'          => (string) getenv('BI_HARNESS_UPGRADE_FROM'),
    'rights'        => $rights,
    'member'        => $member,
    'member_rights' => HarnessFixtures::grantedRights($db, $member),
    'accounts'      => $accounts,
    'snapshot'      => FinancialSnapshot::capture($db)->toArray(),
    'module_tables' => FinancialSnapshot::tableChecksums($db, HarnessFixtures::MODULE_TABLES),
];
if (file_put_contents((string) getenv('BI_HARNESS_UPGRADE_STATE'), json_encode($state)) === false) {
    fail('Upgrade state not written.');
}
echo 'Seeded with ' . $state['from'] . ': ' . json_encode($accounts) . "\n";
