<?php

namespace BankImport\Tests\Integration;

use BankImport\AccountModeStore;
use BankImport\Api\ReconcileReadApi;
use BankImport\DecisionRegister;
use BankImport\EvidenceRegistry;
use BankImport\Reconcile\AccountModePolicy;
use BankImport\Reconcile\PriorAssignment;
use BankImport\Reconcile\ReadContract;
use BankImport\ReconcileScreen;
use BankImport\Tests\Support\CamtFixtureBuilder;
use BankImport\Tests\Support\Integration\FinancialSnapshot;
use BankImport\Tests\Support\Integration\HarnessFixtures;
use BankImport\Tests\Support\Integration\HttpDebugLog;
use BankImport\Tests\Support\Integration\HttpSession;
use BankImport\Tests\Support\Integration\InstanceSnapshot;
use BankImport\Tests\Support\Integration\LedgerFixture;
use BankImport\Tests\Support\Integration\ReconcilePage;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../core/class/Api/ReconcileReadApi.php';

/**
 * H2-W1 na jednorazowym Dolibarrze (docs/specs/tryb-uzgadniaj.md §35; H2W1-8, H2W1-9): fasada odczytu
 * dla innych modułów sprawdza prawo `reconcile`, rachunek i zakres, zwraca rachunek kontrahenta i kod
 * operacji z linią pary i niczego nie zapisuje; rachunek kontrahenta i kod własny banku nie trafiają do
 * tabel modułu, notatek linii, logu debug żądań WWW ani logu procesu. Wszystkie dane fikcyjne.
 */
final class ReconcileReadApiTest extends TestCase
{
    private const PAYER_IBAN = CamtFixtureBuilder::OTHER_IBAN;
    private const OTHER_ID = 'FIKTIV-KONTO-4711';
    private const PROPRIETARY = 'FIKTIV-PRTRY-77';
    private const ISSUER = 'FIKTIVBANK';

    /**
     * Rachunek w trybie `reconcile` z linią 100.00 i wczytanym wyciągiem marca: uznanie 100.00 od
     * płatnika z IBAN i kodem własnym banku, uznanie 40.00 od płatnika z rachunkiem `Othr/Id`.
     *
     * @return array{account: int, line: int, evidence: int, content: string}
     */
    private static function scenario(): array
    {
        global $db, $user;
        $account = LedgerFixture::reconcileAccount($db, $user);
        $line = LedgerFixture::line($db, $user, $account, '2026-03-10', '100.00');
        $content = (new CamtFixtureBuilder())->messageId('MSG-H2-' . $account)->statement([
            'id' => 'STMT-H2-' . $account, 'seq' => '1', 'from' => '2026-03-01', 'to' => '2026-03-31',
            'currency' => LedgerFixture::currency($db, $account), 'opening' => '1000.00',
            'entries' => [
                ['amount' => '100.00', 'cd' => 'CRDT', 'bookingDate' => '2026-03-10', 'ref' => 'H2-' . $account . '-0',
                    'bkTxCd' => '<Prtry><Cd>' . self::PROPRIETARY . '</Cd><Issr>' . self::ISSUER . '</Issr></Prtry>',
                    'details' => [['amount' => '100.00', 'cd' => 'CRDT', 'debtor' => 'Fikcja Kunde AG', 'debtorIban' => self::PAYER_IBAN]]],
                ['amount' => '40.00', 'cd' => 'CRDT', 'bookingDate' => '2026-03-12', 'ref' => 'H2-' . $account . '-1',
                    'details' => [['amount' => '40.00', 'cd' => 'CRDT', 'debtor' => 'Fikcja Zweite GmbH', 'debtorOtherId' => self::OTHER_ID]]],
            ],
        ])->toXml();
        $ingest = (new EvidenceRegistry($db))->ingest($account, $content, EvidenceRegistry::CHANNEL_UPLOAD, $user);
        self::assertNull($ingest['refusal']);
        return ['account' => $account, 'line' => $line, 'evidence' => (int) $ingest['evidence'], 'content' => $content];
    }

    private static function api(?\User $as = null): ReconcileReadApi
    {
        global $db, $user;
        return new ReconcileReadApi($db, $as ?? $user);
    }

    /** A non-administrator, loaded with rights, with or without the reconcile right. */
    private static function nonAdmin(bool $withRight): \User
    {
        global $db, $user;
        [$id] = HarnessFixtures::createNonAdminUser($db, $user);
        $member = new \User($db);
        self::assertGreaterThan(0, $member->fetch($id));
        if ($withRight) {
            self::assertGreaterThan(0, $member->addrights((new \modBankImport($db))->numero + ReconcileScreen::RIGHT_OFFSET));
            $member = new \User($db);
            self::assertGreaterThan(0, $member->fetch($id));
        }
        $member->loadRights();
        return $member;
    }

    /** @param array<string, mixed> $result */
    private static function byAmount(array $result, int $amountMinor): array
    {
        $found = array_values(array_filter($result['positions'], static fn(array $p): bool => $p['amountMinor'] === $amountMinor));
        self::assertCount(1, $found, 'one position of ' . $amountMinor);
        return $found[0];
    }

    public function test_h2w1_8_positions_carry_the_counterparty_account_the_code_and_the_pair(): void
    {
        global $db, $user;
        $s = self::scenario();
        $financial = FinancialSnapshot::capture($db);
        $instance = InstanceSnapshot::capture($db);

        $result = self::api()->positions($s['account']);

        $this->assertSame(1, ReconcileReadApi::CONTRACT_VERSION);
        $this->assertSame([1, null], [$result['contractVersion'], $result['refusal']]);
        $paid = self::byAmount($result, 10000);
        $this->assertSame(['iban' => self::PAYER_IBAN, 'otherId' => null], $paid['counterpartyAccount']);
        $this->assertSame([self::PROPRIETARY, self::ISSUER, null], [
            $paid['bankTransactionCode']['proprietary'], $paid['bankTransactionCode']['proprietaryIssuer'], $paid['bankTransactionCode']['domain'],
        ]);
        $this->assertSame(['Fikcja Kunde AG', [$s['line']], 'proposed'], [$paid['counterpartyName'], $paid['ledgerLineIds'], $paid['pairState']]);
        $open = self::byAmount($result, 4000);
        $this->assertSame([['iban' => null, 'otherId' => self::OTHER_ID], [], null], [$open['counterpartyAccount'], $open['ledgerLineIds'], $open['pairState']]);
        $this->assertSame('PMNT', $open['bankTransactionCode']['domain'], 'the builder default code');
        $this->assertSame($result, self::api()->positions($s['account'], [$s['evidence']]), 'the scope given explicitly');
        $this->assertSame($result, self::api()->positions($s['account'], []), 'an empty scope means every file, as on the screen');
        $this->assertSame([], $instance->changesInsideTheModule(InstanceSnapshot::capture($db)), 'the facade writes nothing in the module');
        $this->assertSame([], $instance->changesOutsideTheModule(InstanceSnapshot::capture($db)), 'nor outside it');

        $decision = (new DecisionRegister($db))->record($s['account'], [$s['evidence']], PriorAssignment::TYPE_ACCEPT, [$paid['bankIdentity']], [$s['line']], '', $user);
        $this->assertNull($decision['refusal']);
        $confirmed = self::byAmount(self::api()->positions($s['account']), 10000);
        $this->assertSame([[$s['line']], 'confirmed'], [$confirmed['ledgerLineIds'], $confirmed['pairState']]);
        $this->assertSame([], $financial->diff(FinancialSnapshot::capture($db)));
    }

    public function test_h2w1_8_refusals(): void
    {
        global $db, $user;
        $s = self::scenario();

        $withoutRight = self::api(self::nonAdmin(false));
        $this->assertSame(ReadContract::refused(ReconcileReadApi::REFUSED_NO_RIGHT), $withoutRight->positions($s['account']));
        $withRight = self::api(self::nonAdmin(true))->positions($s['account']);
        $this->assertNull($withRight['refusal'], 'the right, not the administrator flag, opens the facade');
        $this->assertCount(2, $withRight['positions']);

        $unset = HarnessFixtures::createBankAccount($db, $user);
        $this->assertSame(ReadContract::refused(AccountModePolicy::NOT_RECONCILE_MODE), self::api()->positions($unset));
        $foreign = HarnessFixtures::createForeignBankAccount($db, $user);
        $this->assertSame(ReadContract::refused(AccountModeStore::ACCOUNT_UNAVAILABLE), self::api()->positions($foreign));
        // The right is checked before the account is read: without it, no account refusal leaks out.
        $this->assertSame(ReadContract::refused(ReconcileReadApi::REFUSED_NO_RIGHT), $withoutRight->positions($foreign));
        $this->assertSame(ReadContract::refused(ReconcileReadApi::REFUSED_NO_RIGHT), $withoutRight->positions($unset));
        $this->assertSame(ReadContract::refused(EvidenceRegistry::REFUSED_UNKNOWN_EVIDENCE), self::api()->positions($s['account'], [$s['evidence'] + 100000]));
        $empty = LedgerFixture::reconcileAccount($db, $user);
        $this->assertSame(ReadContract::withoutPositions(), self::api()->positions($empty), 'an account without files');
    }

    /**
     * H2W1-9: after loading the file, the screen, a decision and the facade, the counterparty account
     * (IBAN, `Othr/Id`) and the bank's proprietary code are in no module table, no line note, neither
     * debug log and no page. The evidence archive is the file itself (UZG-60) and is not searched.
     */
    public function test_h2w1_9_counterparty_account_and_code_stay_out_of_tables_and_logs(): void
    {
        global $db, $user;
        $s = [];
        $result = [];
        $processLog = LedgerFixture::debugLog(static function () use (&$s, &$result, $db, $user): void {
            $s = self::scenario();
            $result = self::api()->positions($s['account']);
            $paid = self::byAmount($result, 10000);
            $decision = (new DecisionRegister($db))->record($s['account'], [$s['evidence']], PriorAssignment::TYPE_ACCEPT, [$paid['bankIdentity']], [$s['line']], '', $user);
            self::assertNull($decision['refusal']);
            $result = self::api()->positions($s['account']);
        });
        $this->assertSame(['iban' => self::PAYER_IBAN, 'otherId' => null], self::byAmount($result, 10000)['counterpartyAccount'], 'the facade did read them');
        $http = HttpSession::loginAsHarnessAdmin();
        $page = '';
        $webLog = HttpDebugLog::capture(static function () use ($http, $s, &$page): void {
            $page = ReconcilePage::view($http, $s['account']);
        });
        $this->assertStringContainsString('Fikcja Kunde AG', $page, 'the screen shows the position');
        $this->assertStringContainsString(ReconcileScreen::PAGE_PATH, $webLog, 'the capture saw the request');

        $tables = '';
        foreach (InstanceSnapshot::tables($db, true) as $table) {
            $resql = $db->query('SELECT * FROM ' . MAIN_DB_PREFIX . $table);
            $this->assertNotFalse($resql, $table);
            while ($row = $db->fetch_array($resql)) {
                $tables .= json_encode($row);
            }
        }
        $resql = $db->query('SELECT note FROM ' . MAIN_DB_PREFIX . 'bank WHERE fk_account = ' . $s['account']);
        $this->assertNotFalse($resql);
        $notes = '';
        while ($row = $db->fetch_array($resql)) {
            $notes .= (string) $row['note'];
        }
        foreach (['module tables' => $tables, 'line notes' => $notes, 'process log' => $processLog, 'web log' => $webLog, 'page' => $page] as $where => $text) {
            foreach ([substr(self::PAYER_IBAN, 4), self::OTHER_ID, self::PROPRIETARY, self::ISSUER] as $secret) {
                // Not assertStringNotContainsString: its failure would print the whole dump.
                $this->assertFalse(strpos(CamtFixtureBuilder::compact($text), CamtFixtureBuilder::compact($secret)) !== false, $where . ': ' . $secret);
            }
        }
    }
}
