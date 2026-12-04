-- Admin panel, task 03: indexes for the analytics queries.
--
-- Additive and idempotent. Analytics reads activity by event type over a date
-- window, registrations by signup date, lesson completions by status and date,
-- and project completions by date. Each statement is a plain index on columns
-- the module filters, so no existing row or column changes.

CREATE INDEX IF NOT EXISTS idx_activities_event_created ON activities(event_name,created_at);
CREATE INDEX IF NOT EXISTS idx_users_created ON users(created_at);
CREATE INDEX IF NOT EXISTS idx_lesson_progress_completed ON lesson_progress(status,completed_at);
CREATE INDEX IF NOT EXISTS idx_project_completions_completed ON project_completions(completed_at);
