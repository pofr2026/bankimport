<?php

namespace BankImport\Ebics\Tests\Unit;

use BankImport\Ebics\BankKeyVerifier;
use BankImport\Ebics\BtdParameters;
use BankImport\Ebics\EbicsLibraryTransport;
use BankImport\Ebics\PackageArchive;
use BankImport\Ebics\ReceiptJournal;
use BankImport\Ebics\Tests\Support\EbicsTestKeys;
use BankImport\Ebics\Tests\Support\FakeEbicsBank;
use BankImport\Ebics\Tests\Support\FictitiousPackage;
use BankImport\Tests\Support\Ebics\ReceiverWorkspace;
use EbicsApi\Ebics\Contracts\HttpClientInterface;
use EbicsApi\Ebics\Exceptions\TxUnknownTxidException;
use EbicsApi\Ebics\Models\Http\Request;
use EbicsApi\Ebics\Models\Http\Response;
use EbicsApi\Ebics\Models\Keyring;
use PHPUnit\Framework\TestCase;

/**
 * Adapter biblioteki ebics-client-php (docs/specs/odbior-ebics.md §20, B-1…B-5): zlecenie BTD
 * z parametrów, zapis przez `$persist` przed potwierdzeniem, brak danych, propagacja błędów.
 * Bank to atrapa w procesie (FakeEbicsBank), bez sieci.
 */
class EbicsLibraryTransportTest extends TestCase
{
    /** Parametry celowo inne niż w profilu pierwszego banku: nic nie może być wpisane na sztywno. */
    private const PARAMETERS = [
        'service_name' => 'STM',
        'scope' => 'DE',
        'message_name' => 'camt.053',
        'message_version' => '04',
        'container' => 'ZIP',
    ];

    private FakeEbicsBank $bank;

    protected function setUp(): void
    {
        $this->bank = EbicsTestKeys::get()->fakeBank();
    }

    public static function transport(FakeEbicsBank $bank, ?Keyring $keyring = null, ?array $digests = null, array $parameters = self::PARAMETERS): EbicsLibraryTransport
    {
        $keys = EbicsTestKeys::get();
        return new EbicsLibraryTransport(
            EbicsTestKeys::bank(),
            EbicsTestKeys::user(),
            $keyring ?? $keys->keyring(),
            $bank,
            BtdParameters::fromArray($parameters),
            new BankKeyVerifier($digests ?? $keys->bankDigests())
        );
    }

    /** @return array{0: callable, 1: \ArrayObject} funkcja zapisu i jej wywołania */
    private static function recordingPersist(bool $result): array
    {
        $calls = new \ArrayObject();
        $persist = static function (string $orderData, string $transactionId) use ($calls, $result): bool {
            $calls->append(['data' => $orderData, 'tx' => $transactionId]);
            return $result;
        };
        return [$persist, $calls];
    }

    private static function initRequest(FakeEbicsBank $bank): \DOMXPath
    {
        $document = new \DOMDocument();
        $document->loadXML($bank->requests[0]['xml']);
        $xpath = new \DOMXPath($document);
        $xpath->registerNamespace('h', FakeEbicsBank::NS);
        return $xpath;
    }

    public function test_b1_btd_order_from_parameters_persists_exact_bytes_then_positive_receipt(): void
    {
        $package = FictitiousPackage::zip('B1');
        $this->bank->packages = [$package];
        [$persist, $calls] = self::recordingPersist(true);

        $result = self::transport($this->bank)->downloadOne($persist);

        $this->assertSame([FakeEbicsBank::PHASE_INITIALISATION, FakeEbicsBank::PHASE_RECEIPT], $this->bank->phases());
        $this->assertCount(1, $calls);
        $this->assertSame($package, $calls[0]['data']);
        $this->assertSame($this->bank->lastTransactionId(), $calls[0]['tx']);
        $this->assertSame(['0'], $this->bank->receiptCodes());
        $this->assertTrue($result->hadData());
        $this->assertSame($this->bank->lastTransactionId(), $result->transactionId());

        $xpath = self::initRequest($this->bank);
        $service = '/h:ebicsRequest/h:header/h:static/h:OrderDetails/h:BTDOrderParams/h:Service/';
        $this->assertSame('ebicsRequest', $xpath->document->documentElement->localName);
        $this->assertSame('H005', $xpath->document->documentElement->getAttribute('Version'));
        $this->assertSame('BTD', $xpath->evaluate('string(/h:ebicsRequest/h:header/h:static/h:OrderDetails/h:AdminOrderType)'));
        $this->assertSame('STM', $xpath->evaluate('string(' . $service . 'h:ServiceName)'));
        $this->assertSame('DE', $xpath->evaluate('string(' . $service . 'h:Scope)'));
        $this->assertSame('ZIP', $xpath->evaluate('string(' . $service . 'h:Container/@containerType)'));
        $this->assertSame('camt.053', $xpath->evaluate('string(' . $service . 'h:MsgName)'));
        $this->assertSame('04', $xpath->evaluate('string(' . $service . 'h:MsgName/@version)'));
        $this->assertSame(0.0, $xpath->evaluate('count(//h:DateRange)'), 'bez zakresu dat: pobierz wszystko, co czeka (§5 krok 2)');
    }

    public function test_b2_negative_persist_result_sends_negative_receipt(): void
    {
        $this->bank->packages = [FictitiousPackage::zip('B2')];
        [$persist, $calls] = self::recordingPersist(false);

        $result = self::transport($this->bank)->downloadOne($persist);

        $this->assertCount(1, $calls);
        $this->assertSame(['1'], $this->bank->receiptCodes());
        $this->assertSame($this->bank->lastTransactionId(), $result->transactionId());
    }

    public function test_b3_no_data_is_no_data_without_persist_or_receipt(): void
    {
        [$persist, $calls] = self::recordingPersist(true);

        $result = self::transport($this->bank)->downloadOne($persist);

        $this->assertFalse($result->hadData());
        $this->assertCount(0, $calls);
        $this->assertSame([FakeEbicsBank::PHASE_INITIALISATION], $this->bank->phases());
    }

    public function test_b4_persist_exception_propagates_without_receipt(): void
    {
        $this->bank->packages = [FictitiousPackage::zip('B4')];
        $failure = new \DomainException('zapis się nie powiódł', 4242);

        try {
            self::transport($this->bank)->downloadOne(static function () use ($failure): bool {
                throw $failure;
            });
            $this->fail('wyjątek z $persist musi wyjść z transportu');
        } catch (\DomainException $caught) {
            $this->assertSame($failure, $caught);
        }
        $this->assertSame([FakeEbicsBank::PHASE_INITIALISATION], $this->bank->phases(), 'potwierdzenie nie odchodzi');
    }

    public function test_b4_other_bank_error_propagates(): void
    {
        $this->bank->packages = [FictitiousPackage::zip('B4b')];
        $this->bank->receiptReturnCode = '091101';
        [$persist, $calls] = self::recordingPersist(true);

        $this->expectException(TxUnknownTxidException::class);
        try {
            self::transport($this->bank)->downloadOne($persist);
        } finally {
            $this->assertCount(1, $calls, 'zapis był przed potwierdzeniem');
        }
    }

    public function test_b5_receiver_with_library_archives_before_positive_receipt(): void
    {
        $package = FictitiousPackage::zip('B5');
        $this->bank->packages = [$package];
        $ws = new ReceiverWorkspace();
        try {
            // Stan archiwum i dziennika w chwili, gdy potwierdzenie wychodzi do banku.
            $archivedAtReceipt = new \ArrayObject();
            $spy = new class ($this->bank, $ws, $archivedAtReceipt) implements HttpClientInterface {
                public function __construct(private FakeEbicsBank $inner, private ReceiverWorkspace $ws, private \ArrayObject $seen)
                {
                }

                public function post(string $url, Request $request): Response
                {
                    if (str_contains($request->getContent(), FakeEbicsBank::PHASE_RECEIPT . '</')) {
                        $this->seen['archive'] = ReceiverWorkspace::files($this->ws->archive);
                        $this->seen['journal'] = $this->ws->events();
                    }
                    return $this->inner->post($url, $request);
                }
            };
            $keys = EbicsTestKeys::get();
            $transport = new EbicsLibraryTransport(
                EbicsTestKeys::bank(),
                EbicsTestKeys::user(),
                $keys->keyring(),
                $spy,
                BtdParameters::fromArray(self::PARAMETERS),
                new BankKeyVerifier($keys->bankDigests())
            );

            $report = $ws->receiver($transport)->run();

            $name = PackageArchive::fileName(hash('sha256', $package));
            $this->assertSame([$name], $archivedAtReceipt['archive']);
            $this->assertSame([ReceiptJournal::RUN_STARTED, ReceiptJournal::STORED], $archivedAtReceipt['journal']);
            $this->assertSame($package, file_get_contents($ws->archive . '/' . $name));
            $this->assertSame($package, file_get_contents($ws->incoming . '/' . $name));
            $this->assertSame([
                ReceiptJournal::RUN_STARTED, ReceiptJournal::STORED, ReceiptJournal::ACKNOWLEDGED,
                ReceiptJournal::HANDED_OVER, ReceiptJournal::NO_DATA, ReceiptJournal::RUN_FINISHED,
            ], $ws->events());
            $this->assertSame(['0'], $this->bank->receiptCodes());
            $this->assertSame(1, $report->stored);
        } finally {
            $ws->remove();
        }
    }
}
