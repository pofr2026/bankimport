<?php

namespace BankImport\Tests\Unit;

use PHPUnit\Framework\TestCase;

/**
 * Scripts of tests/ and docs/spikes/ (docs/specs/obrona-stron.md §3): the module lives in Dolibarr's web
 * root, so in an installation made from a clone a browser can call every file. A file there either only
 * declares a class or refuses anything but the command line before its first statement.
 */
final class CommandLineScriptsTest extends TestCase
{
    private const ROOT = __DIR__ . '/../../';
    private const DIRECTORIES = ['tests', 'docs/spikes'];

    /** The refusal, spelled the same in every script. */
    private const GUARD = "if (PHP_SAPI !== 'cli') {\n    http_response_code(403);\n    exit;\n}";

    /** What may stand before the refusal: nothing that runs. */
    private const BEFORE_GUARD = [T_DECLARE, T_NAMESPACE, T_USE];

    /** What a file that only declares may have at its top level. */
    private const DECLARATIONS = [...self::BEFORE_GUARD, T_FINAL, T_ABSTRACT, T_READONLY, T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM, T_REQUIRE_ONCE, T_ATTRIBUTE, T_CONST];

    public function test_every_script_refuses_anything_but_the_command_line(): void
    {
        $scripts = [];
        foreach (self::files() as $file) {
            $source = (string) file_get_contents($file);
            if (self::firstStatementOutside(self::DECLARATIONS, $source) === null) {
                continue;
            }
            $scripts[] = basename($file);
            $this->assertStringStartsWith(self::GUARD, str_replace("\t", '    ', (string) self::firstStatementOutside(self::BEFORE_GUARD, $source)), $file);
        }
        $this->assertContains('install-module.php', $scripts);
        $this->assertContains('spike1_commit.php', $scripts);
        $this->assertNotContains(basename(__FILE__), $scripts);
    }

    /** @return list<string> */
    private static function files(): array
    {
        $files = [];
        foreach (self::DIRECTORIES as $directory) {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::ROOT . $directory, \FilesystemIterator::SKIP_DOTS)) as $file) {
                if (in_array($file->getExtension(), ['php', 'phps'], true)) {
                    $files[] = $file->getPathname();
                }
            }
        }
        return $files;
    }

    /**
     * The source from its first statement that does not begin with one of $kinds, or null when there is none.
     *
     * @param list<int> $kinds
     */
    private static function firstStatementOutside(array $kinds, string $source): ?string
    {
        $depth = 0;
        $startsStatement = true;
        foreach (\PhpToken::tokenize($source) as $token) {
            if ($token->is([T_OPEN_TAG, T_WHITESPACE, T_COMMENT, T_DOC_COMMENT])) {
                continue;
            }
            if ($depth === 0 && $startsStatement && !$token->is($kinds)) {
                return substr($source, $token->pos);
            }
            $depth += $token->is(['{', T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES]) ? 1 : ($token->text === '}' ? -1 : 0);
            $startsStatement = $depth === 0 && $token->is([';', '}', ']']);
        }
        return null;
    }
}
