-- ============================================================================
-- Keys for llx_bankimport_package: one row per container and entity; the insert of that row is how
-- a processing run claims a new package (a second run fails on this key and skips it, §21.2).
-- ============================================================================

ALTER TABLE llx_bankimport_package ADD UNIQUE INDEX uk_bankimport_package(entity, sha256);
