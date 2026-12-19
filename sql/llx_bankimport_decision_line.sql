-- ============================================================================
-- Dolibarr lines of a decision (docs/specs/tryb-uzgadniaj.md §7.5, §30.1): the llx_bank line with a
-- snapshot of its amount (minor units) and operation date when the decision was written. A line
-- that later differs from its snapshot, or is gone, makes the decision stale. Written once with its
-- decision, never changed; the bank-line delete trigger finds decisions by fk_bank.
--
-- The llx_ prefix is rewritten to the instance prefix by Dolibarr's table loader when the module
-- is (re)activated.
-- ============================================================================

CREATE TABLE llx_bankimport_decision_line(
	rowid					integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
	fk_decision				integer NOT NULL,				-- llx_bankimport_decision.rowid
	fk_bank					integer NOT NULL,				-- llx_bank.rowid
	amount_minor_snapshot	bigint NOT NULL,				-- signed, minor units
	dateo_snapshot			date NOT NULL					-- llx_bank.dateo
) ENGINE=InnoDB;
