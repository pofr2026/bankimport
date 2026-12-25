<?php

namespace BankImport;

/**
 * Which page of each long list the reconcile screen shows (docs/specs/tryb-uzgadniaj.md §39.4, WY-5). Every list
 * has its own page, numbered from 1, so items of two lists can be seen together. A decision may also need items
 * from far ends of one list: that list can be shown whole.
 */
final class ListPages
{
    /** @var array<string, int> pages other than the first, or ALL, by list */
    private array $requested = array();
    /** Instead of a page number: the whole list. */
    public const ALL = 0;

    private int $rowsPerPage;

    /**
     * @param array<mixed> $requested page by list, as sent by the browser; a list name has only letters, so
     *                                requested() may go into links and forms
     */
    public function __construct(array $requested, int $rowsPerPage)
    {
        $this->rowsPerPage = $rowsPerPage;
        foreach ($requested as $list => $page) {
            $page = is_scalar($page) ? filter_var($page, FILTER_VALIDATE_INT) : false;
            if (preg_match('/^[a-z]+\z/', (string) $list) === 1 && ($page === self::ALL || $page > 1)) {
                $this->requested[$list] = $page;
            }
        }
    }

    /** @return array<string, int> for links and forms: what the constructor takes */
    public function requested(): array
    {
        return $this->requested;
    }

    /** The page shown of a list of $count rows: the requested one, the last when the list got shorter, or ALL. */
    public function current(string $list, int $count): int
    {
        return min($this->requested[$list] ?? 1, $this->last($count));
    }

    /**
     * @template T
     * @param list<T> $rows
     * @return list<T>
     */
    public function slice(string $list, array $rows): array
    {
        $page = $this->current($list, count($rows));
        return $page === self::ALL ? $rows : array_slice($rows, ($page - 1) * $this->rowsPerPage, $this->rowsPerPage);
    }

    /** @return list<int> first, neighbouring and last page; empty when one page holds everything */
    public function links(string $list, int $count): array
    {
        $last = $this->last($count);
        if ($last === 1) {
            return array();
        }
        $current = $this->current($list, $count);
        $links = $current === self::ALL ? array(1, $last)
            : array_unique(array(1, max(1, $current - 1), $current, min($last, $current + 1), $last));
        sort($links);
        return $links;
    }

    private function last(int $count): int
    {
        return max(1, (int) ceil($count / $this->rowsPerPage));
    }
}
