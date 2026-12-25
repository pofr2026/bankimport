<?php

namespace BankImport\Tests\Unit;

use BankImport\EntryPlan;
use BankImport\Tests\Support\CamtFixtureBuilder;
use PHPUnit\Framework\TestCase;

/**
 * Texts longer than the column are cut between characters; every text that could be stored before stays
 * the same, and so does its import key (docs/specs/poprawki-importu.md §6).
 */
final class EntryPlanLongTextTest extends TestCase
{
    private const LIMIT = 255;
    private const DAY = 1768435200; // 2026-01-15
    private const CSV = ['payment_purpose' => 0, 'mandate_reference' => 1, 'counterparty_bic' => 2, 'counterparty_iban' => 3,
        'counterparty_name' => 4, 'collector_reference' => 5, 'creditor_id' => 6];

    public function test_a_long_text_is_never_cut_inside_a_character(): void
    {
        foreach (['ü', '€', '😀'] as $character) {
            foreach (range(self::LIMIT - 5, self::LIMIT + 1) as $before) {
                $label = self::csvLabel(str_repeat('a', $before) . $character . 'Ende', false);
                $this->assertSame(1, preg_match('//u', $label));
                $this->assertLessThanOrEqual(self::LIMIT, strlen($label));
                $this->assertGreaterThan(self::LIMIT - strlen($character), strlen($label), 'not more than needed');
            }
        }
    }

    /**
     * The proof for the import key: wherever the old cut gave a text a database accepts (valid UTF-8), and
     * wherever nothing was cut, the text and the key are the old ones. Camt (name, text, fee) and CSV.
     */
    public function test_every_text_that_could_be_stored_stays_as_it_was(): void
    {
        $compared = 0;
        foreach (['a', 'ü', '€', '😀', "\xFC"] as $character) {
            foreach (range(self::LIMIT - 6, self::LIMIT + 6) as $bytes) {
                foreach (['', 'b', 'bc', 'bcd'] as $shift) {
                    $text = $shift . str_repeat($character, intdiv($bytes, strlen($character)) + 1);
                    $text = $character === "\xFC" ? substr($text, 0, $bytes) : $text;
                    $valid = preg_match('//u', $text) === 1;
                    $plans = $valid ? ['csvPlan', 'camtPlan'] : ['csvPlan']; // XML holds valid text only
                    foreach ($plans as $plan) {
                        $old = self::$plan($text, true);
                        $stored = implode("\n", [...array_column($old['lines'], 'label'), $old['owner_other']]);
                        if ($valid && preg_match('//u', $stored) !== 1) {
                            continue; // cut inside a character: the database refused the entry
                        }
                        $this->assertSame($old, self::$plan($text, false));
                        $compared++;
                    }
                }
            }
        }
        $this->assertGreaterThan(250, $compared);
    }

    private static function csvLabel(string $text, bool $cutAnywhere): string
    {
        return self::csvPlan($text, $cutAnywhere)['label'];
    }

    private static function csvPlan(string $text, bool $cutAnywhere): array
    {
        return EntryPlan::planCsvRow([$text, '', '', '', 'Fikcja', '', ''], self::CSV, -1.0, self::DAY, self::DAY, $cutAnywhere);
    }

    private static function camtPlan(string $text, bool $cutAnywhere): array
    {
        $xml = (new CamtFixtureBuilder())->statement(['entries' => [['amount' => '10.00', 'cd' => 'DBIT', 'ref' => 'R',
            'charges' => '<TtlChrgsAndTaxAmt Ccy="CHF">1.00</TtlChrgsAndTaxAmt>',
            'details' => [['amount' => null, 'creditor' => $text, 'rmtInf' => '<Ustrd>' . $text . '</Ustrd>']]]]])->toXml();
        $ntry = simplexml_load_string(preg_replace('/\sxmlns="[^"]+"/', '', $xml, 1))->BkToCstmrStmt->Stmt->Ntry;
        return EntryPlan::planXmlEntry($ntry, self::DAY, self::DAY, true, 'Gebühr', $cutAnywhere);
    }
}
