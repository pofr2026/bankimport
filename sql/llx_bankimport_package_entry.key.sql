-- ============================================================================
-- Keys for llx_bankimport_package_entry: one row per file position of a package; lookups by
-- evidence (which containers brought a file) and by file hash.
-- ============================================================================

ALTER TABLE llx_bankimport_package_entry ADD UNIQUE INDEX uk_bankimport_package_entry(fk_package, entry_index);
ALTER TABLE llx_bankimport_package_entry ADD INDEX idx_bankimport_package_entry_evidence(fk_evidence);
ALTER TABLE llx_bankimport_package_entry ADD INDEX idx_bankimport_package_entry_sha256(sha256);
