-- ============================================================================
-- Keys and indexes for llx_bankimport_mode_log: the history is read per account.
-- ============================================================================

ALTER TABLE llx_bankimport_mode_log ADD INDEX idx_bankimport_mode_log_fk_account(fk_account);
