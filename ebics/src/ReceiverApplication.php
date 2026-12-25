<?php

namespace BankImport\Ebics;

use EbicsApi\Ebics\Contracts\HttpClientInterface;
use EbicsApi\Ebics\Factories\Crypt\RSAFactory;
use EbicsApi\Ebics\Models\Bank;
use EbicsApi\Ebics\Models\Keyring;
use EbicsApi\Ebics\Models\User;
use EbicsApi\Ebics\Services\CryptService;
use EbicsApi\Ebics\Services\CurlHttpClient;
use EbicsApi\Ebics\Services\FileKeyringManager;
use EbicsApi\Ebics\Services\Processor\AESEncryptor;
use EbicsApi\Ebics\Services\Processor\Base64Encoder;
use EbicsApi\Ebics\Services\RandomService;
use EbicsApi\Ebics\Services\TransactionKeyResolver;

/**
 * Polecenie odbiornika (`bin/receive`, docs/specs/odbior-ebics.md §4, §20): konfiguracja i kontrole
 * startu → hasło z poświadczenia usługi → plik kluczy → Receiver z EbicsLibraryTransport → jeden
 * przebieg → kod wyjścia. Odmowa startu i błąd przebiegu idą na stderr wyłącznie jako kod przyczyny
 * i klasa wyjątku (EB-21); szczegóły przebiegu są w dzienniku odbioru.
 */
final class ReceiverApplication
{
    public const CONFIG_OPTION = '--config=';
    public const START_REFUSED_PREFIX = 'start_refused: ';
    public const RUN_FAILED_PREFIX = 'run_failed: ';
    private const RUN_ID_BYTES = 8;
    /** Plik poświadczenia bywa zapisany z końcowym znakiem nowej linii; nie jest on częścią hasła. */
    private const CREDENTIAL_TRAILING = "\r\n";
    /** Tylko HTTPS, z weryfikacją certyfikatu serwera banku, bez przekierowań. */
    private const HTTPS_ONLY = 'https';
    private const VERIFY_HOST_NAME = 2;

    /**
     * @param string|null $credentialsDirectory katalog poświadczeń usługi (`$CREDENTIALS_DIRECTORY` systemd, E-P8)
     * @param HttpClientInterface|null $http klient HTTP banku; null = cURL biblioteki (tylko w produkcji)
     * @param resource $stderr
     */
    public function __construct(
        private string $profilesDirectory,
        private ?string $credentialsDirectory,
        private ?HttpClientInterface $http,
        private $stderr
    ) {
    }

    /** @param list<string> $arguments argumenty polecenia bez nazwy programu */
    public static function configPath(array $arguments): ?string
    {
        foreach ($arguments as $argument) {
            if (strpos($argument, self::CONFIG_OPTION) === 0 && strlen($argument) > strlen(self::CONFIG_OPTION)) {
                return substr($argument, strlen(self::CONFIG_OPTION));
            }
        }
        return null;
    }

    public function run(string $configFile): int
    {
        try {
            $config = ReceiverConfig::load($configFile, $this->profilesDirectory);
            $keyring = $this->loadKeyring($config);
        } catch (ReceiverFailure $refused) {
            $this->write(self::START_REFUSED_PREFIX . $refused->reason());
            return ExitCode::START_REFUSED;
        } catch (\Throwable $unexpected) {
            // Bez komunikatu i śladu stosu (mogą zawierać ścieżki i wartości): klasa i własny kod.
            $this->write(self::START_REFUSED_PREFIX . implode(' ', Receiver::describe($unexpected)));
            return ExitCode::START_REFUSED;
        }
        try {
            $report = $this->receiver($config, $keyring)->run();
        } catch (\Throwable $error) {
            // Przebieg nie doszedł do raportu (np. dziennik niedostępny): tylko klasa i własny kod.
            $this->write(self::RUN_FAILED_PREFIX . implode(' ', Receiver::describe($error)));
            return ExitCode::FAILED;
        }
        return ExitCode::fromReport($report);
    }

    private function loadKeyring(ReceiverConfig $config): Keyring
    {
        $credential = $this->credentialsDirectory === null ? null : $this->credentialsDirectory . '/' . $config->passwordCredential();
        $password = false;
        if ($credential !== null && is_file($credential)) {
            ProtectedPath::checkSecretFile($credential, 'keyring.password_credential');
            $password = @file_get_contents($credential);
        }
        $password = $password === false ? '' : rtrim($password, self::CREDENTIAL_TRAILING);
        if ($password === '') {
            throw new ReceiverFailure('keyring_password_missing');
        }
        try {
            $keyring = (new FileKeyringManager())->loadKeyring($config->keyringFile(), $password, $config->keyringVersion());
        } catch (\Throwable $unreadable) {
            throw new ReceiverFailure('keyring_unreadable');
        }
        if ($keyring->getVersion() !== $config->keyringVersion()) {
            throw new ReceiverFailure('keyring_version_mismatch');
        }
        // FileKeyringManager tylko zapamiętuje hasło; sprawdzamy je teraz, nie przy pierwszym podpisie.
        $signatureKey = $keyring->getUserSignatureX();
        if ($signatureKey === null || $signatureKey->getPrivateKey() === null) {
            throw new ReceiverFailure('keyring_incomplete');
        }
        if (!self::cryptService()->checkPrivateKey($signatureKey->getPrivateKey(), $password)) {
            throw new ReceiverFailure('keyring_password_wrong');
        }
        return $keyring;
    }

    private static function cryptService(): CryptService
    {
        $aes = new AESEncryptor(new TransactionKeyResolver());
        return new CryptService(new RSAFactory($aes), $aes, new RandomService(), new Base64Encoder());
    }

    private function receiver(ReceiverConfig $config, Keyring $keyring): Receiver
    {
        $transport = new EbicsLibraryTransport(
            new Bank($config->hostId(), $config->bankUrl()),
            new User($config->partnerId(), $config->userId()),
            $keyring,
            $this->http ?? new CurlHttpClient([
                CURLOPT_TIMEOUT => $config->timeoutSeconds(),
                CURLOPT_CONNECTTIMEOUT => $config->connectTimeoutSeconds(),
                CURLOPT_PROTOCOLS_STR => self::HTTPS_ONLY,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => self::VERIFY_HOST_NAME,
            ]),
            $config->btd(),
            new BankKeyVerifier($config->bankKeyDigests())
        );
        return new Receiver(
            $transport,
            new PackageArchive($config->archiveDirectory()),
            new ReceiptJournal($config->journalFile(), static fn(): string => (new \DateTimeImmutable())->format(DATE_ATOM), bin2hex(random_bytes(self::RUN_ID_BYTES)), $config->incomingMode()),
            new RunLock($config->lockFile()),
            new Spool($config->incomingDirectory(), $config->requestsDirectory(), $config->incomingMode()),
            $config->maxPackagesPerRun()
        );
    }

    private function write(string $line): void
    {
        fwrite($this->stderr, $line . "\n");
    }
}
