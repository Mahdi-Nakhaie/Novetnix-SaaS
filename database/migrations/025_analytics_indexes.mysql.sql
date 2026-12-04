-- Admin panel, task 03. See the SQLite twin for the reasoning.
--
-- MySQL has no CREATE INDEX IF NOT EXISTS. Run each statement once; a database
-- that already has the index reports a duplicate key name, which is the
-- expected no-op, exactly as database/connection.php treats it on connect.

ALTER TABLE activities ADD INDEX idx_activities_event_created (event_name,created_at);
ALTER TABLE users ADD INDEX idx_users_created (created_at);
ALTER TABLE lesson_progress ADD INDEX idx_lesson_progress_completed (status,completed_at);
ALTER TABLE project_completions ADD INDEX idx_project_completions_completed (completed_at);
