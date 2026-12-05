-- Gamification: one ledger for every XP the learner actually earned, the
-- achievements already collected, and the read state of notifications whose
-- source table has none of its own (comments, announcements). Nothing here
-- duplicates message or ticket content; a row names the event it refers to.
--
-- The ledger is the single source of a total. Project completions stay in
-- project_completions as the assessment receipt; the backfill at the end brings
-- the existing receipts into the ledger exactly once.
CREATE TABLE IF NOT EXISTS xp_transactions (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL,
    source TEXT NOT NULL CHECK(source IN ('project','achievement')),
    source_key TEXT NOT NULL CHECK(length(trim(source_key))>0),
    amount INTEGER NOT NULL CHECK(amount>0),
    label TEXT NOT NULL DEFAULT '',
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(user_id,source,source_key),
    FOREIGN KEY(user_id) REFERENCES users(id)
);
CREATE INDEX IF NOT EXISTS idx_xp_transactions_user ON xp_transactions(user_id,created_at);
CREATE INDEX IF NOT EXISTS idx_xp_transactions_created ON xp_transactions(created_at);
CREATE TABLE IF NOT EXISTS user_achievements (
    user_id INTEGER NOT NULL,
    achievement_key TEXT NOT NULL CHECK(length(trim(achievement_key))>0),
    xp_awarded INTEGER NOT NULL CHECK(xp_awarded>0),
    claimed_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY(user_id,achievement_key),
    FOREIGN KEY(user_id) REFERENCES users(id)
);
CREATE INDEX IF NOT EXISTS idx_user_achievements_claimed ON user_achievements(claimed_at);
CREATE TABLE IF NOT EXISTS notification_reads (
    user_id INTEGER NOT NULL,
    kind TEXT NOT NULL CHECK(kind='comment'),
    object_id INTEGER NOT NULL CHECK(object_id>0),
    read_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY(user_id,kind,object_id),
    FOREIGN KEY(user_id) REFERENCES users(id)
);
-- Comment notifications read the replies of the viewer's own posts, so the
-- lookup by post is a covering index rather than a scan.
CREATE INDEX IF NOT EXISTS idx_community_replies_post ON community_replies(post_id,id);
INSERT OR IGNORE INTO xp_transactions(user_id,source,source_key,amount,label,created_at)
    SELECT user_id,'project',learning_key,xp,'project_completion',completed_at FROM project_completions;
