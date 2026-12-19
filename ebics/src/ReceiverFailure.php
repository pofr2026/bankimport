<?php

namespace BankImport\Ebics;

/**
 * Błąd odbiornika z własnym kodem (np. `archive_content_mismatch`). Tylko ten kod — nigdy komunikat
 * obcego wyjątku — trafia do dziennika jako przyczyna (§6, EB-21).
 */
final class ReceiverFailure extends \RuntimeException
{
    public function reason(): string
    {
        return $this->getMessage();
    }
}
