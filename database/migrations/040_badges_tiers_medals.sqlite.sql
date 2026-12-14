-- Task 04-A.1 — badge tiers and a separate medal system.
--
-- Additive only. Every existing row, slug, the `kind` column and every
-- timestamp is preserved; nothing is renamed, reinterpreted or deleted.
--
-- The three approved decisions this file implements:
--   1. medals live in their own tables, never as a badge kind;
--   2. `title` is the Persian name and `title_en` the English one, with the
--      same pair for descriptions; slugs never depend on a display name;
--   3. the current tier is derived from the earned-tier ledger, never stored.

-- 1. Bilingual copy and explicit status on badge_definitions ----------------
ALTER TABLE badge_definitions ADD COLUMN title_en TEXT NOT NULL DEFAULT '';
ALTER TABLE badge_definitions ADD COLUMN description_en TEXT NOT NULL DEFAULT '';
-- catalog_active: the approved identity is listed. Separate from `active`
-- (the earning rule is switched on), because an approved name is not an
-- approved condition.
ALTER TABLE badge_definitions ADD COLUMN catalog_active INTEGER NOT NULL DEFAULT 1 CHECK(catalog_active IN (0,1));
-- rule_approved: the earning conditions have product approval. A new row
-- starts at 0; an existing definition was switched on by an operator, which is
-- the approved activation act, so it keeps behaving as it did.
ALTER TABLE badge_definitions ADD COLUMN rule_approved INTEGER NOT NULL DEFAULT 0 CHECK(rule_approved IN (0,1));
UPDATE badge_definitions SET rule_approved=1 WHERE active=1;

-- 2. The six approved tier identities --------------------------------------
-- Independent of any badge: a tier is a name and an order, nothing else.
-- Descriptions ship empty because no official copy has been approved.
CREATE TABLE IF NOT EXISTS badge_tier_catalog (
    tier_key TEXT PRIMARY KEY,
    tier_order INTEGER NOT NULL UNIQUE CHECK(tier_order>=1),
    title TEXT NOT NULL,
    title_en TEXT NOT NULL DEFAULT '',
    description TEXT NOT NULL DEFAULT '',
    description_en TEXT NOT NULL DEFAULT '',
    active INTEGER NOT NULL DEFAULT 1 CHECK(active IN (0,1)),
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CHECK(length(trim(tier_key))>0),
    CHECK(length(trim(title))>0)
);

-- 3. Which tiers a badge uses, each with its own rule ----------------------
-- No row ships for any badge: the assignment of tiers to badges is not
-- approved, and an empty table cannot award anything by accident.
CREATE TABLE IF NOT EXISTS badge_tiers (
    badge_key TEXT NOT NULL,
    tier_key TEXT NOT NULL,
    criteria_json TEXT NOT NULL CHECK(json_valid(criteria_json)),
    rule_approved INTEGER NOT NULL DEFAULT 0 CHECK(rule_approved IN (0,1)),
    active INTEGER NOT NULL DEFAULT 0 CHECK(active IN (0,1)),
    rules_version INTEGER NOT NULL DEFAULT 1 CHECK(rules_version>=1),
    sort_order INTEGER NOT NULL DEFAULT 0,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY(badge_key,tier_key),
    FOREIGN KEY(badge_key) REFERENCES badge_definitions(badge_key),
    FOREIGN KEY(tier_key) REFERENCES badge_tier_catalog(tier_key)
);

-- 4. Earned tiers: an immutable ledger -------------------------------------
-- `tier_order` is a snapshot taken at award time, so a later change to the
-- catalog order cannot rewrite what an old award meant. Nothing updates or
-- deletes a row here; a revocation, if ever approved, is a new audit row.
CREATE TABLE IF NOT EXISTS user_badge_tiers (
    user_id INTEGER NOT NULL,
    badge_key TEXT NOT NULL,
    tier_key TEXT NOT NULL,
    tier_order INTEGER NOT NULL CHECK(tier_order>=1),
    awarded_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    event_id INTEGER,
    rule_version INTEGER NOT NULL CHECK(rule_version>=1),
    awarded_by TEXT NOT NULL DEFAULT 'system' CHECK(awarded_by IN ('system','admin')),
    PRIMARY KEY(user_id,badge_key,tier_key),
    FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY(badge_key,tier_key) REFERENCES badge_tiers(badge_key,tier_key),
    FOREIGN KEY(event_id) REFERENCES gamification_events(id)
);
CREATE INDEX IF NOT EXISTS idx_user_badge_tiers_badge ON user_badge_tiers(badge_key,tier_key,awarded_at);
CREATE INDEX IF NOT EXISTS idx_user_badge_tiers_user ON user_badge_tiers(user_id,badge_key,tier_order);

-- 5. Medal ranks: the seven approved identities ----------------------------
-- `artwork_ref` is optional metadata for artwork the product owner supplies.
-- It is empty here on purpose: no file path is invented.
CREATE TABLE IF NOT EXISTS medal_ranks (
    rank_key TEXT PRIMARY KEY,
    rank_order INTEGER NOT NULL UNIQUE CHECK(rank_order>=1),
    title TEXT NOT NULL,
    title_en TEXT NOT NULL DEFAULT '',
    description TEXT NOT NULL DEFAULT '',
    description_en TEXT NOT NULL DEFAULT '',
    active INTEGER NOT NULL DEFAULT 1 CHECK(active IN (0,1)),
    artwork_ref TEXT,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CHECK(length(trim(rank_key))>0),
    CHECK(length(trim(title))>0)
);

-- 6. One current global medal per learner ----------------------------------
-- The primary key on user_id is what makes "one overall medal" a database
-- rule rather than a convention. No row means "no earned rank"; no default
-- Copper row is ever written.
CREATE TABLE IF NOT EXISTS user_medals (
    user_id INTEGER PRIMARY KEY,
    rank_key TEXT NOT NULL,
    assigned_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    reason TEXT NOT NULL,
    source TEXT NOT NULL,
    rule_version INTEGER NOT NULL DEFAULT 1 CHECK(rule_version>=1),
    assigned_by TEXT NOT NULL DEFAULT 'system' CHECK(assigned_by IN ('system','admin')),
    actor_id INTEGER,
    FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY(rank_key) REFERENCES medal_ranks(rank_key)
);

-- 7. Append-only rank history ----------------------------------------------
CREATE TABLE IF NOT EXISTS user_medal_history (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL,
    previous_rank TEXT,
    new_rank TEXT NOT NULL,
    reason TEXT NOT NULL,
    source TEXT NOT NULL,
    rule_version INTEGER NOT NULL CHECK(rule_version>=1),
    assigned_by TEXT NOT NULL CHECK(assigned_by IN ('system','admin')),
    actor_id INTEGER,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY(previous_rank) REFERENCES medal_ranks(rank_key),
    FOREIGN KEY(new_rank) REFERENCES medal_ranks(rank_key)
);
CREATE INDEX IF NOT EXISTS idx_user_medal_history_user ON user_medal_history(user_id,id);

-- 8. Configuration: both switches start in the safest position -------------
INSERT OR IGNORE INTO gamification_config(skey,svalue) VALUES
    ('badge_progression_policy','unset'),
    ('medal_auto_enabled','0');
