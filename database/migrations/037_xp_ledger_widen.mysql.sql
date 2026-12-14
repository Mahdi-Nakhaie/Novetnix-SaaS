-- XP ledger, task 03 (MySQL). Mirrors 037_xp_ledger_widen.sqlite.sql.
--
-- MySQL 8 can alter the CHECK in place, so no rebuild is needed. The unique
-- index on event_id is a plain unique key: MySQL has no partial index, and a
-- NULL is not equal to another NULL in a unique key, so legacy rows without an
-- event keep their freedom while an event can still pay only once.
ALTER TABLE xp_transactions ADD COLUMN event_id BIGINT UNSIGNED NULL;
ALTER TABLE xp_transactions ADD COLUMN rule_id BIGINT UNSIGNED NULL;
ALTER TABLE xp_transactions ADD COLUMN rule_version INT NULL;
ALTER TABLE xp_transactions ADD COLUMN formula_version INT NULL;
ALTER TABLE xp_transactions ADD COLUMN reversal_of BIGINT UNSIGNED NULL;
ALTER TABLE xp_transactions DROP CHECK chk_xp_transactions_source;
ALTER TABLE xp_transactions ADD CONSTRAINT chk_xp_transactions_source CHECK (source IN (
    'project','achievement','lesson','quiz','course','challenge',
    'dataset','darycheh','community','admin','backfill'
));
ALTER TABLE xp_transactions ADD UNIQUE KEY uq_xp_transactions_event (event_id);
ALTER TABLE xp_transactions ADD KEY idx_xp_transactions_rule (rule_id);
ALTER TABLE xp_transactions ADD CONSTRAINT fk_xp_transactions_event FOREIGN KEY (event_id) REFERENCES gamification_events(id);
ALTER TABLE xp_transactions ADD CONSTRAINT fk_xp_transactions_reversal FOREIGN KEY (reversal_of) REFERENCES xp_transactions(id);
