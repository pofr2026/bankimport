-- ============================================================================
-- Mode of each bank account for BankImport (docs/specs/tryb-uzgadniaj.md §4, §11).
--
-- K1, DO NOT CHANGE WITHOUT A NEW VERSION OF K1: the table name and the columns
-- fk_account, entity and mode are a public interface. Other modules (contract K1)
-- read them with a plain SELECT to learn whether BankImport handles an account,
-- and the values of mode are exactly the constants of
-- BankImport\Reconcile\AccountModePolicy: 'unset', 'import', 'reconcile'.
--
-- No row means 'unset': the account allows neither import nor reconcile until an
-- administrator chooses (fail-closed, §4.1). Every change also appends a row to
-- llx_bankimport_mode_log. Like the module's other tables, this one is kept when
-- the module is deactivated, so the protection outlives a deactivation (K1 §2.2).
--
-- The llx_ prefix is rewritten to the instance prefix by Dolibarr's table loader
-- when the module is (re)activated.
-- ============================================================================

CREATE TABLE llx_bankimport_account_mode(
	fk_account				integer NOT NULL,				-- llx_bank_account.rowid (one row per account)
	entity					integer DEFAULT 1 NOT NULL,		-- entity of the account when the mode was set
	mode					varchar(16) NOT NULL,			-- 'unset', 'import' or 'reconcile'
	fk_user_modif			integer,						-- llx_user.rowid of the last change
	tms						timestamp DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
	PRIMARY KEY (fk_account)
) ENGINE=InnoDB;
