-- Post management (task 05): an author can edit and remove their own post.
-- Additive only; see the SQLite file for the column meanings.
ALTER TABLE community_posts ADD COLUMN image VARCHAR(40) NOT NULL DEFAULT '';
ALTER TABLE community_posts ADD COLUMN updated_at DATETIME NULL;
ALTER TABLE community_posts ADD COLUMN deleted_at DATETIME NULL;
ALTER TABLE community_posts ADD COLUMN deleted_by BIGINT UNSIGNED NULL;

CREATE INDEX idx_posts_author_visible ON community_posts(user_id,status,deleted_at,id);
