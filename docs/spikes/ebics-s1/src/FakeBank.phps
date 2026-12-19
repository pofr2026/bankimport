<?php

namespace Spike;

use EbicsApi\Ebics\Contracts\HttpClientInterface;
use EbicsApi\Ebics\Models\Crypt\Key;
use EbicsApi\Ebics\Models\Http\Request;
use EbicsApi\Ebics\Models\Http\Response;
use EbicsApi\Ebics\Services\CryptService;
use EbicsApi\Ebics\Services\Processor\AESEncryptor;
use RuntimeException;

/**
 * Fictitious EBICS 3.0 (H005) bank. No network. Records every request.
 */
final class FakeBank implements HttpClientInterface
{
    /** @var array<int, array{phase:string, xml:string}> */
    public array $received = [];

    public string $transactionId;
    private string $transactionKey;
    /** @var string[] base64 segments */
    private array $segments;

    public function __construct(
        private readonly EventLog $log,
        private readonly CryptService $crypt,
        private readonly AESEncryptor $aes,
        private readonly Key $userEncryptionPublicKey,
        public readonly string $zipContainer,
        private readonly int $numSegments = 1,
        public string $initReturnCode = '000000',
        public string $receiptMode = 'ok',          // ok | throw | error
        public string $receiptReturnCode = '011000',
        public bool $transferWithTransactionKey = false
    ) {
        $this->transactionId = strtoupper(bin2hex(random_bytes(16)));
        $this->transactionKey = random_bytes(16);
        // Bank side: zlib(compress) -> AES-128-CBC with transaction key -> base64 -> split into segments.
        $encrypted = $this->aes->encrypt(gzcompress($zipContainer), ['key' => $this->transactionKey]);
        $b64 = base64_encode($encrypted);
        $this->segments = str_split($b64, (int)ceil(strlen($b64) / $numSegments));
    }

    public function post(string $url, Request $request): Response
    {
        $xml = $request->getContent();
        preg_match('#<TransactionPhase>([^<]+)</TransactionPhase>#', $xml, $m);
        $phase = $m[1] ?? 'unknown';
        $this->received[] = ['phase' => $phase, 'xml' => $xml];
        $this->log->add("bank: received $phase request #" . count($this->received));

        switch ($phase) {
            case 'Initialisation':
                if ($this->initReturnCode !== '000000') {
                    return $this->errorResponse('Initialisation', $this->initReturnCode, '[EBICS_NO_DOWNLOAD_DATA_AVAILABLE] No data');
                }
                return $this->segmentResponse('Initialisation', 1, true);
            case 'Transfer':
                preg_match('#<SegmentNumber[^>]*>(\d+)</SegmentNumber>#', $xml, $s);
                return $this->segmentResponse('Transfer', (int)$s[1], $this->transferWithTransactionKey);
            case 'Receipt':
                if ($this->receiptMode === 'throw') {
                    $this->log->add('bank: post() throws for Receipt');
                    throw new RuntimeException('fake transport failure on receipt');
                }
                $code = $this->receiptMode === 'error' ? $this->receiptReturnCode : $this->receiptReturnCode;
                return $this->receiptResponse($code);
        }
        throw new RuntimeException("unexpected phase $phase");
    }

    private function segmentResponse(string $phase, int $segmentNumber, bool $withKey): Response
    {
        $last = $segmentNumber >= $this->numSegments ? 'true' : 'false';
        $keyXml = '';
        if ($withKey) {
            $encKey = base64_encode($this->crypt->encryptTransactionKey($this->userEncryptionPublicKey, $this->transactionKey));
            $keyXml = '<DataEncryptionInfo authenticate="true"><EncryptionPubKeyDigest Version="E002" '
                . 'Algorithm="http://www.w3.org/2001/04/xmlenc#sha256">AAAA</EncryptionPubKeyDigest>'
                . "<TransactionKey>$encKey</TransactionKey></DataEncryptionInfo>";
        }
        $static = $phase === 'Initialisation'
            ? "<TransactionID>{$this->transactionId}</TransactionID><NumSegments>{$this->numSegments}</NumSegments>"
            : "<TransactionID>{$this->transactionId}</TransactionID>";
        $orderData = $this->segments[$segmentNumber - 1];

        return $this->toResponse(
            '<header authenticate="true"><static>' . $static . '</static><mutable>'
            . "<TransactionPhase>$phase</TransactionPhase>"
            . "<SegmentNumber lastSegment=\"$last\">$segmentNumber</SegmentNumber>"
            . '<ReturnCode>000000</ReturnCode><ReportText>[EBICS_OK] OK</ReportText></mutable></header>'
            . "<body><DataTransfer>$keyXml<OrderData>$orderData</OrderData></DataTransfer>"
            . '<ReturnCode authenticate="true">000000</ReturnCode></body>'
        );
    }

    private function receiptResponse(string $code): Response
    {
        return $this->toResponse(
            '<header authenticate="true"><static><TransactionID>' . $this->transactionId . '</TransactionID></static>'
            . '<mutable><TransactionPhase>Receipt</TransactionPhase>'
            . "<ReturnCode>$code</ReturnCode><ReportText>[fake] receipt $code</ReportText></mutable></header>"
            . "<body><ReturnCode authenticate=\"true\">$code</ReturnCode></body>"
        );
    }

    private function errorResponse(string $phase, string $code, string $text): Response
    {
        return $this->toResponse(
            '<header authenticate="true"><static/><mutable>'
            . "<TransactionPhase>$phase</TransactionPhase><ReturnCode>$code</ReturnCode><ReportText>$text</ReportText>"
            . '</mutable></header><body><ReturnCode authenticate="true">000000</ReturnCode></body>'
        );
    }

    private function toResponse(string $inner): Response
    {
        $r = new Response();
        $r->loadXML('<?xml version="1.0" encoding="UTF-8"?><ebicsResponse xmlns="urn:org:ebics:H005" '
            . 'xmlns:ds="http://www.w3.org/2000/09/xmldsig#" Version="H005" Revision="1">' . $inner . '</ebicsResponse>');
        return $r;
    }
}
