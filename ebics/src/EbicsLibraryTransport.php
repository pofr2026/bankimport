<?php

namespace BankImport\Ebics;

use EbicsApi\Ebics\Contexts\RequestContext;
use EbicsApi\Ebics\Contracts\HttpClientInterface;
use EbicsApi\Ebics\EbicsClient;
use EbicsApi\Ebics\Exceptions\NoDownloadDataAvailableException;
use EbicsApi\Ebics\Models\Bank;
use EbicsApi\Ebics\Models\DownloadTransaction;
use EbicsApi\Ebics\Models\EbicsClientOptions;
use EbicsApi\Ebics\Models\Keyring;
use EbicsApi\Ebics\Models\User;
use EbicsApi\Ebics\Orders\BTD;

/**
 * Transport odbiornika przez bibliotekę `ebics-api/ebics-client-php` 3.2.1 (docs/specs/odbior-ebics.md
 * §5, §19, §20). Jedno wywołanie = jedno zlecenie BTD bez zakresu dat (wszystko, co czeka w banku).
 *
 * Biblioteka wywołuje funkcję potwierdzenia po odszyfrowaniu, a potwierdzenie wysyła z jej wyniku
 * (sprawdzone w próbie S-1): tu jest nią `$persist`, więc paczka jest w archiwum, zanim odejdzie
 * pozytywne potwierdzenie; wyjątek z `$persist` przerywa pobranie bez potwierdzenia.
 *
 * Przed zleceniem klucze banku muszą zgadzać się z wzorcami (BankKeyVerifier), inaczej żadne żądanie
 * nie wychodzi. Każde żądanie przechodzi przez DownloadResponseGuard (podpis, jeden segment, tylko
 * pobranie), także gdy klient HTTP podaje wywołujący.
 */
final class EbicsLibraryTransport implements DownloadTransport
{
    private EbicsClient $client;

    public function __construct(
        Bank $bank,
        User $user,
        private Keyring $keyring,
        HttpClientInterface $http,
        private BtdParameters $parameters,
        private BankKeyVerifier $verifier
    ) {
        $options = (new EbicsClientOptions())->setHttpClient(new DownloadResponseGuard($http));
        $this->client = new EbicsClient($bank, $user, $keyring, $options);
    }

    public function downloadOne(callable $persist): DownloadResult
    {
        $this->verifier->verify($this->keyring);

        $context = new RequestContext();
        $context->setAckClosure(static function (DownloadTransaction $transaction) use ($persist): bool {
            return $persist($transaction->getOrderData(), (string) $transaction->getId());
        });
        try {
            $result = $this->client->executeDownloadOrder(new BTD($this->parameters->toContext(), null, null, $context));
        } catch (NoDownloadDataAvailableException $noData) {
            return DownloadResult::noData();
        }
        return DownloadResult::handled((string) $result->getTransaction()->getId());
    }
}
