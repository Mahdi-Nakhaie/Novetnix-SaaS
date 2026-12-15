-- Task 04 final — selected specialist badges on the public skill profile (MySQL).
-- Mirrors 042_badge_selection.sqlite.sql. Additive only.
ALTER TABLE user_badges ADD COLUMN featured_order INT NULL;
ALTER TABLE user_badges ADD CONSTRAINT chk_user_badges_featured CHECK (featured_order IS NULL OR (featured_order>=1 AND featured_order<=7));
ALTER TABLE user_badges ADD INDEX idx_user_badges_featured (user_id,featured_order);
