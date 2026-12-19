<?php

namespace BankImport\Ebics;

use EbicsApi\Ebics\Contracts\SignatureInterface;
use EbicsApi\Ebics\Factories\Crypt\RSAFactory;
use EbicsApi\Ebics\Models\Keyring;
use EbicsApi\Ebics\Services\CryptService;
use EbicsApi\Ebics\Services\DigestResolverV3;
use EbicsApi\Ebics\Services\Processor\AESEncryptor;
use EbicsApi\Ebics\Services\Processor\Base64Encoder;
use EbicsApi\Ebics\Services\RandomService;
use EbicsApi\Ebics\Services\TransactionKeyResolver;

/**
 * Niezależna weryfikacja kluczy banku przed każdym zleceniem (docs/specs/odbior-ebics.md §8.3, EB-17).
 * Biblioteka ufa kluczom z pliku kluczy (pobranym przez HPB), więc odbiornik porównuje je z wzorcami
 * uzyskanymi inną drogą (list banku), wpisanymi do konfiguracji.
 *
 * Skrót liczy ten sam `DigestResolverV3::confirmDigest()`, którym biblioteka drukuje list
 * inicjalizacyjny dla EBICS 3.0: SHA-256 certyfikatu X.509 (DER), szesnastkowo (§20.1; do sprawdzenia
 * z listem banku w W-1). Biblioteka weryfikuje podpis banku kluczem z pola klucza, nie z certyfikatu,
 * a plik kluczy przechowuje oba osobno, więc sprawdzana jest też ich zgodność.
 */
final class BankKeyVerifier
{
    public const AUTHENTICATION = 'authentication';
    public const ENCRYPTION = 'encryption';
    /** SHA-256 szesnastkowo. */
    private const DIGEST_PATTERN = '/\A[0-9a-f]{64}\z/';
    /** Znaki rozdzielające w zapisie skrótu z listu banku (pary znaków, czasem dwukropki). */
    private const DIGEST_SEPARATORS = [' ', ':', "\t", "\n", "\r"];

    /** @var array<string, string|null> */
    private array $expected = [];
    private CryptService $crypt;

    /** @param array<string, mixed> $expectedDigests wzorce wg roli (AUTHENTICATION, ENCRYPTION) */
    public function __construct(array $expectedDigests)
    {
        foreach ([self::AUTHENTICATION, self::ENCRYPTION] as $role) {
            $value = $expectedDigests[$role] ?? null;
            $this->expected[$role] = is_string($value) ? self::normalizeDigest($value) : null;
        }
        // Ten sam zestaw usług kryptograficznych, który składa EbicsClient.
        $aes = new AESEncryptor(new TransactionKeyResolver());
        $this->crypt = new CryptService(new RSAFactory($aes), $aes, new RandomService(), new Base64Encoder());
    }

    /** Zapis z listu banku (wielkie litery, spacje, dwukropki) → 64 znaki szesnastkowe; null gdy niepoprawny. */
    public static function normalizeDigest(string $digest): ?string
    {
        $normalized = strtolower(str_replace(self::DIGEST_SEPARATORS, '', $digest));
        return preg_match(self::DIGEST_PATTERN, $normalized) === 1 ? $normalized : null;
    }

    /** @throws ReceiverFailure gdy którykolwiek klucz banku nie odpowiada wzorcowi; nic nie zostało wysłane */
    public function verify(Keyring $keyring): void
    {
        $this->verifyKey(self::AUTHENTICATION, $keyring->getBankSignatureX());
        $this->verifyKey(self::ENCRYPTION, $keyring->getBankSignatureE());
    }

    private function verifyKey(string $role, ?SignatureInterface $signature): void
    {
        $expected = $this->expected[$role];
        if ($expected === null) {
            throw new ReceiverFailure('bank_key_expected_missing');
        }
        $certificate = $signature === null ? null : $signature->getCertificateContent();
        if ($certificate === null || $certificate === '') {
            throw new ReceiverFailure('bank_key_missing');
        }
        try {
            $actual = (new DigestResolverV3($this->crypt))->confirmDigest($signature);
        } catch (\Throwable $unreadable) {
            throw new ReceiverFailure('bank_key_unreadable');
        }
        if (!hash_equals($expected, $actual)) {
            throw new ReceiverFailure('bank_key_mismatch');
        }
        if (!$this->keyMatchesCertificate($signature, $certificate)) {
            throw new ReceiverFailure('bank_key_certificate_mismatch');
        }
    }

    /** Moduł i wykładnik klucza z pliku kluczy = moduł i wykładnik klucza z certyfikatu. */
    private function keyMatchesCertificate(SignatureInterface $signature, string $certificate): bool
    {
        $certificateKey = @openssl_pkey_get_public($certificate);
        $details = $certificateKey === false ? false : openssl_pkey_get_details($certificateKey);
        if ($details === false || !isset($details['rsa']['n'], $details['rsa']['e'])) {
            return false;
        }
        try {
            $stored = $this->crypt->decomposePublicKey($signature->getPublicKey());
        } catch (\Throwable $unreadable) {
            return false;
        }
        return hash_equals(ltrim($details['rsa']['n'], "\0"), ltrim($stored['m'], "\0"))
            && hash_equals(ltrim($details['rsa']['e'], "\0"), ltrim($stored['e'], "\0"));
    }
}
