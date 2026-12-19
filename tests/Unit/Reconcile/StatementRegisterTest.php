<?php

namespace BankImport\Tests\Unit\Reconcile;

use BankImport\Reconcile\CamtParser;
use BankImport\Reconcile\CanonicalDocument;
use BankImport\Reconcile\LedgerAccount;
use BankImport\Reconcile\StatementFingerprint;
use BankImport\Reconcile\StatementRegister;
use BankImport\Tests\Support\CamtFixtureBuilder;
use PHPUnit\Framework\TestCase;

/**
 * Czysta część rejestru wyciągów 2C (docs/specs/tryb-uzgadniaj.md §25.4, §29; W-4, W-5): które
 * wyciągi i awiza pliku należą do rachunku Dolibarra, jakie wartości nagłówka idą do bazy (bez
 * numeru rachunku z pliku, UZG-63), jaki mają odcisk z wersją przepisu i czy są nowe, powtórzone
 * albo w konflikcie z już zarejestrowanymi.
 */
final class StatementRegisterTest extends TestCase
{
    private const ACCOUNT_ID = 7;

    private static function account(string $currency = 'CHF', ?string $iban = CamtFixtureBuilder::IBAN, ?string $number = null): LedgerAccount
    {
        return new LedgerAccount(1, self::ACCOUNT_ID, $currency, $iban, $number);
    }

    /** @param list<array<string, mixed>> $statements */
    private static function document(array $statements, string $type = 'camt.053', string $messageId = 'MSG-FIKCYJNY-1'): CanonicalDocument
    {
        $builder = (new CamtFixtureBuilder($type))->messageId($messageId);
        foreach ($statements as $statement) {
            $builder->statement($statement);
        }
        $parsed = CamtParser::parse($builder->toXml());
        self::assertSame([], $parsed->errors);
        return $parsed->document;
    }

    /** @param array<string, mixed> $overrides */
    private static function january(array $overrides = []): array
    {
        return array_merge([
            'id' => 'STMT-2026-01', 'seq' => '12', 'legalSeq' => '3', 'from' => '2026-01-01', 'to' => '2026-01-31',
            'opening' => '1000.00',
            'entries' => [
                ['amount' => '120.00', 'cd' => 'CRDT', 'ref' => 'B-1', 'bookingDate' => '2026-01-05'],
                ['amount' => '30.50', 'cd' => 'DBIT', 'ref' => 'B-2', 'bookingDate' => '2026-01-12'],
            ],
        ], $overrides);
    }

    public function test_statement_of_the_account_becomes_a_header_with_its_fingerprint(): void
    {
        $document = self::document([self::january()]);
        $plan = StatementRegister::plan($document, self::account(), []);

        $this->assertCount(1, $plan);
        $fingerprint = StatementFingerprint::of((string) self::ACCOUNT_ID, $document->statements[0]);
        $this->assertSame(0, $plan[0]['index']);
        $this->assertSame(StatementFingerprint::NEW, $plan[0]['classification']);
        $this->assertSame($fingerprint->content, $plan[0]['fingerprint']->content);
        $this->assertSame([
            'message_type'       => 'camt.053',
            'statement_id'       => 'STMT-2026-01',
            'electronic_seq_nb'  => '12',
            'legal_seq_nb'       => '3',
            'copy_duplicate'     => null,
            'currency'           => 'CHF',
            'date_from'          => '2026-01-01',
            'date_to'            => '2026-01-31',
            'opening_balance'    => 100000,
            'closing_balance'    => 108950,
            'entry_count'        => 2,
            'fingerprint'        => $fingerprint->content,
            'period_key'         => $fingerprint->periodKey,
            'fingerprint_recipe' => StatementFingerprint::RECIPE,
        ], $plan[0]['header']);
    }

    public function test_statements_of_other_accounts_or_currencies_are_left_out_and_keep_their_index(): void
    {
        $document = self::document([
            self::january(['iban' => CamtFixtureBuilder::OTHER_IBAN, 'id' => 'FOREIGN']),
            self::january(['currency' => 'EUR', 'id' => 'EUR-1']),
            self::january(['id' => 'OWN-1']),
        ]);
        $plan = StatementRegister::plan($document, self::account(), []);

        $this->assertSame([2], array_column($plan, 'index'), 'index = position in the file (source coordinates)');
        $this->assertSame('OWN-1', $plan[0]['header']['statement_id']);
        $this->assertSame([], StatementRegister::plan(self::document([self::january(['iban' => CamtFixtureBuilder::OTHER_IBAN])]), self::account(), []));
        $this->assertSame([], StatementRegister::plan($document, self::account('CHF', null), []), 'Dolibarr account without IBAN matches nothing');
    }

    public function test_account_without_iban_is_matched_by_other_id(): void
    {
        $document = self::document([self::january(['otherId' => CamtFixtureBuilder::OTHER_ID])]);
        $this->assertCount(1, StatementRegister::plan($document, self::account('CHF', null, CamtFixtureBuilder::OTHER_ID), []));
    }

    /** @return array<string, array{0: string}> */
    public static function idsCarryingTheIban(): array
    {
        $iban = CamtFixtureBuilder::IBAN;
        return [
            'compact'    => [$iban . '-2026-01'],
            'lower case' => ['S-' . strtolower($iban)],
            'spaced'     => ['S ' . trim(chunk_split($iban, 4, ' ')) . ' 01'],
            // National forms: without the country code (e.g. a Polish NRB) and the BBAN alone.
            'no country' => [substr($iban, 2) . '/2026/01'],
            'bban'       => ['S-' . substr($iban, 4)],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('idsCarryingTheIban')]
    public function test_account_identifier_inside_the_statement_id_is_masked(string $id): void
    {
        $plan = StatementRegister::plan(self::document([self::january(['id' => $id])]), self::account(), []);

        $stored = $plan[0]['header']['statement_id'];
        $this->assertStringContainsString(StatementRegister::MASK, $stored);
        $this->assertLessThanOrEqual(strlen($id), strlen($stored));
        $compact = static fn(string $text): string => strtoupper(str_replace(' ', '', $text));
        $this->assertStringNotContainsString(substr(CamtFixtureBuilder::IBAN, 4), $compact(json_encode($plan[0]['header'])));
    }

    public function test_other_id_inside_the_statement_id_is_masked(): void
    {
        $plan = StatementRegister::plan(
            self::document([self::january(['otherId' => CamtFixtureBuilder::OTHER_ID, 'id' => CamtFixtureBuilder::OTHER_ID . '/01'])]),
            self::account('CHF', null, CamtFixtureBuilder::OTHER_ID),
            []
        );
        $this->assertSame(StatementRegister::MASK . '/01', $plan[0]['header']['statement_id']);
    }

    public function test_repeated_statement_is_a_duplicate_and_same_period_with_other_content_a_conflict(): void
    {
        $original = self::document([self::january()]);
        $known = [StatementRegister::plan($original, self::account(), [])[0]['fingerprint']];

        $reprint = self::document([self::january(['id' => 'DUPL-1', 'seq' => '999', 'copyDuplicate' => 'DUPL'])], 'camt.053', 'MSG-OTHER');
        $this->assertSame(StatementFingerprint::DUPLICATE, StatementRegister::plan($reprint, self::account(), $known)[0]['classification']);

        $changed = self::document([self::january(['opening' => '999.00'])]);
        $this->assertSame(StatementFingerprint::CONTENT_CONFLICT, StatementRegister::plan($changed, self::account(), $known)[0]['classification']);

        $twice = StatementRegister::plan(self::document([self::january(), self::january(['id' => 'AGAIN'])]), self::account(), []);
        $this->assertSame([StatementFingerprint::NEW, StatementFingerprint::DUPLICATE], array_column($twice, 'classification'), 'within one file');
    }

    public function test_known_fingerprints_restored_from_storage_classify_like_the_originals(): void
    {
        $plan = StatementRegister::plan(self::document([self::january()]), self::account(), []);
        $restored = StatementFingerprint::restore($plan[0]['header']['period_key'], $plan[0]['header']['fingerprint']);

        $changed = self::document([self::january(['opening' => '999.00'])]);
        $this->assertSame(StatementFingerprint::CONTENT_CONFLICT, StatementRegister::plan($changed, self::account(), [$restored])[0]['classification']);
        $this->assertSame(StatementFingerprint::DUPLICATE, StatementRegister::plan(self::document([self::january()]), self::account(), [$restored])[0]['classification']);
    }

    public function test_notifications_have_no_period_and_are_never_in_conflict(): void
    {
        $notification = static fn(string $amount): CanonicalDocument => self::document([[
            'id' => 'NTF-1', 'from' => '2026-01-05', 'to' => '2026-01-05',
            'entries' => [['amount' => $amount, 'cd' => 'CRDT', 'ref' => 'B-1', 'bookingDate' => '2026-01-05']],
        ]], 'camt.054');
        $first = StatementRegister::plan($notification('120.00'), self::account(), []);

        $this->assertSame('camt.054', $first[0]['header']['message_type']);
        $this->assertNull($first[0]['header']['period_key']);
        $this->assertNull($first[0]['header']['opening_balance']);
        $this->assertSame(
            StatementFingerprint::NEW,
            StatementRegister::plan($notification('80.00'), self::account(), [$first[0]['fingerprint']])[0]['classification']
        );
    }

    public function test_texts_longer_than_the_iso_limits_refuse_the_file(): void
    {
        $this->expectExceptionMessage(StatementRegister::REFUSED_FIELD_TOO_LONG);
        StatementRegister::plan(self::document([self::january(['id' => str_repeat('A', StatementRegister::FIELD_LIMITS['statement_id'] + 1)])]), self::account(), []);
    }

    public function test_the_plan_never_carries_the_account_number(): void
    {
        $plan = StatementRegister::plan(self::document([self::january(['id' => CamtFixtureBuilder::IBAN])]), self::account(), []);
        $bban = substr(CamtFixtureBuilder::IBAN, 4);
        $this->assertStringNotContainsString($bban, json_encode($plan));
        $this->assertStringNotContainsString($bban, print_r($plan, true));
    }

    public function test_mask_hides_a_known_account_number_in_any_text(): void
    {
        // Used for texts written before reconcile mode (import table ids), with Dolibarr's numbers.
        $this->assertSame('X-' . StatementRegister::MASK, StatementRegister::mask('X-' . CamtFixtureBuilder::IBAN, CamtFixtureBuilder::IBAN, null));
        $this->assertSame(StatementRegister::MASK . '/1', StatementRegister::mask(CamtFixtureBuilder::OTHER_ID . '/1', null, CamtFixtureBuilder::OTHER_ID));
        $this->assertSame('PLAIN', StatementRegister::mask('PLAIN', null, null));
    }
}
