<?php

namespace BankImport\Ebics\Tests\Unit;

use BankImport\Ebics\ExitCode;
use BankImport\Ebics\PackageArchive;
use BankImport\Ebics\ReceiptJournal;
use BankImport\Ebics\ReceiverApplication;
use BankImport\Ebics\RunLock;
use BankImport\Ebics\Tests\Support\EbicsTestKeys;
use BankImport\Ebics\Tests\Support\FakeEbicsBank;
use BankImport\Ebics\Tests\Support\FictitiousPackage;
use BankImport\Ebics\Tests\Support\ReceiverSetup;
use PHPUnit\Framework\TestCase;

/**
 * Polecenie odbiornika złożone z konfiguracji, pliku kluczy i rdzenia (docs/specs/odbior-ebics.md
 * §20 B-15, B-16). Bank to atrapa w procesie; `bin/receive` uruchamiany jako proces potomny tylko
 * w ścieżkach, które kończą się przed jakimkolwiek połączeniem.
 */
class ReceiverApplicationTest extends TestCase
{
    private const FIRST_BANK_PROFILE = 'postfinance';

    private ReceiverSetup $setup;
    private FakeEbicsBank $bank;
    /** @var resource */
    private $stderr;

    protected function setUp(): void
    {
        $this->setup = new ReceiverSetup();
        $this->bank = EbicsTestKeys::get()->fakeBank();
        $this->stderr = fopen('php://memory', 'w+b');
    }

    protected function tearDown(): void
    {
        fclose($this->stderr);
        $this->setup->remove();
    }

    private function receive(?string $credentials = null): int
    {
        $application = new ReceiverApplication($this->setup->profiles, $credentials ?? $this->setup->credentials, $this->bank, $this->stderr);
        return $application->run($this->setup->configFile);
    }

    private function stderr(): string
    {
        rewind($this->stderr);
        return (string) stream_get_contents($this->stderr);
    }

    /** @return array<string, mixed>|null pierwszy wpis dziennika o danym zdarzeniu */
    private function journalEntry(string $event): ?array
    {
        foreach ($this->setup->ws->journal() as $row) {
            if ($row['event'] === $event) {
                return $row;
            }
        }
        return null;
    }

    /** @return array{0: int, 1: string} kod wyjścia i stderr procesu `bin/receive` */
    private static function runBinary(array $arguments): array
    {
        $command = array_merge([PHP_BINARY, dirname(__DIR__, 2) . '/bin/receive'], $arguments);
        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, []);
        stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        return [proc_close($process), $stderr];
    }

    public function test_b15_run_with_a_package_exits_ok_and_archives_it(): void
    {
        $package = FictitiousPackage::zip('B15');
        $this->bank->packages = [$package];

        $this->assertSame(ExitCode::OK, $this->receive());

        $name = PackageArchive::fileName(hash('sha256', $package));
        $this->assertSame($package, file_get_contents($this->setup->ws->archive . '/' . $name));
        $this->assertSame($package, file_get_contents($this->setup->ws->incoming . '/' . $name));
        $this->assertNotNull($this->journalEntry(ReceiptJournal::ACKNOWLEDGED));
        $this->assertSame(['0'], $this->bank->receiptCodes());
        $this->assertSame('', $this->stderr());
    }

    /** E-5: poświadczenie, które może zmienić ktoś inny, albo dowiązanie zamiast niego: odmowa startu. */
    public function test_e5_replaceable_credential_refuses_start(): void
    {
        $credential = $this->setup->credentials . '/' . ReceiverSetup::CREDENTIAL;
        chmod($credential, 0620);
        $this->assertSame(ExitCode::START_REFUSED, $this->receive());
        chmod($credential, 0600);

        chmod($this->setup->credentials, 0770);
        $this->assertSame(ExitCode::START_REFUSED, $this->receive());
        chmod($this->setup->credentials, 0500);

        // Prawa od systemd: katalog i plik tylko do odczytu, także dla grupy (ACL usługi).
        chmod($credential, 0440);
        $this->assertSame(ExitCode::OK, $this->receive());

        chmod($this->setup->credentials, 0700);
        rename($credential, $credential . '-real');
        symlink($credential . '-real', $credential);
        $this->assertSame(ExitCode::START_REFUSED, $this->receive());

        $this->assertSame(
            "start_refused: path_writable_by_others:keyring.password_credential\n"
            . "start_refused: path_writable_by_others:keyring.password_credential\n"
            . "start_refused: path_is_link:keyring.password_credential\n",
            $this->stderr()
        );
    }

    /** Bramka 2, N4: hasło do kluczy czytelne dla wszystkich to odmowa startu. */
    public function test_e5_credential_readable_by_everyone_refuses_start(): void
    {
        chmod($this->setup->credentials . '/' . ReceiverSetup::CREDENTIAL, 0444);

        $this->assertSame(ExitCode::START_REFUSED, $this->receive());

        $this->assertSame("start_refused: path_readable_by_others:keyring.password_credential\n", $this->stderr());
        $this->assertSame([], $this->bank->requests);
    }

    /** E-4: pliki odbiornika są prywatne, a dziennik i kopia dla modułu mają tryb z konfiguracji, przy każdym umask. */
    public function test_e4_file_modes_do_not_depend_on_the_umask(): void
    {
        $this->bank->packages = [FictitiousPackage::zip('E4')];
        $previous = umask(0);
        try {
            $this->assertSame(ExitCode::OK, $this->receive());
        } finally {
            umask($previous);
        }

        clearstatcache();
        $mode = static fn(string $path): int => fileperms($path) & 0777;
        $this->assertSame(0600, $mode($this->setup->ws->lockFile));
        $this->assertSame(0640, $mode($this->setup->ws->journalFile), 'incoming_mode: moduł czyta dziennik');
        $this->assertSame(0600, $mode(glob($this->setup->ws->archive . '/*.zip')[0]));
        $this->assertSame(0640, $mode(glob($this->setup->ws->incoming . '/*.zip')[0]));
    }

    /** E-4: polecenie zawęża umask, zanim załaduje cokolwiek, co tworzy pliki (kontrakt źródła: start z bankiem jest poza testami). */
    public function test_e4_command_restricts_the_umask_first(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/bin/receive');
        $this->assertMatchesRegularExpression('/^umask\(0077\);$/m', $source);
        $this->assertLessThan(strpos($source, "\nrequire "), strpos($source, "\numask(0077);"));
    }

    /** 011001 na pozytywne potwierdzenie: paczka zostaje, ale dziennik i kod wyjścia mówią o niepewności. */
    public function test_receipt_skipped_by_the_bank_is_journaled_as_uncertain(): void
    {
        $package = FictitiousPackage::zip('SKIPPED');
        $this->bank->packages = [$package];
        $this->bank->receiptReturnCode = FakeEbicsBank::CODE_SKIPPED;

        $this->assertSame(ExitCode::UNCERTAIN, $this->receive());

        $this->assertNull($this->journalEntry(ReceiptJournal::ACKNOWLEDGED));
        $this->assertSame('receipt_not_accepted', $this->journalEntry(ReceiptJournal::ACK_UNCERTAIN)['reason'] ?? null);
        $this->assertFileExists($this->setup->ws->incoming . '/' . PackageArchive::fileName(hash('sha256', $package)));
    }

    public function test_b15_no_data_exits_ok(): void
    {
        $this->assertSame(ExitCode::OK, $this->receive());
        $this->assertNotNull($this->journalEntry(ReceiptJournal::NO_DATA));
    }

    public function test_b15_bank_key_mismatch_exits_failed_without_any_request(): void
    {
        $config = $this->setup->config();
        $config['bank_key_digests']['authentication'] = str_repeat('0', 64);
        $this->setup->writeConfig($config);
        $this->bank->packages = [FictitiousPackage::zip('B15k')];

        $this->assertSame(ExitCode::FAILED, $this->receive());

        $this->assertSame([], $this->bank->requests);
        $this->assertSame('bank_key_mismatch', $this->journalEntry(ReceiptJournal::TRANSPORT_FAILED)['reason'] ?? null);
    }

    public function test_b15_unsigned_receipt_response_exits_uncertain(): void
    {
        $this->bank->packages = [FictitiousPackage::zip('B15u')];
        $this->bank->unsignedPhases = [FakeEbicsBank::PHASE_RECEIPT];

        $this->assertSame(ExitCode::UNCERTAIN, $this->receive());

        $this->assertSame('response_unsigned', $this->journalEntry(ReceiptJournal::ACK_UNCERTAIN)['reason'] ?? null);
    }

    public function test_b15_busy_lock_exits_locked_without_contacting_the_bank(): void
    {
        $lock = new RunLock($this->setup->ws->lockFile);
        $this->assertTrue($lock->acquire());
        try {
            $this->assertSame(ExitCode::LOCKED, $this->receive());
        } finally {
            $lock->release();
        }
        $this->assertSame([], $this->bank->requests);
    }

    public function test_b15_journal_failure_exits_failed(): void
    {
        mkdir($this->setup->ws->journalFile);

        $this->assertSame(ExitCode::FAILED, $this->receive());

        $this->assertSame([], $this->bank->requests);
        $this->assertStringContainsString('journal_open_failed', $this->stderr());
    }

    public function test_b15_refused_start_exits_with_start_refused_and_only_the_code(): void
    {
        $config = $this->setup->config();
        $config['environment'] = 'test';
        $this->setup->writeConfig($config);

        $this->assertSame(ExitCode::START_REFUSED, $this->receive());

        $this->assertSame([], $this->bank->requests);
        $this->assertSame(ReceiverApplication::START_REFUSED_PREFIX . 'test_environment_with_keys' . "\n", $this->stderr());
    }

    public function test_b15_missing_password_credential_refuses_start(): void
    {
        $this->assertSame(ExitCode::START_REFUSED, $this->receive($this->setup->ws->root . '/brak'));

        $this->assertSame(ReceiverApplication::START_REFUSED_PREFIX . 'keyring_password_missing' . "\n", $this->stderr());
    }

    /** Bramka 2 (D6-2b, G2-1): błędne hasło do kluczy to odmowa startu, nie błąd każdego przebiegu. */
    public function test_b15_wrong_keyring_password_refuses_start_without_any_request(): void
    {
        file_put_contents($this->setup->credentials . '/' . ReceiverSetup::CREDENTIAL, 'niewlasciwe-haslo');

        $this->assertSame(ExitCode::START_REFUSED, $this->receive());

        $this->assertSame([], $this->bank->requests);
        $this->assertSame(ReceiverApplication::START_REFUSED_PREFIX . 'keyring_password_wrong' . "\n", $this->stderr());
    }

    /** Bramka 2 (D6-2b, G2-4): nieoczekiwany wyjątek przy starcie to odmowa z klasą, bez śladu stosu. */
    public function test_b15_unexpected_error_at_start_refuses_with_the_class_only(): void
    {
        file_put_contents($this->setup->keyringFile, '{"VERSION": "VERSION_30", "USER": "nie-tablica"}');

        $this->assertSame(ExitCode::START_REFUSED, $this->receive());

        $this->assertStringStartsWith(ReceiverApplication::START_REFUSED_PREFIX, $this->stderr());
        $this->assertStringNotContainsString('#0 ', $this->stderr());
        $this->assertSame([], $this->bank->requests);
    }

    public function test_b15_binary_without_config_refuses_start(): void
    {
        [$code, $stderr] = self::runBinary([]);

        $this->assertSame(ExitCode::START_REFUSED, $code);
        $this->assertStringContainsString(ReceiverApplication::CONFIG_OPTION, $stderr);
    }

    public function test_b15_binary_with_first_bank_profile_refuses_start_before_any_connection(): void
    {
        $config = $this->setup->config();
        $config['profile'] = self::FIRST_BANK_PROFILE;
        $this->setup->writeConfig($config);

        [$code, $stderr] = self::runBinary([ReceiverApplication::CONFIG_OPTION . $this->setup->configFile]);

        $this->assertSame(ExitCode::START_REFUSED, $code);
        $this->assertSame(ReceiverApplication::START_REFUSED_PREFIX . 'bank_host_not_allowed' . "\n", $stderr);
    }

    public function test_b16_journal_and_stderr_carry_no_package_content_bank_text_or_secrets(): void
    {
        $package = FictitiousPackage::zip('B16');
        $this->bank->packages = [$package, $package];
        $this->bank->unsignedPhases = [];
        $this->receive();
        $this->bank->packages = [FictitiousPackage::zip('B16u')];
        $this->bank->unsignedPhases = [FakeEbicsBank::PHASE_RECEIPT];
        $this->receive();
        $this->bank->unsignedPhases = [];
        $this->bank->receiptReturnCode = '091101';
        $this->bank->packages = [FictitiousPackage::zip('B16e')];
        $this->receive();
        $config = $this->setup->config();
        $config['bank_key_digests']['encryption'] = str_repeat('0', 64);
        $this->setup->writeConfig($config);
        $this->receive();
        $config['environment'] = 'test';
        $this->setup->writeConfig($config);
        $this->receive();

        $outputs = (string) file_get_contents($this->setup->ws->journalFile) . $this->stderr();
        $this->assertNotSame('', $outputs);
        foreach ([FictitiousPackage::IBAN, 'camt053_B16', FakeEbicsBank::REPORT_TEXT_SECRET, EbicsTestKeys::USER_PASSWORD, 'BEGIN', EbicsTestKeys::URL] as $secret) {
            $this->assertStringNotContainsString($secret, $outputs);
        }
    }
}
