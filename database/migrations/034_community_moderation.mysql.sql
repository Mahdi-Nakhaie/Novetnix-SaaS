-- Community moderation (task 07). See the SQLite twin for the reasoning.
--
-- Additive only. Every table is new and the one users column is nullable, so no
-- existing row is rewritten. The MySQL build of the panel runs each statement
-- on its own, so the ALTER is idempotent through the duplicate-column no-op in
-- database/connection.php.

CREATE TABLE IF NOT EXISTS community_reports (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    content_type VARCHAR(10) NOT NULL,
    content_id BIGINT UNSIGNED NOT NULL,
    post_id BIGINT UNSIGNED NOT NULL,
    reporter_id BIGINT UNSIGNED NOT NULL,
    author_id BIGINT UNSIGNED NULL,
    reason VARCHAR(32) NOT NULL,
    note VARCHAR(500) NOT NULL DEFAULT '',
    status VARCHAR(16) NOT NULL DEFAULT 'new',
    decision_reason VARCHAR(500) NULL,
    decided_by BIGINT UNSIGNED NULL,
    decided_at DATETIME NULL,
    outcome_read_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uniq_report_reporter (reporter_id,content_type,content_id),
    KEY idx_reports_queue (status,created_at,id),
    KEY idx_reports_content (content_type,content_id),
    KEY idx_reports_reporter (reporter_id,created_at),
    KEY idx_reports_post (post_id),
    CONSTRAINT fk_reports_reporter FOREIGN KEY (reporter_id) REFERENCES users(id),
    CONSTRAINT fk_reports_author FOREIGN KEY (author_id) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_reports_decided_by FOREIGN KEY (decided_by) REFERENCES admin_accounts(id) ON DELETE SET NULL,
    CONSTRAINT fk_reports_post FOREIGN KEY (post_id) REFERENCES community_posts(id),
    CONSTRAINT chk_reports_type CHECK (content_type IN ('post','comment')),
    CONSTRAINT chk_reports_status CHECK (status IN ('new','reviewing','confirmed','rejected'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS community_moderation_flags (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    content_type VARCHAR(10) NOT NULL,
    content_id BIGINT UNSIGNED NOT NULL,
    post_id BIGINT UNSIGNED NOT NULL,
    author_id BIGINT UNSIGNED NULL,
    category VARCHAR(32) NOT NULL,
    matches TEXT NOT NULL,
    score INT NOT NULL DEFAULT 0,
    method VARCHAR(32) NOT NULL DEFAULT 'rules',
    method_version VARCHAR(32) NOT NULL DEFAULT 'rules-v1',
    state VARCHAR(16) NOT NULL DEFAULT 'queued',
    reviewed_by BIGINT UNSIGNED NULL,
    reviewed_at DATETIME NULL,
    review_note VARCHAR(500) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uniq_flag_content (content_type,content_id),
    KEY idx_flags_queue (state,created_at,id),
    KEY idx_flags_author (author_id,created_at),
    CONSTRAINT fk_flags_author FOREIGN KEY (author_id) REFERENCES users(id) ON DELETE SET NULL,
    CONSTRAINT fk_flags_reviewed_by FOREIGN KEY (reviewed_by) REFERENCES admin_accounts(id) ON DELETE SET NULL,
    CONSTRAINT fk_flags_post FOREIGN KEY (post_id) REFERENCES community_posts(id),
    CONSTRAINT chk_flags_type CHECK (content_type IN ('post','comment')),
    CONSTRAINT chk_flags_state CHECK (state IN ('queued','cleared','confirmed'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS community_violations (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id BIGINT UNSIGNED NOT NULL,
    category VARCHAR(32) NOT NULL,
    content_type VARCHAR(10) NULL,
    content_id BIGINT UNSIGNED NULL,
    post_id BIGINT UNSIGNED NULL,
    source VARCHAR(16) NOT NULL DEFAULT 'manual',
    report_id BIGINT UNSIGNED NULL,
    flag_id BIGINT UNSIGNED NULL,
    note VARCHAR(500) NOT NULL DEFAULT '',
    created_by BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_violations_user (user_id,created_at,id),
    KEY idx_violations_created (created_at,id),
    CONSTRAINT fk_violations_user FOREIGN KEY (user_id) REFERENCES users(id),
    CONSTRAINT fk_violations_created_by FOREIGN KEY (created_by) REFERENCES admin_accounts(id) ON DELETE SET NULL,
    CONSTRAINT fk_violations_report FOREIGN KEY (report_id) REFERENCES community_reports(id) ON DELETE SET NULL,
    CONSTRAINT fk_violations_flag FOREIGN KEY (flag_id) REFERENCES community_moderation_flags(id) ON DELETE SET NULL,
    CONSTRAINT chk_violations_source CHECK (source IN ('report','detection','manual'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS community_warnings (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id BIGINT UNSIGNED NOT NULL,
    category VARCHAR(32) NOT NULL,
    reason VARCHAR(500) NOT NULL,
    violation_id BIGINT UNSIGNED NULL,
    report_id BIGINT UNSIGNED NULL,
    issued_by BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    read_at DATETIME NULL,
    PRIMARY KEY (id),
    KEY idx_warnings_user (user_id,created_at,id),
    KEY idx_warnings_unread (user_id,read_at),
    CONSTRAINT fk_warnings_user FOREIGN KEY (user_id) REFERENCES users(id),
    CONSTRAINT fk_warnings_violation FOREIGN KEY (violation_id) REFERENCES community_violations(id) ON DELETE SET NULL,
    CONSTRAINT fk_warnings_report FOREIGN KEY (report_id) REFERENCES community_reports(id) ON DELETE SET NULL,
    CONSTRAINT fk_warnings_issued_by FOREIGN KEY (issued_by) REFERENCES admin_accounts(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS community_suspensions (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id BIGINT UNSIGNED NOT NULL,
    category VARCHAR(32) NOT NULL,
    reason VARCHAR(500) NOT NULL,
    note VARCHAR(500) NOT NULL DEFAULT '',
    starts_at DATETIME NOT NULL,
    ends_at DATETIME NULL,
    lifted_at DATETIME NULL,
    lifted_by BIGINT UNSIGNED NULL,
    lift_reason VARCHAR(500) NULL,
    created_by BIGINT UNSIGNED NULL,
    report_id BIGINT UNSIGNED NULL,
    violation_id BIGINT UNSIGNED NULL,
    notice_read_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_suspensions_user (user_id,created_at,id),
    KEY idx_suspensions_state (lifted_at,ends_at),
    CONSTRAINT fk_suspensions_user FOREIGN KEY (user_id) REFERENCES users(id),
    CONSTRAINT fk_suspensions_created_by FOREIGN KEY (created_by) REFERENCES admin_accounts(id) ON DELETE SET NULL,
    CONSTRAINT fk_suspensions_lifted_by FOREIGN KEY (lifted_by) REFERENCES admin_accounts(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

ALTER TABLE users ADD COLUMN suspended_until DATETIME NULL;
ALTER TABLE users ADD INDEX idx_users_suspended_until (status,suspended_until);
