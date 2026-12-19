-- ============================================================================
-- Keys for llx_bankimport_evidence: one row per file content and entity (§5: the same SHA-256
-- loaded again adds no row).
-- ============================================================================

ALTER TABLE llx_bankimport_evidence ADD UNIQUE INDEX uk_bankimport_evidence(entity, sha256);
