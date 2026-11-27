-- An explicit commit is a version row whose source is 'commit' and whose
-- message is the one the user wrote. The key the panel sends with each commit
-- request is stored with it, so a retry after a lost response finds the commit
-- it already created instead of writing a second one. NULL is allowed and
-- unlimited for every other row: saves and structural operations have no key.
-- The unique index is what makes two simultaneous retries of the same request
-- collapse into one row; both SQLite and MySQL treat NULLs as distinct here.
-- SQLite cannot widen the CHECK on source in place, so that one step is a
-- guarded rebuild in db_widen_version_sources(), run once after this file.
ALTER TABLE workspace_versions ADD COLUMN commit_key VARCHAR(64) NULL;
CREATE UNIQUE INDEX IF NOT EXISTS uniq_workspace_version_commit ON workspace_versions(project_id, commit_key);
