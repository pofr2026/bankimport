-- ============================================================================
-- EBICS packages seen by the module (docs/specs/odbior-ebics.md §7, §21.1; D63-a).
--
-- One row per container the receiver handed over into incoming/ (named <sha256>.zip there), per
-- entity: the module's state of it only. The container itself stays in the receiver's archive and
-- in incoming/ (never copied into the module); its camt files become evidence of the register
-- (llx_bankimport_evidence) through llx_bankimport_package_entry. The receiver's own states
-- (stored, acknowledged, ack_uncertain) are in its journal, not here.
--
-- No account number, no file name given by the bank, no EBICS identifier, no path and no free text:
-- the reason is a code and the position of the file in the container (UZG-63, §8.6).
--
-- The llx_ prefix is rewritten to the instance prefix by Dolibarr's table loader when the module
-- is (re)activated.
-- ============================================================================

CREATE TABLE llx_bankimport_package(
	rowid					integer AUTO_INCREMENT PRIMARY KEY NOT NULL,
	entity					integer DEFAULT 1 NOT NULL,		-- entity whose incoming/ setting named the package
	sha256					char(64) NOT NULL,				-- SHA-256 of the container, lower-case hex; its name in incoming/
	filesize				bigint NOT NULL,				-- bytes of the container when first seen
	state					varchar(16) NOT NULL,			-- processing, complete, incomplete, parse_failed, rejected
	reason					varchar(32) NULL,				-- code of the first problem, NULL when complete
	reason_entry			integer NULL,					-- position of that file in the container, from 0
	date_claim				datetime NULL,					-- when a processing run took the package; NULL when none holds it
	date_creation			datetime NOT NULL,				-- when the module first saw it
	fk_user_creat			integer NOT NULL,				-- llx_user.rowid who processed it first
	date_processed			datetime NULL,					-- end of the last processing
	fk_user_processed		integer NULL					-- llx_user.rowid of the last processing
) ENGINE=InnoDB;
