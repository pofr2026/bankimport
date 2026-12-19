-- ============================================================================
-- Statement headers of reconcile mode (docs/specs/tryb-uzgadniaj.md §25.4 2C, §29; W-4, P12).
--
-- One row per distinct statement (or notification) of a bank account, identified by its
-- fingerprint (StatementFingerprint: account, currency, period, balances and entries; the recipe
-- version is stored beside it). Derived data: rebuilt from llx_bankimport_stmt_source and the
-- archived files, so the values always come from the first source. Amounts in minor units.
--
-- Two rows with the same period_key are a statement_content_conflict (same account and period,
-- different content); nothing is overwritten, both stay until a person decides. period_key is
-- null for notifications (camt.054) and statements without a period.
--
-- No account number: statement_id is the bank's statement id with any account identifier of the
-- file masked (UZG-63). The published llx_bankimport_statement of import mode is not touched (W-4).
--
-- The llx_ prefix is rewritten to the instance prefix by Dolibarr's table loader when the module
-- is (re)activated.
-- ============================================================================

CREATE TABLE llx_bankimport_stmt_header(
	rowid					integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
	entity					integer DEFAULT 1 NOT NULL,		-- entity of the sources
	fk_account				integer NOT NULL,				-- llx_bank_account.rowid
	fingerprint				char(64) NOT NULL,				-- StatementFingerprint content, SHA-256 hex
	fingerprint_recipe		varchar(32) NOT NULL,			-- StatementFingerprint::RECIPE used
	period_key				char(64),						-- StatementFingerprint period key; null: never in conflict by period
	message_type			varchar(8) NOT NULL,			-- 'camt.053' or 'camt.054'
	statement_id			varchar(35) NOT NULL,			-- Stmt/Id or Ntfctn/Id, account identifier masked
	electronic_seq_nb		varchar(18),					-- ElctrncSeqNb, the chain order key
	legal_seq_nb			varchar(18),					-- LglSeqNb
	copy_duplicate			varchar(4),						-- CpyDplctInd: COPY, CODU, DUPL
	currency				varchar(3) NOT NULL,
	date_from				date,							-- FrToDt
	date_to					date,
	opening_balance			bigint,							-- OPBD, signed, minor units
	closing_balance			bigint,							-- CLBD, signed, minor units
	entry_count				integer NOT NULL
) ENGINE=InnoDB;
