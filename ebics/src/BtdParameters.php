<?php

namespace BankImport\Ebics;

use EbicsApi\Ebics\Contexts\BTDContext;
use EbicsApi\Ebics\Contracts\EbicsClientInterface;

/**
 * Parametry usługi zlecenia BTD (EBICS 3.0) z profilu banku i konfiguracji odbiornika (§10):
 * nazwa usługi, zakres, nazwa i wersja komunikatu, rodzaj kontenera. Komplet jest wymagany;
 * żadna wartość nie jest wpisana w kod.
 */
final class BtdParameters
{
    public const KEYS = ['service_name', 'scope', 'message_name', 'message_version', 'container'];

    /** @param array<string, string> $values */
    private function __construct(private array $values)
    {
    }

    /**
     * @param array<string, mixed> $values
     * @throws ReceiverFailure `btd_incomplete:<klucz>` gdy brakuje parametru albo jest pusty
     */
    public static function fromArray(array $values): self
    {
        $parameters = [];
        foreach (self::KEYS as $key) {
            if (!isset($values[$key]) || !is_string($values[$key]) || $values[$key] === '') {
                throw new ReceiverFailure('btd_incomplete:' . $key);
            }
            $parameters[$key] = $values[$key];
        }
        return new self($parameters);
    }

    /** @return array<string, string> */
    public function toArray(): array
    {
        return $this->values;
    }

    /**
     * Kontekst zlecenia biblioteki. Wynik bez parsowania (format „text”): odbiornik przechowuje bajty
     * kontenera i nie rozpakowuje niezaufanego ZIP; kontrolę zawartości robi moduł (§7.2).
     */
    public function toContext(): BTDContext
    {
        return BTDContext::resolveInstance()
            ->setServiceName($this->values['service_name'])
            ->setScope($this->values['scope'])
            ->setMsgName($this->values['message_name'])
            ->setMsgNameVersion($this->values['message_version'])
            ->setContainerType($this->values['container'])
            ->setParserFormat(EbicsClientInterface::FILE_PARSER_FORMAT_TEXT);
    }
}
