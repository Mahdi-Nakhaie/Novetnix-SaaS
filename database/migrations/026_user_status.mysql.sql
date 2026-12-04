-- Admin panel, task 04. See the SQLite twin for the reasoning.
--
-- Additive only, and idempotent in the sense that a database which already has
-- the columns reports a duplicate-column error that database/connection.php
-- treats as the expected no-op. Run once before deploying the module.

ALTER TABLE users ADD COLUMN status VARCHAR(16) NOT NULL DEFAULT 'active';
ALTER TABLE users ADD COLUMN suspended_at DATETIME NULL;
ALTER TABLE users ADD COLUMN suspended_reason VARCHAR(500) NULL;
ALTER TABLE users ADD COLUMN suspended_by BIGINT UNSIGNED NULL;
ALTER TABLE users ADD INDEX idx_users_status (status, created_at);
