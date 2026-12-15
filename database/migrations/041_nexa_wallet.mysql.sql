-- Task 04-C — NEXA virtual currency ledger (MySQL).
-- Mirrors 041_nexa_wallet.sqlite.sql. Additive only.

CREATE TABLE IF NOT EXISTS nexa_transactions (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_id BIGINT UNSIGNED NOT NULL,
    amount BIGINT NOT NULL,
    kind VARCHAR(16) NOT NULL,
    reason VARCHAR(200) NOT NULL,
    source VARCHAR(64) NOT NULL DEFAULT 'system',
    source_key VARCHAR(128) NULL,
    actor_id BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY(id),
    UNIQUE KEY uq_nexa_transactions_source (user_id,source,source_key),
    KEY idx_nexa_transactions_user (user_id,id),
    KEY idx_nexa_transactions_created (created_at),
    CONSTRAINT fk_nexa_transactions_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_nexa_transactions_actor FOREIGN KEY (actor_id) REFERENCES admin_accounts(id) ON DELETE SET NULL,
    CONSTRAINT chk_nexa_transactions_amount CHECK (amount<>0),
    CONSTRAINT chk_nexa_transactions_kind CHECK (kind IN ('earn','spend','adjust')),
    CONSTRAINT chk_nexa_transactions_sign CHECK (
        (kind='earn' AND amount>0) OR
        (kind='spend' AND amount<0) OR
        (kind='adjust' AND amount<>0)
    ),
    CONSTRAINT chk_nexa_transactions_reason CHECK (CHAR_LENGTH(TRIM(reason))>=3)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
