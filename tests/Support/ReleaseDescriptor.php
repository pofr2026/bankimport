<?php

namespace BankImport\Tests\Support;

/** build/module_descriptor.json: the description of the module packed into a release. */
final class ReleaseDescriptor
{
    /** @return array<string, mixed> */
    public static function read(): array
    {
        return json_decode((string) file_get_contents(__DIR__ . '/../../build/module_descriptor.json'), true, 512, JSON_THROW_ON_ERROR);
    }
}
