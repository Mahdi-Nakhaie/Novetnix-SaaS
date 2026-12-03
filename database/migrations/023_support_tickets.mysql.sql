-- Support ticketing, task 01. See the SQLite twin for the reasoning.
--
-- Apply once. database/connection.php performs the same column/index upgrade
-- idempotently on connect, so a live database gains these columns even if this
-- file is never run by hand. Running the file against a database that already
-- has the columns reports "duplicate column name"; that is the expected no-op.

ALTER TABLE tickets ADD COLUMN public_id VARCHAR(24) NULL;
ALTER TABLE tickets ADD COLUMN category VARCHAR(20) NOT NULL DEFAULT 'other';
ALTER TABLE tickets ADD COLUMN updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP;
ALTER TABLE tickets ADD COLUMN last_message_at DATETIME NULL;
ALTER TABLE tickets ADD COLUMN closed_at DATETIME NULL;
ALTER TABLE tickets ADD COLUMN request_key VARCHAR(64) NULL;

ALTER TABLE ticket_replies ADD COLUMN sender_type VARCHAR(16) NOT NULL DEFAULT 'student';
ALTER TABLE ticket_replies ADD COLUMN read_at DATETIME NULL;
ALTER TABLE ticket_replies ADD COLUMN updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP;
ALTER TABLE ticket_replies ADD COLUMN request_key VARCHAR(64) NULL;

UPDATE tickets SET public_id=CONCAT('NV-',UPPER(HEX(RANDOM_BYTES(6)))) WHERE public_id IS NULL OR public_id='';
UPDATE tickets SET last_message_at=COALESCE((SELECT MAX(created_at) FROM ticket_replies WHERE ticket_id=tickets.id),created_at) WHERE last_message_at IS NULL;
UPDATE tickets SET updated_at=COALESCE(last_message_at,created_at) WHERE updated_at IS NULL;
UPDATE tickets SET closed_at=COALESCE(updated_at,created_at) WHERE status='closed' AND closed_at IS NULL;
UPDATE ticket_replies SET updated_at=created_at WHERE updated_at IS NULL;
UPDATE ticket_replies r INNER JOIN users u ON u.id=r.user_id SET r.sender_type='admin' WHERE u.role='admin';

CREATE UNIQUE INDEX uniq_tickets_public ON tickets(public_id);
CREATE UNIQUE INDEX uniq_tickets_request ON tickets(user_id,request_key);
CREATE INDEX idx_tickets_user_last ON tickets(user_id,last_message_at);
CREATE INDEX idx_tickets_queue ON tickets(status,last_message_at);
CREATE INDEX idx_ticket_replies_ticket ON ticket_replies(ticket_id,id);
CREATE INDEX idx_ticket_replies_sender ON ticket_replies(user_id,created_at);
CREATE INDEX idx_ticket_replies_unread ON ticket_replies(ticket_id,sender_type,read_at);
CREATE UNIQUE INDEX uniq_ticket_replies_request ON ticket_replies(user_id,request_key);

CREATE TABLE IF NOT EXISTS ticket_attachments (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    ticket_id BIGINT UNSIGNED NOT NULL,
    message_id BIGINT UNSIGNED NULL,
    uploaded_by BIGINT UNSIGNED NULL,
    storage_path VARCHAR(255) NOT NULL,
    original_name VARCHAR(255) NOT NULL,
    mime_type VARCHAR(100) NOT NULL DEFAULT 'application/octet-stream',
    size_bytes BIGINT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_ticket_attachments_ticket (ticket_id,id),
    CONSTRAINT fk_ticket_attachments_ticket FOREIGN KEY (ticket_id) REFERENCES tickets(id) ON DELETE CASCADE,
    CONSTRAINT fk_ticket_attachments_message FOREIGN KEY (message_id) REFERENCES ticket_replies(id) ON DELETE CASCADE,
    CONSTRAINT fk_ticket_attachments_user FOREIGN KEY (uploaded_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
