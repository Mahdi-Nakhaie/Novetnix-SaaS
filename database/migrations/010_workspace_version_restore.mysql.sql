-- Traceability for Restore. A restored version keeps pointing at the version it
-- came from, so the history shows where each state originated.
ALTER TABLE workspace_versions ADD COLUMN restored_from BIGINT UNSIGNED NULL;
ALTER TABLE workspace_versions ADD COLUMN restored_at DATETIME NULL;
