<?php

namespace BankImport\Tests\Unit;

use BankImport\ListPages;
use PHPUnit\Framework\TestCase;

/** Stronicowanie list ekranu wyniku (docs/specs/tryb-uzgadniaj.md §39.4, WY-5). */
final class ListPagesTest extends TestCase
{
    public function test_wy5_each_list_has_its_own_page(): void
    {
        $pages = new ListPages(['pairs' => '3', 'conflicts' => 'x', 'batches' => ['1'], '"><script>' => '2'], 100);
        $rows = range(1, 250);

        $this->assertSame(range(201, 250), $pages->slice('pairs', $rows));
        $this->assertSame(range(1, 100), $pages->slice('conflicts', $rows), 'nieczytelna strona to pierwsza');
        $this->assertSame(range(1, 100), $pages->slice('batches', $rows));
        $this->assertSame([], $pages->slice('excluded', []));
        $this->assertSame(['pairs' => 3], $pages->requested());
    }

    /** Po przyjęciu ostatnich pozycji strony lista jest krótsza: pokazana jest ostatnia istniejąca strona. */
    public function test_wy5_a_page_beyond_the_end_is_the_last_one(): void
    {
        $pages = new ListPages(['pairs' => '9'], 100);
        $this->assertSame(range(101, 120), $pages->slice('pairs', range(1, 120)));
        $this->assertSame(2, $pages->current('pairs', 120));
    }

    /** Pozycje jednej decyzji mogą leżeć na różnych stronach listy: cała lista na żądanie. */
    public function test_wy5_a_whole_list_on_request(): void
    {
        $pages = new ListPages(['conflicts' => (string) ListPages::ALL, 'batches' => '', 'pairs' => '-1'], 10);
        $this->assertSame(range(1, 25), $pages->slice('conflicts', range(1, 25)));
        $this->assertSame(range(1, 10), $pages->slice('batches', range(1, 25)), 'pusta strona to pierwsza');
        $this->assertSame(range(1, 10), $pages->slice('pairs', range(1, 25)));
        $this->assertSame(ListPages::ALL, $pages->current('conflicts', 25));
        $this->assertSame([1, 3], $pages->links('conflicts', 25), 'powrót do stron');
        $this->assertSame(['conflicts' => ListPages::ALL], $pages->requested());
    }

    public function test_wy5_links_to_the_first_the_last_and_the_neighbouring_pages(): void
    {
        $pages = new ListPages(['pairs' => '5'], 10);
        $this->assertSame([1, 4, 5, 6, 30], $pages->links('pairs', 300));
        $this->assertSame([1, 2, 3], $pages->links('conflicts', 30));
        $this->assertSame([], $pages->links('excluded', 10), 'jedna strona nie potrzebuje odsyłaczy');
    }
}
