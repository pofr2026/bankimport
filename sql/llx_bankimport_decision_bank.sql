-- ============================================================================
-- Bank side of a decision (docs/specs/tryb-uzgadniaj.md §30.1; W-5 B: no entry tables).
--
-- One bank position per row: its identity (EntryIdentity, SHA-256 hex) with the recipe version that
-- computed it, the source coordinates (evidence, statement position in the file, entry index,
-- detail index) and a snapshot of the bank side (level, amount in minor units, currency, booking
-- date, content hash of a detail). Under another identity recipe the position is found again by
-- its coordinates and must match the snapshot (§25.2 N-1, 2D-3). No account number, no text from
-- the file (UZG-63). Written once with its decision, never changed.
--
-- The llx_ prefix is rewritten to the instance prefix by Dolibarr's table loader when the module
-- is (re)activated.
-- ============================================================================

CREATE TABLE llx_bankimport_decision_bank(
	rowid					integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
	fk_decision				integer NOT NULL,				-- llx_bankimport_decision.rowid
	identity				char(64) NOT NULL,				-- EntryIdentity
	identity_recipe			varchar(32) NOT NULL,			-- EntryIdentity::RECIPE used
	level					varchar(8) NOT NULL,			-- 'entry' or 'detail'
	fk_evidence				integer NOT NULL,				-- llx_bankimport_evidence.rowid of the file
	statement_index			integer NOT NULL,				-- position of the Stmt in the file, from 0
	entry_index				integer NOT NULL,				-- position of the Ntry in the statement, from 0
	detail_index			integer,						-- position of the TxDtls; null for an entry
	amount_minor			bigint NOT NULL,				-- signed, minor units
	currency				varchar(3) NOT NULL,
	booking_date			date NOT NULL,
	detail_hash				char(64)						-- detail content hash; null for an entry
) ENGINE=InnoDB;
