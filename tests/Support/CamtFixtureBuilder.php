<?php

namespace BankImport\Tests\Support;

/**
 * Buduje fikcyjny camt.053 albo camt.054 z listy wpisów i sam wylicza saldo zamknięcia
 * oraz TxsSummry, żeby fikstura zawsze się sumowała (docs/specs/tryb-uzgadniaj.md §13.7).
 * Każde wyliczone pole można nadpisać, żeby celowo zepsuć dokładnie jedno miejsce.
 *
 * Kwoty podaje się tekstem z dwoma miejscami ("120.00"); arytmetyka buildera jest
 * własna i całkowitoliczbowa, niezależna od testowanego Money.
 *
 * Wyciąg (statement()):
 *   id, seq, legalSeq, iban, otherId (rachunek opisany `Othr/Id` zamiast IBAN), currency,
 *   from, to (RRRR-MM-DD), copyDuplicate (CpyDplctInd),
 *   opening ("1000.00"), closing (nadpisanie), summary (false = bez bloku; tablica = nadpisania pól
 *   count, creditCount, creditSum, debitCount, debitSum, net, netCd; null = pominięcie pola),
 *   omit (lista: 'Id', 'Ccy', 'IBAN', 'FrToDt', 'OPBD', 'CLBD'), entries.
 * Wpis:
 *   amount, cd (CRDT|DBIT), status (domyślnie BOOK), bookingDate, bookingDateTime,
 *   valueDate, ref (AcctSvcrRef), ntryRef, currency, reversal, batch (Btch/NbOfTxs),
 *   omit (lista: 'Amt', 'CdtDbtInd', 'Sts', 'BookgDt'), details, additionalInfo (AddtlNtryInf),
 *   bkTxCd (surowa zawartość bloku BkTxCd; null = bez bloku; domyślnie PMNT/RCDT/OTHR),
 *   charges (surowa zawartość bloku Chrgs).
 * Szczegół:
 *   amount (null = bez Amt), cd, currency, ref, e2e, txId, uetr (tylko wersja 08).
 *   rmtInf (surowa zawartość bloku RmtInf, np. `<Strd>…</Strd>`; dopisywana po CdtDbtInd),
 *   debtor, creditor (nazwa w RltdPties), debtorParty, creditorParty, initiator (nazwa w `Pty/Nm`), debtorIban, creditorIban (IBAN kontrahenta, §31),
 *   debtorOtherId, creditorOtherId (rachunek kontrahenta w `Othr/Id`, §35), bkTxCd (surowa zawartość
 *   bloku BkTxCd szczegółu, §35).
 */
final class CamtFixtureBuilder
{
    /** Fikcyjny IBAN z poprawną sumą kontrolną (nieistniejący numer rozliczeniowy 99999). */
    public const IBAN = 'CH4299999000000000001';

    /** Drugi fikcyjny IBAN z poprawną sumą kontrolną, dla przypadków „inny rachunek”. */
    public const OTHER_IBAN = 'CH1599999000000000002';

    /** Fikcyjny numer rachunku w `Acct/Id/Othr/Id` (rachunek opisany bez IBAN). */
    public const OTHER_ID = 'RACHUNEK-FIKCYJNY';

    /** Drugi fikcyjny numer w `Othr/Id`, dla przypadków „inny rachunek bez IBAN”. */
    public const SECOND_OTHER_ID = 'RACHUNEK-FIKCYJNY-2';

    /** Kod operacji wpisu, gdy test go nie podaje (zawartość bloku `BkTxCd`). */
    public const DEFAULT_BANK_TRANSACTION_CODE = '<Domn><Cd>PMNT</Cd><Fmly><Cd>RCDT</Cd><SubFmlyCd>OTHR</SubFmlyCd></Fmly></Domn>';

    private const ROOT_ELEMENTS = [
        'camt.053' => ['BkToCstmrStmt', 'Stmt'],
        'camt.054' => ['BkToCstmrDbtCdtNtfctn', 'Ntfctn'],
    ];

    private string $messageType;
    private string $version;
    private string $messageId = 'MSG-FIKCYJNY-1';
    /** @var list<array<string, mixed>> */
    private array $statements = [];

    public function __construct(string $messageType = 'camt.053', string $version = '08')
    {
        $this->messageType = $messageType;
        $this->version = $version;
    }

    public function messageId(string $messageId): self
    {
        $this->messageId = $messageId;
        return $this;
    }

    /** @param array<string, mixed> $statement */
    public function statement(array $statement): self
    {
        $this->statements[] = $statement;
        return $this;
    }

    public function namespace(): string
    {
        return 'urn:iso:std:iso:20022:tech:xsd:' . $this->messageType . '.001.' . $this->version;
    }

    public function toXml(): string
    {
        [$wrapper, $block] = self::ROOT_ELEMENTS[$this->messageType];
        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
        $xml .= '<Document xmlns="' . $this->namespace() . '">' . "\n";
        $xml .= "  <$wrapper>\n";
        $xml .= '    <GrpHdr><MsgId>' . $this->messageId . '</MsgId><CreDtTm>2026-02-01T06:00:00</CreDtTm></GrpHdr>' . "\n";
        foreach ($this->statements as $statement) {
            $xml .= $this->statementXml($block, $statement);
        }
        $xml .= "  </$wrapper>\n</Document>\n";
        return $xml;
    }

    /** @param array<string, mixed> $s */
    private function statementXml(string $block, array $s): string
    {
        $omit     = $s['omit'] ?? [];
        $currency = $s['currency'] ?? 'CHF';
        $entries  = $s['entries'] ?? [];
        $isStatement = $this->messageType === 'camt.053';

        $xml = "    <$block>\n";
        if (!in_array('Id', $omit, true)) {
            $xml .= '      <Id>' . ($s['id'] ?? 'STMT-1') . "</Id>\n";
        }
        if (isset($s['seq'])) {
            $xml .= '      <ElctrncSeqNb>' . $s['seq'] . "</ElctrncSeqNb>\n";
        }
        if (isset($s['legalSeq'])) {
            $xml .= '      <LglSeqNb>' . $s['legalSeq'] . "</LglSeqNb>\n";
        }
        $xml .= "      <CreDtTm>2026-02-01T06:00:00</CreDtTm>\n";
        if (!in_array('FrToDt', $omit, true) && isset($s['from'], $s['to'])) {
            $xml .= '      <FrToDt><FrDtTm>' . $s['from'] . 'T00:00:00</FrDtTm><ToDtTm>' . $s['to'] . "T23:59:59</ToDtTm></FrToDt>\n";
        }
        if (isset($s['copyDuplicate'])) {
            $xml .= '      <CpyDplctInd>' . $s['copyDuplicate'] . "</CpyDplctInd>\n";
        }
        $xml .= '      <Acct>';
        if (isset($s['otherId']) || in_array('IBAN', $omit, true)) {
            $xml .= '<Id><Othr><Id>' . ($s['otherId'] ?? self::OTHER_ID) . '</Id></Othr></Id>';
        } else {
            $xml .= '<Id><IBAN>' . ($s['iban'] ?? self::IBAN) . '</IBAN></Id>';
        }
        if (!in_array('Ccy', $omit, true)) {
            $xml .= '<Ccy>' . $currency . '</Ccy>';
        }
        $xml .= "</Acct>\n";

        if ($isStatement) {
            $opening = self::cents($s['opening'] ?? '0.00');
            $closing = array_key_exists('closing', $s) ? self::cents($s['closing']) : $opening + $this->bookedNet($entries);
            if (!in_array('OPBD', $omit, true)) {
                $xml .= $this->balanceXml('OPBD', $opening, $currency, $s['from'] ?? '2026-01-01');
            }
            if (!in_array('CLBD', $omit, true)) {
                $xml .= $this->balanceXml('CLBD', $closing, $currency, $s['to'] ?? '2026-01-31');
            }
        }
        $summary = $s['summary'] ?? ($isStatement ? [] : false);
        if ($summary !== false) {
            $xml .= $this->summaryXml($entries, $summary);
        }
        foreach ($entries as $entry) {
            $xml .= $this->entryXml($entry, $currency);
        }
        return $xml . "    </$block>\n";
    }

    private function balanceXml(string $code, int $cents, string $currency, string $date): string
    {
        return '      <Bal><Tp><CdOrPrtry><Cd>' . $code . '</Cd></CdOrPrtry></Tp>'
            . '<Amt Ccy="' . $currency . '">' . self::decimal(abs($cents)) . '</Amt>'
            . '<CdtDbtInd>' . ($cents < 0 ? 'DBIT' : 'CRDT') . '</CdtDbtInd>'
            . '<Dt><Dt>' . $date . "</Dt></Dt></Bal>\n";
    }

    /**
     * @param list<array<string, mixed>> $entries
     * @param array<string, mixed>       $overrides
     */
    private function summaryXml(array $entries, array $overrides): string
    {
        $creditCount = 0;
        $creditSum = 0;
        $debitCount = 0;
        $debitSum = 0;
        foreach ($entries as $entry) {
            if (($entry['cd'] ?? 'CRDT') === 'CRDT') {
                $creditCount++;
                $creditSum += self::cents($entry['amount']);
            } else {
                $debitCount++;
                $debitSum += self::cents($entry['amount']);
            }
        }
        $net = $creditSum - $debitSum;
        $computed = [
            'count'       => (string) count($entries),
            'creditCount' => (string) $creditCount,
            'creditSum'   => self::decimal($creditSum),
            'debitCount'  => (string) $debitCount,
            'debitSum'    => self::decimal($debitSum),
            'net'         => self::decimal(abs($net)),
            'netCd'       => $net < 0 ? 'DBIT' : 'CRDT',
        ];
        $v = array_merge($computed, $overrides);

        $xml = "      <TxsSummry>\n";
        if ($v['count'] !== null || $v['net'] !== null) {
            $xml .= '        <TtlNtries>';
            if ($v['count'] !== null) {
                $xml .= '<NbOfNtries>' . $v['count'] . '</NbOfNtries><Sum>' . self::decimal($creditSum + $debitSum) . '</Sum>';
            }
            if ($v['net'] !== null) {
                $xml .= '<TtlNetNtry><Amt>' . $v['net'] . '</Amt><CdtDbtInd>' . $v['netCd'] . '</CdtDbtInd></TtlNetNtry>';
            }
            $xml .= "</TtlNtries>\n";
        }
        if ($v['creditCount'] !== null || $v['creditSum'] !== null) {
            $xml .= '        <TtlCdtNtries>' . self::optional('NbOfNtries', $v['creditCount']) . self::optional('Sum', $v['creditSum']) . "</TtlCdtNtries>\n";
        }
        if ($v['debitCount'] !== null || $v['debitSum'] !== null) {
            $xml .= '        <TtlDbtNtries>' . self::optional('NbOfNtries', $v['debitCount']) . self::optional('Sum', $v['debitSum']) . "</TtlDbtNtries>\n";
        }
        return $xml . "      </TxsSummry>\n";
    }

    /** @param array<string, mixed> $e */
    private function entryXml(array $e, string $accountCurrency): string
    {
        $omit = $e['omit'] ?? [];
        $currency = $e['currency'] ?? $accountCurrency;

        $xml = "      <Ntry>\n";
        $xml .= self::optionalLine('NtryRef', $e['ntryRef'] ?? null);
        if (!in_array('Amt', $omit, true)) {
            $xml .= '        <Amt Ccy="' . $currency . '">' . $e['amount'] . "</Amt>\n";
        }
        if (!in_array('CdtDbtInd', $omit, true)) {
            $xml .= '        <CdtDbtInd>' . ($e['cd'] ?? 'CRDT') . "</CdtDbtInd>\n";
        }
        if (!empty($e['reversal'])) {
            $xml .= "        <RvslInd>true</RvslInd>\n";
        }
        if (!in_array('Sts', $omit, true)) {
            $status = $e['status'] ?? 'BOOK';
            // Znana różnica wersji (§9.4): tekst w .04, kod zagnieżdżony w .08.
            $xml .= '        <Sts>' . ($this->version === '04' ? $status : '<Cd>' . $status . '</Cd>') . "</Sts>\n";
        }
        if (!in_array('BookgDt', $omit, true)) {
            $xml .= '        <BookgDt>' . (isset($e['bookingDateTime'])
                ? '<DtTm>' . $e['bookingDateTime'] . '</DtTm>'
                : '<Dt>' . ($e['bookingDate'] ?? '2026-01-15') . '</Dt>') . "</BookgDt>\n";
        }
        if (isset($e['valueDate'])) {
            $xml .= '        <ValDt><Dt>' . $e['valueDate'] . "</Dt></ValDt>\n";
        }
        $xml .= self::optionalLine('AcctSvcrRef', $e['ref'] ?? null);
        $bankTransactionCode = array_key_exists('bkTxCd', $e) ? $e['bkTxCd'] : self::DEFAULT_BANK_TRANSACTION_CODE;
        if ($bankTransactionCode !== null) {
            $xml .= '        <BkTxCd>' . $bankTransactionCode . "</BkTxCd>\n";
        }
        $xml .= self::optionalLine('Chrgs', $e['charges'] ?? null);

        $details = $e['details'] ?? [];
        if ($details !== [] || isset($e['batch'])) {
            $xml .= "        <NtryDtls>\n";
            if (isset($e['batch'])) {
                $xml .= '          <Btch><NbOfTxs>' . $e['batch'] . "</NbOfTxs></Btch>\n";
            }
            foreach ($details as $detail) {
                $xml .= $this->detailXml($detail, $currency);
            }
            $xml .= "        </NtryDtls>\n";
        }
        $xml .= self::optionalLine('AddtlNtryInf', $e['additionalInfo'] ?? null);
        return $xml . "      </Ntry>\n";
    }

    /** @param array<string, mixed> $d */
    private function detailXml(array $d, string $entryCurrency): string
    {
        $refs = self::optional('AcctSvcrRef', $d['ref'] ?? null)
            . self::optional('EndToEndId', $d['e2e'] ?? null)
            . self::optional('TxId', $d['txId'] ?? null)
            . ($this->version === '08' ? self::optional('UETR', $d['uetr'] ?? null) : '');

        $xml = '          <TxDtls>';
        if ($refs !== '') {
            $xml .= '<Refs>' . $refs . '</Refs>';
        }
        if (isset($d['amount'])) {
            $xml .= '<Amt Ccy="' . ($d['currency'] ?? $entryCurrency) . '">' . $d['amount'] . '</Amt>';
        }
        $xml .= self::optional('CdtDbtInd', $d['cd'] ?? null);
        $xml .= self::optional('BkTxCd', $d['bkTxCd'] ?? null);
        // Where version .08 puts the names: one level deeper than .04.
        $parties = isset($d['initiator']) ? '<InitgPty><Pty><Nm>' . htmlspecialchars($d['initiator'], ENT_XML1) . '</Nm></Pty></InitgPty>' : '';
        foreach (['Dbtr' => 'debtor', 'Cdtr' => 'creditor'] as $tag => $key) {
            if (isset($d[$key . 'Party'])) {
                $parties .= '<' . $tag . '><Pty><Nm>' . htmlspecialchars($d[$key . 'Party'], ENT_XML1) . '</Nm></Pty></' . $tag . '>';
            }
            if (isset($d[$key])) {
                $parties .= '<' . $tag . '><Nm>' . htmlspecialchars($d[$key], ENT_XML1) . '</Nm></' . $tag . '>';
            }
            if (isset($d[$key . 'Iban'])) {
                $parties .= '<' . $tag . 'Acct><Id><IBAN>' . $d[$key . 'Iban'] . '</IBAN></Id></' . $tag . 'Acct>';
            } elseif (isset($d[$key . 'OtherId'])) {
                $parties .= '<' . $tag . 'Acct><Id><Othr><Id>' . htmlspecialchars($d[$key . 'OtherId'], ENT_XML1) . '</Id></Othr></Id></' . $tag . 'Acct>';
            }
        }
        if ($parties !== '') {
            $xml .= '<RltdPties>' . $parties . '</RltdPties>';
        }
        if (isset($d['rmtInf'])) {
            $xml .= '<RmtInf>' . $d['rmtInf'] . '</RmtInf>';
        }
        return $xml . "</TxDtls>\n";
    }

    /** @param list<array<string, mixed>> $entries */
    private function bookedNet(array $entries): int
    {
        $net = 0;
        foreach ($entries as $entry) {
            if (($entry['status'] ?? 'BOOK') !== 'BOOK') {
                continue;
            }
            $cents = self::cents($entry['amount']);
            $net += ($entry['cd'] ?? 'CRDT') === 'CRDT' ? $cents : -$cents;
        }
        return $net;
    }

    private static function optional(string $element, ?string $value): string
    {
        return $value === null ? '' : "<$element>$value</$element>";
    }

    private static function optionalLine(string $element, ?string $value): string
    {
        return $value === null ? '' : '        ' . self::optional($element, $value) . "\n";
    }

    /** "-12.50" → -1250. Tylko dla danych fikstur (dwa miejsca po kropce). */
    public static function cents(string $decimal): int
    {
        $negative = $decimal[0] === '-';
        [$integer, $fraction] = array_pad(explode('.', ltrim($decimal, '-')), 2, '0');
        $cents = ((int) $integer) * 100 + (int) str_pad($fraction, 2, '0');
        return $negative ? -$cents : $cents;
    }

    /**
     * Fikcyjny szwajcarski IBAN z poprawną sumą kontrolną (ISO 13616, mod 97), inny przy każdym
     * wywołaniu, z nieistniejącym numerem rozliczeniowym 99999: wyszukanie numeru w zrzucie bazy albo
     * logu (UZG-63) nie trafia przypadkiem w stałą innego testu.
     */
    public static function fictionalIban(): string
    {
        $bban = '99999' . str_pad((string) random_int(0, 999999999999), 12, '0', STR_PAD_LEFT);
        $remainder = 0;
        foreach (str_split($bban . '1217' . '00') as $digit) { // C = 12, H = 17
            $remainder = ($remainder * 10 + (int) $digit) % 97;
        }
        return 'CH' . str_pad((string) (98 - $remainder), 2, '0', STR_PAD_LEFT) . $bban;
    }

    /**
     * Tekst w zapisie zwartym (wielkie litery i cyfry), żeby wyszukanie numeru rachunku (UZG-63)
     * trafiło także w zapis grupami, małymi literami albo z separatorami.
     */
    public static function compact(string $text): string
    {
        return (string) preg_replace('/[^A-Z0-9]/', '', strtoupper($text));
    }

    public static function decimal(int $cents): string
    {
        return ($cents < 0 ? '-' : '') . intdiv(abs($cents), 100) . '.' . str_pad((string) (abs($cents) % 100), 2, '0', STR_PAD_LEFT);
    }
}
