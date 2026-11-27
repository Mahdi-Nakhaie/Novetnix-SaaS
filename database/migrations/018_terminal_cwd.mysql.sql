-- A terminal session now remembers the directory its last `cd` moved to, so the
-- next command in the same session starts there. The value is workspace
-- relative and re-validated against the project's own files on every use; the
-- empty string is the project root. `cwd_run` names the run that wrote it, so a
-- late poll of an older run can never move a session backwards.
ALTER TABLE workspace_terminal_sessions ADD COLUMN cwd VARCHAR(160) NOT NULL DEFAULT '';
ALTER TABLE workspace_terminal_sessions ADD COLUMN cwd_run BIGINT UNSIGNED NULL;
-- The run row names its session, so a settled run can update that session
-- without the client sending any state back.
ALTER TABLE workspace_runs ADD COLUMN terminal_session VARCHAR(36) NULL;
