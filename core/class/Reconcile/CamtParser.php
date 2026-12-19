<?php

namespace BankImport\Reconcile;

use BankImport\EntryText;
use BankImport\RemittanceRef;

require_once __DIR__ . '/../EntryText.php';
require_once __DIR__ . '/../RemittanceRef.php';
require_once __DIR__ . '/Money.php';
require_once __DIR__ . '/CalendarDate.php';
require_once __DIR__ . '/CanonicalDocument.php';
require_once __DIR__ . '/CamtParseResult.php';

/**
 * Parser camt.053 i camt.054 (wersje .04 i .08) do modelu kanonicznego trybu „uzgadniaj”
 * (docs/specs/tryb-uzgadniaj.md §12.2). Dostaje treść pliku jako tekst; czytanie pliku
 * należy do kleju. Zachowuje każdy `Ntry` i każdy `TxDtls` osobno.
 *
 * Świadomy dług (§12.7): import (`StatementSummary::parse()`, `BankImport::loadXml()`)
 * czyta te same bloki własnym kodem. Przełączenie importu na ten parser zmienia ścieżkę
 * zapisu, więc czeka na decyzję właściciela (P7).
 */
final class CamtParser
{
    /** Obsługiwane komunikaty: przestrzeń nazw elementu głównego → [typ, wersja] (§9.4). */
    private const SUPPORTED_NAMESPACES = [
        'urn:iso:std:iso:20022:tech:xsd:camt.053.001.04' => [CanonicalDocument::TYPE_STATEMENT, '04'],
        'urn:iso:std:iso:20022:tech:xsd:camt.053.001.08' => [CanonicalDocument::TYPE_STATEMENT, '08'],
        'urn:iso:std:iso:20022:tech:xsd:camt.054.001.04' => [CanonicalDocument::TYPE_NOTIFICATION, '04'],
        'urn:iso:std:iso:20022:tech:xsd:camt.054.001.08' => [CanonicalDocument::TYPE_NOTIFICATION, '08'],
    ];

    /** Typ komunikatu → [element komunikatu, element wyciągu albo awiza]. */
    private const MESSAGE_ELEMENTS = [
        CanonicalDocument::TYPE_STATEMENT    => ['BkToCstmrStmt', 'Stmt'],
        CanonicalDocument::TYPE_NOTIFICATION => ['BkToCstmrDbtCdtNtfctn', 'Ntfctn'],
    ];

    private const BALANCE_OPENING = 'OPBD';
    private const BALANCE_CLOSING = 'CLBD';

    /**
     * Największa przyjmowana treść pliku: 10 MiB.
     *
     * Świadomy dług (§12.7, razem z P7): to kopia wartości `BankImport::MAX_FILE_SIZE`.
     * Tamta klasa jest sprzężona z Dolibarrem i nie da się jej wczytać w czystej klasie,
     * a przeniesienie stałej zmienia ścieżkę importu, czyli wymaga decyzji właściciela.
     */
    public const MAX_CONTENT_BYTES = 10 * 1024 * 1024;

    /** Po tylu błędach lista przestaje rosnąć: wrogi plik nie może jej rozdmuchać. */
    public const MAX_ERRORS = 50;

    /** Najdłuższa nazwa przestrzeni nazw powtarzana w błędzie `unsupported_message`. */
    public const MAX_REPORTED_NAMESPACE_LENGTH = 100;

    /** Liczności w `TxsSummry` i `Btch` to w ISO 20022 tekst z najwyżej 15 cyfr. */
    private const COUNT_PATTERN = '/\A\d{1,15}\z/';

    private const ROOT_ELEMENT = 'Document';
    private const DOCTYPE_MARKER = '<!DOCTYPE';
    private const TRUE_VALUES = ['true', '1'];
    /** `CopyDuplicate1Code`: kopia, kopia duplikatu, duplikat (dokument powtórny banku). */
    private const COPY_DUPLICATE_CODES = ['COPY', 'CODU', 'DUPL'];

    private string $namespace;

    /** @var list<array<string, int|string>> */
    private array $errors = [];

    private function __construct(string $namespace)
    {
        $this->namespace = $namespace;
    }

    public static function parse(string $xmlContent): CamtParseResult
    {
        if (strlen($xmlContent) > self::MAX_CONTENT_BYTES) {
            return self::rejected(['code' => 'too_large']);
        }
        // Pierwsza zapora: plik bankowy nie ma powodu deklarować DOCTYPE, a bez DOCTYPE
        // nie ma encji własnych ani zewnętrznych. Druga zapora (drzewo) jest niżej.
        if (stripos($xmlContent, self::DOCTYPE_MARKER) !== false) {
            return self::rejected(['code' => 'doctype_forbidden']);
        }

        $dom = self::load($xmlContent, $line);
        if ($dom === null) {
            return self::rejected(['code' => 'not_well_formed', 'line' => $line]);
        }
        // Kodowanie inne niż ASCII-zgodne (np. UTF-16) ukrywa napis przed porównaniem
        // bajtów, dlatego rozstrzyga to, co zobaczył parser.
        if ($dom->doctype !== null) {
            return self::rejected(['code' => 'doctype_forbidden']);
        }

        $root = $dom->documentElement;
        $namespace = $root === null ? '' : (string) $root->namespaceURI;
        if ($root === null || $root->localName !== self::ROOT_ELEMENT || !isset(self::SUPPORTED_NAMESPACES[$namespace])) {
            return self::rejected(['code' => 'unsupported_message', 'namespace' => self::reportableNamespace($namespace)]);
        }
        [$messageType, $version] = self::SUPPORTED_NAMESPACES[$namespace];

        $parser = new self($namespace);
        $document = $parser->document($root, $messageType, $version);

        return $parser->errors === []
            ? new CamtParseResult($document, [])
            : new CamtParseResult(null, $parser->errors);
    }

    /** @param array<string, int|string> $error */
    private static function rejected(array $error): CamtParseResult
    {
        return new CamtParseResult(null, [$error]);
    }

    /**
     * Wczytuje treść bez dostępu do sieci i bez rozwijania encji (brak LIBXML_NOENT
     * i LIBXML_DTDLOAD). Komunikaty libxml nie wychodzą poza tę metodę, bo cytują
     * fragmenty pliku; na zewnątrz trafia tylko numer wiersza.
     */
    private static function load(string $xmlContent, ?int &$line): ?\DOMDocument
    {
        $line = 0;
        if ($xmlContent === '') {
            return null;
        }
        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();
        try {
            $dom = new \DOMDocument();
            if ($dom->loadXML($xmlContent, LIBXML_NONET)) {
                return $dom;
            }
            $errors = libxml_get_errors();
            $line = $errors === [] ? 0 : (int) $errors[0]->line;
            return null;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    /** Nazwa przestrzeni nazw pochodzi z pliku, więc do błędu trafia skrócona i oczyszczona. */
    private static function reportableNamespace(string $namespace): string
    {
        $clean = (string) preg_replace('/[^A-Za-z0-9:._-]/', '?', $namespace);
        return substr($clean, 0, self::MAX_REPORTED_NAMESPACE_LENGTH);
    }

    private function fail(string $code, string $path): void
    {
        if (count($this->errors) < self::MAX_ERRORS) {
            $this->errors[] = ['code' => $code, 'path' => $path];
        }
    }

    private function document(\DOMElement $root, string $messageType, string $version): ?CanonicalDocument
    {
        [$messageElement, $statementElement] = self::MESSAGE_ELEMENTS[$messageType];
        $message = $this->child($root, $messageElement);
        if ($message === null) {
            $this->fail('missing_mandatory', $messageElement);
            return null;
        }
        $blocks = $this->children($message, $statementElement);
        if ($blocks === []) {
            $this->fail('missing_mandatory', $messageElement . '/' . $statementElement);
            return null;
        }

        $statements = [];
        foreach ($blocks as $index => $block) {
            $statement = $this->statement($block, $statementElement . '[' . $index . ']');
            if ($statement !== null) {
                $statements[] = $statement;
            }
        }

        return new CanonicalDocument(
            $messageType,
            $version,
            $this->text($message, 'GrpHdr', 'MsgId'),
            $this->text($message, 'GrpHdr', 'CreDtTm'),
            $statements
        );
    }

    private function statement(\DOMElement $statement, string $path): ?CanonicalStatement
    {
        $statementId = $this->text($statement, 'Id');
        if ($statementId === null) {
            $this->fail('missing_mandatory', $path . '/Id');
        }
        $currency = $this->text($statement, 'Acct', 'Ccy');
        if ($currency === null) {
            $this->fail('missing_mandatory', $path . '/Acct/Ccy');
        }
        if ($statementId === null || $currency === null) {
            // Bez waluty rachunku nie da się policzyć żadnej kwoty; dalsze błędy byłyby szumem.
            return null;
        }

        [$opening, $closing] = $this->balances($statement, $currency, $path);
        $dateFrom = $this->dateAt($statement, $path . '/FrToDt/FrDtTm', 'FrToDt', 'FrDtTm');
        $dateTo = $this->dateAt($statement, $path . '/FrToDt/ToDtTm', 'FrToDt', 'ToDtTm');
        $summary = $this->summary($statement, $currency, $path . '/TxsSummry');
        $copyDuplicate = $this->text($statement, 'CpyDplctInd');
        if ($copyDuplicate !== null && !in_array($copyDuplicate, self::COPY_DUPLICATE_CODES, true)) {
            $this->fail('invalid_indicator', $path . '/CpyDplctInd');
        }

        $entries = [];
        foreach ($this->children($statement, 'Ntry') as $index => $block) {
            $entry = $this->entry($block, $index, $currency, $path . '/Ntry[' . $index . ']');
            if ($entry !== null) {
                $entries[] = $entry;
            }
        }

        $iban = $this->text($statement, 'Acct', 'Id', 'IBAN');

        return new CanonicalStatement(
            $statementId,
            $this->text($statement, 'ElctrncSeqNb'),
            $this->text($statement, 'LglSeqNb'),
            $iban,
            $currency,
            $dateFrom,
            $dateTo,
            $opening,
            $closing,
            $summary,
            $entries,
            $copyDuplicate,
            // ISO 20022 daje wybór IBAN albo `Othr`; schemat i wystawca numeru nie są czytane (§26).
            $iban === null ? $this->text($statement, 'Acct', 'Id', 'Othr', 'Id') : null
        );
    }

    /**
     * Salda księgowe otwarcia i zamknięcia; pozostałe typy `Bal` (PRCD, CLAV, ...) są
     * pomijane. Każde saldo ma własny `CdtDbtInd`: debet rachunku to saldo ujemne.
     *
     * @return array{0: ?int, 1: ?int} [otwarcie, zamknięcie]
     */
    private function balances(\DOMElement $statement, string $currency, string $path): array
    {
        $opening = null;
        $closing = null;
        foreach ($this->children($statement, 'Bal') as $index => $balance) {
            $code = $this->text($balance, 'Tp', 'CdOrPrtry', 'Cd');
            if ($code !== self::BALANCE_OPENING && $code !== self::BALANCE_CLOSING) {
                continue;
            }
            $balancePath = $path . '/Bal[' . $index . ']';
            $amountElement = $this->child($balance, 'Amt');
            if ($amountElement !== null && !in_array($amountElement->getAttribute('Ccy'), ['', $currency], true)) {
                $this->fail('currency_mismatch', $balancePath . '/Amt');
                continue;
            }
            $amount = $this->signedAmount($balance, $currency, $balancePath);
            if ($code === self::BALANCE_OPENING) {
                $opening = $amount;
            } else {
                $closing = $amount;
            }
        }
        return [$opening, $closing];
    }

    private function summary(\DOMElement $statement, string $currency, string $path): ?DeclaredSummary
    {
        $summary = $this->child($statement, 'TxsSummry');
        if ($summary === null) {
            return null;
        }

        $net = null;
        $netBlock = $this->descend($summary, 'TtlNtries', 'TtlNetNtry');
        if ($netBlock !== null) {
            $net = $this->signedAmount($netBlock, $currency, $path . '/TtlNtries/TtlNetNtry');
        }

        return new DeclaredSummary(
            $this->count($summary, $path, 'TtlNtries', 'NbOfNtries'),
            $this->count($summary, $path, 'TtlCdtNtries', 'NbOfNtries'),
            $this->sum($summary, 'TtlCdtNtries', $currency, $path),
            $this->count($summary, $path, 'TtlDbtNtries', 'NbOfNtries'),
            $this->sum($summary, 'TtlDbtNtries', $currency, $path),
            $net
        );
    }

    /** Liczność zadeklarowana przez bank; null, gdy pola nie ma. */
    private function count(\DOMElement $parent, string $parentPath, string ...$path): ?int
    {
        $text = $this->text($parent, ...$path);
        if ($text === null) {
            return null;
        }
        if (preg_match(self::COUNT_PATTERN, $text) !== 1) {
            $this->fail('invalid_number', $parentPath . '/' . implode('/', $path));
            return null;
        }
        return (int) $text;
    }

    private function sum(\DOMElement $summary, string $block, string $currency, string $path): ?int
    {
        $element = $this->descend($summary, $block, 'Sum');
        return $element === null ? null : $this->amount($element, $currency, $path . '/' . $block . '/Sum');
    }

    private function entry(\DOMElement $entry, int $index, string $accountCurrency, string $path): ?CanonicalEntry
    {
        $amountElement = $this->child($entry, 'Amt');
        $currency = $amountElement === null ? $accountCurrency : $this->currencyOf($amountElement, $accountCurrency);
        $unsigned = null;
        if ($amountElement === null) {
            $this->fail('missing_mandatory', $path . '/Amt');
        } else {
            $unsigned = $this->amount($amountElement, $currency, $path . '/Amt');
        }
        $creditDebit = $this->indicator($entry, $path, true);

        $status = $this->status($entry);
        if ($status === null) {
            $this->fail('missing_mandatory', $path . '/Sts');
        }

        $bookingDate = null;
        if ($this->text($entry, 'BookgDt', 'Dt') === null && $this->text($entry, 'BookgDt', 'DtTm') === null) {
            $this->fail('missing_mandatory', $path . '/BookgDt');
        } else {
            $bookingDate = $this->dateOrDateTime($entry, 'BookgDt', $path);
        }
        $valueDate = $this->dateOrDateTime($entry, 'ValDt', $path);

        $batchCount = null;
        $details = [];
        foreach ($this->children($entry, 'NtryDtls') as $block) {
            $declared = $this->count($block, $path . '/NtryDtls', 'Btch', 'NbOfTxs');
            if ($declared !== null) {
                $batchCount = (int) $batchCount + $declared;
            }
            foreach ($this->simpleChildren($block, 'TxDtls') as $simpleDetail) {
                $detailIndex = count($details);
                $details[] = $this->detail(
                    dom_import_simplexml($simpleDetail),
                    $simpleDetail,
                    $detailIndex,
                    $currency,
                    $creditDebit,
                    $path . '/NtryDtls/TxDtls[' . $detailIndex . ']'
                );
            }
        }

        if ($unsigned === null || $creditDebit === null || $status === null || $bookingDate === null) {
            return null;
        }

        return new CanonicalEntry(
            $index,
            $this->text($entry, 'NtryRef'),
            $this->text($entry, 'AcctSvcrRef'),
            self::signed($unsigned, $creditDebit),
            $creditDebit,
            $currency,
            $status,
            in_array($this->text($entry, 'RvslInd'), self::TRUE_VALUES, true),
            $bookingDate,
            $valueDate,
            $batchCount,
            $details,
            // Tylko w pamięci, do opisu pozycji (W-7) i fasady odczytu (W1, §35); poza toArray().
            (string) $this->text($entry, 'AddtlNtryInf'),
            $this->bankTransactionCode($entry)
        );
    }

    /**
     * Status wpisu: tekst `Sts` w wersji .04, zagnieżdżony kod `Sts/Cd` (albo `Sts/Prtry`)
     * w wersji .08 (§9.4). Odczyt jest wspólny dla obu wersji, żeby ta sama treść dawała
     * ten sam model.
     */
    private function status(\DOMElement $entry): ?string
    {
        $status = $this->child($entry, 'Sts');
        if ($status === null) {
            return null;
        }
        return $this->text($status, 'Cd') ?? $this->text($status, 'Prtry')
            ?? ($status->getElementsByTagName('*')->length === 0 ? $this->text($status) : null);
    }

    private function detail(
        \DOMElement $detail,
        \SimpleXMLElement $simpleDetail,
        int $index,
        string $entryCurrency,
        ?string $entryCreditDebit,
        string $path
    ): CanonicalDetail {
        // v1 czyta tylko `TxDtls/Amt`; inne warianty kwot (`AmtDtls`) dają kwotę null (§12.2).
        $amount = null;
        $currency = $entryCurrency;
        $amountElement = $this->child($detail, 'Amt');
        $creditDebit = $this->indicator($detail, $path, false) ?? $entryCreditDebit;
        if ($amountElement !== null) {
            $currency = $this->currencyOf($amountElement, $entryCurrency);
            $unsigned = $this->amount($amountElement, $currency, $path . '/Amt');
            if ($unsigned !== null && $creditDebit !== null) {
                $amount = self::signed($unsigned, $creditDebit);
            }
        }

        // Referencja strukturalna i znacznik Swico: jedyna implementacja to RemittanceRef (§12.5).
        $keys = RemittanceRef::parseTxDtls($simpleDetail);
        // Nazwa, tytuł i rachunek kontrahenta: jedyna implementacja to EntryText (W-7, W1). Tylko
        // w pamięci (poza toArray()); BIC kontrahenta nie wchodzi do modelu.
        $text = EntryText::ofDetail($simpleDetail, (string) $creditDebit);

        return new CanonicalDetail(
            $index,
            $amount,
            $currency,
            $this->text($detail, 'Refs', 'AcctSvcrRef'),
            $this->text($detail, 'Refs', 'EndToEndId'),
            $this->text($detail, 'Refs', 'TxId'),
            $this->text($detail, 'Refs', 'UETR'),
            $keys['structured_ref'],
            $keys['structured_ref_type'],
            $keys['invoice_ref_token'],
            $text['name'],
            $text['text'],
            CounterpartyAccount::fromFile($text['iban'], $text['otherId']),
            $this->bankTransactionCode($detail)
        );
    }

    /** `BkTxCd` wpisu albo szczegółu (W2: kod rodzinny i kod własny banku); null bez bloku. */
    private function bankTransactionCode(\DOMElement $parent): ?BankTransactionCode
    {
        $code = $this->child($parent, 'BkTxCd');
        if ($code === null) {
            return null;
        }
        return BankTransactionCode::fromFile(
            $this->text($code, 'Domn', 'Cd'),
            $this->text($code, 'Domn', 'Fmly', 'Cd'),
            $this->text($code, 'Domn', 'Fmly', 'SubFmlyCd'),
            $this->text($code, 'Prtry', 'Cd'),
            $this->text($code, 'Prtry', 'Issr')
        );
    }

    /**
     * Dzieci `$parent` o nazwie `$name` jako SimpleXML w kontekście przestrzeni nazw dokumentu
     * (ten sam filtr co children(); DOM tego samego elementu daje dom_import_simplexml). RemittanceRef czyta dzieci dostępem przez właściwość,
     * który przy przestrzeni nazw z prefiksem nic nie znajduje; element wzięty przez
     * `children($namespace)` zachowuje ten kontekst w całym poddrzewie. Jedno przejście na blok.
     *
     * @return list<\SimpleXMLElement>
     */
    private function simpleChildren(\DOMElement $parent, string $name): array
    {
        $list = [];
        foreach (simplexml_import_dom($parent)->children($this->namespace)->{$name} as $child) {
            $list[] = $child;
        }
        return $list;
    }

    /** Kwota bloku z własnym `Amt` i `CdtDbtInd` (saldo, wynik netto); ze znakiem. */
    private function signedAmount(\DOMElement $block, string $fallbackCurrency, string $path): ?int
    {
        $unsigned = null;
        $amountElement = $this->child($block, 'Amt');
        if ($amountElement === null) {
            $this->fail('missing_mandatory', $path . '/Amt');
        } else {
            $unsigned = $this->amount($amountElement, $this->currencyOf($amountElement, $fallbackCurrency), $path . '/Amt');
        }
        $creditDebit = $this->indicator($block, $path, true);

        return $unsigned === null || $creditDebit === null ? null : self::signed($unsigned, $creditDebit);
    }

    /** Uznanie dodatnie, obciążenie ujemne: ta sama konwencja co w ścieżce importu. */
    private static function signed(int $unsigned, string $creditDebit): int
    {
        return $creditDebit === CanonicalEntry::DEBIT ? -$unsigned : $unsigned;
    }

    /** `CdtDbtInd` elementu: CRDT albo DBIT; brak i inna wartość nigdy nie stają się uznaniem. */
    private function indicator(\DOMElement $parent, string $path, bool $mandatory): ?string
    {
        $value = $this->text($parent, 'CdtDbtInd');
        if ($value === null) {
            if ($mandatory) {
                $this->fail('missing_mandatory', $path . '/CdtDbtInd');
            }
            return null;
        }
        if ($value !== CanonicalEntry::CREDIT && $value !== CanonicalEntry::DEBIT) {
            $this->fail('invalid_indicator', $path . '/CdtDbtInd');
            return null;
        }
        return $value;
    }

    /** Waluta z atrybutu `Ccy` kwoty, a gdy go brak, waluta nadrzędna (rachunku albo wpisu). */
    private function currencyOf(\DOMElement $amountElement, string $fallback): string
    {
        $currency = $amountElement->getAttribute('Ccy');
        return $currency === '' ? $fallback : $currency;
    }

    private function amount(\DOMElement $amountElement, string $currency, string $path): ?int
    {
        try {
            return Money::toMinor(trim($amountElement->textContent), $currency);
        } catch (\InvalidArgumentException $e) {
            $this->fail('invalid_amount', $path);
            return null;
        }
    }

    /** Data z `<blok>/Dt`, a gdy jest tylko `<blok>/DtTm`, jego część z datą (§12.2). */
    private function dateOrDateTime(\DOMElement $entry, string $block, string $path): ?string
    {
        $choice = $this->text($entry, $block, 'Dt') !== null ? 'Dt' : 'DtTm';
        return $this->dateAt($entry, $path . '/' . $block, $block, $choice);
    }

    private function dateAt(\DOMElement $parent, string $errorPath, string ...$path): ?string
    {
        $text = $this->text($parent, ...$path);
        if ($text === null) {
            return null;
        }
        $date = CalendarDate::datePart($text);
        if ($date === null) {
            $this->fail('invalid_date', $errorPath);
        }
        return $date;
    }

    private function child(\DOMElement $parent, string $name): ?\DOMElement
    {
        foreach ($parent->childNodes as $node) {
            if ($node instanceof \DOMElement && $node->localName === $name && $node->namespaceURI === $this->namespace) {
                return $node;
            }
        }
        return null;
    }

    /** @return list<\DOMElement> */
    private function children(\DOMElement $parent, string $name): array
    {
        $found = [];
        foreach ($parent->childNodes as $node) {
            if ($node instanceof \DOMElement && $node->localName === $name && $node->namespaceURI === $this->namespace) {
                $found[] = $node;
            }
        }
        return $found;
    }

    private function descend(\DOMElement $parent, string ...$path): ?\DOMElement
    {
        $current = $parent;
        foreach ($path as $name) {
            $current = $this->child($current, $name);
            if ($current === null) {
                return null;
            }
        }
        return $current;
    }

    /** Tekst elementu pod ścieżką; null, gdy elementu nie ma albo jest pusty. */
    private function text(\DOMElement $parent, string ...$path): ?string
    {
        $element = $this->descend($parent, ...$path);
        if ($element === null) {
            return null;
        }
        $text = trim($element->textContent);
        return $text === '' ? null : $text;
    }
}
