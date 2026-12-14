-- Gamification audit trail, task 02 (MySQL). Mirrors the SQLite file.
CREATE TABLE IF NOT EXISTS gamification_audit_logs (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    subject_type VARCHAR(32) NOT NULL,
    subject_id BIGINT UNSIGNED NULL,
    event_key VARCHAR(40) NULL,
    action VARCHAR(16) NOT NULL,
    outcome VARCHAR(16) NOT NULL,
    actor_type VARCHAR(8) NOT NULL DEFAULT 'system',
    actor_id BIGINT UNSIGNED NULL,
    correlation_id VARCHAR(40) NULL,
    failure_category VARCHAR(40) NULL,
    detail_json JSON NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY(id),
    KEY idx_gm_audit_subject (subject_type,subject_id),
    KEY idx_gm_audit_action (action,created_at),
    KEY idx_gm_audit_correlation (correlation_id),
    KEY idx_gm_audit_created (created_at),
    CONSTRAINT chk_gm_audit_action CHECK (action IN ('accepted','duplicate','rejected','processed','skipped','failed','retried','recovered')),
    CONSTRAINT chk_gm_audit_outcome CHECK (outcome IN ('success','failure','denied','duplicate')),
    CONSTRAINT chk_gm_audit_actor CHECK (actor_type IN ('system','admin','user'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
