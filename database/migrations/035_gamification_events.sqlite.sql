-- Gamification event engine, task 02.
--
-- One row per verified gamification fact. A row is written only after the
-- producing module has committed its own domain write; the event is the
-- record that the fact exists, not a copy of it.
--
-- Two unique keys make repeated delivery harmless at the database level:
--   idempotency_key            the processing identity, defaulted from the
--                              triple below by the emitter;
--   (source_module, source_entity_type, source_event_id)
--                              the natural identity of the fact itself.
-- A second delivery therefore cannot create a second logical event, whatever
-- the request path or the timing.
--
-- Rejected events are not stored here. They are recorded in
-- gamification_audit_logs, so every row in this table is a fact and no reader
-- has to filter rejected rows out of a count.
CREATE TABLE IF NOT EXISTS gamification_events (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    event_key TEXT NOT NULL UNIQUE,
    idempotency_key TEXT NOT NULL UNIQUE,
    event_type TEXT NOT NULL CHECK(length(trim(event_type))>0),
    user_id INTEGER NOT NULL,
    source_module TEXT NOT NULL CHECK(length(trim(source_module))>0),
    source_entity_type TEXT NOT NULL CHECK(length(trim(source_entity_type))>0),
    source_entity_id INTEGER CHECK(source_entity_id IS NULL OR source_entity_id>0),
    source_event_id TEXT NOT NULL CHECK(length(trim(source_event_id))>0),
    occurred_at TEXT NOT NULL,
    payload_json TEXT NOT NULL DEFAULT '{}' CHECK(json_valid(payload_json)),
    status TEXT NOT NULL DEFAULT 'pending' CHECK(status IN ('pending','processing','processed','failed','skipped')),
    attempts INTEGER NOT NULL DEFAULT 0 CHECK(attempts>=0),
    available_at TEXT NOT NULL,
    locked_at TEXT,
    locked_by TEXT,
    last_error TEXT,
    failure_category TEXT,
    processed_at TEXT,
    correlation_id TEXT NOT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    -- A row that is not pending has been handled; only a handled row carries a
    -- processed_at. The pair is what makes the lifecycle observable without a
    -- second status table.
    CHECK((status IN ('processed','skipped','failed') AND processed_at IS NOT NULL)
       OR (status IN ('pending','processing') AND processed_at IS NULL)),
    UNIQUE(source_module,source_entity_type,source_event_id),
    FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE
);
-- The learner's own event history, newest first.
CREATE INDEX IF NOT EXISTS idx_gm_events_user ON gamification_events(user_id,occurred_at);
-- Per-type reporting and the replay scan.
CREATE INDEX IF NOT EXISTS idx_gm_events_type ON gamification_events(event_type,occurred_at);
-- The worker/CLI query: which events are eligible now.
CREATE INDEX IF NOT EXISTS idx_gm_events_status ON gamification_events(status,available_at);
CREATE INDEX IF NOT EXISTS idx_gm_events_created ON gamification_events(created_at);
