-- ============================================================================
-- Decisions of reconcile mode (docs/specs/tryb-uzgadniaj.md §7.6, §30; UZG-61, UZG-62, W-5).
--
-- Append-only history: a row is never changed or deleted. A primary row (accept, reject,
-- manual_pair, manual_group, explained) is a person's decision about bank positions
-- (llx_bankimport_decision_bank) and Dolibarr lines (llx_bankimport_decision_line). An ending row
-- ends one primary row of the same account: 'revoke' by a person, 'invalidate' by the module
-- (reason 'line_deleted' from the bank-line delete trigger, 'stale_assignment' when a line of the
-- decision changed). The state at any moment follows from the history alone (DecisionHistory).
--
-- No unique key on fk_decision_revoked: the delete trigger does not wait for the account lock, so a
-- revocation and an invalidation of one decision may both be written; the earliest ends it.
-- No foreign keys (Dolibarr convention; a child insert would also lock llx_bank rows inside the
-- core's line deletion).
--
-- note is free text written by a person (mandatory for 'explained').
--
-- The llx_ prefix is rewritten to the instance prefix by Dolibarr's table loader when the module
-- is (re)activated.
-- ============================================================================

CREATE TABLE llx_bankimport_decision(
	rowid					integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
	entity					integer DEFAULT 1 NOT NULL,		-- entity of the account's register
	fk_account				integer NOT NULL,				-- llx_bank_account.rowid
	decision_type			varchar(16) NOT NULL,			-- DecisionHistory::TYPES
	fk_decision_revoked		integer,						-- ending rows: the primary row they end
	reason					varchar(32),					-- 'invalidate': DecisionHistory::REASONS
	note					varchar(255),					-- person's note; mandatory for 'explained'
	fk_user					integer NOT NULL,				-- llx_user.rowid who decided (or deleted the line)
	date_decision			datetime NOT NULL
) ENGINE=InnoDB;
