<?php

namespace BankImport\Tests\Unit;

use BankImport\EntryPlan;
use BankImport\EntryRecognition;
use BankImport\EntryText;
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
     * Lines as [amount, day, kind, name] with kind main | fee | manual (the reference as number, no import key) and
     * the name of the other party, if any; the entries of the file in their order; what they are.
     */
    public static function filesAndAccounts(): array
    {
        $main = [-80.0, self::DAY, 'main'];
        $payment = self::PAYMENT;
        $reversal = self::REVERSAL;
        $batch = [['amount' => '-10.00'], ['amount' => '-20.00'], ['amount' => '-30.00']];
        $noReference = ['ref' => null];
        $to = static fn(string $name): array => $payment + ['details' => [['creditor' => $name]]];
        $to08 = static fn(string $name, array $initiator = []): array => $payment + ['details' => [['creditorParty' => $name] + $initiator]];
        $erika = ['initiator' => 'Erika Beispiel'];
        $line = static fn(string $name, string $kind = 'main'): array => [-80.0, self::DAY, $kind, $name];
        return [
            'other party'                         => [[$line('Alfa AG')], [$to('Beta AG')], ['other_party']],
            'other party in the same file'        => [[], [$to('Alfa AG'), $to('Beta AG'), $to('Beta AG'), $to('Alfa AG')], ['new', 'other_party', 'repeated', 'repeated']],
            'the same again'                      => [[$line('Alfa AG')], [$to('Alfa AG'), $to('Beta AG')], ['duplicate', 'other_party']],
            'other party first'                   => [[$line('Alfa AG')], [$to('Beta AG'), $to('Alfa AG')], ['other_party', 'duplicate']],
            'other party entered by hand'         => [[$line('Alfa AG'), $line('Beta AG', 'manual')], [$to('Alfa AG'), $to('Beta AG')], ['duplicate', 'duplicate']],
            'the same, other order'               => [[$line('Alfa AG'), $line('Beta AG', 'manual')], [$to('Beta AG'), $to('Alfa AG')], ['duplicate', 'duplicate']],
            'by hand without a name'              => [[$line('Alfa AG'), $line('', 'manual')], [$to('Alfa AG'), $to('Beta AG')], ['duplicate', 'duplicate']],
            'a third party beside a nameless line' => [[$line('')], [$to('Alfa AG'), $to('Beta AG')], ['duplicate', 'other_party']],
            'nameless line, others by name'       => [[$line('Alfa AG'), $line('', 'manual'), $line('Gamma AG', 'manual')], [$to('Alfa AG'), $to('Gamma AG'), $to('Beta AG')], ['duplicate', 'duplicate', 'duplicate']],
            'nameless line first'                 => [[$line(''), $line('Beta AG', 'manual')], [$to('Beta AG'), $to('Alfa AG')], ['duplicate', 'duplicate']],
            'cut name beside the whole one'       => [[$line('Muster'), $line('Muster AG', 'manual')], [$to('Muster AG'), $to('Muster')], ['duplicate', 'duplicate']],
            '.08, other party in the same file'   => [[], [$to08('Alfa AG'), $to08('Beta AG'), $to08('Alfa AG')], ['new', 'other_party', 'repeated']],
            '.08 with one initiator'              => [[], [$to08('Alfa AG', $erika), $to08('Beta AG', $erika)], ['new', 'other_party']],
            '.08, line with the initiator'        => [[$line('Erika Beispiel')], [$to08('Alfa AG', $erika)], ['duplicate']],
            '.08, line without a name'            => [[$line('')], [$to08('Alfa AG', $erika)], ['duplicate']],
            '.08, known, then another party'      => [[$line('Alfa AG')], [$to08('Beta AG', $erika), $to08('Alfa AG', $erika)], ['other_party', 'duplicate']],
            // The price of the case above: the line may as well hold the initiating party of this entry.
            '.08, party initiates the other one'  => [[$line('Erika Beispiel')], [$to08('Beta AG', $erika)], ['duplicate']],
            '.08, entered by hand'                => [[$line('Erika Beispiel'), $line('Beta AG', 'manual')], [$to08('Beta AG', $erika), $to08('Alfa AG', $erika)], ['duplicate', 'duplicate']],
            '.08, line of another party'          => [[$line('Gamma AG')], [$to08('Alfa AG', $erika)], ['other_party']],
            'other party, other amount'           => [[[-75.0, self::DAY, 'main', 'Alfa AG']], [$to('Alfa AG'), $to('Beta AG')], ['changed', 'changed']],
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
        foreach ($account as $i => $stored) {
            [$amount, $day, $kind, $name] = $stored + [3 => ''];
            $key = ['main' => self::key(self::REF), 'fee' => self::key(EntryPlan::feeReference(self::REF)), 'manual' => ''][$kind];
            $lines[] = ['id' => 11 + $i, 'amount' => $amount, 'date' => $day, 'import_key' => $key, 'num_chq' => self::REF, 'owner' => $name];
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
                        'import_key' => $line['import_key'], 'num_chq' => $plan['num_chq'], 'owner' => $plan['owner_other']];
                }
                $recognition->written($id);
            }
            $found[] = $verdict;
        }
        $this->assertSame($verdicts, $found);
    }

    /** @return array<string, array{string, string, bool}> stored name, name in the file, whether they may be one party */
    public static function names(): array
    {
        $long = str_repeat('Verein für Beispiele und Muster ', 9);
        return [
            'letter case'                 => ['MÜLLER & SÖHNE AG', 'Müller & Söhne AG', true],
            'spaces and punctuation'      => ['Muster  AG Bern', 'Muster AG, "Bern"', true],
            'cut between words'           => ['Muster', 'Muster AG Bern', true],
            'cut by a bank after 27'      => [substr('Stiftung Beispielwissenschaften', 0, 27), 'Stiftung Beispielwissenschaften', true],
            'cut with punctuation'        => [substr('Meier & Co. Handelsgesellschaft mbH', 0, 27), 'Meier & Co. Handelsgesellschaft mbH', true],
            'stored without markup'       => ['AB <Muster> AG', 'A<B Muster AG', true],
            'cut by the import'           => [substr($long, 0, 255), $long, true],
            'no name stored'              => ['', 'Alfa AG', true],
            'no name in the file'         => ['Alfa AG', '', true],
            'other name'                  => ['Alfa AG', 'Beta AG', false],
            'name that only starts alike' => ['Meier', 'Meierhans', false],
            'changed by hand'             => ['Mueller', 'Müller', false],
            'pattern characters'          => ['A.A (x)', 'AbA (x)', false],
        ];
    }

    /** A difference in the notation or by a cut is no other party. */
    #[DataProvider('names')]
    public function test_a_name_in_another_notation_is_the_same_party(string $stored, string $name, bool $same): void
    {
        foreach ([[$stored, $name], [$name, $stored]] as [$inAccount, $inFile]) {
            $line = ['id' => 5, 'amount' => -10.0, 'date' => self::DAY, 'import_key' => self::key(self::REF), 'num_chq' => self::REF, 'owner' => $inAccount];
            $found = (new EntryRecognition())->judge(['owner_other' => $inFile, 'party' => $inFile] + self::plan([]), [$line]);
            $this->assertSame($same ? ['verdict' => EntryRecognition::DUPLICATE, 'line' => 5, 'fee_line' => 0]
                : ['verdict' => EntryRecognition::OTHER_PARTY, 'line' => 5, 'fee_line' => 0, 'owner' => $inAccount], $found);
        }
    }

    /** The day stored by a server in another time zone is the entry's own day, not a changed one. */
    public function test_each_day_the_entry_may_have_been_stored_under_is_its_day(): void
    {
        $line = ['id' => 5, 'amount' => -10.0, 'date' => self::NEXT_DAY, 'import_key' => self::key(self::REF), 'num_chq' => self::REF, 'owner' => ''];
        $plan = self::plan([]);
        $this->assertSame(EntryRecognition::CHANGED, (new EntryRecognition())->judge($plan, [$line])['verdict']);
        $this->assertSame(EntryRecognition::DUPLICATE, (new EntryRecognition())->judge(['days' => [self::DAY, self::NEXT_DAY]] + $plan, [$line])['verdict']);
    }

    public function test_a_line_stored_under_a_former_key_is_never_written_again(): void
    {
        $plan = ['former_keys' => ['formerlyMisread']] + self::plan(['ref' => null, 'amount' => '-12.50']);
        $line = ['id' => 5, 'amount' => -1250.0, 'date' => self::DAY, 'import_key' => 'formerlyMisread', 'num_chq' => '', 'owner' => ''];
        $this->assertSame(['verdict' => EntryRecognition::MISREAD, 'line' => 5, 'fee_line' => 0], (new EntryRecognition())->judge($plan, [$line]));
        // Its amount was corrected by hand.
        $corrected = ['amount' => -12.5] + $line;
        $this->assertSame(['verdict' => EntryRecognition::DUPLICATE, 'line' => 5, 'fee_line' => 0], (new EntryRecognition())->judge($plan, [$corrected]));
    }

    /**
     * Lines of an entry of 200.00 with a fee of 2.00 and the placeholder "0" as reference, or of one with its keys, as
     * [amount, key, amount of the fee line written next]; what they are to each of the entries of the file.
     */
    public static function placeholderAccounts(): array
    {
        [$entry, $whole] = [-200.0, -198.0];
        return [
            'split'                          => [[[-198.0, 'S', -2.0]], [$entry], ['split 11 12']],
            'whole'                          => [[[-200.0, 'W', null]], [$entry], ['whole 11 0']],
            'whole, amount changed by hand'  => [[[-150.0, 'W', null]], [$entry], ['whole 11 0']],
            'fee line changed'               => [[[-198.0, 'S', -3.0]], [$entry], ['misread 11 12']],
            'fee line deleted'               => [[[-198.0, 'S', null]], [$entry], ['misread 11 0']],
            'whole before a stray fee line'  => [[[-200.0, 'W', -2.0]], [$entry], ['misread 11 12']],
            'split twice in the file'        => [[[-198.0, 'S', -2.0]], [$entry, $entry], ['split 11 12', 'repeated 11 12']],
            'beside the whole one'           => [[[-198.0, 'S', null], [-198.0, 'S', -2.0]], [$entry, $whole], ['split 21 22', 'duplicate 11 0']],
            'the same, other order'          => [[[-198.0, 'S', null], [-198.0, 'S', -2.0]], [$whole, $entry], ['duplicate 11 0', 'split 21 22']],
            'the whole one after it'         => [[[-198.0, 'S', -2.0]], [$entry, $whole], ['split 11 12', 'misread 11 12']],
            'the whole one before it'        => [[[-198.0, 'S', -2.0]], [$whole, $entry], ['misread 11 12', 'split 11 12']],
        ];
    }

    #[DataProvider('placeholderAccounts')]
    public function test_an_entry_with_a_placeholder_reference_is_recognized_by_its_fee_line(array $account, array $entries, array $found): void
    {
        $lines = [];
        foreach ($account as $i => [$amount, $key, $fee]) {
            $id = 10 * $i + 11;
            $lines[] = ['id' => $id, 'amount' => $amount, 'date' => self::DAY, 'import_key' => $key, 'num_chq' => '0', 'owner' => '']
                + ($fee === null ? [] : ['next_fee' => ['id' => $id + 1, 'amount' => $fee]]);
        }
        foreach (['fees split' => 'S', 'fees not split' => 'W'] as $setting => $key) {
            $recognition = new EntryRecognition();
            $verdicts = [];
            foreach ($entries as $amount) {
                // The key of the whole entry of 198.00 is that of the main line of the other one.
                [$own, $former, $split] = $amount === -198.0 ? ['S', [], []] : [$key, [$key === 'S' ? 'W' : 'S'], ['S']];
                $plan = ['bank_ref' => '', 'party' => '', 'former_owner' => '', 'owner_other' => '', 'num_chq' => '0', 'days' => [self::DAY], 'former_keys' => $former,
                    'split_keys' => $split, 'is_camt' => true, 'is_split' => $split !== [] && $key === 'S', 'lines' => [['amount' => $amount, 'import_key' => $own]]];
                $verdicts[] = implode(' ', $recognition->judge($plan, $lines));
            }
            // A split line without the setting, or a whole one with it, is named as such.
            $expected = array_map(static fn(string $v): string => $v === 'split 11 12' || $v === 'split 21 22' ? ($key === 'S' ? 'duplicate' : 'other_setting') . substr($v, 5)
                : ($v === 'whole 11 0' ? ($key === 'W' ? 'duplicate' : 'other_setting') . substr($v, 5) : $v), $found);
            $this->assertSame($expected, $verdicts, $setting);
        }
    }

    /** Of two equal rows an earlier version stored one: the other one is a repetition, not a new line. */
    public function test_a_repeated_row_stored_under_a_former_key_is_not_written(): void
    {
        $plan = ['former_keys' => ['formerlyMisread']] + self::plan(['ref' => null]);
        $line = ['id' => 5, 'amount' => $plan['lines'][0]['amount'], 'date' => self::DAY, 'import_key' => 'formerlyMisread', 'num_chq' => '', 'owner' => ''];
        foreach ([[$line, EntryRecognition::DUPLICATE], [['amount' => 77.0] + $line, EntryRecognition::MISREAD]] as [$stored, $first]) {
            $recognition = new EntryRecognition();
            $second = $first === EntryRecognition::DUPLICATE ? EntryRecognition::REPEATED : $first;
            $this->assertSame([$first, $second], [$recognition->judge($plan, [$stored])['verdict'], $recognition->judge($plan, [$stored])['verdict']]);
        }
    }

    public function test_a_former_key_does_not_claim_the_line_of_another_row(): void
    {
        $other = self::plan(['ref' => null, 'amount' => '-1250.00']);
        $line = ['id' => 5, 'amount' => -1250.0, 'date' => self::DAY, 'import_key' => $other['lines'][0]['import_key'], 'num_chq' => '', 'owner' => ''];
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
        return EntryPlan::withParty($plan, $ntry) + ['bank_ref' => $plan['num_chq'], 'days' => [(string) $ntry->BookgDt->Dt], 'former_keys' => []];
    }

    private static function key(string $reference): string
    {
        return ImportKey::build($reference, '', '', 0, '', '');
    }
}
