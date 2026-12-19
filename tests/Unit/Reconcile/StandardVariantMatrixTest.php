<?php

namespace BankImport\Tests\Unit\Reconcile;

use BankImport\Reconcile\AccountMatch;
use BankImport\Reconcile\CamtDetailLinker;
use BankImport\Reconcile\CamtParser;
use BankImport\Reconcile\CanonicalStatement;
use BankImport\Reconcile\MatchResult;
use BankImport\Reconcile\ReconcileEngine;
use BankImport\Reconcile\StatementChecks;
use BankImport\Tests\Support\CamtFixtureBuilder;
use BankImport\Tests\Support\MatchInputBuilder as B;
use PHPUnit\Framework\TestCase;

/**
 * Macierz wariantów dopuszczonych przez ISO 20022 (docs/specs/tryb-uzgadniaj.md §25.4,
 * kryterium 2P-4; wyniki w §26.2). Każdy wariant przechodzi cały czysty przebieg tak, jak
 * zrobi to klej: plik XML z CamtFixtureBuilder → CamtParser → CamtDetailLinker →
 * StatementChecks i AccountMatch → ReconcileEngine. Fikstury fikcyjne.
 *
 * Kwoty w plikach tekstem z dwoma miejscami, linie Dolibarra w jednostkach minimalnych.
 */
class StandardVariantMatrixTest extends TestCase
{
    private const JANUARY = ['from' => '2026-01-01', 'to' => '2026-01-31'];
    private const PERIOD = ['periodFrom' => '2026-01-01', 'periodTo' => '2026-01-31'];

    /** Księgowanie zbiorcze camt.053 bez szczegółów i jego awizo camt.054. */
    private const COLLECTIVE = ['amount' => '600.00', 'ref' => 'B-8', 'ntryRef' => 'N-8', 'bookingDate' => '2026-01-20', 'batch' => '2'];
    private const NOTIFIED_DETAILS = [['amount' => '350.00', 'ref' => 'D-1', 'e2e' => 'E-1'], ['amount' => '250.00', 'ref' => 'D-2', 'e2e' => 'E-2']];

    /**
     * Wyciągi wszystkich plików; każdy plik musi się wczytać bez błędu.
     *
     * @return list<CanonicalStatement>
     */
    private static function parse(string ...$files): array
    {
        $statements = [];
        foreach ($files as $xml) {
            $result = CamtParser::parse($xml);
            self::assertSame([], $result->errors);
            $statements = array_merge($statements, $result->document->statements);
        }
        return $statements;
    }

    /** @param array<string, mixed> ...$statements */
    private static function camt053(array ...$statements): string
    {
        return self::camt053InVersion('08', ...$statements);
    }

    /** @param array<string, mixed> ...$statements */
    private static function camt053InVersion(string $version, array ...$statements): string
    {
        $builder = new CamtFixtureBuilder('camt.053', $version);
        foreach ($statements as $statement) {
            $builder->statement($statement);
        }
        return $builder->toXml();
    }

    /** @param array<string, mixed> $statement */
    private static function camt054(array $statement): string
    {
        return (new CamtFixtureBuilder('camt.054', '08'))->statement($statement)->toXml();
    }

    /**
     * Przebieg kleju po wczytaniu, w kolejności z CamtDetailLinker: najpierw `account_match`
     * (dokumenty innego rachunku albo waluty odpadają), potem dopięcie awiz, kontrole wyciągu
     * (do silnika tylko wyciągi bez kontroli blokującej), silnik.
     *
     * @param list<CanonicalStatement> $statements
     * @param list<CanonicalStatement> $notifications
     * @param list<\BankImport\Reconcile\LedgerLine> $lines
     * @param array<string, mixed> $options dla MatchInputBuilder::input()
     */
    private static function reconcile(array $statements, array $notifications, array $lines, array $options = []): MatchResult
    {
        $ownAccount = static fn(CanonicalStatement $document): bool => !StatementChecks::isBlocking(
            [AccountMatch::check($document, B::CURRENCY, CamtFixtureBuilder::IBAN, null)]
        );
        $linked = CamtDetailLinker::link(array_filter($statements, $ownAccount), array_filter($notifications, $ownAccount))->statements;
        $usable = [];
        foreach ($linked as $statement) {
            if (!StatementChecks::isBlocking(StatementChecks::run($statement))) {
                $usable[] = $statement;
            }
        }
        return ReconcileEngine::match(B::input($usable, $lines, $options + self::PERIOD));
    }

    /** @return list<array{0: string, 1: int, 2: string}> [poziom, linia, podstawa] każdej pary */
    private static function pairs(MatchResult $result): array
    {
        return array_map(static fn(array $pair): array => [$pair['level'], $pair['ledgerLineId'], $pair['basis']], $result->pairs);
    }

    public function test_2p4_references_only_on_the_entry(): void
    {
        $statements = self::parse(self::camt053(self::JANUARY + ['entries' => [
            ['amount' => '120.00', 'ref' => 'B-1', 'bookingDate' => '2026-01-15', 'details' => [['amount' => '120.00']]],
        ]]));

        $result = self::reconcile($statements, [], [B::line(41, 12000, '2026-01-15', ['ref' => 'B-1'])]);

        $this->assertSame([['entry', 41, 'strong_id']], self::pairs($result));
        $this->assertSame('acct_svcr_ref', $result->pairs[0]['strongIdType']);
        // Tylko tożsamość z referencji jest równa dla tej samej referencji przy innych atrybutach.
        $sameReferenceOtherAttributes = B::statement([['amount' => 99, 'date' => '2026-01-02', 'ref' => 'B-1', 'ntryRef' => 'X']]);
        $this->assertSame(B::identity($sameReferenceOtherAttributes, 0), $result->pairs[0]['bankIdentity']);
    }

    public function test_2p4_references_only_on_the_detail(): void
    {
        $statements = self::parse(self::camt053(self::JANUARY + ['entries' => [
            ['amount' => '120.00', 'bookingDate' => '2026-01-15', 'details' => [['amount' => '120.00', 'ref' => 'D-1', 'e2e' => 'E-1']]],
        ]]));

        $byEndToEnd = self::reconcile($statements, [], [B::line(41, 12000, '2026-01-15', ['e2e' => ['E-1']])]);
        $byDetailReference = self::reconcile($statements, [], [B::line(41, 12000, '2026-01-15', ['ref' => 'D-1'])]);

        $this->assertNull($statements[0]->entries[0]->acctSvcrRef);
        $this->assertSame('D-1', $statements[0]->entries[0]->details[0]->acctSvcrRef);
        $this->assertSame([['entry', 41, 'strong_id']], self::pairs($byEndToEnd));
        $this->assertSame('end_to_end_id', $byEndToEnd->pairs[0]['strongIdType']);
        // N-2: referencja banku nadana tylko szczegółowi zastępuje referencję wpisu jednoszczegółowego.
        $this->assertSame([['entry', 41, 'strong_id']], self::pairs($byDetailReference));
        $this->assertSame('acct_svcr_ref', $byDetailReference->pairs[0]['strongIdType']);
    }

    public function test_2p4_no_references_at_all_pairs_by_attributes(): void
    {
        $statements = self::parse(self::camt053(self::JANUARY + ['entries' => [
            ['amount' => '120.00', 'bookingDate' => '2026-01-15'],
            ['amount' => '80.00', 'cd' => 'DBIT', 'bookingDate' => '2026-01-16'],
        ]]));

        $result = self::reconcile($statements, [], [B::line(41, 12000, '2026-01-14'), B::line(42, -8000, '2026-01-16')]);

        $this->assertSame([['entry', 41, 'attributes'], ['entry', 42, 'attributes']], self::pairs($result));
        $this->assertSame(['skipped'], array_column(array_filter(StatementChecks::run($statements[0]), static fn(array $r): bool => $r['check'] === 'duplicate_reference'), 'status'));
    }

    public function test_2p4_overlapping_exports_with_the_same_reference_are_one_position(): void
    {
        // `NtryRef` bywa numerem kolejnym w eksporcie, więc w drugim eksporcie jest inny; scala
        // dopiero tożsamość z `AcctSvcrRef` (złożona z atrybutów dałaby dwie pozycje).
        $operation = ['amount' => '120.00', 'ref' => 'B-1', 'bookingDate' => '2026-01-30'];
        $statements = self::parse(
            self::camt053(['id' => 'S-1', 'seq' => '1'] + self::JANUARY + ['opening' => '1000.00', 'entries' => [$operation + ['ntryRef' => '14']]]),
            self::camt053(['id' => 'S-2', 'seq' => '2', 'from' => '2026-01-25', 'to' => '2026-01-31', 'opening' => '1000.00', 'entries' => [$operation + ['ntryRef' => '3']]])
        );

        $result = self::reconcile($statements, [], [B::line(41, 12000, '2026-01-30')], ['ledgerBalance' => 112000]);

        $this->assertSame([['entry', 41, 'attributes']], self::pairs($result));
        $this->assertSame([], $result->ambiguous);
        $this->assertSame([], $result->conflicts);
        $this->assertSame([], $result->missingInLedger);
        $this->assertSame(0, $result->bridge['differenceMinor']);
    }

    public function test_2p4_overlapping_exports_with_different_references_of_one_operation_stay_open(): void
    {
        // §25.2 N-1: bank nadał tej samej operacji inną referencję w drugim eksporcie. Wynik
        // zachowawczy: dwie pozycje, grupa niejednoznaczna, zero par, różnica mostka równa kwocie.
        $statements = self::parse(
            self::camt053(['id' => 'S-1', 'seq' => '1'] + self::JANUARY + ['opening' => '1000.00', 'entries' => [['amount' => '120.00', 'ref' => 'B-1', 'bookingDate' => '2026-01-30']]]),
            self::camt053(['id' => 'S-2', 'seq' => '2', 'from' => '2026-01-25', 'to' => '2026-01-31', 'opening' => '1000.00', 'entries' => [['amount' => '120.00', 'ref' => 'B-1-X', 'bookingDate' => '2026-01-30']]])
        );

        $result = self::reconcile($statements, [], [B::line(41, 12000, '2026-01-30')], ['ledgerBalance' => 112000]);

        $this->assertSame([], $result->pairs);
        $this->assertCount(1, $result->ambiguous);
        $this->assertCount(2, $result->ambiguous[0]['bankIdentities']);
        $this->assertSame([41], $result->ambiguous[0]['ledgerLineIds']);
        $this->assertSame(12000, $result->bridge['differenceMinor']);

        // Linia z referencją z pierwszego importu: para po referencji, druga pozycja z oznaczeniem
        // sprzeczności identyfikatorów; nadal żadnej błędnej pary, mostek pokazuje kwotę.
        $withReference = self::reconcile($statements, [], [B::line(41, 12000, '2026-01-30', ['ref' => 'B-1'])], ['ledgerBalance' => 112000]);
        $this->assertSame([['entry', 41, 'strong_id']], self::pairs($withReference));
        $this->assertSame([], $withReference->ambiguous);
        $this->assertSame([['strong_id_contradiction']], array_column($withReference->missingInLedger, 'flags'));
        $this->assertSame(12000, $withReference->bridge['differenceMinor']);
    }

    public function test_2p4_disjoint_exports_each_with_one_twin_merge_and_lose_one_operation(): void
    {
        // Ryzyko tożsamości złożonej (§26.2): dwa rozłączne eksporty tego samego dnia (np. wyciągi
        // w ciągu dnia), w każdym jeden z dwóch identycznych wpisów bez referencji. Oba dostają
        // numer kolejny 0 i scalają się w jedną pozycję; drugą operację ujawnia tylko mostek
        // i linia bez pozycji. Utrwalone, nie poprawione: rozstrzyga N-B (przepis tożsamości).
        $twin = ['amount' => '50.00', 'bookingDate' => '2026-01-27'];
        $statements = self::parse(
            self::camt053(['id' => 'S-1', 'seq' => '1', 'from' => '2026-01-01', 'to' => '2026-01-27', 'opening' => '1000.00', 'entries' => [$twin]]),
            self::camt053(['id' => 'S-2', 'seq' => '2', 'from' => '2026-01-27', 'to' => '2026-01-31', 'opening' => '1050.00', 'entries' => [$twin]])
        );
        $lines = [B::line(42, 5000, '2026-01-27'), B::line(43, 5000, '2026-01-27')];

        $result = self::reconcile($statements, [], $lines, ['ledgerBalance' => 110000]);

        $this->assertSame(B::identity($statements[0], 0), B::identity($statements[1], 0));
        $this->assertSame([], $result->pairs);
        $this->assertCount(1, $result->ambiguous);
        $this->assertCount(1, $result->ambiguous[0]['bankIdentities']);
        $this->assertSame([42, 43], $result->ambiguous[0]['ledgerLineIds']);
        $this->assertSame(-5000, $result->bridge['differenceMinor']);
    }

    public function test_2p4_overlapping_exports_without_references_merge_by_attributes_and_ordinal(): void
    {
        // Tożsamość złożona nie zawiera wyciągu: ten sam dzień w dwóch eksportach daje te same
        // atrybuty i numery kolejne bliźniaków, więc pozycje się scalają. Bliźniaki (ta sama kwota
        // i dzień, bez referencji) zostają grupą niejednoznaczną, jak w jednym eksporcie.
        $entries = [['amount' => '50.00', 'bookingDate' => '2026-01-27'], ['amount' => '50.00', 'bookingDate' => '2026-01-27'], ['amount' => '120.00', 'bookingDate' => '2026-01-30']];
        $statements = self::parse(
            self::camt053(['id' => 'S-1', 'seq' => '1'] + self::JANUARY + ['opening' => '1000.00', 'entries' => $entries]),
            self::camt053(['id' => 'S-2', 'seq' => '2', 'from' => '2026-01-25', 'to' => '2026-01-31', 'opening' => '1000.00', 'entries' => $entries])
        );
        $lines = [B::line(41, 12000, '2026-01-30'), B::line(42, 5000, '2026-01-27'), B::line(43, 5000, '2026-01-27')];

        $result = self::reconcile($statements, [], $lines, ['ledgerBalance' => 122000]);

        $this->assertSame([['entry', 41, 'attributes']], self::pairs($result));
        $this->assertCount(1, $result->ambiguous);
        $this->assertCount(2, $result->ambiguous[0]['bankIdentities']);
        $this->assertSame([42, 43], $result->ambiguous[0]['ledgerLineIds']);
        $this->assertSame([], $result->missingInLedger);
        $this->assertSame(0, $result->bridge['differenceMinor']);
    }

    public function test_2p4_missing_transaction_summary_is_skipped_not_blocking(): void
    {
        $statements = self::parse(self::camt053(self::JANUARY + ['summary' => false, 'entries' => [['amount' => '120.00', 'bookingDate' => '2026-01-15']]]));
        $records = StatementChecks::run($statements[0]);

        foreach (['entry_count', 'credit_count', 'credit_sum', 'debit_count', 'debit_sum', 'net_entry'] as $check) {
            $this->assertSame(['skipped'], array_column(array_filter($records, static fn(array $r): bool => $r['check'] === $check), 'status'), $check);
        }
        $this->assertFalse(StatementChecks::isBlocking($records));
        $this->assertSame([['entry', 41, 'attributes']], self::pairs(self::reconcile($statements, [], [B::line(41, 12000, '2026-01-15')])));
    }

    /** @return array<string, array{0: array<string, mixed>, 1: array<string, mixed>}> */
    public static function linkedNotifications(): array
    {
        return [
            'po AcctSvcrRef' => [self::COLLECTIVE, ['ref' => 'B-8', 'ntryRef' => 'N-INNY']],
            'po NtryRef (wyciąg bez AcctSvcrRef)' => [['ref' => null] + self::COLLECTIVE, ['ref' => 'B-8', 'ntryRef' => 'N-8']],
        ];
    }

    /**
     * @param array<string, mixed> $entry
     * @param array<string, mixed> $notified
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('linkedNotifications')]
    public function test_2p4_collective_booking_takes_its_details_from_the_notification(array $entry, array $notified): void
    {
        $statements = self::parse(self::camt053(self::JANUARY + ['entries' => [$entry]]));
        $notifications = self::parse(self::camt054(['id' => 'NTF-1', 'entries' => [$notified + self::COLLECTIVE + ['details' => self::NOTIFIED_DETAILS]]]));
        [$first, $second] = self::NOTIFIED_DETAILS;
        $lines = [
            B::line(41, CamtFixtureBuilder::cents($first['amount']), '2026-01-20', ['e2e' => [$first['e2e']]]),
            B::line(42, CamtFixtureBuilder::cents($second['amount']), '2026-01-20', ['e2e' => [$second['e2e']]]),
        ];

        $result = self::reconcile($statements, $notifications, $lines);

        $this->assertCount(1, CamtDetailLinker::link($statements, $notifications)->linked);
        $this->assertSame([['detail', 41, 'strong_id'], ['detail', 42, 'strong_id']], self::pairs($result));
        $this->assertSame(['end_to_end_id', 'end_to_end_id'], array_column($result->pairs, 'strongIdType'));
        $this->assertSame(['batch_complete'], array_column($result->batches, 'state'));
    }

    public function test_2p4_collective_booking_without_a_notification_hit_stays_whole(): void
    {
        $statements = self::parse(self::camt053(self::JANUARY + ['entries' => [self::COLLECTIVE]]));
        $notifications = self::parse(self::camt054(['id' => 'NTF-1', 'entries' => [['ref' => 'B-9', 'ntryRef' => 'N-9'] + self::COLLECTIVE + ['details' => self::NOTIFIED_DETAILS]]]));

        [$first, $second] = self::NOTIFIED_DETAILS;
        $link = CamtDetailLinker::link($statements, $notifications);
        $result = self::reconcile($statements, $notifications, [
            B::line(41, CamtFixtureBuilder::cents($first['amount']), '2026-01-20'),
            B::line(42, CamtFixtureBuilder::cents($second['amount']), '2026-01-20'),
        ]);

        $this->assertSame([['notificationId' => 'NTF-1', 'notificationEntryIndex' => 0, 'reason' => 'no_match']], $link->unlinked);
        $this->assertSame([], $result->pairs);
        $this->assertSame([CamtFixtureBuilder::cents(self::COLLECTIVE['amount'])], array_column($result->missingInLedger, 'amountMinor'));
        $this->assertSame([41, 42], array_column($result->missingInStatement, 'ledgerLineId'));
    }

    public function test_2p4_booking_date_given_as_date_time_uses_its_date_part(): void
    {
        $statements = self::parse(self::camt053(self::JANUARY + ['entries' => [
            // Przeliczenie na UTC dałoby 16 stycznia: data jest brana tak, jak w pliku.
            ['amount' => '120.00', 'bookingDateTime' => '2026-01-15T23:30:00-11:00'],
        ]]));

        $this->assertSame('2026-01-15', $statements[0]->entries[0]->bookingDate);
        $this->assertSame([['entry', 41, 'attributes']], self::pairs(self::reconcile($statements, [], [B::line(41, 12000, '2026-01-15')])));
    }

    public function test_2p4_entry_status_in_all_three_forms_gives_the_same_model(): void
    {
        $entry = ['amount' => '120.00', 'ref' => 'B-1', 'bookingDate' => '2026-01-15'];
        $text = self::camt053InVersion('04', self::JANUARY + ['entries' => [$entry]]);
        $code = self::camt053(self::JANUARY + ['entries' => [$entry]]);
        $proprietary = str_replace('<Sts><Cd>BOOK</Cd></Sts>', '<Sts><Prtry>BOOK</Prtry></Sts>', $code);
        $this->assertNotSame($code, $proprietary);

        $models = [];
        foreach ([$text, $code, $proprietary] as $xml) {
            $statement = self::parse($xml)[0];
            $this->assertSame('BOOK', $statement->entries[0]->status);
            $this->assertSame([['entry', 41, 'strong_id']], self::pairs(self::reconcile([$statement], [], [B::line(41, 12000, '2026-01-15', ['ref' => 'B-1'])])));
            $models[] = $statement->toArray();
        }
        $this->assertSame($models[0], $models[1]);
        $this->assertSame($models[1], $models[2]);
    }

    public function test_2p4_period_made_of_daily_statements(): void
    {
        $days = [];
        $opening = 100000;
        foreach ([1, 2, 3] as $day) {
            $date = sprintf('2026-01-%02d', $day);
            $amount = $day * 1000;
            $days[] = ['id' => 'S-' . $day, 'seq' => (string) $day, 'from' => $date, 'to' => $date,
                'opening' => CamtFixtureBuilder::decimal($opening),
                'entries' => [['amount' => CamtFixtureBuilder::decimal($amount), 'ref' => 'B-' . $day, 'bookingDate' => $date]]];
            $opening += $amount;
        }
        $statements = self::parse(self::camt053(...$days));
        $lines = [B::line(41, 1000, '2026-01-01'), B::line(42, 2000, '2026-01-02'), B::line(43, 3000, '2026-01-03')];

        $result = self::reconcile($statements, [], $lines, ['periodTo' => '2026-01-03', 'ledgerBalance' => $opening]);

        $this->assertCount(3, $statements);
        $this->assertSame(['ok'], array_column(StatementChecks::continuity($statements), 'status'));
        $this->assertSame([['entry', 41, 'attributes'], ['entry', 42, 'attributes'], ['entry', 43, 'attributes']], self::pairs($result));
        $this->assertSame(0, $result->bridge['differenceMinor']);
    }

    public function test_2p4_multi_currency_statement_only_the_account_currency_reaches_the_engine(): void
    {
        $statements = self::parse(self::camt053(
            ['id' => 'S-CHF', 'seq' => '1'] + self::JANUARY + ['entries' => [['amount' => '120.00', 'bookingDate' => '2026-01-15']]],
            ['id' => 'S-EUR', 'seq' => '1', 'currency' => 'EUR'] + self::JANUARY + ['entries' => [['amount' => '120.00', 'bookingDate' => '2026-01-15']]]
        ));

        $checks = array_map(static fn(CanonicalStatement $s): array => AccountMatch::check($s, B::CURRENCY, CamtFixtureBuilder::IBAN, null), $statements);
        $result = self::reconcile($statements, [], [B::line(41, 12000, '2026-01-15')]);

        $this->assertSame(['ok', 'mismatch'], array_column($checks, 'status'));
        $this->assertSame(['', AccountMatch::DETAIL_CURRENCY_MISMATCH], array_column($checks, 'detail'));
        $this->assertSame([['entry', 41, 'attributes']], self::pairs($result));
        $this->assertSame([], $result->missingInLedger);
        $this->assertSame([], $result->excluded);
        // Druga zapora: gdyby klej pominął AccountMatch, silnik wyklucza wpisy obcej waluty (R1).
        $unguarded = ReconcileEngine::match(B::input($statements, [B::line(41, 12000, '2026-01-15')], self::PERIOD));
        $this->assertSame([['entry', 41, 'attributes']], self::pairs($unguarded));
        $this->assertSame(['currency_mismatch'], array_column($unguarded->excluded, 'reason'));
        $this->assertSame([], $unguarded->missingInLedger);
    }
}
