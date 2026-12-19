<?php

namespace BankImport\Ebics\Tests\Unit;

use BankImport\Ebics\DownloadResponseGuard;
use BankImport\Ebics\ReceiverFailure;
use BankImport\Ebics\Tests\Support\EbicsTestKeys;
use BankImport\Ebics\Tests\Support\FakeEbicsBank;
use BankImport\Ebics\Tests\Support\FictitiousPackage;
use EbicsApi\Ebics\Exceptions\SignatureEbicsException;
use EbicsApi\Ebics\Models\Http\Request;
use PHPUnit\Framework\TestCase;

/**
 * Strażnik odpowiedzi banku (docs/specs/odbior-ebics.md §19 warunki 1 i 2, §20 B-6…B-8): biblioteka
 * przyjmuje odpowiedzi bez podpisu i wywraca się na wielu segmentach, więc adapter odrzuca je sam,
 * zanim zobaczy je biblioteka; wysyła wyłącznie żądania pobrania.
 */
class DownloadResponseGuardTest extends TestCase
{
    private FakeEbicsBank $bank;
    private \ArrayObject $persisted;

    protected function setUp(): void
    {
        $this->bank = EbicsTestKeys::get()->fakeBank();
        $this->persisted = new \ArrayObject();
    }

    private function download(): void
    {
        $persisted = $this->persisted;
        EbicsLibraryTransportTest::transport($this->bank)->downloadOne(static function (string $data) use ($persisted): bool {
            $persisted->append($data);
            return true;
        });
    }

    private function assertRefused(string $reason, callable $action): void
    {
        try {
            $action();
            $this->fail('oczekiwana odmowa: ' . $reason);
        } catch (ReceiverFailure $failure) {
            $this->assertSame($reason, $failure->reason());
        }
    }

    private static function request(string $root, string $static, string $mutable): Request
    {
        $request = new Request();
        $request->loadXML('<?xml version="1.0" encoding="UTF-8"?><' . $root . ' xmlns="' . FakeEbicsBank::NS . '" Version="H005" Revision="1">'
            . '<header authenticate="true"><static>' . $static . '</static><mutable>' . $mutable . '</mutable></header><body/></' . $root . '>');
        return $request;
    }

    public function test_b6_unsigned_initialisation_with_data_is_refused_before_the_library(): void
    {
        $this->bank->packages = [FictitiousPackage::zip('B6')];
        $this->bank->unsignedPhases = [FakeEbicsBank::PHASE_INITIALISATION];

        $this->assertRefused('response_unsigned', fn() => $this->download());

        $this->assertCount(0, $this->persisted);
        $this->assertSame([FakeEbicsBank::PHASE_INITIALISATION], $this->bank->phases(), 'bez potwierdzenia');
    }

    public function test_b6_unsigned_no_data_is_refused_not_taken_as_no_data(): void
    {
        $this->bank->unsignedPhases = [FakeEbicsBank::PHASE_INITIALISATION];

        $this->assertRefused('response_unsigned', fn() => $this->download());
    }

    public function test_b6_unsigned_receipt_response_is_refused_after_persist(): void
    {
        $this->bank->packages = [FictitiousPackage::zip('B6r')];
        $this->bank->unsignedPhases = [FakeEbicsBank::PHASE_RECEIPT];

        $this->assertRefused('response_unsigned', fn() => $this->download());

        $this->assertCount(1, $this->persisted);
        $this->assertSame([FakeEbicsBank::PHASE_INITIALISATION, FakeEbicsBank::PHASE_RECEIPT], $this->bank->phases());
    }

    /** @return array<string, array{string}> */
    public static function misplacedSignatures(): array
    {
        return [
            'in body'           => [FakeEbicsBank::SIGNATURE_IN_BODY],
            'twice'             => [FakeEbicsBank::SIGNATURE_TWICE],
            'foreign namespace' => [FakeEbicsBank::SIGNATURE_FOREIGN_NAMESPACE],
        ];
    }

    /** Bramka 2 (D6-2b, G2-2): podpis tylko jeden i tylko w korzeniu odpowiedzi H005. */
    #[\PHPUnit\Framework\Attributes\DataProvider('misplacedSignatures')]
    public function test_b6_misplaced_or_duplicated_signature_is_refused(string $placement): void
    {
        $this->bank->packages = [FictitiousPackage::zip('B6m')];
        $this->bank->signaturePlacement = $placement;

        $this->assertRefused('response_unsigned', fn() => $this->download());

        $this->assertCount(0, $this->persisted);
    }

    /** Charakterystyka (§19): podpisana odpowiedź zmieniona po podpisie odrzuca już biblioteka. */
    public function test_b6_response_changed_after_signing_is_rejected_by_the_library(): void
    {
        $this->bank->packages = [FictitiousPackage::zip('B6t')];
        $this->bank->tamperAfterSigning = true;

        try {
            $this->download();
            $this->fail('zmieniona odpowiedź musi zostać odrzucona');
        } catch (SignatureEbicsException $expected) {
            $this->assertCount(0, $this->persisted);
        }
    }

    public function test_b7_two_segments_are_refused_without_transfer_or_receipt(): void
    {
        $this->bank->packages = [FictitiousPackage::zip('B7')];
        $this->bank->numSegments = 2;

        $this->assertRefused('multi_segment_unsupported', fn() => $this->download());

        $this->assertCount(0, $this->persisted);
        $this->assertSame([FakeEbicsBank::PHASE_INITIALISATION], $this->bank->phases());
    }

    public function test_b7_initialisation_that_is_not_the_last_segment_is_refused(): void
    {
        $this->bank->packages = [FictitiousPackage::zip('B7l')];
        $this->bank->declaredLastSegment = false;

        $this->assertRefused('multi_segment_unsupported', fn() => $this->download());

        $this->assertCount(0, $this->persisted);
        $this->assertSame([FakeEbicsBank::PHASE_INITIALISATION], $this->bank->phases());
    }

    public function test_b8_initialisation_of_an_order_outside_the_download_list_is_not_sent(): void
    {
        $guard = new DownloadResponseGuard($this->bank);
        $request = self::request('ebicsRequest', '<OrderDetails><AdminOrderType>BTU</AdminOrderType></OrderDetails>', '<TransactionPhase>Initialisation</TransactionPhase>');

        $this->assertRefused('order_not_allowed', fn() => $guard->post(EbicsTestKeys::URL, $request));

        $this->assertSame([], $this->bank->requests);
    }

    public function test_b8_transfer_request_is_not_sent(): void
    {
        $guard = new DownloadResponseGuard($this->bank);
        $request = self::request('ebicsRequest', '<TransactionID>AB</TransactionID>', '<TransactionPhase>Transfer</TransactionPhase><SegmentNumber lastSegment="true">2</SegmentNumber>');

        $this->assertRefused('multi_segment_unsupported', fn() => $guard->post(EbicsTestKeys::URL, $request));

        $this->assertSame([], $this->bank->requests);
    }

    public function test_b8_request_without_transaction_phase_is_not_sent(): void
    {
        $guard = new DownloadResponseGuard($this->bank);
        $request = self::request('ebicsUnsecuredRequest', '<OrderDetails><AdminOrderType>INI</AdminOrderType></OrderDetails>', '');

        $this->assertRefused('request_not_allowed', fn() => $guard->post(EbicsTestKeys::URL, $request));

        $this->assertSame([], $this->bank->requests);
    }
}
