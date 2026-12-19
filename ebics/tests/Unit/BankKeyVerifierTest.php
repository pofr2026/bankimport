<?php

namespace BankImport\Ebics\Tests\Unit;

use BankImport\Ebics\BankKeyVerifier;
use BankImport\Ebics\ReceiverFailure;
use BankImport\Ebics\Tests\Support\EbicsTestKeys;
use BankImport\Ebics\Tests\Support\FakeEbicsBank;
use BankImport\Ebics\Tests\Support\FictitiousPackage;
use EbicsApi\Ebics\Models\Keyring;
use PHPUnit\Framework\TestCase;

/**
 * Weryfikacja kluczy banku przed każdym zleceniem (docs/specs/odbior-ebics.md §8.3, EB-17, §20 B-9):
 * niezgodność albo brak wzorca → żadne żądanie nie wychodzi do banku.
 */
class BankKeyVerifierTest extends TestCase
{
    private FakeEbicsBank $bank;
    private EbicsTestKeys $keys;

    protected function setUp(): void
    {
        $this->keys = EbicsTestKeys::get();
        $this->bank = $this->keys->fakeBank();
        $this->bank->packages = [FictitiousPackage::zip('B9')];
    }

    private function download(?Keyring $keyring, array $digests): bool
    {
        return EbicsLibraryTransportTest::transport($this->bank, $keyring, $digests)
            ->downloadOne(static fn(): bool => true)
            ->hadData();
    }

    private function assertNothingSent(string $reason, ?Keyring $keyring, array $digests): void
    {
        try {
            $this->download($keyring, $digests);
            $this->fail('oczekiwana odmowa: ' . $reason);
        } catch (ReceiverFailure $failure) {
            $this->assertSame($reason, $failure->reason());
        }
        $this->assertSame([], $this->bank->requests, 'żadne żądanie nie może wyjść do banku');
    }

    /** Inny poprawny skrót: ostatni znak zmieniony. */
    private static function altered(string $digest): string
    {
        return substr($digest, 0, -1) . ($digest[strlen($digest) - 1] === '0' ? '1' : '0');
    }

    public function test_b9_matching_digests_let_the_download_through(): void
    {
        $this->assertTrue($this->download(null, $this->keys->bankDigests()));
        $this->assertSame([FakeEbicsBank::PHASE_INITIALISATION, FakeEbicsBank::PHASE_RECEIPT], $this->bank->phases());
    }

    public function test_b9_bank_letter_notation_is_accepted(): void
    {
        $letter = array_map(static fn(string $hex): string => strtoupper(implode(' ', str_split($hex, 2))), $this->keys->bankDigests());

        $this->assertTrue($this->download(null, $letter));
    }

    public function test_b9_authentication_digest_mismatch_sends_nothing(): void
    {
        $digests = $this->keys->bankDigests();
        $digests['authentication'] = self::altered($digests['authentication']);

        $this->assertNothingSent('bank_key_mismatch', null, $digests);
    }

    public function test_b9_encryption_digest_mismatch_sends_nothing(): void
    {
        $digests = $this->keys->bankDigests();
        $digests['encryption'] = self::altered($digests['encryption']);

        $this->assertNothingSent('bank_key_mismatch', null, $digests);
    }

    public function test_b9_missing_expected_digest_sends_nothing(): void
    {
        $digests = $this->keys->bankDigests();
        unset($digests['encryption']);

        $this->assertNothingSent('bank_key_expected_missing', null, $digests);
    }

    public function test_b9_keyring_without_bank_keys_sends_nothing(): void
    {
        $keyring = $this->keys->keyring();
        $keyring->setBankSignatureX(null);

        $this->assertNothingSent('bank_key_missing', $keyring, $this->keys->bankDigests());
    }

    public function test_b9_public_key_other_than_the_certificate_key_sends_nothing(): void
    {
        // Certyfikat obcego klucza ze zgodnym wzorcem: sam skrót by przeszedł, ale biblioteka
        // weryfikowałaby podpis kluczem z pola klucza, którego certyfikat nie poświadcza.
        $keyring = $this->keys->keyring();
        $keyring->getBankSignatureX()->setCertificateContent($this->keys->foreignCertificate());
        $digests = $this->keys->bankDigests();
        $digests['authentication'] = (string) openssl_x509_fingerprint($this->keys->foreignCertificate(), 'sha256');

        $this->assertNothingSent('bank_key_certificate_mismatch', $keyring, $digests);
    }

    public function test_b9_digest_normalisation_rejects_malformed_values(): void
    {
        $this->assertNull(BankKeyVerifier::normalizeDigest('abc'));
        $this->assertNull(BankKeyVerifier::normalizeDigest(str_repeat('g', 64)));
        $this->assertSame(str_repeat('ab', 32), BankKeyVerifier::normalizeDigest(implode(':', array_fill(0, 32, 'AB'))));
    }
}
