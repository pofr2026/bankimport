<?php

namespace BankImport\Tests\Integration;

use BankImport\AccountModeStore;
use BankImport\DecisionRegister;
use BankImport\DolibarrLedger;
use BankImport\EvidenceRegistry;
use BankImport\ReconcileScreen;
use BankImport\Reconcile\AccountModePolicy;
use BankImport\Reconcile\CamtParser;
use BankImport\Reconcile\DecisionHistory;
use BankImport\Reconcile\EntryIdentity;
use BankImport\Reconcile\ManualDecisionValidator;
use BankImport\Reconcile\ReconcileEngine;
use BankImport\Reconcile\ReconcileOutcome;
use BankImport\TimeBudget;
use BankImport\Tests\Support\CamtFixtureBuilder;
use BankImport\Tests\Support\Integration\AccountModeFixture;
use BankImport\Tests\Support\Integration\FinancialSnapshot;
use BankImport\Tests\Support\Integration\HarnessFixtures;
use BankImport\Tests\Support\Integration\LedgerFixture;
use PHPUnit\Framework\TestCase;

/**
 * Przyrost 2D na jednorazowym Dolibarrze (docs/specs/tryb-uzgadniaj.md §7.6, §30; UZG-61, UZG-62,
 * kryteria 2D-1…2D-6): decyzje tylko dopisywane, cofnięcie, unieważnienie wyzwalaczem i przy
 * nieaktualnej migawce, decyzje innego przepisu tożsamości, kontrola przy zapisie, równoczesne
 * decyzje. Wszystkie rachunki, numery i kwoty fikcyjne.
 */
final class DecisionRegisterTest extends TestCase
{
    /** Przepis tożsamości, pod którym „zapisała” decyzje poprzednia wersja modułu (2D-3). */
    private const PREVIOUS_RECIPE = 'entry-identity-0';

    /** Tabele modułu, których rejestr decyzji nie zmienia (2D-6). */
    private const OTHER_MODULE_TABLES = [
        'bankimport_statement', 'bankimport_line_ref', AccountModeStore::TABLE, AccountModeStore::LOG_TABLE,
        EvidenceRegistry::EVIDENCE_TABLE, EvidenceRegistry::SOURCE_TABLE, EvidenceRegistry::HEADER_TABLE,
    ];

    /** Sekundy czekania na blokadę wiersza rachunku w teście blokady (2D-5). */
    private const LOCK_WAIT_SECONDS = 1;
    /** Liczba rund wyścigu dwóch procesów (2D-5) i sekundy czekania na wynik każdego z nich. */
    private const RACE_ROUNDS = 4;
    private const RACE_TIMEOUT_SECONDS = 30;
    /** Mikrosekundy na start obu procesów przed sygnałem startu i odstęp sprawdzania ich wyników. */
    private const RACE_SETTLE_MICROSECONDS = 500000;
    private const RACE_POLL_MICROSECONDS = 50000;

    private static function register(): DecisionRegister
    {
        global $db;
        return new DecisionRegister($db);
    }

    /**
     * Rachunek w trybie `reconcile` z wczytanym wyciągiem stycznia (wpisy według $entries) i liniami
     * Dolibarra (kwota => data).
     *
     * @param list<array{0: string, 1: string, 2?: string}> $entries kwota ze znakiem, data księgowania, status (BOOK)
     * @param list<array{0: string, 1: string}> $lines   kwota ze znakiem, data operacji
     * @return array{account: int, evidence: int, identities: list<string>, lines: list<int>, content: string}
     */
    private static function scenario(array $entries, array $lines): array
    {
        global $db, $user;
        $account = LedgerFixture::reconcileAccount($db, $user);
        $opening = '1000.00';
        $built = [];
        foreach ($entries as $i => $entry) {
            [$amount, $date] = $entry;
            $negative = $amount[0] === '-';
            $built[] = ['amount' => ltrim($amount, '-'), 'cd' => $negative ? 'DBIT' : 'CRDT', 'bookingDate' => $date, 'ref' => 'D2-' . $account . '-' . $i,
                'status' => $entry[2] ?? 'BOOK'];
        }
        $content = (new CamtFixtureBuilder())->messageId('MSG-2D-' . $account)->statement([
            'id' => 'STMT-2D-' . $account, 'seq' => '1', 'from' => '2026-01-01', 'to' => '2026-01-31',
            'currency' => LedgerFixture::currency($db, $account), 'opening' => $opening, 'entries' => $built,
        ])->toXml();
        $ingest = (new EvidenceRegistry($db))->ingest($account, $content, EvidenceRegistry::CHANNEL_UPLOAD, $user);
        self::assertNull($ingest['refusal']);
        $statement = CamtParser::parse($content)->document->statements[0];
        $identities = array_column(EntryIdentity::forStatement((string) $account, $statement), 'entry');
        $ids = [];
        foreach ($lines as [$amount, $date]) {
            $ids[] = LedgerFixture::line($db, $user, $account, $date, $amount);
        }
        return ['account' => $account, 'evidence' => $ingest['evidence'], 'identities' => $identities, 'lines' => $ids, 'content' => $content];
    }

    private static function record(array $s, string $type, array $identities, array $lines, string $note = ''): array
    {
        global $user;
        return self::register()->record($s['account'], [$s['evidence']], $type, $identities, $lines, $note, $user);
    }

    private static function outcome(array $s): ReconcileOutcome
    {
        $outcome = self::register()->result($s['account'], [$s['evidence']]);
        self::assertSame(ReconcileOutcome::STATUS_COMPUTED, $outcome->status, (string) $outcome->refusal);
        return $outcome;
    }

    /** @return list<array{0: string, 1: int, 2: string, 3: ?int}> tożsamość, linia, stan, decyzja */
    private static function pairs(ReconcileOutcome $outcome): array
    {
        return array_map(static fn(array $p): array => [$p['bankIdentity'], $p['ledgerLineId'], $p['state'], $p['decisionId']], $outcome->match->pairs);
    }

    /** @return list<array<string, string|null>> */
    private static function rows(string $table, string $where): array
    {
        global $db;
        $resql = $db->query('SELECT * FROM ' . MAIN_DB_PREFIX . $table . ' WHERE ' . $where . ' ORDER BY rowid');
        self::assertNotFalse($resql, (string) $db->lasterror());
        $rows = [];
        while ($row = $db->fetch_array($resql)) {
            $rows[] = array_filter($row, 'is_string', ARRAY_FILTER_USE_KEY);
        }
        return $rows;
    }

    private static function decisionRows(int $account): array
    {
        return self::rows(DecisionRegister::DECISION_TABLE, 'fk_account = ' . $account);
    }

    private static function decisionTables(): array
    {
        global $db;
        return FinancialSnapshot::tableChecksums($db, DecisionRegister::TABLES);
    }

    private static function query(string $sql): void
    {
        global $db;
        self::assertNotFalse($db->query($sql), (string) $db->lasterror());
    }

    /** Usuwa linię API rdzenia (jak ekran linii): AccountLine::delete() wywołuje BANKACCOUNTLINE_DELETE. */
    private static function deleteLine(int $lineId): void
    {
        global $db, $user;
        require_once DOL_DOCUMENT_ROOT . '/compta/bank/class/account.class.php';
        $line = new \AccountLine($db);
        self::assertSame(1, $line->fetch($lineId));
        self::assertGreaterThan(0, $line->delete($user), (string) $line->error);
        self::assertSame([], self::rows('bank', 'rowid = ' . $lineId), 'the line is gone');
    }

    /** UZG-61, 2D-1: decyzje tylko dopisywane, cofnięcie to nowy wiersz, stan na dowolną chwilę z historii. */
    public function test_2d1_decisions_are_appended_and_a_revocation_is_a_new_row(): void
    {
        $s = self::scenario([['120.00', '2026-01-05']], [['120.00', '2026-01-05']]);
        [$identity] = $s['identities'];
        [$line] = $s['lines'];
        $this->assertSame([[$identity, $line, ReconcileEngine::STATE_PROPOSED, null]], self::pairs(self::outcome($s)));

        $accepted = self::record($s, 'accept', [$identity], [$line]);

        $this->assertNull($accepted['refusal'], implode(',', $accepted['errors']));
        $decision = $accepted['decision'];
        $this->assertSame([[$identity, $line, ReconcileEngine::STATE_CONFIRMED, $decision]], self::pairs(self::outcome($s)));
        $bank = self::rows(DecisionRegister::BANK_TABLE, 'fk_decision = ' . $decision);
        $this->assertSame(
            [$identity, EntryIdentity::RECIPE, 'entry', (string) $s['evidence'], '0', '0', null, '12000', '2026-01-05', null],
            [$bank[0]['identity'], $bank[0]['identity_recipe'], $bank[0]['level'], $bank[0]['fk_evidence'], $bank[0]['statement_index'],
                $bank[0]['entry_index'], $bank[0]['detail_index'], $bank[0]['amount_minor'], $bank[0]['booking_date'], $bank[0]['detail_hash']]
        );
        $lineRows = self::rows(DecisionRegister::LINE_TABLE, 'fk_decision = ' . $decision);
        $this->assertSame([(string) $line, '12000', '2026-01-05'], [$lineRows[0]['fk_bank'], $lineRows[0]['amount_minor_snapshot'], $lineRows[0]['dateo_snapshot']]);
        $before = self::decisionRows($s['account']);

        global $user;
        $revoked = self::register()->revoke($s['account'], $decision, 'pomyłka', $user);

        $this->assertNull($revoked['refusal']);
        $after = self::decisionRows($s['account']);
        $this->assertSame($before[0], $after[0], 'the decision row is unchanged');
        $this->assertCount(2, $after);
        $this->assertSame([DecisionHistory::TYPE_REVOKE, (string) $decision, 'pomyłka'], [$after[1]['decision_type'], $after[1]['fk_decision_revoked'], $after[1]['note']]);
        $this->assertCount(1, self::rows(DecisionRegister::BANK_TABLE, 'fk_decision = ' . $decision), 'the bank side stays in the history');
        $this->assertSame([[$identity, $line, ReconcileEngine::STATE_PROPOSED, null]], self::pairs(self::outcome($s)));
        $this->assertSame(DecisionHistory::REFUSED_ALREADY_ENDED, self::register()->revoke($s['account'], $decision, '', $user)['refusal']);
        $this->assertSame(DecisionHistory::REFUSED_NOT_PRIMARY, self::register()->revoke($s['account'], $revoked['decision'], '', $user)['refusal']);

        // Stan na dowolną chwilę: chwile zapisu ustawione wprost na odległe dni (jeden przebieg trwa sekundy).
        self::query('UPDATE ' . MAIN_DB_PREFIX . DecisionRegister::DECISION_TABLE . " SET date_decision = '2026-02-01 10:00:00' WHERE rowid = " . $decision);
        self::query('UPDATE ' . MAIN_DB_PREFIX . DecisionRegister::DECISION_TABLE . " SET date_decision = '2026-02-02 10:00:00' WHERE rowid = " . $revoked['decision']);
        $at = static fn(?string $moment): array => array_map(static fn($d): int => $d->decisionId, self::register()->effective($s['account'], $moment));
        $this->assertSame([], $at('2026-01-31 12:00:00'));
        $this->assertSame([$decision], $at('2026-02-01 12:00:00'));
        $this->assertSame([], $at('2026-02-02 12:00:00'));
        $this->assertSame([], $at(null));
        $this->assertSame([$decision, $revoked['decision']], array_column(self::register()->history($s['account']), 'id'));
    }

    /** UZG-62, 2D-2: usunięcie linii w Dolibarrze dopisuje unieważnienie decyzji z tą linią. */
    public function test_2d2_deleting_a_line_invalidates_its_decision(): void
    {
        $s = self::scenario([['75.00', '2026-01-14']], [['75.00', '2026-01-14'], ['10.00', '2026-01-20']]);
        $decision = self::record($s, 'manual_pair', [$s['identities'][0]], [$s['lines'][0]])['decision'];
        $this->assertNotNull($decision);
        $untouched = self::decisionRows($s['account']);

        self::deleteLine($s['lines'][1]);
        $this->assertSame($untouched, self::decisionRows($s['account']), 'a line without decisions changes nothing');

        self::deleteLine($s['lines'][0]);

        $rows = self::decisionRows($s['account']);
        $this->assertCount(2, $rows);
        $this->assertSame([DecisionHistory::TYPE_INVALIDATE, (string) $decision, DecisionHistory::REASON_LINE_DELETED],
            [$rows[1]['decision_type'], $rows[1]['fk_decision_revoked'], $rows[1]['reason']]);
        $this->assertSame([], self::register()->effective($s['account']));
        $outcome = self::outcome($s);
        $this->assertSame([], $outcome->match->conflicts, 'ended, so not stale');
        $this->assertSame([$s['identities'][0]], array_column($outcome->match->missingInLedger, 'bankIdentity'));
    }

    /** 2D-2: usunięcie linii nie zależy od modułu — przy błędzie rejestru linia i tak znika. */
    public function test_2d2_deletion_succeeds_even_when_the_register_fails(): void
    {
        global $db;
        $s = self::scenario([['75.00', '2026-01-14'], ['30.00', '2026-01-16']], [['75.00', '2026-01-14'], ['30.00', '2026-01-16']]);
        $decision = self::record($s, 'manual_pair', [$s['identities'][0]], [$s['lines'][0]])['decision'];
        $table = MAIN_DB_PREFIX . DecisionRegister::DECISION_TABLE;
        self::query('RENAME TABLE ' . $table . ' TO ' . $table . '_hidden');
        try {
            self::deleteLine($s['lines'][0]);
        } finally {
            self::query('RENAME TABLE ' . $table . '_hidden TO ' . $table);
        }
        $this->assertSame(0, (int) $db->transaction_opened, 'the core transaction ended normally');

        // Unieważnienia nie ma, ale przeliczenie widzi brak linii, a najbliższy zapis je dopisuje.
        $conflicts = self::outcome($s)->match->conflicts;
        $this->assertSame([[ReconcileEngine::CONFLICT_STALE_ASSIGNMENT, ReconcileEngine::STALE_LEDGER_LINE, $decision]],
            array_map(static fn(array $c): array => [$c['type'], $c['attribute'], $c['decisionId']], $conflicts));
        $next = self::record($s, 'accept', [$s['identities'][1]], [$s['lines'][1]]);
        $this->assertNull($next['refusal']);
        $this->assertSame([$decision], $next['invalidated']);
        $rows = self::decisionRows($s['account']);
        $this->assertSame([DecisionHistory::TYPE_INVALIDATE, (string) $decision, DecisionHistory::REASON_STALE],
            [$rows[1]['decision_type'], $rows[1]['fk_decision_revoked'], $rows[1]['reason']]);
    }

    /**
     * §7.4, §30.3: zmieniona linia (rdzeń zmienia ją bez wyzwalacza) — wynik pokazuje `stale_assignment`
     * bez zapisu; najbliższy zapis unieważnia decyzję, a nowa decyzja może wziąć tę linię.
     */
    public function test_changed_line_makes_the_decision_stale_and_the_next_write_ends_it(): void
    {
        $s = self::scenario([['120.00', '2026-01-05'], ['125.00', '2026-01-06']], [['120.00', '2026-01-05']]);
        [$first, $second] = $s['identities'];
        [$line] = $s['lines'];
        $decision = self::record($s, 'accept', [$first], [$line])['decision'];
        global $db;
        LedgerFixture::setAmount($db, $line, '125.00');
        $tables = self::decisionTables();

        $stale = self::outcome($s);

        $this->assertSame([[ReconcileEngine::CONFLICT_STALE_ASSIGNMENT, ReconcileEngine::STALE_LEDGER_LINE, $decision]],
            array_map(static fn(array $c): array => [$c['type'], $c['attribute'], $c['decisionId']], $stale->match->conflicts));
        $this->assertSame($tables, self::decisionTables(), 'reading writes nothing');

        $taken = self::record($s, 'manual_pair', [$second], [$line]);

        $this->assertNull($taken['refusal'], implode(',', $taken['errors']));
        $this->assertSame([$decision], $taken['invalidated'], 'the stale decision does not block its line');
        $this->assertSame([[$second, $line, ReconcileEngine::STATE_CONFIRMED, $taken['decision']]], self::pairs(self::outcome($s)));
    }

    /**
     * 2D-3 (N-1): decyzje zapisane pod innym przepisem tożsamości są odnajdywane przez współrzędne
     * i obowiązują dla tych samych pozycji; pozycja, której nie da się wskazać jednoznacznie, daje
     * `stale_assignment`. „Poprzedni przepis” to wiersze decyzji przepisane na inną wersję i tożsamość
     * (stała RECIPE w kodzie jest jedna; dla rejestru to ta sama sytuacja: wersja zapisana ≠ bieżąca).
     */
    public function test_2d3_decisions_of_another_recipe_are_found_by_their_coordinates(): void
    {
        $s = self::scenario([['120.00', '2026-01-05'], ['75.00', '2026-01-14']], [['120.00', '2026-01-05'], ['75.00', '2026-01-14']]);
        [$first, $second] = $s['identities'];
        $kept = self::record($s, 'manual_pair', [$first], [$s['lines'][0]])['decision'];
        $broken = self::record($s, 'manual_pair', [$second], [$s['lines'][1]])['decision'];
        $bank = MAIN_DB_PREFIX . DecisionRegister::BANK_TABLE;
        self::query('UPDATE ' . $bank . " SET identity_recipe = '" . self::PREVIOUS_RECIPE . "', identity = SHA2(CONCAT('previous', rowid), 256)"
            . ' WHERE fk_decision IN (' . $kept . ', ' . $broken . ')');
        // Druga decyzja: współrzędne wskazują wpis, którego migawka się nie zgadza (np. inny odczyt pliku).
        self::query('UPDATE ' . $bank . ' SET amount_minor = 7501 WHERE fk_decision = ' . $broken);

        $outcome = self::outcome($s);

        $this->assertSame([[$first, $s['lines'][0], ReconcileEngine::STATE_CONFIRMED, $kept], [$second, $s['lines'][1], ReconcileEngine::STATE_PROPOSED, null]], self::pairs($outcome));
        $this->assertSame([[ReconcileEngine::CONFLICT_STALE_ASSIGNMENT, null, $broken]],
            array_map(static fn(array $c): array => [$c['type'], $c['attribute'], $c['decisionId']], $outcome->match->conflicts));

        // Wiążąca decyzja przy decyzji innego przepisu, której nie da się umieścić w zakresie: odmowa (R9 nie do sprawdzenia).
        $refused = self::record($s, 'manual_pair', [$second], [$s['lines'][1]]);
        $this->assertSame(DecisionRegister::REFUSED_RECIPE_OUTDATED, $refused['refusal']);
        global $user;
        $this->assertNull(self::register()->revoke($s['account'], $broken, '', $user)['refusal']);
        $this->assertNull(self::record($s, 'manual_pair', [$second], [$s['lines'][1]])['refusal']);
    }

    /** 2D-4: każda decyzja przechodzi przez walidator i ponowne przeliczenie; odmowa niczego nie zapisuje. */
    public function test_2d4_each_decision_is_checked_against_a_fresh_run(): void
    {
        $s = self::scenario(
            [['120.00', '2026-01-05'], ['100.00', '2026-01-08'], ['50.00', '2026-01-10'], ['-20.00', '2026-01-12']],
            [['120.00', '2026-01-05'], ['60.00', '2026-01-08'], ['40.00', '2026-01-08'], ['55.00', '2026-01-10'], ['100.00', '2026-03-20']]
        );
        [$e120, $e100, $e50, $e20] = $s['identities'];
        [$l120, $l60, $l40, $l55, $l100late] = $s['lines'];
        global $db;
        $other = self::scenario([['9.00', '2026-01-05']], [['9.00', '2026-01-05']]);
        $tables = self::decisionTables();
        $refusals = [
            'not proposed'   => [['accept', [$e100], [$l100late]], [DecisionRegister::ERROR_PROPOSAL_NOT_CURRENT]],
            'amount'         => [['manual_pair', [$e50], [$l55]], [ManualDecisionValidator::ERROR_AMOUNT_MISMATCH]],
            'sign'           => [['manual_pair', [$e20], [$l55]], [ManualDecisionValidator::ERROR_SIGN_MISMATCH, ManualDecisionValidator::ERROR_AMOUNT_MISMATCH]],
            'group sum'      => [['manual_group', [$e120], [$l60, $l40]], [ManualDecisionValidator::ERROR_SUM_MISMATCH]],
            'unknown bank'   => [['manual_pair', [str_repeat('a', 64)], [$l55]], [DecisionRegister::ERROR_UNKNOWN_BANK_ITEM]],
            'foreign line'   => [['manual_pair', [$e50], [$other['lines'][0]]], [DecisionRegister::ERROR_UNKNOWN_LEDGER_LINE]],
            'cardinality'    => [['manual_pair', [$e50, $e100], [$l55]], [ManualDecisionValidator::ERROR_INVALID_CARDINALITY]],
            'same line twice'=> [['manual_group', [$e100], [$l60, $l60, $l40]], [ManualDecisionValidator::ERROR_INVALID_CARDINALITY]],
        ];
        foreach ($refusals as $case => [[$type, $identities, $lines], $errors]) {
            $result = self::record($s, $type, $identities, $lines);
            $this->assertSame([DecisionRegister::REFUSED_INVALID, $errors], [$result['refusal'], $result['errors']], $case);
        }
        $this->assertSame(DecisionRegister::REFUSED_NOTE_REQUIRED, self::record($s, 'explained', [$e50], [], '  ')['refusal']);
        $this->assertSame(DecisionRegister::REFUSED_NOTE_TOO_LONG, self::record($s, 'explained', [$e50], [], str_repeat('x', DecisionRegister::NOTE_MAX_LENGTH + 1))['refusal']);
        $this->assertSame(DecisionRegister::REFUSED_UNKNOWN_TYPE, self::record($s, 'revoke', [$e50], [$l55])['refusal']);
        $this->assertSame($tables, self::decisionTables(), 'refusals write nothing');

        $this->assertNull(self::record($s, 'accept', [$e120], [$l120])['refusal']);
        $this->assertNull(self::record($s, 'manual_group', [$e100], [$l60, $l40])['refusal']);
        $this->assertNull(self::record($s, 'explained', [$e50], [], 'do wyjaśnienia z bankiem')['refusal']);

        $outcome = self::outcome($s);
        $this->assertSame([[$e120, $l120, 'confirmed'], [$e100, $l60, 'confirmed'], [$e100, $l40, 'confirmed']],
            array_map(static fn(array $p): array => [$p['bankIdentity'], $p['ledgerLineId'], $p['state']], $outcome->match->pairs));
        $explained = array_values(array_filter($outcome->match->missingInLedger, static fn(array $m): bool => $m['bankIdentity'] === $e50));
        $this->assertSame([ReconcileEngine::FLAG_EXPLAINED], $explained[0]['flags']);

        // Pozycja wykluczona przez silnik (wpis niezaksięgowany) nie może być stroną decyzji (G2D-1).
        $pending = self::scenario([['33.00', '2026-01-05', 'PDNG'], ['12.00', '2026-01-06']], [['33.00', '2026-01-05']]);
        $this->assertSame([DecisionRegister::ERROR_EXCLUDED_BANK_ITEM], self::record($pending, 'explained', [$pending['identities'][0]], [], 'czeka na księgowanie')['errors']);
        $this->assertSame([DecisionRegister::ERROR_EXCLUDED_BANK_ITEM], self::record($pending, 'manual_pair', [$pending['identities'][0]], [$pending['lines'][0]])['errors']);

        // Propozycja, która przestała być aktualna (linia zmieniona po wyświetleniu), jest odrzucana.
        $late = self::scenario([['33.00', '2026-01-05']], [['33.00', '2026-01-05']]);
        LedgerFixture::setAmount($db, $late['lines'][0], '34.00');
        $this->assertSame([ManualDecisionValidator::ERROR_AMOUNT_MISMATCH], self::record($late, 'accept', [$late['identities'][0]], [$late['lines'][0]])['errors']);
    }

    /**
     * R2-B3 (a) (§15): dwie linie o tej samej kwocie i jeden wpis — grupa niejednoznaczna; po decyzji
     * ręcznej pozostała linia jest w brakach. `reject` jednej kandydatki rozstrzyga niejednoznaczność.
     */
    public function test_r2b3_ambiguity_is_settled_only_by_a_person(): void
    {
        $s = self::scenario([['80.00', '2026-01-15']], [['80.00', '2026-01-14'], ['80.00', '2026-01-16']]);
        [$entry] = $s['identities'];
        [$a, $b] = $s['lines'];
        $this->assertSame([], self::outcome($s)->match->pairs);
        $this->assertSame([[$entry]], array_column(self::outcome($s)->match->ambiguous, 'bankIdentities'));

        $rejected = self::record($s, 'reject', [$entry], [$a]);

        $this->assertNull($rejected['refusal'], implode(',', $rejected['errors']));
        $this->assertSame([[$entry, $b, 'proposed', null]], self::pairs(self::outcome($s)));
        $this->assertSame([$a], array_column(self::outcome($s)->match->missingInStatement, 'ledgerLineId'));
        $this->assertSame([DecisionRegister::ERROR_PROPOSAL_NOT_CURRENT], self::record($s, 'reject', [$entry], [$a])['errors'], 'nothing to reject any more');

        $manual = self::scenario([['80.00', '2026-01-15']], [['80.00', '2026-01-14'], ['80.00', '2026-01-16']]);
        $this->assertNull(self::record($manual, 'manual_pair', [$manual['identities'][0]], [$manual['lines'][0]])['refusal']);
        $this->assertSame([[$manual['identities'][0], $manual['lines'][0], 'confirmed']],
            array_map(static fn(array $p): array => [$p['bankIdentity'], $p['ledgerLineId'], $p['state']], self::outcome($manual)->match->pairs));
        $this->assertSame([$manual['lines'][1]], array_column(self::outcome($manual)->match->missingInStatement, 'ledgerLineId'), 'the remaining line is missing in the statement');
    }

    /** 2D-5 (R9): po zapisie jednej decyzji druga, sięgająca po tę samą linię albo pozycję, jest odrzucana. */
    public function test_2d5_a_second_decision_on_the_same_line_or_position_is_refused(): void
    {
        $s = self::scenario([['45.00', '2026-01-09'], ['45.00', '2026-01-19']], [['45.00', '2026-01-09'], ['45.00', '2026-01-19']]);
        [$e1, $e2] = $s['identities'];
        [$l1, $l2] = $s['lines'];
        $this->assertNull(self::record($s, 'manual_pair', [$e1], [$l1])['refusal']);

        $this->assertSame([ManualDecisionValidator::ERROR_COMPETING_ASSIGNMENT], self::record($s, 'manual_pair', [$e2], [$l1])['errors'], 'same line');
        $this->assertSame([ManualDecisionValidator::ERROR_COMPETING_ASSIGNMENT], self::record($s, 'manual_pair', [$e1], [$l2])['errors'], 'same position');
        $this->assertCount(1, self::decisionRows($s['account']));
    }

    /** 2D-5: zapis czeka na blokadę wiersza rachunku, zanim cokolwiek przeczyta albo zapisze. */
    public function test_2d5_a_write_waits_for_the_account_lock(): void
    {
        global $db, $conf, $user;
        $s = self::scenario([['45.00', '2026-01-09']], [['45.00', '2026-01-09']]);
        $other = getDoliDBInstance($conf->db->type, $conf->db->host, $conf->db->user, $GLOBALS['dolibarr_main_db_pass'], $conf->db->name, (int) $conf->db->port);
        $this->assertTrue($other->connected);
        $other->begin();
        $this->assertNotFalse($other->query('SELECT rowid FROM ' . MAIN_DB_PREFIX . 'bank_account WHERE rowid = ' . $s['account'] . ' FOR UPDATE'));
        self::query('SET SESSION innodb_lock_wait_timeout = ' . self::LOCK_WAIT_SECONDS);
        try {
            $blocked = self::record($s, 'manual_pair', [$s['identities'][0]], [$s['lines'][0]]);
        } finally {
            $other->rollback();
            $other->close();
            self::query('SET SESSION innodb_lock_wait_timeout = DEFAULT');
        }
        $this->assertSame(AccountModeStore::UNREADABLE, $blocked['refusal']);
        $this->assertSame([], self::decisionRows($s['account']));
        $this->assertSame(0, (int) $db->transaction_opened);
        $this->assertNull(self::record($s, 'manual_pair', [$s['identities'][0]], [$s['lines'][0]])['refusal'], 'after the lock is released');
    }

    /**
     * 2D-5: dwa procesy zapisują w tej samej chwili decyzje sięgające po tę samą linię; obowiązuje
     * jedna, druga jest odrzucona. Kilka rund, bo bez blokady wyścig przegrywa się tylko czasem.
     */
    public function test_2d5_two_processes_at_once_leave_one_decision(): void
    {
        $dir = sys_get_temp_dir() . '/bankimport-race-' . bin2hex(random_bytes(4));
        $this->assertTrue(mkdir($dir));
        $php = PHP_BINARY . ' -d auto_prepend_file=' . escapeshellarg(dirname(__DIR__) . '/harness/dolibarr.php') . ' '
            . escapeshellarg(dirname(__DIR__) . '/harness/decision-race.php');
        try {
            for ($round = 0; $round < self::RACE_ROUNDS; $round++) {
                $s = self::scenario([['45.00', '2026-01-09'], ['45.00', '2026-01-09']], [['45.00', '2026-01-09']]);
                $start = $dir . '/start-' . $round;
                $outs = [];
                foreach ($s['identities'] as $side => $identity) {
                    $outs[$side] = $dir . '/out-' . $round . '-' . $side;
                    $args = [$s['account'], $s['evidence'], 'manual_pair', $identity, $s['lines'][0], $start, $outs[$side]];
                    exec($php . ' ' . implode(' ', array_map('escapeshellarg', array_map('strval', $args))) . ' > /dev/null 2>&1 &');
                }
                usleep(self::RACE_SETTLE_MICROSECONDS);
                touch($start);
                $deadline = microtime(true) + self::RACE_TIMEOUT_SECONDS;
                while ((!is_file($outs[0]) || !is_file($outs[1])) && microtime(true) < $deadline) {
                    usleep(self::RACE_POLL_MICROSECONDS);
                }
                $results = array_map(static fn(string $out): array => (array) json_decode((string) @file_get_contents($out), true), $outs);
                $decided = array_values(array_filter($results, static fn(array $r): bool => ($r['decision'] ?? null) !== null));
                $refused = array_values(array_filter($results, static fn(array $r): bool => ($r['errors'] ?? null) === [ManualDecisionValidator::ERROR_COMPETING_ASSIGNMENT]));
                $this->assertCount(1, $decided, 'round ' . $round . ': ' . json_encode($results));
                $this->assertCount(1, $refused, 'round ' . $round . ': ' . json_encode($results));
                $this->assertCount(1, self::decisionRows($s['account']), 'round ' . $round);
                $this->assertCount(1, self::rows(DecisionRegister::LINE_TABLE, 'fk_bank = ' . $s['lines'][0]), 'round ' . $round);
            }
        } finally {
            array_map('unlink', glob($dir . '/*') ?: []);
            rmdir($dir);
        }
    }

    /** Odmowy rachunku i zakresu: nic nie jest zapisywane. */
    public function test_refusals_of_account_scope_and_transaction_write_nothing(): void
    {
        global $db, $user;
        $s = self::scenario([['45.00', '2026-01-09']], [['45.00', '2026-01-09']]);
        $other = self::scenario([['9.00', '2026-01-05']], [['9.00', '2026-01-05']]);
        $foreign = HarnessFixtures::createForeignBankAccount($db, $user);
        $tables = self::decisionTables();
        $pair = [[$s['identities'][0]], [$s['lines'][0]]];

        $this->assertSame(EvidenceRegistry::REFUSED_UNKNOWN_EVIDENCE, self::register()->record($s['account'], [$other['evidence']], 'manual_pair', $pair[0], $pair[1], '', $user)['refusal']);
        $this->assertSame(EvidenceRegistry::REFUSED_UNKNOWN_EVIDENCE, self::register()->record($s['account'], [], 'manual_pair', $pair[0], $pair[1], '', $user)['refusal']);
        $this->assertSame(AccountModeStore::ACCOUNT_UNAVAILABLE, self::register()->record($foreign, [$s['evidence']], 'manual_pair', $pair[0], $pair[1], '', $user)['refusal']);
        $db->begin();
        try {
            $this->assertSame(EvidenceRegistry::REFUSED_INSIDE_TRANSACTION, self::record($s, 'manual_pair', $pair[0], $pair[1])['refusal']);
        } finally {
            $db->rollback();
        }
        AccountModeFixture::set($db, $s['account'], AccountModePolicy::MODE_UNSET);
        $this->assertSame(DolibarrLedger::REFUSED_NOT_RECONCILE_MODE, self::record($s, 'manual_pair', $pair[0], $pair[1])['refusal']);
        $this->assertSame(DolibarrLedger::REFUSED_NOT_RECONCILE_MODE, self::register()->result($s['account'], [$s['evidence']])->refusal);
        $this->assertSame($tables, self::decisionTables());
    }

    /** Cztery różne wpłaty i cztery linie: cztery proponowane pary. */
    private static function fourPairs(): array
    {
        $amounts = ['10.00', '20.00', '30.00', '40.00'];
        return self::scenario(
            array_map(static fn(string $amount): array => [$amount, '2026-01-10'], $amounts),
            array_map(static fn(string $amount): array => [$amount, '2026-01-10'], $amounts)
        );
    }

    /** Budżet, w którym każdy krok trwa $stepSeconds sekund zegara testu. */
    private static function budget(float $stepSeconds): TimeBudget
    {
        $now = 0.0;
        return new TimeBudget(0.0, 30, static function () use (&$now, $stepSeconds): float {
            return $now += $stepSeconds;
        });
    }

    /** WY-2 (§39.3): przyjęcie wszystkich par kończy się przed limitem czasu, a zapisane decyzje są kompletne. */
    public function test_wy2_accepting_all_pairs_stops_in_time_and_leaves_complete_decisions(): void
    {
        global $user;
        $s = self::fourPairs();
        $accept = static fn(TimeBudget $budget): array => self::register()->acceptProposed($s['account'], [$s['evidence']], $budget, ReconcileScreen::ACCEPT_ALL_LIMIT, $user);

        // Kroki po 5 s: po trzech parach mija 20 s, czwarta nie zmieściłaby się w 24 s.
        $this->assertSame(['refusal' => null, 'proposed' => 4, 'accepted' => 3, 'refused' => 0, 'invalidated' => 0], $accept(self::budget(5.0)));
        $decisions = self::decisionRows($s['account']);
        $this->assertCount(3, $decisions);
        foreach ($decisions as $decision) {
            $this->assertCount(1, self::rows(DecisionRegister::BANK_TABLE, 'fk_decision = ' . (int) $decision['rowid']));
            $this->assertCount(1, self::rows(DecisionRegister::LINE_TABLE, 'fk_decision = ' . (int) $decision['rowid']));
        }
        $states = array_count_values(array_column(self::pairs(self::outcome($s)), 2));
        $this->assertSame([ReconcileEngine::STATE_CONFIRMED => 3, ReconcileEngine::STATE_PROPOSED => 1], $states);

        $this->assertSame(0, $accept(self::budget(20.0))['accepted'], 'za mało czasu na choć jedną parę');
        $this->assertCount(3, self::decisionRows($s['account']));
        $this->assertSame(1, $accept(self::budget(5.0))['accepted'], 'powtórzenie kończy resztę');
        $this->assertCount(4, self::decisionRows($s['account']));
    }

    public function test_wy2_accepting_all_pairs_keeps_the_limit_of_pairs_and_the_refusals(): void
    {
        global $user;
        $s = self::fourPairs();

        $this->assertSame(2, self::register()->acceptProposed($s['account'], [$s['evidence']], self::budget(0.1), 2, $user)['accepted']);
        $refused = self::register()->acceptProposed($s['account'], [$s['evidence'] + 100000], self::budget(0.1), 2, $user);
        $this->assertSame(['refusal' => EvidenceRegistry::REFUSED_UNKNOWN_EVIDENCE, 'proposed' => 0, 'accepted' => 0, 'refused' => 0, 'invalidated' => 0], $refused);
        $this->assertCount(2, self::decisionRows($s['account']));
    }

    /** Odmowa, która nie dotyczy pary, kończy pętlę i jest nazwana; para nie liczy się jako „nieaktualna”. */
    public function test_wy2_a_refusal_that_is_not_about_the_pair_ends_the_loop(): void
    {
        global $db, $user;
        $s = self::fourPairs();
        // Drugie pytanie o czas chowa plik z archiwum: następny zapis nie ma z czego policzyć zakresu.
        $archived = (new EvidenceRegistry($db))->archiveDirectory() . '/' . hash('sha256', $s['content']);
        $asked = 0;
        $budget = new TimeBudget(0.0, 30, static function () use (&$asked, $archived): float {
            if (++$asked === 2) {
                rename($archived, $archived . '.away');
            }
            return (float) $asked;
        });

        try {
            $done = self::register()->acceptProposed($s['account'], [$s['evidence']], $budget, ReconcileScreen::ACCEPT_ALL_LIMIT, $user);
        } finally {
            rename($archived . '.away', $archived);
        }

        $this->assertSame(['refusal' => EvidenceRegistry::REFUSED_ARCHIVE_MISMATCH, 'proposed' => 4, 'accepted' => 1, 'refused' => 0, 'invalidated' => 0], $done);
        $this->assertCount(1, self::decisionRows($s['account']));
    }

    /** §39.3: zakres, który nie zmieści się w pamięci, jest odmową przed obliczeniem, a nie urwaną stroną. */
    public function test_wy4_a_scope_too_large_for_the_memory_limit_is_refused_before_the_run(): void
    {
        // 5000 wpisów potrzebuje ponad 40 MB, a limit ustawiony na próbę zostawia kilka.
        $s = self::scenario(array_fill(0, 5000, ['10.00', '2026-01-10']), []);
        $before = ini_get('memory_limit');
        // Wolna pamięć po wcześniejszych testach zmieniłaby wynik próby.
        gc_collect_cycles();
        gc_mem_caches();
        $this->assertNotFalse(ini_set('memory_limit', (string) (memory_get_usage(true) + 4 * 1024 * 1024)));
        try {
            $outcome = self::register()->result($s['account'], [$s['evidence']]);
        } finally {
            ini_set('memory_limit', $before);
        }

        $this->assertSame(EvidenceRegistry::REFUSED_SCOPE_TOO_LARGE, $outcome->refusal);
        self::outcome($s);
    }

    /** 2D-6, UZG-63: rejestr decyzji nie zmienia tabel finansowych ani innych tabel modułu; bez numeru rachunku. */
    public function test_2d6_decisions_change_neither_financial_nor_other_module_tables(): void
    {
        global $db, $user;
        $s = self::scenario([['120.00', '2026-01-05'], ['75.00', '2026-01-14']], [['120.00', '2026-01-05'], ['75.00', '2026-01-14']]);
        $financial = FinancialSnapshot::capture($db);
        $module = FinancialSnapshot::tableChecksums($db, self::OTHER_MODULE_TABLES);

        $first = self::record($s, 'accept', [$s['identities'][0]], [$s['lines'][0]]);
        self::record($s, 'manual_pair', [$s['identities'][1]], [$s['lines'][1]]);
        self::register()->revoke($s['account'], $first['decision'], '', $user);
        self::outcome($s);

        $this->assertSame([], $financial->diff(FinancialSnapshot::capture($db)));
        $this->assertSame($module, FinancialSnapshot::tableChecksums($db, self::OTHER_MODULE_TABLES));
        $dump = json_encode(array_map(static fn(string $table): array => self::rows($table, '1 = 1'), DecisionRegister::TABLES));
        $this->assertStringNotContainsString(CamtFixtureBuilder::IBAN, (string) $dump);
    }
}
