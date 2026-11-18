-- Traceability for Restore. A restored version keeps pointing at the version it
-- came from, so the history shows where each state originated. SQLite cannot
-- alter a CHECK constraint, so restored rows use the existing 'save' source and
-- are told apart by restored_from being set.
ALTER TABLE workspace_versions ADD COLUMN restored_from INTEGER NULL;
ALTER TABLE workspace_versions ADD COLUMN restored_at TEXT NULL;
