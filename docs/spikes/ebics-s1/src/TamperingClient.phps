<?php

namespace Spike;

use EbicsApi\Ebics\Contracts\HttpClientInterface;
use EbicsApi\Ebics\Models\Http\Request;
use EbicsApi\Ebics\Models\Http\Response;

/** Changes a signed (authenticate="true") value AFTER the bank signed the response. */
final class TamperingClient implements HttpClientInterface
{
    public function __construct(private readonly HttpClientInterface $inner)
    {
    }

    public function post(string $url, Request $request): Response
    {
        $response = $this->inner->post($url, $request);
        $node = $response->getElementsByTagName('ReportText')->item(0);
        if ($node !== null) {
            $node->nodeValue = '[EBICS_OK] tampered';
        }
        return $response;
    }
}
