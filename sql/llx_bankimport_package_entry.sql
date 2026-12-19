-- ============================================================================
-- Files of an EBICS container (docs/specs/odbior-ebics.md §7.1, §21.1; D63-a): file entry_index
-- of package fk_package, its SHA-256 and the outcome of the package checks. When the package was
-- complete and the file holds statements of a reconcile-mode account, fk_evidence is the evidence
-- the register keeps for it (the same file from an upload or from another container is the same
-- evidence: files and containers are many to many). manual_import marks a file with a statement of
-- an import-mode account: it is offered for the ordinary import with preview, never written (§9).
--
-- No file name from the container and no account: which statement belongs to which account is in
-- llx_bankimport_stmt_source (UZG-63, §8.6). Rows are replaced when the package is processed again.
--
-- The llx_ prefix is rewritten to the instance prefix by Dolibarr's table loader when the module
-- is (re)activated.
-- ============================================================================

CREATE TABLE llx_bankimport_package_entry(
	rowid					integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
	fk_package				integer NOT NULL,				-- llx_bankimport_package.rowid
	entry_index				integer NOT NULL,				-- position in the container's central directory, from 0
	sha256					char(64) NOT NULL,				-- SHA-256 of the file
	filesize				bigint NOT NULL,				-- bytes of the file
	statement_count			integer NOT NULL,				-- statements and notifications in the file (0 when unparsable)
	outcome					varchar(32) NOT NULL,			-- 'ok' or the code of the file's first problem
	manual_import			smallint DEFAULT 0 NOT NULL,	-- 1: holds a statement of an import-mode account (§9)
	fk_evidence				integer NULL					-- llx_bankimport_evidence.rowid when registered
) ENGINE=InnoDB;
