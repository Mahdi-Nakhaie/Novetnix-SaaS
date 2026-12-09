-- Post management (task 05): an author can edit and remove their own post.
--
-- image      — the one optional picture attached to a post, stored under
--              public/uploads/community with a random name. Empty means none.
-- updated_at — set the first time the author saves an edit; NULL means the post
--              has never been edited. created_at is never touched by an edit.
-- deleted_at — soft delete. The row stays so its comments keep a real parent;
--              every public read filters it out, and the direct link answers
--              "removed" instead of a missing page.
-- deleted_by — who removed it (the author, or an administrator).
--
-- Additive only: every existing post keeps its text, its date and its status.
ALTER TABLE community_posts ADD COLUMN image TEXT NOT NULL DEFAULT '';
ALTER TABLE community_posts ADD COLUMN updated_at TEXT;
ALTER TABLE community_posts ADD COLUMN deleted_at TEXT;
ALTER TABLE community_posts ADD COLUMN deleted_by INTEGER;

-- A profile reads one author's visible posts; the feed already walks
-- (status, created_at, id), so only the author walk needs its own index.
CREATE INDEX IF NOT EXISTS idx_posts_author_visible ON community_posts(user_id,status,deleted_at,id);
