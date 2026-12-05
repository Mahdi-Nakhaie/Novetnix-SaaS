-- Gamification: one ledger for every XP the learner actually earned, the
-- achievements already collected, and the read state of notifications whose
-- source table has none of its own (comments, announcements). Nothing here
-- duplicates message or ticket content; a row names the event it refers to.
CREATE TABLE IF NOT EXISTS xp_transactions (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    user_id BIGINT UNSIGNED NOT NULL,
    source VARCHAR(16) NOT NULL,
    source_key VARCHAR(160) NOT NULL,
    amount INT NOT NULL,
    label VARCHAR(64) NOT NULL DEFAULT '',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_xp_transactions_source (user_id,source,source_key),
    KEY idx_xp_transactions_user (user_id,created_at),
    KEY idx_xp_transactions_created (created_at),
    CONSTRAINT chk_xp_transactions_source CHECK (source IN ('project','achievement')),
    CONSTRAINT chk_xp_transactions_amount CHECK (amount>0),
    CONSTRAINT fk_xp_transactions_user FOREIGN KEY (user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS user_achievements (
    user_id BIGINT UNSIGNED NOT NULL,
    achievement_key VARCHAR(64) NOT NULL,
    xp_awarded INT NOT NULL,
    claimed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id,achievement_key),
    KEY idx_user_achievements_claimed (claimed_at),
    CONSTRAINT chk_user_achievements_xp CHECK (xp_awarded>0),
    CONSTRAINT fk_user_achievements_user FOREIGN KEY (user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE TABLE IF NOT EXISTS notification_reads (
    user_id BIGINT UNSIGNED NOT NULL,
    kind VARCHAR(16) NOT NULL,
    object_id BIGINT UNSIGNED NOT NULL,
    read_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (user_id,kind,object_id),
    CONSTRAINT chk_notification_reads_kind CHECK (kind='comment'),
    CONSTRAINT fk_notification_reads_user FOREIGN KEY (user_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
CREATE INDEX idx_community_replies_post ON community_replies(post_id,id);
INSERT IGNORE INTO xp_transactions(user_id,source,source_key,amount,label,created_at)
    SELECT user_id,'project',learning_key,xp,'project_completion',completed_at FROM project_completions;
