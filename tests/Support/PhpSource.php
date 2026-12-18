<?php

namespace BankImport\Tests\Support;

/**
 * Static reading of PHP sources for contract tests (UZG-03, D4 write-path inventory): code
 * without comments, so comments may name what the code must not do.
 */
final class PhpSource
{
    public static function withoutComments(string $source): string
    {
        $code = '';
        foreach (token_get_all($source) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $code .= is_array($token) ? $token[1] : $token;
        }
        return $code;
    }
}
