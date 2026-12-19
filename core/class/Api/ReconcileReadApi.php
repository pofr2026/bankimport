<?php

namespace BankImport\Api;

use BankImport\AccountModeStore;
use BankImport\DecisionRegister;
use BankImport\EvidenceRegistry;
use BankImport\Reconcile\AccountModePolicy;
use BankImport\Reconcile\ReadContract;
use BankImport\ReconcileScreen;

require_once __DIR__ . '/../AccountModeStore.php';
require_once __DIR__ . '/../DecisionRegister.php';
require_once __DIR__ . '/../EvidenceRegistry.php';
require_once __DIR__ . '/../ReconcileScreen.php';
require_once __DIR__ . '/../Reconcile/ReadContract.php';

/**
 * Read-only facade of the reconcile mode for other modules of the same Dolibarr instance
 * (docs/specs/tryb-uzgadniaj.md §35, owner decision H2 W1 of 2026-12-19; contract K1 §4a, column B → P).
 *
 * Usage from another module:
 *
 *     dol_include_once('/bankimport/core/class/Api/ReconcileReadApi.php');
 *     if (class_exists('\BankImport\Api\ReconcileReadApi') && \BankImport\Api\ReconcileReadApi::CONTRACT_VERSION === 1) {
 *         $api = new \BankImport\Api\ReconcileReadApi($db, $user);
 *         $accounts = $api->accounts();             // reconcile accounts and their loaded files
 *         $result = $api->positions($accountId);    // one reconcile run of the account
 *     }
 *
 * positions() is ReadContract::of() of a fresh reconcile run with the account's effective decisions:
 * the bank positions of the statements in the module's archive, with the counterparty account, the bank
 * transaction code and the other file facts read in memory only, their category, source and pair, the
 * Dolibarr lines of the run, conflicts, ambiguous groups and the decisions with their history (§36).
 * The caller's user needs the right `bankimport` / `reconcile`; the account must belong to the current
 * entity and be in reconcile mode; pass a user whose rights are loaded (as the global `$user` of a page),
 * otherwise the facade refuses. Nothing is written, stored or logged here; the caller must not persist or
 * log the counterparty account and the texts from the files either. Every text comes from the bank file: escape it before output.
 * Every call is a full reconcile run of the scope (archived files parsed, matching), so call it once per
 * request and look lines up in its result, not once per line.
 */
final class ReconcileReadApi
{
    /** Version of the returned structure (ReadContract::VERSION); compare before use. */
    public const CONTRACT_VERSION = ReadContract::VERSION;

    /** The user lacks the right `bankimport` / ReconcileScreen::RIGHT; nothing was read. */
    public const REFUSED_NO_RIGHT = 'no_right';

    /** @var \DoliDB */
    private $db;
    private \User $user;

    /** @param \DoliDB $db */
    public function __construct($db, \User $user)
    {
        $this->db = $db;
        $this->user = $user;
    }

    /**
     * Bank positions of the account (contract version CONTRACT_VERSION).
     *
     * @param list<int>|null $evidenceIds scope: evidence registered for the account; null or [] = all of it
     *                                    (EvidenceRegistry::scope(), as on the screen; DH2-e)
     * @return array<string, mixed> ReadContract shape; `refusal` set (all lists empty) when the right, the
     *         account, its mode, the scope or the run refuses
     */
    public function positions(int $accountId, ?array $evidenceIds = null): array
    {
        if (!$this->user->hasRight('bankimport', ReconcileScreen::RIGHT)) {
            return ReadContract::refused(self::REFUSED_NO_RIGHT);
        }
        $scope = (new EvidenceRegistry($this->db))->scope($accountId, $evidenceIds);
        if (is_string($scope)) {
            return ReadContract::refused($scope);
        }
        if ($scope === array()) {
            return ReadContract::withoutPositions();
        }
        [$outcome, $history] = (new DecisionRegister($this->db))->resultWithHistory($accountId, $scope);
        return ReadContract::of($outcome, $history);
    }

    /**
     * Accounts the user can ask positions() about: accounts of the current entity in reconcile mode
     * (AccountModeStore::inMode(), the rule of the result screen) with the files loaded for each, as
     * EvidenceRegistry::loaded() lists them (statement ids masked). A refusal to read one account's files
     * is that account's `refusal`; the others are still listed (DH2b-f).
     *
     * @return array{contractVersion: int, refusal: ?string, accounts: list<array{accountId: int, ref: string, label: string,
     *     refusal: ?string, evidence: list<array{evidenceId: int, loadedAt: string, messageType: string, channel: string,
     *     statements: list<array{statementId: ?string, dateFrom: ?string, dateTo: ?string, seq: ?string}>}>}>}
     */
    public function accounts(): array
    {
        if (!$this->user->hasRight('bankimport', ReconcileScreen::RIGHT)) {
            return ReadContract::accounts(self::REFUSED_NO_RIGHT, array());
        }
        $accounts = (new AccountModeStore($this->db))->inMode(AccountModePolicy::MODE_RECONCILE);
        if ($accounts === null) {
            return ReadContract::accounts(AccountModeStore::UNREADABLE, array());
        }
        $registry = new EvidenceRegistry($this->db);
        $listed = array();
        foreach ($accounts as $account) {
            $listed[] = array('account' => $account, 'loaded' => $registry->loaded($account['id']));
        }
        return ReadContract::accounts(null, $listed);
    }
}
