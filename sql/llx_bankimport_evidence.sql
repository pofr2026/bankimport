-- ============================================================================
-- Evidence archive of reconcile mode (docs/specs/tryb-uzgadniaj.md §5, §11, §29; UZG-60).
--
-- One row per file the bank sent, per entity: the file itself is kept byte for byte in the
-- module's document directory under a name derived from sha256 (never a name given by the bank
-- or the user), so the path is not stored. Rows and file are never changed; loading the same
-- bytes again adds nothing. The row holds facts about the file only: no account number, no
-- message id and no other text from inside the file (UZG-63); which statements of the file belong
-- to which Dolibarr account is in llx_bankimport_stmt_source.
--
-- The llx_ prefix is rewritten to the instance prefix by Dolibarr's table loader when the module
-- is (re)activated.
-- ============================================================================

CREATE TABLE llx_bankimport_evidence(
	rowid					integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
	entity					integer DEFAULT 1 NOT NULL,		-- entity whose document directory holds the file
	sha256					char(64) NOT NULL,				-- SHA-256 of the file, lower-case hex; also its file name
	filesize				bigint NOT NULL,				-- bytes
	message_type			varchar(8) NOT NULL,			-- 'camt.053' or 'camt.054'
	message_version			varchar(8) NOT NULL,			-- message version, e.g. '04', '08'
	channel					varchar(16) NOT NULL,			-- how the file arrived: 'upload', 'ebics'
	fk_user_creat			integer NOT NULL,				-- llx_user.rowid who loaded it first
	date_creation			datetime NOT NULL				-- when it was loaded first
) ENGINE=InnoDB;
