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
 * without a reference already holds account, name, text, amount and day; see judgeWithoutReference().
 *
 * A line stands for one transaction, so it is taken by at most one entry of the file: what is left over
 * is named to the user, never dropped as already imported. A line that names only the initiating party of an
 * entry, as an earlier version stored it, is left to a later entry of the file with that very name; so the caller
 * first tells all entries (expect()), then has each one judged, in the same order.
 *
 * To the plan of EntryPlan the caller adds (EntryPlan::withKeys(), EntryPlan::withParty()):
 *   'bank_ref'    => string        AcctSvcrRef when the import key is made of it (ImportKey::isReference()),
 *                                  else '' (always for CSV)
 *   'party'       => string        name of the other party, whole (EntryText::partyOf()), else `owner_other`
 *   'former_owner' => string       name earlier versions stored; another one than `party` for version .08
 *   'days'        => list<string>  `YYYY-MM-DD` the import may have stored the entry under
 *   'former_keys' => list<string>  other keys it may be stored under: by an earlier version that read the row
 *                                  wrongly, or with the other setting for fees
 *   'is_camt'     => true          only for a camt entry without a bank reference: a fee line of a placeholder entry
 *                                  right after a line then tells what the line stands for
 *   'split_keys'  => list<string>  only for the placeholder "0" as reference: those of its keys, the present one
 *                                  included, that are of a main line with its fee split off
 *
 * Line: array{id: int, amount: float, date: string, import_key: string, num_chq: string, owner: string,
 * next_fee?: array{id: int, amount: float}}, date `YYYY-MM-DD`, owner the name of the other party, next_fee
 * the fee line of an entry with the placeholder "0" that was written right after it, id below 0 for a line
 * planned from this file and not written yet. For an entry with the placeholder "0" also the lines of its days
 * without an import key.
 */
final class EntryRecognition
{
    /** Not in the account: to be written. */
    public const NEW = 'new';
    /** Already in the account. */
    public const DUPLICATE = 'duplicate';
    /** Already in the account, as far as the other setting for fees tells: possibly another transaction. */
    public const OTHER_SETTING = 'other_setting';
    /** A line without an import key has the day, amount and name of an entry with the placeholder "0": possibly entered by hand. */
    public const BY_HAND = 'by_hand';
    /** The same data as an earlier entry of this file, which took the line. */
    public const REPEATED = 'repeated';
    /** The line of this reference has another amount or day: changed by hand, or another transaction. */
    public const CHANGED = 'changed';
    /**
     * The line of this reference has the same amount and day but another party: renamed by hand, or another transaction.
     * Without a reference: an earlier entry of this file has the same data and another party.
     */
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

    /** @var array<int, bool> ids of the lines taken by an entry of the file; true: made of that entry */
    private array $taken = array();
    /** @var array<int, true> ids of the lines named for BY_HAND, which are not taken */
    private array $named = array();
    /** @var array<string, list<array<string, mixed>>> lines of planned() by import key */
    private array $planned = array();
    private int $lastPlannedId = 0;
    /** @var array<string, list<array{amount: float, day: string, owner: string, former_owner: string, data: int}>> earlier entries of the file by import key */
    private array $entries = array();
    private int $lastData = 0;
    private int $data = 0;
    /** @var array<string, list<array{amount: float, day: string, owner: string, former_owner: string}>> entries with a bank reference not judged yet by import key */
    private array $upcoming = array();

    /** Every entry of the file that will be judged, in this order, before the first one is. */
    public function expect(array $plan): void
    {
        if ($plan['bank_ref'] !== '') {
            $this->upcoming[self::keyOf($plan)][] = self::entryOf($plan);
        }
    }

    /**
     * @param array                      $plan
     * @param list<array<string, mixed>> $lines of the account: ImportedEntries::linesOf($plan)
     * @return array{verdict: string, line: int, fee_line: int, owner?: string, earlier?: string} id of the line
     *         the verdict is about and of the fee line imported with it; 0 without one; for OTHER_PARTY the name on
     *         that line and, without a reference, the party of the earlier entry
     */
    public function judge(array $plan, array $lines): array
    {
        foreach (self::keysOf($plan) as $key) {
            $lines = array_merge($lines, $this->planned[$key] ?? array());
        }
        $key = self::keyOf($plan);
        $entry = self::entryOf($plan);
        if (isset($this->upcoming[$key])) {
            array_shift($this->upcoming[$key]);
        }
        $earlier = array_values(array_filter($this->entries[$key] ?? array(), static fn(array $e): bool => self::isLike($e, $entry)));
        // Both names are from the file, so what an earlier version would have stored says nothing here.
        $same = array_values(array_filter($earlier, static fn(array $e): bool => self::compareNames($e['owner'], $entry['owner']) !== self::DIFFERENT));
        $repeats = $same !== array();
        $this->data = $same[0]['data'] ?? ++$this->lastData;
        $this->entries[$key][] = $entry + array('data' => $this->data);

        $imported = self::withKeys($lines, array($key));
        if ($plan['bank_ref'] === '') {
            return $imported === array() && !isset($plan['split_keys'])
                ? $this->judgeFormer($plan, $lines, $entry, $repeats)
                : $this->judgeWithoutReference($plan, $lines, $entry, $repeats, $earlier);
        }
        if ($imported === array()) {
            return self::verdict(self::NEW, null);
        }
        $transactions = self::transactions($plan, $lines, $imported);
        $same = array_filter($transactions, static fn(array $t): bool => Amount::match($t['amount'], $entry['amount']) && in_array($t['date'], $plan['days'], true));
        $own = array_filter(self::ofSameParty($same, $entry), fn(array $line): bool => !$this->isLeftByName($line, $same, $key, $entry));
        $taken = $this->take($own);
        if ($taken !== null) {
            return $taken;
        }
        if ($repeats) {
            return self::verdict(self::REPEATED, $imported[0]);
        }
        // The line is not taken: a later entry of the file may be the one it stands for.
        if ($same !== array() && ($own === array() || $earlier !== array())) {
            $line = $this->free($same)[0] ?? array_values($same)[0];
            return self::verdict(self::OTHER_PARTY, $line) + array('owner' => $line['owner']);
        }
        foreach ($this->free($transactions) as $line) {
            if ($line['import_key'] === $key && self::mayBeChanged($line, $entry, $plan['days'])) {
                return self::verdict(self::CHANGED, $line);
            }
        }
        return self::verdict(self::CONFLICT, $imported[0]);
    }

    /** Number of the data of the entry judged last: entries of the file with the same data have the same one. */
    public function data(): int
    {
        return $this->data;
    }

    /** The entry judged NEW was written as this line. */
    public function written(int $lineId): void
    {
        $this->taken[$lineId] = true;
    }

    /** The entry judged NEW will be written (preview): later entries of the file meet its lines. */
    public function planned(array $plan): void
    {
        foreach ($plan['lines'] as $i => $line) {
            $planned = array('id' => --$this->lastPlannedId, 'amount' => (float) $line['amount'],
                'date' => $plan['days'][0], 'import_key' => $line['import_key'], 'num_chq' => $plan['num_chq'], 'owner' => $plan['owner_other']);
            // As ImportedEntries reads it back.
            $next = $plan['lines'][$i + 1] ?? null;
            if ($next !== null && $next['import_key'] === self::placeholderFeeKey()) {
                $planned['next_fee'] = array('id' => $this->lastPlannedId - 1, 'amount' => (float) $next['amount']);
            }
            $this->planned[$line['import_key']][] = $planned;
            $this->taken[$this->lastPlannedId] = true;
        }
    }

    /** @return list<string> every import key whose lines judge() needs */
    public static function keysOf(array $plan): array
    {
        return array_merge(array(self::keyOf($plan)), self::feeKeys($plan), $plan['former_keys']);
    }

    /**
     * An entry whose key is made of its data, with a line under that key or with the placeholder "0" as reference.
     * With the placeholder the setting for fees changes the amount of the main line and so the key, and the key of a
     * main line is also that of a whole entry with the same amount, "0" or not. The fee line written right after the
     * main line tells them apart. What does not fit is named, not written.
     *
     * @param list<array<string, mixed>> $earlier entries of the file with the same data, whatever their party
     */
    private function judgeWithoutReference(array $plan, array $lines, array $entry, bool $repeats, array $earlier): array
    {
        $isPlaceholder = isset($plan['split_keys']);
        $split = $whole = $other = array();
        foreach (self::withKeys($lines, $isPlaceholder ? array(self::keyOf($plan), ...$plan['former_keys']) : array(self::keyOf($plan))) as $line) {
            $line['fee_line'] = $line['next_fee']['id'] ?? 0;
            $isMainLine = in_array($line['import_key'], $plan['split_keys'] ?? array(), true);
            if ($isMainLine && Amount::match($line['amount'] + ($line['next_fee']['amount'] ?? 0.0), $entry['amount'])) {
                $split[] = $line;
            } elseif (!$isMainLine && ($line['fee_line'] === 0 || !($plan['is_camt'] ?? false))) {
                $whole[] = $line;
            } else {
                $other[] = $line;
            }
        }
        // Lines split into this very amount and fee are of no other entry, a whole one may be.
        $found = $this->take($split);
        if ($found !== null) {
            return $plan['is_split'] ? $found : array('verdict' => self::OTHER_SETTING) + $found;
        }
        $found = $plan['is_split'] ? null : $this->take($whole);
        if ($found !== null) {
            return $found;
        }
        $any = $split[0] ?? $whole[0] ?? $other[0] ?? null;
        if ($any !== null && $repeats) {
            return self::verdict(self::REPEATED, $any);
        }
        // Not taken, as the line may be of an entry without this fee, but enough to write nothing beside it. A line made
        // of another entry of this file tells the opposite: before it there was none.
        $possible = $plan['is_split'] ? array_values(array_filter($whole, fn(array $line): bool => !($this->taken[$line['id']] ?? false))) : array();
        if ($possible !== array()) {
            return self::verdict(self::OTHER_SETTING, $this->free($possible)[0] ?? $possible[0]);
        }
        // Not taken either: nothing tells which of the entries that resemble it the line stands for.
        $byHand = $isPlaceholder ? $this->enteredByHand($lines, $entry, $plan['days']) : null;
        if ($byHand !== null) {
            return self::verdict(self::BY_HAND, $byHand);
        }
        // Only a line that fits is the earlier entry's; one with another amount is to be corrected.
        $line = $split[0] ?? $whole[0] ?? null;
        if ($line !== null && $earlier !== array()) {
            return self::verdict(self::OTHER_PARTY, $line) + array('owner' => $line['owner'], 'earlier' => $earlier[0]['owner']);
        }
        // A line with the present key, even one another entry took, rules out a second line under it.
        $line = $this->free($other)[0] ?? self::withKeys(array_merge($split, $whole, $other), array(self::keyOf($plan)))[0] ?? null;
        return self::verdict($line === null ? self::NEW : self::MISREAD, $line);
    }

    /**
     * A line someone entered with the day, the amount and the name of the other party, or else with the name the
     * preview shows for the entry: from version .08 the initiating party or none, so there a line without a name fits.
     * Of several the next one not named yet, so that the check after the import finds a line for each entry; first
     * those without a number, as a number may be the bank's reference of a later entry of the file.
     */
    private function enteredByHand(array $lines, array $entry, array $days): ?array
    {
        $candidates = array();
        usort($lines, static fn(array $a, array $b): int => ($a['num_chq'] !== '') <=> ($b['num_chq'] !== ''));
        foreach (array($entry['owner'], $entry['former_owner']) as $name) {
            foreach ($lines as $line) {
                if ($line['import_key'] === '' && in_array($line['date'], $days, true) && Amount::match($line['amount'], $entry['amount'])
                    && self::isNamed($line['owner'], $name)) {
                    $candidates[] = $line;
                }
            }
        }
        $line = array_values(array_filter($this->free($candidates), fn(array $line): bool => !isset($this->named[$line['id']])))[0] ?? $candidates[0] ?? null;
        if ($line !== null) {
            $this->named[$line['id']] = true;
        }
        return $line;
    }

    /** Whether a line that fits only by the name an earlier version stored is needed for later entries with its name. */
    private function isLeftByName(array $line, array $same, string $key, array $entry): bool
    {
        if (self::compareNames($line['owner'], $entry['owner']) !== self::DIFFERENT) {
            return false;
        }
        $named = static fn(array $other): bool => self::isNamed($line['owner'], $other['owner']);
        $later = array_filter($this->upcoming[$key] ?? array(), static fn(array $e): bool => self::isLike($e, $entry) && $named($e));
        return count($later) >= count(array_filter($this->free($same), $named));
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

    /** Whether both are the same name, one of them possibly cut, or both missing. */
    private static function isNamed(string $a, string $b): bool
    {
        return trim($a) === '' ? trim($b) === '' : self::compareNames($a, $b) >= self::CUT;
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
        $this->taken[$line['id']] = false;
        return self::verdict(self::DUPLICATE, $line);
    }

    /** @return list<array<string, mixed>> */
    private function free(array $lines): array
    {
        return array_values(array_filter($lines, fn(array $line): bool => !isset($this->taken[$line['id']])));
    }

    /** @return array{amount: float, day: string, owner: string, former_owner: string} what the entries of a file are compared by */
    private static function entryOf(array $plan): array
    {
        return array('amount' => (float) array_sum(array_column($plan['lines'], 'amount')), 'day' => $plan['days'][0], 'owner' => $plan['party'], 'former_owner' => $plan['former_owner']);
    }

    /** Whether two entries of the file have the same day and amount. */
    private static function isLike(array $a, array $b): bool
    {
        return $a['day'] === $b['day'] && Amount::match($a['amount'], $b['amount']);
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
