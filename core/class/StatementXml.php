<?php

namespace BankImport;

/**
 * What a camt file must not contain, checked on its text before a parser reads it. Shared by the import
 * (BankImport::loadXml()) and the reconcile parser (docs/specs/obrona-stron.md §5).
 *
 * The checks compare ASCII bytes, so a file in an encoding that writes markup in another way is refused
 * first. Banks send UTF-8.
 */
final class StatementXml
{
    public const UNSUPPORTED_ENCODING = 'unsupported_encoding';
    public const DOCTYPE_FORBIDDEN = 'doctype_forbidden';
    public const TOO_MANY_ATTRIBUTES = 'too_many_attributes';

    /**
     * The time libxml needs for one element grows with the square of its attributes and more. A camt
     * element has a handful; the limit is far above what the text of an element may hold.
     */
    public const MAX_ATTRIBUTES = 1000;

    /** A bank file has no reason to declare one, and without it there are no entities of its own. */
    private const DOCTYPE_MARKER = '<!DOCTYPE';

    private const DECLARATION = '/\A(?:\xEF\xBB\xBF)?<\?xml(.*?)\?>/s';
    private const DECLARED_ENCODING = '/\bencoding\s*=\s*["\']([^"\']*)/';
    private const ASCII_COMPATIBLE = '/\A(?:UTF-8|US-ASCII|ISO-8859-\d{1,2}|windows-125\d)\z/i';
    /** Starts by which libxml recognizes UTF-16, UTF-32 and EBCDIC without a declaration. */
    private const OTHER_START = '/\A(?:\xFF\xFE|\xFE\xFF|.{0,3}\x00|\x4C\x6F\xA7\x94)/s';

    /** @return string|null one of the codes above */
    public static function refusal(string $content): ?string
    {
        // UTF-16 and UTF-32 write a zero byte in every character of the markup; without them the marker shows.
        if (stripos(str_replace("\0", '', $content), self::DOCTYPE_MARKER) !== false) {
            return self::DOCTYPE_FORBIDDEN;
        }
        if (!self::isAsciiCompatible($content)) {
            return self::UNSUPPORTED_ENCODING;
        }
        return self::hasCrowdedElement($content) ? self::TOO_MANY_ATTRIBUTES : null;
    }

    private static function isAsciiCompatible(string $content): bool
    {
        if (preg_match(self::OTHER_START, $content) === 1) {
            return false;
        }
        if (preg_match(self::DECLARATION, $content, $declaration) !== 1) {
            return true;
        }
        preg_match_all(self::DECLARED_ENCODING, $declaration[1], $encodings);
        return preg_grep(self::ASCII_COMPATIBLE, $encodings[1], PREG_GREP_INVERT) === [];
    }

    /**
     * From one `<` to the next lie one element's attributes and the text after it. A value may contain
     * `>`, never `<`, so equal signs in between are never fewer than the attributes.
     */
    private static function hasCrowdedElement(string $content): bool
    {
        $size = strlen($content);
        for ($start = 0; $start < $size; $start += $length + 1) {
            $length = strcspn($content, '<', $start);
            if ($length > self::MAX_ATTRIBUTES && substr_count($content, '=', $start, $length) > self::MAX_ATTRIBUTES) {
                return true;
            }
        }
        return false;
    }
}
