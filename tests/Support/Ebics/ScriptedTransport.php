<?php

namespace BankImport\Tests\Support\Ebics;

use BankImport\Ebics\DownloadResult;
use BankImport\Ebics\DownloadTransport;

/**
 * Atrapa transportu EBICS sterowana scenariuszem. Zachowuje się jak biblioteka według jej kodu
 * (EbicsClient::downloadTransaction): wywołuje $persist po „odszyfrowaniu”, a potwierdzenie
 * wysyła dopiero po jego powrocie; wyjątek z $persist przerywa pobranie bez potwierdzenia.
 *
 * Kroki scenariusza: ['data' => bajty, 'tx' => identyfikator, 'receipt' => 'ok'|'fails',
 * 'result' => 'no_data' (transport wbrew umowie zgłasza brak danych po zapisie)]
 * albo ['fail_before_data' => true]. Pusty scenariusz = brak danych w banku.
 */
final class ScriptedTransport implements DownloadTransport
{
    /** @var list<string> zdarzenia transportu: receipt:positive, receipt:negative */
    public array $events = [];
    public int $calls = 0;

    /** @param list<array<string, mixed>> $script */
    public function __construct(private array $script, private ?\Closure $onEvent = null)
    {
    }

    public function downloadOne(callable $persist): DownloadResult
    {
        $this->calls++;
        $step = array_shift($this->script);
        if ($step === null) {
            return DownloadResult::noData();
        }
        if (!empty($step['fail_before_data'])) {
            throw new \RuntimeException('bank said: secret detail CH4299999000000000001');
        }
        $acknowledged = $persist($step['data'], $step['tx']);
        if (($step['receipt'] ?? 'ok') === 'fails') {
            throw new \RuntimeException('receipt lost, payload: ' . $step['data']);
        }
        $this->record('receipt:' . ($acknowledged ? 'positive' : 'negative'));
        return ($step['result'] ?? null) === 'no_data' ? DownloadResult::noData() : DownloadResult::handled($step['tx']);
    }

    private function record(string $event): void
    {
        $this->events[] = $event;
        if ($this->onEvent !== null) {
            ($this->onEvent)($event);
        }
    }
}
