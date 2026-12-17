<?php

namespace BankImport\Tests\Unit\Reconcile;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Test kontraktowy UZG-03 dla czystych klas (docs/specs/tryb-uzgadniaj.md §3, §12):
 * statyczny przegląd źródeł `core/class/Reconcile/`. Tryb „uzgadniaj” nie zapisuje niczego
 * w Dolibarrze, a część 1 nie ma też bazy, I/O, zegara ani zależności od środowiska.
 * Komentarze są pomijane: wolno w nich wymieniać to, czego kod nie robi.
 */
class ReconcilePurityContractTest extends TestCase
{
    private const DIRECTORY = __DIR__ . '/../../../core/class/Reconcile';

    /** Pliki spoza katalogu, które tryb wykonuje (§12.5: odczyt referencji strukturalnej). */
    private const DEPENDENCIES = [__DIR__ . '/../../../core/class/RemittanceRef.php'];

    /** Nazwa reguły → wzorzec zakazany w kodzie (bez komentarzy). */
    private const FORBIDDEN = [
        'zapis linii bankowej'      => '/\b(addline|add_url_line|update_conciliation|updateImportKey|writePlan|persistStatementBalances)\b/i',
        'klasy zapisu Dolibarra'    => '/\b(Paiement\w*|PaymentVarious|BookKeeping|AccountLine|CommonObject|DoliDB)\b/',
        'klasa rachunku Dolibarra'  => '/\bnew\s+\\\\?Account\b|\bAccount::/',
        'zapytanie modyfikujące'    => '/\b(INSERT\s+INTO|UPDATE\s+\S+\s+SET|DELETE\s+FROM|REPLACE\s+INTO|TRUNCATE|ALTER\s+TABLE|DROP\s+TABLE)\b/i',
        'dostęp do bazy'            => '/->\s*(query|begin|commit|rollback|escape|plimit)\s*\(|\$db\b|MAIN_DB_PREFIX|\bllx_/i',
        'globalny stan Dolibarra'   => '/\$(conf|user|langs|mysoc|hookmanager)\b|\$GLOBALS|\bglobal\s+\$|\$_(GET|POST|REQUEST|COOKIE|SESSION|SERVER|FILES|ENV)\b/',
        'funkcje Dolibarra'         => '/\b(dol_\w+|GETPOST\w*|price2num|price|getEntity|setEventMessages?|newToken)\s*\(/',
        'plik, sieć albo proces'    => '/\b(fopen|fwrite|file_put_contents|file_get_contents|unlink|rename|mkdir|tempnam|tmpfile|curl_\w+|fsockopen|stream_\w+|mail|exec|shell_exec|system|passthru|proc_open|popen)\s*\(/',
        'log albo wyjście'          => '/\b(error_log|syslog|var_dump|print_r|var_export|printf)\s*\(|\b(echo|print|exit|die)\b/',
        'zegar albo losowość'       => '/(?<![>:])\b(time|microtime|hrtime|date|gmdate|strtotime|mktime|date_default_timezone_\w+|rand|mt_rand|random_int|random_bytes|shuffle|uniqid|getenv)\s*\(|new\s+\\\\?DateTime/',
        'encje i sieć w XML'        => '/\b(LIBXML_NOENT|LIBXML_DTDLOAD|LIBXML_DTDATTR|LIBXML_XINCLUDE|LIBXML_PARSEHUGE)\b|libxml_disable_entity_loader|->\s*xinclude\s*\(/',
        'liczby zmiennoprzecinkowe' => '/\bfloat\b|\bfloatval\b|\(double\)|\bnumber_format\b/',
    ];

    /**
     * Świadome wyjątki: plik → reguły, których nie dotyczy, z powodem w komentarzu.
     */
    private const EXEMPTIONS = [
        // Kontrola ciągłości deleguje do istniejącego StatementContinuity, który liczy na float (§12.3).
        'StatementChecks.php' => ['liczby zmiennoprzecinkowe'],
    ];

    private static function withoutComments(string $source): string
    {
        $code = '';
        foreach (token_get_all($source) as $token) {
            if (is_array($token) && in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }
            $code .= is_array($token) ? $token[1] : $token;
        }
        return $code;
    }

    /** @return list<string> nazwy naruszonych reguł */
    private static function violations(string $source, array $exempt = []): array
    {
        $code = self::withoutComments($source);
        $violated = [];
        foreach (self::FORBIDDEN as $rule => $pattern) {
            if (!in_array($rule, $exempt, true) && preg_match($pattern, $code) === 1) {
                $violated[] = $rule;
            }
        }
        return $violated;
    }

    /** @return array<string, array{string, string}> */
    public static function forbiddenSamples(): array
    {
        return [
            'addline'             => ['$account->addline($date, $type, $label, $amount);', 'zapis linii bankowej'],
            'update_conciliation' => ['$line->update_conciliation($user, 0, 1);', 'zapis linii bankowej'],
            'add_url_line'        => ['$account->add_url_line($id, $url_id, $url, $label, $type);', 'zapis linii bankowej'],
            'płatność'            => ['$payment = new Paiement($db);', 'klasy zapisu Dolibarra'],
            'księga'              => ['$book = new BookKeeping($db);', 'klasy zapisu Dolibarra'],
            'rachunek'            => ['$account = new Account($this->db);', 'klasa rachunku Dolibarra'],
            'INSERT'              => ['$sql = "INSERT INTO " . $table . " (rowid) VALUES (1)";', 'zapytanie modyfikujące'],
            'UPDATE'              => ['$sql = "update llx_bank set rappro = 1";', 'zapytanie modyfikujące'],
            'DELETE'              => ['$sql = "DELETE FROM " . $table;', 'zapytanie modyfikujące'],
            'zapytanie'           => ['$resql = $this->handle->query($sql);', 'dostęp do bazy'],
            'global'              => ['global $conf;', 'globalny stan Dolibarra'],
            'żądanie'             => ['$id = $_POST["accountid"];', 'globalny stan Dolibarra'],
            'log Dolibarra'       => ['dol_syslog("IBAN " . $iban);', 'funkcje Dolibarra'],
            'plik'                => ['$content = file_get_contents($path);', 'plik, sieć albo proces'],
            'log PHP'             => ['error_log($iban);', 'log albo wyjście'],
            'zegar'               => ['$now = time();', 'zegar albo losowość'],
            'encje XML'           => ['$dom->loadXML($xml, LIBXML_NOENT);', 'encje i sieć w XML'],
            'float'               => ['$amount = (float) $text;', 'liczby zmiennoprzecinkowe'],
        ];
    }

    #[DataProvider('forbiddenSamples')]
    public function test_uzg03_scanner_recognizes_each_forbidden_construct(string $code, string $rule): void
    {
        $this->assertContains($rule, self::violations('<?php ' . $code));
    }

    public function test_uzg03_scanner_ignores_comments_and_respects_exemptions(): void
    {
        $source = "<?php\n// Nie wywołuje Account::addline() ani UPDATE llx_bank SET.\n/** @return float nigdy */\n\$x = 1;\n";

        $this->assertSame([], self::violations($source));
        $this->assertSame([], self::violations('<?php $x = (float) $y;', ['liczby zmiennoprzecinkowe']));
    }

    public function test_uzg03_reconcile_classes_contain_no_write_path_io_clock_or_dolibarr_coupling(): void
    {
        $files = array_merge(glob(self::DIRECTORY . '/*.php'), self::DEPENDENCIES);
        $this->assertNotEmpty($files);

        $report = [];
        foreach ($files as $file) {
            $name = basename($file);
            $violated = self::violations((string) file_get_contents($file), self::EXEMPTIONS[$name] ?? []);
            if ($violated !== []) {
                $report[$name] = $violated;
            }
        }
        $this->assertSame([], $report);
    }

    public function test_exemptions_point_at_existing_files(): void
    {
        foreach (array_keys(self::EXEMPTIONS) as $name) {
            $this->assertFileExists(self::DIRECTORY . '/' . $name);
        }
    }

    /**
     * Dolibarr nie rejestruje autoloadera modułu, więc każdy plik musi sam wczytać to,
     * czego używa. Każda klasa jest ładowana w osobnym procesie bez composera.
     */
    public function test_each_file_loads_its_dependencies_without_an_autoloader(): void
    {
        $files = glob(self::DIRECTORY . '/*.php');
        $classes = array_map(static fn(string $file): string => basename($file, '.php'), $files);

        foreach ($files as $file) {
            $source = self::withoutComments((string) file_get_contents($file));
            $used = array_values(array_filter($classes, static fn(string $class): bool => preg_match('/\b' . $class . '\b/', $source) === 1));
            $script = 'require ' . var_export($file, true) . ';'
                . 'foreach (' . var_export($used, true) . ' as $c) {'
                . ' $n = "BankImport\\\\Reconcile\\\\" . $c;'
                . ' if (!class_exists($n, false) && !trait_exists($n, false)) { fwrite(STDERR, $c); exit(1); }'
                . '}';
            $output = [];
            exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($script) . ' 2>&1', $output, $exitCode);

            $this->assertSame(0, $exitCode, basename($file) . ' nie wczytuje: ' . implode(' ', $output));
        }
    }
}
