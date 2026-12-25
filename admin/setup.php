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


// Every action on this page (settings, account modes) needs a valid CSRF token, whatever the
// instance's MAIN_SECURITY_CSRF_WITH_TOKEN level: an account mode decides whether BankImport may
// write bank lines into that account.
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
require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
require_once __DIR__ . '/../core/class/BankImport.class.php';
require_once __DIR__ . '/../core/class/AccountModeStore.php';
require_once __DIR__ . '/../core/class/PageAccess.php';

use BankImport\AccountModeStore;
use BankImport\PageAccess;
use BankImport\Reconcile\AccountModePolicy;

// Security check
if (!PageAccess::administers($user)) {
    accessforbidden();
}

$langs->load("admin");
$langs->load("bankimport@bankimport");

require_once DOL_DOCUMENT_ROOT.'/core/class/html.form.class.php';
$form = new Form($db);

// Handle form submission
$action = GETPOST('action', 'alpha');
$token = GETPOST('token', 'alpha');

if ($action == 'update' && $token) {
    dolibarr_set_const($db, 'BANKIMPORT_SPLIT_FEES', GETPOSTINT('BANKIMPORT_SPLIT_FEES'), 'chaine', 0, '', $conf->entity);
    setEventMessages($langs->trans("SetupSaved"), null, 'mesgs');
}

// Mode of one bank account (docs/specs/tryb-uzgadniaj.md §4.1). The store applies the rules
// (AccountModePolicy::changeRefusal) and the entity filter; this page only relays the answer.
$modeStore = new AccountModeStore($db);
$modeChangedId = 0;
if ($action == 'setmode' && $token) {
    $modeAccountId = GETPOSTINT('accountid');
    $newMode = GETPOST('mode', 'aZ09');
    $modeBefore = $modeStore->read($modeAccountId);
    $refusal = $modeStore->change($modeAccountId, $newMode, $user);
    if ($refusal === AccountModeStore::ACCOUNT_UNAVAILABLE) {
        // Same wording as the import refusal for an account out of reach.
        setEventMessages($langs->trans(BankImport::IMPORT_REFUSED_KEY.$refusal), null, 'errors');
    } elseif ($refusal !== null) {
        setEventMessages($langs->trans(AccountModeStore::MODE_REFUSED_KEY.$refusal), null, 'errors');
    } elseif ($modeBefore !== $newMode) {
        $modeChangedId = $modeAccountId;
    }
}
$modeAccounts = $modeStore->accounts();
foreach ((array) $modeAccounts as $modeAccount) {
    if ($modeAccount['id'] === $modeChangedId) {
        setEventMessages($langs->trans("BANKIMPORT_Setup_ModeChanged", $modeAccount['ref'], $langs->transnoentitiesnoconv(AccountModeStore::MODE_LABEL_KEY.$modeAccount['mode'])), null, 'mesgs');
    }
}

llxHeader('', $langs->trans("BANKIMPORT_Setup"));

print load_fiche_titre($langs->trans("BANKIMPORT_Setup"));

print '<form method="post" action="'.$_SERVER["PHP_SELF"].'">';
print '<input type="hidden" name="token" value="'.newToken().'">';
print '<input type="hidden" name="action" value="update">';

print '<table class="noborder centpercent">';

// Module Information
print '<tr class="liste_titre">';
print '<td colspan="2">'.$langs->trans("BANKIMPORT_Setup_Module_Info").'</td>';
print '</tr>';

print '<tr class="oddeven">';
print '<td>'.$langs->trans("BANKIMPORT_Setup_Author").'</td>';
print '<td>Tilo Thiele &lt;tilo.thiele@hamburg.de&gt;</td>';
print '</tr>';

print '<tr class="oddeven">';
print '<td>'.$langs->trans("BANKIMPORT_Setup_License").'</td>';
print '<td>MIT</td>';
print '</tr>';

// Configuration Options
print '<tr class="liste_titre">';
print '<td colspan="2">'.$langs->trans("BANKIMPORT_Setup_Configuration").'</td>';
print '</tr>';

print '<tr class="oddeven">';
print '<td>'.$langs->trans("BANKIMPORT_Setup_Max_File_Size").'</td>';
print '<td>'.BankImport::maxFileSizeLabel().'</td>';
print '</tr>';

print '<tr class="oddeven">';
print '<td>'.$langs->trans("BANKIMPORT_Setup_Supported_Encodings").'</td>';
print '<td>UTF-8, ISO-8859-1</td>';
print '</tr>';

print '<tr class="oddeven">';
print '<td>'.$langs->trans("BANKIMPORT_Setup_CSV_Separator").'</td>';
print '<td>Semikolon (;)</td>';
print '</tr>';

print '<tr class="oddeven">';
print '<td>'.$form->textwithpicto($langs->trans("BANKIMPORT_Setup_SplitFees"), $langs->trans("BANKIMPORT_Setup_SplitFees_Help")).'</td>';
print '<td>'.$form->selectyesno('BANKIMPORT_SPLIT_FEES', getDolGlobalInt('BANKIMPORT_SPLIT_FEES', 0), 1).'</td>';
print '</tr>';

// Features
print '<tr class="liste_titre">';
print '<td colspan="2">'.$langs->trans("BANKIMPORT_Setup_Features").'</td>';
print '</tr>';

print '<tr class="oddeven">';
print '<td colspan="2">';
print '• '.$langs->trans("BANKIMPORT_Setup_Feature_CSV").'<br>';
print '• '.$langs->trans("BANKIMPORT_Setup_Feature_Encoding").'<br>';
print '• '.$langs->trans("BANKIMPORT_Setup_Feature_Duplicate").'<br>';
print '• '.$langs->trans("BANKIMPORT_Setup_Feature_Validation").'<br>';
print '• '.$langs->trans("BANKIMPORT_Setup_Feature_Multilingual").'<br>';
print '• '.$langs->trans("BANKIMPORT_Setup_Feature_Security");
print '</td>';
print '</tr>';

// Requirements
print '<tr class="liste_titre">';
print '<td colspan="2">'.$langs->trans("BANKIMPORT_Setup_Requirements").'</td>';
print '</tr>';

print '<tr class="oddeven">';
print '<td colspan="2">';
print '• '.$langs->trans("BANKIMPORT_Setup_Requirement_PHP").'<br>';
print '• '.$langs->trans("BANKIMPORT_Setup_Requirement_Dolibarr").'<br>';
print '• '.$langs->trans("BANKIMPORT_Setup_Requirement_Permissions");
print '</td>';
print '</tr>';

// Save button
print '<tr class="liste_titre">';
print '<td colspan="2" class="center">';
print '<input type="submit" class="button" value="'.$langs->trans("Save").'">';
print '</td>';
print '</tr>';

print '</table>';
print '</form>';

// Account modes: one small form per account, offering only the changes the rules allow.
print '<br>';
print load_fiche_titre($langs->trans("BANKIMPORT_Setup_AccountModes"), '', '');
print '<div class="opacitymedium">'.$langs->trans("BANKIMPORT_Setup_AccountModes_Help").'</div><br>';
if ($modeAccounts === null) {
    print '<div class="error">'.$langs->trans(AccountModeStore::MODE_REFUSED_KEY.AccountModeStore::UNREADABLE).'</div>';
} else {
    $unsetCount = count(array_filter($modeAccounts, function ($a) {
        return $a['mode'] === AccountModePolicy::MODE_UNSET;
    }));
    if ($unsetCount > 0) {
        print '<div class="warning">'.$langs->trans("BANKIMPORT_Setup_AccountModes_Unset", $unsetCount).'</div>';
    }
    print '<table class="noborder centpercent">';
    print '<tr class="liste_titre">';
    print '<td>'.$langs->trans("BANKIMPORT_Setup_Account").'</td>';
    print '<td>'.$langs->trans("BANKIMPORT_Setup_CurrentMode").'</td>';
    print '<td>'.$langs->trans("BANKIMPORT_Setup_NewMode").'</td>';
    print '</tr>';
    foreach ($modeAccounts as $modeAccount) {
        print '<tr class="oddeven">';
        print '<td>'.dol_escape_htmltag($modeAccount['ref'].' - '.$modeAccount['label']).'</td>';
        print '<td>'.$langs->trans(AccountModeStore::MODE_LABEL_KEY.$modeAccount['mode']).'</td>';
        print '<td>';
        if (empty($modeAccount['targets'])) {
            print '<span class="opacitymedium">'.$langs->trans("BANKIMPORT_Setup_NoChangePossible").'</span>';
        } else {
            print '<form method="post" action="'.$_SERVER["PHP_SELF"].'">';
            print '<input type="hidden" name="token" value="'.newToken().'">';
            print '<input type="hidden" name="action" value="setmode">';
            print '<input type="hidden" name="accountid" value="'.((int) $modeAccount['id']).'">';
            print '<select name="mode">';
            foreach ($modeAccount['targets'] as $target) {
                print '<option value="'.dol_escape_htmltag($target).'">'.$langs->trans(AccountModeStore::MODE_LABEL_KEY.$target).'</option>';
            }
            print '</select> ';
            print '<input type="submit" class="button smallpaddingimp" value="'.$langs->trans("BANKIMPORT_Setup_ChangeMode").'">';
            print '</form>';
        }
        print '</td>';
        print '</tr>';
    }
    print '</table>';
}

// Help section
print '<br>';
print '<div class="info">';
print '<strong>'.$langs->trans("BANKIMPORT_Setup_Help_Title").'</strong><br>';
print $langs->trans("BANKIMPORT_Setup_Help_Description").'<br><br>';
print '<strong>'.$langs->trans("BANKIMPORT_Setup_Help_Usage").'</strong><br>';
print $langs->trans("BANKIMPORT_Setup_Help_Usage_Details");
print '</div>';

llxFooter();
$db->close();
