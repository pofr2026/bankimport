-- ============================================================================
-- Keys for llx_bankimport_decision_line: a line appears once per decision; the delete trigger
-- looks decisions up by line.
-- ============================================================================

ALTER TABLE llx_bankimport_decision_line ADD UNIQUE INDEX uk_bankimport_decision_line(fk_decision, fk_bank);
ALTER TABLE llx_bankimport_decision_line ADD INDEX idx_bankimport_decision_line_fk_bank(fk_bank);
