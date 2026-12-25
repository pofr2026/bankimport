<?php

namespace BankImport\Tests\Unit;

use BankImport\FeeSplitter;
use PHPUnit\Framework\TestCase;

/**
 * extract() takes a single namespace-stripped CAMT.053 <Ntry> and decides whether it
 * carries an embedded fee that should be broken out into its own bank line. It returns
 * null (leave the entry as one line) or a split descriptor
 * ['main_amount', 'fee_amount', 'fee_currency'] — i18n-agnostic, zero Dolibarr coupling,
 * mirroring StatementSummary. The human-readable fee label is composed by the Dolibarr
 * integration layer, not here.
 *
 * Two facts that these tests lock in (all amounts are invented):
 *
 *   1. Entry <Amt> is fee-INCLUSIVE (it is the posted account movement). A split must
 *      therefore satisfy the invariant
 *          main_amount + fee_amount == signed(Amt)
 *      so the per-ref aggregate still equals the original Amt and the v0.0.13 verify()
 *      per-entry check stays green after splitting.
 *
 *   2. For FX between the holder's own accounts a bank may emit the SAME AcctSvcrRef on
 *      both legs and charge the fee in the TARGET currency. The source-currency leg
 *      then shows a fee in a DIFFERENT currency than its own <Amt>; that fee was not
 *      taken from this account and must NOT be split here (it is split on the other leg,
 *      in its own statement). Hence the same-currency guard. Crucially, verify() cannot
 *      catch a wrong cross-currency split — the two sub-lines still net to Amt — so the
 *      guard's correctness is enforced ONLY by these unit tests.
 */
class FeeSplitterTest extends TestCase
{
    private const FIXTURE = 'camt053_fees_eur.xml';

    /** Half a cent, the same tolerance StatementSummary uses for amount comparisons. */
    private const TOLERANCE = 0.005;

    /**
     * Load a CAMT.053 fixture the way the live import path does: strip the default
     * namespace so element access via property syntax works without an xpath dance.
     */
    private function loadFixture(string $name): \SimpleXMLElement
    {
        $content = file_get_contents(__DIR__ . '/../fixtures/' . $name);
        $content = preg_replace('/\sxmlns="[^"]+"/', '', $content, 1);
        return simplexml_load_string($content);
    }

    /** Pull a single <Ntry> out of the first <Stmt> of a loaded fixture by its AcctSvcrRef. */
    private function ntryByRef(\SimpleXMLElement $doc, string $ref): \SimpleXMLElement
    {
        foreach ($doc->BkToCstmrStmt->Stmt->Ntry as $ntry) {
            if ((string) $ntry->AcctSvcrRef === $ref) {
                return $ntry;
            }
        }
        $this->fail("Fixture has no <Ntry> with AcctSvcrRef={$ref}");
    }

    /**
     * Parse a bare, namespace-free <Ntry> fragment. Mirrors exactly what the stripped
     * live document yields per entry, so inline edge-case XML stays small and explicit.
     */
    private function makeNtry(string $ntryXml): \SimpleXMLElement
    {
        return simplexml_load_string($ntryXml);
    }

    /**
     * An entry with no <Chrgs> block carries no embedded fee. The vast majority of
     * entries are like this, so the cheap negative path must short-circuit to a single line.
     */
    public function test_extract_returns_null_when_entry_has_no_chrgs_block(): void
    {
        $ntry = $this->makeNtry(<<<'XML'
            <Ntry>
              <Amt Ccy="EUR">48.15</Amt>
              <CdtDbtInd>DBIT</CdtDbtInd>
              <AcctSvcrRef>no-chrgs-card-payment</AcctSvcrRef>
            </Ntry>
            XML);

        $this->assertNull(
            FeeSplitter::extract($ntry),
            'An entry without a <Chrgs> block must stay a single line.'
        );
    }

    /**
     * A <Chrgs> block whose total is zero must not split: a 0.00 fee line is noise that
     * would also break the "fee is strictly a cost" contract the rest of the code relies on.
     */
    public function test_extract_returns_null_when_charge_amount_is_zero(): void
    {
        $ntry = $this->makeNtry(<<<'XML'
            <Ntry>
              <Amt Ccy="EUR">100.00</Amt>
              <CdtDbtInd>DBIT</CdtDbtInd>
              <AcctSvcrRef>zero-fee</AcctSvcrRef>
              <Chrgs><TtlChrgsAndTaxAmt Ccy="EUR">0.00</TtlChrgsAndTaxAmt></Chrgs>
            </Ntry>
            XML);

        $this->assertNull(
            FeeSplitter::extract($ntry),
            'A present-but-zero charge produces no second line.'
        );
    }

    /**
     * The cross-currency guard — the single most important behaviour of this class.
     *
     * The fixture's EUR 512.90 debit carries a 2.35 CHF fee: it is an own-account
     * EUR->CHF transfer whose fee was charged on the CHF leg (same AcctSvcrRef, other
     * statement). Splitting it out of the EUR amount would both double-count the fee
     * (the CHF leg splits it too) and invent a 2.35 EUR charge that never happened.
     * verify() would NOT flag this (the sub-lines still net to -512.90), so the guard
     * is the only line of defence.
     */
    public function test_extract_returns_null_when_fee_currency_differs_from_entry_currency(): void
    {
        $ntry = $this->ntryByRef($this->loadFixture(self::FIXTURE), 'fictional0eur0000000000000000002');

        $this->assertNull(
            FeeSplitter::extract($ntry),
            'A CHF fee on a EUR entry belongs to the other FX leg and must not be split here.'
        );
    }

    /**
     * A split is only safe when the entry has a stable AcctSvcrRef. Both resulting lines
     * are stored under it (num_chq), so post-import verification folds them back into one
     * logical entry and the dedup key derives from it. An entry that carries an embedded
     * same-currency fee but NO AcctSvcrRef must therefore stay a single line — splitting it
     * would make it count as two logical entries (breaking the verify count against
     * NbOfNtries) and let a re-import duplicate it (with no ref the dedup key is the
     * amount-based composite, which differs between the split principal and the unsplit
     * amount). CAMT.053 allows a missing AcctSvcrRef even though Revolut always emits one.
     */
    public function test_extract_returns_null_when_entry_has_no_acctsvcrref(): void
    {
        $ntry = $this->makeNtry(<<<'XML'
            <Ntry>
              <Amt Ccy="EUR">138.60</Amt>
              <CdtDbtInd>DBIT</CdtDbtInd>
              <Chrgs><TtlChrgsAndTaxAmt Ccy="EUR">1.45</TtlChrgsAndTaxAmt></Chrgs>
            </Ntry>
            XML);

        $this->assertNull(
            FeeSplitter::extract($ntry),
            'A same-currency fee with no AcctSvcrRef must not split: the two lines need a shared, non-empty reference for verification and dedup.'
        );
    }

    /**
     * Same-currency fee on a DEBIT entry. The account lost the full posted Amt (138.60);
     * of that, 1.45 was the fee and 137.15 the principal. Both sub-lines are negative
     * because money left the account and the fee is itself a cost.
     */
    public function test_extract_splits_debit_entry_with_same_currency_fee(): void
    {
        $ntry = $this->ntryByRef($this->loadFixture(self::FIXTURE), 'fictional0eur0000000000000000003');

        $split = FeeSplitter::extract($ntry);

        $this->assertIsArray($split, 'A same-currency fee on a debit entry must produce a split.');
        $this->assertEqualsWithDelta(-137.15, $split['main_amount'], self::TOLERANCE,
            'Principal = signed Amt (-138.60) minus the fee line (-1.45) = -137.15.');
        $this->assertEqualsWithDelta(-1.45, $split['fee_amount'], self::TOLERANCE,
            'Fee is always a cost: negative regardless of entry direction.');
        $this->assertSame('EUR', $split['fee_currency']);
    }

    /**
     * Same-currency fee on a CREDIT entry (FX inflow: 921.35 EUR landed net of
     * a 3.80 EUR fee). The fee is added back to recover the gross proceeds (925.15) and
     * still booked as its own negative cost line.
     */
    public function test_extract_splits_credit_entry_with_same_currency_fee(): void
    {
        $ntry = $this->ntryByRef($this->loadFixture(self::FIXTURE), 'fictional0eur0000000000000000004');

        $split = FeeSplitter::extract($ntry);

        $this->assertIsArray($split);
        $this->assertEqualsWithDelta(925.15, $split['main_amount'], self::TOLERANCE,
            'Gross = signed Amt (+921.35) minus the fee line (-3.80) = +925.15.');
        $this->assertEqualsWithDelta(-3.80, $split['fee_amount'], self::TOLERANCE);
        $this->assertSame('EUR', $split['fee_currency']);
    }

    /**
     * The reconstruction invariant, exercised on both directions: main_amount plus
     * fee_amount must equal the original signed Amt. This is what keeps the v0.0.13
     * per-ref aggregate (and therefore verify()) green after a split — the two rows
     * stored under one AcctSvcrRef sum back to exactly what parse() expects.
     */
    public function test_extract_main_plus_fee_always_equals_signed_amount(): void
    {
        // [Amt, CdtDbtInd, fee, expected signed Amt]
        $cases = [
            ['138.60', 'DBIT', '1.45', -138.60],
            ['921.35', 'CRDT', '3.80', 921.35],
        ];

        foreach ($cases as [$amt, $dir, $fee, $signed]) {
            $ntry = $this->makeNtry(
                "<Ntry><Amt Ccy=\"EUR\">{$amt}</Amt><CdtDbtInd>{$dir}</CdtDbtInd>"
                . "<AcctSvcrRef>inv-{$dir}</AcctSvcrRef>"
                . "<Chrgs><TtlChrgsAndTaxAmt Ccy=\"EUR\">{$fee}</TtlChrgsAndTaxAmt></Chrgs></Ntry>"
            );

            $split = FeeSplitter::extract($ntry);

            $this->assertEqualsWithDelta(
                $signed,
                $split['main_amount'] + $split['fee_amount'],
                self::TOLERANCE,
                "main + fee must reconstruct the original signed Amt for a {$dir} entry."
            );
        }
    }

    /**
     * Defensive: Revolut emits a pre-summed <TtlChrgsAndTaxAmt>, but the CAMT.053 schema
     * also allows itemised <Rcrd> charge records with no total. When only those are
     * present we sum them, so a multi-fee entry is not silently left unsplit. (When a
     * total IS present it wins, to avoid double counting — covered by the cases above.)
     */
    public function test_extract_aggregates_multiple_charge_records_when_total_absent(): void
    {
        $ntry = $this->makeNtry(<<<'XML'
            <Ntry>
              <Amt Ccy="EUR">100.00</Amt>
              <CdtDbtInd>DBIT</CdtDbtInd>
              <AcctSvcrRef>multi-rcrd</AcctSvcrRef>
              <Chrgs>
                <Rcrd><Amt Ccy="EUR">0.50</Amt><CdtDbtInd>DBIT</CdtDbtInd></Rcrd>
                <Rcrd><Amt Ccy="EUR">0.30</Amt><CdtDbtInd>DBIT</CdtDbtInd></Rcrd>
              </Chrgs>
            </Ntry>
            XML);

        $split = FeeSplitter::extract($ntry);

        $this->assertIsArray($split, 'Itemised Rcrd charges with no total must still split.');
        $this->assertEqualsWithDelta(-0.80, $split['fee_amount'], self::TOLERANCE,
            'Two charge records (0.50 + 0.30) aggregate into a single 0.80 fee line.');
        $this->assertEqualsWithDelta(-99.20, $split['main_amount'], self::TOLERANCE);
        $this->assertSame('EUR', $split['fee_currency']);
    }

    /** An unreadable charge is not another fee: the entry stays whole (docs/specs/poprawki-importu.md §2). */
    public function test_extract_leaves_the_entry_whole_when_a_charge_is_not_readable(): void
    {
        foreach (['<TtlChrgsAndTaxAmt Ccy="EUR">1,50</TtlChrgsAndTaxAmt>',
            '<Rcrd><Amt Ccy="EUR">0.50</Amt></Rcrd><Rcrd><Amt Ccy="EUR">0,30</Amt></Rcrd>'] as $charges) {
            $ntry = $this->makeNtry('<Ntry><Amt Ccy="EUR">100.00</Amt><CdtDbtInd>DBIT</CdtDbtInd>'
                . '<AcctSvcrRef>bad-charge</AcctSvcrRef><Chrgs>' . $charges . '</Chrgs></Ntry>');
            $this->assertNull(FeeSplitter::extract($ntry), $charges);
        }
    }

    /** N-4: only records of one currency have a sum, a refund is no cost, and a charge outside the amount is not in it. */
    #[\PHPUnit\Framework\Attributes\DataProvider('charges')]
    public function test_extract_splits_only_charges_that_are_one_cost(string $charges, ?float $fee): void
    {
        $split = FeeSplitter::extract($this->makeNtry('<Ntry><Amt Ccy="CHF">100.00</Amt><CdtDbtInd>DBIT</CdtDbtInd>'
            . '<AcctSvcrRef>R</AcctSvcrRef><Chrgs>' . $charges . '</Chrgs></Ntry>'));
        $this->assertSame($fee, $split['fee_amount'] ?? null);
    }

    /**
     * The key of an entry with the placeholder "0" as reference is made of the main line: split in another way than
     * by the last release, the entry would be imported a second time.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('chargesWithoutReference')]
    public function test_an_entry_without_a_real_reference_is_split_as_before(string $charges, float $fee): void
    {
        $split = FeeSplitter::extract($this->makeNtry('<Ntry><Amt Ccy="CHF">100.00</Amt><CdtDbtInd>DBIT</CdtDbtInd><AcctSvcrRef>0</AcctSvcrRef>'
            . '<Chrgs>' . $charges . '</Chrgs></Ntry>'));
        $this->assertSame([-100.0 - $fee, $fee], [$split['main_amount'] ?? null, $split['fee_amount'] ?? null]);
    }

    /** The fee v0.0.18 split off. */
    public static function chargesWithoutReference(): array
    {
        $cases = self::charges();
        $split = [];
        foreach (['a refund' => -1.0, 'a charge and a refund' => -1.5, 'a total that holds a refund' => -1.5, 'a refund as in version .02' => -1.5,
            'two blocks as in version .02' => -1.5, 'a charge not in the amount' => -1.5, 'two currencies' => -1.5] as $name => $fee) {
            $split[$name] = [$cases[$name][0], $fee];
        }
        return $split;
    }

    /** The import strips the namespace, but nothing here may depend on it: a refund stays a refund. */
    public function test_a_refund_is_recognized_in_an_element_with_a_namespace(): void
    {
        $this->assertNull(FeeSplitter::extract($this->makeNtry('<Ntry xmlns="urn:example"><Amt Ccy="CHF">1000.00</Amt><CdtDbtInd>DBIT</CdtDbtInd>'
            . '<AcctSvcrRef>R</AcctSvcrRef><Chrgs>' . self::charges()['a refund'][0] . '</Chrgs></Ntry>')));
    }

    public static function charges(): array
    {
        $record = static fn(string $amount, string $currency, string $direction = '', string $included = ''): string => '<Rcrd><Amt Ccy="' . $currency . '">' . $amount . '</Amt>'
            . ($direction === '' ? '' : '<CdtDbtInd>' . $direction . '</CdtDbtInd>')
            . ($included === '' ? '' : '<ChrgInclInd>' . $included . '</ChrgInclInd>') . '</Rcrd>';
        $total = '<TtlChrgsAndTaxAmt Ccy="CHF">1.50</TtlChrgsAndTaxAmt>';
        return [
            'two charges'                   => [$record('1.00', 'CHF', 'DBIT') . $record('0.50', 'CHF'), -1.5],
            'two currencies'                => [$record('1.00', 'CHF') . $record('0.50', 'EUR'), null],
            'two currencies, other first'   => [$record('0.50', 'EUR') . $record('1.00', 'CHF'), null],
            'a refund'                      => [$record('1.00', 'CHF', 'CRDT'), null],
            'a charge and a refund'         => [$record('1.00', 'CHF', 'DBIT') . $record('0.50', 'CHF', 'CRDT'), null],
            'a total of charges'            => [$total . $record('1.50', 'CHF', 'DBIT'), -1.5],
            'a total that holds a refund'   => [$total . $record('1.50', 'CHF', 'CRDT'), null],
            'a refund as in version .02'    => [$total . '<CdtDbtInd>CRDT</CdtDbtInd>', null],
            'two blocks as in version .02'  => [$total . '</Chrgs><Chrgs><TtlChrgsAndTaxAmt Ccy="EUR">2.00</TtlChrgsAndTaxAmt>', null],
            'a charge not in the amount'    => [$record('1.50', 'CHF', 'DBIT', 'false'), null],
            'the same, written as 0'        => [$record('1.50', 'CHF', 'DBIT', '0'), null],
            'one of two not in the amount'  => [$record('1.00', 'CHF', 'DBIT', 'true') . $record('0.50', 'CHF', 'DBIT', 'false'), null],
            'a total that is not in it'     => [$total . $record('1.50', 'CHF', 'DBIT', 'false'), null],
            'neither true nor false'        => [$record('1.50', 'CHF', 'DBIT', 'False'), null],
            'a charge in the amount'        => [$record('1.50', 'CHF', 'DBIT', 'true'), -1.5],
            'a total beside other currency' => [$total . $record('1.40', 'EUR', 'DBIT'), -1.5],
        ];
    }
}
