<?php

namespace BankImport\Ebics\Tests\Support;

use BankImport\Ebics\DownloadResponseGuard;

use EbicsApi\Ebics\Contracts\HttpClientInterface;
use EbicsApi\Ebics\Models\Crypt\Key;
use EbicsApi\Ebics\Models\Crypt\KeyPair;
use EbicsApi\Ebics\Models\Http\Request;
use EbicsApi\Ebics\Models\Http\Response;
use EbicsApi\Ebics\Services\CryptService;
use EbicsApi\Ebics\Services\HttpClient;
use EbicsApi\Ebics\Services\Processor\AESEncryptor;
use EbicsApi\Ebics\Services\TransactionKeyResolver;

/**
 * Fikcyjny bank EBICS 3.0 (H005) w procesie, za `HttpClientInterface` biblioteki: bez sieci.
 * Na podstawie atrapy z próby S-1 (docs/spikes/ebics-s1/src/FakeBank.phps) z podpisem odpowiedzi
 * kluczem uwierzytelnienia banku (X002) jak w pomocniku testów biblioteki (`SigningHttpClient`).
 *
 * Każda inicjalizacja wydaje następną paczkę z kolejki; pusta kolejka = 090005 (brak danych).
 * Zapisuje każde żądanie (faza, treść), więc test widzi, co wyszło do „banku”. Odpowiedź czyta
 * z tekstu ta sama funkcja biblioteki co w kliencie cURL (`createResponse`), z jej flagami i limitami.
 */
final class FakeEbicsBank extends HttpClient implements HttpClientInterface
{
    public const NS = DownloadResponseGuard::NAMESPACE_H005;
    public const PHASE_INITIALISATION = 'Initialisation';
    public const PHASE_TRANSFER = 'Transfer';
    public const PHASE_RECEIPT = 'Receipt';
    public const CODE_OK = '000000';
    public const CODE_DONE = '011000';
    /** EBICS_DOWNLOAD_POSTPROCESS_SKIPPED: bank zachowuje dane (zwykła odpowiedź na potwierdzenie negatywne). */
    public const CODE_SKIPPED = '011001';
    public const CODE_NO_DATA = '090005';
    /** Tekst odpowiedzi banku: nie może trafić do dziennika ani na stderr (EB-21). */
    public const REPORT_TEXT_SECRET = 'tajny-tekst-banku';
    private const XMLDSIG_NS = 'http://www.w3.org/2000/09/xmldsig#';
    private const C14N = 'http://www.w3.org/TR/2001/REC-xml-c14n-20010315';
    private const TRANSACTION_KEY_BYTES = 16;

    /** @var list<array{phase: string, xml: string}> */
    public array $requests = [];
    /** @var list<string> paczki (kontenery ZIP) do wydania, po jednej na inicjalizację */
    public array $packages = [];
    /** @var list<string> fazy, na które bank odpowiada bez podpisu */
    public array $unsignedPhases = [];
    public int $numSegments = 1;
    /** null: zgodnie z liczbą segmentów; false: odpowiedź inicjalizacji twierdzi, że to nie ostatni segment */
    public ?bool $declaredLastSegment = null;
    public string $receiptReturnCode = self::CODE_DONE;
    /** Zmiana podpisanej wartości po podpisaniu (charakterystyka weryfikacji biblioteki). */
    public bool $tamperAfterSigning = false;
    /** Miejsce podpisu: SIGNATURE_AT_ROOT (zgodnie z H005), w `body`, podwójny, w obcej przestrzeni nazw. */
    public string $signaturePlacement = self::SIGNATURE_AT_ROOT;
    public const SIGNATURE_AT_ROOT = 'root';
    public const SIGNATURE_IN_BODY = 'body';
    public const SIGNATURE_TWICE = 'twice';
    public const SIGNATURE_FOREIGN_NAMESPACE = 'foreign';
    private const FOREIGN_NAMESPACE = 'urn:example:not-ebics';
    /** Bank niezgodny z H005: skrót obejmuje tylko `header`. */
    public bool $signHeaderOnly = false;
    /** `TimestampBankParameter` w odpowiedzi inicjalizacji (H005: opcjonalny, z `authenticate`). */
    public bool $timestamp = false;
    /** @var (\Closure(Response): void)|null zmiana odpowiedzi inicjalizacji po podpisaniu */
    public ?\Closure $afterSigning = null;
    /** Tekst między deklaracją XML a korzeniem odpowiedzi (np. DOCTYPE). */
    public string $prolog = '';

    private AESEncryptor $aes;
    private ?string $transactionId = null;
    /** @var list<string> */
    private array $segments = [];
    private string $transactionKey = '';

    public function __construct(
        private CryptService $crypt,
        private KeyPair $bankAuthentication,
        private string $bankPassword,
        private Key $userEncryptionPublicKey
    ) {
        $this->aes = new AESEncryptor(new TransactionKeyResolver());
    }

    public function post(string $url, Request $request): Response
    {
        $xml = $request->getContent();
        $phase = self::firstValue($request, 'TransactionPhase') ?? 'none';
        $this->requests[] = ['phase' => $phase, 'xml' => $xml];

        if ($phase === self::PHASE_INITIALISATION) {
            $package = array_shift($this->packages);
            if ($package === null) {
                return $this->finish($phase, $this->header($phase, '', self::CODE_NO_DATA) . '<body><ReturnCode authenticate="true">' . self::CODE_OK . '</ReturnCode></body>');
            }
            $this->startTransaction($package);
            return $this->finish($phase, $this->segment($phase, 1));
        }
        if ($phase === self::PHASE_TRANSFER) {
            return $this->finish($phase, $this->segment($phase, (int) self::firstValue($request, 'SegmentNumber')));
        }
        if ($phase === self::PHASE_RECEIPT) {
            $static = '<TransactionID>' . $this->transactionId . '</TransactionID>';
            return $this->finish($phase, $this->header($phase, $static, $this->receiptReturnCode)
                . '<body><ReturnCode authenticate="true">' . $this->receiptReturnCode . '</ReturnCode></body>');
        }
        throw new \RuntimeException('fake bank: unexpected request');
    }

    /** @return list<string> fazy żądań w kolejności */
    public function phases(): array
    {
        return array_map(static fn(array $r): string => $r['phase'], $this->requests);
    }

    /** @return list<string> kody potwierdzeń (0 pozytywne, 1 negatywne) */
    public function receiptCodes(): array
    {
        $codes = [];
        foreach ($this->requests as $request) {
            if ($request['phase'] === self::PHASE_RECEIPT && preg_match('#<(?:\w+:)?ReceiptCode>(\d+)<#', $request['xml'], $m) === 1) {
                $codes[] = $m[1];
            }
        }
        return $codes;
    }

    public function lastTransactionId(): ?string
    {
        return $this->transactionId;
    }

    private function startTransaction(string $package): void
    {
        $this->transactionId = strtoupper(bin2hex(random_bytes(self::TRANSACTION_KEY_BYTES)));
        $this->transactionKey = random_bytes(self::TRANSACTION_KEY_BYTES);
        // Strona banku: zlib → AES z kluczem transakcji → Base64 → segmenty.
        $encoded = base64_encode($this->aes->encrypt((string) gzcompress($package), ['key' => $this->transactionKey]));
        $this->segments = str_split($encoded, (int) ceil(strlen($encoded) / $this->numSegments));
    }

    private function segment(string $phase, int $number): string
    {
        $last = $phase === self::PHASE_INITIALISATION && $this->declaredLastSegment !== null
            ? $this->declaredLastSegment
            : $number >= $this->numSegments;
        $static = '<TransactionID>' . $this->transactionId . '</TransactionID>'
            . ($phase === self::PHASE_INITIALISATION ? '<NumSegments>' . $this->numSegments . '</NumSegments>' : '');
        $mutable = '<SegmentNumber lastSegment="' . ($last ? 'true' : 'false') . '">' . $number . '</SegmentNumber>';
        $key = base64_encode($this->crypt->encryptTransactionKey($this->userEncryptionPublicKey, $this->transactionKey));
        return $this->header($phase, $static, self::CODE_OK, $mutable)
            . '<body><DataTransfer><DataEncryptionInfo authenticate="true"><EncryptionPubKeyDigest Version="E002" '
            . 'Algorithm="http://www.w3.org/2001/04/xmlenc#sha256">AAAA</EncryptionPubKeyDigest>'
            . '<TransactionKey>' . $key . '</TransactionKey></DataEncryptionInfo>'
            . '<OrderData>' . ($this->segments[$number - 1] ?? '') . '</OrderData></DataTransfer>'
            . '<ReturnCode authenticate="true">' . self::CODE_OK . '</ReturnCode>'
            . ($this->timestamp ? '<TimestampBankParameter authenticate="true">2026-01-01T00:00:00Z</TimestampBankParameter>' : '') . '</body>';
    }

    private function header(string $phase, string $static, string $code, string $mutable = ''): string
    {
        return '<header authenticate="true"><static>' . $static . '</static><mutable>'
            . '<TransactionPhase>' . $phase . '</TransactionPhase>' . $mutable
            . '<ReturnCode>' . $code . '</ReturnCode><ReportText>[' . $code . '] ' . self::REPORT_TEXT_SECRET . '</ReportText>'
            . '</mutable></header>';
    }

    private static function envelope(string $inner): string
    {
        return '<ebicsResponse xmlns="' . self::NS . '" xmlns:ds="' . self::XMLDSIG_NS . '" Version="H005" Revision="1">' . $inner . '</ebicsResponse>';
    }

    private function finish(string $phase, string $inner): Response
    {
        $response = new Response();
        $response->loadXML(self::envelope($inner), LIBXML_PARSEHUGE);
        if (!in_array($phase, $this->unsignedPhases, true)) {
            $this->sign($response);
        }
        if ($this->tamperAfterSigning) {
            $node = $response->getElementsByTagName('ReportText')->item(0);
            if ($node !== null) {
                $node->nodeValue = 'zmienione po podpisie';
            }
        }
        if ($this->afterSigning !== null && $phase === self::PHASE_INITIALISATION) {
            ($this->afterSigning)($response);
        }
        return $this->createResponse('<?xml version="1.0" encoding="UTF-8"?>' . $this->prolog . $response->saveXML($response->documentElement));
    }

    /** Podpis X002 nad elementami `authenticate="true"`, w miejscu wymaganym przez H005 (po `header`). */
    private function sign(Response $response): void
    {
        $root = $response->documentElement;
        $xpath = new \DOMXPath($response);
        $authenticated = '';
        foreach ($xpath->query($this->signHeaderOnly ? "/*/*[local-name()='header']" : "//*[@authenticate='true']") as $node) {
            if (!self::hasAuthenticatedAncestor($node)) {
                $authenticated .= $node->C14N(false, false);
            }
        }
        $ds = self::XMLDSIG_NS;
        $signature = $response->createElementNS(self::NS, 'AuthSignature');
        $signedInfo = $response->createElementNS($ds, 'ds:SignedInfo');
        $method = $response->createElementNS($ds, 'ds:CanonicalizationMethod');
        $method->setAttribute('Algorithm', self::C14N);
        $signedInfo->appendChild($method);
        $signatureMethod = $response->createElementNS($ds, 'ds:SignatureMethod');
        $signatureMethod->setAttribute('Algorithm', 'http://www.w3.org/2001/04/xmldsig-more#rsa-sha256');
        $signedInfo->appendChild($signatureMethod);
        $reference = $response->createElementNS($ds, 'ds:Reference');
        $reference->setAttribute('URI', "#xpointer(//*[@authenticate='true'])");
        $transforms = $response->createElementNS($ds, 'ds:Transforms');
        $transform = $response->createElementNS($ds, 'ds:Transform');
        $transform->setAttribute('Algorithm', self::C14N);
        $transforms->appendChild($transform);
        $reference->appendChild($transforms);
        $digestMethod = $response->createElementNS($ds, 'ds:DigestMethod');
        $digestMethod->setAttribute('Algorithm', 'http://www.w3.org/2001/04/xmlenc#sha256');
        $reference->appendChild($digestMethod);
        $reference->appendChild($response->createElementNS($ds, 'ds:DigestValue', base64_encode(hash('sha256', trim($authenticated), true))));
        $signedInfo->appendChild($reference);
        $signature->appendChild($signedInfo);
        $header = $xpath->query('/*/*[local-name()="header"]')->item(0);
        $root->insertBefore($signature, $header->nextSibling);
        $value = $this->crypt->encrypt(
            $this->bankAuthentication->getPrivateKey(),
            $this->bankPassword,
            'X002',
            hash('sha256', trim($signedInfo->C14N(false, false)), true)
        );
        $signature->appendChild($response->createElementNS($ds, 'ds:SignatureValue', base64_encode($value)));
        $this->misplace($response, $signature);
        $response->loadXML((string) $response->saveXML(), LIBXML_PARSEHUGE);
    }

    /** Przenosi albo dubluje podpis według $signaturePlacement (przypadki negatywne strażnika). */
    private function misplace(\DOMDocument $response, \DOMElement $signature): void
    {
        switch ($this->signaturePlacement) {
            case self::SIGNATURE_IN_BODY:
                $body = $response->getElementsByTagNameNS(self::NS, 'body')->item(0);
                $body->appendChild($signature);
                break;
            case self::SIGNATURE_TWICE:
                $signature->parentNode->insertBefore($signature->cloneNode(true), $signature);
                break;
            case self::SIGNATURE_FOREIGN_NAMESPACE:
                $foreign = $response->createElementNS(self::FOREIGN_NAMESPACE, 'AuthSignature');
                while ($signature->firstChild !== null) {
                    $foreign->appendChild($signature->firstChild);
                }
                $signature->parentNode->replaceChild($foreign, $signature);
                break;
        }
    }

    private static function hasAuthenticatedAncestor(\DOMNode $node): bool
    {
        for ($parent = $node->parentNode; $parent instanceof \DOMElement; $parent = $parent->parentNode) {
            if ($parent->getAttribute('authenticate') === 'true') {
                return true;
            }
        }
        return false;
    }

    private static function firstValue(\DOMDocument $document, string $localName): ?string
    {
        $node = $document->getElementsByTagNameNS('*', $localName)->item(0);
        return $node === null ? null : $node->nodeValue;
    }
}
