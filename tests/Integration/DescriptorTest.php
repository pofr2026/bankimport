<?php

namespace BankImport\Tests\Integration;

use BankImport\Tests\Support\Deprecations;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../core/modules/modBankImport.class.php';

/**
 * The module descriptor on the harness PHP (docs/specs/tryb-uzgadniaj.md §34): building it raises no
 * deprecation (PHP 8.2+ deprecates dynamic properties), and the two properties it used to create
 * dynamically keep their values. Its minimum Dolibarr version (§37) lets this Dolibarr activate the
 * module and refuses an older major version.
 */
final class DescriptorTest extends TestCase
{
    public function test_descriptor_builds_without_deprecation_and_keeps_its_values(): void
    {
        global $db;
        $descriptor = null;
        $deprecations = Deprecations::during(static function () use ($db, &$descriptor): void {
            $descriptor = new \modBankImport($db);
        });

        $this->assertSame([], $deprecations);
        $this->assertSame('MIT', $descriptor->license);
        $this->assertSame(0, $descriptor->special);
    }

    public function test_declared_minimum_dolibarr_is_what_activation_checks(): void
    {
        global $db;
        require_once DOL_DOCUMENT_ROOT . '/core/lib/admin.lib.php';
        // activateModule() compares exactly these values and skips the check when the field is no array.
        $minimum = (new \modBankImport($db))->need_dolibarr_version;
        $this->assertIsArray($minimum);
        $this->assertGreaterThanOrEqual(0, versioncompare(versiondolibarrarray(), $minimum), 'this Dolibarr');
        $this->assertSame(0, versioncompare([$minimum[0], $minimum[1], '0'], $minimum), 'first release of the minimum');
        $this->assertLessThan(0, versioncompare([$minimum[0] - 1, '0', '99'], $minimum), 'an older major version');
    }
}
