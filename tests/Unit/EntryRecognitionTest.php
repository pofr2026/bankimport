<?php

namespace BankImport\Tests\Unit;

use BankImport\EntryPlan;
use BankImport\EntryRecognition;
use BankImport\ImportKey;
use BankImport\Tests\Support\CamtFixtureBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What an entry of the file is to the lines already in the account
 * (docs/specs/poprawki-importu.md §4).
 */
final class EntryRecognitionTest extends TestCase
{
    private const REF = 'REF-1';
    private const DAY = '2026-01-15';
    private const NEXT_DAY = '2026-01-16';
    private const PAYMENT = ['amount' => '-80.00'];
    private const REVERSAL = ['amount' => '80.00', 'bookingDate' => '2026-01-20'];

    /**
     * Lines as [amount, day, kind] with kind main | fee | manual (the reference as number, no import key);
     * the entries of the file in their order; what they are.
     */
    public static function filesAndAccounts(): array
    {
        $main = [-80.0, self::DAY, 'main'];
        $payment = self::PAYMENT;
        $reversal = self::REVERSAL;
        $batch = [['amount' => '-10.00'], ['amount' => '-20.00'], ['amount' => '-30.00']];
        $noReference = ['ref' => null];
        return [
            'nothing there'                       => [[], [$payment], ['new']],
            'only a line with that number'        => [[[-80.0, self::DAY, 'manual']], [$payment], ['new']],
            'the same line'                       => [[$main], [$payment], ['duplicate']],
            'imported twice by an old version'    => [[$main, $main], [$payment], ['duplicate']],
            'line and fee line'                   => [[[-79.0, self::DAY, 'main'], [-1.0, self::DAY, 'fee']], [$payment], ['duplicate']],
            'twice with a fee line'               => [[[-79.0, self::DAY, 'main'], [-1.0, self::DAY, 'fee'], [-79.0, self::DAY, 'main'], [-1.0, self::DAY, 'fee']], [$payment], ['duplicate']],
            'fee line deleted by hand'            => [[[-79.0, self::DAY, 'main']], [$payment], ['changed']],
            'split into parts by hand'            => [[[-60.0, self::DAY, 'main'], [-20.0, self::DAY, 'manual']], [$payment], ['changed']],
            'amount changed by hand'              => [[[-75.0, self::DAY, 'main']], [$payment], ['changed']],
            'day changed by hand'                 => [[[-80.0, '2026-01-10', 'main']], [$payment], ['changed']],
            'other amount on another day'         => [[[-75.0, '2026-01-10', 'main']], [$payment], ['conflict']],
            'reversal in a file of its own'       => [[$main], [$reversal], ['conflict']],
            'payment and reversal'                => [[], [$payment, $reversal], ['new', 'conflict']],
            'reversal and payment, payment known' => [[$main], [$reversal, $payment], ['conflict', 'duplicate']],
            'the same, payment changed by hand'   => [[[-75.0, self::DAY, 'main']], [$reversal, $payment], ['conflict', 'changed']],
            'reversal entered by hand'            => [[$main, [80.0, '2026-01-20', 'manual']], [$reversal, $payment], ['duplicate', 'duplicate']],
            'reversal by hand on another day'     => [[$main, [80.0, '2026-01-21', 'manual']], [$payment, $reversal], ['duplicate', 'conflict']],
            'batch'                               => [[], $batch, ['new', 'conflict', 'conflict']],
            'batch, one of two entered by hand'   => [[[-10.0, self::DAY, 'main'], [-20.0, self::DAY, 'manual']], $batch, ['duplicate', 'duplicate', 'conflict']],
            'one line by hand for two entries'    => [[[-10.0, self::DAY, 'main'], [-20.0, self::DAY, 'manual']], [$batch[0], $batch[1], $batch[1]], ['duplicate', 'duplicate', 'repeated']],
            'same amount next day'                => [[], [$payment, $payment + ['bookingDate' => self::NEXT_DAY]], ['new', 'conflict']],
            'the same, entered by hand'           => [[$main, [-80.0, self::NEXT_DAY, 'manual']], [$payment, $payment + ['bookingDate' => self::NEXT_DAY]], ['duplicate', 'duplicate']],
            'standing reference, next month'      => [[$main, [-80.0, self::NEXT_DAY, 'manual']], [$payment + ['bookingDate' => '2026-02-16']], ['changed']],
            'identical'                           => [[], [$payment, $payment], ['new', 'repeated']],
            'identical, line changed by hand'     => [[[-75.0, self::DAY, 'main']], [$payment, $payment], ['changed', 'repeated']],
            'identical, both there'               => [[$main, [-80.0, self::DAY, 'manual']], [$payment, $payment], ['duplicate', 'duplicate']],
            'identical, without reference'        => [[], [$noReference, $noReference, $noReference], ['new', 'repeated', 'repeated']],
            'other amount, without reference'     => [[], [$noReference, $noReference + $payment], ['new', 'new']],
        ];
    }

    /** @param list<array{0: float, 1: string, 2: string}> $account */
    #[DataProvider('filesAndAccounts')]
    public function test_every_line_stands_for_one_entry_of_the_file(array $account, array $entries, array $verdicts): void
    {
        $lines = [];
        foreach ($account as $i => [$amount, $day, $kind]) {
            $key = ['main' => self::key(self::REF), 'fee' => self::key(EntryPlan::feeReference(self::REF)), 'manual' => ''][$kind];
            $lines[] = ['id' => 11 + $i, 'amount' => $amount, 'date' => $day, 'import_key' => $key, 'num_chq' => self::REF];
        }
        // The setting for fees of this import has no say in it.
        foreach ([false, true] as $splitFees) {
            $this->assertSame($verdicts, self::verdicts($entries, $lines, $splitFees), $splitFees ? 'fees split' : 'fees not split');
        }
    }

    public static function filesForAnEmptyAccount(): array
    {
        return array_filter(self::filesAndAccounts(), static fn(array $case): bool => $case[0] === []);
    }

    /** The commit meets the written lines in the database, the preview the planned ones: same verdicts. */
    #[DataProvider('filesForAnEmptyAccount')]
    public function test_the_preview_says_what_the_commit_does(array $account, array $entries, array $verdicts): void
    {
        $recognition = new EntryRecognition();
        $lines = $found = [];
        foreach ($entries as $entry) {
            $plan = self::plan($entry, true);
            $verdict = $recognition->judge($plan, $lines)['verdict'];
            if ($verdict === EntryRecognition::NEW) {
                $id = count($lines) + 1;
                foreach ($plan['lines'] as $line) {
                    $lines[] = ['id' => count($lines) + 1, 'amount' => $line['amount'], 'date' => $plan['days'][0],
                        'import_key' => $line['import_key'], 'num_chq' => $plan['num_chq']];
                }
                $recognition->written($id);
            }
            $found[] = $verdict;
        }
        $this->assertSame($verdicts, $found);
    }

    /** The day stored by a server in another time zone is the entry's own day, not a changed one. */
    public function test_each_day_the_entry_may_have_been_stored_under_is_its_day(): void
    {
        $line = ['id' => 5, 'amount' => -10.0, 'date' => self::NEXT_DAY, 'import_key' => self::key(self::REF), 'num_chq' => self::REF];
        $plan = self::plan([]);
        $this->assertSame(EntryRecognition::CHANGED, (new EntryRecognition())->judge($plan, [$line])['verdict']);
        $this->assertSame(EntryRecognition::DUPLICATE, (new EntryRecognition())->judge(['days' => [self::DAY, self::NEXT_DAY]] + $plan, [$line])['verdict']);
    }

    public function test_a_line_stored_under_a_former_key_is_never_written_again(): void
    {
        $plan = ['former_keys' => ['formerlyMisread']] + self::plan(['ref' => null, 'amount' => '-12.50']);
        $line = ['id' => 5, 'amount' => -1250.0, 'date' => self::DAY, 'import_key' => 'formerlyMisread', 'num_chq' => ''];
        $this->assertSame(['verdict' => EntryRecognition::MISREAD, 'line' => 5, 'fee_line' => 0], (new EntryRecognition())->judge($plan, [$line]));
        // Its amount was corrected by hand.
        $corrected = ['amount' => -12.5] + $line;
        $this->assertSame(['verdict' => EntryRecognition::DUPLICATE, 'line' => 5, 'fee_line' => 0], (new EntryRecognition())->judge($plan, [$corrected]));
    }

    /** Of two equal rows an earlier version stored one: the other one is a repetition, not a new line. */
    public function test_a_repeated_row_stored_under_a_former_key_is_not_written(): void
    {
        $plan = ['former_keys' => ['formerlyMisread']] + self::plan(['ref' => null]);
        $line = ['id' => 5, 'amount' => $plan['lines'][0]['amount'], 'date' => self::DAY, 'import_key' => 'formerlyMisread', 'num_chq' => ''];
        foreach ([[$line, EntryRecognition::DUPLICATE], [['amount' => 77.0] + $line, EntryRecognition::MISREAD]] as [$stored, $first]) {
            $recognition = new EntryRecognition();
            $second = $first === EntryRecognition::DUPLICATE ? EntryRecognition::REPEATED : $first;
            $this->assertSame([$first, $second], [$recognition->judge($plan, [$stored])['verdict'], $recognition->judge($plan, [$stored])['verdict']]);
        }
    }

    public function test_a_former_key_does_not_claim_the_line_of_another_row(): void
    {
        $other = self::plan(['ref' => null, 'amount' => '-1250.00']);
        $line = ['id' => 5, 'amount' => -1250.0, 'date' => self::DAY, 'import_key' => $other['lines'][0]['import_key'], 'num_chq' => ''];
        $recognition = new EntryRecognition();
        $this->assertSame(EntryRecognition::DUPLICATE, $recognition->judge($other, [$line])['verdict']);
        $plan = ['former_keys' => [$line['import_key']]] + self::plan(['ref' => null, 'amount' => '-12.50']);
        $this->assertSame(EntryRecognition::NEW, $recognition->judge($plan, [$line])['verdict']);
    }

    /** @return list<string> as the preview judges the entries in turn */
    private static function verdicts(array $entries, array $lines, bool $splitFees): array
    {
        $recognition = new EntryRecognition();
        $found = [];
        foreach ($entries as $entry) {
            $plan = self::plan($entry, $splitFees);
            $found[] = $verdict = $recognition->judge($plan, $lines)['verdict'];
            if ($verdict === EntryRecognition::NEW) {
                $recognition->planned($plan);
            }
        }
        return $found;
    }

    /** A signed amount for short tables; the fee of 1.00 is embedded in every entry. */
    private static function plan(array $entry, bool $splitFees = false): array
    {
        $amount = $entry['amount'] ?? '-10.00';
        $negative = $amount[0] === '-';
        $xml = (new CamtFixtureBuilder())->statement(['entries' => [[
            'amount' => ltrim($amount, '-'), 'cd' => $negative ? 'DBIT' : 'CRDT',
            'charges' => '<TtlChrgsAndTaxAmt Ccy="CHF">1.00</TtlChrgsAndTaxAmt>',
        ] + $entry + ['ref' => self::REF, 'bookingDate' => self::DAY]]])->toXml();
        $ntry = simplexml_load_string(preg_replace('/\sxmlns="[^"]+"/', '', $xml, 1))->BkToCstmrStmt->Stmt->Ntry;
        $day = strtotime((string) $ntry->BookgDt->Dt);
        $plan = EntryPlan::planXmlEntry($ntry, $day, $day, $splitFees, 'Fee');
        return $plan + ['bank_ref' => $plan['num_chq'], 'days' => [(string) $ntry->BookgDt->Dt], 'former_keys' => []];
    }

    private static function key(string $reference): string
    {
        return ImportKey::build($reference, '', '', 0, '', '');
    }
}
