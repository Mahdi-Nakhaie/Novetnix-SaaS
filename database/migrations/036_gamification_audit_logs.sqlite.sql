-- Gamification audit trail, task 02.
--
-- One append-only row per engine decision: accepted, rejected, duplicate,
-- processed, skipped, failed, retried, recovered. The subject is generic
-- because later modules (rewards, shop, leagues) audit against their own
-- records through the same table; task 02 only writes subject_type='event'.
--
-- Nothing secret is stored here. A detail row carries identifiers and reason
-- codes, never a payload body, a password, a token or a full phone number.
CREATE TABLE IF NOT EXISTS gamification_audit_logs (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    subject_type TEXT NOT NULL CHECK(length(trim(subject_type))>0),
    subject_id INTEGER,
    event_key TEXT,
    action TEXT NOT NULL CHECK(action IN ('accepted','duplicate','rejected','processed','skipped','failed','retried','recovered')),
    outcome TEXT NOT NULL CHECK(outcome IN ('success','failure','denied','duplicate')),
    actor_type TEXT NOT NULL DEFAULT 'system' CHECK(actor_type IN ('system','admin','user')),
    actor_id INTEGER,
    correlation_id TEXT,
    failure_category TEXT,
    detail_json TEXT CHECK(detail_json IS NULL OR json_valid(detail_json)),
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX IF NOT EXISTS idx_gm_audit_subject ON gamification_audit_logs(subject_type,subject_id);
CREATE INDEX IF NOT EXISTS idx_gm_audit_action ON gamification_audit_logs(action,created_at);
CREATE INDEX IF NOT EXISTS idx_gm_audit_correlation ON gamification_audit_logs(correlation_id);
CREATE INDEX IF NOT EXISTS idx_gm_audit_created ON gamification_audit_logs(created_at);
