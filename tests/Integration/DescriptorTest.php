<?php

namespace BankImport\Tests\Integration;

use BankImport\Tests\Support\Deprecations;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../core/modules/modBankImport.class.php';

/**
 * The module descriptor on the harness PHP (docs/specs/tryb-uzgadniaj.md §34): building it raises no
 * deprecation (PHP 8.2+ deprecates dynamic properties), and the two properties it used to create
 * dynamically keep their values.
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
}
