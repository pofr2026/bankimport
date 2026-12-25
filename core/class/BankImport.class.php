<?php
/* Copyright (C) 2024 Tilo Thiele <tilo.thiele@hamburg.de>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program.  If not, see <https://www.gnu.org/licenses/>.
 */

require_once DOL_DOCUMENT_ROOT.'/core/class/commonobject.class.php';
require_once DOL_DOCUMENT_ROOT.'/compta/bank/class/account.class.php';

// Pure helpers shipped with the module — required manually because Dolibarr's
// runtime does not register our composer PSR-4 autoloader.
require_once __DIR__ . '/BankLineText.php';
require_once __DIR__ . '/ImportKey.php';
require_once __DIR__ . '/StatementAccount.php';
require_once __DIR__ . '/StatementSummary.php';
require_once __DIR__ . '/StatementContinuity.php';
require_once __DIR__ . '/StoredStatements.php';
require_once __DIR__ . '/FeeSplitter.php';
require_once __DIR__ . '/EntryPlan.php';
require_once __DIR__ . '/ImportedEntries.php';
require_once __DIR__ . '/EntryRecognition.php';
require_once __DIR__ . '/IbanPseudonymizer.php';
require_once __DIR__ . '/AccountModeStore.php';
require_once __DIR__ . '/DolibarrLedger.php';
require_once __DIR__ . '/CsvRow.php';
require_once __DIR__ . '/StatementValue.php';
require_once __DIR__ . '/StatementXml.php';
require_once __DIR__ . '/ReconcileScreen.php';
require_once __DIR__ . '/Reconcile/CalendarDate.php';
require_once __DIR__ . '/Reconcile/EntryStatus.php';

use BankImport\BankLineText;
use BankImport\DolibarrLedger;
use BankImport\AccountModeStore;
use BankImport\CsvRow;
use BankImport\Reconcile\AccountModePolicy;
use BankImport\Reconcile\CalendarDate;
use BankImport\Reconcile\EntryStatus;
use BankImport\StatementValue;
use BankImport\StatementXml;
use BankImport\ReconcileScreen;
use BankImport\ImportKey;
use BankImport\StatementAccount;
use BankImport\StatementSummary;
use BankImport\StatementContinuity;
use BankImport\StoredStatements;
use BankImport\FeeSplitter;
use BankImport\EntryPlan;
use BankImport\ImportedEntries;
use BankImport\EntryRecognition;
use BankImport\IbanPseudonymizer;

/**
 * BankImport class
 */
class BankImport extends CommonObject
{
    /**
     * Maximum accepted size of an uploaded statement file, in bytes (10 MB). Single source
     * of truth for the upload guard and for what setup.php advertises, so the limit can never
     * drift between enforcement and documentation.
     */
    public const MAX_FILE_SIZE = 10 * 1024 * 1024;

    /**
     * Prefix of the language keys that explain a refused import; the suffix is the state read by
     * AccountModeStore::importState() (a mode other than import, or a problem state).
     */
    public const IMPORT_REFUSED_KEY = 'BANKIMPORT_ImportRefused_';

    /** Prefix of the language keys that explain why one entry or row of a file is not imported. */
    private const ENTRY_ERROR_KEY = 'BANKIMPORT_EntryError_';

    /**
     * Prefix of the language keys about entries the user should look at (+ EntryRecognition verdict,
     * TOO_LONG, NOT_BOOKED, OTHER_PARTY_UNREFERENCED, NO_CONTINUITY or StatementAccount problem).
     */
    private const RECOGNIZED_KEY = 'BANKIMPORT_Recognized_';

    /** Reason of note() for an entry the bank has not booked yet, next to the EntryRecognition verdicts. */
    private const NOT_BOOKED = 'not_booked';

    /** Reason of note() for OTHER_PARTY without a bank reference: the file, not the line, has the other name. */
    public const OTHER_PARTY_UNREFERENCED = 'other_party_unreferenced';

    /** Reason of note() for a statement whose balances cannot join the chain of StatementContinuity. */
    private const NO_CONTINUITY = 'no_continuity';

    /** Verdicts that mean an error of the entry; the other ones are normal or worth a notice. */
    private const RECOGNITION_ERRORS = array(EntryRecognition::CONFLICT, EntryRecognition::MISREAD, self::TOO_LONG);

    /** Verdicts on an entry whose lines are in the account. */
    private const IMPORTED = array(EntryRecognition::DUPLICATE, EntryRecognition::OTHER_SETTING);

    /** Verdict on a new entry with a value the bank line cannot hold. */
    public const TOO_LONG = 'too_long';

    /** Characters the columns of llx_bank hold: num_chq and num_releve; banque. */
    private const MAX_REFERENCE_LENGTH = 50;
    private const MAX_BANK_LENGTH = 255;

    /** StatementValue code of a camt entry => suffix of its ENTRY_ERROR_KEY. */
    private const CAMT_VALUE_ERRORS = array(
        StatementValue::INVALID_AMOUNT => 'camt_amount',
        StatementValue::INVALID_DIRECTION => 'camt_direction',
    );

    /**
     * @var DoliDB Database handler.
     */
    public $db;

    /**
     * @var string Error code (or message)
     */
    public $error = '';

    /**
     * @var string[] Error codes (or messages)
     */
    public $errors = array();

    /**
     * @var int Bank account ID
     */
    public $accountid;

    /** Encodings of a CSV file offered on the import page. */
    public const CSV_ENCODINGS = array('ISO-8859-1', 'UTF-8');

    /**
     * @var string Chosen encoding of a CSV file (see CsvRow::encodingOf())
     */
    public $encoding;

    /**
     * @var bool|null Per-import override for fee splitting. null means "not set" → fall back
     *                to the BANKIMPORT_SPLIT_FEES global. The preview screen sets this so a
     *                user can toggle splitting for one import without changing the global.
     */
    private $splitFees = null;

    /**
     * @var array<int, string> Account id => state from AccountModeStore::read(), read once per
     *                         object (one request) and account, never per entry (2A-8).
     */
    private $modeByAccount = array();

    /** @var array<int, array<int, ImportedEntries>> by account id and by being read under the lock, see importedEntries() */
    private $importedEntries = array();

    /**
     * @var array CSV field mapping
     */
    public $fieldMapping = array(
        'account' => 0,
        'booking_date' => 1,
        'value_date' => 2,
        'payment_purpose' => 4,
        'creditor_id' => 5,
        'mandate_reference' => 6,
        'collector_reference' => 8,
        'counterparty_name' => 11,
        'counterparty_iban' => 12,
        'counterparty_bic' => 13,
        'amount' => 14,
        'currency' => 15,
        'info' => 16
    );

    /**
     * Constructor
     *
     * @param DoliDB $db Database handler
     */
    public function __construct($db)
    {
        $this->db = $db;
    }

    /**
     * Set account ID
     *
     * @param int $accountid Bank account ID
     * @return void
     */
    public function setAccountId($accountid)
    {
        $this->accountid = (int) $accountid;
    }

    /**
     * Set encoding
     *
     * @param string $encoding File encoding
     * @return void
     */
    public function setEncoding($encoding)
    {
        $this->encoding = $encoding;
    }

    /**
     * Override fee splitting for this import (preview checkbox). Pass null to revert to the
     * BANKIMPORT_SPLIT_FEES global default.
     *
     * @param bool|null $on
     * @return void
     */
    public function setSplitFees($on)
    {
        $this->splitFees = ($on === null) ? null : (bool) $on;
    }

    /**
     * Resolve whether fee splitting is active: the per-import override if set, else the global.
     *
     * @return bool
     */
    private function splitFeesEnabled()
    {
        if ($this->splitFees !== null) {
            return $this->splitFees;
        }
        return (bool) getDolGlobalInt('BANKIMPORT_SPLIT_FEES', 0);
    }

    /**
     * Human-readable form of the upload limit (e.g. "10 MB"). Centralises the byte->MB conversion
     * and the unit label so every user-facing mention — the upload error, the setup page and the
     * import help — derives from MAX_FILE_SIZE and stays spelled identically.
     *
     * @return string
     */
    public static function maxFileSizeLabel()
    {
        return (self::MAX_FILE_SIZE / 1024 / 1024) . ' MB';
    }

    /**
     * Validate uploaded file
     *
     * @param array $file $_FILES array element
     * @return bool True if valid, false otherwise
     */
    public function validateFile($file)
    {
        if (!isset($file['tmp_name']) || empty($file['tmp_name'])) {
            $this->error = 'No file uploaded';
            return false;
        }

        if (!is_uploaded_file($file['tmp_name'])) {
            $this->error = 'Invalid file upload';
            return false;
        }

        if ($file['size'] > self::MAX_FILE_SIZE) {
            $this->error = 'File too large (max ' . self::maxFileSizeLabel() . ')';
            return false;
        }

        $allowedTypes = array('text/csv', 'text/plain', 'application/csv', 'text/xml', 'application/xml');
        if (!in_array($file['type'], $allowedTypes) && !preg_match('/\.(csv|xml)$/i', $file['name'])) {
            $this->error = 'Invalid file type (CSV or XML required)';
            return false;
        }

        return true;
    }

    /**
     * Whether a bank account with this id exists in the current entity. Used to validate the chosen
     * account on BOTH the preview-upload step and the commit step (the id rides in a hidden field
     * between them). An account of another entity does not exist for this request (UZG-05, G2A-6):
     * the same lookup as the mode store, AccountModeStore::visibleEntity().
     *
     * @param int $accountid
     * @return bool
     */
    public function accountExists($accountid)
    {
        return is_int((new AccountModeStore($this->db))->visibleEntity((int) $accountid));
    }

    /**
     * Why the configured account may not be imported into, or null when it may
     * (docs/specs/tryb-uzgadniaj.md §4.2). Only an account of the current entity in mode `import`
     * may, unless it is closed; `unset`, `reconcile`, an account out of reach and an unreadable mode all refuse
     * (fail-closed: every state that is not `import` is refused by AccountModePolicy).
     *
     * The single implementation behind all three points of the block: writePlan() (the real guard,
     * in front of the only Account::addline), processFile() and import.php (shortcuts).
     *
     * @return string|null translated refusal
     */
    public function importRefusal()
    {
        global $langs;

        $accountId = (int) $this->accountid;
        if (!isset($this->modeByAccount[$accountId])) {
            $this->modeByAccount[$accountId] = (new AccountModeStore($this->db))->importState($accountId);
        }
        $state = $this->modeByAccount[$accountId];
        if (AccountModePolicy::allowsWrite($state)) {
            return null;
        }
        $langs->load('bankimport@bankimport');
        return $langs->trans(self::IMPORT_REFUSED_KEY . $state);
    }

    /**
     * Process a bank statement file (CSV camt.052 v8 or XML camt.053).
     * The format is detected automatically.
     *
     * @param string $filename File path
     * @return array success and skipped (already imported) count, errors and notices (texts); for camt
     *               also verification and continuity
     */
    public function processFile($filename)
    {
        $result = array(
            'success' => 0,
            'errors' => array(),
            'skipped' => 0,
            'notices' => array()
        );

        // Validate account ID is set
        if (empty($this->accountid) || $this->accountid <= 0) {
            $this->error = 'No valid bank account selected';
            $result['errors'][] = 'No valid bank account selected';
            return $result;
        }

        // Block before the file is even parsed (§4.2 point 2).
        $refusal = $this->importRefusal();
        if ($refusal !== null) {
            $this->error = $refusal;
            $result['errors'][] = $refusal;
            return $result;
        }

        // Once for the file, before the balances of its statements would be written into it.
        if ($this->insideTransaction()) {
            $this->error = $this->entryErrorText('open_transaction');
            $result['errors'][] = $this->error;
            return $result;
        }

        if ($this->detectFormat($filename) === 'xml') {
            return $this->processFileXml($filename, $result);
        }
        return $this->processFileCsv($filename, $result);
    }

    /**
     * Detect file format by sniffing the first bytes.
     *
     * @param string $filename File path
     * @return string 'xml' or 'csv'
     */
    private function detectFormat($filename)
    {
        $fp = @fopen($filename, 'r');
        if (!$fp) return 'csv';
        $head = fread($fp, 512);
        fclose($fp);
        $head = ltrim($head, "\xEF\xBB\xBF \t\n\r");
        if (strncmp($head, '<?xml', 5) === 0 || strncmp($head, '<Document', 9) === 0) {
            return 'xml';
        }
        return 'csv';
    }

    /**
     * Process a CSV file (camt.052 v8 export, e.g. Haspa).
     *
     * @param string $filename File path
     * @param array $result Accumulator
     * @return array Result array
     */
    private function processFileCsv($filename, $result)
    {
        $handle = fopen($filename, 'r');
        if (!$handle) {
            $this->error = 'Could not open file';
            $result['errors'][] = $this->error;
            return $result;
        }

        $encoding = $this->csvEncoding($filename);
        if ($encoding === null) {
            fclose($handle);
            $this->error = $this->entryErrorText('csv_encoding');
            $result['errors'][] = $this->error;
            return $result;
        }

        $row = 0;
        $recognition = new EntryRecognition();
        $noted = array();
        while (($data = CsvRow::read($handle)) !== FALSE) {
            $row++;
            if ($row == 1) continue; // Skip header

            $raw = $data;
            $data = CsvRow::toUtf8($raw, $encoding);

            if ($this->isCsvRowNotBooked($data)) {
                $this->noteNotBooked($noted, $this->validateRow($data, $row) ? $this->planCsvRowData($data, $raw) : array(), $row);
                continue;
            }

            // Validate data
            if (!$this->validateRow($data, $row)) {
                $result['errors'][] = "Row $row: " . $this->error;
                continue;
            }

            // Process row
            $this->countResult($result, $noted, $this->processRow($data, $raw, $recognition), 'Row', $row);
        }

        fclose($handle);
        return $this->withNotedTexts($result, $noted);
    }

    /**
     * Dry-run: parse a statement file and return the line(s) that WOULD be written, each marked
     * with its EntryRecognition verdict (per target account), WITHOUT touching the database. The preview UI
     * renders this so a wrong account or wrong file is caught before anything is committed. It
     * uses the same loaders and the same EntryPlan as the real import, so preview == commit.
     *
     * Fee splitting follows $this->splitFeesEnabled() — set it via setSplitFees() beforehand
     * (the same single source the real import uses).
     *
     * An error stops the whole file on the import page. A conflict does not: the other entries can be
     * imported, and the entry itself is an error of the import too.
     *
     * @param string $filename
     * @return array{rows: array, new: int, duplicate: int, split: int, errors: array, conflicts: array, notices: array}
     */
    public function buildPreview($filename)
    {
        $preview = array('rows' => array(), 'new' => 0, 'duplicate' => 0, 'split' => 0, 'errors' => array(),
            'conflicts' => array(), 'notices' => array());

        if (empty($this->accountid) || $this->accountid <= 0) {
            $preview['errors'][] = 'No valid bank account selected';
            return $preview;
        }

        // A later entry of the file meets here the lines planned for the earlier ones, as in the commit,
        // where they are written by then. Keeps preview == commit.
        $recognition = new EntryRecognition();
        $noted = array();
        // The chosen account; when it cannot be read, the import refuses for that reason itself.
        $assigned = DolibarrLedger::assigned($this->db, (int) $this->accountid);
        $account = is_array($assigned) ? $assigned['account'] : null;

        if ($this->detectFormat($filename) === 'xml') {
            $error = '';
            $xml = $this->loadXml($filename, $error);
            if ($xml === null) {
                $preview['errors'][] = $error;
                return $preview;
            }

            $this->expectEntries($recognition, $xml);
            $idx = 0;
            foreach ($xml->BkToCstmrStmt->Stmt as $stmt) {
                foreach ($stmt->Ntry as $ntry) {
                    $idx++;
                    if (EntryStatus::isNotBooked($ntry)) {
                        $this->noteNotBooked($noted, $this->planXmlNtry($ntry), $idx);
                        continue;
                    }
                    if ($account !== null) {
                        $this->noteProblem($noted, StatementAccount::problemOfEntry($stmt, $ntry, $account), $idx);
                    }
                    $planned = $this->planXmlNtry($ntry);
                    if (isset($planned['error'])) {
                        $preview['errors'][] = "Entry $idx: " . $planned['error'];
                        continue;
                    }
                    $this->appendPreviewRows($preview, $noted, $planned['plan'], (string) $stmt->Id, $recognition, 'Entry', $idx);
                }
            }
            if ($idx === 0) {
                $preview['errors'][] = 'No transactions (Ntry) found in XML';
            }
        } else {
            $handle = fopen($filename, 'r');
            if (!$handle) {
                $preview['errors'][] = 'Could not open file';
                return $preview;
            }
            $encoding = $this->csvEncoding($filename);
            if ($encoding === null) {
                fclose($handle);
                $preview['errors'][] = $this->entryErrorText('csv_encoding');
                return $preview;
            }
            $row = 0;
            while (($data = CsvRow::read($handle)) !== FALSE) {
                $row++;
                if ($row == 1) continue; // header
                $raw = $data;
                $data = CsvRow::toUtf8($raw, $encoding);
                if ($this->isCsvRowNotBooked($data)) {
                    $this->noteNotBooked($noted, $this->validateRow($data, $row) ? $this->planCsvRowData($data, $raw) : array(), $row);
                    continue;
                }
                if (!$this->validateRow($data, $row)) {
                    $preview['errors'][] = "Row $row: " . $this->error;
                    continue;
                }
                if ($account !== null) {
                    $this->noteProblem($noted, StatementAccount::problem((string) $data[$this->fieldMapping['account']],
                        (string) ($data[$this->fieldMapping['currency']] ?? ''), $account), $row);
                }
                $planned = $this->planCsvRowData($data, $raw);
                if (isset($planned['error'])) {
                    $preview['errors'][] = "Row $row: " . $planned['error'];
                    continue;
                }
                $this->appendPreviewRows($preview, $noted, $planned['plan'], '', $recognition, 'Row', $row);
            }
            fclose($handle);
        }

        ['errors' => $preview['conflicts'], 'notices' => $preview['notices']] = $this->notedTexts($noted);
        return $preview;
    }

    /**
     * Append a plan's line(s) to the preview accumulator, tagging each with the verdict about the
     * entry: the same EntryRecognition the commit asks, on the lines in the database and those this
     * file will have written by then.
     *
     * @param array       $preview Accumulator (by reference).
     * @param array       $noted   Entries worth a notice, see note() (by reference).
     * @param array       $plan    A plan of planXmlNtry() or planCsvRowData().
     * @param string      $numReleve statement id; '' when the file has none
     * @param EntryRecognition $recognition of this run.
     * @param string      $unit    'Entry' or 'Row', with $number the place in the file.
     * @param int         $number
     * @return void
     */
    private function appendPreviewRows(&$preview, &$noted, $plan, $numReleve, EntryRecognition $recognition, $unit, $number)
    {
        $stored = $this->importedEntries(false)->linesOf($plan);
        if ($stored === null) {
            $preview['errors'][] = "$unit $number: " . $this->entryErrorText('database');
            return;
        }
        $found = $this->judge($recognition, $plan, $stored, $numReleve);
        $isNew = ($found['verdict'] === EntryRecognition::NEW);
        if ($isNew) {
            $recognition->planned($plan);
        }
        $this->note($noted, $found, $number);

        if ($plan['is_split']) {
            $preview['split']++;
        }
        foreach ($plan['lines'] as $line) {
            $preview['rows'][] = array(
                'dateo'    => $plan['dateo'],
                'owner'    => BankLineText::name($plan['owner_other']),
                'label'    => BankLineText::title($line['label']),
                'amount'   => $line['amount'],
                'status'   => $found['reason'] ?? $found['verdict'],
                'is_fee'   => $line['is_fee'],
                'is_split' => $plan['is_split'],
            );
            // The summary of the page: lines to be written, lines left alone.
            $preview[$isNew ? 'new' : 'duplicate']++;
        }
    }

    /**
     * Adds the outcome of one entry to the result of processFile().
     *
     * @param array             $result  Accumulator (by reference).
     * @param array             $noted   Entries worth a notice, see note() (by reference).
     * @param true|array|string $outcome of writePlan(), or the error of the planner
     * @param string            $unit    'Entry' or 'Row', with $number the place in the file.
     * @param int               $number
     * @return void
     */
    private function countResult(&$result, &$noted, $outcome, $unit, $number)
    {
        if ($outcome === true) {
            $result['success']++;
        } elseif (is_string($outcome)) {
            $result['errors'][] = "$unit $number: " . $outcome;
        } else {
            $result['skipped'] += (int) in_array($outcome['verdict'], self::IMPORTED, true);
            $this->note($noted, $outcome, $number);
        }
    }

    /**
     * Collects the entries that are left alone for a reason the user should know: one text per reason
     * with all their places, not one per entry.
     *
     * @param array<string, list<string>> $noted  suffix of RECOGNIZED_KEY => places (by reference)
     * @param array                       $found  see judge()
     * @param int                         $number place in the file
     * @return void
     */
    private function note(&$noted, $found, $number)
    {
        if (in_array($found['verdict'], array(EntryRecognition::REPEATED, self::TOO_LONG), true)) {
            $noted[$found['verdict']][] = (string) $number;
        } elseif (!in_array($found['verdict'], array(EntryRecognition::NEW, EntryRecognition::DUPLICATE), true)) {
            $lines = array($this->lineText($found['line']));
            if ($found['verdict'] === EntryRecognition::MISREAD && $found['fee_line'] !== 0) {
                $lines[] = $this->lineText($found['fee_line'], true);
            }
            $noted[$found['reason'] ?? $found['verdict']][] = $number . ' (' . ($found['details'] ?? implode(', ', $lines)) . ')';
        }
    }

    /**
     * @param array<string, list<string>> $noted   see note()
     * @param string|null                 $problem suffix of RECOGNIZED_KEY; null: nothing to note
     * @param int                         $number  place in the file
     * @return void
     */
    private function noteProblem(&$noted, $problem, $number)
    {
        if ($problem !== null) {
            $noted[$problem][] = (string) $number;
        }
    }

    /**
     * Notes an entry the bank has not booked yet, with the line that already stands for it: an earlier
     * version imported such entries too.
     *
     * @param array<string, list<string>> $noted   see note()
     * @param array                       $planned result of planXmlNtry() or planCsvRowData(); no plan: no line
     * @param int                         $number  place in the file
     * @return void
     */
    private function noteNotBooked(&$noted, $planned, $number)
    {
        $stored = isset($planned['plan']) ? $this->importedEntries(false)->linesOf($planned['plan']) : null;
        // Judged on its own: it must not take the line of a booked entry of the file.
        $found = $stored ? (new EntryRecognition())->judge($planned['plan'], $stored) : null;
        // The text advises to delete the line: a whole one that only the other setting for fees explains may be of another entry.
        $isStored = $found !== null && ($found['verdict'] === EntryRecognition::DUPLICATE
            || ($found['verdict'] === EntryRecognition::OTHER_SETTING && $found['fee_line'] !== 0));
        $noted[self::NOT_BOOKED][] = $number . ($isStored ? ' (' . $this->lineText($found['line']) . ')' : '');
    }

    /**
     * Texts about the noted entries: errors for those that need the user, notices for the other ones.
     *
     * @param array<string, list<string>> $noted see note(), also the other suffixes of RECOGNIZED_KEY
     * @return array{errors: list<string>, notices: list<string>}
     */
    private function notedTexts($noted)
    {
        global $langs;
        $langs->load('bankimport@bankimport');
        $texts = array('errors' => array(), 'notices' => array());
        foreach ($noted as $verdict => $places) {
            $kind = in_array($verdict, self::RECOGNITION_ERRORS, true) ? 'errors' : 'notices';
            // Plain text, as it may quote the file: the page escapes it once.
            $texts[$kind][] = $langs->transnoentities(self::RECOGNIZED_KEY . $verdict, count($places), implode(', ', $places));
        }
        return $texts;
    }

    /**
     * @param array                       $result accumulator of processFile()
     * @param array<string, list<string>> $noted  see note()
     * @return array
     */
    private function withNotedTexts($result, $noted)
    {
        return array_merge_recursive($result, $this->notedTexts($noted));
    }

    /**
     * @param int  $id    rowid of a bank line; below 0: a line this file will write
     * @param bool $isFee whether it is the fee line of the one named before
     * @return string
     */
    private function lineText($id, $isFee = false)
    {
        global $langs;
        $langs->load('bankimport@bankimport');
        return $id > 0 ? $langs->transnoentities(self::RECOGNIZED_KEY . 'line', $id) : $langs->transnoentities(self::RECOGNIZED_KEY . ($isFee ? 'earlier_fee' : 'earlier'));
    }

    /**
     * Process an XML file in CAMT.053 format (e.g. Revolut Business statement).
     *
     * @param string $filename File path
     * @param array $result Accumulator
     * @return array Result array
     */
    private function processFileXml($filename, $result)
    {
        $error = '';
        $xml = $this->loadXml($filename, $error);
        if ($xml === null) {
            $this->error = $error;
            $result['errors'][] = $error;
            return $result;
        }

        $idx = 0;
        $recognition = new EntryRecognition();
        $this->expectEntries($recognition, $xml);
        $noted = array();
        $recognized = $dataOfLines = array();
        foreach ($xml->BkToCstmrStmt->Stmt as $stmt) {
            $linesBefore = $data = array();
            // <Stmt><Id> scopes every line of this statement via num_releve, so
            // post-import verification can aggregate exactly the rows we wrote.
            $numReleve = (string) $stmt->Id;
            foreach ($stmt->Ntry as $ntry) {
                $idx++;
                if (EntryStatus::isNotBooked($ntry)) {
                    $this->noteNotBooked($noted, $this->planXmlNtry($ntry), $idx);
                    continue;
                }
                $outcome = $this->processXmlEntry($ntry, $recognition, $numReleve);
                $this->countResult($result, $noted, $outcome, 'Entry', $idx);
                if (!is_string($outcome)) {
                    $data[$recognition->data()] = true;
                }
                if (is_array($outcome) && in_array($outcome['verdict'], array(...self::IMPORTED, EntryRecognition::BY_HAND), true)) {
                    // The bank's reference on a line wins over a number typed by a person.
                    $linesBefore[$outcome['line']] = ($linesBefore[$outcome['line']] ?? false) || $outcome['verdict'] !== EntryRecognition::BY_HAND;
                    $linesBefore[$outcome['fee_line']] = true;
                    $dataOfLines[$outcome['line']][$recognition->data()] = $dataOfLines[$outcome['fee_line']][$recognition->data()] = true;
                }
            }
            $recognized[] = array('lines' => $linesBefore, 'data' => $data);
        }

        if ($idx === 0) {
            $result['errors'][] = 'No transactions (Ntry) found in XML';
            return $result;
        }

        // Parse the verification-relevant blocks once and feed both consumers:
        // per-statement verification and cross-statement continuity both work off
        // the same StatementSummary::parse() output, so there is no reason to walk
        // the document twice.
        $parsedStatements = StatementSummary::parse($xml);
        foreach ($parsedStatements as $i => $stmt) {
            $this->noteProblem($noted, self::isContinuityLink($stmt) ? null : self::NO_CONTINUITY, $i + 1);
        }
        $result = $this->withNotedTexts($result, $noted);

        // Post-import verification: compare the bank's own summary blocks
        // (<Bal>/<TxsSummry>) against what actually landed in llx_bank.
        $result['verification'] = $this->verifyImport($parsedStatements, $recognized, $dataOfLines);

        // Cross-statement continuity: persist this file's declared opening/closing
        // balances, then re-check the whole stored chain for a break that would
        // betray a statement file the user never imported (CLBD_N != OPBD_(N+1)).
        $result['continuity'] = $this->checkContinuity($parsedStatements);

        return $result;
    }

    /**
     * Load + validate a CAMT.053 file into a namespace-stripped SimpleXMLElement, or return null
     * with $error set. Shared by the real import and the dry-run preview so both parse identically.
     *
     * @param string $filename
     * @param string $error Out-param: human-readable failure reason when null is returned.
     * @return \SimpleXMLElement|null
     */
    private function loadXml($filename, &$error)
    {
        $content = @file_get_contents($filename);
        if ($content === false) {
            $error = 'Could not read XML file';
            return null;
        }
        $refusal = StatementXml::refusal($content);
        if ($refusal !== null) {
            $error = $this->unreadableFileText($refusal);
            return null;
        }

        // Strip the default namespace declaration (XML allows both quotes and spaces around the equals sign),
        // so SimpleXML element access works without prefixes.
        $content = preg_replace('/(\s)xmlns\s*=\s*(?:"[^"]+"|\'[^\']+\')/', '$1', $content, 1);

        $prevUseErrors = libxml_use_internal_errors(true);
        libxml_clear_errors();
        // LIBXML_NONET forbids any network access during parsing. libxml >= 2.9 already
        // disables external-entity expansion by default, so this is defense-in-depth for an
        // uploaded, attacker-influenced file rather than a fix for an active hole.
        $xml = simplexml_load_string($content, 'SimpleXMLElement', LIBXML_NONET);
        $line = libxml_get_errors()[0]->line ?? 0;
        libxml_clear_errors();
        libxml_use_internal_errors($prevUseErrors);
        if ($xml === false) {
            $error = $this->unreadableFileText('not_well_formed', $line);
            return null;
        }

        if (!isset($xml->BkToCstmrStmt)) {
            $error = 'Not a CAMT bank statement (missing BkToCstmrStmt)';
            return null;
        }

        return $xml;
    }

    /**
     * Run statement verification for every <Stmt> in the parsed document and
     * return a flat list of check-result records (see StatementSummary::verify).
     *
     * This is the thin Dolibarr-coupled glue around the pure StatementSummary
     * pipeline: parse() the expectation from XML, read the actuals back out of
     * llx_bank scoped by num_releve, run the verificationPrecondition() gate
     * (which short-circuits DB errors / unscopable statements into a
     * single 'error'/'skipped' record), then aggregate() + verify() each Stmt
     * whose preconditions are sound.
     *
     * @param array<int, array<string, mixed>> $parsedStatements StatementSummary::parse() output (one element per <Stmt>)
     * @param list<array{lines: array<int, bool>, data: array<int, true>}> $recognized per <Stmt>, the lines its entries were recognized as and the data (EntryRecognition::data()) of its entries, see readImportedRows()
     * @param array<int, array<int, true>> $dataOfLines by rowid of a recognized line, the data of the entries it was recognized as
     * @return array<int, array<string, mixed>> Flat list of check-result records across all stmts
     */
    private function verifyImport($parsedStatements, $recognized, $dataOfLines)
    {
        $checks = array();
        foreach ($parsedStatements as $i => $expectedStmt) {
            // Compared as stored: the lines carry the reference and the statement id without markup.
            $expectedStmt = StatementSummary::withReferences($expectedStmt, [BankLineText::class, 'reference']);
            $numReleve = BankLineText::reference((string) $expectedStmt['id']);
            $scopeEmpty = ($numReleve === '');

            // Read the actuals back — but only when the statement is scopable.
            // An empty num_releve (statement without <Id>) would run
            // WHERE num_releve = '' and scan/aggregate unrelated legacy rows,
            // only for the gate below to discard the result as 'skipped'. Skip
            // the query and feed the gate an empty read instead.
            $read = $scopeEmpty
                ? array('query_failed' => false, 'rows' => array())
                : $this->readImportedRows((string) $expectedStmt['id'], $recognized[$i]['lines'], $recognized[$i]['data'], $dataOfLines);

            // Gate before verify(): a DB error or an unscopable statement (empty
            // <Id>) would both collapse into a
            // misleading per-entry "missing" storm if fed straight into
            // verify(). The pure precondition turns each into one honest
            // 'error'/'skipped' disposition instead (reviewer findings #1/#2/#4).
            $disposition = StatementSummary::verificationPrecondition($numReleve, $read['query_failed'], $scopeEmpty);
            if ($disposition !== null) {
                $checks[] = $disposition;
                continue;
            }

            $actual = StatementSummary::aggregate($read['rows']);
            foreach (StatementSummary::verify($expectedStmt, $actual) as $record) {
                $checks[] = $record;
            }
        }
        return $checks;
    }

    /**
     * Read back the llx_bank rows we stored for one statement, projected into
     * the minimal shape StatementSummary::aggregate() consumes, alongside the
     * query outcome so the caller can distinguish a genuine empty result from a
     * failed query. The previous version swallowed query failures (if ($resql)
     * with no else), so a DB error silently became zero rows and verify()
     * misreported it as "every expected entry is missing" (reviewer finding #1).
     *
     * On query failure the concrete DBMS error is logged via dol_syslog() for
     * the operator; it is deliberately NOT returned for display, so the
     * user-facing 'error' disposition stays generic and does not leak SQL or
     * schema structure to anyone holding the bankimport->import right.
     *
     * Scoping is by num_releve = <Stmt><Id> on the configured account, as BankLineText stores it or,
     * for lines imported before, as the file gives it, plus the
     * lines that entries of this statement were recognized as: an overlapping
     * export wrote them under its own <Id>, and a reconciliation in Dolibarr
     * puts its own number there. The
     * per-entry handle is num_chq, where the import writes the CAMT.053
     * AcctSvcrRef (AGG-2); rows without it (none for Revolut), also those of the
     * placeholder "0", for which Dolibarr stores no number, project to a
     * null ref and land in aggregate()'s unaddressable bucket. The fee line of such
     * an entry is written right after its main line and is added to the row before it.
     * With its main line deleted that is another entry: the sums still do not match.
     *
     * @param string $statementId The <Stmt><Id> of the file
     * @param array<int, bool> $recognized rowid of the recognized lines => whether its number is a reference; false:
     *                                     entered by hand for an entry without one
     * @param array<int, true> $data        the data of the entries of this statement
     * @param array<int, array<int, true>> $dataOfLines by rowid, the data of the entries of the file a line was
     *                                     recognized as: without any of this statement it counts in the other one only
     * @return array{query_failed: bool, rows: list<array{ref: ?string, amount: float}>}
     */
    private function readImportedRows($statementId, $recognized, $data, $dataOfLines)
    {
        $rows = array();
        $sql = "SELECT rowid, amount, num_chq, import_key FROM " . MAIN_DB_PREFIX . "bank"
            . " WHERE fk_account = " . ((int) $this->accountid)
            . " AND (num_releve IN ('" . $this->db->escape($statementId) . "', '" . $this->db->escape(BankLineText::reference($statementId)) . "')"
            . ($recognized === array() ? '' : ' OR rowid IN (' . implode(', ', array_keys($recognized)) . ')') . ')'
            . ' ORDER BY rowid';
        $resql = $this->db->query($sql);
        if (!$resql) {
            // Surface the failure as query_failed (verify() would otherwise read
            // zero rows as "every expected entry is missing"); log the concrete
            // DBMS error for the operator rather than showing it to the user.
            dol_syslog(__CLASS__ . '::readImportedRows ' . $this->db->lasterror(), LOG_ERR);
            return array('query_failed' => true, 'rows' => $rows);
        }
        $feeKey = EntryRecognition::placeholderFeeKey();
        while ($obj = $this->db->fetch_object($resql)) {
            $dataOfLine = $dataOfLines[(int) $obj->rowid] ?? array();
            if ($dataOfLine !== array() && array_intersect_key($dataOfLine, $data) === array()) {
                continue;
            }
            $ref = ($recognized[(int) $obj->rowid] ?? true) ? BankLineText::reference((string) $obj->num_chq) : '';
            $last = count($rows) - 1;
            if ($obj->import_key === $feeKey && $last >= 0 && $rows[$last]['ref'] === null) {
                $rows[$last]['amount'] += (float) $obj->amount;
                continue;
            }
            $rows[] = array('ref' => ImportKey::isReference($ref) ? $ref : null, 'amount' => (float) $obj->amount);
        }
        return array('query_failed' => false, 'rows' => $rows);
    }

    /**
     * Persist the imported file's per-statement declared balances, then re-run
     * the cross-statement continuity check over the WHOLE stored chain.
     *
     * Continuity is checked against the persisted history, not merely the
     * statements inside the file being imported: the defect we are hunting is a
     * gap between a file imported now and one imported weeks earlier, so the
     * stored chain is the only place that gap is visible. The parsed statements
     * carry per-Stmt OPBD/CLBD/currency/seq; we upsert each, then read every
     * statement stored for this account back and hand the chain to the pure
     * StatementContinuity::check().
     *
     * @param array<int, array<string, mixed>> $parsedStatements StatementSummary::parse() output (one element per <Stmt>)
     * @return array<int, array<string, mixed>> Continuity gap records (empty when the chain is intact)
     */
    private function checkContinuity($parsedStatements)
    {
        foreach ($parsedStatements as $stmt) {
            $this->persistStatementBalances($stmt);
        }
        return StatementContinuity::check($this->readStoredStatements());
    }

    /**
     * Upsert one statement's declared opening/closing balances into
     * llx_bankimport_statement, keyed by (fk_account, currency, electronic_seq_nb).
     *
     * Idempotent via delete-then-insert on the unique key, so re-importing the
     * same statement file refreshes the row instead of duplicating it. The
     * delete-then-insert pair (rather than INSERT ... ON DUPLICATE KEY UPDATE) is
     * used deliberately so the SQL stays portable across the DB drivers Dolibarr
     * supports.
     *
     * A statement that is no link of the chain (isContinuityLink()) contributes
     * nothing to the check and must not pollute the table with an unorderable
     * row; processFileXml() tells the user.
     *
     * @param array<string, mixed> $stmt One element of StatementSummary::parse()
     * @return void
     */
    private function persistStatementBalances($stmt)
    {
        if (!self::isContinuityLink($stmt)) {
            return;
        }
        $seq = (string) $stmt['electronic_seq_nb'];
        $currency = (string) $stmt['currency'];

        $table = MAIN_DB_PREFIX . StoredStatements::TABLE;
        $accountId = (int) $this->accountid;

        // Wrap the delete-then-insert in a transaction so the refresh is atomic:
        // without it, an INSERT that fails after a successful DELETE would lose the
        // statement's previously stored balances and tear a hole in the very chain
        // this method exists to protect. On any failure we roll back and leave the
        // prior row untouched. The lock of the account keeps two imports from deadlocking
        // on the gap both would lock with a DELETE that finds nothing.
        if (!$this->db->begin() || !$this->importedEntries(true)->lock()) {
            $this->undoTransaction();
            return;
        }

        $del = "DELETE FROM " . $table
            . " WHERE fk_account = " . $accountId
            . " AND currency = '" . $this->db->escape($currency) . "'"
            . " AND electronic_seq_nb = '" . $this->db->escape($seq) . "'";
        if (!$this->db->query($del)) {
            dol_syslog(__CLASS__ . '::persistStatementBalances delete ' . $this->db->lasterror(), LOG_ERR);
            $this->undoTransaction();
            return;
        }

        // number_format with an explicit '.' decimal separator and 8 fractional
        // digits matches the double(24,8) column exactly; a (string) cast could
        // emit exponent notation (1.0E-5) or a different precision.
        $sql = "INSERT INTO " . $table
            . " (fk_account, electronic_seq_nb, num_releve, currency, opbd, clbd, date_import) VALUES ("
            . $accountId . ", "
            . "'" . $this->db->escape($seq) . "', "
            . "'" . $this->db->escape((string) ($stmt['id'] ?? '')) . "', "
            . "'" . $this->db->escape($currency) . "', "
            . number_format((float) $stmt['opbd'], 8, '.', '') . ", "
            . number_format((float) $stmt['clbd'], 8, '.', '') . ", "
            . "'" . $this->db->idate(dol_now()) . "')";
        if (!$this->db->query($sql)) {
            dol_syslog(__CLASS__ . '::persistStatementBalances insert ' . $this->db->lasterror(), LOG_ERR);
            $this->undoTransaction();
            return;
        }

        if (!$this->db->commit()) {
            dol_syslog(__CLASS__ . '::persistStatementBalances commit ' . $this->db->lasterror(), LOG_ERR);
            $this->undoTransaction();
        }
    }

    /**
     * Whether a statement can be checked for continuity: it needs a sequence number to order the chain,
     * a currency to scope it, and both balances to compare.
     *
     * @param array<string, mixed> $stmt One element of StatementSummary::parse()
     * @return bool
     */
    private static function isContinuityLink($stmt)
    {
        return $stmt['electronic_seq_nb'] !== '' && $stmt['currency'] !== '' && $stmt['opbd'] !== null && $stmt['clbd'] !== null;
    }

    /**
     * Read every persisted statement for the configured account (StoredStatements),
     * projected into the shape StatementContinuity::check() consumes; a failed read
     * is logged there and gives no rows, as before.
     *
     * @return list<array{seq: string, currency: string, opbd: float, clbd: float, id: string}>
     */
    private function readStoredStatements()
    {
        return StoredStatements::read($this->db, (int) $this->accountid) ?? array();
    }

    /** Tells the recognition what the file holds. Planned again later: the plans of a large file would fill the memory. */
    private function expectEntries(EntryRecognition $recognition, \SimpleXMLElement $xml): void
    {
        foreach ($xml->BkToCstmrStmt->Stmt as $stmt) {
            foreach ($stmt->Ntry as $ntry) {
                $planned = EntryStatus::isNotBooked($ntry) ? array() : $this->planXmlNtry($ntry);
                if (isset($planned['plan'])) {
                    $recognition->expect($planned['plan']);
                }
            }
        }
    }

    /**
     * Process a single CAMT.053 <Ntry> element.
     *
     * @param SimpleXMLElement $ntry Entry node
     * @param EntryRecognition $recognition of this run
     * @param string $numReleve Statement id (<Stmt><Id>) stored as num_releve for verification scoping
     * @return true|array|string see writePlan(); also the error of the planner
     */
    private function processXmlEntry($ntry, EntryRecognition $recognition, $numReleve = '')
    {
        $planned = $this->planXmlNtry($ntry);
        if (isset($planned['error'])) {
            return $planned['error'];
        }
        return $this->writePlan($planned['plan'], $numReleve, $recognition);
    }

    /**
     * Date-parse one <Ntry> and turn it into a plan (no DB write). Returns ['plan' => array] on
     * success or ['error' => string]. Shared by the real import and the dry-run preview, so the
     * lines shown in the preview are exactly the lines the commit will write. Fee splitting is
     * read from $this->splitFeesEnabled() (the per-import override or the global) so both callers
     * use one single source of truth — set it via setSplitFees() before previewing/importing.
     *
     * @param \SimpleXMLElement $ntry
     * @return array{plan?: array, error?: string}
     */
    private function planXmlNtry($ntry)
    {
        global $langs;

        // Dates are parsed here, not in EntryPlan: dol_mktime() is Dolibarr-coupled and the
        // import_key hashes the booking timestamp, so this must keep producing it exactly as
        // before to stay dedup-compatible with already-stored rows.
        $bookDtTm = trim((string) $ntry->BookgDt->DtTm);
        if ($bookDtTm === '') $bookDtTm = trim((string) $ntry->BookgDt->Dt);
        $valDtTm = trim((string) $ntry->ValDt->DtTm);
        if ($valDtTm === '') $valDtTm = trim((string) $ntry->ValDt->Dt);

        // The day the bank wrote, for an entry with a reference. Without one the day is part of the
        // import key, so there it stays the day on this server: another key would import the entry again.
        $asWritten = ImportKey::isReference(trim((string) $ntry->AcctSvcrRef));

        $dateo = $this->parseIsoDate($bookDtTm, $asWritten);
        if (!$dateo) {
            return $this->entryError('camt_booking_date');
        }
        // The value-date fallback (datev defaults to dateo when absent) lives in EntryPlan, shared
        // with the CSV path; only an absent value date may use it, never an unreadable one.
        $datev = $this->parseIsoDate($valDtTm, $asWritten);
        if (!$datev && $valDtTm !== '') {
            return $this->entryError('camt_value_date');
        }

        try {
            $plan = EntryPlan::planXmlEntry($ntry, $dateo, $datev, $this->splitFeesEnabled(), $langs->trans('BANKIMPORT_FeeLineLabel'));
            $plan = EntryPlan::withKeys($plan, $ntry);
        } catch (\InvalidArgumentException $e) {
            return $this->entryError(self::CAMT_VALUE_ERRORS[$e->getMessage()]);
        }
        $plan = EntryPlan::withParty($plan, $ntry);
        // The day to be written, and the day an earlier version wrote: the one on this server.
        $plan['days'] = array_values(array_unique(array(date('Y-m-d', $dateo), date('Y-m-d', $this->parseIsoDate($bookDtTm, false)))));
        return array('plan' => $plan);
    }

    /**
     * The planners' result for an entry or row that cannot be imported. The text names the field and
     * the expected notation, never the value from the file.
     *
     * @param string $reason suffix of ENTRY_ERROR_KEY
     * @return array{error: string}
     */
    private function entryError($reason)
    {
        return array('error' => $this->entryErrorText($reason));
    }

    /**
     * @param string $reason suffix of ENTRY_ERROR_KEY
     * @return string
     */
    private function entryErrorText($reason)
    {
        global $langs;
        $langs->load('bankimport@bankimport');
        return $langs->trans(self::ENTRY_ERROR_KEY . $reason);
    }

    /**
     * What an entry is to the account, for the preview and the import alike.
     *
     * @param string $numReleve statement id; '' when the file has none
     * @return array{verdict: string, line: int, reason?: string, details?: string} an EntryRecognition verdict or
     *         TOO_LONG; for note() the suffix of RECOGNIZED_KEY, if not the verdict, and what the user needs to compare
     */
    private function judge(EntryRecognition $recognition, array $plan, array $stored, $numReleve)
    {
        $found = $recognition->judge($plan, $stored);
        // An entry already in the account stays "already imported", also where the database cut it.
        if ($found['verdict'] === EntryRecognition::NEW && self::isTooLong($plan, $numReleve)) {
            $found['verdict'] = self::TOO_LONG;
        }
        if ($found['verdict'] === EntryRecognition::OTHER_PARTY) {
            $found['details'] = $this->partiesText($plan, $found);
            if (isset($found['earlier'])) {
                $found['reason'] = self::OTHER_PARTY_UNREFERENCED;
            }
        } elseif (in_array($found['verdict'], array(EntryRecognition::OTHER_SETTING, EntryRecognition::BY_HAND), true)) {
            $found['details'] = self::dayAndAmount($plan) . ', ' . $this->lineText($found['line']);
        }
        return $found;
    }

    /**
     * An entry and the line with its reference, amount and day but another party, or without a reference the
     * earlier entry of the file: what the user needs to tell whether it is one transaction, and to enter the
     * other one by hand, as the import would store it.
     *
     * @param array $found EntryRecognition::judge() with the verdict OTHER_PARTY
     * @return string
     */
    private function partiesText(array $plan, array $found)
    {
        global $langs;
        $langs->load('bankimport@bankimport');
        $party = BankLineText::name($plan['party']);
        $line = $this->lineText($found['line']);
        if (isset($found['earlier'])) {
            return $langs->transnoentities(self::RECOGNIZED_KEY . 'parties_unreferenced', self::dayAndAmount($plan), $party, BankLineText::name($found['earlier']), $line);
        }
        $owner = BankLineText::name($found['owner']);
        return $langs->transnoentities(self::RECOGNIZED_KEY . 'parties', self::dayAndAmount($plan), BankLineText::reference($plan['bank_ref']), $party,
            $line, $owner === '' ? $langs->transnoentities(self::RECOGNIZED_KEY . 'no_name') : $owner);
    }

    /** @return string */
    private static function dayAndAmount(array $plan)
    {
        return dol_print_date($plan['dateo'], 'day') . ', ' . price(array_sum(array_column($plan['lines'], 'amount')));
    }

    /**
     * A strict database refuses a value its column cannot hold and logs the statement with the bank data
     * in it; another one cuts the value silently.
     */
    private static function isTooLong(array $plan, $numReleve)
    {
        // The planner cuts the name and the text; the core trims the bank before it stores it.
        return dol_strlen(BankLineText::reference($plan['num_chq'])) > self::MAX_REFERENCE_LENGTH
            || dol_strlen(BankLineText::reference($numReleve)) > self::MAX_REFERENCE_LENGTH
            || dol_strlen(trim(BankLineText::name((string) $plan['bank_other']))) > self::MAX_BANK_LENGTH;
    }

    /**
     * Why the whole XML file is not read, in the words of the reconcile screen. Never the text of the
     * parser, which quotes the file.
     *
     * @param string $reason ReconcileScreen::KEY_FILE_ERROR suffix
     * @param int    $line   line of the file, 0 = unknown
     */
    private function unreadableFileText($reason, $line = 0)
    {
        global $langs;
        $langs->load('bankimport@bankimport');
        $text = $langs->transnoentities(ReconcileScreen::KEY_FILE_ERROR . $reason);
        return $line > 0
            ? $langs->trans('BANKIMPORT_FileUnreadableLine', $text, $line)
            : $langs->trans('BANKIMPORT_FileUnreadable', $text);
    }

    /**
     * What the import already wrote to the configured account.
     *
     * @param bool $underLock Whether the caller holds ImportedEntries::lock() whenever it reads. Those reads
     *                        have an object of their own: one made without the lock can pass over a line that
     *                        another import has not committed yet, and the import would write it again.
     */
    private function importedEntries($underLock)
    {
        return $this->importedEntries[(int) $this->accountid][(int) $underLock] ??= new ImportedEntries($this->db, (int) $this->accountid);
    }

    /** @return bool Whether the caller has a transaction open on this connection. */
    private function insideTransaction()
    {
        return !empty($this->db->transaction_opened);
    }

    /**
     * Ends the module's own transaction without its writes. Dolibarr counts nested levels and only the
     * rollback of the outermost one reaches the database, so an error inside a core call that left its
     * level open needs more than one.
     *
     * @return void
     */
    private function undoTransaction()
    {
        while ($this->insideTransaction()) {
            $this->db->rollback();
        }
    }

    /**
     * Write a planned entry (one line, or principal + fee) to llx_bank atomically, after a
     * per-account duplicate check on the principal line's key, made in the same transaction under
     * the lock of the account: of two imports of one file, the second sees what the first wrote.
     * Shared by the XML and CSV import paths (and therefore by the post-preview commit, which
     * re-parses and re-plans); the dry-run preview builds the same plan via EntryPlan but never
     * calls this.
     *
     * @param array $plan A plan of planXmlNtry()/planCsvRowData().
     * @param string|null $numReleve Statement id for num_releve scoping (XML); null for CSV.
     * @param EntryRecognition $recognition of this run.
     * @return true|array|string True when written, the verdict of EntryRecognition::judge() when the
     *                           entry is already there in some way, else an error message (also the
     *                           refusal of importRefusal() for an account not in import mode).
     */
    private function writePlan(array $plan, $numReleve, EntryRecognition $recognition)
    {
        global $user;

        // The real block (§4.2 point 1): before the duplicate check and before any transaction,
        // so a refused account gets a reason, never "already imported", and no open transaction.
        $refusal = $this->importRefusal();
        if ($refusal !== null) {
            return $refusal;
        }

        // Inside an open transaction the duplicate check could read a snapshot older than the lock,
        // and Dolibarr's nested rollback would not undo the lines.
        if ($this->insideTransaction()) {
            return $this->entryErrorText('open_transaction');
        }

        $principalBankId = 0;
        // Without a transaction every statement would be committed alone.
        if (!$this->db->begin()) {
            return $this->entryErrorText('database');
        }
        try {
            // Re-imports find the entry whether or not a fee is split off now: with a reference the key of the
            // principal (first) line is the same, without one the plan names the other key too (former_keys).
            // Whether what they find is this entry, EntryRecognition decides.
            $entries = $this->importedEntries(true);
            $stored = $entries->lock() ? $entries->linesOf($plan) : null;
            if ($stored === null) {
                $this->undoTransaction();
                return $this->entryErrorText('database');
            }
            $found = $this->judge($recognition, $plan, $stored, (string) $numReleve);
            if ($found['verdict'] !== EntryRecognition::NEW) {
                $this->undoTransaction();
                return $found;
            }
            $account = new Account($this->db);
            $account->fetch($this->accountid);

            foreach ($plan['lines'] as $line) {
                $bankline_id = $account->addline(
                    $plan['dateo'],
                    'VIR',
                    BankLineText::title($line['label']),
                    $line['amount'],
                    BankLineText::reference($plan['num_chq']),
                    null, // categorie
                    $user,
                    BankLineText::name($plan['owner_other']),
                    BankLineText::name((string) $plan['bank_other']),
                    '',   // accountancycode (not used by the import)
                    $plan['datev'],
                    $numReleve === null ? null : BankLineText::reference($numReleve),
                    null, // amount_main_currency
                    $plan['note']
                );

                if ($bankline_id <= 0) {
                    // The text of the database may quote a value of the file: for the log only.
                    dol_syslog(__METHOD__ . ' addline: ' . $account->error, LOG_ERR);
                    $this->undoTransaction();
                    return $this->entryErrorText('database');
                }
                // A line without its key would be written again by the next import. After an error that
                // ended the transaction (deadlock, 1020) a further line would even be written alone.
                if (!$this->updateImportKey($bankline_id, $line['import_key'])) {
                    $this->undoTransaction();
                    return $this->entryErrorText('database');
                }

                // The matching keys describe the principal transaction, not a derived fee line.
                if (empty($line['is_fee'])) {
                    $principalBankId = $bankline_id;
                }
            }

            if (!$this->db->commit()) {
                $this->undoTransaction();
                return $this->entryErrorText('database');
            }
        } catch (\Throwable $e) {
            dol_syslog(__METHOD__ . ' ' . get_class($e) . ': ' . $e->getMessage(), LOG_ERR);
            $this->undoTransaction();
            return $this->entryErrorText('database');
        }

        $recognition->written($principalBankId);

        // Keystone (spec §3): persist the principal line's matching keys AFTER commit and OUTSIDE the
        // import transaction (best-effort). This makes "never rolls back the bank line" airtight even
        // under a deadlock / lock-timeout that the engine would roll back wholesale — the line is
        // already committed, and writeLineRef swallows its own errors (logs, never throws), so it can
        // never turn a successful import into a reported failure.
        if ($principalBankId > 0 && !empty($plan['line_ref'])) {
            $this->writeLineRef($principalBankId, $plan['line_ref']);
        }

        return true;
    }

    /**
     * Persist the keystone matching keys (RemittanceRef structured ref + Swico token + counterparty
     * IBAN hash) for one principal bank line into llx_bankimport_line_ref (spec §3).
     *
     * BEST-EFFORT: the bank line is the source of truth and this side-table is only a matching
     * accelerator, so a failure here is logged but NEVER rolls back the import — a missing row just
     * falls back to manual matching. (Because dedup gates re-processing, a transient failure is not
     * retried; backfilling such rows is a v0.2 concern.)
     *
     * The IBAN is pseudonymised with a pepper held OUTSIDE the database (conf.php
     * $dolibarr_main_bankimport_iban_pepper, spec §9). When the pepper is absent the hash is left NULL
     * — the structured keys are still stored, the raw IBAN is NEVER persisted, and IBAN-based matching
     * simply stays off until a pepper is configured.
     *
     * @param int   $fkBank  rowid of the principal llx_bank line.
     * @param array $lineRef The plan's 'line_ref' (structured_ref, structured_ref_type,
     *                        invoice_ref_token, counterparty_iban).
     * @return void
     */
    private function writeLineRef($fkBank, array $lineRef)
    {
        global $dolibarr_main_bankimport_iban_pepper;

        $ibanHmac = null;
        if (!empty($lineRef['counterparty_iban'])) {
            if (!empty($dolibarr_main_bankimport_iban_pepper)) {
                $ibanHmac = IbanPseudonymizer::hash($lineRef['counterparty_iban'], $dolibarr_main_bankimport_iban_pepper);
            } else {
                dol_syslog('BankImport: IBAN pepper not configured (conf.php $dolibarr_main_bankimport_iban_pepper); '
                    . 'storing line_ref without IBAN hash — IBAN matching disabled until a pepper is set.', LOG_WARNING);
            }
        }

        $structuredRef  = $lineRef['structured_ref'] ?? null;
        $structuredType = $lineRef['structured_ref_type'] ?? null;
        $invoiceToken   = $lineRef['invoice_ref_token'] ?? null;

        // Nothing worth storing (e.g. a bank fee line: no reference, no usable IBAN) -> skip the row.
        if ($structuredRef === null && $invoiceToken === null && $ibanHmac === null) {
            return;
        }

        $escaped = array();
        foreach (array($structuredRef, $structuredType, $invoiceToken, $ibanHmac) as $value) {
            $escaped[] = ($value === null) ? 'NULL' : "'" . $this->db->escape($value) . "'";
        }

        $sql = "INSERT INTO " . MAIN_DB_PREFIX . "bankimport_line_ref"
            . " (fk_bank, structured_ref, structured_ref_type, invoice_ref_token, counterparty_iban_hmac, date_import)"
            . " VALUES (" . ((int) $fkBank) . ", " . $escaped[0] . ", " . $escaped[1] . ", "
            . $escaped[2] . ", " . $escaped[3] . ", '" . $this->db->idate(dol_now()) . "')"
            . " ON DUPLICATE KEY UPDATE"
            . " structured_ref = VALUES(structured_ref),"
            . " structured_ref_type = VALUES(structured_ref_type),"
            . " invoice_ref_token = VALUES(invoice_ref_token),"
            . " counterparty_iban_hmac = VALUES(counterparty_iban_hmac),"
            . " date_import = VALUES(date_import)";

        if (!$this->db->query($sql)) {
            dol_syslog('BankImport: failed to persist line_ref for fk_bank=' . ((int) $fkBank)
                . ': ' . $this->db->lasterror(), LOG_WARNING);
        }
    }

    /**
     * Parse an ISO-8601 datetime (e.g. "2026-04-28T16:12:03.829Z") into a
     * Dolibarr server-time timestamp at midnight of that day.
     *
     * strtotime() rolls a day that does not exist over to the next month and understands words
     * ("tomorrow"), so only an ISO date or date-time of an existing day reaches it.
     *
     * @param string $dateString ISO-8601 datetime
     * @param bool   $asWritten  The day in the text; else the day of that moment on this server, which
     *                           is another one near midnight when the time zones differ.
     * @return int Timestamp (0 if invalid)
     */
    private function parseIsoDate($dateString, $asWritten)
    {
        $day = CalendarDate::datePart($dateString);
        if ($day === null) return 0;
        // Also refuses a time that does not exist and a placeholder day such as 1900-01-01.
        $ts = strtotime($dateString);
        if ($ts === false || $ts <= 0) return 0;
        if ($asWritten) {
            [$year, $month, $dayOfMonth] = CalendarDate::parts($day);
            return dol_mktime(0, 0, 0, $month, $dayOfMonth, $year, 'tzserver');
        }
        return dol_mktime(0, 0, 0, (int) date('m', $ts), (int) date('d', $ts), (int) date('Y', $ts));
    }

    /**
     * @param string $filename File path of a CSV file
     * @return string|null see CsvRow::encodingOf(); also null when the file cannot be read
     */
    private function csvEncoding($filename)
    {
        $content = file_get_contents($filename);
        return $content === false ? null : CsvRow::encodingOf($content, (string) $this->encoding);
    }

    /**
     * @param array $data Row data
     * @return bool Whether the bank has not booked the row yet (CsvRow::isNotBooked())
     */
    private function isCsvRowNotBooked($data)
    {
        return CsvRow::isNotBooked((string) ($data[$this->fieldMapping['info']] ?? ''));
    }

    /**
     * Validate CSV row data
     *
     * @param array $data Row data
     * @param int $row Row number
     * @return bool True if valid, false otherwise
     */
    private function validateRow($data, $row)
    {
        if (count($data) < 15) {
            $this->error = 'Insufficient columns in CSV';
            return false;
        }

        // Validate required fields
        if (empty($data[$this->fieldMapping['booking_date']])) {
            $this->error = 'Missing booking date';
            return false;
        }

        if (empty($data[$this->fieldMapping['amount']])) {
            $this->error = 'Missing amount';
            return false;
        }

        return true;
    }

    /**
     * Process single CSV row
     *
     * @param array $data Row data
     * @param array $raw  The row as written in the file
     * @param EntryRecognition $recognition of this run
     * @return true|array|string see writePlan(); also the error of the planner
     */
    private function processRow($data, $raw, EntryRecognition $recognition)
    {
        $planned = $this->planCsvRowData($data, $raw);
        if (isset($planned['error'])) {
            return $planned['error'];
        }
        return $this->writePlan($planned['plan'], null, $recognition);
    }

    /**
     * Read the amount and the dates of a CSV row and build its plan. Shared by the real import and
     * the dry-run preview.
     *
     * @param array $data Validated CSV row.
     * @param array $raw  The row as written in the file, before its encoding was applied.
     * @return array{plan?: array, error?: string} Plan from EntryPlan::planCsvRow(), or why the row is refused.
     */
    private function planCsvRowData($data, $raw)
    {
        try {
            $dateo = $this->parseCsvDate($data[$this->fieldMapping['booking_date']]);
        } catch (\InvalidArgumentException $e) {
            return $this->entryError('csv_booking_date');
        }
        $valueDate = trim($data[$this->fieldMapping['value_date']]);
        try {
            // 0 = absent: the planner substitutes the booking date.
            $datev = ($valueDate === '') ? 0 : $this->parseCsvDate($valueDate);
        } catch (\InvalidArgumentException $e) {
            return $this->entryError('csv_value_date');
        }
        try {
            $amount = StatementValue::csvAmount($data[$this->fieldMapping['amount']]);
        } catch (\InvalidArgumentException $e) {
            return $this->entryError('csv_amount');
        }

        $plan = EntryPlan::planCsvRow($data, $this->fieldMapping, $amount, $dateo, $datev);
        $plan['bank_ref'] = '';
        $plan['party'] = $plan['former_owner'] = $plan['owner_other'];
        $plan['days'] = array(date('Y-m-d', $dateo));
        $plan['former_keys'] = $this->formerCsvKeys($plan, $data, $raw, $amount, $dateo, $datev);
        return array('plan' => $plan);
    }

    /**
     * Import keys an earlier version may have stored this row under: with the amount as read in a language
     * that writes a comma between thousands, with the encoding the user chose whatever the file had (this
     * file, or the same rows exported in UTF-8 and read as ISO-8859-1), and
     * with a long text cut inside a character. All of them are part of the key of a row.
     *
     * @param array $plan plan of the row as it is read now
     * @param array $data the row in UTF-8
     * @param array $raw  the row as written in the file
     * @return list<string>
     */
    private function formerCsvKeys($plan, $data, $raw, $amount, $dateo, $datev)
    {
        $keys = array();
        foreach (array($data, CsvRow::toUtf8($data, 'ISO-8859-1'), $raw) as $data) {
            foreach (array($amount, StatementValue::formerCsvAmount($data[$this->fieldMapping['amount']])) as $readAmount) {
                $former = EntryPlan::planCsvRow($data, $this->fieldMapping, $readAmount, $dateo, $datev, true);
                $keys[$former['lines'][0]['import_key']] = true;
            }
        }
        unset($keys[$plan['lines'][0]['import_key']]);
        return array_map('strval', array_keys($keys));
    }

    /**
     * @param string $text Date as written in the CSV file
     * @return int Timestamp of the day's midnight (Dolibarr server time)
     * @throws \InvalidArgumentException when the text is not a day in the notation of the file
     */
    private function parseCsvDate($text)
    {
        [$year, $month, $day] = CalendarDate::parts(StatementValue::csvDate($text));
        return dol_mktime(0, 0, 0, $month, $day, $year);
    }

    /**
     * Update import key for bank line
     *
     * @param int $bankline_id Bank line ID
     * @param string $import_key Import key
     * @return bool Success
     */
    private function updateImportKey($bankline_id, $import_key)
    {
        $sql = "UPDATE " . MAIN_DB_PREFIX . "bank SET import_key = '" . $this->db->escape($import_key) . "' WHERE rowid = " . ((int) $bankline_id);
        return $this->db->query($sql);
    }
}
