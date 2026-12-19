<?php

namespace BankImport\Tests\Unit\Reconcile;

use BankImport\Reconcile\CamtParser;
use BankImport\Reconcile\EntryIdentity;
use BankImport\Reconcile\LedgerAccount;
use BankImport\Reconcile\PriorAssignment;
use BankImport\Reconcile\ReconcileEngine;
use BankImport\Reconcile\ReconcileOutcome;
use BankImport\Reconcile\ReconcileService;
use BankImport\Reconcile\RecordedDecision;
use BankImport\Tests\Support\CamtFixtureBuilder;
use BankImport\Tests\Support\InMemoryLedger;
use BankImport\Tests\Support\MatchInputBuilder as B;
use PHPUnit\Framework\TestCase;

/**
 * Przeliczenie z zapisanymi decyzjami (docs/specs/tryb-uzgadniaj.md §30.2; 2D-3, 2D-4, §7.5):
 * tożsamość pozycji decyzji, decyzje poza zakresem, linie decyzji spoza okna dat.
 */
final class ReconcileServiceDecisionsTest extends TestCase
{
    /** Klucz pliku w zakresie (w kleju: identyfikator dowodu). */
    private const FILE = 40;
    private const OLD_RECIPE = 'entry-identity-0';

    private static function account(): LedgerAccount
    {
        return new LedgerAccount(B::ENTITY, B::ACCOUNT_ID, B::CURRENCY, CamtFixtureBuilder::IBAN, null);
    }

    private static function file(): string
    {
        return (new CamtFixtureBuilder())->statement([
            'id' => 'STMT-2026-01', 'seq' => '1', 'from' => '2026-01-01', 'to' => '2026-01-31', 'entries' => [
                ['amount' => '120.00', 'cd' => 'CRDT', 'bookingDate' => '2026-01-05', 'ref' => 'B-1'],
                ['amount' => '75.00', 'cd' => 'CRDT', 'bookingDate' => '2026-01-14', 'ref' => 'B-2'],
            ],
        ])->toXml();
    }

    /** Tożsamość wpisu numer $index pliku, policzona jak w silniku (klucz rachunku = identyfikator). */
    private static function identity(int $index): string
    {
        $statement = CamtParser::parse(self::file())->document->statements[0];
        return EntryIdentity::forStatement((string) B::ACCOUNT_ID, $statement)[$index]['entry'];
    }

    private static function decision(int $id, string $type, array $item, array $lines): RecordedDecision
    {
        return new RecordedDecision($id, $type, [$item + [
            'identity' => self::identity(0), 'recipe' => EntryIdentity::RECIPE, 'level' => 'entry',
            'file' => self::FILE, 'statementIndex' => 0, 'entryIndex' => 0, 'detailIndex' => null,
            'amountMinor' => 12000, 'currency' => B::CURRENCY, 'bookingDate' => '2026-01-05',
        ]], array_map(static fn(array $l): array => ['id' => $l[0], 'amountMinorSnapshot' => $l[1], 'operationDateSnapshot' => $l[2]], $lines));
    }

    private static function reconcile(InMemoryLedger $ledger, array $decisions): ReconcileOutcome
    {
        return ReconcileService::run(self::account(), $ledger, [self::FILE => self::file()], [], $decisions);
    }

    private static function pairs(ReconcileOutcome $outcome): array
    {
        return array_map(static fn(array $p): array => [$p['bankIdentity'], $p['ledgerLineId'], $p['state'], $p['decisionId']], $outcome->match->pairs);
    }

    public function test_recorded_decision_comes_back_confirmed_and_file_keys_are_kept(): void
    {
        $ledger = new InMemoryLedger([B::line(41, 12000, '2026-01-05'), B::line(42, 7500, '2026-01-14')]);

        $outcome = self::reconcile($ledger, [self::decision(9, 'manual_pair', [], [[41, 12000, '2026-01-05']])]);

        $this->assertSame([[self::identity(0), 41, 'confirmed', 9], [self::identity(1), 42, 'proposed', null]], self::pairs($outcome));
        $this->assertSame([self::FILE], array_column($outcome->files, 'file'), 'klucz pliku z wejścia, nie pozycja na liście');
        $this->assertSame(self::FILE, $outcome->positions->find(self::identity(1))['file']);
        $this->assertSame([9], array_map(static fn(PriorAssignment $a): int => $a->decisionId, $outcome->assignments));
        $this->assertSame([], $outcome->unplaced);
    }

    /** 2D-3: decyzja zapisana pod innym przepisem obowiązuje dalej dla tej samej pozycji. */
    public function test_2d3_decision_of_another_recipe_still_binds_the_same_position(): void
    {
        $ledger = new InMemoryLedger([B::line(41, 12000, '2026-01-05'), B::line(42, 7500, '2026-01-14')]);
        $old = self::decision(9, 'manual_pair', ['identity' => hash('sha256', 'previous recipe'), 'recipe' => self::OLD_RECIPE], [[41, 12000, '2026-01-05']]);

        $outcome = self::reconcile($ledger, [$old]);

        $this->assertSame([[self::identity(0), 41, 'confirmed', 9], [self::identity(1), 42, 'proposed', null]], self::pairs($outcome));
        $this->assertSame([], $outcome->match->conflicts);
    }

    /** 2D-3: pozycji nie da się wskazać jednoznacznie — `stale_assignment`, obie strony otwarte. */
    public function test_2d3_unresolvable_decision_gives_stale_assignment_not_a_silent_change(): void
    {
        $ledger = new InMemoryLedger([B::line(41, 12000, '2026-01-05')]);
        // Współrzędne wskazują wpis 0, ale migawka mówi o innej kwocie.
        $old = self::decision(9, 'manual_pair', ['identity' => hash('sha256', 'previous recipe'), 'recipe' => self::OLD_RECIPE, 'amountMinor' => 12500], [[41, 12000, '2026-01-05']]);

        $outcome = self::reconcile($ledger, [$old]);

        $this->assertSame([ReconcileEngine::CONFLICT_STALE_ASSIGNMENT], array_column($outcome->match->conflicts, 'type'));
        $this->assertSame([9], array_column($outcome->match->conflicts, 'decisionId'));
        $this->assertSame([41], $outcome->match->conflicts[0]['ledgerLineIds']);
        $this->assertSame([[self::identity(0), 41, 'proposed', null]], self::pairs($outcome), 'decyzja nie obowiązuje; silnik proponuje od nowa');
        $this->assertSame([9], $outcome->unplaced);
    }

    public function test_decision_outside_the_scope_keeps_its_line_taken(): void
    {
        $ledger = new InMemoryLedger([B::line(41, 12000, '2026-01-05'), B::line(43, 9900, '2026-01-20')]);
        $elsewhere = self::decision(9, 'manual_pair', ['identity' => hash('sha256', 'february entry'), 'file' => 77], [[43, 9900, '2026-01-20']]);

        $outcome = self::reconcile($ledger, [$elsewhere]);

        $this->assertSame([43], array_column($outcome->match->reconciledElsewhere, 'ledgerLineId'));
        $this->assertSame([], $outcome->match->conflicts);
        $this->assertSame([9], $outcome->unplaced);
    }

    /** §7.6: linia decyzji `manual_pair` poza oknem dat jest doczytywana; jej brak w oknie to nie usunięcie. */
    public function test_line_of_a_decision_outside_the_date_window_is_read_by_id(): void
    {
        $ledger = new InMemoryLedger([B::line(41, 12000, '2026-03-30'), B::line(42, 7500, '2026-01-14')]);
        $manual = self::decision(9, 'manual_pair', [], [[41, 12000, '2026-03-30']]);

        $outcome = self::reconcile($ledger, [$manual]);

        $this->assertSame([[self::identity(0), 41, 'confirmed', 9], [self::identity(1), 42, 'proposed', null]], self::pairs($outcome));
        $this->assertSame([], $outcome->match->conflicts);
        $this->assertSame(['linesById', '41', ''], $ledger->calls[1]);
    }

    /** Decyzja spoza zakresu z linią poza oknem nie dotyczy przeliczenia: ani konflikt, ani odczyt. */
    public function test_decision_that_does_not_concern_the_run_is_left_out(): void
    {
        $ledger = new InMemoryLedger([B::line(41, 12000, '2026-01-05'), B::line(44, 5000, '2026-06-01')]);
        $other = self::decision(9, 'manual_pair', ['identity' => hash('sha256', 'june entry'), 'file' => 77], [[44, 5000, '2026-06-01']]);

        $outcome = self::reconcile($ledger, [$other]);

        $this->assertSame([], $outcome->match->conflicts);
        $this->assertSame([], $outcome->match->reconciledElsewhere);
        $this->assertNotContains('linesById', array_column($ledger->calls, 0));
        $this->assertSame([9], array_map(static fn(PriorAssignment $a): int => $a->decisionId, $outcome->assignments), 'przełożenie podane dla każdej decyzji (R9 przy zapisie)');
    }

    /** §7.5: linia decyzji usunięta (nie ma jej także po identyfikatorze) — `stale_assignment`. */
    public function test_deleted_line_of_a_decision_gives_stale_assignment(): void
    {
        $ledger = new InMemoryLedger([B::line(42, 7500, '2026-01-14')]);

        $outcome = self::reconcile($ledger, [self::decision(9, 'manual_pair', [], [[41, 12000, '2026-01-05']])]);

        $this->assertSame([[ReconcileEngine::CONFLICT_STALE_ASSIGNMENT, 9]], array_map(static fn(array $c): array => [$c['type'], $c['decisionId']], $outcome->match->conflicts));
    }

    public function test_without_decisions_the_ledger_is_read_as_before(): void
    {
        $ledger = new InMemoryLedger([B::line(41, 12000, '2026-01-05')]);

        $outcome = self::reconcile($ledger, []);

        $this->assertSame([['lines', '2025-12-27', '2026-02-10'], ['balanceAt', '2026-01-31', '']], $ledger->calls);
        $this->assertSame([], $outcome->assignments);
    }
}
