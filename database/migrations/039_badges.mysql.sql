-- Badges and medals (MySQL). Mirrors 039_badges.sqlite.sql.
CREATE TABLE IF NOT EXISTS badge_definitions (
    badge_key VARCHAR(64) NOT NULL,
    title VARCHAR(120) NOT NULL,
    description VARCHAR(500) NOT NULL DEFAULT '',
    kind VARCHAR(16) NOT NULL DEFAULT 'badge',
    category VARCHAR(32) NOT NULL DEFAULT 'general',
    criteria_json JSON NOT NULL,
    rules_version INT NOT NULL DEFAULT 1,
    active TINYINT(1) NOT NULL DEFAULT 0,
    sort_order INT NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY(badge_key),
    KEY idx_badge_definitions_active (active,sort_order),
    CONSTRAINT chk_badge_definitions_kind CHECK (kind IN ('badge','medal')),
    CONSTRAINT chk_badge_definitions_version CHECK (rules_version>=1),
    CONSTRAINT chk_badge_definitions_active CHECK (active IN (0,1)),
    CONSTRAINT chk_badge_definitions_title CHECK (length(trim(title))>0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS user_badges (
    user_id BIGINT UNSIGNED NOT NULL,
    badge_key VARCHAR(64) NOT NULL,
    awarded_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    event_id BIGINT UNSIGNED NULL,
    rule_version INT NOT NULL,
    awarded_by VARCHAR(16) NOT NULL DEFAULT 'system',
    PRIMARY KEY(user_id,badge_key),
    KEY idx_user_badges_badge (badge_key,awarded_at),
    KEY idx_user_badges_user (user_id,awarded_at),
    CONSTRAINT fk_user_badges_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_user_badges_badge FOREIGN KEY (badge_key) REFERENCES badge_definitions(badge_key),
    CONSTRAINT fk_user_badges_event FOREIGN KEY (event_id) REFERENCES gamification_events(id),
    CONSTRAINT chk_user_badges_version CHECK (rule_version>=1),
    CONSTRAINT chk_user_badges_actor CHECK (awarded_by IN ('system','admin'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
