-- XP reward configuration, level formula configuration and level history.
--
-- Three tables, each with one job:
--
--   gamification_config  the tunables the XP domain reads instead of hardcoding
--                        them: which level model is active, its version, and
--                        the master switch that keeps unapproved reward values
--                        from paying anything.
--   reward_rules         the approved amount for an event type, versioned so a
--                        later balancing change never rewrites an old award.
--                        A rule is only applied while it is active; every row
--                        ships inactive because no value has been approved yet.
--   xp_level_history     one row per level a learner has reached, ever. The
--                        unique key is what stops a replayed award from
--                        recording the same level-up twice.
CREATE TABLE IF NOT EXISTS gamification_config (
    skey TEXT PRIMARY KEY,
    svalue TEXT NOT NULL,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP
);
INSERT OR IGNORE INTO gamification_config(skey,svalue) VALUES
    ('level_model','legacy_continuation'),
    ('level_model_version','1'),
    -- Off until a product owner approves the per-event values. With it off the
    -- XP handlers record a skip and pay nothing, so the pipeline can be live
    -- and honest at the same time.
    ('xp_rules_enabled','0');

CREATE TABLE IF NOT EXISTS reward_rules (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    event_type TEXT NOT NULL CHECK(length(trim(event_type))>0),
    variant_key TEXT NOT NULL DEFAULT '',
    xp_amount INTEGER NOT NULL CHECK(xp_amount>=0),
    active INTEGER NOT NULL DEFAULT 0 CHECK(active IN (0,1)),
    rule_version INTEGER NOT NULL DEFAULT 1 CHECK(rule_version>=1),
    daily_cap INTEGER CHECK(daily_cap IS NULL OR daily_cap>0),
    conditions_json TEXT CHECK(conditions_json IS NULL OR json_valid(conditions_json)),
    effective_from TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    note TEXT NOT NULL DEFAULT '',
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(event_type,variant_key,rule_version)
);
-- At most one active rule per event type and variant. SQLite supports a
-- partial index, so the rule is enforced by the database rather than by the
-- code that writes it.
CREATE UNIQUE INDEX IF NOT EXISTS uq_reward_rules_active ON reward_rules(event_type,variant_key) WHERE active=1;
CREATE INDEX IF NOT EXISTS idx_reward_rules_type ON reward_rules(event_type,active);

CREATE TABLE IF NOT EXISTS xp_level_history (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL,
    level INTEGER NOT NULL CHECK(level>=2),
    xp_before INTEGER NOT NULL CHECK(xp_before>=0),
    xp_after INTEGER NOT NULL CHECK(xp_after>=xp_before),
    event_id INTEGER,
    formula_version INTEGER NOT NULL CHECK(formula_version>=1),
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    -- A learner reaches a given level once. Re-processing the same award, a
    -- retry or a duplicate integration therefore cannot record it again.
    UNIQUE(user_id,level),
    FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY(event_id) REFERENCES gamification_events(id)
);
CREATE INDEX IF NOT EXISTS idx_xp_level_history_user ON xp_level_history(user_id,created_at);
