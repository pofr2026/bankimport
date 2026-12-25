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
 * entries of a batch). There the net amount, the day and the name of the other party decide too. A key
 * without a reference already holds account, name, text, amount and day, so there the key decides alone; for the placeholder "0" see judgePlaceholder().
 *
 * A line stands for one transaction, so it is taken by at most one entry of the file: what is left over
 * is named to the user, never dropped as already imported.
 *
 * To the plan of EntryPlan the caller adds:
 *   'bank_ref'    => string        AcctSvcrRef when the import key is made of it (ImportKey::isReference()),
 *                                  else '' (always for CSV)
 *   'party'       => string        name of the other party, whole (EntryText::partyOf()), else `owner_other`
 *   'former_owner' => string       name earlier versions stored; another one than `party` for version .08
 *   'days'        => list<string>  `YYYY-MM-DD` the import may have stored the entry under
 *   'former_keys' => list<string>  other keys it may be stored under: by an earlier version that read the row
 *                                  wrongly, or with the other setting for fees
 *   'split_keys'  => list<string>  only for the placeholder "0" as reference: those of its keys, the present one
 *                                  included, that are of a main line with its fee split off
 *
 * Line: array{id: int, amount: float, date: string, import_key: string, num_chq: string, owner: string,
 * next_fee?: array{id: int, amount: float}}, date `YYYY-MM-DD`, owner the name of the other party, next_fee
 * the fee line of an entry with the placeholder "0" that was written right after it, id below 0 for a line
 * planned from this file and not written yet.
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
    /** The line of this reference has the same amount and day but another party: renamed by hand, or another transaction. */
    public const OTHER_PARTY = 'other_party';
    /** Another transaction under a reference that is already in the account. */
    public const CONFLICT = 'conflict';
    /** An earlier version imported this row with another amount. */
    public const MISREAD = 'misread';

    /**
     * Characters of the shortest field in which banks cut a name (DTAUS). A shorter name that ends inside a word
     * of the longer one was not cut there: it is another name.
     */
    private const MIN_CUT_NAME = 27;

    // Results of likeness(), in this order.
    private const DIFFERENT = 0;
    private const UNKNOWN = 1;
    private const CUT = 2;
    private const EQUAL = 3;

    /** @var array<int, true> ids of the lines taken by an entry of the file */
    private array $taken = array();
    /** @var array<string, list<array<string, mixed>>> lines of planned() by import key */
    private array $planned = array();
    private int $lastPlannedId = 0;
    /** @var array<string, list<array{amount: float, day: string, owner: string, former_owner: string}>> earlier entries of the file by import key */
    private array $entries = array();

    /**
     * @param array                      $plan
     * @param list<array<string, mixed>> $lines of the account: ImportedEntries::linesOf($plan)
     * @return array{verdict: string, line: int, fee_line: int, owner?: string} id of the line the verdict is
     *         about and of the fee line imported with it; 0 without one; the name on that line for OTHER_PARTY
     */
    public function judge(array $plan, array $lines): array
    {
        foreach (self::keysOf($plan) as $key) {
            $lines = array_merge($lines, $this->planned[$key] ?? array());
        }
        $key = self::keyOf($plan);
        $entry = array('amount' => (float) array_sum(array_column($plan['lines'], 'amount')), 'day' => $plan['days'][0], 'owner' => $plan['party'], 'former_owner' => $plan['former_owner']);
        $earlier = array_filter($this->entries[$key] ?? array(), static fn(array $e): bool => $e['day'] === $entry['day'] && Amount::match($e['amount'], $entry['amount']));
        $repeats = self::ofSameParty($earlier, $entry) !== array();
        $this->entries[$key][] = $entry;

        if (isset($plan['split_keys'])) {
            return $this->judgePlaceholder($plan, $lines, $entry, $repeats);
        }
        $imported = self::withKeys($lines, array($key));
        if ($imported === array()) {
            return $this->judgeFormer($plan, $lines, $entry, $repeats);
        }
        if ($plan['bank_ref'] === '') {
            return $this->take($imported) ?? self::verdict(self::REPEATED, $imported[0]);
        }
        $transactions = self::transactions($plan, $lines, $imported);
        $same = array_filter($transactions, static fn(array $t): bool => Amount::match($t['amount'], $entry['amount']) && in_array($t['date'], $plan['days'], true));
        $own = self::ofSameParty($same, $entry);
        $taken = $this->take($own);
        if ($taken !== null) {
            return $taken;
        }
        if ($repeats) {
            return self::verdict(self::REPEATED, $imported[0]);
        }
        // The line is not taken: a later entry of the file may be the one it stands for.
        if ($same !== array() && ($own === array() || $earlier !== array())) {
            $free = $this->free($same);
            $line = $free[0] ?? array_values($same)[0];
            // A line without a free one stands for the earlier entry, whose name is the better known one.
            return self::verdict(self::OTHER_PARTY, $line) + array('owner' => $free === array() && $earlier !== array() ? reset($earlier)['owner'] : $line['owner']);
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
                'date' => $plan['days'][0], 'import_key' => $line['import_key'], 'num_chq' => $plan['num_chq'], 'owner' => $plan['owner_other']);
            $this->taken[$this->lastPlannedId] = true;
        }
    }

    /** @return list<string> every import key whose lines judge() needs */
    public static function keysOf(array $plan): array
    {
        return array_merge(array(self::keyOf($plan)), self::feeKeys($plan), $plan['former_keys']);
    }

    /**
     * An entry with the placeholder "0" as reference. The setting for fees changes the amount of its main line and so
     * its key, and the key of a main line is also that of a whole entry with the same amount. The fee line written
     * right after the main line tells them apart. What does not fit is named, not written.
     */
    private function judgePlaceholder(array $plan, array $lines, array $entry, bool $repeats): array
    {
        $stored = array();
        foreach (self::withKeys($lines, array(self::keyOf($plan), ...$plan['former_keys'])) as $line) {
            $line['fee_line'] = $line['next_fee']['id'] ?? 0;
            $line['fits'] = in_array($line['import_key'], $plan['split_keys'], true)
                ? Amount::match($line['amount'] + ($line['next_fee']['amount'] ?? 0.0), $entry['amount'])
                : $line['fee_line'] === 0;
            $stored[] = $line;
        }
        $taken = $this->take(array_filter($stored, static fn(array $line): bool => $line['fits']));
        if ($taken !== null) {
            return $taken;
        }
        if ($repeats && $stored !== array()) {
            return self::verdict(self::REPEATED, $stored[0]);
        }
        // A line with the present key, even one another entry took, rules out a second line under it.
        $line = $this->free($stored)[0] ?? self::withKeys($stored, array(self::keyOf($plan)))[0] ?? null;
        return self::verdict($line === null ? self::NEW : self::MISREAD, $line);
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

    /**
     * Those that may be of the entry's party, the most alike first: a line with the very name is not left to an
     * entry that only does not contradict it.
     *
     * @param array<array{owner: string}> $candidates lines, or earlier entries of the file
     * @return list<array<string, mixed>>
     */
    private static function ofSameParty(array $candidates, array $entry): array
    {
        $alike = array_filter($candidates, static fn(array $c): bool => self::likeness($c['owner'], $entry) !== self::DIFFERENT);
        usort($alike, static fn(array $a, array $b): int => self::likeness($b['owner'], $entry) <=> self::likeness($a['owner'], $entry));
        return $alike;
    }

    /**
     * How well a name fits the other party of the entry. Earlier versions stored another name for some entries (the
     * initiating party, see EntryText); a line with that one says nothing about the party.
     *
     * @return int one of DIFFERENT, UNKNOWN, CUT, EQUAL
     */
    private static function likeness(string $name, array $entry): int
    {
        $likeness = self::compareNames($name, $entry['owner']);
        return $likeness === self::DIFFERENT && $entry['former_owner'] !== '' && self::compareNames($name, $entry['former_owner']) !== self::DIFFERENT
            ? self::UNKNOWN : $likeness;
    }

    /**
     * Compares two names as the import stores them, but for letter case, spaces and punctuation; one of them
     * may be cut. A missing name says nothing. (No mbstring: the import does not need it.)
     *
     * @return int see likeness()
     */
    private static function compareNames(string $a, string $b): int
    {
        $names = array();
        foreach (array($a, $b) as $name) {
            $name = trim(BankLineText::name($name));
            $names[] = array(trim((string) preg_replace('/[^\p{L}\p{M}\p{N}]+/u', ' ', $name)), (int) preg_match_all('/./su', $name));
        }
        usort($names, static fn(array $x, array $y): int => strlen($x[0]) <=> strlen($y[0]));
        [[$short, $length], [$long]] = $names;
        if ($short === '') {
            return self::UNKNOWN;
        }
        $pattern = '/\A' . preg_quote($short, '/');
        if (preg_match($pattern . '\z/iu', $long) === 1) {
            return self::EQUAL;
        }
        return preg_match($pattern . ($length < self::MIN_CUT_NAME ? '(?!\S)' : '') . '/iu', $long) === 1 ? self::CUT : self::DIFFERENT;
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

    /** The key every fee line of an entry with the placeholder "0" as reference has. */
    public static function placeholderFeeKey(): string
    {
        return self::feeKey(ImportKey::PLACEHOLDER);
    }

    /** @return list<string> */
    private static function feeKeys(array $plan): array
    {
        return $plan['bank_ref'] === '' ? array() : array(self::feeKey($plan['bank_ref']));
    }

    private static function feeKey(string $reference): string
    {
        return ImportKey::build(EntryPlan::feeReference($reference), '', '', 0, '', '');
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
