<?php

namespace BankImport\Tests\Integration;

use BankImport\Reconcile\AccountModePolicy;
use BankImport\Tests\Support\CamtFixtureBuilder;
use BankImport\Tests\Support\CsvStatementBuilder;
use BankImport\Tests\Support\Integration\AccountModeFixture;
use BankImport\Tests\Support\Integration\HarnessFixtures;
use BankImport\Tests\Support\Integration\HttpSession;
use BankImport\Tests\Support\Integration\ImportedLines;
use BankImport\Tests\Support\Integration\ImportRunner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Reference and statement number of a new bank line (docs/specs/obrona-stron.md §6): Dolibarr prints
 * both as they are stored, so they are stored without markup. The import key keeps the file's value.
 */
final class BankLineTextsTest extends TestCase
{
    private const MARKUP = '<b id=bi1>';
    private const QUOTE = 'A1" data-bi="1';

    public static function ordinaryReferences(): array
    {
        $values = ['REF/2026-01.5+7:A B', "O'NEIL (1), 2?", 'MUSTER & SOHN  12345', '#12_3*4', 'ÄÖÜ 12', '000123', 'a\\1&../7'];
        return array_combine($values, array_map(static fn(string $value): array => [$value], $values));
    }

    #[DataProvider('ordinaryReferences')]
    public function test_an_ordinary_reference_is_stored_as_the_file_gives_it(string $reference): void
    {
        [$result, $lines] = self::importCamt($reference, $reference);

        $this->assertSame([[$reference, $reference]], self::references($lines));
        $this->assertVerified($result);

        $this->assertSame($reference, self::importCsv($reference)[0]['num_chq']);
    }

    public static function markedReferences(): array
    {
        return [
            'element'          => [self::MARKUP . 'R1', 'b id=bi1R1'],
            'unclosed comment' => ['R1<!--', 'R1!--'],
            'end of a value'   => [self::QUOTE, 'A1 data-bi=1'],
        ];
    }

    #[DataProvider('markedReferences')]
    public function test_a_reference_with_markup_is_stored_without_it(string $reference, string $stored): void
    {
        [$result, $lines, $accountId] = self::importCamt($reference, $reference);

        $this->assertSame([], $result['errors']);
        $this->assertSame([[$stored, $stored]], self::references($lines));
        $this->assertVerified($result);
        $this->assertSame($stored, self::importCsv($reference)[0]['num_chq']);

        $this->assertSame(substr(sha1(trim($reference)), 0, 14), $lines[0]['import_key'], 'key of the value in the file');
        $again = self::processCamt($accountId, $reference, $reference);
        $this->assertSame([0, 1], [$again['success'], $again['skipped']]);
        $this->assertVerified($again);
    }

    /**
     * Two references that differ only in markup are one stored reference; the check adds them up, like a
     * reference the file repeats. The number of entries and the sums per direction then prove nothing.
     */
    public function test_verification_joins_references_that_are_stored_alike(): void
    {
        $result = self::process(self::importAccount(), 'S1', ['R1', 'R1"', '<>']);

        $this->assertSame(3, $result['success']);
        $status = array_column($result['verification'], 'status', 'check');
        $this->assertSame(['count' => 'skipped', 'credit_sum' => 'skipped', 'debit_sum' => 'skipped', 'net_entry' => 'ok', 'unaddressable_sum' => 'ok'], $status);
    }

    /** Lines written before this rule stay as they are and are still found by the check. */
    public function test_lines_stored_before_with_the_value_of_the_file_are_still_verified(): void
    {
        global $db;
        [, $lines, $accountId] = self::importCamt(self::QUOTE, self::QUOTE);
        $value = "'" . $db->escape(self::QUOTE) . "'";
        $this->assertNotFalse($db->query('UPDATE ' . MAIN_DB_PREFIX . 'bank SET num_chq = ' . $value . ', num_releve = ' . $value
            . ' WHERE rowid = ' . $lines[0]['id']));

        $again = self::processCamt($accountId, self::QUOTE, self::QUOTE);

        $this->assertSame(1, $again['skipped']);
        $this->assertVerified($again);
        $this->assertSame([[self::QUOTE, self::QUOTE]], self::references(ImportedLines::ofAccount($db, $accountId)));
    }

    /** The operator settles a conflict with a line that carries the number as Dolibarr shows it. */
    public function test_a_line_entered_by_hand_with_the_stored_reference_settles_a_conflict(): void
    {
        global $db;
        [, $lines, $accountId] = self::importCamt(self::QUOTE, 'S1');
        $this->assertNotFalse($db->query('UPDATE ' . MAIN_DB_PREFIX . 'bank SET amount = -3, dateo = \'2026-01-02\' WHERE rowid = ' . $lines[0]['id']));
        $this->assertCount(1, self::processCamt($accountId, self::QUOTE, 'S1')['errors']);
        self::addLineByHand($accountId, $lines[0]['num_chq']);

        $again = self::processCamt($accountId, self::QUOTE, 'S1');

        $this->assertSame([[], 1], [$again['errors'], $again['skipped']]);
    }

    /** A reference of markup only is stored empty; lines without a number are not its transactions. */
    public function test_a_reference_of_markup_only_is_recognized_by_its_key(): void
    {
        global $db;
        [, $lines, $accountId] = self::importCamt('<>', 'S1');
        $this->assertSame('', $lines[0]['num_chq']);
        $this->assertNotFalse($db->query('UPDATE ' . MAIN_DB_PREFIX . 'bank SET amount = -3, dateo = \'2026-01-02\' WHERE rowid = ' . $lines[0]['id']));
        self::addLineByHand($accountId, '');

        $this->assertCount(1, self::processCamt($accountId, '<>', 'S1')['errors']);
    }

    /** A line another entry was imported as belongs to that entry, also when both numbers are stored alike. */
    public function test_the_line_of_another_reference_stored_alike_is_not_taken(): void
    {
        global $db;
        $accountId = self::importAccount();
        self::processCamt($accountId, 'R1', 'S1');
        self::processCamt($accountId, 'R1"', 'S2', '20.00');

        $result = self::processCamt($accountId, 'R1', 'S3', '20.00');

        $this->assertSame([0, 0], [$result['success'], $result['skipped']], 'named, not "already imported"');
        $this->assertCount(2, ImportedLines::ofAccount($db, $accountId));
    }

    /** The limit of the column applies to what is stored. */
    public function test_the_length_is_that_of_the_stored_reference(): void
    {
        $this->assertSame(str_repeat('R', 50), self::importCsv(str_repeat('R', 50) . '<>')[0]['num_chq']);
    }

    public static function names(): array
    {
        return [
            'ordinary' => ['"Muster" & Söhne GmbH  (Fikcja), O\'Neil', '"Muster" & Söhne GmbH  (Fikcja), O\'Neil'],
            'markup'   => ['Fikcja ' . self::MARKUP . 'AG', 'Fikcja b id=bi1AG'],
        ];
    }

    #[DataProvider('names')]
    public function test_the_name_of_the_other_party_is_stored_without_angle_brackets(string $name, string $stored): void
    {
        global $db, $user;
        $accountId = self::importAccount();
        $xml = (new CamtFixtureBuilder())->statement(['id' => 'S1', 'opening' => '0.00', 'entries' => [
            ['amount' => '10.00', 'cd' => 'CRDT', 'bookingDate' => '2026-01-05', 'details' => [['debtor' => $name]]],
        ]])->toXml();
        $this->assertSame([$stored], array_column(ImportRunner::previewContent($db, $accountId, $xml)['rows'], 'owner'));
        $this->assertSame(1, ImportRunner::processContent($db, $accountId, $xml)['success']);
        [$line] = ImportedLines::ofAccount($db, $accountId);
        $this->assertSame($stored, $line['owner']);
        $this->assertSame(1, ImportRunner::processContent($db, $accountId, $xml)['skipped'], 'key of the value in the file');
        $this->assertSame($stored, self::importCsv('R1', $name)[0]['owner']);

        $page = HarnessFixtures::memberSession($db, $user, [HarnessFixtures::CORE_RIGHT_READ_BANK])->get('/compta/bank/line.php?rowid=' . $line['id']);
        $this->assertFalse(str_contains($page, self::MARKUP));
        $this->assertTrue(str_contains($page, $stored));
    }

    public static function titles(): array
    {
        return [
            'ordinary'            => ['Rechnung "A-1" (Teil 2) & Porto  5', 'Rechnung "A-1" (Teil 2) & Porto  5'],
            'markup'              => ['(' . self::MARKUP . 'Zahlung)', '(b id=bi1Zahlung)'],
            'quotes in brackets'  => ['(' . self::QUOTE . ')', '(A1 data-bi=1)'],
        ];
    }

    /** Dolibarr reads a title in brackets as the name of a text and prints it as it is. */
    #[DataProvider('titles')]
    public function test_the_title_is_stored_without_what_ends_its_place(string $title, string $stored): void
    {
        global $db, $user;
        $accountId = self::importAccount();
        $csv = CsvStatementBuilder::csv(['purpose' => self::csvText($title), 'bic' => self::MARKUP]);
        $this->assertSame([$stored], array_column(ImportRunner::previewContent($db, $accountId, $csv)['rows'], 'label'));
        $this->assertSame(1, ImportRunner::processContent($db, $accountId, $csv)['success']);
        [$line] = ImportedLines::ofAccount($db, $accountId);
        $this->assertSame($stored, $line['label']);
        $this->assertSame('b id=bi1', $db->fetch_object($db->query('SELECT banque FROM ' . MAIN_DB_PREFIX . 'bank WHERE rowid = ' . $line['id']))->banque);
        $this->assertSame(1, ImportRunner::processContent($db, $accountId, $csv)['skipped'], 'key of the value in the file');

        foreach ([HttpSession::loginAsHarnessAdmin(), HarnessFixtures::memberSession($db, $user, [HarnessFixtures::CORE_RIGHT_READ_BANK])] as $http) {
            $page = $http->get('/compta/bank/line.php?rowid=' . $line['id']);
            $this->assertFalse(str_contains($page, self::MARKUP));
            $this->assertFalse(str_contains($page, 'data-bi="1'));
        }
    }

    public function test_dolibarrs_own_pages_show_the_references_as_text(): void
    {
        global $db, $user;
        [, $lines, $accountId] = self::importCamt(self::MARKUP . self::QUOTE . 'R', self::MARKUP . self::QUOTE . 'S');
        [$reference, $statement] = self::references($lines)[0];
        $pages = [
            'line'       => ['/compta/bank/line.php?rowid=' . $lines[0]['id'], [$reference, $statement]],
            'statement'  => ['/compta/bank/releve.php?account=' . $accountId . '&num=' . urlencode($statement), [$reference]],
            'statements' => ['/compta/bank/releve.php?account=' . $accountId, [$statement]],
            'list'       => ['/compta/bank/bankentries_list.php?id=' . $accountId, [$reference]],
        ];
        $sessions = [
            'administrator' => HttpSession::loginAsHarnessAdmin(),
            'read only'     => HarnessFixtures::memberSession($db, $user, [HarnessFixtures::CORE_RIGHT_READ_BANK]),
        ];

        foreach ($sessions as $who => $http) {
            foreach ($pages as $name => [$url, $shown]) {
                $html = $http->get($url);
                foreach ($shown as $value) {
                    $this->assertTrue(str_contains($html, $value), "$who, $name shows $value");
                }
                $this->assertFalse(str_contains($html, self::MARKUP), "$who, $name: element");
                $this->assertFalse(str_contains($html, 'data-bi="1'), "$who, $name: attribute");
            }
        }
    }

    private function assertVerified(array $result): void
    {
        $this->assertContains('unaddressable_sum', array_column($result['verification'], 'check'), 'the lines were found');
        $this->assertSame([], array_diff(array_column($result['verification'], 'status'), ['ok', 'skipped']), json_encode($result['verification']));
    }

    /** @return array{0: array, 1: list<array>, 2: int} import result, lines, account */
    private static function importCamt(string $reference, string $statementId): array
    {
        global $db;
        $accountId = self::importAccount();
        $result = self::processCamt($accountId, $reference, $statementId);
        return [$result, ImportedLines::ofAccount($db, $accountId), $accountId];
    }

    private static function processCamt(int $accountId, string $reference, string $statementId, string $amount = '10.00'): array
    {
        return self::process($accountId, $statementId, [$reference], $amount);
    }

    /**
     * @param list<string> $references one entry each
     */
    private static function process(int $accountId, string $statementId, array $references, string $amount = '10.00'): array
    {
        global $db;
        $entries = array_map(static fn(string $reference): array => [
            'amount' => $amount, 'cd' => 'CRDT', 'bookingDate' => '2026-01-05', 'ref' => self::xml($reference),
        ], $references);
        $xml = (new CamtFixtureBuilder())->statement([
            'id' => self::xml($statementId), 'opening' => '100.00', 'from' => '2026-01-01', 'to' => '2026-01-31', 'entries' => $entries,
        ])->toXml();
        return ImportRunner::processContent($db, $accountId, $xml);
    }

    /** @return list<array> lines */
    private static function importCsv(string $reference, string $name = 'Fikcja'): array
    {
        global $db;
        $accountId = self::importAccount();
        ImportRunner::processContent($db, $accountId, CsvStatementBuilder::csv(['mandate' => self::csvText($reference), 'name' => self::csvText($name)]));
        return ImportedLines::ofAccount($db, $accountId);
    }

    private static function importAccount(): int
    {
        global $db, $user;
        $accountId = HarnessFixtures::createBankAccount($db, $user);
        AccountModeFixture::set($db, $accountId, AccountModePolicy::MODE_IMPORT);
        return $accountId;
    }

    /** @return list<array{0: string, 1: string}> reference and statement number of each line */
    private static function references(array $lines): array
    {
        return array_map(static fn(array $line): array => [$line['num_chq'], $line['num_releve']], $lines);
    }

    private static function addLineByHand(int $accountId, string $number): void
    {
        global $db, $user;
        $account = new \Account($db);
        $account->fetch($accountId);
        self::assertGreaterThan(0, $account->addline(strtotime('2026-01-05'), 'VIR', 'von Hand', 10.0, $number, 0, $user));
    }

    private static function csvText(string $text): string
    {
        return '"' . str_replace('"', '""', $text) . '"';
    }

    private static function xml(string $text): string
    {
        return htmlspecialchars($text, ENT_XML1);
    }
}
