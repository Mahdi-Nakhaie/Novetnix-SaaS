-- XP reward configuration, level formula configuration and level history
-- (MySQL). Mirrors 038_xp_rules_and_levels.sqlite.sql.
CREATE TABLE IF NOT EXISTS gamification_config (
    skey VARCHAR(64) NOT NULL,
    svalue VARCHAR(255) NOT NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY(skey)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
INSERT IGNORE INTO gamification_config(skey,svalue) VALUES
    ('level_model','legacy_continuation'),
    ('level_model_version','1'),
    ('xp_rules_enabled','0');

CREATE TABLE IF NOT EXISTS reward_rules (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    event_type VARCHAR(64) NOT NULL,
    variant_key VARCHAR(64) NOT NULL DEFAULT '',
    xp_amount INT NOT NULL,
    active TINYINT(1) NOT NULL DEFAULT 0,
    rule_version INT NOT NULL DEFAULT 1,
    daily_cap INT NULL,
    conditions_json JSON NULL,
    effective_from DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    note VARCHAR(255) NOT NULL DEFAULT '',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY(id),
    UNIQUE KEY uq_reward_rules_version (event_type,variant_key,rule_version),
    KEY idx_reward_rules_type (event_type,active),
    CONSTRAINT chk_reward_rules_amount CHECK (xp_amount>=0),
    CONSTRAINT chk_reward_rules_active CHECK (active IN (0,1)),
    CONSTRAINT chk_reward_rules_version CHECK (rule_version>=1),
    CONSTRAINT chk_reward_rules_cap CHECK (daily_cap IS NULL OR daily_cap>0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS xp_level_history (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id BIGINT UNSIGNED NOT NULL,
    level INT NOT NULL,
    xp_before BIGINT NOT NULL,
    xp_after BIGINT NOT NULL,
    event_id BIGINT UNSIGNED NULL,
    formula_version INT NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY(id),
    UNIQUE KEY uq_xp_level_history_level (user_id,level),
    KEY idx_xp_level_history_user (user_id,created_at),
    CONSTRAINT fk_xp_level_history_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_xp_level_history_event FOREIGN KEY (event_id) REFERENCES gamification_events(id),
    CONSTRAINT chk_xp_level_history_level CHECK (level>=2),
    CONSTRAINT chk_xp_level_history_xp CHECK (xp_before>=0 AND xp_after>=xp_before)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
