-- Task 04-A.1 — badge tiers and a separate medal system (MySQL).
-- Mirrors 040_badges_tiers_medals.sqlite.sql. Additive only.

ALTER TABLE badge_definitions ADD COLUMN title_en VARCHAR(120) NOT NULL DEFAULT '';
ALTER TABLE badge_definitions ADD COLUMN description_en VARCHAR(500) NOT NULL DEFAULT '';
ALTER TABLE badge_definitions ADD COLUMN catalog_active TINYINT(1) NOT NULL DEFAULT 1;
ALTER TABLE badge_definitions ADD COLUMN rule_approved TINYINT(1) NOT NULL DEFAULT 0;
UPDATE badge_definitions SET rule_approved=1 WHERE active=1;

CREATE TABLE IF NOT EXISTS badge_tier_catalog (
    tier_key VARCHAR(32) NOT NULL,
    tier_order INT NOT NULL,
    title VARCHAR(120) NOT NULL,
    title_en VARCHAR(120) NOT NULL DEFAULT '',
    description VARCHAR(500) NOT NULL DEFAULT '',
    description_en VARCHAR(500) NOT NULL DEFAULT '',
    active TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY(tier_key),
    UNIQUE KEY uq_badge_tier_catalog_order (tier_order),
    CONSTRAINT chk_badge_tier_catalog_order CHECK (tier_order>=1)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS badge_tiers (
    badge_key VARCHAR(64) NOT NULL,
    tier_key VARCHAR(32) NOT NULL,
    criteria_json JSON NOT NULL,
    rule_approved TINYINT(1) NOT NULL DEFAULT 0,
    active TINYINT(1) NOT NULL DEFAULT 0,
    rules_version INT NOT NULL DEFAULT 1,
    sort_order INT NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY(badge_key,tier_key),
    KEY idx_badge_tiers_tier (tier_key),
    CONSTRAINT fk_badge_tiers_badge FOREIGN KEY (badge_key) REFERENCES badge_definitions(badge_key),
    CONSTRAINT fk_badge_tiers_tier FOREIGN KEY (tier_key) REFERENCES badge_tier_catalog(tier_key),
    CONSTRAINT chk_badge_tiers_version CHECK (rules_version>=1),
    CONSTRAINT chk_badge_tiers_approved CHECK (rule_approved IN (0,1)),
    CONSTRAINT chk_badge_tiers_active CHECK (active IN (0,1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS user_badge_tiers (
    user_id BIGINT UNSIGNED NOT NULL,
    badge_key VARCHAR(64) NOT NULL,
    tier_key VARCHAR(32) NOT NULL,
    tier_order INT NOT NULL,
    awarded_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    event_id BIGINT UNSIGNED NULL,
    rule_version INT NOT NULL,
    awarded_by VARCHAR(16) NOT NULL DEFAULT 'system',
    PRIMARY KEY(user_id,badge_key,tier_key),
    KEY idx_user_badge_tiers_badge (badge_key,tier_key,awarded_at),
    KEY idx_user_badge_tiers_user (user_id,badge_key,tier_order),
    CONSTRAINT fk_user_badge_tiers_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_user_badge_tiers_tier FOREIGN KEY (badge_key,tier_key) REFERENCES badge_tiers(badge_key,tier_key),
    CONSTRAINT fk_user_badge_tiers_event FOREIGN KEY (event_id) REFERENCES gamification_events(id),
    CONSTRAINT chk_user_badge_tiers_order CHECK (tier_order>=1),
    CONSTRAINT chk_user_badge_tiers_version CHECK (rule_version>=1),
    CONSTRAINT chk_user_badge_tiers_actor CHECK (awarded_by IN ('system','admin'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS medal_ranks (
    rank_key VARCHAR(32) NOT NULL,
    rank_order INT NOT NULL,
    title VARCHAR(120) NOT NULL,
    title_en VARCHAR(120) NOT NULL DEFAULT '',
    description VARCHAR(500) NOT NULL DEFAULT '',
    description_en VARCHAR(500) NOT NULL DEFAULT '',
    active TINYINT(1) NOT NULL DEFAULT 1,
    artwork_ref VARCHAR(255) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY(rank_key),
    UNIQUE KEY uq_medal_ranks_order (rank_order),
    CONSTRAINT chk_medal_ranks_order CHECK (rank_order>=1)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS user_medals (
    user_id BIGINT UNSIGNED NOT NULL,
    rank_key VARCHAR(32) NOT NULL,
    assigned_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    reason VARCHAR(500) NOT NULL,
    source VARCHAR(64) NOT NULL,
    rule_version INT NOT NULL DEFAULT 1,
    assigned_by VARCHAR(16) NOT NULL DEFAULT 'system',
    actor_id BIGINT UNSIGNED NULL,
    PRIMARY KEY(user_id),
    KEY idx_user_medals_rank (rank_key),
    CONSTRAINT fk_user_medals_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_user_medals_rank FOREIGN KEY (rank_key) REFERENCES medal_ranks(rank_key),
    CONSTRAINT chk_user_medals_version CHECK (rule_version>=1),
    CONSTRAINT chk_user_medals_actor CHECK (assigned_by IN ('system','admin'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS user_medal_history (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id BIGINT UNSIGNED NOT NULL,
    previous_rank VARCHAR(32) NULL,
    new_rank VARCHAR(32) NOT NULL,
    reason VARCHAR(500) NOT NULL,
    source VARCHAR(64) NOT NULL,
    rule_version INT NOT NULL,
    assigned_by VARCHAR(16) NOT NULL,
    actor_id BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY(id),
    KEY idx_user_medal_history_user (user_id,id),
    CONSTRAINT fk_user_medal_history_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_user_medal_history_previous FOREIGN KEY (previous_rank) REFERENCES medal_ranks(rank_key),
    CONSTRAINT fk_user_medal_history_new FOREIGN KEY (new_rank) REFERENCES medal_ranks(rank_key),
    CONSTRAINT chk_user_medal_history_version CHECK (rule_version>=1),
    CONSTRAINT chk_user_medal_history_actor CHECK (assigned_by IN ('system','admin'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO gamification_config(skey,svalue) VALUES
    ('badge_progression_policy','unset'),
    ('medal_auto_enabled','0');
