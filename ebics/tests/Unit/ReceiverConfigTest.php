<?php

namespace BankImport\Ebics\Tests\Unit;

use BankImport\Ebics\ReceiverConfig;
use BankImport\Ebics\ReceiverFailure;
use BankImport\Ebics\Tests\Support\EbicsTestKeys;
use BankImport\Ebics\Tests\Support\ReceiverSetup;
use PHPUnit\Framework\TestCase;

/**
 * Konfiguracja odbiornika i kontrole startu (docs/specs/odbior-ebics.md §8.5, §10, EB-19, §20 B-11…B-13).
 * Każda odmowa ma kod i ścieżkę klucza, nigdy wartość.
 */
class ReceiverConfigTest extends TestCase
{
    /** Profil pierwszego banku w repozytorium. */
    private const FIRST_BANK_PROFILE = 'postfinance';

    private ReceiverSetup $setup;

    protected function setUp(): void
    {
        $this->setup = new ReceiverSetup();
    }

    protected function tearDown(): void
    {
        $this->setup->remove();
    }

    private static function repositoryProfiles(): string
    {
        return dirname(__DIR__, 2) . '/profiles';
    }

    private function load(?string $profiles = null): ReceiverConfig
    {
        return ReceiverConfig::load($this->setup->configFile, $profiles ?? $this->setup->profiles);
    }

    /** @param callable(array): array $change */
    private function loadChanged(callable $change): ReceiverConfig
    {
        $this->setup->writeConfig($change($this->setup->config()));
        return $this->load();
    }

    /** @param callable(array): array $change */
    private function assertRefused(string $reason, callable $change, ?string $profiles = null): void
    {
        $config = $change($this->setup->config());
        $this->setup->writeConfig($config);
        try {
            $this->load($profiles);
            $this->fail('oczekiwana odmowa: ' . $reason);
        } catch (ReceiverFailure $failure) {
            $this->assertSame($reason, $failure->reason());
            $this->assertStringNotContainsString(EbicsTestKeys::HOST, $failure->getMessage(), 'odmowa bez wartości');
        }
    }

    public function test_b11_reference_configuration_loads(): void
    {
        $config = $this->load();

        $this->assertSame(EbicsTestKeys::URL, $config->bankUrl());
        $this->assertSame(EbicsTestKeys::HOST_ID, $config->hostId());
        $this->assertSame(EbicsTestKeys::PARTNER_ID, $config->partnerId());
        $this->assertSame(EbicsTestKeys::USER_ID, $config->userId());
        $this->assertEquals(ReceiverSetup::PROFILE_BTD + ['message_version' => ReceiverSetup::MESSAGE_VERSION], $config->btd()->toArray());
        $this->assertSame(EbicsTestKeys::get()->bankDigests(), $config->bankKeyDigests());
        $this->assertSame($this->setup->keyringFile, $config->keyringFile());
        $this->assertSame(ReceiverSetup::CREDENTIAL, $config->passwordCredential());
        $this->assertSame($this->setup->ws->archive, $config->archiveDirectory());
        $this->assertSame($this->setup->ws->journalFile, $config->journalFile());
        $this->assertSame($this->setup->ws->lockFile, $config->lockFile());
        $this->assertSame($this->setup->ws->incoming, $config->incomingDirectory());
        $this->assertSame($this->setup->ws->requests, $config->requestsDirectory());
        $this->assertSame(0640, $config->incomingMode());
        $this->assertSame(3, $config->maxPackagesPerRun());
        $this->assertSame(60, $config->timeoutSeconds());
        $this->assertSame(10, $config->connectTimeoutSeconds());
    }

    public function test_b11_configuration_overrides_profile_btd_defaults(): void
    {
        $config = $this->setup->config();
        $config['btd']['scope'] = 'DE';
        $this->setup->writeConfig($config);

        $this->assertSame('DE', $this->load()->btd()->toArray()['scope']);
    }

    public function test_b11_bank_letter_digest_notation_is_normalised(): void
    {
        $config = $this->setup->config();
        $config['bank_key_digests']['authentication'] = strtoupper(implode(' ', str_split($config['bank_key_digests']['authentication'], 2)));
        $this->setup->writeConfig($config);

        $this->assertSame(EbicsTestKeys::get()->bankDigests(), $this->load()->bankKeyDigests());
    }

    public function test_b11_missing_key_is_refused_with_its_path(): void
    {
        $this->assertRefused('config_missing:bank.host_id', static function (array $c): array {
            unset($c['bank']['host_id']);
            return $c;
        });
    }

    public function test_b11_unknown_key_is_refused(): void
    {
        $this->assertRefused('config_unknown:bank.password', static function (array $c): array {
            $c['bank']['password'] = 'nie tutaj';
            return $c;
        });
    }

    public function test_b11_wrong_type_or_empty_value_is_refused(): void
    {
        $this->assertRefused('config_type:max_packages_per_run', static function (array $c): array {
            $c['max_packages_per_run'] = '3';
            return $c;
        });
        $this->assertRefused('config_value:max_packages_per_run', static function (array $c): array {
            $c['max_packages_per_run'] = 0;
            return $c;
        });
        $this->assertRefused('config_value:bank.user_id', static function (array $c): array {
            $c['bank']['user_id'] = '';
            return $c;
        });
        $this->assertRefused('config_value:incoming_mode', static function (array $c): array {
            $c['incoming_mode'] = '640';
            return $c;
        });
    }

    public function test_b11_unreadable_json_is_refused(): void
    {
        file_put_contents($this->setup->configFile, '{"environment": ');

        try {
            $this->load();
            $this->fail('oczekiwana odmowa');
        } catch (ReceiverFailure $failure) {
            $this->assertSame('config_unreadable', $failure->reason());
        }
    }

    public function test_b11_malformed_bank_key_digest_is_refused(): void
    {
        $this->assertRefused('config_value:bank_key_digests.encryption', static function (array $c): array {
            $c['bank_key_digests']['encryption'] = 'abc';
            return $c;
        });
    }

    public function test_b11_missing_directory_is_refused(): void
    {
        $this->assertRefused('path_missing:paths.archive', function (array $c): array {
            $c['paths']['archive'] = $this->setup->ws->root . '/nie-ma';
            return $c;
        });
    }

    public function test_b11_unknown_or_unsafe_profile_name_is_refused(): void
    {
        $this->assertRefused('profile_unknown', static function (array $c): array {
            $c['profile'] = 'nieznany';
            return $c;
        });
        $this->assertRefused('config_value:profile', static function (array $c): array {
            $c['profile'] = '../testbank';
            return $c;
        });
    }

    public function test_b12_test_environment_never_starts_with_keys(): void
    {
        $this->assertRefused('test_environment_with_keys', static function (array $c): array {
            $c['environment'] = 'test';
            return $c;
        });
        $this->assertRefused('config_value:environment', static function (array $c): array {
            $c['environment'] = 'staging';
            return $c;
        });
    }

    public function test_b12_bank_host_must_be_on_the_profile_list(): void
    {
        $this->assertRefused('bank_host_not_allowed', static function (array $c): array {
            $c['bank']['url'] = 'https://other.bank.invalid/ebicsweb';
            return $c;
        });
        $this->setup->writeProfile(ReceiverSetup::PROFILE, [
            'ebics_version' => '3.0', 'btd' => ReceiverSetup::PROFILE_BTD, 'allowed_hosts' => [],
        ]);
        $this->assertRefused('bank_host_not_allowed', static fn(array $c): array => $c);
    }

    public function test_b12_bank_url_must_be_plain_https(): void
    {
        $this->assertRefused('bank_url_not_allowed', static function (array $c): array {
            $c['bank']['url'] = 'http://' . EbicsTestKeys::HOST . '/ebicsweb';
            return $c;
        });
        $this->assertRefused('bank_url_not_allowed', static function (array $c): array {
            $c['bank']['url'] = 'https://user:secret@' . EbicsTestKeys::HOST . '/ebicsweb';
            return $c;
        });
    }

    /** Bramka 2 (D6-2b, G2-6): port jawny, kropka na końcu, sztuczki z `\\` i `#@` są odrzucane. */
    public function test_b12_bank_url_tricks_are_refused(): void
    {
        foreach ([
            'https://' . EbicsTestKeys::HOST . ':8443/ebicsweb',
            'https://' . EbicsTestKeys::HOST . './ebicsweb',
            'https://' . EbicsTestKeys::HOST . '\\@other.bank.invalid/ebicsweb',
            'https://other.bank.invalid#@' . EbicsTestKeys::HOST . '/ebicsweb',
        ] as $url) {
            try {
                $this->loadChanged(static function (array $c) use ($url): array {
                    $c['bank']['url'] = $url;
                    return $c;
                });
                $this->fail('accepted: ' . $url);
            } catch (ReceiverFailure $refused) {
                $this->assertContains($refused->reason(), ['bank_url_not_allowed', 'bank_host_not_allowed'], $url);
            }
        }
    }

    /** Wielkość liter w schemacie i nazwie hosta nie ma znaczenia (RFC 3986). */
    public function test_b12_scheme_and_host_are_case_insensitive(): void
    {
        $config = $this->loadChanged(static function (array $c): array {
            $c['bank']['url'] = 'HTTPS://' . strtoupper(EbicsTestKeys::HOST) . '/ebicsweb';
            return $c;
        });
        $this->assertInstanceOf(ReceiverConfig::class, $config);
    }

    /** Bramka 2 (D6-2b, G2-5): kopii w `incoming/` nie może zmienić nikt poza odbiornikiem. */
    public function test_b11_incoming_mode_with_group_or_other_write_is_refused(): void
    {
        foreach (['0660', '0646', '0666'] as $mode) {
            $this->assertRefused('config_value:incoming_mode', static function (array $c) use ($mode): array {
                $c['incoming_mode'] = $mode;
                return $c;
            });
        }
    }

    public function test_b12_keyring_must_exist_and_be_private(): void
    {
        chmod($this->setup->keyringFile, 0644);
        $this->assertRefused('keyring_permissions_too_open', static fn(array $c): array => $c);

        unlink($this->setup->keyringFile);
        $this->assertRefused('keyring_missing', static fn(array $c): array => $c);
    }

    public function test_b12_unsupported_ebics_version_is_refused(): void
    {
        $this->setup->writeProfile(ReceiverSetup::PROFILE, [
            'ebics_version' => '2.5', 'btd' => ReceiverSetup::PROFILE_BTD, 'allowed_hosts' => [EbicsTestKeys::HOST],
        ]);

        $this->assertRefused('ebics_version_unsupported', static fn(array $c): array => $c);
    }

    public function test_b13_first_bank_profile_has_btd_parameters_and_no_hosts_yet(): void
    {
        $profile = json_decode((string) file_get_contents(self::repositoryProfiles() . '/' . self::FIRST_BANK_PROFILE . '.json'), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame('3.0', $profile['ebics_version']);
        $this->assertSame(['service_name' => 'EOP', 'scope' => 'CH', 'message_name' => 'camt.053', 'container' => 'ZIP'], $profile['btd']);
        $this->assertSame([], $profile['allowed_hosts'], 'host dopiero z listu banku (W-1)');
    }

    public function test_b13_first_bank_profile_refuses_start_until_completed(): void
    {
        $this->assertRefused('btd_incomplete:message_version', static function (array $c): array {
            $c['profile'] = self::FIRST_BANK_PROFILE;
            unset($c['btd']);
            return $c;
        }, self::repositoryProfiles());
        $this->assertRefused('bank_host_not_allowed', static function (array $c): array {
            $c['profile'] = self::FIRST_BANK_PROFILE;
            return $c;
        }, self::repositoryProfiles());
    }
}
