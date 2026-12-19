-- ============================================================================
-- History of account mode changes (docs/specs/tryb-uzgadniaj.md §4.1, §11):
-- who changed which account from which mode to which, and when. Append-only;
-- the module never updates or deletes these rows. It also answers "was this
-- account ever in reconcile mode", which keeps reconcile -> unset -> import
-- closed (P2).
--
-- The llx_ prefix is rewritten to the instance prefix by Dolibarr's table loader
-- when the module is (re)activated.
-- ============================================================================

CREATE TABLE llx_bankimport_mode_log(
	rowid					integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
	fk_account				integer NOT NULL,				-- llx_bank_account.rowid
	entity					integer DEFAULT 1 NOT NULL,		-- entity of the account
	mode_from				varchar(16) NOT NULL,			-- mode before the change ('unset' when there was no row)
	mode_to					varchar(16) NOT NULL,			-- mode after the change
	fk_user					integer NOT NULL,				-- llx_user.rowid of the administrator
	date_change				datetime NOT NULL				-- when the change was made
) ENGINE=InnoDB;
