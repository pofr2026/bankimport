-- ============================================================================
-- Keys for llx_bankimport_decision: history read per account; ending rows found by their target.
-- ============================================================================

ALTER TABLE llx_bankimport_decision ADD INDEX idx_bankimport_decision_fk_account(fk_account);
ALTER TABLE llx_bankimport_decision ADD INDEX idx_bankimport_decision_revoked(fk_decision_revoked);
