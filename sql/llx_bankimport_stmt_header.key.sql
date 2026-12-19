-- ============================================================================
-- Keys for llx_bankimport_stmt_header: one row per fingerprint and account; conflicts are found
-- by period_key within an account.
-- ============================================================================

ALTER TABLE llx_bankimport_stmt_header ADD UNIQUE INDEX uk_bankimport_stmt_header(fk_account, fingerprint);
ALTER TABLE llx_bankimport_stmt_header ADD INDEX idx_bankimport_stmt_header_period(fk_account, period_key);
