-- ============================================================================
-- Sources of reconcile-mode statements (docs/specs/tryb-uzgadniaj.md §29; W-5): statement or
-- notification number statement_index (its position in the file) of evidence fk_evidence was
-- registered for bank account fk_account. These rows are the record of what was loaded, in the
-- order it was loaded; llx_bankimport_stmt_header is derived from them and the archive.
--
-- The same statement from a second file (a reprint, an overlapping export, another channel) is a
-- second source of one header: both rows carry the same fingerprint. The fingerprint is
-- recomputed from the archive when headers are rebuilt (e.g. after a change of
-- StatementFingerprint::RECIPE).
--
-- The llx_ prefix is rewritten to the instance prefix by Dolibarr's table loader when the module
-- is (re)activated.
-- ============================================================================

CREATE TABLE llx_bankimport_stmt_source(
	rowid					integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
	entity					integer DEFAULT 1 NOT NULL,		-- entity of the evidence
	fk_account				integer NOT NULL,				-- llx_bank_account.rowid
	fk_evidence				integer NOT NULL,				-- llx_bankimport_evidence.rowid
	statement_index			integer NOT NULL,				-- position of the Stmt/Ntfctn in the file, from 0
	fingerprint				char(64) NOT NULL,				-- llx_bankimport_stmt_header.fingerprint
	fk_user_creat			integer NOT NULL,				-- llx_user.rowid who loaded it
	date_creation			datetime NOT NULL				-- when it was loaded
) ENGINE=InnoDB;
