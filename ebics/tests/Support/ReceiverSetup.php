<?php

namespace BankImport\Ebics\Tests\Support;

use BankImport\Tests\Support\Ebics\ReceiverWorkspace;

/**
 * Instalacja odbiornika w katalogu tymczasowym: katalogi z ReceiverWorkspace (rdzeń D6-2a), profil
 * banku testowego, plik kluczy fikcyjnego użytkownika (0600), poświadczenie z hasłem jak od systemd
 * (`$CREDENTIALS_DIRECTORY`) i plik konfiguracyjny JSON. Wszystko fikcyjne; remove() usuwa całość.
 */
final class ReceiverSetup
{
    public const PROFILE = 'testbank';
    public const CREDENTIAL = 'ebics-keyring';
    public const PROFILE_BTD = [
        'service_name' => 'EOP',
        'scope' => 'CH',
        'message_name' => 'camt.053',
        'container' => 'ZIP',
    ];
    public const MESSAGE_VERSION = '08';
    public const KEYRING_MODE = 0600;
    /** Konfiguracja i poświadczenie: zapis tylko dla właściciela, niezależnie od umask procesu testów. */
    public const PRIVATE_MODE = 0600;

    public ReceiverWorkspace $ws;
    public string $profiles;
    public string $credentials;
    public string $keys;
    public string $keyringFile;
    public string $configFile;

    public function __construct()
    {
        $this->ws = new ReceiverWorkspace();
        $this->profiles = $this->ws->root . '/profiles';
        $this->credentials = $this->ws->root . '/credentials';
        mkdir($this->profiles, 0700);
        mkdir($this->credentials, 0700);
        $this->writeProfile(self::PROFILE, [
            'ebics_version' => '3.0',
            'btd' => self::PROFILE_BTD,
            'allowed_hosts' => [EbicsTestKeys::HOST],
        ]);
        file_put_contents($this->credentials . '/' . self::CREDENTIAL, EbicsTestKeys::USER_PASSWORD);
        chmod($this->credentials . '/' . self::CREDENTIAL, self::PRIVATE_MODE);
        $this->keys = $this->ws->root . '/keys';
        mkdir($this->keys, 0700);
        $this->keyringFile = $this->keys . '/keyring.json';
        file_put_contents($this->keyringFile, json_encode(EbicsTestKeys::get()->keyringData(), JSON_THROW_ON_ERROR));
        chmod($this->keyringFile, self::KEYRING_MODE);
        $this->configFile = $this->ws->root . '/receiver.json';
        $this->writeConfig($this->config());
    }

    /** @return array<string, mixed> konfiguracja wzorcowa, przyjmowana przez ReceiverConfig */
    public function config(): array
    {
        return [
            'environment' => 'production',
            'profile' => self::PROFILE,
            'bank' => [
                'url' => EbicsTestKeys::URL,
                'host_id' => EbicsTestKeys::HOST_ID,
                'partner_id' => EbicsTestKeys::PARTNER_ID,
                'user_id' => EbicsTestKeys::USER_ID,
            ],
            'btd' => ['message_version' => self::MESSAGE_VERSION],
            'bank_key_digests' => EbicsTestKeys::get()->bankDigests(),
            'keyring' => ['file' => $this->keyringFile, 'password_credential' => self::CREDENTIAL],
            'paths' => [
                'archive' => $this->ws->archive,
                'journal' => $this->ws->journalFile,
                'lock' => $this->ws->lockFile,
                'incoming' => $this->ws->incoming,
                'requests' => $this->ws->requests,
            ],
            'incoming_mode' => '0640',
            'max_packages_per_run' => 3,
            'http' => ['timeout_seconds' => 60, 'connect_timeout_seconds' => 10],
        ];
    }

    /** @param array<string, mixed> $config */
    public function writeConfig(array $config): void
    {
        file_put_contents($this->configFile, json_encode($config, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        chmod($this->configFile, self::PRIVATE_MODE);
    }

    /** @param array<string, mixed> $profile */
    public function writeProfile(string $name, array $profile): void
    {
        file_put_contents($this->profiles . '/' . $name . '.json', json_encode($profile, JSON_THROW_ON_ERROR));
    }

    public function remove(): void
    {
        $this->ws->remove();
    }
}
