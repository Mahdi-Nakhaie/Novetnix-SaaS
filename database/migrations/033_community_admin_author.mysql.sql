-- Community administration (task 06): the owner as a community author.
--
-- The SQLite file rebuilds both tables because SQLite cannot drop NOT NULL in
-- place. MySQL can, so the change is the two statements that matter plus the
-- key that reads the new column. The connection guard runs this only while
-- admin_account_id is missing, so a database that already has it is untouched.
--
-- Exactly one of user_id and admin_account_id is set for any row; the service
-- layer enforces that, because MySQL would otherwise need a CHECK that the
-- ON DELETE SET NULL of the admin key could contradict.

ALTER TABLE community_posts MODIFY user_id BIGINT UNSIGNED NULL;
ALTER TABLE community_posts ADD COLUMN admin_account_id BIGINT UNSIGNED NULL;
ALTER TABLE community_posts ADD CONSTRAINT fk_posts_admin FOREIGN KEY (admin_account_id) REFERENCES admin_accounts(id) ON DELETE SET NULL;
ALTER TABLE community_posts ADD INDEX idx_posts_admin_visible (admin_account_id,status,deleted_at,id);

ALTER TABLE community_replies MODIFY user_id BIGINT UNSIGNED NULL;
ALTER TABLE community_replies ADD COLUMN admin_account_id BIGINT UNSIGNED NULL;
ALTER TABLE community_replies ADD CONSTRAINT fk_replies_admin FOREIGN KEY (admin_account_id) REFERENCES admin_accounts(id) ON DELETE SET NULL;
ALTER TABLE community_replies ADD INDEX idx_replies_admin (admin_account_id,created_at);
