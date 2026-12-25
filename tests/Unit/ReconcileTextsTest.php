<?php

namespace BankImport\Tests\Unit;

use BankImport\AccountModeStore;
use BankImport\DecisionRegister;
use BankImport\EbicsInbox;
use BankImport\Reconcile\ReceiptJournalView;
use BankImport\EvidenceRegistry;
use BankImport\ReconcileScreen;
use BankImport\StatementXml;
use BankImport\Reconcile\AccountMatch;
use BankImport\Reconcile\AccountModePolicy;
use BankImport\Reconcile\CamtDetailLinker;
use BankImport\Reconcile\CamtParser;
use BankImport\Reconcile\DecisionHistory;
use BankImport\Reconcile\LedgerSource;
use BankImport\Reconcile\ManualDecisionValidator;
use BankImport\Reconcile\MatchInput;
use BankImport\Reconcile\MatchResult;
use BankImport\Reconcile\MatchRules;
use BankImport\Reconcile\NativeConfirmation;
use BankImport\Reconcile\ReconcileEngine;
use BankImport\Reconcile\ReconcileService;
use BankImport\Reconcile\ReconciliationBridge;
use BankImport\Reconcile\StatementChecks;
use BankImport\Reconcile\StatementRegister;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../core/class/AccountModeStore.php';
require_once __DIR__ . '/../../core/class/DecisionRegister.php';
require_once __DIR__ . '/../../core/class/EvidenceRegistry.php';
require_once __DIR__ . '/../../core/class/EbicsInbox.php';
require_once __DIR__ . '/../../core/class/ReconcileScreen.php';
require_once __DIR__ . '/../../core/class/Reconcile/ManualDecisionValidator.php';
require_once __DIR__ . '/../../core/class/Reconcile/ReconcileService.php';

/**
 * Teksty ekranu wyniku z plików językowych (docs/specs/tryb-uzgadniaj.md §31, UZG-64, 2E-5): każdy
 * klucz wpisany w reconcile.php i każdy kod, który ekran pokazuje (odmowy, błędy, kontrole, konflikty,
 * oznaczenia, powody, decyzje, mostek, reguły), ma tekst w en_US i de_DE. Kody są wyliczane ze stałych
 * klas, więc nowy kod bez tekstu wywraca test.
 */
final class ReconcileTextsTest extends TestCase
{
    private const ROOT = __DIR__ . '/../..';
    private const LANGUAGES = ['en_US', 'de_DE'];

    /** @return array<string, string> klucz → tekst */
    private static function texts(string $language): array
    {
        $texts = [];
        foreach (file(self::ROOT . '/langs/' . $language . '/bankimport.lang', FILE_IGNORE_NEW_LINES) as $line) {
            if ($line !== '' && $line[0] !== '#' && strpos($line, '=') !== false) {
                [$key, $text] = explode('=', $line, 2);
                $texts[$key] = $text;
            }
        }
        return $texts;
    }

    /**
     * Wartości stałych $class o nazwach zaczynających się od $prefixes (także prywatnych).
     *
     * @param list<string> $prefixes
     * @return list<string>
     */
    private static function constants(string $class, array $prefixes): array
    {
        $values = [];
        foreach ((new \ReflectionClass($class))->getConstants() as $name => $value) {
            foreach ($prefixes as $prefix) {
                if (strpos($name, $prefix) === 0 && is_string($value)) {
                    $values[] = $value;
                }
            }
        }
        return $values;
    }

    /** @return array<string, list<string>> przedrostek klucza → kody */
    private static function codes(): array
    {
        // DolibarrLedger potrzebuje rdzenia Dolibarra: jego odmowy z tekstu źródła.
        preg_match_all("/const REFUSED_\\w+ = '([a-z_]+)'/", (string) file_get_contents(self::ROOT . '/core/class/DolibarrLedger.php'), $ledger);
        preg_match_all("/(?:fail\\('|'code' => ')([a-z_]+)'/", (string) file_get_contents(self::ROOT . '/core/class/Reconcile/CamtParser.php'), $fileErrors);
        $statement = CamtParser::parse((string) file_get_contents(self::ROOT . '/tests/fixtures/reconcile/camt053_v08_january.xml'))->document->statements[0];
        $gap = StatementChecks::continuityOfChain([
            ['seq' => '1', 'currency' => 'CHF', 'opening' => 0, 'closing' => 100, 'id' => 'A'],
            ['seq' => '2', 'currency' => 'CHF', 'opening' => 0, 'closing' => 0, 'id' => 'B'],
        ]);
        $engine = ReconcileEngine::class;
        $foreign = (new \ReflectionClass($engine))->getConstant('FOREIGN_LINE_ATTRIBUTES');

        return [
            ReconcileScreen::KEY_REFUSED => array_merge(
                $ledger[1],
                [AccountModeStore::UNREADABLE, AccountModeStore::ACCOUNT_UNAVAILABLE, AccountModePolicy::NOT_RECONCILE_MODE, MatchRules::INVALID_SETTINGS, LedgerSource::UNREADABLE],
                self::constants(EvidenceRegistry::class, ['REFUSED_']),
                self::constants(StatementRegister::class, ['REFUSED_']),
                self::constants(ReconcileService::class, ['REFUSED_']),
                self::constants(MatchInput::class, ['MIXED_', 'DUPLICATE_']),
                self::constants(DecisionRegister::class, ['REFUSED_', 'ERROR_']),
                self::constants(DecisionHistory::class, ['REFUSED_', 'INVALID_']),
                self::constants(ManualDecisionValidator::class, ['ERROR_'])
            ),
            ReconcileScreen::KEY_FILE_ERROR => array_merge($fileErrors[1], [StatementXml::DOCTYPE_FORBIDDEN, StatementXml::TOO_MANY_ATTRIBUTES, StatementXml::UNSUPPORTED_ENCODING]),
            ReconcileScreen::KEY_CHECK => array_merge(array_column(StatementChecks::run($statement), 'check'), [AccountMatch::CHECK], array_column($gap, 'check')),
            ReconcileScreen::KEY_CHECK_DETAIL => array_merge(self::constants(StatementChecks::class, ['DETAIL_']), self::constants(AccountMatch::class, ['DETAIL_'])),
            ReconcileScreen::KEY_STATUS => self::constants(StatementChecks::class, ['STATUS_']),
            ReconcileScreen::KEY_CONFLICT => array_merge(self::constants($engine, ['CONFLICT_']), self::constants(CamtDetailLinker::class, ['CONFLICT_'])),
            ReconcileScreen::KEY_ATTRIBUTE => array_merge(self::constants($engine, ['ATTRIBUTE_', 'STALE_']), array_values($foreign)),
            ReconcileScreen::KEY_FLAG => self::constants($engine, ['FLAG_']),
            ReconcileScreen::KEY_EXCLUDED => self::constants($engine, ['REASON_']),
            ReconcileScreen::KEY_BATCH => self::constants($engine, ['BATCH_']),
            ReconcileScreen::KEY_BASIS => self::constants($engine, ['BASIS_']),
            ReconcileScreen::KEY_STATE => self::constants($engine, ['STATE_']),
            ReconcileScreen::KEY_LEVEL => self::constants($engine, ['LEVEL_']),
            ReconcileScreen::KEY_DECISION => DecisionHistory::TYPES,
            ReconcileScreen::KEY_BRIDGE => array_keys(ReconciliationBridge::compute(0, 0, 0, 0)),
            ReconcileScreen::KEY_BRIDGE_UNAVAILABLE => self::constants(MatchResult::class, ['BRIDGE_']),
            ReconcileScreen::KEY_UNLINKED => self::constants(CamtDetailLinker::class, ['REASON_']),
            ReconcileScreen::KEY_CHANNEL => EvidenceRegistry::CHANNELS,
            ReconcileScreen::KEY_NATIVE => self::constants(NativeConfirmation::class, ['NUMBER_', 'LINK_']),
            ReconcileScreen::KEY_RULE => array_keys((new MatchRules(0, 0, 0, '2026-01-01', '2026-01-31'))->toArray()),
        ];
    }

    public function test_2e5_every_code_the_screen_shows_has_a_text_in_every_language(): void
    {
        $codes = self::codes();
        $this->assertContains('not_reconcile_mode', $codes[ReconcileScreen::KEY_REFUSED], 'codes read from DolibarrLedger');
        $this->assertContains('not_well_formed', $codes[ReconcileScreen::KEY_FILE_ERROR], 'codes read from CamtParser');
        $this->assertContains('balance_equation', $codes[ReconcileScreen::KEY_CHECK]);
        $this->assertContains('continuity', $codes[ReconcileScreen::KEY_CHECK]);
        $this->assertContains('not_declared', $codes[ReconcileScreen::KEY_CHECK_DETAIL], 'private constants too');
        foreach (self::LANGUAGES as $language) {
            $texts = self::texts($language);
            foreach ($codes as $prefix => $values) {
                $this->assertNotEmpty($values, $prefix);
                foreach (array_unique($values) as $code) {
                    $this->assertArrayHasKey($prefix . $code, $texts, $language);
                }
            }
        }
    }

    public function test_2e5_every_key_written_in_the_page_and_the_descriptor_has_a_text(): void
    {
        $page = (string) file_get_contents(self::ROOT . '/reconcile.php');
        $descriptor = (string) file_get_contents(self::ROOT . '/core/modules/modBankImport.class.php');
        preg_match_all("/'(BANKIMPORT_[A-Za-z_]*[A-Za-z])'/", $page . $descriptor, $keys);
        $this->assertSame(1, preg_match('/->numero = (\d+);/', $descriptor, $numero));
        $keys = array_unique(array_merge($keys[1], [
            'Permission' . ((int) $numero[1] + ReconcileScreen::RIGHT_OFFSET),
            'Permission' . ((int) $numero[1] + EbicsInbox::RIGHT_OFFSET),
        ]));
        $this->assertGreaterThan(50, count($keys));
        foreach (self::LANGUAGES as $language) {
            $texts = self::texts($language);
            foreach ($keys as $key) {
                $this->assertArrayHasKey($key, $texts, $language);
            }
        }
    }

    /**
     * D63-9 (EB-25, odbior-ebics.md §11, §21.3): każdy stan paczki, każde zdarzenie odbiornika, które ekran
     * pokazuje, i każdy powód paczki (kontener, kontrola paczki, klej, odmowa rejestru) ma tekst; powód
     * bez własnego klucza EBICS korzysta z tekstu odmowy rejestru.
     */
    public function test_d63_9_every_ebics_state_event_and_reason_has_a_text(): void
    {
        $this->assertContains('container_hash_mismatch', EbicsInbox::reasons());
        $this->assertContains('entry_name_unsafe', EbicsInbox::reasons(), 'ContainerPolicy codes');
        $this->assertContains('account_unknown', EbicsInbox::reasons(), 'PackageCheck codes');
        $this->assertContains('register_rebuild_needed', EbicsInbox::reasons(), 'register refusals stored as a reason');
        $events = array_merge(ReceiptJournalView::RECEIPT_EVENTS, ReceiptJournalView::FAILURE_EVENTS, ReceiptJournalView::RUN_END_EVENTS);
        // Reason codes the receiver writes into its journal (ReceiverFailure), shown as the last failure (§11).
        $receiver = [];
        foreach (array_merge(glob(self::ROOT . '/ebics/src/*.php'), [self::ROOT . '/ebics/bin/receive']) as $file) {
            preg_match_all("/ReceiverFailure\\('([a-z_]+)'\\)/", (string) file_get_contents($file), $found);
            $receiver = array_merge($receiver, $found[1]);
        }
        $this->assertContains('bank_key_mismatch', $receiver, 'receiver codes are read');
        foreach (self::LANGUAGES as $language) {
            $texts = self::texts($language);
            foreach (EbicsInbox::STATES as $state) {
                $this->assertArrayHasKey(ReconcileScreen::KEY_EBICS_STATE . $state, $texts, $language);
            }
            foreach ($events as $event) {
                $this->assertArrayHasKey(ReconcileScreen::KEY_EBICS_RECEIPT . $event, $texts, $language);
            }
            foreach (array_merge(EbicsInbox::reasons(), self::constants(EbicsInbox::class, ['REFUSED_']), $receiver) as $code) {
                $this->assertTrue(
                    isset($texts[ReconcileScreen::KEY_EBICS_REASON . $code]) || isset($texts[ReconcileScreen::KEY_REFUSED . $code]),
                    $language . ': ' . $code
                );
            }
        }
    }

    /** Uszkodzony plik archiwum blokuje ponowne wczytanie bez usuwania danych: komunikat wskazuje opisaną procedurę. */
    public function test_damaged_archive_message_points_to_the_described_procedure(): void
    {
        $title = 'Beschädigte Archivdatei';
        $this->assertStringContainsString('### ' . $title . "\n", (string) file_get_contents(self::ROOT . '/INSTALL.md'));
        foreach (self::LANGUAGES as $language) {
            $text = self::texts($language)[ReconcileScreen::KEY_REFUSED . EvidenceRegistry::REFUSED_ARCHIVE_MISMATCH];
            $this->assertStringContainsString('INSTALL.md', $text, $language);
            $this->assertStringContainsString($title, $text, $language);
        }
    }

    public function test_2e5_both_languages_have_the_same_screen_keys(): void
    {
        $screen = static fn(array $texts): array => array_values(array_filter(array_keys($texts), static fn(string $k): bool => strpos($k, 'BANKIMPORT_Reconcile_') === 0));
        $this->assertSame($screen(self::texts('en_US')), $screen(self::texts('de_DE')));
    }
}
