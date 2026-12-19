<?php

namespace BankImport\Ebics;

/** Podsumowanie przebiegu odbiornika (do kodu wyjścia polecenia i do testów). */
final class RunReport
{
    public int $stored = 0;
    public int $duplicates = 0;
    public bool $uncertain = false;
    public bool $failed = false;
    public bool $skippedLocked = false;
}
