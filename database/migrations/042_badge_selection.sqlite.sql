-- Task 04 final — selected specialist badges on the public skill profile.
--
-- Additive only: one nullable column on the earned-badge ledger. A badge is a
-- selectable candidate only because the learner already holds its row in
-- user_badges; `featured_order` is the public display order (1..7) and NULL
-- means the badge is not featured. No new table is created.
ALTER TABLE user_badges ADD COLUMN featured_order INTEGER CHECK(featured_order IS NULL OR (featured_order>=1 AND featured_order<=7));
CREATE INDEX IF NOT EXISTS idx_user_badges_featured ON user_badges(user_id,featured_order);
