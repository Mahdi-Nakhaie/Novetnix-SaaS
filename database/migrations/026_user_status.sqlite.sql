-- Admin panel, task 04: the account status the users module manages.
--
-- Additive only. Four nullable/defaulted columns are added to users; no row is
-- rewritten and no existing column changes, so every current account becomes
-- 'active' and keeps its data. The reason and the acting owner are stored with
-- the suspension so the panel can show who suspended an account and why, which
-- is the same record the audit log keeps.

ALTER TABLE users ADD COLUMN status TEXT NOT NULL DEFAULT 'active';
ALTER TABLE users ADD COLUMN suspended_at TEXT;
ALTER TABLE users ADD COLUMN suspended_reason TEXT;
ALTER TABLE users ADD COLUMN suspended_by INTEGER;
