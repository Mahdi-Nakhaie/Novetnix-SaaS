-- Community feed (task 02): the post's own kind, its topic and its visibility,
-- plus the deduplicated view ledger the popular ranking reads.
--
-- Additive only. Every existing row keeps its content and gets the defaults
-- below, so a post published before this migration stays a visible discussion
-- in the general topic — nothing is deleted, rewritten or re-dated.
ALTER TABLE community_posts ADD COLUMN kind TEXT NOT NULL DEFAULT 'discussion';
ALTER TABLE community_posts ADD COLUMN category TEXT NOT NULL DEFAULT 'general';
ALTER TABLE community_posts ADD COLUMN status TEXT NOT NULL DEFAULT 'published';

-- The latest feed walks (status, created_at, id); the questions feed and the
-- category filter narrow the same walk.
CREATE INDEX IF NOT EXISTS idx_posts_feed ON community_posts(status,created_at,id);
CREATE INDEX IF NOT EXISTS idx_posts_kind ON community_posts(kind,status,created_at,id);
CREATE INDEX IF NOT EXISTS idx_posts_category ON community_posts(category,status,created_at,id);

-- Counting likes per post is the ranking's most repeated read.
CREATE INDEX IF NOT EXISTS idx_reactions_kind ON post_reactions(kind,post_id);

-- One row per member per post: a refresh, a second tab or a re-render never
-- adds a second view, so the count is unique viewers, not page loads.
CREATE TABLE IF NOT EXISTS community_post_views (
    post_id INTEGER NOT NULL,
    viewer_id INTEGER NOT NULL,
    first_viewed_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY(post_id,viewer_id),
    FOREIGN KEY(post_id) REFERENCES community_posts(id),
    FOREIGN KEY(viewer_id) REFERENCES users(id)
);
CREATE INDEX IF NOT EXISTS idx_post_views_post ON community_post_views(post_id);
