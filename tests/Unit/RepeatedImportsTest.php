<?php

namespace BankImport\Tests\Unit;

use BankImport\Amount;
use BankImport\EntryPlan;
use BankImport\EntryRecognition;
use BankImport\Tests\Support\CamtFixtureBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Files imported one after the other into one account, with the plans the import makes and the lines it would store
 * (docs/specs/poprawki-importu.md §13): nothing is stored twice, and what is not stored is named.
 */
final class RepeatedImportsTest extends TestCase
{
    private const DAY = '2026-01-15';
    private const NEXT_DAY = '2026-01-16';
    /** Verdicts without a word to the user. */
    private const SILENT = [EntryRecognition::NEW, EntryRecognition::DUPLICATE];
    /** Verdicts that say: this line is, or may be, the entry. */
    private const FOUND = [EntryRecognition::NEW, EntryRecognition::DUPLICATE, EntryRecognition::OTHER_SETTING, EntryRecognition::BY_HAND];
    /** Sequences of files of the random test; the seed makes them the same ones every time. */
    private const SEED = 20261225;
    private const SEQUENCES = 4000;

    /** @var list<array<string, mixed>> lines of the account, oldest first */
    private array $lines = [];
    /** @var list<int> line of each entry in the last import() */
    private array $named = [];
    /** @var array<string, array<string, mixed>> */
    private static array $plans = [];

    protected function setUp(): void
    {
        $this->lines = [];
    }

    /** @return array{ref: ?string, net: string, fee: ?string, party: string, initiator: ?string, day: string, version: string} */
    private static function entry(?string $ref, string $net, ?string $fee, string $party = 'Alfa AG', string $version = '04', ?string $initiator = null, string $day = self::DAY): array
    {
        return compact('ref', 'net', 'fee', 'party', 'initiator', 'day', 'version');
    }

    /** Two entries of the same net amount with other fees share the key of the whole amount, whatever their order. */
    public function test_a_line_that_may_be_of_two_entries_rules_out_a_second_one(): void
    {
        [$two, $one] = [self::entry('0', '198.00', '2.00'), self::entry('0', '198.00', '1.00')];
        $this->assertSame(['new'], $this->import([$two], false));
        foreach ([[$two, $one], [$one, $two]] as $file) {
            $this->assertSame(['other_setting', 'other_setting'], $this->import($file, true));
            $this->assertSame(['duplicate', 'repeated'], $this->import($file, false));
        }
        // Each entry has its own line: found with either setting.
        $this->lines = [];
        $this->assertSame(['new', 'new'], $this->import([$two, $one], true));
        $this->assertSame(['duplicate', 'duplicate'], $this->import([$one, $two], true));
        $this->assertSame(['other_setting', 'other_setting'], $this->import([$one, $two], false));
        // The same with a line of each kind.
        $this->lines = [];
        $this->import([$two], false);
        $this->write(self::plan($one, true));
        foreach ([[$two, $one], [$one, $two]] as $file) {
            $this->assertNotContains('new', $this->import($file, true));
            $this->assertNotContains('new', $this->import($file, false));
        }
    }

    /** The whole line may be of an entry without a fee: the user is told, nothing is written. */
    public function test_a_line_known_only_by_the_other_setting_is_named(): void
    {
        [$whole, $fee] = [self::entry('0', '198.00', null), self::entry('0', '198.00', '1.00')];
        $this->assertSame(['new'], $this->import([$whole], true));
        $this->assertSame(['other_setting'], $this->import([$fee], true));
        $this->assertSame(['other_setting', 'duplicate'], $this->import([$fee, $whole], true));
        $this->assertSame(['duplicate', 'other_setting'], $this->import([$whole, $fee], true));
        // A line this very file wrote is of its own entry only: the other one was never stored whole.
        foreach ([[$whole, $fee], [$fee, $whole]] as $file) {
            $this->lines = [];
            $this->assertSame(['new', 'new'], $this->import($file, true));
            $this->assertSame(['duplicate', 'duplicate'], $this->import(array_reverse($file), true));
            $this->assertNotContains('new', $this->import($file, false));
        }

        $this->lines = [];
        $entry = self::entry('0', '200.00', '2.00');
        $this->assertSame(['new'], $this->import([$entry], true));
        $this->assertSame(['duplicate'], $this->import([$entry], true));
        $this->assertSame(['other_setting', 'repeated'], $this->import([$entry, $entry], false));
    }

    /** @return array<string, array{?string}> */
    public static function withoutReference(): array
    {
        return ['no reference' => [null], 'placeholder' => ['0']];
    }

    /** Version .08 without a reference: the key holds the initiating party or no name, not the counterparty. */
    #[DataProvider('withoutReference')]
    public function test_another_party_without_a_reference_is_named_within_a_file(?string $ref): void
    {
        foreach ([null, 'Erika Beispiel'] as $initiator) {
            $this->lines = [];
            [$alfa, $beta] = [self::entry($ref, '80.00', '1.00', 'Alfa AG', '08', $initiator), self::entry($ref, '80.00', '1.00', 'Beta AG', '08', $initiator)];
            $this->assertSame(['new', 'other_party', 'repeated'], $this->import([$alfa, $beta, $alfa], false));
            $this->assertSame(['duplicate', 'other_party'], $this->import([$alfa, $beta], false));
            if ($ref === null) {
                // Its key never changes, so nothing is written beside a line entered by hand and nothing is new to say.
                $this->enterByHand($beta);
                $this->assertSame(['duplicate', 'other_party'], $this->import([$alfa, $beta], false));
            }
        }
    }

    /** A main line without its fee line is no line of an earlier entry: both entries are named with the line to correct. */
    public function test_another_party_does_not_hide_a_line_with_another_amount(): void
    {
        [$alfa, $beta] = [self::entry('0', '200.00', '2.00', 'Alfa AG', '08'), self::entry('0', '200.00', '2.00', 'Beta AG', '08')];
        $this->import([$alfa], true);
        array_pop($this->lines);
        $this->assertSame(['misread', 'misread'], $this->import([$alfa, $beta], true));
    }

    /** An entry without any reference has the key of the main line of an entry with "0" and a fee. */
    public function test_an_entry_without_a_reference_does_not_take_a_main_line_without_its_fee(): void
    {
        [$whole, $fee] = [self::entry(null, '198.00', null), self::entry('0', '200.00', '2.00')];
        $this->import([$fee], true);
        $this->assertSame(['misread', 'other_setting'], $this->import([$whole, $fee], false));
        $this->assertSame([-198.0, -2.0], array_column($this->lines, 'amount'));
    }

    /** What the notice asks the user to enter by hand is not written by a later import with the other setting. */
    public function test_a_transaction_entered_by_hand_is_not_written_beside_it(): void
    {
        [$two, $one] = [self::entry('0', '198.00', '2.00'), self::entry('0', '198.00', '1.00')];
        $this->assertSame(['new', 'repeated'], $this->import([$two, $one], false));
        $this->enterByHand($one);
        $this->assertSame(['other_setting', 'other_setting'], $this->import([$two, $one], true));
        $this->assertSame(['duplicate', 'repeated'], $this->import([$two, $one], false));
        $this->assertCount(2, $this->lines);

        // Another day, amount or name is another transaction.
        foreach ([['day' => self::NEXT_DAY], ['net' => '199.00'], ['party' => 'Beta AG']] as $other) {
            $this->lines = [];
            $this->enterByHand($other + $one);
            $this->assertSame(['new'], $this->import([$one], true));
        }
        // The preview shows the initiating party for version .08 without a reference, or no name: a line copied from it.
        $ordered = self::entry('0', '198.00', null, 'Muster AG', '08', 'Bank X');
        $unnamed = ['initiator' => null] + $ordered;
        foreach ([['Bank X', $ordered, 'by_hand'], ['Muster AG', $ordered, 'by_hand'], ['', $ordered, 'new'], ['', $unnamed, 'by_hand'], ['Muster AG', $unnamed, 'by_hand'], ['Bank X', $unnamed, 'new'], ['', $one, 'new'], ['', ['party' => ''] + $one, 'by_hand'], ['Alfa AG', ['party' => ''] + $one, 'new']] as [$name, $entry, $verdict]) {
            $this->lines = [];
            $this->enterByHand(['party' => $name] + $entry);
            $this->assertSame([$verdict], $this->import([$entry], false), $name . ' ' . $entry['party']);
        }
        // Nothing tells which of two entries that resemble the line it stands for: both are named.
        $this->lines = [];
        $this->enterByHand($one);
        foreach ([[$one, $two], [$two, $one]] as $file) {
            $this->assertSame(['by_hand', 'by_hand'], $this->import($file, true));
        }
        // With a line for each of them each one is named with its own, the counterparty's before the initiating party's.
        [$muster, $bank] = [$ordered, self::entry('0', '198.00', '1.00', 'Bank X')];
        $this->lines = [];
        $this->enterByHand($bank);
        $this->enterByHand($muster);
        foreach ([[[$muster, $bank], [2, 1]], [[$bank, $muster], [1, 2]], [[$muster, $bank, $bank], [2, 1, 1]]] as [$file, $lines]) {
            $this->assertSame(array_fill(0, count($file), 'by_hand'), $this->import($file, true));
            $this->assertSame($lines, $this->named);
        }
        $this->lines = [];
        $this->enterByHand($one);
        $this->enterByHand($two);
        $this->assertSame(['by_hand', 'by_hand'], $this->import([$one, $two], true));
        $this->assertSame([1, 2], $this->named);
        // The line with the bank's reference of another entry is that one's.
        [$alfa, $beta] = [self::entry('R1', '198.00', null), self::entry('R1', '198.00', null, 'Beta AG')];
        $this->lines = [];
        $this->import([$alfa], true);
        $this->enterByHand($beta);
        $this->enterByHand(['ref' => '0'] + $beta);
        $this->assertSame(['duplicate', 'duplicate', 'by_hand'], $this->import([$alfa, $beta, ['ref' => '0'] + $beta], true));
        $this->assertSame([1, 2, 3], $this->named);
        // Also when that entry comes later in the file: a line without a number is named first.
        $this->lines[] = ['num_chq' => 'R1'] + $this->lines[1];
        $this->lines[count($this->lines) - 1]['id'] = 9;
        $this->lines = [$this->lines[0], $this->lines[3], $this->lines[2]];
        $this->assertSame(['by_hand', 'duplicate', 'duplicate'], $this->import([['ref' => '0'] + $beta, $alfa, $beta], true));
        $this->assertSame([3, 1, 9], $this->named);
        $this->lines[2]['num_chq'] = 'CHQ-17';
        $this->import([$alfa, $beta, ['ref' => '0'] + $beta], true);
        $this->assertSame([1, 9, 3], $this->named);
    }

    /** A line with the initiating party of one entry and the counterparty of another one, from an earlier version. */
    public function test_a_line_is_left_to_the_later_entry_with_its_very_name(): void
    {
        [$muster, $bank] = [self::entry('REF-1', '80.00', null, 'Muster AG', '08', 'Bank X'), self::entry('REF-1', '80.00', null, 'Bank X', '08')];
        foreach ([[$muster, $bank], [$bank, $muster]] as $file) {
            $this->lines = [];
            $this->import([$bank], false);
            $verdicts = $this->import($file, false);
            $this->assertSame('duplicate', $verdicts[array_search($bank, $file, true)]);
            $this->assertSame('other_party', $verdicts[array_search($muster, $file, true)]);
        }
        // Alone, or beside an entry the line cannot be of, the line may be either.
        $this->assertSame(['duplicate'], $this->import([$muster], false));
        $this->assertSame(['duplicate', 'conflict'], $this->import([$muster, ['net' => '90.00'] + $bank], false));
        $this->assertSame(['duplicate', 'repeated'], $this->import([$bank, $bank], false));
        // With a line for each of them nothing is left over.
        $this->enterByHand($bank);
        $this->assertSame(['duplicate', 'duplicate'], $this->import([$muster, $bank], false));
        // Renamed by hand: import() looks at the name given, which is that on the line.
        $this->lines = [];
        $this->import([$bank], false);
        $this->lines[0]['owner'] = 'Gamma AG';
        $this->assertSame(['other_party', 'other_party'], $this->import([$bank, $muster], false));
        // In one file both names are known.
        $this->lines = [];
        $this->assertSame(['new', 'other_party'], $this->import([$bank, $muster], false));
    }

    /**
     * Random files of similar entries, imported in any order and with any setting, with what is missing entered by
     * hand now and then. import() also compares the preview with the import and the name given with the one stored.
     */
    public function test_nothing_is_stored_twice_and_nothing_is_dropped_without_a_word(): void
    {
        mt_srand(self::SEED);
        $entries = [];
        foreach ([null, '0', '0', 'R1', 'R2'] as $ref) {
            foreach (['198.00', '200.00'] as $net) {
                foreach ([null, '1.00', '2.00'] as $fee) {
                    foreach ([['Alfa AG', '04', null], ['Beta AG', '04', null], ['Alfa AG', '08', null], ['Alfa AG', '08', 'Beta AG'], ['Beta AG', '08', null]] as [$party, $version, $initiator]) {
                        $entries[] = self::entry($ref, $net, $fee, $party, $version, $initiator, mt_rand(0, 4) === 0 ? self::NEXT_DAY : self::DAY);
                    }
                }
            }
        }
        for ($sequence = 1; $sequence <= self::SEQUENCES; $sequence++) {
            $this->lines = $seen = $log = [];
            // Few entries that resemble each other, so that they meet.
            $pool = array_map(static fn(): array => $entries[mt_rand(0, count($entries) - 1)], range(1, mt_rand(2, 5)));
            for ($run = 1; $run <= 4; $run++) {
                $file = array_map(static fn(): array => $pool[mt_rand(0, count($pool) - 1)], range(1, mt_rand(1, 5)));
                $split = (bool) mt_rand(0, 1);
                $verdicts = $this->import($file, $split);
                $log[] = json_encode([$split, $file, $verdicts]);
                if ($run === 1) {
                    // In an empty account only an entry with the key of an earlier one is not written.
                    $keys = array_map(static fn(array $entry): string => self::plan($entry, $split)['lines'][0]['import_key'], $file);
                    foreach (array_unique($keys) as $i => $key) {
                        $this->assertSame('new', $verdicts[$i], 'not written: ' . json_encode([$split, $file, $verdicts]));
                    }
                }
                $case = "sequence $sequence:\n" . implode("\n", $log) . "\n" . json_encode($this->lines);
                foreach ($file as $entry) {
                    $seen[json_encode($entry)] = $entry;
                }
                $silent = array_filter($file, static fn(int $i): bool => in_array($verdicts[$i], self::SILENT, true), ARRAY_FILTER_USE_KEY);
                foreach ($file as $i => $entry) {
                    $stored = $this->transactionsLike($entry);
                    $this->assertLessThanOrEqual(self::countLike($entry, $seen), $stored, "stored twice, $case");
                    $this->assertGreaterThanOrEqual(self::countLike($entry, $silent), $stored, "dropped without a word, $case");
                    // A careful person: enters only what has no line of its own and was not taken for another one.
                    $isThere = in_array($entry, array_column($this->lines, 'entry'), true) || in_array($entry, $silent, true);
                    if (!$isThere && mt_rand(0, 1) === 1) {
                        $this->enterByHand($entry);
                    }
                }
                $before = count($this->lines);
                if (array_diff($verdicts, self::FOUND) === []) {
                    shuffle($file);
                    $again = $this->import($file, (bool) mt_rand(0, 1));
                    $this->assertCount($before, $this->lines, 'imported again: ' . json_encode([$file, $again]) . ", $case");
                }
            }
        }
    }

    /**
     * One file: what the import says of each entry, after comparing it with the preview.
     *
     * @return list<string>
     */
    private function import(array $file, bool $split): array
    {
        $plans = array_map(static fn(array $entry): array => self::plan($entry, $split), $file);
        [$preview, $import] = [new EntryRecognition(), new EntryRecognition()];
        foreach ($plans as $plan) {
            $preview->expect($plan);
            $import->expect($plan);
        }
        $before = $this->stored();
        $verdicts = $this->named = [];
        foreach ($plans as $i => $plan) {
            $shown = $preview->judge($plan, $before);
            if ($shown['verdict'] === EntryRecognition::NEW) {
                $preview->planned($plan);
            }
            $found = $import->judge($plan, $this->stored());
            $this->assertSame([$found['verdict'], $found['fee_line'] !== 0, $found['owner'] ?? null], [$shown['verdict'], $shown['fee_line'] !== 0, $shown['owner'] ?? null], 'the preview says what the import does');
            if ($found['verdict'] === EntryRecognition::BY_HAND) {
                $this->assertSame($found['line'], $shown['line']);
            }
            if (isset($found['owner'])) {
                $this->assertSame($this->lines[$found['line'] - 1]['owner'], $found['owner'], 'the name on the line');
            }
            if ($found['verdict'] === EntryRecognition::NEW) {
                $this->assertNotContains($file[$i], array_column($this->lines, 'entry'), 'written beside its own line: ' . json_encode([$file, $i, $split, $this->lines]));
                $import->written(count($this->lines) + 1);
                $this->write($plan, $file[$i]);
            }
            $verdicts[] = $found['verdict'];
            $this->named[] = $found['line'];
        }
        return $verdicts;
    }

    private function write(array $plan, ?array $entry = null): void
    {
        foreach ($plan['lines'] as $line) {
            $this->store($line['amount'], $plan['days'][0], $line['import_key'], $plan['num_chq'], $plan['owner_other'], $entry);
        }
    }

    /** As the notices ask for: day, amount and name of the file and, where the bank gave one, its reference. */
    private function enterByHand(array $entry): void
    {
        $this->store(-(float) $entry['net'], $entry['day'], '', (string) $entry['ref'], $entry['party'], $entry);
    }

    /** @param ?array $entry what the line was made of, which only the test knows */
    private function store(float $amount, string $day, string $key, string $number, string $owner, ?array $entry): void
    {
        // Dolibarr stores no number "0".
        $this->lines[] = ['id' => count($this->lines) + 1, 'amount' => $amount, 'date' => $day, 'import_key' => $key, 'num_chq' => $number === '0' ? '' : $number, 'owner' => $owner, 'entry' => $entry];
    }

    /** The lines as ImportedEntries::linesOf() gives them. */
    private function stored(): array
    {
        $lines = $this->lines;
        foreach ($lines as $i => $line) {
            if ($i > 0 && $line['import_key'] === EntryRecognition::placeholderFeeKey()) {
                $lines[$i - 1]['next_fee'] = ['id' => $line['id'], 'amount' => $line['amount']];
            }
        }
        return $lines;
    }

    /** Transactions in the account with the reference, day and net amount of the entry. */
    private function transactionsLike(array $entry): int
    {
        $transactions = [];
        foreach ($this->lines as $line) {
            $isFee = in_array($line['import_key'], [EntryRecognition::placeholderFeeKey(), self::feeKey('R1'), self::feeKey('R2')], true);
            if ($isFee) {
                $transactions[count($transactions) - 1]['amount'] += $line['amount'];
            } else {
                $transactions[] = $line;
            }
        }
        return count(array_filter($transactions, static fn(array $t): bool => $t['date'] === $entry['day'] && Amount::match($t['amount'], -(float) $entry['net'])
            && $t['num_chq'] === self::number($entry)));
    }

    /** Different ones among these entries with the reference, day and net amount of the entry. */
    private static function countLike(array $entry, array $entries): int
    {
        return count(array_unique(array_map('json_encode', array_filter($entries, static fn(array $e): bool => [$e['net'], $e['day'], self::number($e)] === [$entry['net'], $entry['day'], self::number($entry)]))));
    }

    private static function number(array $entry): string
    {
        return $entry['ref'] === '0' ? '' : (string) $entry['ref'];
    }

    private static function feeKey(string $reference): string
    {
        return \BankImport\ImportKey::build(EntryPlan::feeReference($reference), '', '', 0, '', '');
    }

    /** The plan of BankImport::planXmlNtry(). */
    private static function plan(array $entry, bool $split): array
    {
        return self::$plans[json_encode([$entry, $split])] ??= self::newPlan($entry, $split);
    }

    private static function newPlan(array $entry, bool $split): array
    {
        $names = $entry['version'] === '08' ? ['creditorParty' => $entry['party']] : ['creditor' => $entry['party']];
        $names += $entry['initiator'] === null ? [] : ['initiator' => $entry['initiator']];
        $xml = (new CamtFixtureBuilder())->statement(['entries' => [[
            'ref' => $entry['ref'], 'amount' => $entry['net'], 'cd' => 'DBIT', 'bookingDate' => $entry['day'], 'details' => [$names], 'additionalInfo' => 'Zahlung',
            'charges' => $entry['fee'] === null ? null : '<TtlChrgsAndTaxAmt Ccy="CHF">' . $entry['fee'] . '</TtlChrgsAndTaxAmt>',
        ]]])->toXml();
        $ntry = simplexml_load_string(preg_replace('/\sxmlns="[^"]+"/', '', $xml, 1))->BkToCstmrStmt->Stmt->Ntry;
        $day = strtotime($entry['day']);
        $plan = EntryPlan::withKeys(EntryPlan::planXmlEntry($ntry, $day, $day, $split, 'Fee'), $ntry);
        return EntryPlan::withParty($plan, $ntry) + ['days' => [$entry['day']]];
    }
}
