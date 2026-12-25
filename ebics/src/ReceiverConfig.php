<?php

namespace BankImport\Ebics;

use EbicsApi\Ebics\Models\Keyring;

/**
 * Konfiguracja odbiornika i kontrole startu (docs/specs/odbior-ebics.md §8.1, §8.5, §10, §20.2).
 *
 * Plik konfiguracyjny i profil banku to JSON: dane, nie kod (plik PHP zwracający tablicę byłby
 * wykonywany z prawami użytkownika odbiornika, który ma klucze). Każdy klucz jest sprawdzany: brak,
 * nieznany, zły typ albo pusta wartość odrzucają start kodem `config_*:<ścieżka>`. Kod nigdy nie
 * zawiera wartości, bo odmowa trafia na stderr i do dziennika systemu.
 *
 * Profil banku (`<katalog profili>/<nazwa>.json`, w repozytorium, zmienia się w przeglądzie) daje
 * wersję EBICS, domyślne parametry BTD i listę dozwolonych hostów serwera banku; sekcja `btd`
 * konfiguracji je nadpisuje.
 */
final class ReceiverConfig
{
    public const ENVIRONMENT_PRODUCTION = 'production';
    /** Środowisko testowe (S2) nie ma kluczy produkcyjnych (W-4): odbiornik ma zawsze klucze, więc tam nie startuje. */
    public const ENVIRONMENT_TEST = 'test';
    /** Obsługiwane wersje EBICS profilu → wersja pliku kluczy biblioteki. */
    public const EBICS_VERSIONS = ['3.0' => Keyring::VERSION_30];
    private const ENVIRONMENTS = [self::ENVIRONMENT_PRODUCTION, self::ENVIRONMENT_TEST];
    private const URL_SCHEME = 'https';
    /** Ukośnik wsteczny, `@`, `#`, odstępy i znaki sterujące w adresie banku. */
    private const URL_FORBIDDEN_CHARACTERS = "\\@# \t\r\n";
    private const PROFILE_EXTENSION = '.json';
    private const PROFILE_NAME_PATTERN = '/\A[a-z0-9][a-z0-9_-]*\z/';
    private const CREDENTIAL_NAME_PATTERN = '/\A[A-Za-z0-9][A-Za-z0-9_.-]*\z/';
    private const MODE_PATTERN = '/\A0[0-7]{3}\z/';
    /** Bity uprawnień grupy i innych: plik kluczy czyta tylko użytkownik odbiornika (§8.1). */
    private const GROUP_AND_OTHER_BITS = 0077;
    private const STRING = 'string';
    private const POSITIVE_INT = 'int';
    private const STRING_LIST = 'list';
    /** Sekcja `btd` (nadpisania profilu) i jej pola są opcjonalne. */
    private const OPTIONAL_SECTION = 'btd';
    private const DIRECTORIES = ['archive', 'incoming', 'requests'];
    /** Bez `requests` (pisze tam serwer WWW), dziennika i blokady (mogą leżeć w katalogu systemowym). */
    private const PROTECTED_DIRECTORIES = ['archive', 'incoming'];
    private const FILES_IN_EXISTING_DIRECTORY = ['journal', 'lock'];
    private const ROLES = [BankKeyVerifier::AUTHENTICATION, BankKeyVerifier::ENCRYPTION];

    /** @var array<string, mixed> */
    private array $config;
    private BtdParameters $btd;
    /** @var array<string, string> */
    private array $digests = [];
    private int $incomingMode;
    private string $keyringVersion;

    /** @param array<string, mixed> $config sprawdzony schematem */
    private function __construct(array $config)
    {
        $this->config = $config;
    }

    /** @throws ReceiverFailure odmowa startu z kodem przyczyny */
    public static function load(string $configFile, string $profilesDirectory): self
    {
        if (is_file($configFile)) {
            ProtectedPath::checkFile($configFile, 'config');
        }
        $config = new self(self::readJson($configFile, 'config_unreadable'));
        self::checkSchema($config->config, self::configSchema(), 'config', '');
        $config->checkEnvironment();
        $profile = $config->loadProfile($profilesDirectory);
        $config->btd = BtdParameters::fromArray(array_merge($profile['btd'] ?? [], $config->config['btd'] ?? []));
        $config->checkBankUrl($profile['allowed_hosts']);
        $config->checkDigests();
        $config->checkKeyringAndPaths();
        return $config;
    }

    public function bankUrl(): string
    {
        return $this->config['bank']['url'];
    }

    public function hostId(): string
    {
        return $this->config['bank']['host_id'];
    }

    public function partnerId(): string
    {
        return $this->config['bank']['partner_id'];
    }

    public function userId(): string
    {
        return $this->config['bank']['user_id'];
    }

    public function btd(): BtdParameters
    {
        return $this->btd;
    }

    /** @return array<string, string> znormalizowane wzorce skrótów wg roli klucza banku */
    public function bankKeyDigests(): array
    {
        return $this->digests;
    }

    /** Wersja pliku kluczy biblioteki odpowiadająca wersji EBICS profilu. */
    public function keyringVersion(): string
    {
        return $this->keyringVersion;
    }

    public function keyringFile(): string
    {
        return $this->config['keyring']['file'];
    }

    public function passwordCredential(): string
    {
        return $this->config['keyring']['password_credential'];
    }

    public function archiveDirectory(): string
    {
        return $this->config['paths']['archive'];
    }

    public function journalFile(): string
    {
        return $this->config['paths']['journal'];
    }

    public function lockFile(): string
    {
        return $this->config['paths']['lock'];
    }

    public function incomingDirectory(): string
    {
        return $this->config['paths']['incoming'];
    }

    public function requestsDirectory(): string
    {
        return $this->config['paths']['requests'];
    }

    public function incomingMode(): int
    {
        return $this->incomingMode;
    }

    public function maxPackagesPerRun(): int
    {
        return $this->config['max_packages_per_run'];
    }

    public function timeoutSeconds(): int
    {
        return $this->config['http']['timeout_seconds'];
    }

    public function connectTimeoutSeconds(): int
    {
        return $this->config['http']['connect_timeout_seconds'];
    }

    /** @return array<string, mixed> */
    private static function configSchema(): array
    {
        return [
            'environment' => self::STRING,
            'profile' => self::STRING,
            'bank' => ['url' => self::STRING, 'host_id' => self::STRING, 'partner_id' => self::STRING, 'user_id' => self::STRING],
            self::OPTIONAL_SECTION => array_fill_keys(BtdParameters::KEYS, self::STRING),
            'bank_key_digests' => array_fill_keys(self::ROLES, self::STRING),
            'keyring' => ['file' => self::STRING, 'password_credential' => self::STRING],
            'paths' => array_fill_keys(array_merge(self::DIRECTORIES, self::FILES_IN_EXISTING_DIRECTORY), self::STRING),
            'incoming_mode' => self::STRING,
            'max_packages_per_run' => self::POSITIVE_INT,
            'http' => ['timeout_seconds' => self::POSITIVE_INT, 'connect_timeout_seconds' => self::POSITIVE_INT],
        ];
    }

    /** @return array<string, mixed> */
    private static function profileSchema(): array
    {
        return [
            'ebics_version' => self::STRING,
            self::OPTIONAL_SECTION => array_fill_keys(BtdParameters::KEYS, self::STRING),
            'allowed_hosts' => self::STRING_LIST,
        ];
    }

    /** @return array<string, mixed> */
    private static function readJson(string $file, string $reason): array
    {
        $content = is_file($file) ? @file_get_contents($file) : false;
        if ($content === false) {
            throw new ReceiverFailure($reason);
        }
        try {
            $data = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $invalid) {
            throw new ReceiverFailure($reason);
        }
        if (!is_array($data)) {
            throw new ReceiverFailure($reason);
        }
        return $data;
    }

    /**
     * Brak, nadmiar, typ i pustość kluczy wg schematu. Pola sekcji opcjonalnej mogą nie wystąpić.
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed> $schema
     */
    private static function checkSchema(array $data, array $schema, string $prefix, string $path): void
    {
        foreach (array_keys($data) as $key) {
            if (!array_key_exists($key, $schema)) {
                throw new ReceiverFailure($prefix . '_unknown:' . $path . $key);
            }
        }
        $optional = $path === self::OPTIONAL_SECTION . '.';
        foreach ($schema as $key => $type) {
            $keyPath = $path . $key;
            if (!array_key_exists($key, $data)) {
                if ($optional || ($path === '' && $key === self::OPTIONAL_SECTION)) {
                    continue;
                }
                throw new ReceiverFailure($prefix . '_missing:' . $keyPath);
            }
            $value = $data[$key];
            if (is_array($type)) {
                if (!is_array($value) || ($value !== [] && array_values($value) === $value)) {
                    throw new ReceiverFailure($prefix . '_type:' . $keyPath);
                }
                self::checkSchema($value, $type, $prefix, $keyPath . '.');
                continue;
            }
            self::checkValue($value, $type, $prefix, $keyPath);
        }
    }

    /** @param mixed $value */
    private static function checkValue($value, string $type, string $prefix, string $path): void
    {
        if ($type === self::STRING_LIST) {
            if (!is_array($value) || array_values($value) !== $value) {
                throw new ReceiverFailure($prefix . '_type:' . $path);
            }
            foreach ($value as $item) {
                self::checkValue($item, self::STRING, $prefix, $path);
            }
            return;
        }
        $valid = $type === self::STRING ? is_string($value) : is_int($value);
        if (!$valid) {
            throw new ReceiverFailure($prefix . '_type:' . $path);
        }
        if ($value === '' || ($type === self::POSITIVE_INT && $value <= 0)) {
            throw new ReceiverFailure($prefix . '_value:' . $path);
        }
    }

    private function checkEnvironment(): void
    {
        $environment = $this->config['environment'];
        if (!in_array($environment, self::ENVIRONMENTS, true)) {
            throw new ReceiverFailure('config_value:environment');
        }
        if ($environment === self::ENVIRONMENT_TEST) {
            throw new ReceiverFailure('test_environment_with_keys');
        }
    }

    /** @return array<string, mixed> */
    private function loadProfile(string $profilesDirectory): array
    {
        $name = $this->config['profile'];
        if (preg_match(self::PROFILE_NAME_PATTERN, $name) !== 1) {
            throw new ReceiverFailure('config_value:profile');
        }
        $file = $profilesDirectory . '/' . $name . self::PROFILE_EXTENSION;
        if (!is_file($file)) {
            throw new ReceiverFailure('profile_unknown');
        }
        $profile = self::readJson($file, 'profile_unreadable');
        self::checkSchema($profile, self::profileSchema(), 'profile', '');
        if (!isset(self::EBICS_VERSIONS[$profile['ebics_version']])) {
            throw new ReceiverFailure('ebics_version_unsupported');
        }
        $this->keyringVersion = self::EBICS_VERSIONS[$profile['ebics_version']];
        return $profile;
    }

    /**
     * Tylko `https` bez danych logowania w adresie, host z listy profilu (§8.5). Pusta lista profilu
     * odrzuca każdy host: adres serwera zna dopiero list banku (W-1).
     *
     * @param list<string> $allowedHosts
     */
    private function checkBankUrl(array $allowedHosts): void
    {
        $url = $this->bankUrl();
        $parts = parse_url($url);
        // Znaki, przy których parsery adresów różnią się co do hosta, są odrzucane w całości;
        // port tylko domyślny (jawny port to inny serwer niż ten z listu banku).
        if (!is_array($parts) || strtolower($parts['scheme'] ?? '') !== self::URL_SCHEME || !isset($parts['host'])
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])
            || strpbrk($url, self::URL_FORBIDDEN_CHARACTERS) !== false) {
            throw new ReceiverFailure('bank_url_not_allowed');
        }
        if (!in_array(strtolower($parts['host']), array_map('strtolower', $allowedHosts), true)) {
            throw new ReceiverFailure('bank_host_not_allowed');
        }
    }

    private function checkDigests(): void
    {
        foreach (self::ROLES as $role) {
            $digest = BankKeyVerifier::normalizeDigest($this->config['bank_key_digests'][$role]);
            if ($digest === null) {
                throw new ReceiverFailure('config_value:bank_key_digests.' . $role);
            }
            $this->digests[$role] = $digest;
        }
    }

    private function checkKeyringAndPaths(): void
    {
        if (preg_match(self::CREDENTIAL_NAME_PATTERN, $this->passwordCredential()) !== 1) {
            throw new ReceiverFailure('config_value:keyring.password_credential');
        }
        if (preg_match(self::MODE_PATTERN, $this->config['incoming_mode']) !== 1) {
            throw new ReceiverFailure('config_value:incoming_mode');
        }
        $this->incomingMode = (int) octdec($this->config['incoming_mode']);
        if (($this->incomingMode & ProtectedPath::FOREIGN_WRITE) !== 0) {
            throw new ReceiverFailure('config_value:incoming_mode');
        }
        foreach ($this->config['paths'] as $key => $path) {
            if (!self::isAbsolute($path)) {
                throw new ReceiverFailure('config_value:paths.' . $key);
            }
            $directory = in_array($key, self::DIRECTORIES, true) ? $path : dirname($path);
            if (!is_dir($directory)) {
                throw new ReceiverFailure('path_missing:paths.' . $key);
            }
            if (in_array($key, self::PROTECTED_DIRECTORIES, true)) {
                ProtectedPath::check($directory, 'paths.' . $key);
            }
        }
        $keyring = $this->keyringFile();
        if (!self::isAbsolute($keyring)) {
            throw new ReceiverFailure('config_value:keyring.file');
        }
        if (!is_file($keyring)) {
            throw new ReceiverFailure('keyring_missing');
        }
        if ((fileperms($keyring) & self::GROUP_AND_OTHER_BITS) !== 0) {
            throw new ReceiverFailure('keyring_permissions_too_open');
        }
        ProtectedPath::checkFile($keyring, 'keyring.file');
    }

    private static function isAbsolute(string $path): bool
    {
        return strpos($path, '/') === 0;
    }
}
