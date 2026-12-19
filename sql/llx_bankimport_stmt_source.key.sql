-- ============================================================================
-- Keys for llx_bankimport_stmt_source: a statement of a file is registered once per account;
-- sources are read per account (rebuild, listing) and per evidence.
-- ============================================================================

ALTER TABLE llx_bankimport_stmt_source ADD UNIQUE INDEX uk_bankimport_stmt_source(fk_account, fk_evidence, statement_index);
ALTER TABLE llx_bankimport_stmt_source ADD INDEX idx_bankimport_stmt_source_fk_evidence(fk_evidence);
