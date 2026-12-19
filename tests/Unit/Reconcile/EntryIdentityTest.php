<?php

namespace BankImport\Tests\Unit\Reconcile;

use BankImport\Reconcile\CanonicalHash;
use BankImport\Reconcile\EntryIdentity;
use BankImport\Tests\Support\CamtFixtureBuilder;
use BankImport\Tests\Support\MatchInputBuilder as B;
use PHPUnit\Framework\TestCase;

/**
 * Tożsamość wpisu i szczegółu (docs/specs/tryb-uzgadniaj.md §12.4): stabilna między
 * nakładającymi się eksportami, gdy bank nadaje `AcctSvcrRef`; niezależna od IBAN.
 */
class EntryIdentityTest extends TestCase
{
    /** Hojny limit: liczenie liniowe trwa ułamek sekundy, kwadratowe kilkadziesiąt sekund. */
    private const LARGE_STATEMENT_SECONDS = 5.0;

    /**
     * Tożsamości wyciągu z goldenStatement() według wersji przepisu (2P-1, §25.2 N-1). Zmiana
     * pól skrótu bez nowej wersji przepisu wywraca ten test; nowa wersja wymaga nowego wiersza,
     * czyli świadomej decyzji (po niej decyzje zapisane pod starą wersją odnajduje się przez
     * współrzędne źródła, kryterium 2D-3).
     */
    private const GOLDEN = [
        'entry-identity-1' => [
            'entry_reference'  => '62d460d73e9bdc729a9b2e51d291da07f2df6c6ef05505e4768cb0dbacc25015',
            'detail_reference' => 'bab3b0e3e75ea1e7e5f8a9edf428bb54a77b67f0bdabb2b727bc6cf483632a3a',
            'detail_position'  => '30fc026d9ff4bdd2090f2d8233f390ad8a8f1864088468cbfaba777e0e1e3821',
            'entry_composite'  => '4512cb56d721002cb9615666366ae6c9192baba9b6fd75ad0748b0d80036c3a0',
        ],
    ];

    public function test_identity_is_a_sha256_hex_string(): void
    {
        $statement = B::statement([['ref' => 'B-1']]);

        $this->assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', EntryIdentity::of('7', $statement, $statement->entries[0]));
    }

    public function test_entry_with_bank_reference_keeps_identity_across_overlapping_exports(): void
    {
        $january = B::statement([['ref' => 'B-0', 'amount' => 500], ['ref' => 'B-1', 'amount' => 1200, 'date' => '2026-01-30']], ['id' => 'S-1']);
        $overlap = B::statement([['ref' => 'B-1', 'amount' => 1200, 'date' => '2026-01-30']], ['id' => 'S-2', 'from' => '2026-01-25', 'to' => '2026-02-05']);

        $this->assertSame(
            EntryIdentity::of('7', $january, $january->entries[1]),
            EntryIdentity::of('7', $overlap, $overlap->entries[0])
        );
        $this->assertNotSame(
            EntryIdentity::of('7', $january, $january->entries[0]),
            EntryIdentity::of('7', $january, $january->entries[1])
        );
    }

    public function test_identity_depends_on_account_key_and_currency_not_on_iban(): void
    {
        $statement = B::statement([['ref' => 'B-1']]);
        $otherIban = B::statement([['ref' => 'B-1']], ['iban' => CamtFixtureBuilder::OTHER_IBAN]);
        $otherCurrency = B::statement([['ref' => 'B-1', 'currency' => 'EUR']], ['currency' => 'EUR']);

        $identity = EntryIdentity::of('7', $statement, $statement->entries[0]);
        $this->assertSame($identity, EntryIdentity::of('7', $otherIban, $otherIban->entries[0]));
        $this->assertNotSame($identity, EntryIdentity::of('8', $statement, $statement->entries[0]));
        $this->assertNotSame($identity, EntryIdentity::of('7', $otherCurrency, $otherCurrency->entries[0]));
    }

    public function test_entries_without_reference_get_composite_identity_with_ordinal_among_identical(): void
    {
        $twins = ['amount' => 7500, 'date' => '2026-01-14', 'valueDate' => '2026-01-14'];
        $statement = B::statement([$twins, ['amount' => 100], $twins]);
        $reordered = B::statement([['amount' => 999], $twins, $twins]);

        $first = EntryIdentity::of('7', $statement, $statement->entries[0]);
        $second = EntryIdentity::of('7', $statement, $statement->entries[2]);

        $this->assertNotSame($first, $second);
        // Numer kolejny liczy tylko identyczne pozycje, nie miejsce w pliku.
        $this->assertSame($first, EntryIdentity::of('7', $reordered, $reordered->entries[1]));
        $this->assertSame($second, EntryIdentity::of('7', $reordered, $reordered->entries[2]));
    }

    public function test_composite_identity_changes_with_each_of_its_attributes(): void
    {
        $base = ['amount' => 7500, 'date' => '2026-01-14', 'valueDate' => '2026-01-14', 'ntryRef' => 'N-1'];
        $identityOf = static function (array $entry): string {
            $statement = B::statement([$entry]);
            return EntryIdentity::of('7', $statement, $statement->entries[0]);
        };

        $identities = [
            $identityOf($base),
            $identityOf(['amount' => 7501] + $base),
            $identityOf(['amount' => -7500] + $base),
            $identityOf(['date' => '2026-01-15'] + $base),
            $identityOf(['valueDate' => '2026-01-15'] + $base),
            $identityOf(['ntryRef' => 'N-2'] + $base),
        ];
        $this->assertCount(6, array_unique($identities));
    }

    public function test_reference_repeated_inside_one_statement_does_not_merge_two_entries(): void
    {
        $statement = B::statement([['ref' => 'B-1', 'amount' => 100], ['ref' => 'B-1', 'amount' => 100], ['ref' => 'B-1', 'amount' => 300]]);

        $identities = array_map(static fn($entry): string => EntryIdentity::of('7', $statement, $entry), $statement->entries);

        $this->assertCount(3, array_unique($identities));
    }

    public function test_detail_identity_uses_its_reference_or_its_position(): void
    {
        $statement = B::statement([['ref' => 'B-1', 'amount' => 300, 'details' => [
            ['amount' => 100, 'ref' => 'D-1'], ['amount' => 100], ['amount' => 100],
        ]]]);
        $entry = $statement->entries[0];
        $swapped = B::statement([['ref' => 'B-1', 'amount' => 300, 'details' => [
            ['amount' => 100], ['amount' => 100, 'ref' => 'D-1'], ['amount' => 100],
        ]]]);

        $entryIdentity = EntryIdentity::of('7', $statement, $entry);
        $details = array_map(static fn($detail): string => EntryIdentity::of('7', $statement, $entry, $detail), $entry->details);

        $this->assertCount(4, array_unique(array_merge([$entryIdentity], $details)));
        // Szczegół z własną referencją banku zachowuje tożsamość mimo zmiany pozycji.
        $this->assertSame($details[0], EntryIdentity::of('7', $swapped, $swapped->entries[0], $swapped->entries[0]->details[1]));
    }

    public function test_detail_reference_repeated_inside_one_entry_falls_back_to_position(): void
    {
        $statement = B::statement([['ref' => 'B-1', 'amount' => 200, 'details' => [
            ['amount' => 100, 'ref' => 'D-1'], ['amount' => 100, 'ref' => 'D-1'],
        ]]]);
        $entry = $statement->entries[0];

        $this->assertNotSame(
            EntryIdentity::of('7', $statement, $entry, $entry->details[0]),
            EntryIdentity::of('7', $statement, $entry, $entry->details[1])
        );
    }

    public function test_g2_1_for_statement_gives_exactly_the_identities_of_single_calls(): void
    {
        $twins = ['amount' => 7500, 'date' => '2026-01-14'];
        $statement = B::statement([
            ['ref' => 'B-1', 'amount' => 100],
            ['ref' => 'B-2', 'amount' => 100],
            ['ref' => 'B-2', 'amount' => 100],
            $twins, ['amount' => 5], $twins, $twins,
            ['ref' => 'B-3', 'amount' => 300, 'details' => [['amount' => 100, 'ref' => 'D-1'], ['amount' => 100], ['amount' => 100, 'ref' => 'D-1']]],
            ['amount' => 200, 'details' => [['amount' => 150, 'ref' => 'D-9'], ['amount' => 50]]],
        ]);

        $all = EntryIdentity::forStatement('7', $statement);

        $this->assertSame(array_keys($statement->entries), array_keys($all));
        foreach ($statement->entries as $index => $entry) {
            $this->assertSame(EntryIdentity::of('7', $statement, $entry), $all[$index]['entry'], "wpis $index");
            $this->assertSame(
                array_map(static fn($detail): string => EntryIdentity::of('7', $statement, $entry, $detail), $entry->details),
                $all[$index]['details'],
                "szczegóły wpisu $index"
            );
        }
    }

    public function test_g2_1_identities_of_a_large_statement_are_computed_in_one_pass(): void
    {
        // 20 000 wpisów, połowa bez referencji banku i parami identyczna: przy liczeniu
        // każdego wpisu osobno (przegląd całego wyciągu na wpis) to kilkadziesiąt sekund.
        $entries = [];
        for ($i = 0; $i < 20000; $i++) {
            $entries[] = $i % 2 === 0
                ? ['ref' => 'B-' . $i, 'amount' => 100 + $i]
                : ['amount' => 100 + intdiv($i, 4), 'date' => '2026-01-14'];
        }
        $statement = B::statement($entries);

        $start = hrtime(true);
        $all = EntryIdentity::forStatement('7', $statement);
        $seconds = (hrtime(true) - $start) / 1e9;

        $this->assertCount(20000, array_unique(array_column($all, 'entry')));
        $this->assertSame(EntryIdentity::of('7', $statement, $statement->entries[19999]), $all[19999]['entry']);
        $this->assertLessThan(self::LARGE_STATEMENT_SECONDS, $seconds);
    }

    public function test_field_boundaries_cannot_be_shifted_to_forge_the_same_identity(): void
    {
        $a = B::statement([['ref' => 'AB']]);
        $b = B::statement([['ref' => 'B']]);

        $this->assertNotSame(EntryIdentity::of('7', $a, $a->entries[0]), EntryIdentity::of('7A', $b, $b->entries[0]));
    }

    /** Wpis z referencją (szczegół z referencją i bez niej) oraz wpis bez referencji. */
    private static function goldenStatement(): \BankImport\Reconcile\CanonicalStatement
    {
        return B::statement([
            ['ref' => 'B-1', 'amount' => 300, 'details' => [['amount' => 100, 'ref' => 'D-1'], ['amount' => 200]]],
            ['amount' => -4500, 'ntryRef' => 'N-2', 'date' => '2026-01-20', 'valueDate' => '2026-01-21'],
        ]);
    }

    public function test_2p1_identity_recipe_is_a_named_version_readable_by_the_glue(): void
    {
        $this->assertMatchesRegularExpression('/\Aentry-identity-[1-9][0-9]*\z/', EntryIdentity::RECIPE);
    }

    public function test_2p1_recipe_version_is_the_first_hashed_field_of_every_identity_kind(): void
    {
        $statement = self::goldenStatement();
        [$withReference, $withoutReference] = $statement->entries;
        $entryParts = [EntryIdentity::RECIPE, 'ref', '7', 'CHF', 'B-1'];
        $compositeParts = [EntryIdentity::RECIPE, 'composite', '7', 'CHF', '2026-01-20', '2026-01-21', -4500, 'N-2', null, 0];

        // Każdy rodzaj tożsamości zaczyna skrót od wersji przepisu, więc zmiana stałej zmienia każdą tożsamość.
        $this->assertSame(CanonicalHash::of($entryParts), EntryIdentity::of('7', $statement, $withReference));
        $this->assertSame(
            CanonicalHash::of(array_merge($entryParts, [['ref', 'D-1']])),
            EntryIdentity::of('7', $statement, $withReference, $withReference->details[0])
        );
        $this->assertSame(
            CanonicalHash::of(array_merge($entryParts, [['composite', 1]])),
            EntryIdentity::of('7', $statement, $withReference, $withReference->details[1])
        );
        $this->assertSame(CanonicalHash::of($compositeParts), EntryIdentity::of('7', $statement, $withoutReference));
    }

    public function test_2p1_identities_of_the_current_recipe_are_pinned(): void
    {
        $this->assertArrayHasKey(EntryIdentity::RECIPE, self::GOLDEN, 'nowa wersja przepisu wymaga nowego wiersza GOLDEN');
        $statement = self::goldenStatement();
        $all = EntryIdentity::forStatement('7', $statement);

        $this->assertSame(self::GOLDEN[EntryIdentity::RECIPE], [
            'entry_reference'  => $all[0]['entry'],
            'detail_reference' => $all[0]['details'][0],
            'detail_position'  => $all[0]['details'][1],
            'entry_composite'  => $all[1]['entry'],
        ]);
    }
}
