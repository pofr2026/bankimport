<?php

namespace BankImport\Tests\Unit;

use BankImport\EntryPlan;
use BankImport\RemittanceRef;
use BankImport\Tests\Support\LiveCamt;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../core/class/EntryPlan.php';

/**
 * Niezmienność ścieżki importu przy §12.5 (docs/specs/tryb-uzgadniaj.md §16a): plan importu
 * (`EntryPlan::planXmlEntry()`, wejście `writePlan()`) i `RemittanceRef::parse()` dają dla każdego
 * wpisu fikstury dokładnie to samo co przed wydzieleniem `parseTxDtls()`. Plik wzorcowy
 * wygenerowano z kodu sprzed zmiany i zatwierdzono razem z testem; to test charakteryzujący,
 * więc przechodzi także przed zmianą.
 *
 * Wyjątek: `note`. Od D0a (§21) notatka celowo nie zawiera IBAN kontrahenta, więc wzorzec sprzed
 * §12.5 nie jest już dla niej prawdziwy; notatkę tych samych wpisów sprawdza
 * `EntryPlanNoteWithoutIbanTest` (ta sama fikstura, osobny wzorzec sprzed §21).
 */
class RemittanceRefImportInvarianceTest extends TestCase
{
    private const FIXTURE = __DIR__ . '/../fixtures/remittance/camt053_refs.xml';
    private const GOLDEN = __DIR__ . '/../fixtures/remittance/golden-plan-before-12-5.json';

    /** Stała data operacji i waluty (2026-03-02 00:00 UTC) i etykieta opłaty, jak przy generowaniu wzorca. */
    private const DATE = 1772409600;
    private const FEE_LABEL = 'Fee';

    public function test_uzg19_import_plan_and_parse_are_unchanged_for_every_entry(): void
    {
        $actual = [];
        foreach (LiveCamt::entries(self::FIXTURE) as $ntry) {
            $plan = EntryPlan::planXmlEntry($ntry, self::DATE, self::DATE, true, self::FEE_LABEL);
            unset($plan['note']);
            $actual[] = ['plan' => $plan, 'ref' => RemittanceRef::parse($ntry)];
        }

        $golden = json_decode(file_get_contents(self::GOLDEN), true, 512, JSON_THROW_ON_ERROR);
        foreach (array_keys($golden) as $i) {
            unset($golden[$i]['plan']['note']);
        }
        $this->assertSame($golden, json_decode(json_encode($actual, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR));
    }
}
