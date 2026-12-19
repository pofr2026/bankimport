<?php

namespace BankImport\Tests\Integration;

use BankImport\AccountModeStore;
use BankImport\DolibarrLedger;
use BankImport\Reconcile\AccountMatch;
use BankImport\Reconcile\AccountModePolicy;
use BankImport\Reconcile\LedgerSource;
use BankImport\Reconcile\MatchRules;
use BankImport\Reconcile\Money;
use BankImport\Reconcile\ReconcileOutcome;
use BankImport\Reconcile\ReconcileService;
use BankImport\Tests\Support\CamtFixtureBuilder;
use BankImport\Tests\Support\Integration\AccountModeFixture;
use BankImport\Tests\Support\Integration\FinancialSnapshot;
use BankImport\Tests\Support\Integration\HarnessFixtures;
use BankImport\Tests\Support\Integration\LedgerFixture;
use PHPUnit\Framework\TestCase;

/**
 * Przyrost 2B na jednorazowym Dolibarrze (docs/specs/tryb-uzgadniaj.md §25.4, §28): klej czyta
 * rachunek z filtrem podmiotu, linie i saldo (`Account::solde()`), zamienia kwoty funkcją
 * zaokrągleń Dolibarra na jednostki minimalne i liczy wynik z podanych treści plików.
 * Niczego nie zapisuje. Rachunki i linie fikcyjne, tworzone API Dolibarra.
 */
final class ReconcileLedgerTest extends TestCase
{
    protected function setUp(): void
    {
        require_once DOL_DOCUMENT_ROOT . '/core/lib/admin.lib.php';
    }

    protected function tearDown(): void
    {
        global $db, $conf;
        foreach (MatchRules::SETTINGS as $name) {
            dolibarr_del_const($db, $name, $conf->entity);
        }
    }

    /** camt.053 stycznia 2026 dla rachunku $accountId (waluta z Dolibarra). */
    private static function january(int $accountId, array $entries, array $statement = []): string
    {
        global $db;
        return (new CamtFixtureBuilder())->statement($statement + [
            'id' => 'STMT-2026-01', 'seq' => '1', 'from' => '2026-01-01', 'to' => '2026-01-31',
            'currency' => LedgerFixture::currency($db, $accountId), 'entries' => $entries,
        ])->toXml();
    }

    private static function entry(string $cd, string $amount, string $date, array $o = []): array
    {
        return $o + ['cd' => $cd, 'amount' => $amount, 'bookingDate' => $date];
    }

    /** @param list<string> $contents */
    private static function reconcile(int $accountId, array $contents): ReconcileOutcome
    {
        global $db;
        return DolibarrLedger::reconcile($db, $accountId, $contents);
    }

    /** Wszystkie identyfikatory linii, które pojawiają się w wyniku silnika. */
    private static function lineIdsIn(array $match): array
    {
        $ids = [];
        foreach (['ambiguous', 'conflicts'] as $groups) {
            foreach ($match[$groups] as $group) {
                $ids = array_merge($ids, $group['ledgerLineIds']);
            }
            unset($match[$groups]);
        }
        array_walk_recursive($match, static function ($value, $key) use (&$ids) {
            if ($key === 'ledgerLineId' && $value !== null) {
                $ids[] = $value;
            }
        });
        sort($ids);
        return array_values(array_unique($ids));
    }

    /**
     * 2B-1: fikcyjny miesiąc. Tabela oczekiwań: pary po atrybutach (L1, L2), paczka pełna
     * (L3, L4 do dwóch szczegółów), paczka częściowa (L5; szczegół 30.00 bez linii), opłata bez
     * linii, dwie identyczne wpłaty z dwiema liniami (grupa niejednoznaczna), linia bez wpisu
     * (brak w wyciągu), linia z końca okresu (w drodze), mostek z różnicą 0.
     */
    public function test_2b1_fictional_month_matches_the_expected_table(): void
    {
        global $db, $user;
        $account = LedgerFixture::reconcileAccount($db, $user);
        $l = static fn(string $date, string $amount): int => LedgerFixture::line($db, $user, $account, $date, $amount);
        $L1 = $l('2026-01-08', '120.00');
        $L2 = $l('2026-01-12', '-45.50');
        $L3 = $l('2026-01-15', '200.00');
        $L4 = $l('2026-01-15', '100.00');
        $L5 = $l('2026-01-20', '50.00');
        $L6 = $l('2026-01-18', '70.00');
        $L7 = $l('2026-01-18', '70.00');
        $L8 = $l('2026-01-05', '-60.00');
        $L9 = $l('2026-01-30', '-200.00');
        $file = self::january($account, [
            self::entry('CRDT', '120.00', '2026-01-10'),
            self::entry('DBIT', '45.50', '2026-01-12'),
            self::entry('CRDT', '300.00', '2026-01-15', ['ref' => 'BANK-B1', 'batch' => '2', 'details' => [
                ['amount' => '200.00', 'cd' => 'CRDT', 'e2e' => 'E2E-B1-1'], ['amount' => '100.00', 'cd' => 'CRDT', 'e2e' => 'E2E-B1-2'],
            ]]),
            self::entry('CRDT', '80.00', '2026-01-20', ['ref' => 'BANK-B2', 'batch' => '2', 'details' => [
                ['amount' => '50.00', 'cd' => 'CRDT', 'e2e' => 'E2E-B2-1'], ['amount' => '30.00', 'cd' => 'CRDT', 'e2e' => 'E2E-B2-2'],
            ]]),
            self::entry('DBIT', '5.00', '2026-01-25'),
            self::entry('CRDT', '70.00', '2026-01-18'),
            self::entry('CRDT', '70.00', '2026-01-18'),
        ]);
        $before = FinancialSnapshot::capture($db);

        $outcome = self::reconcile($account, [$file]);

        $this->assertSame(ReconcileOutcome::STATUS_COMPUTED, $outcome->status, (string) $outcome->refusal);
        $match = $outcome->match->toArray();
        $pairs = array_column($match['pairs'], 'ledgerLineId');
        sort($pairs);
        $this->assertSame([$L1, $L2, $L3, $L4, $L5], $pairs);
        $this->assertSame([[$L6, $L7]], array_column($match['ambiguous'], 'ledgerLineIds'));
        $this->assertSame([3000, -500], array_column($match['missingInLedger'], 'amountMinor'));
        $this->assertSame([$L8], array_column($match['missingInStatement'], 'ledgerLineId'));
        $this->assertSame([$L9], array_column($match['inTransit'], 'ledgerLineId'));
        $this->assertSame(['batch_complete', 'batch_partial'], array_column($match['batches'], 'state'));
        $this->assertSame(30450, $match['bridge']['ledgerBalanceMinor'] ?? null, json_encode($match['bridge']));
        $this->assertSame(0, $match['bridge']['differenceMinor']);
        $this->assertSame([], $before->diff(FinancialSnapshot::capture($db)));
    }

    /** 2B-2: kwoty z bazy w jednostkach minimalnych tak, jak je zaokrągla Dolibarr (price2num). */
    public function test_2b2_ledger_amounts_follow_dolibarr_rounding(): void
    {
        global $db, $user;
        $account = LedgerFixture::reconcileAccount($db, $user);
        // Zapis w bazie => tekst price2num(…, wykładnik waluty) => jednostki minimalne. Rachunek
        // harnessu ma walutę o dwóch miejscach; wykładniki 0 i 3 sprawdza MoneyTest (J).
        $exponent = Money::exponent(LedgerFixture::currency($db, $account));
        $this->assertSame(2, $exponent);
        $cases = [
            ['0.01', '0.01', 1],
            ['-0.01', '-0.01', -1],
            ['1234.56', '1234.56', 123456],
            ['0.125', '0.13', 13],
            ['-0.125', '-0.13', -13],
            ['1.005', '1.01', 101],
            ['9999999999.99', '9999999999.99', 999999999999],
            ['-9999999999.99', '-9999999999.99', -999999999999],
        ];
        $expected = [];
        foreach ($cases as [$stored, $dolibarrText, $minor]) {
            $id = LedgerFixture::line($db, $user, $account, '2026-01-15', '1.00');
            LedgerFixture::setAmount($db, $id, $stored);
            $resql = $db->query('SELECT amount FROM ' . MAIN_DB_PREFIX . 'bank WHERE rowid = ' . $id);
            $this->assertSame($dolibarrText, (string) price2num($db->fetch_object($resql)->amount, $exponent), 'Dolibarr dla ' . $stored);
            $expected[$id] = $minor;
        }

        $ledger = DolibarrLedger::open($db, $account);
        $this->assertInstanceOf(DolibarrLedger::class, $ledger);
        $read = [];
        foreach ($ledger->lines('2026-01-01', '2026-01-31') as $line) {
            $read[$line->id] = $line->amountMinor;
        }

        $this->assertSame($expected, $read);
    }

    /** D25: linia ponad Money::MAX_MINOR nie jest po cichu obcinana; przeliczenie odmawia. */
    public function test_2b2_amount_beyond_the_limit_refuses_the_run(): void
    {
        global $db, $user;
        $account = LedgerFixture::reconcileAccount($db, $user);
        $id = LedgerFixture::line($db, $user, $account, '2026-01-15', '1.00');
        LedgerFixture::setAmount($db, $id, '10000000000.00');

        $outcome = self::reconcile($account, [self::january($account, [self::entry('CRDT', '1.00', '2026-01-15')])]);

        $this->assertSame(LedgerSource::UNREADABLE, $outcome->refusal);
    }

    /** Saldo z Account::solde(): linia z dnia końca wchodzi, z dnia następnego nie. */
    public function test_2b2_balance_is_dolibarr_balance_at_the_end_of_the_day(): void
    {
        global $db, $user;
        $account = LedgerFixture::reconcileAccount($db, $user);
        LedgerFixture::line($db, $user, $account, '2026-01-30', '10.25');
        LedgerFixture::line($db, $user, $account, '2026-01-31', '-0.05');
        LedgerFixture::line($db, $user, $account, '2026-02-01', '1000.00');

        $ledger = DolibarrLedger::open($db, $account);

        $this->assertSame(1020, $ledger->balanceAt('2026-01-31'));
        $this->assertSame(1025, $ledger->balanceAt('2026-01-30'));
    }

    /**
     * D2B-l: linie zaokrąglane każda osobno, saldo jako zaokrąglona suma z Account::solde().
     * Ułamki poniżej jednostki minimalnej w bazie (np. dwie linie po 0.125) dają różnicę mostka
     * ±1 zamiast ukrytego wyrównania: różnica jest prawdziwa po stronie Dolibarra.
     */
    public function test_2b2_sub_minor_fractions_show_up_as_a_bridge_difference(): void
    {
        global $db, $user;
        $account = LedgerFixture::reconcileAccount($db, $user);
        foreach ([LedgerFixture::line($db, $user, $account, '2026-01-10', '1.00'), LedgerFixture::line($db, $user, $account, '2026-01-11', '1.00')] as $id) {
            LedgerFixture::setAmount($db, $id, '0.125');
        }
        $ledger = DolibarrLedger::open($db, $account);

        $this->assertSame([13, 13], array_map(static fn($line) => $line->amountMinor, $ledger->lines('2026-01-01', '2026-01-31')));
        $this->assertSame(25, $ledger->balanceAt('2026-01-31'));
        $outcome = self::reconcile($account, [self::january($account, [self::entry('CRDT', '0.13', '2026-01-10'), self::entry('CRDT', '0.13', '2026-01-11')])]);
        $this->assertSame(-1, $outcome->match->bridge['differenceMinor']);
    }

    /** UZG-27, 2B-3: plik innego rachunku albo waluty odrzucony przed parowaniem; numer nie trafia do bazy ani logu. */
    public function test_2b3_file_of_another_account_or_currency_is_refused_and_leaves_no_trace(): void
    {
        global $db, $user;
        $account = LedgerFixture::reconcileAccount($db, $user);
        LedgerFixture::line($db, $user, $account, '2026-01-15', '100.00');
        $currency = LedgerFixture::currency($db, $account);
        $otherCurrency = $currency === 'EUR' ? 'CHF' : 'EUR';
        $before = FinancialSnapshot::capture($db);
        $moduleBefore = FinancialSnapshot::tableChecksums($db, HarnessFixtures::MODULE_TABLES);

        $log = LedgerFixture::debugLog(function () use ($account, $otherCurrency, &$foreign, &$wrongCurrency) {
            $foreign = self::reconcile($account, [self::january($account, [self::entry('CRDT', '100.00', '2026-01-15')], ['iban' => CamtFixtureBuilder::OTHER_IBAN])]);
            $wrongCurrency = self::reconcile($account, [self::january($account, [self::entry('CRDT', '100.00', '2026-01-15')], ['currency' => $otherCurrency])]);
        });

        foreach ([[$foreign, AccountMatch::DETAIL_ACCOUNT_ID_MISMATCH], [$wrongCurrency, AccountMatch::DETAIL_CURRENCY_MISMATCH]] as [$outcome, $detail]) {
            $this->assertSame(ReconcileService::REFUSED_NO_USABLE_STATEMENT, $outcome->refusal);
            $this->assertNull($outcome->match);
            $checks = $outcome->statements[0]['checks'];
            $this->assertSame([AccountMatch::CHECK, $detail], [end($checks)['check'], end($checks)['detail']]);
        }
        $this->assertStringContainsString('Account::fetch', $log, 'log debug działa');
        foreach ([CamtFixtureBuilder::IBAN, CamtFixtureBuilder::OTHER_IBAN] as $iban) {
            $this->assertStringNotContainsString($iban, $log);
        }
        $this->assertSame([], $before->diff(FinancialSnapshot::capture($db)));
        $this->assertSame($moduleBefore, FinancialSnapshot::tableChecksums($db, HarnessFixtures::MODULE_TABLES));
    }

    /** 2B-4: rachunek innego podmiotu podany wprost jest odmawiany; linie obcego rachunku nie wchodzą do wejścia. */
    public function test_2b4_foreign_entity_account_is_refused_and_foreign_lines_never_enter(): void
    {
        global $db, $user;
        $foreign = HarnessFixtures::createForeignBankAccount($db, $user);
        $this->assertSame(AccountModeStore::ACCOUNT_UNAVAILABLE, self::reconcile($foreign, [])->refusal);
        $this->assertSame(AccountModeStore::ACCOUNT_UNAVAILABLE, DolibarrLedger::open($db, $foreign));

        $account = LedgerFixture::reconcileAccount($db, $user);
        $neighbour = LedgerFixture::reconcileAccount($db, $user);
        $own = LedgerFixture::line($db, $user, $account, '2026-01-15', '100.00');
        $theirs = [
            LedgerFixture::line($db, $user, $neighbour, '2026-01-15', '100.00'),
            LedgerFixture::line($db, $user, $neighbour, '2026-01-20', '-30.00'),
        ];

        $outcome = self::reconcile($account, [self::january($account, [self::entry('CRDT', '100.00', '2026-01-15')])]);

        $this->assertSame(ReconcileOutcome::STATUS_COMPUTED, $outcome->status, (string) $outcome->refusal);
        $this->assertSame([$own], self::lineIdsIn($outcome->match->toArray()));
        $this->assertSame([$own], array_map(static fn($line) => $line->id, DolibarrLedger::open($db, $account)->lines('2026-01-01', '2026-01-31')));
        $this->assertSame([], array_intersect($theirs, self::lineIdsIn($outcome->match->toArray())));
    }

    /** §4.1: uzgadniać wolno tylko rachunek w trybie `reconcile`; `unset` i `import` odmawiają. */
    public function test_only_an_account_in_reconcile_mode_is_reconciled(): void
    {
        global $db, $user;
        $unset = HarnessFixtures::createBankAccount($db, $user);
        $import = HarnessFixtures::createBankAccount($db, $user);
        AccountModeFixture::set($db, $import, AccountModePolicy::MODE_IMPORT);

        $this->assertSame(DolibarrLedger::REFUSED_NOT_RECONCILE_MODE, self::reconcile($unset, [])->refusal);
        $this->assertSame(DolibarrLedger::REFUSED_NOT_RECONCILE_MODE, self::reconcile($import, [])->refusal);
    }

    /** G2A-6 (§27.7): accountExists() widzi tylko rachunki bieżącego podmiotu, jak blokada importu. */
    public function test_g2a6_account_exists_only_in_the_current_entity(): void
    {
        global $db, $user;
        $own = HarnessFixtures::createBankAccount($db, $user);
        $foreign = HarnessFixtures::createForeignBankAccount($db, $user);
        $import = new \BankImport($db);

        $this->assertTrue($import->accountExists($own));
        $this->assertFalse($import->accountExists($foreign));
        $this->assertFalse($import->accountExists(0));
    }

    /** 2B-5: przeliczenie niczego nie zapisuje: ani w tabelach finansowych, ani w tabelach modułu. */
    public function test_2b5_a_run_writes_nothing(): void
    {
        global $db, $user;
        $account = LedgerFixture::reconcileAccount($db, $user);
        LedgerFixture::line($db, $user, $account, '2026-01-15', '100.00');
        $before = FinancialSnapshot::capture($db);
        $moduleBefore = FinancialSnapshot::tableChecksums($db, HarnessFixtures::MODULE_TABLES);

        $outcome = self::reconcile($account, [self::january($account, [self::entry('CRDT', '100.00', '2026-01-15'), self::entry('DBIT', '9.00', '2026-01-16')])]);

        $this->assertSame(ReconcileOutcome::STATUS_COMPUTED, $outcome->status);
        $this->assertSame([], $before->diff(FinancialSnapshot::capture($db)));
        $this->assertSame($moduleBefore, FinancialSnapshot::tableChecksums($db, HarnessFixtures::MODULE_TABLES));
    }

    /** 2B-6: brak bufora; zmiana kwoty linii między przeliczeniami zmienia wynik drugiego. */
    public function test_2b6_a_changed_line_changes_the_next_result(): void
    {
        global $db, $user;
        $account = LedgerFixture::reconcileAccount($db, $user);
        $line = LedgerFixture::line($db, $user, $account, '2026-01-15', '100.00');
        $file = self::january($account, [self::entry('CRDT', '100.00', '2026-01-15')]);

        $first = self::reconcile($account, [$file]);
        LedgerFixture::setAmount($db, $line, '99.00');
        $second = self::reconcile($account, [$file]);

        $this->assertSame([$line], array_column($first->match->pairs, 'ledgerLineId'));
        $this->assertSame([], $second->match->pairs);
        $this->assertSame([[$line, 9900]], array_map(null, array_column($second->match->missingInStatement, 'ledgerLineId'), array_column($second->match->missingInStatement, 'amountMinor')));
    }

    /** 2B-7: okno dat z konfiguracji modułu; zła wartość odmawia. */
    public function test_2b7_rules_come_from_module_constants(): void
    {
        global $db, $user, $conf;
        $account = LedgerFixture::reconcileAccount($db, $user);
        $line = LedgerFixture::line($db, $user, $account, '2026-01-14', '100.00');
        $file = self::january($account, [self::entry('CRDT', '100.00', '2026-01-15')]);

        $default = self::reconcile($account, [$file]);
        dolibarr_set_const($db, MatchRules::SETTING_DAYS_BEFORE, '0', 'chaine', 0, '', $conf->entity);
        $narrow = self::reconcile($account, [$file]);
        dolibarr_set_const($db, MatchRules::SETTING_DAYS_AFTER, '-1', 'chaine', 0, '', $conf->entity);
        $invalid = self::reconcile($account, [$file]);

        $this->assertSame(MatchRules::DEFAULT_DAYS_BEFORE, $default->rules->daysBefore);
        $this->assertSame([$line], array_column($default->match->pairs, 'ledgerLineId'));
        $this->assertSame(0, $narrow->rules->daysBefore);
        $this->assertSame([], $narrow->match->pairs);
        $this->assertSame(MatchRules::INVALID_SETTINGS, $invalid->refusal);
    }
}
