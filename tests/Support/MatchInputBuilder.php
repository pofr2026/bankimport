<?php

namespace BankImport\Tests\Support;

use BankImport\Reconcile\CanonicalDetail;
use BankImport\Reconcile\CanonicalEntry;
use BankImport\Reconcile\CanonicalStatement;
use BankImport\Reconcile\EntryIdentity;
use BankImport\Reconcile\LedgerLine;
use BankImport\Reconcile\MatchInput;
use BankImport\Reconcile\MatchRules;
use BankImport\Reconcile\PriorAssignment;
use BankImport\Reconcile\StrongIds;

/**
 * Buduje obiekty modelu i wejście silnika wprost, bez XML (docs/specs/tryb-uzgadniaj.md
 * §13.7; łączy role `LedgerLineBuilder` i `MatchInputBuilder`). Kwoty w jednostkach
 * minimalnych ze znakiem. Wszystkie dane fikcyjne.
 */
final class MatchInputBuilder
{
    public const ENTITY = 1;
    public const ACCOUNT_ID = 7;
    public const CURRENCY = 'CHF';

    /** @param array<string, mixed> $o amount, currency, ref, e2e, txId, structuredRef */
    public static function detail(array $o = [], int $index = 0): CanonicalDetail
    {
        return new CanonicalDetail(
            $index,
            array_key_exists('amount', $o) ? $o['amount'] : 1000,
            $o['currency'] ?? self::CURRENCY,
            $o['ref'] ?? null,
            $o['e2e'] ?? null,
            $o['txId'] ?? null,
            null,
            $o['structuredRef'] ?? null
        );
    }

    /**
     * @param array<string, mixed> $o amount, date, valueDate, ref, ntryRef, status, currency,
     *                                batch, details (lista tablic dla detail())
     */
    public static function entry(array $o = [], int $index = 0): CanonicalEntry
    {
        $amount = $o['amount'] ?? 1000;
        $details = [];
        foreach ($o['details'] ?? [] as $detailIndex => $detail) {
            $details[] = self::detail($detail + ['currency' => $o['currency'] ?? self::CURRENCY], $detailIndex);
        }
        return new CanonicalEntry(
            $index,
            $o['ntryRef'] ?? null,
            $o['ref'] ?? null,
            $amount,
            $o['creditDebit'] ?? ($amount < 0 ? CanonicalEntry::DEBIT : CanonicalEntry::CREDIT),
            $o['currency'] ?? self::CURRENCY,
            $o['status'] ?? CanonicalEntry::STATUS_BOOKED,
            false,
            $o['date'] ?? '2026-01-15',
            $o['valueDate'] ?? null,
            $o['batch'] ?? null,
            $details
        );
    }

    /**
     * @param list<array<string, mixed>> $entries tablice dla entry()
     * @param array<string, mixed>       $o id, seq, currency, iban, otherId (`Othr/Id`), from, to, opening, closing
     */
    public static function statement(array $entries, array $o = []): CanonicalStatement
    {
        $built = [];
        $booked = 0;
        foreach ($entries as $index => $entry) {
            $built[] = $object = self::entry($entry, $index);
            $booked += $object->isBooked() ? $object->amountMinor : 0;
        }
        $opening = array_key_exists('opening', $o) ? $o['opening'] : 0;
        return new CanonicalStatement(
            $o['id'] ?? 'STMT-2026-01',
            $o['seq'] ?? '1',
            null,
            // ISO daje wybór IBAN albo `Othr`: sam `otherId` oznacza rachunek bez IBAN.
            array_key_exists('iban', $o) ? $o['iban'] : (isset($o['otherId']) ? null : CamtFixtureBuilder::IBAN),
            $o['currency'] ?? self::CURRENCY,
            array_key_exists('from', $o) ? $o['from'] : '2026-01-01',
            array_key_exists('to', $o) ? $o['to'] : '2026-01-31',
            $opening,
            array_key_exists('closing', $o) ? $o['closing'] : ($opening === null ? null : $opening + $booked),
            null,
            $built,
            null,
            $o['otherId'] ?? null
        );
    }

    /**
     * @param array<string, mixed> $o entity, accountId, currency, reconciled, statementNumber,
     *                                ref (AcctSvcrRef), structuredRefs, e2e (lista)
     */
    public static function line(int $id, int $amount, string $date = '2026-01-15', array $o = []): LedgerLine
    {
        return new LedgerLine(
            $id,
            $o['entity'] ?? self::ENTITY,
            $o['accountId'] ?? self::ACCOUNT_ID,
            $o['currency'] ?? self::CURRENCY,
            $amount,
            $date,
            $o['reconciled'] ?? false,
            $o['statementNumber'] ?? null,
            new StrongIds($o['ref'] ?? null, $o['structuredRefs'] ?? [], $o['e2e'] ?? [])
        );
    }

    /**
     * @param list<CanonicalStatement> $statements
     * @param list<LedgerLine>         $lines
     * @param array<string, mixed>     $o assignments, daysBefore, daysAfter, transitDays,
     *                                    periodFrom, periodTo, ledgerBalance, currency
     */
    public static function input(array $statements, array $lines, array $o = []): MatchInput
    {
        $rules = new MatchRules(
            $o['daysBefore'] ?? MatchRules::DEFAULT_DAYS_BEFORE,
            $o['daysAfter'] ?? MatchRules::DEFAULT_DAYS_AFTER,
            $o['transitDays'] ?? MatchRules::DEFAULT_TRANSIT_DAYS,
            $o['periodFrom'] ?? '2026-01-01',
            $o['periodTo'] ?? '2026-01-31'
        );
        return new MatchInput(
            self::ENTITY,
            self::ACCOUNT_ID,
            $o['currency'] ?? self::CURRENCY,
            $statements,
            $lines,
            $o['assignments'] ?? [],
            $rules,
            $o['ledgerBalance'] ?? null
        );
    }

    /** Tożsamość wpisu (albo szczegółu) tak, jak liczy ją silnik dla rachunku ACCOUNT_ID. */
    public static function identity(CanonicalStatement $statement, int $entryIndex, ?int $detailIndex = null): string
    {
        $entry = $statement->entries[$entryIndex];
        return EntryIdentity::of(
            (string) self::ACCOUNT_ID,
            $statement,
            $entry,
            $detailIndex === null ? null : $entry->details[$detailIndex]
        );
    }

    /**
     * @param list<array{0: int, 1: int, 2: string}> $lines [id, kwota z migawki, data z migawki]
     */
    public static function assignment(int $decisionId, string $type, string $bankIdentity, array $lines = []): PriorAssignment
    {
        return new PriorAssignment($decisionId, $type, $bankIdentity, array_map(
            static fn(array $line): array => ['id' => $line[0], 'amountMinorSnapshot' => $line[1], 'operationDateSnapshot' => $line[2]],
            $lines
        ));
    }
}
