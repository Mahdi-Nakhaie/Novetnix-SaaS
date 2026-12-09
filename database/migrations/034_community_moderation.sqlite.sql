-- Community moderation (task 07): user reports, the detection queue, violation
-- records, warnings and suspension history.
--
-- Additive only. No community post, comment, reaction or user row is rewritten
-- and nothing is dropped: every table below is new, and the single new users
-- column is nullable, so every existing account keeps its data and becomes a
-- normal active account unless it was already suspended by the owner.
--
-- A suspension still uses the account status the panel already had
-- (users.status='suspended'). `suspended_until` adds the missing piece — when
-- the suspension ends. NULL keeps the existing meaning: an account the owner
-- blocked indefinitely, which cannot sign in at all. A dated suspension lets
-- the member sign in and see their own status, while every write path refuses
-- new content; an expired one is treated as active everywhere, so expiry never
-- depends on someone pressing a button.

CREATE TABLE IF NOT EXISTS community_reports (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    content_type TEXT NOT NULL CHECK(content_type IN ('post','comment')),
    content_id INTEGER NOT NULL CHECK(content_id>0),
    post_id INTEGER NOT NULL CHECK(post_id>0),
    reporter_id INTEGER NOT NULL,
    author_id INTEGER,
    reason TEXT NOT NULL,
    note TEXT NOT NULL DEFAULT '',
    status TEXT NOT NULL DEFAULT 'new' CHECK(status IN ('new','reviewing','confirmed','rejected')),
    decision_reason TEXT,
    decided_by INTEGER,
    decided_at TEXT,
    outcome_read_at TEXT,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT,
    UNIQUE(reporter_id,content_type,content_id),
    FOREIGN KEY(reporter_id) REFERENCES users(id),
    FOREIGN KEY(author_id) REFERENCES users(id) ON DELETE SET NULL,
    FOREIGN KEY(decided_by) REFERENCES admin_accounts(id) ON DELETE SET NULL,
    FOREIGN KEY(post_id) REFERENCES community_posts(id)
);
CREATE INDEX IF NOT EXISTS idx_reports_queue ON community_reports(status,created_at,id);
CREATE INDEX IF NOT EXISTS idx_reports_content ON community_reports(content_type,content_id);
CREATE INDEX IF NOT EXISTS idx_reports_reporter ON community_reports(reporter_id,created_at);
CREATE INDEX IF NOT EXISTS idx_reports_post ON community_reports(post_id);

CREATE TABLE IF NOT EXISTS community_moderation_flags (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    content_type TEXT NOT NULL CHECK(content_type IN ('post','comment')),
    content_id INTEGER NOT NULL CHECK(content_id>0),
    post_id INTEGER NOT NULL CHECK(post_id>0),
    author_id INTEGER,
    category TEXT NOT NULL,
    matches TEXT NOT NULL DEFAULT '[]',
    score INTEGER NOT NULL DEFAULT 0,
    method TEXT NOT NULL DEFAULT 'rules',
    method_version TEXT NOT NULL DEFAULT 'rules-v1',
    state TEXT NOT NULL DEFAULT 'queued' CHECK(state IN ('queued','cleared','confirmed')),
    reviewed_by INTEGER,
    reviewed_at TEXT,
    review_note TEXT,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TEXT,
    UNIQUE(content_type,content_id),
    FOREIGN KEY(author_id) REFERENCES users(id) ON DELETE SET NULL,
    FOREIGN KEY(reviewed_by) REFERENCES admin_accounts(id) ON DELETE SET NULL,
    FOREIGN KEY(post_id) REFERENCES community_posts(id)
);
CREATE INDEX IF NOT EXISTS idx_flags_queue ON community_moderation_flags(state,created_at,id);
CREATE INDEX IF NOT EXISTS idx_flags_author ON community_moderation_flags(author_id,created_at);

CREATE TABLE IF NOT EXISTS community_violations (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL,
    category TEXT NOT NULL,
    content_type TEXT,
    content_id INTEGER,
    post_id INTEGER,
    source TEXT NOT NULL DEFAULT 'manual' CHECK(source IN ('report','detection','manual')),
    report_id INTEGER,
    flag_id INTEGER,
    note TEXT NOT NULL DEFAULT '',
    created_by INTEGER,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY(user_id) REFERENCES users(id),
    FOREIGN KEY(created_by) REFERENCES admin_accounts(id) ON DELETE SET NULL,
    FOREIGN KEY(report_id) REFERENCES community_reports(id) ON DELETE SET NULL,
    FOREIGN KEY(flag_id) REFERENCES community_moderation_flags(id) ON DELETE SET NULL
);
CREATE INDEX IF NOT EXISTS idx_violations_user ON community_violations(user_id,created_at,id);
CREATE INDEX IF NOT EXISTS idx_violations_created ON community_violations(created_at,id);

CREATE TABLE IF NOT EXISTS community_warnings (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL,
    category TEXT NOT NULL,
    reason TEXT NOT NULL,
    violation_id INTEGER,
    report_id INTEGER,
    issued_by INTEGER,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    read_at TEXT,
    FOREIGN KEY(user_id) REFERENCES users(id),
    FOREIGN KEY(violation_id) REFERENCES community_violations(id) ON DELETE SET NULL,
    FOREIGN KEY(report_id) REFERENCES community_reports(id) ON DELETE SET NULL,
    FOREIGN KEY(issued_by) REFERENCES admin_accounts(id) ON DELETE SET NULL
);
CREATE INDEX IF NOT EXISTS idx_warnings_user ON community_warnings(user_id,created_at,id);
CREATE INDEX IF NOT EXISTS idx_warnings_unread ON community_warnings(user_id,read_at);

-- One row per suspension event. It is the history the account row cannot keep:
-- reactivating clears users.suspended_* but never rewrites this record, so a
-- lifted or expired suspension still answers "who, why, when, until".
-- ends_at NULL is the owner's indefinite block from the users module; every
-- suspension started from community moderation has a real end date.
CREATE TABLE IF NOT EXISTS community_suspensions (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL,
    category TEXT NOT NULL,
    reason TEXT NOT NULL,
    note TEXT NOT NULL DEFAULT '',
    starts_at TEXT NOT NULL,
    ends_at TEXT,
    lifted_at TEXT,
    lifted_by INTEGER,
    lift_reason TEXT,
    created_by INTEGER,
    report_id INTEGER,
    violation_id INTEGER,
    notice_read_at TEXT,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY(user_id) REFERENCES users(id),
    FOREIGN KEY(created_by) REFERENCES admin_accounts(id) ON DELETE SET NULL,
    FOREIGN KEY(lifted_by) REFERENCES admin_accounts(id) ON DELETE SET NULL
);
CREATE INDEX IF NOT EXISTS idx_suspensions_user ON community_suspensions(user_id,created_at,id);
CREATE INDEX IF NOT EXISTS idx_suspensions_state ON community_suspensions(lifted_at,ends_at);

ALTER TABLE users ADD COLUMN suspended_until TEXT;
CREATE INDEX IF NOT EXISTS idx_users_suspended_until ON users(status,suspended_until);
