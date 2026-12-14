-- Badges and medals (task 04-A).
--
-- Two tables, each with one job:
--
--   badge_definitions  what a badge is and what earns it. The condition is
--                      stored, not coded, so a badge can be added, reworded or
--                      disabled without a deploy. Every row ships inactive and
--                      the table ships empty: no badge has been approved yet,
--                      and a definition is a product decision, not a fixture.
--   user_badges        which learner earned which badge, when, and from which
--                      verified event. The primary key is the duplicate guard.
--
-- Deliberately absent:
--   * no xp/nexa column — a badge pays nothing until a reward policy is
--     approved, and the task forbids inventing one;
--   * no progress table — progress is a count of events the engine already
--     recorded, and a second copy of a computable number drifts.
CREATE TABLE IF NOT EXISTS badge_definitions (
    badge_key TEXT PRIMARY KEY,
    title TEXT NOT NULL,
    description TEXT NOT NULL DEFAULT '',
    kind TEXT NOT NULL DEFAULT 'badge' CHECK(kind IN ('badge','medal')),
    category TEXT NOT NULL DEFAULT 'general',
    -- {"event_type":"learning.lesson_completed","metric":"count","threshold":10}
    -- The event type must be one the engine declares; the application refuses
    -- anything else, so a definition can never wait for a fact nobody records.
    criteria_json TEXT NOT NULL CHECK(json_valid(criteria_json)),
    rules_version INTEGER NOT NULL DEFAULT 1 CHECK(rules_version>=1),
    active INTEGER NOT NULL DEFAULT 0 CHECK(active IN (0,1)),
    sort_order INTEGER NOT NULL DEFAULT 0,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CHECK(length(trim(badge_key))>0),
    CHECK(length(trim(title))>0)
);
CREATE INDEX IF NOT EXISTS idx_badge_definitions_active ON badge_definitions(active,sort_order);

CREATE TABLE IF NOT EXISTS user_badges (
    user_id INTEGER NOT NULL,
    badge_key TEXT NOT NULL,
    awarded_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    event_id INTEGER,
    rule_version INTEGER NOT NULL CHECK(rule_version>=1),
    awarded_by TEXT NOT NULL DEFAULT 'system' CHECK(awarded_by IN ('system','admin')),
    -- One row per learner and badge. A replayed event, a retry or two parallel
    -- workers all collide here, which is what makes the award idempotent.
    PRIMARY KEY(user_id,badge_key),
    FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY(badge_key) REFERENCES badge_definitions(badge_key),
    FOREIGN KEY(event_id) REFERENCES gamification_events(id)
);
CREATE INDEX IF NOT EXISTS idx_user_badges_badge ON user_badges(badge_key,awarded_at);
CREATE INDEX IF NOT EXISTS idx_user_badges_user ON user_badges(user_id,awarded_at);
