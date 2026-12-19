<?php

namespace BankImport\Tests\Unit;

use BankImport\EntryPlan;
use BankImport\Tests\Support\LiveCamt;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../core/class/EntryPlan.php';

/**
 * Niezmienność planu importu przy wydzieleniu odczytu tekstu wpisu do `EntryText` (W-7,
 * docs/specs/tryb-uzgadniaj.md §31): `EntryPlan::planXmlEntry()` (wejście `writePlan()`) daje dla
 * każdego wpisu każdej fikstury XML importu dokładnie to samo co przed zmianą. Plik wzorcowy
 * wygenerowano z kodu `9f80c3f` (przed wydzieleniem) metodą plans(); to test charakteryzujący,
 * więc przechodzi także przed zmianą.
 */
final class EntryTextImportInvarianceTest extends TestCase
{
    private const FIXTURES = __DIR__ . '/../fixtures/';
    private const GOLDEN = self::FIXTURES . 'entry-text/golden-plan-before-2e.json';

    /** Fikstury camt.053 czytane jak w imporcie na żywo (pierwszy `Stmt`). */
    private const SOURCES = [
        'entry-text/camt053_texts.xml',
        'note-iban/camt053_note.xml',
        'remittance/camt053_refs.xml',
        'reconcile/camt053_v04_january.xml',
        'reconcile/camt053_v08_january.xml',
        'reconcile/camt053_v08_multicurrency.xml',
        'revolut_fees_2025.xml',
        'revolut_jan_may_2026.xml',
    ];

    /** Stałe daty i etykieta opłaty, jak przy generowaniu wzorca. */
    private const DATEO = 1775001600;
    private const DATEV = 1775088000;
    private const FEE_LABEL = 'Fee';

    /** @return list<array{source: string, split: bool, plan: array<string, mixed>}> */
    public static function plans(): array
    {
        $plans = [];
        foreach (self::SOURCES as $source) {
            foreach (LiveCamt::entries(self::FIXTURES . $source) as $ntry) {
                foreach ([true, false] as $split) {
                    $plans[] = ['source' => $source, 'split' => $split, 'plan' => EntryPlan::planXmlEntry($ntry, self::DATEO, self::DATEV, $split, self::FEE_LABEL)];
                }
            }
        }
        return json_decode(json_encode($plans, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), true, 512, JSON_THROW_ON_ERROR);
    }

    public function test_2e7_import_plan_is_unchanged_for_every_entry_of_every_fixture(): void
    {
        $golden = json_decode((string) file_get_contents(self::GOLDEN), true, 512, JSON_THROW_ON_ERROR);
        $this->assertGreaterThan(50, count($golden), 'the golden file covers the fixtures');
        $this->assertSame($golden, self::plans());
    }
}
