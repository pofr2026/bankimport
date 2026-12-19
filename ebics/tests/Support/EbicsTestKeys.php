<?php

namespace BankImport\Ebics\Tests\Support;

use EbicsApi\Ebics\EbicsClient;
use EbicsApi\Ebics\Factories\Crypt\RSAFactory;
use EbicsApi\Ebics\Factories\SignatureFactory;
use EbicsApi\Ebics\Models\Bank;
use EbicsApi\Ebics\Models\Crypt\KeyPair;
use EbicsApi\Ebics\Models\Keyring;
use EbicsApi\Ebics\Models\User;
use EbicsApi\Ebics\Models\X509\BankX509Generator;
use EbicsApi\Ebics\Services\ArrayKeyringManager;
use EbicsApi\Ebics\Services\CryptService;
use EbicsApi\Ebics\Services\Processor\AESEncryptor;
use EbicsApi\Ebics\Services\Processor\Base64Encoder;
use EbicsApi\Ebics\Services\RandomService;
use EbicsApi\Ebics\Services\TransactionKeyResolver;

/**
 * Fikcyjny bank i użytkownik EBICS 3.0 z kluczami i certyfikatami X.509 wygenerowanymi lokalnie
 * (jak w próbie S-1, docs/spikes/ebics-s1/). Generowane raz na proces (ok. 1 s), każdy test dostaje
 * świeży plik kluczy odtworzony z danych. Żaden klucz nie opuszcza procesu testów.
 */
final class EbicsTestKeys
{
    public const HOST_ID = 'FAKEHOST';
    public const PARTNER_ID = 'FAKEPARTNER';
    public const USER_ID = 'FAKEUSER';
    /** Domena zastrzeżona (RFC 2606): nigdy nie istnieje; klient HTTP w testach i tak jest atrapą. */
    public const URL = 'https://ebics.bank.invalid/ebicsweb';
    public const HOST = 'ebics.bank.invalid';
    public const USER_PASSWORD = 'fikcyjne-haslo-uzytkownika';
    public const BANK_PASSWORD = 'fikcyjne-haslo-banku';

    private static ?self $instance = null;

    /** @var array<string, mixed> */
    private array $keyringData;
    private KeyPair $bankAuthentication;
    private string $foreignCertificate;
    private CryptService $crypt;

    private function __construct()
    {
        $aes = new AESEncryptor(new TransactionKeyResolver());
        $rsa = new RSAFactory($aes);
        $this->crypt = new CryptService($rsa, $aes, new RandomService(), new Base64Encoder());
        $signatures = new SignatureFactory($rsa);

        $keyring = new Keyring(Keyring::VERSION_30);
        $keyring->setPassword(self::USER_PASSWORD);
        $x509 = new BankX509Generator();
        $x509->setCertificateOptionsByBank(self::bank());
        $keyring->setCertificateGenerator($x509);
        (new EbicsClient(self::bank(), self::user(), $keyring))->createUserSignatures();

        // Stan jak po HPB: w pliku kluczy tylko klucze publiczne i certyfikaty banku.
        $this->bankAuthentication = $this->crypt->generateKeyPair(self::BANK_PASSWORD);
        $bankEncryption = $this->crypt->generateKeyPair(self::BANK_PASSWORD);
        $bankX = $signatures->createSignatureX($this->bankAuthentication->getPublicKey());
        $bankX->setCertificateContent($signatures->createSignatureXFromKeys($this->bankAuthentication, $x509)->getCertificateContent());
        $bankE = $signatures->createSignatureE($bankEncryption->getPublicKey());
        $bankE->setCertificateContent($signatures->createSignatureEFromKeys($bankEncryption, $x509)->getCertificateContent());
        $keyring->setBankSignatureX($bankX);
        $keyring->setBankSignatureE($bankE);

        // Certyfikat obcego klucza: do podmiany w testach niezgodności.
        $this->foreignCertificate = (string) $signatures
            ->createSignatureXFromKeys($this->crypt->generateKeyPair(self::BANK_PASSWORD), $x509)
            ->getCertificateContent();

        $data = [];
        (new ArrayKeyringManager())->saveKeyring($keyring, $data);
        $this->keyringData = $data;
    }

    public static function get(): self
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    public static function bank(): Bank
    {
        return new Bank(self::HOST_ID, self::URL);
    }

    public static function user(): User
    {
        return new User(self::PARTNER_ID, self::USER_ID);
    }

    /** Świeży plik kluczy (zmiany w teście nie przechodzą do następnego). */
    public function keyring(): Keyring
    {
        return (new ArrayKeyringManager())->loadKeyring($this->keyringData, self::USER_PASSWORD, Keyring::VERSION_30);
    }

    /** @return array<string, mixed> dane pliku kluczy w formacie FileKeyringManager */
    public function keyringData(): array
    {
        return $this->keyringData;
    }

    public function crypt(): CryptService
    {
        return $this->crypt;
    }

    public function bankAuthenticationKeys(): KeyPair
    {
        return $this->bankAuthentication;
    }

    public function foreignCertificate(): string
    {
        return $this->foreignCertificate;
    }

    /**
     * Skróty certyfikatów banku policzone niezależnie od kodu odbiornika: SHA-256 certyfikatu DER
     * (openssl), szesnastkowo — tak, jak drukuje je list banku dla EBICS 3.0 (§20.1).
     *
     * @return array{authentication: string, encryption: string}
     */
    public function bankDigests(): array
    {
        $keyring = $this->keyring();
        return [
            'authentication' => (string) openssl_x509_fingerprint((string) $keyring->getBankSignatureX()->getCertificateContent(), 'sha256'),
            'encryption' => (string) openssl_x509_fingerprint((string) $keyring->getBankSignatureE()->getCertificateContent(), 'sha256'),
        ];
    }

    public function fakeBank(): FakeEbicsBank
    {
        return new FakeEbicsBank($this->crypt, $this->bankAuthentication, self::BANK_PASSWORD, $this->keyring()->getUserSignatureE()->getPublicKey());
    }
}
