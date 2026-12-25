<?php

namespace BankImport;

require_once __DIR__ . '/Amount.php';
require_once __DIR__ . '/BankLineText.php';
require_once __DIR__ . '/EntryPlan.php';
require_once __DIR__ . '/ImportKey.php';

/**
 * Decides what each entry of one file is to the lines already in the account
 * (docs/specs/poprawki-importu.md §4). Pure; one object per run of the import or its preview.
 *
 * The import key of an entry with a bank reference is made of the reference alone, so a found key does
 * not prove the same transaction: banks give one reference to several (a payment and its reversal, the
 * entries of a batch). There the net amount and the day decide too. A key without a reference already
 * holds account, name, text, amount and day, so there the key decides alone.
 *
 * A line stands for one transaction, so it is taken by at most one entry of the file: what is left over
 * is named to the user, never dropped as already imported.
 *
 * To the plan of EntryPlan the caller adds:
 *   'bank_ref'    => string        AcctSvcrRef when the import key is made of it (ImportKey::isReference()),
 *                                  else '' (always for CSV)
 *   'days'        => list<string>  `YYYY-MM-DD` the import may have stored the entry under
 *   'former_keys' => list<string>  keys under which an earlier version, reading the row wrongly, stored it
 *
 * Line: array{id: int, amount: float, date: string, import_key: string, num_chq: string}, date
 * `YYYY-MM-DD`, id below 0 for a line planned from this file and not written yet.
 */
final class EntryRecognition
{
    /** Not in the account: to be written. */
    public const NEW = 'new';
    /** Already in the account. */
    public const DUPLICATE = 'duplicate';
    /** The same data as an earlier entry of this file, which took the line. */
    public const REPEATED = 'repeated';
    /** The line of this reference has another amount or day: changed by hand, or another transaction. */
    public const CHANGED = 'changed';
    /** Another transaction under a reference that is already in the account. */
    public const CONFLICT = 'conflict';
    /** An earlier version imported this row with another amount. */
    public const MISREAD = 'misread';

    /** @var array<int, true> ids of the lines taken by an entry of the file */
    private array $taken = array();
    /** @var array<string, list<array<string, mixed>>> lines of planned() by import key */
    private array $planned = array();
    private int $lastPlannedId = 0;
    /** @var array<string, list<array{amount: float, day: string}>> earlier entries of the file by import key */
    private array $entries = array();

    /**
     * @param array                      $plan
     * @param list<array<string, mixed>> $lines of the account: ImportedEntries::linesOf($plan)
     * @return array{verdict: string, line: int, fee_line: int} id of the line the verdict is about and of
     *         the fee line imported with it; 0 without one
     */
    public function judge(array $plan, array $lines): array
    {
        foreach (self::keysOf($plan) as $key) {
            $lines = array_merge($lines, $this->planned[$key] ?? array());
        }
        $key = self::keyOf($plan);
        $entry = array('amount' => (float) array_sum(array_column($plan['lines'], 'amount')), 'day' => $plan['days'][0]);
        $repeats = $this->isRepeated($key, $entry);
        $this->entries[$key][] = $entry;

        $imported = self::withKeys($lines, array($key));
        if ($imported === array()) {
            return $this->judgeFormer($plan, $lines, $entry, $repeats);
        }
        if ($plan['bank_ref'] === '') {
            return $this->take($imported) ?? self::verdict(self::REPEATED, $imported[0]);
        }
        $transactions = self::transactions($plan, $lines, $imported);
        $same = array_filter($transactions, static fn(array $t): bool => Amount::match($t['amount'], $entry['amount']) && in_array($t['date'], $plan['days'], true));
        $taken = $this->take($same);
        if ($taken !== null) {
            return $taken;
        }
        if ($repeats) {
            return self::verdict(self::REPEATED, $imported[0]);
        }
        foreach ($this->free($transactions) as $line) {
            if ($line['import_key'] === $key && self::mayBeChanged($line, $entry, $plan['days'])) {
                return self::verdict(self::CHANGED, $line);
            }
        }
        return self::verdict(self::CONFLICT, $imported[0]);
    }

    /** The entry judged NEW was written as this line. */
    public function written(int $lineId): void
    {
        $this->taken[$lineId] = true;
    }

    /** The entry judged NEW will be written (preview): later entries of the file meet its lines. */
    public function planned(array $plan): void
    {
        foreach ($plan['lines'] as $line) {
            $this->planned[$line['import_key']][] = array('id' => --$this->lastPlannedId, 'amount' => (float) $line['amount'],
                'date' => $plan['days'][0], 'import_key' => $line['import_key'], 'num_chq' => $plan['num_chq']);
            $this->taken[$this->lastPlannedId] = true;
        }
    }

    /** @return list<string> every import key whose lines judge() needs */
    public static function keysOf(array $plan): array
    {
        return array_merge(array(self::keyOf($plan)), self::feeKeys($plan), $plan['former_keys']);
    }

    /**
     * A row stored under the key of its former, wrong reading. A line that a row with other data took is
     * not it; one that the same row, repeated in the file, took is, and the repetition was never written.
     */
    private function judgeFormer(array $plan, array $lines, array $entry, bool $repeats): array
    {
        $stored = self::withKeys($lines, $plan['former_keys']);
        $former = $this->free($stored);
        if ($former === array() && $stored !== array() && $repeats) {
            return self::verdict(self::REPEATED, $stored[0]);
        }
        // An amount corrected by hand since then is the amount of the file.
        $corrected = array_filter($former, static fn(array $line): bool => Amount::match($line['amount'], $entry['amount']));
        return $this->take($corrected) ?? ($former === array() ? self::verdict(self::NEW, null) : self::verdict(self::MISREAD, $former[0]));
    }

    /**
     * What the account holds under the reference: each imported line with its fee line as one amount (the
     * setting for fees may have been another one then), and each line someone entered with the reference
     * as its number, which is how the operator settles a conflict.
     *
     * @return list<array<string, mixed>>
     */
    private static function transactions(array $plan, array $lines, array $imported): array
    {
        $fees = self::withKeys($lines, self::feeKeys($plan));
        foreach ($imported as $i => $line) {
            $imported[$i]['amount'] += $fees[$i]['amount'] ?? 0.0;
            $imported[$i]['fee_line'] = $fees[$i]['id'] ?? 0;
        }
        // Nothing is left of a reference that is only markup; a line without a number is not its transaction.
        $reference = BankLineText::reference($plan['bank_ref']);
        if ($reference === '') {
            return $imported;
        }
        return array_merge($imported, array_values(array_filter($lines, static fn(array $line): bool => BankLineText::reference($line['num_chq']) === $reference
            && $line['import_key'] === '')));
    }

    /** Another amount in the same direction on the same day, or the same amount on another day. */
    private static function mayBeChanged(array $line, array $entry, array $days): bool
    {
        return in_array($line['date'], $days, true)
            ? ($line['amount'] < 0) === ($entry['amount'] < 0)
            : Amount::match($line['amount'], $entry['amount']);
    }

    private function isRepeated(string $key, array $entry): bool
    {
        foreach ($this->entries[$key] ?? array() as $earlier) {
            if ($earlier['day'] === $entry['day'] && Amount::match($earlier['amount'], $entry['amount'])) {
                return true;
            }
        }
        return false;
    }

    /** Takes the first free line for this entry: it is already imported. */
    private function take(array $lines): ?array
    {
        $line = $this->free($lines)[0] ?? null;
        if ($line === null) {
            return null;
        }
        $this->taken[$line['id']] = true;
        return self::verdict(self::DUPLICATE, $line);
    }

    /** @return list<array<string, mixed>> */
    private function free(array $lines): array
    {
        return array_values(array_filter($lines, fn(array $line): bool => !isset($this->taken[$line['id']])));
    }

    private static function keyOf(array $plan): string
    {
        return $plan['lines'][0]['import_key'];
    }

    /** @return list<string> */
    private static function feeKeys(array $plan): array
    {
        return $plan['bank_ref'] === '' ? array()
            : array(ImportKey::build(EntryPlan::feeReference($plan['bank_ref']), '', '', 0, '', ''));
    }

    /** @return list<array<string, mixed>> */
    private static function withKeys(array $lines, array $keys): array
    {
        return array_values(array_filter($lines, static fn(array $line): bool => in_array($line['import_key'], $keys, true)));
    }

    private static function verdict(string $verdict, ?array $line): array
    {
        return array('verdict' => $verdict, 'line' => $line['id'] ?? 0, 'fee_line' => $line['fee_line'] ?? 0);
    }
}
