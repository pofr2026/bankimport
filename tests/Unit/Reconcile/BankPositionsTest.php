<?php

namespace BankImport\Tests\Unit\Reconcile;

use BankImport\Reconcile\BankPositions;
use BankImport\Reconcile\EntryIdentity;
use BankImport\Reconcile\PriorAssignment;
use BankImport\Reconcile\RecordedDecision;
use BankImport\Tests\Support\MatchInputBuilder as B;
use PHPUnit\Framework\TestCase;

/**
 * Pozycje banku zakresu przeliczenia z ich współrzędnymi źródła (docs/specs/tryb-uzgadniaj.md
 * §30.2; W-5 B, N-1, 2D-3): tożsamość ↔ (plik, wyciąg, wpis, szczegół) i przełożenie zapisanej
 * decyzji na obowiązujące przypisania silnika.
 */
final class BankPositionsTest extends TestCase
{
    private const OLD_RECIPE = 'entry-identity-0';

    /** Klucz rachunku tożsamości, jak w silniku i w ReconcileService. */
    private static function key(): string
    {
        return (string) B::ACCOUNT_ID;
    }

    private static function january(): \BankImport\Reconcile\CanonicalStatement
    {
        return B::statement([
            ['amount' => 12000, 'date' => '2026-01-05', 'ref' => 'B-1'],
            ['amount' => 7500, 'date' => '2026-01-14', 'ref' => 'B-2', 'details' => [['amount' => 5000, 'ref' => 'D-1'], ['amount' => 2500]]],
        ]);
    }

    /** Pliki 40 (styczeń) i 41 (nakładający się eksport z tym samym pierwszym wpisem). */
    private static function positions(): BankPositions
    {
        $overlap = B::statement([['amount' => 12000, 'date' => '2026-01-05', 'ref' => 'B-1']], ['id' => 'STMT-OVERLAP']);
        return BankPositions::of(self::key(), B::CURRENCY, [
            ['file' => 40, 'statementIndex' => 0, 'statement' => self::january()],
            ['file' => 41, 'statementIndex' => 2, 'statement' => $overlap],
        ]);
    }

    private static function identities(): array
    {
        return EntryIdentity::forStatement(self::key(), self::january());
    }

    private static function item(array $o = []): array
    {
        return $o + [
            'identity' => self::identities()[0]['entry'], 'recipe' => EntryIdentity::RECIPE, 'level' => 'entry',
            'file' => 40, 'statementIndex' => 0, 'entryIndex' => 0, 'detailIndex' => null,
            'amountMinor' => 12000, 'currency' => B::CURRENCY, 'bookingDate' => '2026-01-05', 'detailHash' => null,
        ];
    }

    private static function decision(array $items, string $type = 'accept', array $lines = [[41, 12000, '2026-01-05']]): RecordedDecision
    {
        return new RecordedDecision(9, $type, $items, array_map(
            static fn(array $l): array => ['id' => $l[0], 'amountMinorSnapshot' => $l[1], 'operationDateSnapshot' => $l[2]],
            $lines
        ));
    }

    public function test_every_entry_and_every_batch_detail_has_coordinates(): void
    {
        $positions = self::positions();
        $ids = self::identities();

        $this->assertSame(
            ['identity' => $ids[0]['entry'], 'level' => 'entry', 'file' => 40, 'statementIndex' => 0, 'entryIndex' => 0, 'detailIndex' => null,
                'amountMinor' => 12000, 'currency' => 'CHF', 'bookingDate' => '2026-01-05', 'detailHash' => null],
            $positions->find($ids[0]['entry'])
        );
        $this->assertSame(
            ['identity' => $ids[1]['details'][1], 'level' => 'detail', 'file' => 40, 'statementIndex' => 0, 'entryIndex' => 1, 'detailIndex' => 1,
                'amountMinor' => 2500, 'currency' => 'CHF', 'bookingDate' => '2026-01-14',
                'detailHash' => BankPositions::detailHash(self::january()->entries[1]->details[1])],
            $positions->find($ids[1]['details'][1])
        );
        $this->assertSame($ids[1]['entry'], $positions->at(40, 0, 1, null)['identity']);
        $this->assertNull($positions->find(str_repeat('0', 64)));
        $this->assertNull($positions->at(40, 0, 7, null));
    }

    public function test_same_entry_in_an_overlapping_export_keeps_the_coordinates_of_the_first_file(): void
    {
        $positions = self::positions();
        $identity = self::identities()[0]['entry'];

        $this->assertSame([40, 0, 0], [$positions->find($identity)['file'], $positions->find($identity)['statementIndex'], $positions->find($identity)['entryIndex']]);
        $this->assertSame($identity, $positions->at(41, 2, 0, null)['identity'], 'obie pary współrzędnych wskazują jedną pozycję');
    }

    public function test_detail_of_an_entry_with_a_single_detail_is_not_a_position(): void
    {
        // Silnik traktuje wpis z jednym szczegółem jak wpis bez paczki (§9.2): szczegół nie jest pozycją.
        $statement = B::statement([['amount' => 3000, 'date' => '2026-01-20', 'details' => [['amount' => 3000, 'ref' => 'D-9']]]]);
        $positions = BankPositions::of(self::key(), B::CURRENCY, [['file' => 1, 'statementIndex' => 0, 'statement' => $statement]]);

        $this->assertNull($positions->at(1, 0, 0, 0));
        $this->assertNotNull($positions->at(1, 0, 0, null));
    }

    public function test_decision_of_the_current_recipe_keeps_its_identity(): void
    {
        $translated = self::positions()->translate(self::decision([self::item()]));

        $this->assertTrue($translated['inScope']);
        $this->assertCount(1, $translated['assignments']);
        $assignment = $translated['assignments'][0];
        $this->assertSame([9, 'accept', self::identities()[0]['entry'], true], [$assignment->decisionId, $assignment->type, $assignment->bankIdentity, $assignment->resolved]);
        $this->assertSame([41], $assignment->ledgerLineIds());
    }

    /** 2D-3: zapisane pod innym przepisem, odnalezione po współrzędnych, z bieżącą tożsamością. */
    public function test_2d3_decision_of_another_recipe_is_found_by_its_coordinates(): void
    {
        $old = hash('sha256', 'identity under the previous recipe');
        $items = [
            self::item(['identity' => $old, 'recipe' => self::OLD_RECIPE]),
        ];
        $batch = self::item([
            'identity' => hash('sha256', 'old detail'), 'recipe' => self::OLD_RECIPE, 'level' => 'detail',
            'entryIndex' => 1, 'detailIndex' => 0, 'amountMinor' => 5000, 'bookingDate' => '2026-01-14',
            'detailHash' => BankPositions::detailHash(self::january()->entries[1]->details[0]),
        ]);

        $entry = self::positions()->translate(self::decision($items));
        $detail = self::positions()->translate(self::decision([$batch], 'manual_pair', [[42, 5000, '2026-01-14']]));

        $this->assertSame([self::identities()[0]['entry'], true], [$entry['assignments'][0]->bankIdentity, $entry['assignments'][0]->resolved]);
        $this->assertSame([self::identities()[1]['details'][0], true], [$detail['assignments'][0]->bankIdentity, $detail['assignments'][0]->resolved]);
    }

    /** 2D-3: pozycja pod współrzędnymi ma inną migawkę — decyzja nierozstrzygnięta, nie cicha zmiana. */
    public function test_2d3_coordinates_with_another_bank_snapshot_leave_the_decision_unresolved(): void
    {
        $positions = self::positions();
        foreach (['amountMinor' => 12001, 'currency' => 'EUR', 'bookingDate' => '2026-01-06'] as $field => $value) {
            $item = self::item(['identity' => hash('sha256', 'old'), 'recipe' => self::OLD_RECIPE, $field => $value]);

            $translated = $positions->translate(self::decision([$item]));

            $this->assertTrue($translated['inScope'], $field);
            $this->assertFalse($translated['assignments'][0]->resolved, $field);
        }
    }

    /** 2D-3: dwie pozycje decyzji wskazujące jedną bieżącą tożsamość. */
    public function test_2d3_two_items_landing_on_one_position_leave_the_decision_unresolved(): void
    {
        $first = self::item(['identity' => hash('sha256', 'old-a'), 'recipe' => self::OLD_RECIPE]);
        $second = self::item(['identity' => hash('sha256', 'old-b'), 'recipe' => self::OLD_RECIPE, 'file' => 41, 'statementIndex' => 2]);

        $translated = self::positions()->translate(self::decision([$first, $second], 'manual_group', [[41, 24000, '2026-01-05']]));

        $this->assertSame([false, false], array_map(static fn(PriorAssignment $a): bool => $a->resolved, $translated['assignments']));
    }

    public function test_decision_of_another_recipe_outside_the_scope_keeps_its_old_identity(): void
    {
        $old = hash('sha256', 'old');
        $translated = self::positions()->translate(self::decision([self::item(['identity' => $old, 'recipe' => self::OLD_RECIPE, 'file' => 77])]));

        $this->assertFalse($translated['inScope']);
        $this->assertSame([$old, true], [$translated['assignments'][0]->bankIdentity, $translated['assignments'][0]->resolved]);
    }

    public function test_decision_of_the_current_recipe_outside_the_scope_is_not_in_scope(): void
    {
        $translated = self::positions()->translate(self::decision([self::item(['identity' => hash('sha256', 'elsewhere'), 'file' => 77])]));

        $this->assertFalse($translated['inScope']);
    }

    /**
     * Szczegół paczki pod tą samą pozycją, ale o innej treści (np. inne awizo camt.054 dopięte w innej
     * kolejności, paczka równych kwot): decyzja nierozstrzygnięta przy każdym przepisie.
     */
    public function test_detail_with_other_content_at_the_same_place_leaves_the_decision_unresolved(): void
    {
        $ids = self::identities();
        $foreign = BankPositions::detailHash(B::detail(['amount' => 5000, 'ref' => 'D-OTHER-PAYER']));
        foreach ([EntryIdentity::RECIPE => $ids[1]['details'][0], self::OLD_RECIPE => hash('sha256', 'old detail')] as $recipe => $identity) {
            $item = self::item([
                'identity' => $identity, 'recipe' => $recipe, 'level' => 'detail', 'entryIndex' => 1, 'detailIndex' => 0,
                'amountMinor' => 5000, 'bookingDate' => '2026-01-14', 'detailHash' => $foreign,
            ]);

            $translated = self::positions()->translate(self::decision([$item], 'manual_pair', [[42, 5000, '2026-01-14']]));

            $this->assertTrue($translated['inScope'], $recipe);
            $this->assertFalse($translated['assignments'][0]->resolved, $recipe);
        }
    }

    /**
     * Gate 2 (G2D-1): ta sama reguła co w silniku — szczegóły paczki wykluczonej (niezaksięgowanej,
     * w innej walucie, o kwocie zerowej) nie są pozycjami; sam wpis jest (silnik go wyklucza z powodem).
     */
    public function test_details_of_an_excluded_batch_are_not_positions(): void
    {
        $details = [['amount' => 5000, 'ref' => 'D-1'], ['amount' => 2500, 'ref' => 'D-2']];
        $statement = B::statement([
            ['amount' => 7500, 'date' => '2026-01-14', 'status' => 'PDNG', 'details' => $details],
            ['amount' => 7500, 'date' => '2026-01-15', 'currency' => 'EUR', 'details' => $details],
            ['amount' => 7500, 'date' => '2026-01-16', 'details' => $details],
        ]);
        $positions = BankPositions::of(self::key(), B::CURRENCY, [['file' => 1, 'statementIndex' => 0, 'statement' => $statement]]);

        foreach ([0, 1] as $excluded) {
            $this->assertNotNull($positions->at(1, 0, $excluded, null), 'entry ' . $excluded);
            $this->assertNull($positions->at(1, 0, $excluded, 0), 'detail of excluded entry ' . $excluded);
        }
        $this->assertNotNull($positions->at(1, 0, 2, 0));
    }

    /** @dataProvider malformedDecisions */
    public function test_recorded_decision_refuses_a_malformed_shape(string $type, array $items, array $lines): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new RecordedDecision(1, $type, $items, $lines);
    }

    public static function malformedDecisions(): array
    {
        $line = [['id' => 41, 'amountMinorSnapshot' => 100, 'operationDateSnapshot' => '2026-01-05']];
        return [
            'unknown type'       => ['revoke', [self::item()], $line],
            'no bank item'       => ['accept', [], $line],
            'item without date'  => ['accept', [self::item(['bookingDate' => 'x'])], $line],
            'item level unknown' => ['accept', [self::item(['level' => 'file'])], $line],
            'detail without idx' => ['accept', [self::item(['level' => 'detail', 'detailHash' => 'x'])], $line],
            'detail without hash'=> ['accept', [self::item(['level' => 'detail', 'detailIndex' => 0])], $line],
            'entry with idx'     => ['accept', [self::item(['detailIndex' => 0])], $line],
            'amount not int'     => ['accept', [self::item(['amountMinor' => '12000'])], $line],
            'line snapshot'      => ['accept', [self::item()], [['id' => 41]]],
        ];
    }
}
