<?php

namespace BankImport\Tests\Unit;

use BankImport\Tests\Support\PhpSource;
use PHPUnit\Framework\TestCase;

/**
 * Test kontraktowy D4 (docs/specs/tryb-uzgadniaj.md §3, §4.2 pkt 1, §23): cały zapis modułu do
 * tabel finansowych Dolibarra przechodzi przez jedno miejsce, `BankImport::writePlan()`.
 *
 * Blokada trybu „uzgadniaj” w writePlan() (D3 część 2) jest wystarczająca tylko wtedy, gdy nie ma
 * innej drogi do `Account::addline`, do klas zapisu rdzenia ani do zapytań modyfikujących tabele
 * spoza prefiksu `bankimport_`. Ten test spisuje wszystkie takie miejsca dziś (plik, funkcja,
 * wywołanie); nowe miejsce zapisu zatrzymuje zestaw i wymaga świadomej zmiany inwentarza
 * i przeglądu względem §3. Czytany jest tylko kod PHP: komentarze i HTML/JS poza znacznikami PHP
 * (`T_INLINE_HTML`) nie liczą się.
 */
final class WritePathChokePointTest extends TestCase
{
    private const ROOT = __DIR__ . '/../..';

    /** Katalogi i pliki z kodem wykonywanym przez Dolibarra (bez vendor, testów i dokumentacji). */
    private const SOURCES = ['core', 'admin', 'import.php', 'reconcile.php'];

    /**
     * Wywołania i klasy rdzenia, które zapisują dane finansowe. `Payment\w*` obejmuje klasy
     * księgujące przez addPaymentToBank (wynagrodzenia, składki, wydatki, darowizny, różne).
     */
    private const CORE_WRITE_METHODS = 'addline|add_url_line|update_conciliation|updateImportKey|addPaymentToBank';
    private const CORE_WRITE_CALLS = '/->\s*(' . self::CORE_WRITE_METHODS . ')\s*\(|\bnew\s+\\\\?(Account|AccountLine|Paiement\w*|Payment\w*|BookKeeping)\b/';

    /** Klej trybu „uzgadniaj” (2B-5): plik z bazą i katalog czystej logiki. */
    private const RECONCILE_GLUE = 'core/class/DolibarrLedger.php';
    private const RECONCILE_PURE_DIR = 'core/class/Reconcile/';

    /** Rejestr dowodów i wyciągów trybu „uzgadniaj” (2C): pisze wyłącznie do własnych tabel. */
    private const REGISTER = 'core/class/EvidenceRegistry.php';

    /** Początek literału tekstowego, który jest zapytaniem modyfikującym (słowo i odstęp po nim). */
    private const SQL_WRITE_LITERAL = '/^\s*(INSERT|UPDATE|DELETE|REPLACE|TRUNCATE|ALTER|DROP)\s/i';

    /**
     * Dozwolone wywołania zapisu: writePlan() tworzy rachunek, woła jedyne `addline`
     * i `updateImportKey`. AccountModeStore tworzy rachunek wyłącznie do odczytu (`fetch()`
     * i `canBeConciliated()` przy wyborze trybu `reconcile`, UZG-04); żadnej metody zapisu nie woła.
     * DolibarrLedger (klej trybu „uzgadniaj”, 2B) tworzy rachunek tylko do `fetch()` i `solde()`
     * (od D6-3 w jednym miejscu, `fetch()`, wspólnym dla open() i assigned()).
     */
    private const ALLOWED_CORE_WRITE_CALLS = [
        'core/class/AccountModeStore.php::changeRefusal::new Account' => 1,
        'core/class/BankImport.class.php::writePlan::->addline(' => 1,
        'core/class/BankImport.class.php::writePlan::->updateImportKey(' => 1,
        'core/class/BankImport.class.php::writePlan::new Account' => 1,
        'core/class/DolibarrLedger.php::fetch::new Account' => 1,
    ];

    /**
     * Inwentarz zapytań modyfikujących. Wszystkie poza updateImportKey() (UPDATE llx_bank) dotyczą
     * własnych tabel modułu; updateImportKey() jest wołane tylko z writePlan() (wyżej).
     * AccountModeStore::change() pisze tylko do tabel trybu (2A-8): wiersz trybu (INSERT albo
     * UPDATE) i wiersz historii (INSERT). EvidenceRegistry (2C) pisze tylko do tabel rejestru:
     * dowód, źródło i nagłówek (INSERT), przebudowa nagłówków (DELETE), poprawka odcisku źródła
     * i wartości oryginału w miejsce kopii (UPDATE); test_2c_register_writes_only_its_own_tables pilnuje, że do żadnej innej.
     * DecisionRegister (2D) tylko dopisuje do tabel decyzji: decyzja, jej strona banku i linie,
     * unieważnienie z wyzwalacza (INSERT); test_2d_decision_register_only_appends_to_its_own_tables.
     */
    private const ALLOWED_SQL_WRITES = [
        'core/class/AccountModeStore.php::change::INSERT' => 2,
        'core/class/AccountModeStore.php::change::UPDATE' => 1,
        'core/class/BankImport.class.php::persistStatementBalances::DELETE' => 1,
        'core/class/BankImport.class.php::persistStatementBalances::INSERT' => 1,
        'core/class/BankImport.class.php::updateImportKey::UPDATE' => 1,
        'core/class/BankImport.class.php::writeLineRef::INSERT' => 1,
        'core/class/DecisionRegister.php::insertDecision::INSERT' => 1,
        'core/class/DecisionRegister.php::insertSides::INSERT' => 2,
        'core/class/DecisionRegister.php::invalidateLine::INSERT' => 1,
        'core/class/EbicsInbox.php::claim::INSERT' => 1,
        'core/class/EbicsInbox.php::finish::DELETE' => 1,
        'core/class/EbicsInbox.php::finish::INSERT' => 1,
        'core/class/EbicsInbox.php::finish::UPDATE' => 1,
        'core/class/EbicsInbox.php::reclaim::UPDATE' => 1,
        'core/class/EvidenceRegistry.php::insertEvidence::INSERT' => 1,
        'core/class/EvidenceRegistry.php::insertHeader::INSERT' => 1,
        'core/class/EvidenceRegistry.php::insertSource::INSERT' => 1,
        'core/class/EvidenceRegistry.php::rebuild::DELETE' => 1,
        'core/class/EvidenceRegistry.php::rebuild::UPDATE' => 1,
        'core/class/EvidenceRegistry.php::updateHeader::UPDATE' => 1,
        'core/triggers/interface_99_modBankImport_LineRef.class.php::runTrigger::DELETE' => 1,
    ];

    /** Kto może wywołać writePlan(): obie gałęzie processFile() (camt.053 i CSV). */
    private const WRITE_PLAN_CALLERS = [
        'core/class/BankImport.class.php::processRow::->writePlan(' => 1,
        'core/class/BankImport.class.php::processXmlEntry::->writePlan(' => 1,
    ];

    public function test_writeplan_is_the_only_place_calling_core_write_methods(): void
    {
        $this->assertSame(self::ALLOWED_CORE_WRITE_CALLS, self::inventory(fn (string $file, string $source) => self::calls($file, $source, self::CORE_WRITE_CALLS)));
    }

    public function test_every_modifying_query_is_inventoried(): void
    {
        $this->assertSame(self::ALLOWED_SQL_WRITES, self::inventory(fn (string $file, string $source) => self::sqlWrites($file, $source)));
    }

    public function test_writeplan_is_reached_only_from_the_two_import_branches(): void
    {
        $this->assertSame(self::WRITE_PLAN_CALLERS, self::inventory(fn (string $file, string $source) => self::calls($file, $source, '/->\s*writePlan\s*\(/')));
    }

    /**
     * 2B-5 (UZG-03 dla kleju): kod trybu „uzgadniaj” nie zawiera żadnego zapytania modyfikującego,
     * żadnego wywołania metody zapisu rdzenia i nie sięga po writePlan(); jedyne trafienie wzorca
     * klas zapisu to rachunek tworzony do odczytu w DolibarrLedger::open() (inwentarz wyżej).
     */
    public function test_2b5_reconcile_glue_reads_only(): void
    {
        $writeMethods = '/->\s*(' . self::CORE_WRITE_METHODS . '|writePlan|create|update|delete)\s*\(/';
        $visited = [];
        foreach (self::phpFiles() as $relative) {
            if ($relative !== self::RECONCILE_GLUE && strpos($relative, self::RECONCILE_PURE_DIR) !== 0) {
                continue;
            }
            $visited[] = $relative;
            $source = (string) file_get_contents(self::ROOT . '/' . $relative);
            $this->assertSame([], self::sqlWrites($relative, $source), $relative);
            $this->assertSame([], self::calls($relative, $source, $writeMethods), $relative);
        }
        $this->assertContains(self::RECONCILE_GLUE, $visited);
        $this->assertContains(self::RECONCILE_PURE_DIR . 'ReconcileService.php', $visited);
    }

    /**
     * 2C-6: każde zapytanie modyfikujące rejestru dotyczy jednej z jego trzech tabel
     * (`MAIN_DB_PREFIX . self::…_TABLE`), a rejestr nie woła metod zapisu rdzenia ani writePlan().
     */
    public function test_2c_register_writes_only_its_own_tables(): void
    {
        $source = (string) file_get_contents(self::ROOT . '/' . self::REGISTER);
        $writes = preg_match_all('/[\'"]\s*(INSERT\s+INTO|UPDATE|DELETE\s+FROM)\s*[\'"]/i', $source);
        $ownTable = preg_match_all('/[\'"]\s*(INSERT\s+INTO|UPDATE|DELETE\s+FROM)\s*[\'"]\s*\.\s*MAIN_DB_PREFIX\s*\.\s*self::(EVIDENCE|SOURCE|HEADER)_TABLE\b/i', $source);
        $this->assertSame(array_sum(array_filter(
            self::ALLOWED_SQL_WRITES,
            static fn(string $key): bool => strpos($key, self::REGISTER) === 0,
            ARRAY_FILTER_USE_KEY
        )), $writes, 'every write of the register is inventoried');
        $this->assertSame($writes, $ownTable, 'and names one of its own tables');
        $this->assertSame([], self::calls(self::REGISTER, $source, '/->\s*(' . self::CORE_WRITE_METHODS . '|writePlan)\s*\(/'));
    }

    /**
     * D63-14 (odbior-ebics.md §21.1): odbiór paczek EBICS pisze wyłącznie do swoich dwóch tabel (stan paczki
     * i jej pozycje), a dowody rejestruje przez EvidenceRegistry::ingest(); żadnej metody zapisu rdzenia
     * ani writePlan() (§9: rachunek `import` nie dostaje zapisu).
     */
    public function test_d63_14_ebics_inbox_writes_only_its_own_tables(): void
    {
        $file = 'core/class/EbicsInbox.php';
        $source = (string) file_get_contents(self::ROOT . '/' . $file);
        $writes = preg_match_all('/[\'"]\s*(INSERT\s+INTO|UPDATE|DELETE\s+FROM)\s*[\'"]/i', $source);
        $ownTable = preg_match_all('/[\'"]\s*(INSERT\s+INTO|UPDATE|DELETE\s+FROM)\s*[\'"]\s*\.\s*MAIN_DB_PREFIX\s*\.\s*self::(PACKAGE|ENTRY)_TABLE\b/i', $source);
        $this->assertSame(array_sum(array_filter(
            self::ALLOWED_SQL_WRITES,
            static fn(string $key): bool => strpos($key, $file) === 0,
            ARRAY_FILTER_USE_KEY
        )), $writes, 'every write of the inbox is inventoried');
        $this->assertGreaterThan(0, $writes);
        $this->assertSame($writes, $ownTable, 'and names one of its own tables');
        $this->assertSame([], self::calls($file, $source, '/->\s*(' . self::CORE_WRITE_METHODS . '|writePlan|processFile)\s*\(/'));
    }

    /**
     * 2D-1 (UZG-61): rejestr decyzji tylko dopisuje — żadnego UPDATE ani DELETE — i tylko do swoich
     * trzech tabel; nie woła metod zapisu rdzenia ani writePlan(). Wzorzec widzi słowo na początku
     * literału SQL (tak są pisane wszystkie zapytania modułu); zapytanie sklejone inaczej by mu umknęło.
     */
    public function test_2d_decision_register_only_appends_to_its_own_tables(): void
    {
        $file = 'core/class/DecisionRegister.php';
        $source = (string) file_get_contents(self::ROOT . '/' . $file);
        $this->assertSame(0, preg_match_all('/[\'"]\s*(UPDATE|DELETE\s+FROM|REPLACE|TRUNCATE)\b/i', $source), 'append-only');
        $writes = preg_match_all('/[\'"]\s*INSERT\s+INTO\s*[\'"]/i', $source);
        $ownTable = preg_match_all('/[\'"]\s*INSERT\s+INTO\s*[\'"]\s*\.\s*MAIN_DB_PREFIX\s*\.\s*self::(DECISION|BANK|LINE)_TABLE\b/i', $source);
        $this->assertSame(array_sum(array_filter(
            self::ALLOWED_SQL_WRITES,
            static fn(string $key): bool => strpos($key, $file) === 0,
            ARRAY_FILTER_USE_KEY
        )), $writes, 'every write of the decision register is inventoried');
        $this->assertSame($writes, $ownTable, 'and names one of its own tables');
        $this->assertSame([], self::calls($file, $source, '/->\s*(' . self::CORE_WRITE_METHODS . '|writePlan)\s*\(/'));
    }

    /**
     * 2E-11: ekran wyniku (reconcile.php) jest tylko klejem HTTP: żadnego zapytania SQL, żadnej
     * metody zapisu rdzenia ani writePlan(); zapisuje wyłącznie przez rejestry modułu.
     */
    public function test_2e11_reconcile_page_has_no_sql_and_no_core_writes(): void
    {
        $file = 'reconcile.php';
        $source = (string) file_get_contents(self::ROOT . '/' . $file);
        $this->assertSame([], self::sqlWrites($file, $source));
        $this->assertSame(0, preg_match('/->\s*query\s*\(|MAIN_DB_PREFIX|\bllx_/', PhpSource::withoutComments($source)), 'no SQL of its own');
        $this->assertSame([], self::calls($file, $source, '/->\s*(' . self::CORE_WRITE_METHODS . '|writePlan|create|update|delete)\s*\(|\bnew\s+\\\\?(Account|AccountLine)\b/'));
        $this->assertContains($file, self::phpFiles(), 'part of the inventory');
    }

    /**
     * H2W1-10 (§35): fasada odczytu dla innych modułów jest tylko klejem nad rejestrami: żadnego
     * zapytania SQL, żadnego zapisu rdzenia ani rejestru decyzji.
     */
    public function test_h2w1_10_read_api_has_no_sql_and_no_writes(): void
    {
        $file = 'core/class/Api/ReconcileReadApi.php';
        $source = (string) file_get_contents(self::ROOT . '/' . $file);
        $this->assertSame([], self::sqlWrites($file, $source));
        $this->assertSame(0, preg_match('/->\s*query\s*\(|MAIN_DB_PREFIX|\bllx_/', PhpSource::withoutComments($source)), 'no SQL of its own');
        $this->assertSame([], self::calls($file, $source, '/->\s*(' . self::CORE_WRITE_METHODS . '|writePlan|create|update|delete|record|revoke|ingest|rebuild)\s*\(|\bnew\s+\\\\?(Account|AccountLine)\b/'));
        $this->assertContains($file, self::phpFiles(), 'part of the inventory');
    }

    public function test_the_inventory_recognises_new_write_paths(): void
    {
        $source = '<?php class X { function sneaky() { if ($action == "update") { $a->addline(1); }'
            . ' $sql = "UPDATE " . MAIN_DB_PREFIX . "bank";' . "\n" . ' $sql .= " SET x = 1"; $db->query($sql);'
            . ' $db->query("INSERT IGNORE INTO llx_paiement (rowid) VALUES (1)");'
            . ' $p = new PaymentSalary($db); $p->addPaymentToBank($user, "salary", "", 1, "", ""); } }'
            . "\n?><script>function later() {}</script><?php function after() { \$b->update_conciliation(); }";

        $this->assertSame([
            'x.php::sneaky::->addline(' => 1,
            'x.php::sneaky::new PaymentSalary' => 1,
            'x.php::sneaky::->addPaymentToBank(' => 1,
            'x.php::after::->update_conciliation(' => 1,
        ], self::calls('x.php', $source, self::CORE_WRITE_CALLS));
        $this->assertSame([
            'x.php::sneaky::UPDATE' => 1,
            'x.php::sneaky::INSERT' => 1,
        ], self::sqlWrites('x.php', $source));
    }

    /**
     * @param callable(string, string): array<string, int> $collect
     * @return array<string, int> „plik::funkcja::wywołanie” → liczba, posortowane
     */
    private static function inventory(callable $collect): array
    {
        $found = [];
        foreach (self::phpFiles() as $relative) {
            $found += $collect($relative, (string) file_get_contents(self::ROOT . '/' . $relative));
        }
        ksort($found);
        return $found;
    }

    /** @return array<string, int> */
    private static function calls(string $file, string $source, string $pattern): array
    {
        $found = [];
        foreach (self::codeByFunction($source) as [$function, $code]) {
            preg_match_all($pattern, $code, $matches);
            foreach ($matches[0] as $match) {
                $key = $file . '::' . $function . '::' . self::normalise($match);
                $found[$key] = ($found[$key] ?? 0) + 1;
            }
        }
        return $found;
    }

    /** `-> addline (` → `->addline(`, `new \\Account` → `new Account`. */
    private static function normalise(string $match): string
    {
        $text = preg_replace('/\s+/', ' ', trim(str_replace('\\', '', $match)));
        return preg_replace(['/->\s*/', '/\s*\($/'], ['->', '('], $text);
    }

    /** @return array<string, int> */
    private static function sqlWrites(string $file, string $source): array
    {
        $found = [];
        foreach (self::literalsByFunction($source) as [$function, $literal]) {
            if (preg_match(self::SQL_WRITE_LITERAL, $literal, $m) === 1) {
                $key = $file . '::' . $function . '::' . strtoupper($m[1]);
                $found[$key] = ($found[$key] ?? 0) + 1;
            }
        }
        return $found;
    }

    /**
     * Kod PHP (bez komentarzy i HTML) pocięty na fragmenty z nazwą funkcji, w której leżą.
     * Funkcja to `function nazwa` w kodzie PHP; kod po niej należy do niej aż do następnej.
     *
     * @return list<array{string, string}>
     */
    private static function codeByFunction(string $source): array
    {
        $chunks = [];
        $function = '(file scope)';
        $code = '';
        $expectName = false;
        foreach (token_get_all(PhpSource::withoutComments($source)) as $token) {
            [$id, $text] = is_array($token) ? [$token[0], $token[1]] : [null, $token];
            if ($id === T_INLINE_HTML) {
                continue;
            }
            if ($expectName && $id === T_STRING) {
                $chunks[] = [$function, $code];
                [$function, $code, $expectName] = [$text, '', false];
                continue;
            }
            if ($id === T_FUNCTION) {
                $expectName = true;
            } elseif ($id !== T_WHITESPACE && $text !== '&') {
                // Closure (`function (`) or anything else: no named function starts here.
                $expectName = false;
            }
            $code .= $text;
        }
        $chunks[] = [$function, $code];
        return $chunks;
    }

    /**
     * Literały tekstowe kodu PHP z nazwą funkcji, w której leżą (do wykrycia zapytań SQL budowanych
     * z kilku kawałków: liczy się literał, od którego zapytanie się zaczyna).
     *
     * @return list<array{string, string}>
     */
    private static function literalsByFunction(string $source): array
    {
        $literals = [];
        foreach (self::codeByFunction($source) as [$function, $code]) {
            foreach (token_get_all('<?php ' . $code) as $token) {
                if (is_array($token) && $token[0] === T_CONSTANT_ENCAPSED_STRING) {
                    $literals[] = [$function, substr($token[1], 1, -1)];
                } elseif (is_array($token) && $token[0] === T_ENCAPSED_AND_WHITESPACE) {
                    $literals[] = [$function, $token[1]];
                }
            }
        }
        return $literals;
    }

    /** @return list<string> ścieżki względem katalogu modułu */
    private static function phpFiles(): array
    {
        $files = [];
        foreach (self::SOURCES as $source) {
            $path = self::ROOT . '/' . $source;
            if (is_file($path)) {
                $files[] = $source;
                continue;
            }
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $file) {
                if ($file->getExtension() === 'php') {
                    $files[] = $source . substr($file->getPathname(), strlen($path));
                }
            }
        }
        sort($files);
        return $files;
    }
}
