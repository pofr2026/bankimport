<?php

namespace BankImport\Tests\Unit\Reconcile;

use BankImport\Reconcile\CamtDetailLinker;
use BankImport\Reconcile\CamtParser;
use BankImport\Tests\Support\CamtFixtureBuilder;
use BankImport\Tests\Support\MatchInputBuilder as B;
use PHPUnit\Framework\TestCase;

/**
 * Rachunek opisany w pliku bez IBAN, przez `Acct/Id/Othr/Id` (docs/specs/tryb-uzgadniaj.md
 * §25.2 N-9, kryterium 2P-2). ISO 20022 dopuszcza oba warianty, więc narzędzie uniwersalne
 * musi umieć odróżnić dwa takie rachunki i nie może wypuścić numeru poza pamięć (jak IBAN, D2).
 */
class AccountWithoutIbanTest extends TestCase
{
    /** Księgowanie zbiorcze bez szczegółów i awizo z jego szczegółami (jak w CamtDetailLinkerTest). */
    private const COLLECTIVE = ['ref' => 'B-8', 'ntryRef' => 'N-8', 'amount' => 60000, 'date' => '2026-01-20', 'batch' => 2];

    private static function otherAccountXml(string $otherId): string
    {
        return (new CamtFixtureBuilder('camt.053', '08'))->statement([
            'otherId' => $otherId, 'from' => '2026-01-01', 'to' => '2026-01-31',
            'entries' => [['amount' => '120.00', 'ref' => 'B-1']],
        ])->toXml();
    }

    public function test_2p2_statement_with_othr_id_parses_and_keeps_the_identifier_in_memory(): void
    {
        $result = CamtParser::parse(self::otherAccountXml(CamtFixtureBuilder::OTHER_ID));

        $this->assertSame([], $result->errors);
        $statement = $result->document->statements[0];
        $this->assertNull($statement->accountIban);
        $this->assertSame(CamtFixtureBuilder::OTHER_ID, $statement->accountOtherId);
    }

    public function test_2p2_statement_with_iban_has_no_other_identifier(): void
    {
        $xml = (new CamtFixtureBuilder('camt.053', '04'))->statement(['entries' => []])->toXml();

        $statement = CamtParser::parse($xml)->document->statements[0];

        $this->assertSame(CamtFixtureBuilder::IBAN, $statement->accountIban);
        $this->assertNull($statement->accountOtherId);
    }

    public function test_2p2_other_identifier_never_leaves_memory(): void
    {
        $result = CamtParser::parse(self::otherAccountXml(CamtFixtureBuilder::OTHER_ID));
        $statement = $result->document->statements[0];

        foreach ([json_encode($result->toArray()), json_encode($statement->toArray()), json_encode($statement)] as $exported) {
            $this->assertStringNotContainsString(CamtFixtureBuilder::OTHER_ID, (string) $exported);
        }
        $this->assertArrayNotHasKey('accountOtherId', $statement->toArray());
    }

    public function test_2p2_debug_dump_of_a_statement_shows_no_account_identifier(): void
    {
        // B1-10: zrzut obiektu do logu (print_r, var_dump, var_export) pokazywałby pola prywatne.
        $other = CamtParser::parse(self::otherAccountXml(CamtFixtureBuilder::OTHER_ID))->document->statements[0];
        $iban = B::statement([['amount' => 100]]);

        foreach ([$other, $iban] as $statement) {
            ob_start();
            var_dump($statement);
            $dumps = [print_r($statement, true), (string) ob_get_clean()];
            foreach ($dumps as $dump) {
                $this->assertStringNotContainsString(CamtFixtureBuilder::OTHER_ID, $dump);
                $this->assertStringNotContainsString(CamtFixtureBuilder::IBAN, $dump);
                $this->assertStringContainsString('accountCurrency', $dump);
            }
        }
    }

    public function test_2p2_mixed_accounts_tells_two_accounts_without_iban_apart(): void
    {
        $own = B::statement([['amount' => 100]], ['id' => 'S-1', 'iban' => null, 'otherId' => CamtFixtureBuilder::OTHER_ID]);
        $sameAgain = B::statement([['amount' => 100]], ['id' => 'S-2', 'iban' => null, 'otherId' => CamtFixtureBuilder::OTHER_ID]);
        $foreign = B::statement([['amount' => 100]], ['id' => 'S-3', 'iban' => null, 'otherId' => CamtFixtureBuilder::SECOND_OTHER_ID]);
        $withIban = B::statement([['amount' => 100]], ['id' => 'S-4']);

        $this->assertCount(2, B::input([$own, $sameAgain], [])->statements);
        foreach (['inny numer Othr' => $foreign, 'IBAN zamiast Othr' => $withIban] as $case => $other) {
            try {
                B::input([$own, $other], []);
                $this->fail('oczekiwano odrzucenia wyciągów dwóch rachunków: ' . $case);
            } catch (\InvalidArgumentException $e) {
                $this->assertSame('mixed_accounts', $e->getMessage(), $case);
            }
        }
    }

    public function test_2p2_notification_of_another_account_without_iban_is_not_linked(): void
    {
        $statement = B::statement([['amount' => 100], self::COLLECTIVE], ['iban' => null, 'otherId' => CamtFixtureBuilder::OTHER_ID]);
        $details = ['details' => [['amount' => 35000, 'ref' => 'D-1'], ['amount' => 25000, 'ref' => 'D-2']]];
        $own = B::statement([self::COLLECTIVE + $details], ['id' => 'NTF-1', 'opening' => null, 'iban' => null, 'otherId' => CamtFixtureBuilder::OTHER_ID]);
        $foreign = B::statement([self::COLLECTIVE + $details], ['id' => 'NTF-2', 'opening' => null, 'iban' => null, 'otherId' => CamtFixtureBuilder::SECOND_OTHER_ID]);

        $this->assertCount(1, CamtDetailLinker::link([$statement], [$own])->linked);

        $result = CamtDetailLinker::link([$statement], [$foreign]);
        $this->assertSame([], $result->linked);
        $this->assertSame([['notificationId' => 'NTF-2', 'notificationEntryIndex' => 0, 'reason' => 'no_match']], $result->unlinked);
    }
}
