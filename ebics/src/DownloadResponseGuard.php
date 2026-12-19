<?php

namespace BankImport\Ebics;

use EbicsApi\Ebics\Contracts\HttpClientInterface;
use EbicsApi\Ebics\Models\Http\Request;
use EbicsApi\Ebics\Models\Http\Response;

/**
 * Klient HTTP biblioteki EBICS w odbiorniku (docs/specs/odbior-ebics.md §19, §20). Biblioteka 3.2.1
 * przyjmuje odpowiedź bez `AuthSignature` (weryfikuje podpis tylko, gdy jest) i wywraca się
 * `TypeError` na zgodnej ze schematem odpowiedzi drugiego segmentu. Strażnik:
 *
 * - wysyła tylko `ebicsRequest` H005: inicjalizację zlecenia z AllowedOrders::DOWNLOAD albo
 *   potwierdzenie; żądanie transferu (drugi segment) i każde inne nie wychodzi;
 * - odrzuca odpowiedź bez dokładnie jednego `AuthSignature` w korzeniu `ebicsResponse`, zanim zobaczy
 *   ją biblioteka; ważność podpisu sprawdza potem biblioteka kluczem banku zweryfikowanym przez
 *   BankKeyVerifier;
 * - odmawia paczki wielosegmentowej czytelnym błędem zamiast `TypeError`, przed zapisem i bez
 *   potwierdzenia (bank zatrzymuje dane). Odrzucone: dopisywanie klucza transakcji do odpowiedzi
 *   transferu (zmiana treści odpowiedzi banku).
 *
 * Kody odmowy to ReceiverFailure, więc trafiają do dziennika jako przyczyna, bez treści odpowiedzi.
 */
final class DownloadResponseGuard implements HttpClientInterface
{
    /** Przestrzeń nazw EBICS 3.0; odbiornik obsługuje tylko tę wersję (§2). */
    public const NAMESPACE_H005 = 'urn:org:ebics:H005';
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
        if ($xpath->evaluate('count(//h:AuthSignature)') !== 1.0 || $xpath->evaluate('count(/h:ebicsResponse/h:AuthSignature)') !== 1.0) {
            throw new ReceiverFailure('response_unsigned');
        }
        if ($phase === self::PHASE_INITIALISATION && self::isMultiSegment($xpath)) {
            throw new ReceiverFailure('multi_segment_unsupported');
        }
        return $response;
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
        // Przedrostek `h` używany w wyrażeniach XPath tej klasy.
        $xpath->registerNamespace('h', self::NAMESPACE_H005);
        return $xpath;
    }
}
