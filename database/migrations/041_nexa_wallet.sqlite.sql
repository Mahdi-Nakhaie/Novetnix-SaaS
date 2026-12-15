-- Task 04-C — NEXA virtual currency ledger.
--
-- Additive only: a new append-only ledger. No existing table is touched and no
-- earning or spending rule is activated — an empty ledger means a zero balance.
--
-- The balance is never stored. It is SUM(amount) over this table, and every
-- row is one signed movement:
--   * kind='earn'   → amount > 0 (a credit)
--   * kind='spend'  → amount < 0 (a debit)
--   * kind='adjust' → amount <> 0 (an operator correction, either sign)
--
-- Duplicate prevention is a database rule, not a convention:
-- UNIQUE(user_id, source, source_key) makes a repeated post with the same
-- source identity a no-op. SQLite and MySQL both allow several NULL
-- source_key rows, so a movement without an identity is never blocked by it.
CREATE TABLE IF NOT EXISTS nexa_transactions (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL,
    amount INTEGER NOT NULL CHECK(amount<>0),
    kind TEXT NOT NULL CHECK(kind IN ('earn','spend','adjust')),
    reason TEXT NOT NULL CHECK(length(trim(reason))>=3),
    source TEXT NOT NULL DEFAULT 'system' CHECK(length(trim(source))>0),
    source_key TEXT,
    actor_id INTEGER,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CHECK(
        (kind='earn' AND amount>0) OR
        (kind='spend' AND amount<0) OR
        (kind='adjust' AND amount<>0)
    ),
    UNIQUE(user_id,source,source_key),
    FOREIGN KEY(user_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY(actor_id) REFERENCES admin_accounts(id) ON DELETE SET NULL
);
CREATE INDEX IF NOT EXISTS idx_nexa_transactions_user ON nexa_transactions(user_id,id);
CREATE INDEX IF NOT EXISTS idx_nexa_transactions_created ON nexa_transactions(created_at);
