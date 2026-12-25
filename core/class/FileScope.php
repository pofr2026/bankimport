<?php

namespace BankImport;

/**
 * The files chosen on the reconcile screen as one short text for links and forms (docs/specs/tryb-uzgadniaj.md
 * §39.4, WY-4, WY-5): years of daily files as a list of ids exceed the length of a URL and multiply by every
 * form of the page. The text names ranges of the account's own files, e.g. `12-40.42`; ids between the ends
 * that belong to other accounts are not part of it.
 *
 * $files is always the account's list from EvidenceRegistry::loaded(), newest first; everything else is refused
 * (null), so a scope never reaches files of another account.
 */
final class FileScope
{
    /** Every file of the account, also one loaded later; without any text the default scope applies (D2E-c). */
    public const ALL = 'all';
    /** No file chosen. */
    public const NONE = '0';

    private const RANGE = '-';
    private const SEPARATOR = '.';

    /**
     * @param list<int> $chosen some of $files
     * @param list<int> $files
     */
    public static function encode(array $chosen, array $files): string
    {
        $chosen = array_flip($chosen);
        $ranges = array();
        $last = null;
        foreach (array_reverse($files) as $id) {
            if (!isset($chosen[$id])) {
                $last = null;
                continue;
            }
            if ($last === null) {
                $ranges[] = array($id, $id);
                $last = array_key_last($ranges);
            }
            $ranges[$last][1] = $id;
        }
        return $ranges === array() ? self::NONE : implode(self::SEPARATOR, array_map(
            static fn(array $range): string => implode(self::RANGE, array_unique($range)),
            $ranges
        ));
    }

    /**
     * @param list<int> $files
     * @return list<int>|null the chosen files in the order of $files, or null when the text is unreadable or
     *         names a file that is not in $files
     */
    public static function decode(string $text, array $files): ?array
    {
        if ($text === self::NONE) {
            return array();
        }
        if ($text === self::ALL) {
            return $files;
        }
        $places = array_flip($files);
        $chosen = array();
        foreach (explode(self::SEPARATOR, $text) as $range) {
            if (preg_match('/^(\d+)(?:-(\d+))?\z/', $range, $ends) !== 1) {
                return null;
            }
            $oldest = $places[(int) $ends[1]] ?? null;
            $newest = $places[(int) ($ends[2] ?? $ends[1])] ?? null;
            if ($oldest === null || $newest === null || $newest > $oldest) {
                return null;
            }
            $chosen += array_fill_keys(range($newest, $oldest), true);
        }
        return array_values(array_intersect_key($files, $chosen));
    }

    /**
     * The scope a request asks for. The file list is shown in pages, so its form sends the scope before the
     * choice, the files it showed and the ticked ones; files it did not show stay as they were. Links and forms
     * of earlier versions send only the ticked ids.
     *
     * @param list<int> $files
     * @param list<int> $default   files of the default scope
     * @param string    $scope     encoded scope, '' = none sent
     * @param string    $shown     encoded files the form showed, '' = not sent
     * @param list<int> $ticked    ids of the ticked files
     * @param bool      $submitted the choice was submitted: no file ticked then means none, not the default scope
     * @return list<int>|null null = refused, see decode()
     */
    public static function requested(array $files, array $default, string $scope, string $shown, array $ticked, bool $submitted): ?array
    {
        if (array_diff($ticked, $files) !== array()) {
            return null;
        }
        if ($scope === '') {
            $before = $shown === '' && ($submitted || $ticked !== array()) ? array() : $default;
        } else {
            $before = self::decode($scope, $files);
        }
        $onPage = $shown === '' ? array() : self::decode($shown, $files);
        if ($before === null || $onPage === null) {
            return null;
        }
        return array_values(array_intersect($files, array_merge(array_diff($before, $onPage), $ticked)));
    }
}
