-- Admin panel, task 01: owner authentication, one-time bootstrap, admin
-- sessions, login throttling and the audit trail.
--
-- Additive only. Nothing here touches users, admin_credentials or any table the
-- student side reads, so existing accounts, login, OTP and panel data are
-- unaffected. The admin identity is deliberately its own table: an owner is not
-- a student with a flag, and the admin session never mixes with the student
-- session.
--
-- Apply once, before the code that uses these tables is deployed. Every
-- statement is idempotent and database/connection.php also runs the schema
-- file on each connect, so a database that receives this migration twice is
-- left unchanged.
--
-- public/index.php opens no student session for /admin requests; the admin's
-- own cookie is noventix_admin (path /admin, HttpOnly, SameSite=Lax, Secure on
-- HTTPS) and it resolves to one row in admin_sessions.

CREATE TABLE IF NOT EXISTS admin_accounts (id INTEGER PRIMARY KEY AUTOINCREMENT, username TEXT NOT NULL UNIQUE, phone TEXT NOT NULL UNIQUE, password_hash TEXT NOT NULL, role TEXT NOT NULL DEFAULT 'owner' CHECK(role IN ('owner')), status TEXT NOT NULL DEFAULT 'active' CHECK(status IN ('active','disabled')), password_changed_at INTEGER NOT NULL, created_at INTEGER NOT NULL, updated_at INTEGER NOT NULL, CHECK(length(username) BETWEEN 4 AND 32), CHECK(length(phone)=11));

-- The single bootstrap guard row. Setup may create an owner only while this
-- reads 'armed', and only the request whose guarded UPDATE changes that row may
-- proceed, so two simultaneous submissions cannot both create an owner.
CREATE TABLE IF NOT EXISTS admin_bootstrap (id INTEGER PRIMARY KEY CHECK(id=1), state TEXT NOT NULL DEFAULT 'armed' CHECK(state IN ('armed','consumed')), owner_id INTEGER, consumed_at INTEGER, updated_at INTEGER NOT NULL, FOREIGN KEY(owner_id) REFERENCES admin_accounts(id) ON DELETE SET NULL);
INSERT OR IGNORE INTO admin_bootstrap(id,state,updated_at) VALUES (1,'armed',CAST(strftime('%s','now') AS INTEGER));

-- A login stores a selector and the hash of a secret validator; the cookie
-- carries the pair, the database never holds the validator itself.
CREATE TABLE IF NOT EXISTS admin_sessions (id INTEGER PRIMARY KEY AUTOINCREMENT, account_id INTEGER NOT NULL, selector TEXT NOT NULL UNIQUE, validator_hash TEXT NOT NULL, csrf_secret TEXT NOT NULL, created_at INTEGER NOT NULL, last_seen_at INTEGER NOT NULL, expires_at INTEGER NOT NULL, absolute_expires_at INTEGER NOT NULL, ip_hash TEXT NOT NULL DEFAULT '', user_agent_hash TEXT NOT NULL DEFAULT '', FOREIGN KEY(account_id) REFERENCES admin_accounts(id) ON DELETE CASCADE);
CREATE INDEX IF NOT EXISTS idx_admin_sessions_account ON admin_sessions(account_id);
CREATE INDEX IF NOT EXISTS idx_admin_sessions_expiry ON admin_sessions(expires_at);

-- Temporary delay after repeated failures. The lock expires on its own; it is
-- never a permanent account lock, so an attacker cannot disable the owner.
CREATE TABLE IF NOT EXISTS admin_login_throttle (tkey TEXT PRIMARY KEY, failures INTEGER NOT NULL DEFAULT 0, window_start INTEGER NOT NULL, locked_until INTEGER NOT NULL DEFAULT 0, updated_at INTEGER NOT NULL);

CREATE TABLE IF NOT EXISTS admin_audit_log (id INTEGER PRIMARY KEY AUTOINCREMENT, account_id INTEGER, event TEXT NOT NULL, outcome TEXT NOT NULL CHECK(outcome IN ('success','failure','denied')), ip_hash TEXT NOT NULL DEFAULT '', user_agent_hash TEXT NOT NULL DEFAULT '', detail TEXT, created_at INTEGER NOT NULL, FOREIGN KEY(account_id) REFERENCES admin_accounts(id) ON DELETE SET NULL);
CREATE INDEX IF NOT EXISTS idx_admin_audit_created ON admin_audit_log(created_at);
CREATE INDEX IF NOT EXISTS idx_admin_audit_event ON admin_audit_log(event,created_at);
CREATE INDEX IF NOT EXISTS idx_admin_audit_account ON admin_audit_log(account_id,created_at);
