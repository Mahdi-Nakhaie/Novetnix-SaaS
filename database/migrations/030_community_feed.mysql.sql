-- Community feed (task 02): the post's own kind, its topic and its visibility,
-- plus the deduplicated view ledger the popular ranking reads.
--
-- Additive only. Every existing row keeps its content and gets the defaults
-- below, so a post published before this migration stays a visible discussion
-- in the general topic — nothing is deleted, rewritten or re-dated.
ALTER TABLE community_posts ADD COLUMN kind VARCHAR(16) NOT NULL DEFAULT 'discussion';
ALTER TABLE community_posts ADD COLUMN category VARCHAR(24) NOT NULL DEFAULT 'general';
ALTER TABLE community_posts ADD COLUMN status VARCHAR(16) NOT NULL DEFAULT 'published';

CREATE INDEX idx_posts_feed ON community_posts(status,created_at,id);
CREATE INDEX idx_posts_kind ON community_posts(kind,status,created_at,id);
CREATE INDEX idx_posts_category ON community_posts(category,status,created_at,id);
CREATE INDEX idx_reactions_kind ON post_reactions(kind,post_id);

CREATE TABLE IF NOT EXISTS community_post_views (
    post_id BIGINT UNSIGNED NOT NULL,
    viewer_id BIGINT UNSIGNED NOT NULL,
    first_viewed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (post_id,viewer_id),
    INDEX idx_post_views_post (post_id),
    CONSTRAINT fk_post_views_post FOREIGN KEY (post_id) REFERENCES community_posts(id),
    CONSTRAINT fk_post_views_viewer FOREIGN KEY (viewer_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
