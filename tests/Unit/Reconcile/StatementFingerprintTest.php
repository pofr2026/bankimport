<?php

namespace BankImport\Tests\Unit\Reconcile;

use BankImport\Reconcile\CamtParser;
use BankImport\Reconcile\CanonicalStatement;
use BankImport\Reconcile\EntryIdentity;
use BankImport\Reconcile\StatementFingerprint;
use BankImport\Tests\Support\CamtFixtureBuilder;
use PHPUnit\Framework\TestCase;

/**
 * Odcisk treści ekonomicznej wyciągu i rozpoznanie powtórzeń (docs/specs/odbior-ebics.md §7.4,
 * EB-13…EB-15 część J): dokument powtórny (DUPL, numer 999, inny MsgId i Id) to ten sam wyciąg;
 * ten sam rachunek i okres z inną treścią to konflikt; nic nie zależy od bajtów pliku ani IBAN.
 */
class StatementFingerprintTest extends TestCase
{
    private const ACCOUNT = '7';

    /** @return list<array<string, mixed>> */
    private static function januaryEntries(): array
    {
        return [
            ['amount' => '120.00', 'cd' => 'CRDT', 'ref' => 'B-1', 'bookingDate' => '2026-01-05'],
            ['amount' => '30.50', 'cd' => 'DBIT', 'ref' => 'B-2', 'bookingDate' => '2026-01-12'],
            // Bez referencji banku: tożsamość złożona.
            ['amount' => '4.90', 'cd' => 'DBIT', 'bookingDate' => '2026-01-31'],
        ];
    }

    /** @param array<string, mixed> $overrides */
    private static function statement(array $overrides = [], string $messageId = 'MSG-1', string $version = '08'): CanonicalStatement
    {
        $statement = array_merge([
            'id' => 'STMT-2026-01', 'seq' => '12', 'from' => '2026-01-01', 'to' => '2026-01-31',
            'opening' => '1000.00', 'entries' => self::januaryEntries(),
        ], $overrides);
        $result = CamtParser::parse((new CamtFixtureBuilder('camt.053', $version))->messageId($messageId)->statement($statement)->toXml());
        self::assertSame([], $result->errors);
        return $result->document->statements[0];
    }

    public function test_duplicate_document_has_the_same_fingerprint(): void
    {
        $original = StatementFingerprint::of(self::ACCOUNT, self::statement());
        $duplicate = StatementFingerprint::of(self::ACCOUNT, self::statement(
            ['id' => 'STMT-DUPL', 'seq' => '999', 'legalSeq' => '999', 'copyDuplicate' => 'DUPL'],
            'MSG-REPRINT'
        ));

        $this->assertSame($original->periodKey, $duplicate->periodKey);
        $this->assertSame($original->content, $duplicate->content);
        $this->assertSame(StatementFingerprint::DUPLICATE, $duplicate->classify([$original]));
    }

    public function test_message_version_and_entry_order_do_not_matter(): void
    {
        $original = StatementFingerprint::of(self::ACCOUNT, self::statement());
        $reordered = StatementFingerprint::of(self::ACCOUNT, self::statement(
            ['entries' => array_reverse(self::januaryEntries())], 'MSG-2', '04'
        ));

        $this->assertSame($original->content, $reordered->content);
    }

    public function test_same_period_with_different_money_is_a_content_conflict(): void
    {
        $original = StatementFingerprint::of(self::ACCOUNT, self::statement());
        $entries = self::januaryEntries();
        $entries[1]['amount'] = '30.05';
        $changed = StatementFingerprint::of(self::ACCOUNT, self::statement(['entries' => $entries, 'copyDuplicate' => 'DUPL']));

        $this->assertSame($original->periodKey, $changed->periodKey);
        $this->assertNotSame($original->content, $changed->content);
        $this->assertSame(StatementFingerprint::CONTENT_CONFLICT, $changed->classify([$original]));
    }

    /** @return array<string, array{array<string, mixed>}> */
    public static function economicChanges(): array
    {
        $missingEntry = self::januaryEntries();
        array_pop($missingEntry);
        $otherDate = self::januaryEntries();
        $otherDate[0]['bookingDate'] = '2026-01-06';
        $pending = self::januaryEntries();
        $pending[0]['status'] = 'PDNG';
        $otherValueDate = self::januaryEntries();
        $otherValueDate[1]['valueDate'] = '2026-01-13';
        $reversed = self::januaryEntries();
        $reversed[2]['reversal'] = true;
        return [
            'opening balance' => [['opening' => '1000.01']],
            'closing balance' => [['closing' => '1089.61']],
            'value date'      => [['entries' => $otherValueDate]],
            'reversal'        => [['entries' => $reversed]],
            'missing entry'   => [['entries' => $missingEntry]],
            'booking date'    => [['entries' => $otherDate]],
            'entry status'    => [['entries' => $pending]],
        ];
    }

    /**
     * @param array<string, mixed> $change
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('economicChanges')]
    public function test_every_economic_change_changes_the_content(array $change): void
    {
        $this->assertNotSame(
            StatementFingerprint::of(self::ACCOUNT, self::statement())->content,
            StatementFingerprint::of(self::ACCOUNT, self::statement($change))->content
        );
    }

    public function test_other_account_currency_or_period_is_a_new_statement(): void
    {
        $original = StatementFingerprint::of(self::ACCOUNT, self::statement());

        foreach ([
            'account'  => StatementFingerprint::of('8', self::statement()),
            'currency' => StatementFingerprint::of(self::ACCOUNT, self::statement(['currency' => 'EUR'])),
            'period'   => StatementFingerprint::of(self::ACCOUNT, self::statement(['from' => '2026-01-02'])),
        ] as $label => $other) {
            $this->assertNotSame($original->periodKey, $other->periodKey, $label);
            $this->assertSame(StatementFingerprint::NEW, $other->classify([$original]), $label);
        }
        $this->assertSame(StatementFingerprint::NEW, $original->classify([]));
    }

    public function test_a_known_equal_version_wins_over_a_known_conflicting_one(): void
    {
        $entries = self::januaryEntries();
        $entries[0]['amount'] = '121.00';
        $conflicting = StatementFingerprint::of(self::ACCOUNT, self::statement(['entries' => $entries]));
        $original = StatementFingerprint::of(self::ACCOUNT, self::statement());

        $this->assertSame(StatementFingerprint::DUPLICATE, $original->classify([$conflicting, $original]));
    }

    public function test_fingerprint_does_not_depend_on_the_iban_and_does_not_contain_it(): void
    {
        $a = StatementFingerprint::of(self::ACCOUNT, self::statement());
        $b = StatementFingerprint::of(self::ACCOUNT, self::statement(['iban' => CamtFixtureBuilder::OTHER_IBAN]));

        $this->assertSame($a->content, $b->content);
        $this->assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $a->content);
        $this->assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $a->periodKey);
    }

    /**
     * EB-14 (część J): ta sama pozycja z pliku, z paczki EBICS (DUPL 999) i z rekonstrukcji
     * (wyciąg za inny okres, z tą jedną pozycją) ma jedną tożsamość wpisu, gdy bank nadaje
     * `AcctSvcrRef`. Bez referencji tożsamość jest stabilna tylko w obrębie wyciągu (§7.4).
     */
    public function test_same_position_from_file_ebics_and_reconstruction_has_one_identity(): void
    {
        $file = self::statement();
        $ebics = self::statement(['id' => 'STMT-DUPL', 'seq' => '999', 'copyDuplicate' => 'DUPL'], 'MSG-EBICS');
        $reconstruction = self::statement([
            'id' => 'REKONSTRUKCJA', 'seq' => '1', 'from' => '2026-01-12', 'to' => '2026-01-12',
            'opening' => '1089.50', 'entries' => [self::januaryEntries()[1]],
        ], 'MSG-REC');

        $identity = EntryIdentity::of(self::ACCOUNT, $file, $file->entries[1]);
        $this->assertSame($identity, EntryIdentity::of(self::ACCOUNT, $ebics, $ebics->entries[1]));
        $this->assertSame($identity, EntryIdentity::of(self::ACCOUNT, $reconstruction, $reconstruction->entries[0]));
    }

    /**
     * Wpisy bez referencji o tych samych atrybutach złożonych, różniące się tylko statusem albo
     * stornem: kolejność w pliku nie może zmienić odcisku (bramka 2, G2-2).
     */
    public function test_reordering_entries_with_equal_composite_attributes_keeps_the_content(): void
    {
        $twins = [
            ['amount' => '10.00', 'cd' => 'CRDT', 'bookingDate' => '2026-01-07'],
            ['amount' => '10.00', 'cd' => 'CRDT', 'bookingDate' => '2026-01-07', 'reversal' => true],
            ['amount' => '10.00', 'cd' => 'CRDT', 'bookingDate' => '2026-01-07', 'status' => 'PDNG'],
        ];
        $forward = StatementFingerprint::of(self::ACCOUNT, self::statement(['entries' => $twins]));
        $backward = StatementFingerprint::of(self::ACCOUNT, self::statement(['entries' => array_reverse($twins)]));

        $this->assertSame($forward->content, $backward->content);
    }

    /**
     * Wyciąg bez `FrToDt` nie ma znanego okresu: inny taki wyciąg tego rachunku nie jest
     * konfliktem, tylko nowym wyciągiem; równa treść nadal jest duplikatem (bramka 2, G2-1).
     */
    public function test_statements_without_period_never_conflict_by_period(): void
    {
        $first = StatementFingerprint::of(self::ACCOUNT, self::statement(['omit' => ['FrToDt']]));
        $entries = self::januaryEntries();
        array_pop($entries);
        $next = StatementFingerprint::of(self::ACCOUNT, self::statement(['omit' => ['FrToDt'], 'entries' => $entries]));
        $again = StatementFingerprint::of(self::ACCOUNT, self::statement(['omit' => ['FrToDt'], 'id' => 'STMT-DUPL', 'copyDuplicate' => 'DUPL']));

        $this->assertSame(StatementFingerprint::NEW, $next->classify([$first]));
        $this->assertSame(StatementFingerprint::DUPLICATE, $again->classify([$first]));
    }
}
