<?php
/* BankImport minimal Module for Dolibarr */

include_once DOL_DOCUMENT_ROOT . '/core/modules/DolibarrModules.class.php';

require_once __DIR__ . '/BankImportHelper.php';

class modBankImport extends DolibarrModules
{
    /**
     * Module licence and "special" flag. DolibarrModules does not declare these properties, so
     * they are declared here: PHP 8.2+ deprecates creating them dynamically. The values are still
     * set in the constructor, unchanged.
     *
     * @var string
     */
    public $license;

    /** @var int */
    public $special;

    /**
     * Constructor
     */
    function __construct($db)
    {
        global $langs, $conf;
        $this->db = $db;

        $this->version = BankImportHelper::releasedVersion(__DIR__ . '/../..', '0.1.0');

        // Unique ID (custom modules > 100000)
        $this->numero = 104001;

        $this->rights_class = 'bankimport';

        // Where the module shows up in Setup
        $this->family = "financial";
        $this->name = "BankImport";
        $this->description = "Import von Kontoauszügen";
        $this->const_name = 'MAIN_MODULE_BANKIMPORT';
        $this->license = 'MIT';
        $this->special = 0;
        $this->picto = 'bank-import-logo@bankimport';
        $this->editor_name = 'Tilo Thiele';
        $this->editor_url = 'mailto:tilo.thiele@hamburg.de';

        // Default module options. 'triggers' => 1 tells Dolibarr to scan core/triggers/ of this module
        // (writes MAIN_MODULE_BANKIMPORT_TRIGGERS on activation), enabling the line_ref orphan-cleanup
        // trigger (interface_99_modBankImport_LineRef) on bank-line deletion.
        $this->module_parts = array('triggers' => 1);
        // Document directory of the module, created on activation: the archive of bank files
        // (docs/specs/tryb-uzgadniaj.md §29), kept on deactivation like the tables. Written out, so
        // this descriptor (loaded on every Modules page) loads no reconcile class; RegisterSchemaTest
        // checks it against the archive directory constant of the register.
        $this->dirs = array('/bankimport/evidence');
        // Link the module's setup page so Dolibarr shows the configure (gear) icon
        // on the Modules list. Without this the page (admin/setup.php) — which holds
        // the "Split fees" toggle — is unreachable from the UI.
        $this->config_page_url = array('setup.php@bankimport');
        $this->depends = array();
        $this->requiredby = array();
        $this->phpmin = array(8, 0);
        // Dolibarr refuses to activate the module on an older version (activateModule()); an already
        // active module is not switched off. The guides and build/module_descriptor.json repeat this
        // value: MinimumDolibarrTest keeps them equal.
        $this->need_dolibarr_version = array(24, 0, 2);
        $this->langfiles = array("bankimport@bankimport");

        // --- Permissions definition ---
        $r = 0;
        $this->rights[$r][0] = $this->numero + $r;
        $this->rights[$r][1] = 'Bankauszüge importieren';
        // Granted by an administrator, like the rights below: a default right would go to every new
        // account, also to one of a customer.
        $this->rights[$r][3] = 0;
        $this->rights[$r][4] = 'import';
        $r++;
        // Reconcile mode (docs/specs/tryb-uzgadniaj.md §4.3, §31; W-6): read the result, load bank files,
        // record and revoke decisions. Module number + 1 (ReconcileScreen::RIGHT_OFFSET; written out like
        // the page below, so this descriptor loads no reconcile class). Not granted by default (D2E-a);
        // the label comes from the language file (Permission<number>).
        $this->rights[$r][0] = $this->numero + 1;
        $this->rights[$r][1] = 'Reconcile bank statements';
        $this->rights[$r][3] = 0;
        $this->rights[$r][4] = 'reconcile';
        $r++;
        // EBICS receipt (docs/specs/odbior-ebics.md §11, §21): "Fetch" (a request file for the receiver),
        // processing and reprocessing of received packages. Module number + 2 (EbicsInbox::RIGHT_OFFSET,
        // written out like the right above). Not granted by default.
        $this->rights[$r][0] = $this->numero + 2;
        $this->rights[$r][1] = 'Fetch bank statements over EBICS';
        $this->rights[$r][3] = 0;
        $this->rights[$r][4] = 'ebics_fetch';
        $r++;

        // --- Menu definition ---
        $r = 0;
        $this->menu[$r++] = array(
            'fk_menu'   => 'fk_mainmenu=bank',
            'type'      => 'left',
            'titre'     => 'Kontoauszüge importieren',
            'mainmenu'  => 'bank',
            'leftmenu'  => 'bankimport',
            'url'       => '/custom/bankimport/import.php',
            'langs'     => 'bankimport@bankimport',
            'position'  => 100,
            'enabled'   => '1',
            'perms'     => '1',
            'target'    => '',
            'user'      => 0
        );
        $this->menu[$r++] = array(
            'fk_menu'   => 'fk_mainmenu=bank',
            'type'      => 'left',
            'titre'     => 'BANKIMPORT_Menu_Reconcile',
            'mainmenu'  => 'bank',
            'leftmenu'  => 'bankimport_reconcile',
            'url'       => '/custom/bankimport/reconcile.php',
            'langs'     => 'bankimport@bankimport',
            'position'  => 101,
            'enabled'   => 'isModEnabled("bankimport")',
            'perms'     => "\$user->hasRight('bankimport', 'reconcile')",
            'target'    => '',
            'user'      => 0
        );
    }

    /**
     * Module activation: create this module's own tables.
     *
     * _load_tables() runs every .sql file under the module's sql/ directory
     * (rewriting the llx_ prefix to the instance prefix), so activating — or
     * re-activating — the module is what provisions llx_bankimport_statement.
     * The loader tolerates an already-existing table, so re-activation is safe.
     *
     * @param string $options Options when enabling module ('', 'noboxes', …)
     * @return int 1 on success, <= 0 on failure
     */
    public function init($options = '')
    {
        $result = $this->_load_tables('/bankimport/sql/');
        if ($result < 0) {
            return -1;
        }

        $sql = array();
        return $this->_init($sql, $options);
    }

    /**
     * Module deactivation. The statement-balance table is intentionally LEFT IN
     * PLACE so the continuity history survives a deactivate/reactivate cycle
     * (e.g. during an upgrade); dropping it would silently lose the chain.
     *
     * @param string $options Options when disabling module
     * @return int 1 on success, <= 0 on failure
     */
    public function remove($options = '')
    {
        $sql = array();
        return $this->_remove($sql, $options);
    }
}
