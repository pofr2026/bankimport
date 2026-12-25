<?php

namespace BankImport;

use BankImport\Reconcile\DecisionHistory;
use BankImport\Reconcile\EntryIdentity;
use BankImport\Reconcile\LedgerLine;
use BankImport\Reconcile\ManualDecisionValidator;
use BankImport\Reconcile\PriorAssignment;
use BankImport\Reconcile\ReconcileEngine;
use BankImport\Reconcile\ReconcileOutcome;
use BankImport\Reconcile\RecordedDecision;

// Only what the bank-line delete trigger needs (invalidateLine()); the reconcile classes are loaded
// by open(), which every other operation passes first.
require_once __DIR__ . '/Reconcile/DecisionHistory.php';
require_once __DIR__ . '/RegisterSql.php';

/**
 * Register of reconcile-mode decisions (docs/specs/tryb-uzgadniaj.md §7.6, §30; UZG-61, UZG-62,
 * W-5 B, criteria 2D-1…2D-6).
 *
 * - Append-only: record(), revoke() and the bank-line delete trigger (invalidateLine()) only insert
 *   rows; the state at any moment follows from the history (DecisionHistory).
 * - A decision is checked against a fresh reconcile run of the given scope (evidence registered for
 *   the account, read from the archive) inside one transaction that first locks the account row:
 *   writes of one account are serialized, so two decisions reaching for the same line or position
 *   cannot both pass R9 (2D-5).
 * - The bank side is stored as identity + recipe version + source coordinates + snapshot, so a
 *   change of the identity recipe finds the same positions again (2D-3).
 *
 * Every operation requires an account of the current entity in reconcile mode (DolibarrLedger::open());
 * callers check user rights and the CSRF token (D2A-d; the screen and its right come with 2E). Nothing
 * here writes outside the module's decision tables, and nothing logs a file's content or account number.
 */
final class DecisionRegister
{
    use RegisterSql;

    /** Table names without prefix. */
    public const DECISION_TABLE = 'bankimport_decision';
    public const BANK_TABLE = 'bankimport_decision_bank';
    public const LINE_TABLE = 'bankimport_decision_line';
    public const TABLES = array(self::DECISION_TABLE, self::BANK_TABLE, self::LINE_TABLE);

    /** Savepoint of the delete trigger inside the core's transaction (invalidateLine()). */
    private const TRIGGER_SAVEPOINT = 'bankimport_decision';

    /** Length of the `note` column; a longer note is refused, never cut. */
    public const NOTE_MAX_LENGTH = 255;

    public const REFUSED_UNKNOWN_TYPE = 'unknown_decision_type';
    /** `explained` needs a note (§7.6). */
    public const REFUSED_NOTE_REQUIRED = 'note_required';
    public const REFUSED_NOTE_TOO_LONG = 'note_too_long';
    /** The decision breaks a rule; `errors` says which (ManualDecisionValidator codes and the ones below). */
    public const REFUSED_INVALID = 'decision_invalid';
    /**
     * A binding decision while an effective decision written under another identity recipe cannot be
     * placed in the scope: its position may be in the scope under a new identity, so R9 could not be
     * checked. Load the scope with that decision's file, or revoke it.
     */
    public const REFUSED_RECIPE_OUTDATED = 'decision_recipe_outdated';

    /** A bank identity of the request is not a position of the scope. */
    public const ERROR_UNKNOWN_BANK_ITEM = 'unknown_bank_item';
    /** A bank position of the request is excluded by the engine (not booked, other currency, zero amount). */
    public const ERROR_EXCLUDED_BANK_ITEM = 'excluded_bank_item';
    /** A line id of the request is not a line of the account. */
    public const ERROR_UNKNOWN_LEDGER_LINE = 'unknown_ledger_line';
    /** `accept`: the pair is no longer proposed; `reject`: neither proposed nor in one ambiguous group. */
    public const ERROR_PROPOSAL_NOT_CURRENT = 'proposal_not_current';

    /** @var \DoliDB */
    private $db;

    /** @param \DoliDB $db */
    public function __construct($db)
    {
        $this->db = $db;
    }

    /**
     * Records a decision of §7.6 after a fresh run of the scope (2D-4).
     *
     * @param list<int>    $evidenceIds    scope: evidence registered for the account
     * @param list<string> $bankIdentities positions of the scope (identities from the result)
     * @param list<int>    $lineIds        lines of the account
     * @return array{refusal: ?string, errors: list<string>, decision: ?int, invalidated: list<int>}
     *         `invalidated`: decisions ended as stale (`stale_assignment`) by this write
     */
    public function record(int $accountId, array $evidenceIds, string $type, array $bankIdentities, array $lineIds, string $note, \User $user): array
    {
        if (!in_array($type, PriorAssignment::TYPES, true)) {
            return self::refused(self::REFUSED_UNKNOWN_TYPE);
        }
        $note = trim($note);
        if ($type === PriorAssignment::TYPE_EXPLAINED && $note === '') {
            return self::refused(self::REFUSED_NOTE_REQUIRED);
        }
        if (mb_strlen($note, 'UTF-8') > self::NOTE_MAX_LENGTH) {
            return self::refused(self::REFUSED_NOTE_TOO_LONG);
        }
        $ledger = $this->begin($accountId);
        if (is_string($ledger)) {
            return self::refused($ledger);
        }

        $run = $this->runScope($ledger, $accountId, $evidenceIds);
        if (is_string($run)) {
            return $this->rollback($run);
        }
        [$outcome, $decisions] = $run;
        if ($outcome->status !== ReconcileOutcome::STATUS_COMPUTED) {
            return $this->rollback((string) $outcome->refusal);
        }

        // A line that changed or is gone is a lasting fact: those decisions end before the check, so a
        // new decision may take their lines (§30.3). Other causes of staleness depend on the scope.
        $invalidated = array();
        foreach ($outcome->match->conflicts as $conflict) {
            if ($conflict['type'] === ReconcileEngine::CONFLICT_STALE_ASSIGNMENT && $conflict['attribute'] === ReconcileEngine::STALE_LEDGER_LINE) {
                $invalidated[$conflict['decisionId']] = $conflict['decisionId'];
            }
        }
        foreach ($invalidated as $decisionId) {
            if ($this->insertDecision($accountId, DecisionHistory::TYPE_INVALIDATE, $decisionId, DecisionHistory::REASON_STALE, '', $user) === null) {
                return $this->rollback(AccountModeStore::UNREADABLE);
            }
        }
        $assignments = array_values(array_filter(
            $outcome->assignments,
            static fn(PriorAssignment $assignment): bool => !isset($invalidated[$assignment->decisionId])
        ));

        $binding = in_array($type, PriorAssignment::BINDING_TYPES, true);
        if ($binding && self::outdatedOutsideScope($decisions, $outcome->unplaced, $invalidated)) {
            return $this->rollback(self::REFUSED_RECIPE_OUTDATED);
        }
        $account = $ledger->account();
        $excluded = array_column($outcome->match->excluded, 'bankIdentity');
        $positions = array();
        $errors = array();
        foreach ($bankIdentities as $identity) {
            $position = $outcome->positions->find((string) $identity);
            if ($position === null) {
                $errors[self::ERROR_UNKNOWN_BANK_ITEM] = self::ERROR_UNKNOWN_BANK_ITEM;
            } elseif (in_array($position['identity'], $excluded, true)) {
                $errors[self::ERROR_EXCLUDED_BANK_ITEM] = self::ERROR_EXCLUDED_BANK_ITEM;
            } else {
                $positions[] = $position;
            }
        }
        $lineIds = array_map('intval', $lineIds);
        if (count($lineIds) !== count(array_unique($lineIds))) {
            // The validator sees line objects; a line asked twice would reach it once.
            $errors[ManualDecisionValidator::ERROR_INVALID_CARDINALITY] = ManualDecisionValidator::ERROR_INVALID_CARDINALITY;
        }
        try {
            $lines = $ledger->linesById($lineIds);
        } catch (\RuntimeException $e) {
            return $this->rollback(AccountModeStore::UNREADABLE);
        }
        if (count($lines) !== count(array_unique($lineIds))) {
            $errors[self::ERROR_UNKNOWN_LEDGER_LINE] = self::ERROR_UNKNOWN_LEDGER_LINE;
        }
        if ($errors === array()) {
            $bankItems = array_map(static fn(array $position): array => array(
                'identity'    => $position['identity'],
                'entity'      => $account->entity,
                'accountId'   => $account->accountId,
                'currency'    => $position['currency'],
                'amountMinor' => $position['amountMinor'],
            ), $positions);
            $errors = ManualDecisionValidator::validate($type, $bankItems, $lines, $assignments);
            if ($errors === array() && !self::proposalHolds($type, $outcome, $positions, $lines)) {
                $errors = array(self::ERROR_PROPOSAL_NOT_CURRENT);
            }
        }
        if ($errors !== array()) {
            $refused = $this->rollback(self::REFUSED_INVALID);
            $refused['errors'] = array_values($errors);
            return $refused;
        }

        $decisionId = $this->insertDecision($accountId, $type, null, null, $note, $user);
        if ($decisionId === null || !$this->insertSides($decisionId, $positions, $lines)) {
            return $this->rollback(AccountModeStore::UNREADABLE);
        }
        if (!$this->db->commit()) {
            $this->logError('commit');
            return self::refused(AccountModeStore::UNREADABLE);
        }
        return array('refusal' => null, 'errors' => array(), 'decision' => $decisionId, 'invalidated' => array_values($invalidated));
    }

    /**
     * Accepts the proposed pairs of the scope, each one through its own record(): checked against a fresh run
     * (D2E-e) and committed on its own, so stopping between two pairs leaves only complete decisions. Ends
     * when $limit pairs were tried, the budget has no time for another one (§39.3, WY-2), or a refusal has
     * nothing to do with the pair (e.g. the database does not answer): the next pair would meet it too.
     *
     * @param list<int> $evidenceIds
     * @param ScopeEdge|null $edge leaves out the pairs near its omitted statements (§39.5); null takes every pair
     * @return array{refusal: ?string, proposed: int, accepted: int, refused: int, invalidated: int}
     *         `proposed`: pairs proposed at the start; those neither accepted nor refused are left for the next
     *         call. `refusal` may come with accepted pairs: what ended the loop
     */
    public function acceptProposed(int $accountId, array $evidenceIds, TimeBudget $budget, int $limit, \User $user, ?ScopeEdge $edge = null): array
    {
        $outcome = $this->result($accountId, $evidenceIds);
        $proposed = array_values(array_filter(
            $outcome->match === null ? array() : $outcome->match->pairs,
            static fn(array $pair): bool => $pair['state'] === ReconcileEngine::STATE_PROPOSED
        ));
        if ($edge !== null && $proposed !== array()) {
            $proposed = $edge->pairsInside($proposed, $outcome->positions, $outcome->ledgerLines);
        }
        $done = array('refusal' => $outcome->refusal, 'proposed' => count($proposed), 'accepted' => 0, 'refused' => 0, 'invalidated' => 0);
        $proposed = array_slice($proposed, 0, $limit);
        // The runs of the loop need the memory of this one.
        unset($outcome);
        foreach ($proposed as $pair) {
            if (!$budget->allowsAnother()) {
                break;
            }
            $result = $this->record($accountId, $evidenceIds, PriorAssignment::TYPE_ACCEPT, array($pair['bankIdentity']), array($pair['ledgerLineId']), '', $user);
            if ($result['refusal'] !== null && $result['refusal'] !== self::REFUSED_INVALID) {
                $done['refusal'] = $result['refusal'];
                break;
            }
            $done[$result['refusal'] === null ? 'accepted' : 'refused']++;
            $done['invalidated'] += count($result['invalidated']);
        }
        return $done;
    }

    /**
     * Revokes an effective primary decision of the account (UZG-61): a new row, the history stays.
     *
     * @return array{refusal: ?string, errors: list<string>, decision: ?int, invalidated: list<int>}
     */
    public function revoke(int $accountId, int $decisionId, string $note, \User $user): array
    {
        $note = trim($note);
        if (mb_strlen($note, 'UTF-8') > self::NOTE_MAX_LENGTH) {
            return self::refused(self::REFUSED_NOTE_TOO_LONG);
        }
        $ledger = $this->begin($accountId);
        if (is_string($ledger)) {
            return self::refused($ledger);
        }
        $history = $this->historyRows($accountId);
        if ($history === null) {
            return $this->rollback(AccountModeStore::UNREADABLE);
        }
        $refusal = DecisionHistory::endRefusal($history, $decisionId);
        if ($refusal !== null) {
            return $this->rollback($refusal);
        }
        $revocation = $this->insertDecision($accountId, DecisionHistory::TYPE_REVOKE, $decisionId, null, $note, $user);
        if ($revocation === null) {
            return $this->rollback(AccountModeStore::UNREADABLE);
        }
        if (!$this->db->commit()) {
            $this->logError('commit');
            return self::refused(AccountModeStore::UNREADABLE);
        }
        return array('refusal' => null, 'errors' => array(), 'decision' => $revocation, 'invalidated' => array());
    }

    /**
     * Read-only reconcile run of the scope with the account's effective decisions. Stale decisions
     * show as `stale_assignment` conflicts; nothing is written (the next record() ends them).
     *
     * @param list<int> $evidenceIds
     */
    public function result(int $accountId, array $evidenceIds): ReconcileOutcome
    {
        $ledger = $this->open($accountId);
        if (is_string($ledger)) {
            return ReconcileOutcome::refused($ledger);
        }
        $run = $this->runScope($ledger, $accountId, $evidenceIds);
        return is_string($run) ? ReconcileOutcome::refused($run) : $run[0];
    }

    /**
     * result() together with the history rows the run's decisions were read from (one account check, one
     * read of the history), for the read facade's decision list (§36).
     *
     * @param list<int> $evidenceIds
     * @return array{0: ReconcileOutcome, 1: list<array{id: int, type: string, target: ?int, reason: ?string, note: ?string, user: int, date: string}>}
     *         the history is empty when the run is refused
     */
    public function resultWithHistory(int $accountId, array $evidenceIds): array
    {
        $ledger = $this->open($accountId);
        if (is_string($ledger)) {
            return array(ReconcileOutcome::refused($ledger), array());
        }
        $run = $this->runScope($ledger, $accountId, $evidenceIds);
        return is_string($run) ? array(ReconcileOutcome::refused($run), array()) : array($run[0], $run[2]);
    }

    /**
     * The account's history (2D-1), oldest first.
     *
     * @return list<array{id: int, type: string, target: ?int, reason: ?string, note: ?string, user: int, date: string}>|string
     *         rows (DecisionHistory input plus reason, note and user), or a refusal
     */
    public function history(int $accountId)
    {
        $ledger = $this->open($accountId);
        if (is_string($ledger)) {
            return $ledger;
        }
        return $this->historyRows($accountId) ?? AccountModeStore::UNREADABLE;
    }

    /**
     * The decisions in force at moment $asOf (2D-1), or now.
     *
     * @param string|null $asOf moment `YYYY-MM-DD HH:MM:SS` as stored
     * @return list<RecordedDecision>|string
     */
    public function effective(int $accountId, ?string $asOf = null)
    {
        $ledger = $this->open($accountId);
        if (is_string($ledger)) {
            return $ledger;
        }
        return $this->effectiveDecisions($accountId, $asOf) ?? AccountModeStore::UNREADABLE;
    }

    /**
     * Bank-line delete trigger (UZG-62, 2D-2): ends every effective decision holding the line with an
     * `invalidate` / `line_deleted` row. One set-based statement inside a savepoint, so a failure here
     * leaves the core's deletion transaction usable (also on PostgreSQL, where a failed statement
     * would otherwise abort it). No account lock: a deadlock would roll the deletion back; a missed
     * invalidation still shows as `stale_assignment` and is written by the next record().
     *
     * @param \DoliDB $db
     * @return bool false when the module could not write (logged); the caller must still let the
     *              deletion proceed
     */
    public static function invalidateLine($db, int $fkBank, \User $user): bool
    {
        $savepoint = !empty($db->transaction_opened);
        if ($savepoint && !$db->query('SAVEPOINT ' . self::TRIGGER_SAVEPOINT)) {
            dol_syslog(__CLASS__ . ' savepoint: ' . $db->lasterror(), LOG_WARNING);
            return false;
        }
        $primary = implode(', ', array_map(static fn(string $type): string => "'" . $type . "'", DecisionHistory::PRIMARY_TYPES));
        $sql = 'INSERT INTO ' . MAIN_DB_PREFIX . self::DECISION_TABLE
            . ' (entity, fk_account, decision_type, fk_decision_revoked, reason, note, fk_user, date_decision)'
            . " SELECT d.entity, d.fk_account, '" . DecisionHistory::TYPE_INVALIDATE . "', d.rowid, '" . DecisionHistory::REASON_LINE_DELETED . "', NULL, "
            . (int) $user->id . ', ' . self::sqlNow($db)
            . ' FROM ' . MAIN_DB_PREFIX . self::DECISION_TABLE . ' AS d'
            . ' JOIN ' . MAIN_DB_PREFIX . self::LINE_TABLE . ' AS l ON l.fk_decision = d.rowid'
            . ' WHERE l.fk_bank = ' . $fkBank . ' AND d.decision_type IN (' . $primary . ')'
            . ' AND NOT EXISTS (SELECT 1 FROM ' . MAIN_DB_PREFIX . self::DECISION_TABLE . ' AS t WHERE t.fk_decision_revoked = d.rowid)';
        if (!$db->query($sql)) {
            dol_syslog(__CLASS__ . ' invalidate line ' . $fkBank . ': ' . $db->lasterror(), LOG_WARNING);
            if ($savepoint) {
                $db->query('ROLLBACK TO SAVEPOINT ' . self::TRIGGER_SAVEPOINT);
            }
            return false;
        }
        if ($savepoint) {
            $db->query('RELEASE SAVEPOINT ' . self::TRIGGER_SAVEPOINT);
        }
        return true;
    }

    /**
     * Opens the account, starts the transaction and locks the account row: one write per account at a
     * time, and every read of the register after the lock sees the previous write (2D-5).
     *
     * @return DolibarrLedger|string
     */
    private function begin(int $accountId)
    {
        // Inside an open transaction, Dolibarr's nested rollback would not undo these rows, and reads
        // could come from a snapshot taken before the lock.
        if (!empty($this->db->transaction_opened)) {
            return EvidenceRegistry::REFUSED_INSIDE_TRANSACTION;
        }
        $ledger = $this->open($accountId);
        if (is_string($ledger)) {
            return $ledger;
        }
        $this->db->begin();
        if (!$this->lockAccount($accountId)) {
            $this->db->rollback();
            return AccountModeStore::UNREADABLE;
        }
        return $ledger;
    }

    /**
     * The account's Dolibarr side, or a DolibarrLedger::open() refusal (current entity, reconcile mode).
     * The reconcile classes are loaded here, not at the top: the delete trigger loads this file for
     * invalidateLine() alone, and the register's constants are read where Dolibarr is not loaded.
     *
     * @return DolibarrLedger|string
     */
    private function open(int $accountId)
    {
        require_once __DIR__ . '/Reconcile/EntryIdentity.php';
        require_once __DIR__ . '/Reconcile/ManualDecisionValidator.php';
        require_once __DIR__ . '/Reconcile/ReconcileEngine.php';
        require_once __DIR__ . '/Reconcile/RecordedDecision.php';
        require_once __DIR__ . '/EvidenceRegistry.php';
        require_once __DIR__ . '/DolibarrLedger.php';
        return DolibarrLedger::open($this->db, $accountId);
    }

    /**
     * `accept`: the pair is still proposed (§7.6). `reject`: the pair is proposed or both sides are in
     * one ambiguous group (rejecting one candidate may resolve the ambiguity). Other types: true.
     *
     * @param list<array<string, mixed>> $positions
     * @param list<LedgerLine>           $lines
     */
    private static function proposalHolds(string $type, ReconcileOutcome $outcome, array $positions, array $lines): bool
    {
        if (!in_array($type, array(PriorAssignment::TYPE_ACCEPT, PriorAssignment::TYPE_REJECT), true)) {
            return true;
        }
        $identity = $positions[0]['identity'];
        $lineId = $lines[0]->id;
        foreach ($outcome->match->pairs as $pair) {
            if ($pair['state'] === ReconcileEngine::STATE_PROPOSED && $pair['bankIdentity'] === $identity && $pair['ledgerLineId'] === $lineId) {
                return true;
            }
        }
        if ($type === PriorAssignment::TYPE_ACCEPT) {
            return false;
        }
        foreach ($outcome->match->ambiguous as $group) {
            if (in_array($identity, $group['bankIdentities'], true) && in_array($lineId, $group['ledgerLineIds'], true)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Whether an effective decision written under another identity recipe cannot be placed in the
     * scope (outside it, or its snapshot no longer matches; ReconcileOutcome::$unplaced).
     *
     * @param list<RecordedDecision> $decisions
     * @param list<int>              $unplaced
     * @param array<int, int>        $invalidated
     */
    private static function outdatedOutsideScope(array $decisions, array $unplaced, array $invalidated): bool
    {
        foreach ($decisions as $decision) {
            if (isset($invalidated[$decision->decisionId]) || !in_array($decision->decisionId, $unplaced, true)) {
                continue;
            }
            foreach ($decision->bankItems as $item) {
                if ($item['recipe'] !== EntryIdentity::RECIPE) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * One reconcile run of the scope with the account's effective decisions.
     *
     * @param list<int> $evidenceIds
     * @return array{0: ReconcileOutcome, 1: list<RecordedDecision>, 2: list<array<string, mixed>>}|string the run, the
     *         decisions and the history rows they come from, or a refusal
     */
    private function runScope(DolibarrLedger $ledger, int $accountId, array $evidenceIds)
    {
        // Before the files: contents() refuses what does not fit beside everything read so far.
        $history = $this->historyRows($accountId);
        $decisions = $history === null ? null : $this->effectiveDecisions($accountId, null, $history);
        if ($decisions === null) {
            return AccountModeStore::UNREADABLE;
        }
        $contents = (new EvidenceRegistry($this->db))->contents($accountId, $evidenceIds);
        if (is_string($contents)) {
            return $contents;
        }
        return array($ledger->run($contents, $decisions), $decisions, $history);
    }

    /** @return list<array{id: int, type: string, target: ?int, reason: ?string, note: ?string, user: int, date: string}>|null */
    private function historyRows(int $accountId): ?array
    {
        $rows = $this->select(
            'SELECT rowid, decision_type, fk_decision_revoked, reason, note, fk_user, date_decision FROM '
            . MAIN_DB_PREFIX . self::DECISION_TABLE . ' WHERE fk_account = ' . $accountId . ' ORDER BY rowid'
        );
        return $rows === null ? null : array_map(static fn($row): array => array(
            'id'     => (int) $row->rowid,
            'type'   => (string) $row->decision_type,
            'target' => $row->fk_decision_revoked === null ? null : (int) $row->fk_decision_revoked,
            'reason' => $row->reason === null ? null : (string) $row->reason,
            'note'   => $row->note === null ? null : (string) $row->note,
            'user'   => (int) $row->fk_user,
            'date'   => (string) $row->date_decision,
        ), $rows);
    }

    /**
     * @param list<array<string, mixed>>|null $history historyRows() already read, or null to read them
     * @return list<RecordedDecision>|null
     */
    private function effectiveDecisions(int $accountId, ?string $asOf, ?array $history = null): ?array
    {
        $history = $history ?? $this->historyRows($accountId);
        if ($history === null) {
            return null;
        }
        try {
            $ids = DecisionHistory::effective($history, $asOf);
        } catch (\InvalidArgumentException $e) {
            dol_syslog(__CLASS__ . ' account ' . $accountId . ': ' . $e->getMessage(), LOG_ERR);
            return null;
        }
        if ($ids === array()) {
            return array();
        }
        $types = array_column($history, 'type', 'id');
        $in = implode(', ', $ids);
        $items = $this->select('SELECT * FROM ' . MAIN_DB_PREFIX . self::BANK_TABLE . ' WHERE fk_decision IN (' . $in . ') ORDER BY rowid');
        $lines = $this->select('SELECT * FROM ' . MAIN_DB_PREFIX . self::LINE_TABLE . ' WHERE fk_decision IN (' . $in . ') ORDER BY rowid');
        if ($items === null || $lines === null) {
            return null;
        }
        $bank = array();
        foreach ($items as $row) {
            $bank[(int) $row->fk_decision][] = array(
                'identity'       => (string) $row->identity,
                'recipe'         => (string) $row->identity_recipe,
                'level'          => (string) $row->level,
                'file'           => (int) $row->fk_evidence,
                'statementIndex' => (int) $row->statement_index,
                'entryIndex'     => (int) $row->entry_index,
                'detailIndex'    => $row->detail_index === null ? null : (int) $row->detail_index,
                'amountMinor'    => (int) $row->amount_minor,
                'currency'       => (string) $row->currency,
                'bookingDate'    => substr((string) $row->booking_date, 0, 10),
                'detailHash'     => $row->detail_hash === null ? null : (string) $row->detail_hash,
            );
        }
        $snapshots = array();
        foreach ($lines as $row) {
            $snapshots[(int) $row->fk_decision][] = array(
                'id'                    => (int) $row->fk_bank,
                'amountMinorSnapshot'   => (int) $row->amount_minor_snapshot,
                'operationDateSnapshot' => substr((string) $row->dateo_snapshot, 0, 10),
            );
        }
        $decisions = array();
        try {
            foreach ($ids as $id) {
                $decisions[] = new RecordedDecision($id, $types[$id], $bank[$id] ?? array(), $snapshots[$id] ?? array());
            }
        } catch (\InvalidArgumentException $e) {
            dol_syslog(__CLASS__ . ' decision unreadable in account ' . $accountId . ': ' . $e->getMessage(), LOG_ERR);
            return null;
        }
        return $decisions;
    }

    private function insertDecision(int $accountId, string $type, ?int $target, ?string $reason, string $note, \User $user): ?int
    {
        $sql = 'INSERT INTO ' . MAIN_DB_PREFIX . self::DECISION_TABLE
            . ' (entity, fk_account, decision_type, fk_decision_revoked, reason, note, fk_user, date_decision) VALUES ('
            . $this->entity() . ', ' . $accountId . ', ' . $this->quote($type) . ', ' . ($target === null ? 'NULL' : $target) . ', '
            . ($reason === null ? 'NULL' : $this->quote($reason)) . ', ' . ($note === '' ? 'NULL' : $this->quote($note)) . ', '
            . (int) $user->id . ', ' . $this->now() . ')';
        if (!$this->db->query($sql)) {
            $this->logError('decision');
            return null;
        }
        return (int) $this->db->last_insert_id(MAIN_DB_PREFIX . self::DECISION_TABLE);
    }

    /**
     * @param list<array<string, mixed>> $positions positions of the scope (BankPositions::find())
     * @param list<LedgerLine>           $lines     lines read in this transaction
     */
    private function insertSides(int $decisionId, array $positions, array $lines): bool
    {
        foreach ($positions as $position) {
            $sql = 'INSERT INTO ' . MAIN_DB_PREFIX . self::BANK_TABLE
                . ' (fk_decision, identity, identity_recipe, level, fk_evidence, statement_index, entry_index, detail_index,'
                . ' amount_minor, currency, booking_date, detail_hash) VALUES ('
                . $decisionId . ', ' . $this->quote($position['identity']) . ', ' . $this->quote(EntryIdentity::RECIPE) . ', '
                . $this->quote($position['level']) . ', ' . (int) $position['file'] . ', ' . (int) $position['statementIndex'] . ', '
                . (int) $position['entryIndex'] . ', ' . ($position['detailIndex'] === null ? 'NULL' : (int) $position['detailIndex']) . ', '
                . (int) $position['amountMinor'] . ', ' . $this->quote($position['currency']) . ', ' . $this->quote($position['bookingDate']) . ', '
                . ($position['detailHash'] === null ? 'NULL' : $this->quote($position['detailHash'])) . ')';
            if (!$this->db->query($sql)) {
                $this->logError('decision bank');
                return false;
            }
        }
        foreach ($lines as $line) {
            $sql = 'INSERT INTO ' . MAIN_DB_PREFIX . self::LINE_TABLE
                . ' (fk_decision, fk_bank, amount_minor_snapshot, dateo_snapshot) VALUES ('
                . $decisionId . ', ' . $line->id . ', ' . $line->amountMinor . ', ' . $this->quote($line->operationDate) . ')';
            if (!$this->db->query($sql)) {
                $this->logError('decision line');
                return false;
            }
        }
        return true;
    }

    /** @return array{refusal: string, errors: array{}, decision: null, invalidated: array{}} */
    private function rollback(string $refusal): array
    {
        $this->db->rollback();
        return self::refused($refusal);
    }

    /** @return array{refusal: string, errors: array{}, decision: null, invalidated: array{}} */
    private static function refused(string $refusal): array
    {
        return array('refusal' => $refusal, 'errors' => array(), 'decision' => null, 'invalidated' => array());
    }

}
