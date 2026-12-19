-- ============================================================================
-- Keys for llx_bankimport_decision_bank: a position appears once per decision.
-- ============================================================================

ALTER TABLE llx_bankimport_decision_bank ADD UNIQUE INDEX uk_bankimport_decision_bank(fk_decision, identity);
