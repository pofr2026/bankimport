<?php
/* BankImport — reconcile result screen (docs/specs/tryb-uzgadniaj.md §31).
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

// HTTP glue only: the register classes decide (account of the current entity in reconcile mode,
// rules of every decision, archive) and never write outside the module's tables. This page checks the
// right and, through main.inc.php, the CSRF token of every action: CSRFCHECK_WITH_TOKEN makes every POST
// and every request with `action` need a valid token whatever MAIN_SECURITY_CSRF_WITH_TOKEN says.
if (!defined('CSRFCHECK_WITH_TOKEN')) {
	define('CSRFCHECK_WITH_TOKEN', '1');
}

// Load Dolibarr environment
$res = 0;
// Try main.inc.php into web root known defined into CONTEXT_DOCUMENT_ROOT (not always defined)
if (!$res && !empty($_SERVER["CONTEXT_DOCUMENT_ROOT"])) {
	$res = @include $_SERVER["CONTEXT_DOCUMENT_ROOT"]."/main.inc.php";
}
// Try main.inc.php into web root detected using web root calculated from SCRIPT_FILENAME
$tmp = empty($_SERVER['SCRIPT_FILENAME']) ? '' : $_SERVER['SCRIPT_FILENAME'];
$tmp2 = realpath(__FILE__);
$i = strlen($tmp) - 1;
$j = strlen($tmp2) - 1;
while ($i > 0 && $j > 0 && isset($tmp[$i]) && isset($tmp2[$j]) && $tmp[$i] == $tmp2[$j]) {
	$i--;
	$j--;
}
if (!$res && $i > 0 && file_exists(substr($tmp, 0, ($i + 1))."/main.inc.php")) {
	$res = @include substr($tmp, 0, ($i + 1))."/main.inc.php";
}
if (!$res && $i > 0 && file_exists(dirname(substr($tmp, 0, ($i + 1)))."/main.inc.php")) {
	$res = @include dirname(substr($tmp, 0, ($i + 1)))."/main.inc.php";
}
// Try main.inc.php using relative path
if (!$res && file_exists("../main.inc.php")) {
	$res = @include "../main.inc.php";
}
if (!$res && file_exists("../../main.inc.php")) {
	$res = @include "../../main.inc.php";
}
if (!$res && file_exists("../../../main.inc.php")) {
	$res = @include "../../../main.inc.php";
}
if (!$res) {
	die("Include of main fails");
}

require_once __DIR__ . '/core/class/PageAccess.php';
require_once __DIR__ . '/core/class/ReconcileScreen.php';

use BankImport\AccountModeStore;
use BankImport\DecisionRegister;
use BankImport\DolibarrLedger;
use BankImport\EbicsInbox;
use BankImport\EvidenceRegistry;
use BankImport\FilePeriods;
use BankImport\FileScope;
use BankImport\ListPages;
use BankImport\PageAccess;
use BankImport\ReconcileScreen;
use BankImport\TimeBudget;
use BankImport\Reconcile\AccountModePolicy;
use BankImport\Reconcile\CamtDetailLinker;
use BankImport\Reconcile\LedgerLine;
use BankImport\Reconcile\MatchRules;
use BankImport\Reconcile\Money;
use BankImport\Reconcile\NativeConfirmation;
use BankImport\Reconcile\PackageCheck;
use BankImport\Reconcile\PriorAssignment;
use BankImport\Reconcile\ReconcileEngine;
use BankImport\Reconcile\ReconcileOutcome;
use BankImport\Reconcile\ReconciliationBridge;
use BankImport\Reconcile\StatementChecks;
use BankImport\Reconcile\StatementFingerprint;

// Security check before anything else: reading the result and every action need the reconcile right.
if (!PageAccess::allowed($user, ReconcileScreen::RIGHT)) {
	accessforbidden();
}

require_once __DIR__ . '/core/class/BankImport.class.php';
require_once __DIR__ . '/core/class/AccountModeStore.php';
require_once __DIR__ . '/core/class/DecisionRegister.php';
require_once __DIR__ . '/core/class/EvidenceRegistry.php';
require_once __DIR__ . '/core/class/DolibarrLedger.php';
require_once __DIR__ . '/core/class/EbicsInbox.php';
require_once __DIR__ . '/core/class/FilePeriods.php';
require_once __DIR__ . '/core/class/FileScope.php';
require_once __DIR__ . '/core/class/ListPages.php';
require_once __DIR__ . '/core/class/TimeBudget.php';
require_once __DIR__ . '/core/class/Reconcile/NativeConfirmation.php';

$langs->loadLangs(array('banks', 'bankimport@bankimport'));

$action = GETPOST('action', 'aZ09');
$accountId = GETPOSTINT('accountid');
$registry = new EvidenceRegistry($db);
$register = new DecisionRegister($db);
$refusal = static function (string $code) use ($langs): string {
	return ReconcileScreen::label($langs, ReconcileScreen::KEY_REFUSED, $code);
};
// The files of this account and the chosen ones: one compact parameter (`files`), read and checked here once.
// Links and forms of earlier versions list the ids (`evidence[]`); both reach only files of the account (§39.4).
$loaded = $accountId > 0 ? $registry->loaded($accountId) : array();
$scope = $loaded;
$scopeText = '';
// Without a choice the screen compares the last months, not every file (D2E-c, §39.5).
$periods = new FilePeriods(is_array($loaded) ? $loaded : array(), MatchRules::edgeDays(DolibarrLedger::settings(MatchRules::SETTINGS)));
$defaultScope = false;
if (is_array($loaded)) {
	$fileIds = array_column($loaded, 'evidence');
	$recentFiles = $periods->recent();
	$ticked = array_values(array_filter(array_map('intval', (array) GETPOST('evidence', 'array:int'))));
	$submitted = GETPOSTINT('scope') === 1;
	// "Only the files ticked on this page" leaves out the files on the other pages of the list.
	$onlyTicked = GETPOSTINT('only') === 1;
	$sent = $onlyTicked ? '' : GETPOST('files', 'alphanohtml');
	$scope = FileScope::requested($fileIds, $recentFiles, $sent, $onlyTicked ? '' : GETPOST('shown', 'alphanohtml'), $ticked, $submitted);
	if ($scope === null) {
		$scope = EvidenceRegistry::REFUSED_UNKNOWN_EVIDENCE;
		// Not the default scope: the next form or redirect would take files nobody chose.
		$scopeText = FileScope::NONE;
	} elseif ($sent === FileScope::ALL && !$submitted) {
		$scopeText = FileScope::ALL;
	} elseif ($sent !== '' || ($scope !== $recentFiles && ($ticked !== array() || $submitted))) {
		$scopeText = FileScope::encode($scope, $fileIds);
	} else {
		// The default scope, also confirmed unchanged, and FileScope::ALL stay open: a file loaded later belongs to them.
		$defaultScope = true;
	}
}
$edge = $periods->edge(is_array($scope) ? $scope : array());
$listPages = new ListPages((array) GETPOST('listpage', 'array:int'), ReconcileScreen::ROWS_PER_PAGE);
// What every link and form of the view carries: account, chosen files, page of each list.
$viewState = array('accountid' => (string) $accountId) + ($scopeText === '' ? array() : array('files' => $scopeText));
foreach ($listPages->requested() as $list => $page) {
	$viewState['listpage['.$list.']'] = (string) $page;
}
// Actions end with a redirect to the view, so a reload repeats nothing (D2E-d).
$viewUrl = static function (array $changes = array()) use ($viewState): string {
	return dol_buildpath(ReconcileScreen::PAGE_PATH, 1).'?'.http_build_query($changes + $viewState);
};

/*
 * Actions (POST with a valid token, checked by main.inc.php)
 */
if ($action !== '' && $_SERVER['REQUEST_METHOD'] === 'POST') {
	$note = GETPOST('note', 'alphanohtml');
	// EBICS receipt (docs/specs/odbior-ebics.md §11, §21): every action also needs the fetch right; the file
	// for the ordinary import also the import right (§9). Nothing here talks to the bank.
	if (in_array($action, array('ebicsfetch', 'ebicsprocess', 'ebicsreprocess', 'ebicsdownload'), true)) {
		if (!$user->hasRight('bankimport', EbicsInbox::RIGHT) || ($action === 'ebicsdownload' && !$user->hasRight('bankimport', PageAccess::IMPORT))) {
			accessforbidden();
		}
		$inbox = new EbicsInbox($db);
		$sha = GETPOST('package', 'aZ09');
		if ($action === 'ebicsdownload') {
			$file = $inbox->entryForImport($sha, GETPOSTINT('entry'));
			if (is_array($file)) {
				// Named by its hash, never by the bank's name; read as the ordinary import reads an upload (§9).
				header('Content-Type: application/xml');
				header('X-Content-Type-Options: nosniff');
				header('Content-Disposition: attachment; filename="'.ReconcileScreen::importFileName($file['sha256']).'"');
				header('Content-Length: '.strlen($file['content']));
				print $file['content'];
				exit;
			}
			setEventMessages(ReconcileScreen::ebicsReason($langs, $file), null, 'errors');
		} elseif ($action === 'ebicsfetch') {
			$result = $inbox->requestFetch($user);
			setEventMessages($result === null ? $langs->trans('BANKIMPORT_Ebics_FetchRequested') : ReconcileScreen::ebicsReason($langs, $result), null, $result === null ? 'mesgs' : 'errors');
		} elseif ($action === 'ebicsprocess') {
			$result = $inbox->processNew($user);
			$complete = count(array_filter($result['processed'], static function (array $p): bool {
				return $p['state'] === PackageCheck::STATE_COMPLETE;
			}));
			if ($result['refusal'] !== null) {
				setEventMessages(ReconcileScreen::ebicsReason($langs, $result['refusal']), null, 'errors');
			}
			setEventMessages($langs->trans('BANKIMPORT_Ebics_Processed', count($result['processed']), $complete), null, $complete < count($result['processed']) ? 'warnings' : 'mesgs');
		} else {
			$result = $inbox->reprocess($sha, $user);
			setEventMessages(is_array($result)
				? $langs->trans('BANKIMPORT_Ebics_Reprocessed', ReconcileScreen::label($langs, ReconcileScreen::KEY_EBICS_STATE, $result['state']))
				: ReconcileScreen::ebicsReason($langs, $result), null, is_array($result) && $result['state'] === PackageCheck::STATE_COMPLETE ? 'mesgs' : 'warnings');
		}
		header('Location: '.$viewUrl());
		exit;
	}
	if ($action === 'upload') {
		$file = $_FILES['statement'] ?? array();
		$uploadError = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
		if (in_array($uploadError, array(UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE), true)) {
			setEventMessages($langs->trans('BANKIMPORT_Reconcile_FileTooLarge', BankImport::maxFileSizeLabel()), null, 'errors');
		} elseif ($uploadError !== UPLOAD_ERR_OK || empty($file['tmp_name']) || !is_uploaded_file($file['tmp_name'])) {
			setEventMessages($langs->trans('BANKIMPORT_Choose_file'), null, 'errors');
		} elseif ($file['size'] > BankImport::MAX_FILE_SIZE) {
			setEventMessages($langs->trans('BANKIMPORT_Reconcile_FileTooLarge', BankImport::maxFileSizeLabel()), null, 'errors');
		} else {
			$result = $registry->ingest($accountId, (string) file_get_contents($file['tmp_name']), EvidenceRegistry::CHANNEL_UPLOAD, $user);
			if ($result['refusal'] !== null) {
				setEventMessages($refusal($result['refusal']), null, 'errors');
			} else {
				$registered = count(array_filter(array_column($result['statements'], 'registered')));
				setEventMessages($langs->trans($registered > 0 ? 'BANKIMPORT_Reconcile_Uploaded' : 'BANKIMPORT_Reconcile_AlreadyRegistered', $registered), null, 'mesgs');
				$conflicting = array_filter($result['statements'], static function (array $s): bool {
					return $s['classification'] === StatementFingerprint::CONTENT_CONFLICT;
				});
				if ($conflicting !== array()) {
					setEventMessages($langs->trans('BANKIMPORT_Reconcile_ContentConflicts', count($conflicting)), null, 'warnings');
				}
			}
		}
	} elseif ($action === 'decide' || $action === 'acceptall') {
		if (is_string($scope)) {
			setEventMessages($refusal($scope), null, 'errors');
		} elseif ($action === 'decide') {
			$bank = array_values(array_filter((array) GETPOST('bank', 'array:aZ09'), 'strlen'));
			$lines = array_values(array_filter(array_map('intval', (array) GETPOST('line', 'array:int'))));
			$result = $register->record($accountId, $scope, GETPOST('type', 'aZ09'), $bank, $lines, $note, $user);
			if ($result['refusal'] !== null) {
				// A broken rule names its errors (ManualDecisionValidator and register codes) below the refusal.
				$details = $result['errors'] === array() ? null : array_map($refusal, $result['errors']);
				setEventMessages($refusal($result['refusal']), $details, 'errors');
			} else {
				setEventMessages($langs->trans('BANKIMPORT_Reconcile_DecisionSaved'), null, 'mesgs');
			}
			if ($result['invalidated'] !== array()) {
				setEventMessages($langs->trans('BANKIMPORT_Reconcile_Invalidated', count($result['invalidated'])), null, 'warnings');
			}
		} else {
			$result = $register->acceptProposed($accountId, $scope, TimeBudget::ofRequest(), ReconcileScreen::ACCEPT_ALL_LIMIT, $user, $defaultScope ? $edge : null);
			$tried = $result['accepted'] + $result['refused'];
			if ($result['refusal'] !== null) {
				setEventMessages($refusal($result['refusal']), null, 'errors');
			} elseif ($result['proposed'] > 0 && $tried === 0) {
				setEventMessages($langs->trans('BANKIMPORT_Reconcile_AcceptAllNoTime'), null, 'errors');
			} elseif ($result['proposed'] > $tried) {
				setEventMessages($langs->trans('BANKIMPORT_Reconcile_AcceptAllRepeat', $result['proposed'] - $tried), null, 'warnings');
			}
			if ($result['invalidated'] > 0) {
				setEventMessages($langs->trans('BANKIMPORT_Reconcile_Invalidated', $result['invalidated']), null, 'warnings');
			}
			if ($tried > 0 || ($result['refusal'] === null && $result['proposed'] === 0)) {
				setEventMessages($langs->trans('BANKIMPORT_Reconcile_AcceptedAll', $result['accepted'], $result['refused']), null, $result['refused'] > 0 ? 'warnings' : 'mesgs');
			}
		}
	} elseif ($action === 'revoke') {
		$result = $register->revoke($accountId, GETPOSTINT('decision'), $note, $user);
		setEventMessages($result['refusal'] === null ? $langs->trans('BANKIMPORT_Reconcile_DecisionRevoked') : $refusal($result['refusal']), null, $result['refusal'] === null ? 'mesgs' : 'errors');
	} elseif ($action === 'rebuild') {
		$result = $registry->rebuild($accountId);
		setEventMessages($result === null ? $langs->trans('BANKIMPORT_Reconcile_Rebuilt') : $refusal($result), null, $result === null ? 'mesgs' : 'errors');
	}
	header('Location: '.$viewUrl());
	exit;
}

/*
 * View
 */
llxHeader('', $langs->trans('BANKIMPORT_Reconcile_Title'));
print load_fiche_titre($langs->trans('BANKIMPORT_Reconcile_Title'));

// Accounts of the current entity in reconcile mode (the mode is chosen by an administrator, §4.1).
$modeAccounts = (new AccountModeStore($db))->inMode(AccountModePolicy::MODE_RECONCILE);
$reconcileAccounts = (array) $modeAccounts;
print '<form method="get" action="'.dol_buildpath(ReconcileScreen::PAGE_PATH, 1).'">';
print $langs->trans('BANKIMPORT_Bank_account').' <select name="accountid">';
print '<option value="0">&nbsp;</option>';
foreach ($reconcileAccounts as $a) {
	print '<option value="'.((int) $a['id']).'"'.($a['id'] === $accountId ? ' selected' : '').'>'.dol_escape_htmltag($a['ref'].' - '.$a['label']).'</option>';
}
print '</select> <input type="submit" class="button smallpaddingimp" value="'.$langs->trans('BANKIMPORT_Reconcile_Show').'"></form><br>';
if ($modeAccounts === null) {
	print '<div class="error">'.dol_escape_htmltag($refusal(AccountModeStore::UNREADABLE)).'</div>';
} elseif ($reconcileAccounts === array()) {
	print '<div class="info">'.$langs->trans('BANKIMPORT_Reconcile_NoAccount').'</div>';
}

$hiddenFields = static function (array $values): string {
	$html = '';
	foreach ($values as $name => $value) {
		$html .= '<input type="hidden" name="'.$name.'" value="'.dol_escape_htmltag((string) $value).'">';
	}
	return $html;
};
$hidden = $hiddenFields(array('token' => newToken()) + $viewState);

// EBICS receipt (docs/specs/odbior-ebics.md §11, §21): packages of the EBICS user, not of one account.
if (EbicsInbox::configured()) {
	$inbox = new EbicsInbox($db);
	$canFetch = $user->hasRight('bankimport', EbicsInbox::RIGHT);
	$canImport = $user->hasRight('bankimport', PageAccess::IMPORT);
	$ebicsForm = static function (string $action, string $label, array $fields = array()) use ($hidden, $hiddenFields): string {
		$html = '<form method="post" style="display:inline" action="'.dol_buildpath(ReconcileScreen::PAGE_PATH, 1).'">';
		$html .= $hidden.$hiddenFields(array('action' => $action) + $fields);
		return $html.'<input type="submit" class="button smallpaddingimp" value="'.dol_escape_htmltag($label).'"></form>';
	};
	$ebicsLabel = static function (string $prefix, ?string $code) use ($langs): string {
		return $code === null ? '' : dol_escape_htmltag(ReconcileScreen::label($langs, $prefix, $code));
	};
	$journalTime = static function (string $time): string {
		$moment = strtotime($time);
		return $moment === false ? '' : dol_print_date($moment, 'dayhour', 'tzuser');
	};
	print '<br>'.load_fiche_titre($langs->trans('BANKIMPORT_Ebics_Title'), '', '');

	// "Fetch" only writes a request for the receiver's next run (§4 pkt 2); pending requests and a stale one (§11).
	$pending = $inbox->pendingRequests();
	if ($canFetch) {
		print $ebicsForm('ebicsfetch', $langs->trans('BANKIMPORT_Ebics_Fetch')).' ';
	}
	if (is_string($pending)) {
		print '<div class="error">'.dol_escape_htmltag(ReconcileScreen::ebicsReason($langs, $pending)).'</div>';
	} else {
		print '<span class="opacitymedium">'.$langs->trans('BANKIMPORT_Ebics_PendingRequests', $pending['count']).'</span>';
		if ($pending['warn']) {
			print '<div class="warning">'.$langs->trans('BANKIMPORT_Ebics_RequestsWaiting', (int) $pending['oldestHours']).'</div>';
		}
	}

	// The receiver's journal: its last run and last failure (§6, §11).
	$journal = $inbox->journal();
	if ($journal === null) {
		print '<div class="info">'.$langs->trans('BANKIMPORT_Ebics_NoJournal').'</div>';
	} else {
		if ($journal['lastRun'] === null) {
			print '<div class="warning">'.$langs->trans('BANKIMPORT_Ebics_NoRun').'</div>';
		} else {
			print '<div>'.$langs->trans('BANKIMPORT_Ebics_LastRun', $journalTime($journal['lastRun']['time']), $ebicsLabel(ReconcileScreen::KEY_EBICS_RECEIPT, $journal['lastRun']['event'])).'</div>';
		}
		if ($journal['lastFailure'] !== null) {
			print '<div class="warning">'.$langs->trans('BANKIMPORT_Ebics_LastFailure', $journalTime($journal['lastFailure']['time']), $ebicsLabel(ReconcileScreen::KEY_EBICS_RECEIPT, $journal['lastFailure']['event']), dol_escape_htmltag($journal['lastFailure']['reason'] === null ? '' : ReconcileScreen::ebicsReason($langs, $journal['lastFailure']['reason']))).'</div>';
		}
	}

	// Packages handed over and not yet processed (D63-d: processed on request, not by a GET).
	$new = $inbox->newPackages();
	if (is_string($new)) {
		print '<div class="error">'.dol_escape_htmltag(ReconcileScreen::ebicsReason($langs, $new)).'</div>';
	} elseif ($new !== array()) {
		print '<div class="info">'.$langs->trans('BANKIMPORT_Ebics_NewPackages', count($new)).' ';
		print $canFetch ? $ebicsForm('ebicsprocess', $langs->trans('BANKIMPORT_Ebics_Process')) : '';
		print '</div>';
	}

	$packages = $inbox->packages();
	$offeredForImport = false;
	if (is_string($packages)) {
		print '<div class="error">'.dol_escape_htmltag(ReconcileScreen::ebicsReason($langs, $packages)).'</div>';
		$packages = array();
	}
	print '<table class="noborder centpercent"><tr class="liste_titre"><td>'.$langs->trans('BANKIMPORT_Ebics_Received').'</td>';
	print '<td>'.$langs->trans('BANKIMPORT_Ebics_State').'</td><td>'.$langs->trans('BANKIMPORT_Ebics_Reason').'</td>';
	print '<td class="right">'.$langs->trans('BANKIMPORT_Ebics_Statements').'</td><td>'.$langs->trans('BANKIMPORT_Ebics_Receiver').'</td><td></td></tr>';
	foreach ($packages as $package) {
		$receipt = $journal['packages'][$package['sha256']] ?? null;
		print '<tr class="oddeven"><td title="'.dol_escape_htmltag($package['sha256']).'">'.dol_print_date($db->jdate($package['received']), 'dayhour').'</td>';
		print '<td>'.$ebicsLabel(ReconcileScreen::KEY_EBICS_STATE, $package['state']).($package['stale'] ? ' ('.$langs->trans('BANKIMPORT_Ebics_Interrupted').')' : '').'</td>';
		print '<td>'.($package['reason'] === null ? '' : dol_escape_htmltag(ReconcileScreen::ebicsReason($langs, $package['reason'])))
			.($package['reasonEntry'] === null ? '' : ' '.$langs->trans('BANKIMPORT_Ebics_InFile', $package['reasonEntry'] + 1)).'</td>';
		print '<td class="right">'.$package['statements'].'</td>';
		print '<td>'.($receipt === null ? '' : $ebicsLabel(ReconcileScreen::KEY_EBICS_RECEIPT, $receipt['receipt'])).'</td><td>';
		if ($canFetch && (in_array($package['state'], EbicsInbox::REPROCESSABLE, true) || $package['stale'])) {
			print $ebicsForm('ebicsreprocess', $langs->trans('BANKIMPORT_Ebics_Reprocess'), array('package' => $package['sha256']));
		}
		foreach ($package['entries'] as $entry) {
			if ($canFetch && $canImport && $entry['manualImport'] && $package['state'] === PackageCheck::STATE_COMPLETE) {
				$offeredForImport = true;
				print ' '.$ebicsForm('ebicsdownload', $langs->trans('BANKIMPORT_Ebics_DownloadForImport', $entry['index'] + 1), array('package' => $package['sha256'], 'entry' => $entry['index']));
			}
		}
		print '</td></tr>';
	}
	if ($packages === array()) {
		print '<tr class="oddeven"><td colspan="6"><span class="opacitymedium">'.$langs->trans('BANKIMPORT_Reconcile_None').'</span></td></tr>';
	}
	print '</table>';
	if ($offeredForImport) {
		print '<div class="info">'.$langs->trans('BANKIMPORT_Ebics_ImportHint').'</div>';
	}
}

$ledger = $accountId > 0 ? DolibarrLedger::open($db, $accountId) : null;
if (is_string($ledger)) {
	print '<div class="error">'.dol_escape_htmltag($refusal($ledger)).'</div>';
	$ledger = null;
}

if ($ledger !== null) {
	$account = $ledger->account();
	$currency = $account->currency;
	$amount = static function (?int $minor) use ($langs, $currency): string {
		return $minor === null ? '' : price(Money::toDecimal($minor, $currency), 0, $langs, 1, -1, -1, $currency);
	};
	$day = static function (?string $date): string {
		return $date === null ? '' : dol_print_date(dol_stringtotime($date, 1), 'day', 'gmt');
	};
	$text = static function (string $value) use ($account): string {
		$shown = ReconcileScreen::displayText($value, $account);
		return '<span title="'.dol_escape_htmltag($shown).'">'.dol_escape_htmltag(dol_trunc($shown, ReconcileScreen::DESCRIPTION_LENGTH)).'</span>';
	};
	$label = static function (string $prefix, ?string $code) use ($langs): string {
		return $code === null ? '' : dol_escape_htmltag(ReconcileScreen::label($langs, $prefix, $code));
	};
	// Links to the other pages of a long list, below it; the lists of a decision can also be shown whole.
	$openLists = array('ambiguous', 'conflicts', 'missinginledger', 'missinginstatement', 'intransit');
	$pager = static function (string $list, int $count) use ($listPages, $openLists, $viewUrl, $langs): void {
		$links = $listPages->links($list, $count);
		if ($links === array()) {
			return;
		}
		$current = $listPages->current($list, $count);
		print '<div class="right">'.$langs->trans('BANKIMPORT_Reconcile_Page', $count, end($links));
		foreach (in_array($list, $openLists, true) ? array_merge($links, array(ListPages::ALL)) : $links as $page) {
			$name = $page === ListPages::ALL ? $langs->trans('BANKIMPORT_Reconcile_AllRows') : (string) $page;
			print ' '.($page === $current ? '<strong>'.$name.'</strong>' : '<a href="'.dol_escape_htmltag($viewUrl(array('listpage['.$list.']' => $page))).'">'.$name.'</a>');
		}
		print '</div>';
	};
	$section = static function (string $key) use ($langs): void {
		print '<br>'.load_fiche_titre($langs->trans($key), '', '');
	};
	$none = static function (int $columns) use ($langs): void {
		print '<tr class="oddeven"><td colspan="'.$columns.'"><span class="opacitymedium">'.$langs->trans('BANKIMPORT_Reconcile_None').'</span></td></tr>';
	};

	// Upload of a bank file (camt.053 or camt.054) into the archive of this account.
	print '<form method="post" enctype="multipart/form-data" action="'.dol_buildpath(ReconcileScreen::PAGE_PATH, 1).'">';
	print $hidden.'<input type="hidden" name="action" value="upload"><input type="hidden" name="uploadform" value="1">';
	print $langs->trans('BANKIMPORT_Reconcile_LoadFile').' <input type="file" name="statement" accept=".xml,text/xml,application/xml" required> ';
	print '<input type="submit" class="button smallpaddingimp" value="'.$langs->trans('BANKIMPORT_Reconcile_Load').'"></form>';

	// Register state: headers of another fingerprint recipe need a rebuild (D2C-o); content conflicts.
	$conflicts = $registry->conflicts($accountId);
	if ($conflicts === EvidenceRegistry::REFUSED_REBUILD_NEEDED) {
		print '<div class="warning">'.dol_escape_htmltag($refusal($conflicts));
		print ' <form method="post" style="display:inline" action="'.dol_buildpath(ReconcileScreen::PAGE_PATH, 1).'">'.$hidden;
		print '<input type="hidden" name="action" value="rebuild"><input type="submit" class="button smallpaddingimp" value="'.$langs->trans('BANKIMPORT_Reconcile_Rebuild').'"></form></div>';
	} elseif (is_string($conflicts)) {
		print '<div class="error">'.dol_escape_htmltag($refusal($conflicts)).'</div>';
	} elseif ($conflicts !== array()) {
		print '<div class="warning">'.$langs->trans('BANKIMPORT_Reconcile_ContentConflicts', count($conflicts)).'</div>';
	}

	// Files loaded for the account: the scope of the run.
	$section('BANKIMPORT_Reconcile_Evidence');
	if (is_string($loaded)) {
		print '<div class="error">'.dol_escape_htmltag($refusal($loaded)).'</div>';
		$loaded = array();
		$fileIds = array();
	} elseif (is_string($scope)) {
		print '<div class="error">'.dol_escape_htmltag($refusal($scope)).'</div>';
	}
	$chosen = is_array($scope) ? $scope : array();
	// Years of the loaded statements as ready choices, so nobody ticks hundreds of daily files.
	$years = $periods->byYear();
	// Another scope has other lists, so their pages start again.
	$filesUrl = static function (string $files) use ($accountId): string {
		return dol_escape_htmltag(dol_buildpath(ReconcileScreen::PAGE_PATH, 1).'?'.http_build_query(array('accountid' => $accountId) + ($files === '' ? array() : array('files' => $files))));
	};
	if (count($years) > 1) {
		print '<div>'.$langs->trans('BANKIMPORT_Reconcile_FilesOf').' <a href="'.$filesUrl('').'">'.$langs->trans('BANKIMPORT_Reconcile_RecentFiles', FilePeriods::DEFAULT_MONTHS).'</a>';
		foreach ($years as $year => $ids) {
			print ' · <a href="'.$filesUrl(FileScope::encode($ids, $fileIds)).'">'.((int) $year).'</a>';
		}
		print ' · <a href="'.$filesUrl(FileScope::ALL).'">'.$langs->trans('BANKIMPORT_Reconcile_AllFiles').'</a></div>';
	}
	// Nothing is left out silently: which period this is, how many statements are not part of it (§39.5).
	$omittedTexts = array();
	if ($edge->omittedStatements() > 0) {
		$period = $periods->recentPeriod();
		$omittedTexts[] = $defaultScope && $period !== null
			? $langs->trans('BANKIMPORT_Reconcile_RecentOnly', FilePeriods::DEFAULT_MONTHS, $day($period[0]), $day($period[1]), $edge->omittedStatements())
			: $langs->trans('BANKIMPORT_Reconcile_ChosenOnly', $edge->omittedStatements());
	}
	if ($edge->omittedNotifications() > 0) {
		$omittedTexts[] = $langs->trans('BANKIMPORT_Reconcile_NotificationsOmitted', $edge->omittedNotifications());
	}
	if ($chosen !== array() && $omittedTexts !== array()) {
		print '<div class="info">'.implode('<br>', $omittedTexts);
		print ' <a class="button smallpaddingimp" href="'.$filesUrl(FileScope::ALL).'">'.$langs->trans('BANKIMPORT_Reconcile_CompareAll').'</a></div>';
	}
	$shownFiles = $listPages->slice('files', $loaded);
	print '<form method="get" action="'.dol_buildpath(ReconcileScreen::PAGE_PATH, 1).'">';
	print $hiddenFields($viewState + array('scope' => 1, 'shown' => FileScope::encode(array_column($shownFiles, 'evidence'), $fileIds)));
	print '<table class="noborder centpercent"><tr class="liste_titre"><td></td><td>'.$langs->trans('BANKIMPORT_Reconcile_LoadedOn').'</td><td>'.$langs->trans('BANKIMPORT_Reconcile_Message').'</td>';
	print '<td>'.$langs->trans('BANKIMPORT_Reconcile_Statement').'</td><td>'.$langs->trans('BANKIMPORT_Reconcile_Period').'</td></tr>';
	$isChosen = array_flip($chosen);
	foreach ($shownFiles as $file) {
		print '<tr class="oddeven"><td><input type="checkbox" name="evidence[]" value="'.$file['evidence'].'"'.(isset($isChosen[$file['evidence']]) ? ' checked' : '').'></td>';
		print '<td>'.dol_print_date($db->jdate($file['date']), 'dayhour').'</td><td>'.dol_escape_htmltag($file['messageType']).' ('.$label(ReconcileScreen::KEY_CHANNEL, $file['channel']).')</td><td>';
		print implode('<br>', array_map(static function (array $s) use ($text): string {
			return $text((string) $s['statementId']).($s['seq'] === null ? '' : ' #'.dol_escape_htmltag($s['seq']));
		}, $file['statements']));
		print '</td><td>'.implode('<br>', array_map(static function (array $s) use ($day): string {
			return $day($s['dateFrom']).' – '.$day($s['dateTo']);
		}, $file['statements'])).'</td></tr>';
	}
	if ($loaded === array()) {
		$none(5);
	}
	print '</table>';
	$pager('files', count($loaded));
	print '<input type="submit" class="button smallpaddingimp" value="'.$langs->trans('BANKIMPORT_Reconcile_Recalculate').'">';
	if (count($shownFiles) < count($loaded)) {
		// The files on the other pages keep their choice; the second button leaves them out.
		print ' <button type="submit" class="button smallpaddingimp" name="only" value="1">'.$langs->trans('BANKIMPORT_Reconcile_OnlyThisPage').'</button>';
		print ' <span class="opacitymedium">'.$langs->trans('BANKIMPORT_Reconcile_FilesChosen', count($chosen), count($loaded)).'</span>';
	}
	print '</form>';
	if ($scope === array() && $loaded !== array()) {
		print '<div class="info">'.$langs->trans('BANKIMPORT_Reconcile_NoFileSelected').'</div>';
	}

	$outcome = $chosen === array() ? null : $register->result($accountId, $chosen);
	if ($outcome !== null && $outcome->status !== ReconcileOutcome::STATUS_COMPUTED) {
		print '<br><div class="error">'.dol_escape_htmltag($refusal((string) $outcome->refusal)).'</div>';
	}

	if ($outcome !== null) {
		// Files the parser refused, and the checks of every statement and notification (§6).
		$section('BANKIMPORT_Reconcile_Checks');
		print '<table class="noborder centpercent"><tr class="liste_titre"><td>'.$langs->trans('BANKIMPORT_Reconcile_Statement').'</td>';
		print '<td>'.$langs->trans('BANKIMPORT_Verification_Check').'</td><td>'.$langs->trans('BANKIMPORT_Verification_Status').'</td>';
		print '<td>'.$langs->trans('BANKIMPORT_Verification_Detail').'</td></tr>';
		// Formatted when shown: years of files have thousands of checks.
		$rows = array();
		foreach ($outcome->files as $file) {
			foreach ($file['errors'] as $error) {
				$where = array_diff_key($error, array('code' => true));
				$rows[] = static function () use ($file, $error, $where, $label): string {
					return '<tr class="oddeven"><td>#'.((int) $file['file']).'</td><td colspan="2">'.$label(ReconcileScreen::KEY_FILE_ERROR, (string) $error['code']).'</td>'
						.'<td>'.dol_escape_htmltag(implode(' ', $where)).'</td></tr>';
				};
			}
		}
		// A gap of the balances between two chosen statements says nothing when a statement between them is left out.
		$gapOmitted = static function (array $check) use ($edge, $periods, $chosen): bool {
			return $edge->omittedStatements() > 0 && $check['check'] === 'continuity' && $check['status'] === StatementChecks::STATUS_MISMATCH
				&& $periods->omittedBetween($chosen, substr((string) $check['detail'], strlen(StatementChecks::GAP_FROM_STATEMENT)), (string) $check['stmt']);
		};
		$checkCount = 0;
		foreach (array_merge($outcome->statements, array(array('statementId' => '', 'checks' => $outcome->continuity))) as $statement) {
			foreach ($statement['checks'] as $check) {
				if ($check['status'] === StatementChecks::STATUS_OK) {
					$checkCount++;
					continue;
				}
				$rows[] = static function () use ($check, $gapOmitted, $amount, $label, $text, $langs): string {
					$unknown = $gapOmitted($check);
					$shown = static function ($value) use ($check, $amount): string {
						return is_int($value) && in_array($check['check'], StatementChecks::AMOUNT_CHECKS, true) ? $amount($value) : (string) $value;
					};
					$compared = is_int($check['expected']) || is_int($check['actual'])
						? $langs->trans('BANKIMPORT_Reconcile_ExpectedActual', $shown($check['expected']), $shown($check['actual'])) : '';
					return '<tr class="oddeven"><td>'.$text((string) $check['stmt']).'</td><td>'.$label(ReconcileScreen::KEY_CHECK, $check['check']).'</td>'
						.'<td>'.$label(ReconcileScreen::KEY_STATUS, $unknown ? StatementChecks::STATUS_SKIPPED : $check['status']).'</td>'
						.'<td>'.$label(ReconcileScreen::KEY_CHECK_DETAIL, (string) $check['detail']).' '.$text((string) $check['ref']).' '.dol_escape_htmltag($compared)
						.($unknown ? ' '.$langs->trans('BANKIMPORT_Reconcile_MaybeOmitted') : '').'</td></tr>';
				};
			}
		}
		foreach ((array) ($outcome->link['unlinked'] ?? array()) as $unlinked) {
			$rows[] = static function () use ($unlinked, $edge, $label, $text, $langs): string {
				return '<tr class="oddeven"><td>'.$text((string) $unlinked['notificationId']).'</td><td>'.$langs->trans('BANKIMPORT_Reconcile_NotificationUnlinked').'</td>'
					.'<td></td><td>'.$label(ReconcileScreen::KEY_UNLINKED, (string) ($unlinked['reason'] ?? ''))
					.($edge->omittedStatements() > 0 && ($unlinked['reason'] ?? '') === CamtDetailLinker::REASON_NO_MATCH ? ' '.$langs->trans('BANKIMPORT_Reconcile_MaybeOmitted') : '').'</td></tr>';
			};
		}
		foreach ((array) ($outcome->link['conflicts'] ?? array()) as $linkConflict) {
			$rows[] = static function () use ($linkConflict, $label, $text): string {
				return '<tr class="oddeven"><td>'.$text((string) $linkConflict['notificationId']).'</td><td>'.$label(ReconcileScreen::KEY_CONFLICT, (string) $linkConflict['type']).'</td><td></td><td></td></tr>';
			};
		}
		foreach ($listPages->slice('checks', $rows) as $row) {
			print $row();
		}
		print '<tr class="oddeven"><td colspan="4"><span class="opacitymedium">'.$langs->trans('BANKIMPORT_Reconcile_ChecksOk', $checkCount).'</span></td></tr>';
		print '</table>';
		$pager('checks', count($rows));
	}

	if ($outcome !== null && $outcome->status === ReconcileOutcome::STATUS_COMPUTED) {
		$match = $outcome->match;
		$positions = $outcome->positions;
		$decisions = $register->effective($accountId);
		$history = $register->history($accountId);
		$decisions = is_string($decisions) ? array() : $decisions;
		$historyById = is_string($history) ? array() : array_column($history, null, 'id');

		// Rows of a list of groups: a group with several positions and lines takes one row for each.
		$groupRows = static function (array $groups): array {
			$rows = array();
			foreach ($groups as $group) {
				for ($row = 0, $count = max(1, count($group['bankIdentities']), count($group['ledgerLineIds'])); $row < $count; $row++) {
					$rows[] = array($group, $group['bankIdentities'][$row] ?? null, $group['ledgerLineIds'][$row] ?? null, $row === 0);
				}
			}
			return $rows;
		};
		$lists = array('pairs' => $match->pairs, 'ambiguous' => $groupRows($match->ambiguous), 'conflicts' => $groupRows($match->conflicts),
			'missinginledger' => $match->missingInLedger, 'missinginstatement' => $match->missingInStatement, 'intransit' => $match->inTransit,
			'elsewhere' => $match->reconciledElsewhere, 'excluded' => $match->excluded, 'batches' => $match->batches, 'decisions' => $decisions);
		$shown = array();
		foreach ($lists as $list => $listRows) {
			$shown[$list] = $listPages->slice($list, $listRows);
		}

		// Lines of the shown rows with their labels; the run has read its own lines already.
		$lineIds = array_merge(array_column($shown['ambiguous'], 2), array_column($shown['conflicts'], 2));
		foreach (array('pairs', 'missinginstatement', 'intransit', 'elsewhere', 'excluded') as $list) {
			$lineIds = array_merge($lineIds, array_column($shown[$list], 'ledgerLineId'));
		}
		$lineIds = array_values(array_unique(array_filter($lineIds)));
		$lines = array();
		foreach ($outcome->ledgerLines as $line) {
			$lines[$line->id] = $line;
		}
		$linesRead = true;
		try {
			foreach ($ledger->linesById(array_values(array_diff($lineIds, array_keys($lines)))) as $line) {
				$lines[$line->id] = $line;
			}
			$labels = $ledger->labels($lineIds);
		} catch (\RuntimeException $e) {
			$lines = array();
			$labels = array();
			$linesRead = false;
			print '<div class="error">'.dol_escape_htmltag($refusal(AccountModeStore::UNREADABLE)).'</div>';
		}

		// Link to Dolibarr's card of a line; a label Dolibarr writes as `(TranslationKey)` is translated,
		// as on Dolibarr's own bank pages.
		$lineLink = static function (int $lineId): string {
			return '<a href="'.DOL_URL_ROOT.ReconcileScreen::LINE_CARD.$lineId.'">'.$lineId.'</a>';
		};
		$lineLabel = static function (string $value) use ($langs): string {
			return preg_match('/^\((.*)\)$/', $value, $key) === 1 ? $langs->trans($key[1]) : $value;
		};

		// Date of an item; an open one near statements outside the scope may belong to an entry this run does not see.
		$itemDay = static function (string $date, bool $open) use ($edge, $day, $langs): string {
			return $day($date).($open && $edge->isNear($date) ? ' <span class="opacitymedium" title="'.dol_escape_htmltag($langs->trans('BANKIMPORT_Reconcile_NearOmittedHelp')).'">'.$langs->trans('BANKIMPORT_Reconcile_NearOmitted').'</span>' : '');
		};

		// Cells of a bank position (date, amount, description) and of a line (link, date, amount, label).
		$bankCells = static function (string $identity, bool $open = true) use ($positions, $itemDay, $amount, $text, $label): string {
			$position = $positions->find($identity);
			if ($position === null) {
				return '<td colspan="3"><span class="opacitymedium">'.$label(ReconcileScreen::KEY_REFUSED, DecisionRegister::ERROR_UNKNOWN_BANK_ITEM).'</span></td>';
			}
			$description = $positions->description($identity);
			$level = $position['level'] === ReconcileEngine::LEVEL_DETAIL ? $label(ReconcileScreen::KEY_LEVEL, $position['level']).' · ' : '';
			return '<td>'.$itemDay($position['bookingDate'], $open).'</td><td class="right nowraponall">'.$amount($position['amountMinor']).'</td>'
				.'<td>'.$level.$text(ReconcileScreen::describe($description['name'], $description['text'])).'</td>';
		};
		$lineCells = static function (int $lineId, bool $open = true) use ($lines, $labels, $itemDay, $amount, $text, $lineLink, $lineLabel): string {
			$line = $lines[$lineId] ?? null;
			$link = $lineLink($lineId);
			if (!$line instanceof LedgerLine) {
				return '<td>'.$link.'</td><td colspan="3"></td>';
			}
			return '<td>'.$link.'</td><td>'.$itemDay($line->operationDate, $open).'</td><td class="right nowraponall">'.$amount($line->amountMinor).'</td>'
				.'<td>'.$text($lineLabel($labels[$lineId] ?? '')).'</td>';
		};
		$flags = static function (array $codes) use ($label): string {
			return implode(', ', array_map(static function (string $flag) use ($label): string {
				return $label(ReconcileScreen::KEY_FLAG, $flag);
			}, $codes));
		};
		$pairForm = static function (string $type, string $identity, int $lineId, string $buttonKey) use ($hidden, $langs): string {
			return '<form method="post" style="display:inline" action="'.dol_buildpath(ReconcileScreen::PAGE_PATH, 1).'">'.$hidden
				.'<input type="hidden" name="action" value="decide"><input type="hidden" name="type" value="'.$type.'">'
				.'<input type="hidden" name="bank[]" value="'.dol_escape_htmltag($identity).'"><input type="hidden" name="line[]" value="'.$lineId.'">'
				.'<input type="submit" class="button smallpaddingimp" value="'.$langs->trans($buttonKey).'"></form>';
		};
		$bankHead = '<td>'.$langs->trans('BANKIMPORT_Reconcile_BookingDate').'</td><td class="right">'.$langs->trans('BANKIMPORT_Preview_Col_Amount').'</td><td>'.$langs->trans('BANKIMPORT_Reconcile_Description').'</td>';
		$lineHead = '<td>'.$langs->trans('BANKIMPORT_Reconcile_Line').'</td><td>'.$langs->trans('BANKIMPORT_Preview_Col_Date').'</td><td class="right">'.$langs->trans('BANKIMPORT_Preview_Col_Amount').'</td><td>'.$langs->trans('BANKIMPORT_Preview_Col_Label').'</td>';

		// Rules and period of this run (constants of the module, D2E-h).
		$section('BANKIMPORT_Reconcile_Rules');
		print '<table class="noborder centpercent">';
		foreach ($outcome->rules->toArray() as $rule => $value) {
			print '<tr class="oddeven"><td>'.$label(ReconcileScreen::KEY_RULE, $rule).'</td><td>'.dol_escape_htmltag(is_int($value) ? (string) $value : $day((string) $value)).'</td></tr>';
		}
		print '</table>';

		// Pairs: proposals of the engine and confirmed decisions.
		$section('BANKIMPORT_Reconcile_Pairs');
		$proposals = array_values(array_filter($match->pairs, static function (array $p): bool {
			return $p['state'] === ReconcileEngine::STATE_PROPOSED;
		}));
		$nearOmitted = count($proposals) - count($edge->pairsInside($proposals, $positions, $outcome->ledgerLines));
		// Who chooses files decides about all their pairs; the default scope leaves the pairs at its edge to a look.
		$proposed = count($proposals) - ($defaultScope ? $nearOmitted : 0);
		if ($proposed > 0) {
			print '<form method="post" action="'.dol_buildpath(ReconcileScreen::PAGE_PATH, 1).'">'.$hidden;
			print '<input type="hidden" name="action" value="acceptall"><input type="submit" class="button" value="'.$langs->trans('BANKIMPORT_Reconcile_AcceptAll', $proposed).'"></form>';
		}
		if ($nearOmitted > 0) {
			print '<div class="info">'.$langs->trans($defaultScope ? 'BANKIMPORT_Reconcile_AcceptAllNotNearOmitted' : 'BANKIMPORT_Reconcile_AcceptAllNearOmitted', $nearOmitted).'</div>';
		}
		print '<table class="noborder centpercent"><tr class="liste_titre">'.$bankHead.$lineHead.'<td>'.$langs->trans('BANKIMPORT_Reconcile_Basis').'</td><td>'.$langs->trans('BANKIMPORT_Preview_Col_Status').'</td><td></td></tr>';
		foreach ($shown['pairs'] as $pair) {
			$open = $pair['state'] === ReconcileEngine::STATE_PROPOSED;
			print '<tr class="oddeven">'.$bankCells($pair['bankIdentity'], $open).$lineCells($pair['ledgerLineId'], $open);
			print '<td>'.$label(ReconcileScreen::KEY_BASIS, $pair['basis']).'</td><td>'.$label(ReconcileScreen::KEY_STATE, $pair['state']).'</td><td class="nowraponall">';
			if ($open) {
				print $pairForm(PriorAssignment::TYPE_ACCEPT, $pair['bankIdentity'], $pair['ledgerLineId'], 'BANKIMPORT_Reconcile_Accept').' ';
				print $pairForm(PriorAssignment::TYPE_REJECT, $pair['bankIdentity'], $pair['ledgerLineId'], 'BANKIMPORT_Reconcile_Reject');
			} elseif ($pair['decisionId'] !== null) {
				print '#'.((int) $pair['decisionId']);
			}
			print '</td></tr>';
		}
		if ($match->pairs === array()) {
			$none(9);
		}
		print '</table>';
		$pager('pairs', count($lists['pairs']));

		// Confirmation in Dolibarr's own reconcile list (§10): BankImport only reads `rappro` and `num_releve`
		// and links to the list; the core writes them when the user presses "Reconcile" there.
		// Without the lines (read error shown above) the state would read as a fact: no section then.
		if ($linesRead) {
			$section('BANKIMPORT_Reconcile_Native');
			$native = NativeConfirmation::state($outcome, $lines, DolibarrLedger::settings(NativeConfirmation::SETTINGS));
			$nativeReason = static function (string $code) use ($langs): string {
				// Every reason text may name the column length (statement_number_too_long does).
				return $langs->trans(ReconcileScreen::KEY_NATIVE.$code, NativeConfirmation::MAX_NUMBER_LENGTH);
			};
			print '<table class="noborder centpercent">';
			print '<tr class="oddeven"><td>'.$langs->trans('BANKIMPORT_Reconcile_NativeConfirmed', count($native['confirmed']), count($native['accepted'])).'</td></tr>';
			foreach ($listPages->slice('othernumber', array_keys($native['otherNumber'])) as $lineId) {
				$number = $native['otherNumber'][$lineId];
				// The number is a text typed in Dolibarr: escaped once, outside trans() (which would encode it again).
				print '<tr class="oddeven"><td class="warning">'.$lineLink($lineId).' '.dol_escape_htmltag($langs->transnoentitiesnoconv('BANKIMPORT_Reconcile_NativeOtherNumber', $number)).'</td></tr>';
			}
			print '<tr class="oddeven"><td>'.($native['number'] === null
				? $nativeReason($native['numberRefusal'])
				: $langs->trans('BANKIMPORT_Reconcile_ProposedNumber').': <strong>'.dol_escape_htmltag($native['number']).'</strong>').'</td></tr>';
			print '<tr class="oddeven"><td>';
			$link = null;
			if ($native['linkRefusal'] === null) {
				try {
					$link = NativeConfirmation::link($accountId, $native, $ledger->lines($native['window'][0], $native['window'][1]));
				} catch (\RuntimeException $e) {
					print '<div class="error">'.dol_escape_htmltag($refusal(AccountModeStore::UNREADABLE)).'</div>';
				}
			} else {
				print $nativeReason($native['linkRefusal']);
			}
			if ($link !== null) {
				print '<span class="opacitymedium">'.$langs->trans('BANKIMPORT_Reconcile_NativeHelp').'</span><br>';
				print '<a class="butAction" href="'.dol_escape_htmltag(ReconcileScreen::nativeListUrl(DOL_URL_ROOT, $link['query'])).'">';
				print $langs->trans('BANKIMPORT_Reconcile_OpenNative', count($native['pending'])).'</a>';
				if (!$link['ticked']) {
					print '<div class="info">'.$langs->trans('BANKIMPORT_Reconcile_NativeTickByHand', count($native['pending'])).' '.implode(', ', array_map($lineLink, $listPages->slice('pending', $native['pending']))).'</div>';
					$pager('pending', count($native['pending']));
				}
				if (!$user->hasRight(ReconcileScreen::NATIVE_RIGHT[0], ReconcileScreen::NATIVE_RIGHT[1])) {
					print '<div class="warning">'.$langs->trans('BANKIMPORT_Reconcile_NativeNeedsRight').'</div>';
				}
			}
			print '</td></tr></table>';
			$pager('othernumber', count($native['otherNumber']));
		}

		// Open items in one form: select positions and lines, then record a decision about them (§7.6).
		print '<form method="post" action="'.dol_buildpath(ReconcileScreen::PAGE_PATH, 1).'">'.$hidden.'<input type="hidden" name="action" value="decide">';
		$bankBox = static function (string $identity): string {
			return '<td><input type="checkbox" name="bank[]" value="'.dol_escape_htmltag($identity).'"></td>';
		};
		$lineBox = static function (int $lineId): string {
			return '<td><input type="checkbox" name="line[]" value="'.$lineId.'"></td>';
		};

		$section('BANKIMPORT_Reconcile_Ambiguous');
		print '<table class="noborder centpercent"><tr class="liste_titre"><td></td>'.$bankHead.'<td></td>'.$lineHead.'</tr>';
		foreach ($shown['ambiguous'] as [, $identity, $lineId]) {
			print '<tr class="oddeven">'.($identity === null ? '<td colspan="4"></td>' : $bankBox($identity).$bankCells($identity));
			print $lineId === null ? '<td colspan="5"></td>' : $lineBox($lineId).$lineCells($lineId);
			print '</tr>';
		}
		if ($match->ambiguous === array()) {
			$none(10);
		}
		print '</table>';
		$pager('ambiguous', count($lists['ambiguous']));

		$section('BANKIMPORT_Reconcile_Conflicts');
		print '<table class="noborder centpercent"><tr class="liste_titre"><td>'.$langs->trans('BANKIMPORT_Reconcile_Conflict').'</td><td></td>'.$bankHead.'<td></td>'.$lineHead.'</tr>';
		foreach ($shown['conflicts'] as $index => [$conflict, $identity, $lineId, $first]) {
			$what = $label(ReconcileScreen::KEY_CONFLICT, $conflict['type']);
			$what .= $conflict['attribute'] === null ? '' : ' · '.$label(ReconcileScreen::KEY_ATTRIBUTE, $conflict['attribute']);
			$what .= $conflict['deltaMinor'] === null ? '' : ' · '.$amount($conflict['deltaMinor']);
			$what .= $conflict['decisionId'] === null ? '' : ' · #'.((int) $conflict['decisionId']);
			// Named on its first row, and again where a page starts in the middle of it.
			print '<tr class="oddeven"><td>'.($first || $index === 0 ? $what : '').'</td>'.($identity === null ? '<td colspan="4"></td>' : $bankBox($identity).$bankCells($identity));
			print $lineId === null ? '<td colspan="5"></td>' : $lineBox($lineId).$lineCells($lineId);
			print '</tr>';
		}
		if ($match->conflicts === array()) {
			$none(11);
		}
		print '</table>';
		$pager('conflicts', count($lists['conflicts']));

		$section('BANKIMPORT_Reconcile_MissingInLedger');
		print '<table class="noborder centpercent"><tr class="liste_titre"><td></td>'.$bankHead.'<td>'.$langs->trans('BANKIMPORT_Reconcile_Flags').'</td></tr>';
		foreach ($shown['missinginledger'] as $item) {
			print '<tr class="oddeven">'.$bankBox($item['bankIdentity']).$bankCells($item['bankIdentity']).'<td>'.$flags($item['flags']).'</td></tr>';
		}
		if ($match->missingInLedger === array()) {
			$none(5);
		}
		print '</table>';
		$pager('missinginledger', count($lists['missinginledger']));

		foreach (array('BANKIMPORT_Reconcile_MissingInStatement' => 'missinginstatement', 'BANKIMPORT_Reconcile_InTransit' => 'intransit') as $title => $list) {
			$section($title);
			print '<table class="noborder centpercent"><tr class="liste_titre"><td></td>'.$lineHead.'<td>'.$langs->trans('BANKIMPORT_Reconcile_Flags').'</td></tr>';
			foreach ($shown[$list] as $item) {
				print '<tr class="oddeven">'.$lineBox($item['ledgerLineId']).$lineCells($item['ledgerLineId']).'<td>'.$flags($item['flags']).'</td></tr>';
			}
			if ($lists[$list] === array()) {
				$none(6);
			}
			print '</table>';
			$pager($list, count($lists[$list]));
		}

		// The decision about the selected items.
		if (array_filter($openLists, static function (string $list) use ($shown, $lists): bool {
			return count($shown[$list]) < count($lists[$list]);
		}) !== array()) {
			print '<br><div class="info">'.$langs->trans('BANKIMPORT_Reconcile_TicksOfThisPage').'</div>';
		}
		print '<br><div class="center">'.$langs->trans('BANKIMPORT_Reconcile_DecideSelected').' <select name="type">';
		foreach (array(PriorAssignment::TYPE_MANUAL_PAIR, PriorAssignment::TYPE_MANUAL_GROUP, PriorAssignment::TYPE_EXPLAINED, PriorAssignment::TYPE_REJECT) as $type) {
			print '<option value="'.$type.'">'.$label(ReconcileScreen::KEY_DECISION, $type).'</option>';
		}
		print '</select> <input type="text" name="note" maxlength="'.DecisionRegister::NOTE_MAX_LENGTH.'" size="40" placeholder="'.dol_escape_htmltag($langs->trans('BANKIMPORT_Reconcile_Note')).'"> ';
		print '<input type="submit" class="button" value="'.$langs->trans('BANKIMPORT_Reconcile_Record').'"></div>';
		print '<div class="opacitymedium center">'.$langs->trans('BANKIMPORT_Reconcile_NoteHelp').'</div></form>';

		$section('BANKIMPORT_Reconcile_ReconciledElsewhere');
		print '<table class="noborder centpercent"><tr class="liste_titre">'.$lineHead.'</tr>';
		foreach ($shown['elsewhere'] as $item) {
			print '<tr class="oddeven">'.$lineCells($item['ledgerLineId'], false).'</tr>';
		}
		if ($match->reconciledElsewhere === array()) {
			$none(4);
		}
		print '</table>';
		$pager('elsewhere', count($lists['elsewhere']));

		$section('BANKIMPORT_Reconcile_Excluded');
		print '<table class="noborder centpercent"><tr class="liste_titre">'.$bankHead.$lineHead.'<td>'.$langs->trans('BANKIMPORT_Reconcile_Reason').'</td></tr>';
		foreach ($shown['excluded'] as $item) {
			print '<tr class="oddeven">'.($item['bankIdentity'] === null ? '<td colspan="3"></td>' : $bankCells($item['bankIdentity']));
			print ($item['ledgerLineId'] === null ? '<td colspan="4"></td>' : $lineCells($item['ledgerLineId'])).'<td>'.$label(ReconcileScreen::KEY_EXCLUDED, $item['reason']).'</td></tr>';
		}
		if ($match->excluded === array()) {
			$none(8);
		}
		print '</table>';
		$pager('excluded', count($lists['excluded']));

		$section('BANKIMPORT_Reconcile_Batches');
		print '<table class="noborder centpercent"><tr class="liste_titre">'.$bankHead.'<td>'.$langs->trans('BANKIMPORT_Preview_Col_Status').'</td><td>'.$langs->trans('BANKIMPORT_Reconcile_PairedDetails').'</td></tr>';
		foreach ($shown['batches'] as $batch) {
			print '<tr class="oddeven">'.$bankCells($batch['bankIdentity']).'<td>'.$label(ReconcileScreen::KEY_BATCH, $batch['state']).'</td>';
			print '<td>'.((int) $batch['pairedCount']).' / '.((int) $batch['detailCount']).'</td></tr>';
		}
		if ($match->batches === array()) {
			$none(5);
		}
		print '</table>';
		$pager('batches', count($lists['batches']));

		// Balance bridge (§8): the lists are complete when the difference is zero.
		$section('BANKIMPORT_Reconcile_Bridge');
		print '<table class="noborder centpercent">';
		if ($match->bridge === null) {
			print '<tr class="oddeven"><td>'.$label(ReconcileScreen::KEY_BRIDGE_UNAVAILABLE, (string) $match->bridgeUnavailableReason).'</td></tr>';
		} else {
			if ($edge->omittedStatements() > 0 && $match->bridge[ReconciliationBridge::DIFFERENCE] !== 0) {
				print '<tr class="oddeven"><td colspan="2">'.$langs->trans('BANKIMPORT_Reconcile_BridgeOmitted').'</td></tr>';
			}
			foreach ($match->bridge as $key => $minor) {
				$strong = $key === ReconciliationBridge::DIFFERENCE && $minor !== 0;
				print '<tr class="oddeven"><td>'.$label(ReconcileScreen::KEY_BRIDGE, $key).'</td><td class="right'.($strong ? ' error' : '').'">'.$amount($minor).'</td></tr>';
			}
		}
		print '</table>';

		// Decisions in force, each one revocable (the history stays, UZG-61).
		$section('BANKIMPORT_Reconcile_Decisions');
		print '<table class="noborder centpercent"><tr class="liste_titre"><td>#</td><td>'.$langs->trans('BANKIMPORT_Reconcile_Decision').'</td>'.$bankHead;
		print '<td>'.$langs->trans('BANKIMPORT_Reconcile_Lines').'</td><td>'.$langs->trans('BANKIMPORT_Reconcile_Note').'</td><td>'.$langs->trans('BANKIMPORT_Reconcile_By').'</td><td></td></tr>';
		$users = array();
		foreach ($shown['decisions'] as $decision) {
			$row = $historyById[$decision->decisionId] ?? array('note' => null, 'user' => 0, 'date' => '');
			if (!isset($users[$row['user']])) {
				$author = new User($db);
				$users[$row['user']] = $author->fetch($row['user']) > 0 ? $author->login : '';
			}
			foreach ($decision->bankItems === array() ? array(null) : $decision->bankItems as $index => $item) {
				print '<tr class="oddeven"><td>'.($index === 0 ? '#'.$decision->decisionId : '').'</td><td>'.($index === 0 ? $label(ReconcileScreen::KEY_DECISION, $decision->type) : '').'</td>';
				if ($item === null) {
					print '<td colspan="3"></td>';
				} elseif ($positions->find($item['identity']) !== null) {
					print $bankCells($item['identity'], false);
				} else {
					print '<td>'.$day($item['bookingDate']).'</td><td class="right nowraponall">'.$amount($item['amountMinor']).'</td><td><span class="opacitymedium">'.$langs->trans('BANKIMPORT_Reconcile_OutsideScope').'</span></td>';
				}
				if ($index === 0) {
					print '<td>'.implode(', ', array_map($lineLink, $decision->ledgerLineIds())).'</td>';
					print '<td>'.dol_escape_htmltag((string) $row['note']).'</td><td>'.dol_escape_htmltag($users[$row['user']]).' '.dol_print_date($db->jdate($row['date']), 'dayhour').'</td><td class="nowraponall">';
					print '<form method="post" action="'.dol_buildpath(ReconcileScreen::PAGE_PATH, 1).'">'.$hidden;
					print '<input type="hidden" name="action" value="revoke"><input type="hidden" name="decision" value="'.$decision->decisionId.'">';
					print '<input type="text" name="note" size="12" maxlength="'.DecisionRegister::NOTE_MAX_LENGTH.'" placeholder="'.dol_escape_htmltag($langs->trans('BANKIMPORT_Reconcile_Note')).'"> ';
					print '<input type="submit" class="button smallpaddingimp" value="'.$langs->trans('BANKIMPORT_Reconcile_Revoke').'"></form></td>';
				} else {
					print '<td colspan="4"></td>';
				}
				print '</tr>';
			}
		}
		if ($decisions === array()) {
			$none(9);
		}
		print '</table>';
		$pager('decisions', count($lists['decisions']));
	}
}

llxFooter();
$db->close();
