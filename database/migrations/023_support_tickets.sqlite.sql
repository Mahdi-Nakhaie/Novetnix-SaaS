-- Support ticketing, task 01.
--
-- The early panel stored a ticket as (owner, subject, priority, open/closed)
-- and a reply as (ticket, user, body). That is enough to show a list but not to
-- run a support queue: there is no public ticket number, no category, no
-- lifecycle beyond open/closed, no read state, no idempotency key and no way to
-- tell a support reply from a student reply. This migration extends the two
-- existing tables in place; it does not create a parallel ticketing system, so
-- every legacy row, the student panel and the account-deletion path keep
-- working.
--
-- Apply once. database/connection.php performs the same column/index upgrade
-- idempotently on connect, so a live database gains these columns even if this
-- file is never run by hand. Running the file against a database that already
-- has the columns reports "duplicate column name"; that is the expected no-op.
--
-- public_id is the opaque ticket number shown to people. It is not an access
-- control: every query still resolves the row against its owner or an admin.
-- Times stay in the project's UTC 'Y-m-d H:i:s' form.

ALTER TABLE tickets ADD COLUMN public_id TEXT;
ALTER TABLE tickets ADD COLUMN category TEXT NOT NULL DEFAULT 'other';
ALTER TABLE tickets ADD COLUMN updated_at TEXT NOT NULL DEFAULT '';
ALTER TABLE tickets ADD COLUMN last_message_at TEXT;
ALTER TABLE tickets ADD COLUMN closed_at TEXT;
ALTER TABLE tickets ADD COLUMN request_key TEXT;

ALTER TABLE ticket_replies ADD COLUMN sender_type TEXT NOT NULL DEFAULT 'student';
ALTER TABLE ticket_replies ADD COLUMN read_at TEXT;
ALTER TABLE ticket_replies ADD COLUMN updated_at TEXT NOT NULL DEFAULT '';
ALTER TABLE ticket_replies ADD COLUMN request_key TEXT;

-- Backfill before the unique index exists, so legacy rows all carry a number.
UPDATE tickets SET public_id='NV-'||UPPER(HEX(RANDOMBLOB(6))) WHERE public_id IS NULL OR public_id='';
UPDATE tickets SET last_message_at=COALESCE((SELECT MAX(created_at) FROM ticket_replies WHERE ticket_id=tickets.id),created_at) WHERE last_message_at IS NULL OR last_message_at='';
UPDATE tickets SET updated_at=COALESCE(NULLIF(last_message_at,''),created_at) WHERE updated_at IS NULL OR updated_at='';
UPDATE tickets SET closed_at=COALESCE(NULLIF(updated_at,''),created_at) WHERE status='closed' AND (closed_at IS NULL OR closed_at='');
UPDATE ticket_replies SET updated_at=created_at WHERE updated_at IS NULL OR updated_at='';
-- Legacy replies written by an admin account are the support side of the
-- thread. This runs once, inside the migration, so a member who later becomes
-- an admin never has old student messages relabelled.
UPDATE ticket_replies SET sender_type='admin' WHERE EXISTS (SELECT 1 FROM users WHERE users.id=ticket_replies.user_id AND users.role='admin');

CREATE UNIQUE INDEX IF NOT EXISTS uniq_tickets_public ON tickets(public_id);
CREATE UNIQUE INDEX IF NOT EXISTS uniq_tickets_request ON tickets(user_id,request_key) WHERE request_key IS NOT NULL;
CREATE INDEX IF NOT EXISTS idx_tickets_user_last ON tickets(user_id,last_message_at);
CREATE INDEX IF NOT EXISTS idx_tickets_queue ON tickets(status,last_message_at);
CREATE INDEX IF NOT EXISTS idx_ticket_replies_ticket ON ticket_replies(ticket_id,id);
CREATE INDEX IF NOT EXISTS idx_ticket_replies_sender ON ticket_replies(user_id,created_at);
CREATE INDEX IF NOT EXISTS idx_ticket_replies_unread ON ticket_replies(ticket_id,sender_type,read_at);
CREATE UNIQUE INDEX IF NOT EXISTS uniq_ticket_replies_request ON ticket_replies(user_id,request_key) WHERE request_key IS NOT NULL;

-- Attachments are prepared here but no upload endpoint exists in this task:
-- a row names the ticket and, when it belongs to one, the message it came with.
-- storage_path is relative to the private upload root; nothing is served from
-- it directly. ON DELETE SET NULL keeps an admin's uploaded file from blocking
-- an account deletion; ticket deletion still cascades.
CREATE TABLE IF NOT EXISTS ticket_attachments (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    ticket_id INTEGER NOT NULL,
    message_id INTEGER,
    uploaded_by INTEGER,
    storage_path TEXT NOT NULL,
    original_name TEXT NOT NULL,
    mime_type TEXT NOT NULL DEFAULT 'application/octet-stream',
    size_bytes INTEGER NOT NULL CHECK(size_bytes>0),
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY(ticket_id) REFERENCES tickets(id) ON DELETE CASCADE,
    FOREIGN KEY(message_id) REFERENCES ticket_replies(id) ON DELETE CASCADE,
    FOREIGN KEY(uploaded_by) REFERENCES users(id) ON DELETE SET NULL
);
CREATE INDEX IF NOT EXISTS idx_ticket_attachments_ticket ON ticket_attachments(ticket_id,id);
