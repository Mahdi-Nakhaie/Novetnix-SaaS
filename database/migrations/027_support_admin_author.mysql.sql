-- Admin panel, task 06. See the SQLite twin for the reasoning.
--
-- Additive: user_id becomes nullable so a reply can name either a learner or an
-- owner, and admin_account_id carries the owner's identity. Existing replies
-- keep their user_id and are untouched. Run once; the connection guard checks
-- for the column first.

ALTER TABLE ticket_replies MODIFY user_id BIGINT UNSIGNED NULL;
ALTER TABLE ticket_replies ADD COLUMN admin_account_id BIGINT UNSIGNED NULL;
ALTER TABLE ticket_replies ADD INDEX idx_ticket_replies_admin (admin_account_id,created_at);
ALTER TABLE ticket_replies ADD UNIQUE INDEX uniq_ticket_replies_admin_request (admin_account_id,request_key);
ALTER TABLE ticket_replies ADD CONSTRAINT fk_ticket_replies_admin FOREIGN KEY (admin_account_id) REFERENCES admin_accounts(id) ON DELETE SET NULL;
