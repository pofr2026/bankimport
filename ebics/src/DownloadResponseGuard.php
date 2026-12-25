<?php

namespace BankImport\Ebics;

use EbicsApi\Ebics\Contracts\HttpClientInterface;
use EbicsApi\Ebics\Handlers\Traits\C14NTrait;
use EbicsApi\Ebics\Models\Http\Request;
use EbicsApi\Ebics\Models\Http\Response;

/**
 * Klient HTTP biblioteki EBICS w odbiorniku (docs/specs/odbior-ebics.md §19, §20). Biblioteka 3.2.1
 * przyjmuje odpowiedź bez `AuthSignature` (weryfikuje podpis tylko, gdy jest) i wywraca się
 * `TypeError` na zgodnej ze schematem odpowiedzi drugiego segmentu. Strażnik:
 *
 * - wysyła tylko `ebicsRequest` H005: inicjalizację zlecenia z AllowedOrders::DOWNLOAD albo
 *   potwierdzenie; żądanie transferu (drugi segment) i każde inne nie wychodzi;
 * - odrzuca odpowiedź o budowie innej niż w schemacie `ebics_response_H005.xsd`, zanim zobaczy ją
 *   biblioteka (STRUCTURE): każdy używany element jest na swoim miejscu, jeden i uwierzytelniony.
 *   Ważność podpisu sprawdza potem biblioteka kluczem banku zweryfikowanym przez BankKeyVerifier;
 * - wymaga, żeby podpis obejmował także `body` (`ReturnCode`, `DataEncryptionInfo`). `OrderData` nie
 *   jest podpisane w samym H005; chroni je klucz transakcji z podpisanego `DataEncryptionInfo`;
 * - odmawia paczki wielosegmentowej czytelnym błędem zamiast `TypeError`, przed zapisem i bez
 *   potwierdzenia (bank zatrzymuje dane). Odrzucone: dopisywanie klucza transakcji do odpowiedzi
 *   transferu (zmiana treści odpowiedzi banku);
 * - odmawia paczki większej niż przyjmuje biblioteka i potwierdzenia, którego bank nie uznał, własnym
 *   kodem zamiast ogólnego wyjątku albo pozornego sukcesu.
 *
 * Kody odmowy to ReceiverFailure, więc trafiają do dziennika jako przyczyna, bez treści odpowiedzi.
 */
final class DownloadResponseGuard implements HttpClientInterface
{
    use C14NTrait;

    /** Przestrzeń nazw EBICS 3.0; odbiornik obsługuje tylko tę wersję (§2). */
    public const NAMESPACE_H005 = 'urn:org:ebics:H005';
    /** Najdłuższe `OrderData` (Base64), które przyjmuje biblioteka 3.2.1 (`Base64Encoder::MAX_ENCODED_LENGTH`). */
    public const MAX_ORDER_DATA_LENGTH = 10485760;
    private const NAMESPACE_XMLDSIG = 'http://www.w3.org/2000/09/xmldsig#';
    private const BODY = '/h:ebicsResponse/h:body';
    private const DATA_TRANSFER = self::BODY . '/h:DataTransfer';
    private const DIGEST = '/h:ebicsResponse/h:AuthSignature/ds:SignedInfo/ds:Reference/ds:DigestValue';
    /** Elementy, które H005 każe uwierzytelnić i z których biblioteka czyta wynik zlecenia. */
    private const SIGNED = '/h:ebicsResponse/h:header | ' . self::DATA_TRANSFER . '/h:DataEncryptionInfo | ' . self::BODY . '/h:ReturnCode';
    /** Uwierzytelniany w H005, ale nieużywany; część banków nie obejmuje go podpisem (biblioteka to dopuszcza). */
    private const BANK_TIMESTAMP = self::BODY . '/h:TimestampBankParameter';
    /** Warunki XPath budowy odpowiedzi; każdy musi być spełniony. */
    private const STRUCTURE = [
        '/h:ebicsResponse[count(*) = 3 and *[1][self::h:header] and *[2][self::h:AuthSignature] and *[3][self::h:body]]',
        // Nigdzie w dokumencie nie ma drugiego takiego elementu, także zagnieżdżonego.
        'count(//h:header | //h:AuthSignature | //h:body) = 3',
        'count(' . self::BODY . '/h:ReturnCode) = 1',
        'count(' . self::DATA_TRANSFER . ') <= 1',
        'count(' . self::DATA_TRANSFER . '/h:DataEncryptionInfo) = count(' . self::DATA_TRANSFER . ')',
        'count(' . self::DATA_TRANSFER . '/h:OrderData) = count(' . self::DATA_TRANSFER . ')',
        'count((' . self::SIGNED . ')[@authenticate="true"]) = count(' . self::SIGNED . ')',
        // Znacznika nie ma nigdzie indziej, w żadnej postaci.
        'count(//@*[local-name()="authenticate"]) = count((' . self::SIGNED . ' | ' . self::BANK_TIMESTAMP . ')/@authenticate)',
    ];
    private const RECEIPT_CODE = '/h:ebicsRequest/h:body/h:TransferReceipt/h:ReceiptCode';
    private const RECEIPT_POSITIVE = '0';
    /** EBICS_DOWNLOAD_POSTPROCESS_SKIPPED: bank nie zakończył pobrania i zachowuje dane. */
    private const CODE_POSTPROCESS_SKIPPED = '011001';
    private const PHASE_INITIALISATION = 'Initialisation';
    private const PHASE_TRANSFER = 'Transfer';
    private const PHASE_RECEIPT = 'Receipt';
    private const SINGLE_SEGMENT = 1;
    private const LAST_SEGMENT_FALSE = 'false';

    public function __construct(private HttpClientInterface $inner)
    {
    }

    public function post(string $url, Request $request): Response
    {
        $phase = self::requestPhase($request);
        if ($phase === self::PHASE_TRANSFER) {
            throw new ReceiverFailure('multi_segment_unsupported');
        }
        if ($phase === self::PHASE_INITIALISATION) {
            $orderType = self::xpath($request)->evaluate('string(/h:ebicsRequest/h:header/h:static/h:OrderDetails/h:AdminOrderType)');
            if (!in_array($orderType, AllowedOrders::DOWNLOAD, true)) {
                throw new ReceiverFailure('order_not_allowed');
            }
        } elseif ($phase !== self::PHASE_RECEIPT) {
            throw new ReceiverFailure('request_not_allowed');
        }

        $response = $this->inner->post($url, $request);

        $xpath = self::xpath($response);
        if (!self::isH005Response($response, $xpath)) {
            throw new ReceiverFailure('response_unsigned');
        }
        if ($this->coversOnlyHeader($xpath)) {
            throw new ReceiverFailure('response_body_unsigned');
        }
        if ($phase === self::PHASE_INITIALISATION && self::isMultiSegment($xpath)) {
            throw new ReceiverFailure('multi_segment_unsupported');
        }
        if ($xpath->evaluate('string-length(' . self::DATA_TRANSFER . '/h:OrderData)') > self::MAX_ORDER_DATA_LENGTH) {
            throw new ReceiverFailure('package_too_large');
        }
        if (self::isSkippedPositiveReceipt($request, $xpath)) {
            throw new ReceiverFailure('receipt_not_accepted');
        }
        return $response;
    }

    private static function isH005Response(Response $response, \DOMXPath $xpath): bool
    {
        // DOCTYPE nie występuje w EBICS, a mógłby dopisać atrybuty i encje poza widoczną treścią.
        if ($response->doctype !== null) {
            return false;
        }
        foreach (self::STRUCTURE as $condition) {
            if (!$xpath->evaluate('boolean(' . $condition . ')')) {
                return false;
            }
        }
        return true;
    }

    /** Czy skrót z podpisu jest skrótem samego `header` (C14N zwykłe i wyłączne, w kontekście i bez). */
    private function coversOnlyHeader(\DOMXPath $xpath): bool
    {
        $declared = trim($xpath->evaluate('string(' . self::DIGEST . ')'));
        $header = $xpath->query('/h:ebicsResponse/h:header');
        foreach ([[false, false], [true, false], [true, true]] as [$exclusive, $inContext]) {
            if ($declared === base64_encode(hash('sha256', $this->canonicalizeNodeSet($header, $exclusive, $inContext), true))) {
                return true;
            }
        }
        return false;
    }

    /** Biblioteka nie zgłasza 011001, więc bez tej kontroli dziennik mówiłby `acknowledged`. */
    private static function isSkippedPositiveReceipt(Request $request, \DOMXPath $response): bool
    {
        return self::xpath($request)->evaluate('string(' . self::RECEIPT_CODE . ')') === self::RECEIPT_POSITIVE
            && $response->evaluate('boolean((/h:ebicsResponse/h:header/h:mutable/h:ReturnCode | ' . self::BODY . '/h:ReturnCode)[. = "' . self::CODE_POSTPROCESS_SKIPPED . '"])');
    }

    private static function requestPhase(Request $request): ?string
    {
        $phase = self::xpath($request)->evaluate('string(/h:ebicsRequest/h:header/h:mutable/h:TransactionPhase)');
        return $phase === '' ? null : $phase;
    }

    /** Odpowiedź z danymi zapowiada więcej niż jeden segment (liczba albo znacznik ostatniego). */
    private static function isMultiSegment(\DOMXPath $xpath): bool
    {
        $segments = trim($xpath->evaluate('string(/h:ebicsResponse/h:header/h:static/h:NumSegments)'));
        $last = $xpath->evaluate('string(/h:ebicsResponse/h:header/h:mutable/h:SegmentNumber/@lastSegment)');
        return ($segments !== '' && (int) $segments !== self::SINGLE_SEGMENT) || $last === self::LAST_SEGMENT_FALSE;
    }

    private static function xpath(\DOMDocument $document): \DOMXPath
    {
        $xpath = new \DOMXPath($document);
        // Przedrostki używane w wyrażeniach XPath tej klasy.
        $xpath->registerNamespace('h', self::NAMESPACE_H005);
        $xpath->registerNamespace('ds', self::NAMESPACE_XMLDSIG);
        return $xpath;
    }
}
