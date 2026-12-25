<?php

/** What the module descriptor needs before anything else of the module is loaded. */
class BankImportHelper
{
    /** Description of a released module, written by build/package.sh; absent in an installation from a clone. */
    private const RELEASE_FILE = 'module_descriptor.json';

    /**
     * The version of the release this copy of the module comes from.
     *
     * @param string $moduleDirectory
     * @param string $default version without a (readable) release file
     * @return string
     */
    public static function releasedVersion($moduleDirectory, $default)
    {
        $file = $moduleDirectory . '/' . self::RELEASE_FILE;
        $release = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
        $version = is_array($release) ? ($release['version'] ?? null) : null;

        return is_string($version) && $version !== '' ? $version : $default;
    }
}
