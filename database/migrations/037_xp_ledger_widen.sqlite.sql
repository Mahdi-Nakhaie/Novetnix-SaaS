-- XP ledger, task 03: widen the ledger so every award can explain itself.
--
-- The 029 ledger knew two sources and carried no reference to the fact that
-- produced it. Task 03 needs three more things from every row:
--
--   event_id        the verified gamification event that caused the award, so
--                   "why did this learner get this XP" is answerable from the
--                   ledger alone;
--   rule_id/version the reward rule that set the amount, so a later balancing
--                   change never rewrites history;
--   reversal_of     the row this one compensates, when an administrator
--                   corrects a mistake. History is never edited or deleted.
--
-- SQLite cannot widen a CHECK in place, so the table is rebuilt and the rows
-- are copied. The copy keeps every id, so nothing that referenced a ledger row
-- by id changes meaning. The migration is guarded by the presence of event_id
-- in database/connection.php, so a second run is a no-op.
CREATE TABLE xp_transactions_new (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL,
    source TEXT NOT NULL CHECK(source IN (
        'project','achievement','lesson','quiz','course','challenge',
        'dataset','darycheh','community','admin','backfill'
    )),
    source_key TEXT NOT NULL CHECK(length(trim(source_key))>0),
    amount INTEGER NOT NULL CHECK(amount>0),
    label TEXT NOT NULL DEFAULT '',
    event_id INTEGER,
    rule_id INTEGER,
    rule_version INTEGER,
    formula_version INTEGER,
    reversal_of INTEGER,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(user_id,source,source_key),
    FOREIGN KEY(user_id) REFERENCES users(id),
    FOREIGN KEY(event_id) REFERENCES gamification_events(id),
    FOREIGN KEY(reversal_of) REFERENCES xp_transactions(id)
);
INSERT INTO xp_transactions_new(id,user_id,source,source_key,amount,label,created_at)
    SELECT id,user_id,source,source_key,amount,label,created_at FROM xp_transactions;
DROP TABLE xp_transactions;
ALTER TABLE xp_transactions_new RENAME TO xp_transactions;
CREATE INDEX IF NOT EXISTS idx_xp_transactions_user ON xp_transactions(user_id,created_at);
CREATE INDEX IF NOT EXISTS idx_xp_transactions_created ON xp_transactions(created_at);
-- One event may produce at most one award. The partial index is what makes a
-- duplicate integration — a second handler, a future module that also pays —
-- impossible at the database level rather than by convention.
CREATE UNIQUE INDEX IF NOT EXISTS uq_xp_transactions_event ON xp_transactions(event_id) WHERE event_id IS NOT NULL;
CREATE INDEX IF NOT EXISTS idx_xp_transactions_rule ON xp_transactions(rule_id);
