-- One-time repair for MySQL databases whose workspace_versions table was
-- created by the earlier definition (signed INT keys, no foreign keys). It is
-- run only while the table has no foreign key, so a correct database is never
-- rebuilt. Existing rows are kept: the wider unsigned type is a superset of the
-- values a signed INT column could hold.
ALTER TABLE workspace_versions MODIFY project_id BIGINT UNSIGNED NOT NULL;
ALTER TABLE workspace_versions MODIFY owner_id BIGINT UNSIGNED NOT NULL;
ALTER TABLE workspace_versions ADD CONSTRAINT fk_workspace_versions_project FOREIGN KEY (project_id) REFERENCES projects(id);
ALTER TABLE workspace_versions ADD CONSTRAINT fk_workspace_versions_owner FOREIGN KEY (owner_id) REFERENCES users(id);
ALTER TABLE workspace_versions ADD CONSTRAINT chk_workspace_versions_bytes CHECK (bytes >= 0);
ALTER TABLE workspace_versions ADD CONSTRAINT chk_workspace_versions_source CHECK (source IN ('create','save','files','import','output'));
