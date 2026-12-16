<?php

namespace BankImport\Reconcile;

/**
 * Odczyt prywatnych pól obiektu wartości jak właściwości, bez możliwości zapisu.
 *
 * Model trybu „uzgadniaj” ma być niezmienny po utworzeniu (docs/specs/tryb-uzgadniaj.md
 * §12.2), a składnia modułu nie wychodzi poza PHP 8.0, więc `readonly` nie jest dostępne.
 * Jedna cecha zastępuje kilkadziesiąt identycznych metod odczytu; pola opisują adnotacje
 * `@property-read` przy klasach.
 */
trait ImmutableProperties
{
    /** @return mixed */
    public function __get(string $name)
    {
        if (!property_exists($this, $name)) {
            throw new \LogicException('unknown_property: ' . $name);
        }
        return $this->$name;
    }

    /** @param mixed $value */
    public function __set(string $name, $value): void
    {
        throw new \LogicException('immutable_object');
    }

    public function __isset(string $name): bool
    {
        return property_exists($this, $name) && $this->$name !== null;
    }

    public function __unset(string $name): void
    {
        throw new \LogicException('immutable_object');
    }
}
