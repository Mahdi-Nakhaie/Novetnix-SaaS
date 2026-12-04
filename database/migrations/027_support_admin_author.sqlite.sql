-- Admin panel, task 06: the author of a support reply.
--
-- The support thread already records a reply's author as a users row, which is
-- right for a learner. The panel's owner is not a users row: it lives in
-- admin_accounts, and the two identities are deliberately separate. Recording
-- an owner's reply as the learner's own row would misattribute the message, and
-- creating a fake users row would inflate every user count in the product.
--
-- So the thread gains a nullable admin_account_id, and user_id becomes nullable
-- because exactly one of the two is set for any reply. No row is dropped: the
-- table is rebuilt with the same columns and every existing reply is copied
-- across unchanged. Student replies keep their user_id and behave exactly as
-- before; the student panel reads sender_type, which does not change.
--
-- SQLite cannot drop NOT NULL in place, hence the rebuild. The connection guard
-- runs this only while admin_account_id is missing, so a database that already
-- has it is never rebuilt again.

PRAGMA foreign_keys=OFF;
BEGIN;

CREATE TABLE ticket_replies_new (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    ticket_id INTEGER NOT NULL,
    user_id INTEGER,
    body TEXT NOT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    sender_type TEXT NOT NULL DEFAULT 'student',
    read_at TEXT,
    updated_at TEXT NOT NULL DEFAULT '',
    request_key TEXT,
    admin_account_id INTEGER,
    FOREIGN KEY(ticket_id) REFERENCES tickets(id),
    FOREIGN KEY(user_id) REFERENCES users(id),
    FOREIGN KEY(admin_account_id) REFERENCES admin_accounts(id) ON DELETE SET NULL
);

INSERT INTO ticket_replies_new(id,ticket_id,user_id,body,created_at,sender_type,read_at,updated_at,request_key)
SELECT id,ticket_id,user_id,body,created_at,sender_type,read_at,updated_at,request_key FROM ticket_replies;

DROP TABLE ticket_replies;
ALTER TABLE ticket_replies_new RENAME TO ticket_replies;

CREATE INDEX IF NOT EXISTS idx_ticket_replies_ticket ON ticket_replies(ticket_id,id);
CREATE INDEX IF NOT EXISTS idx_ticket_replies_sender ON ticket_replies(user_id,created_at);
CREATE INDEX IF NOT EXISTS idx_ticket_replies_unread ON ticket_replies(ticket_id,sender_type,read_at);
CREATE INDEX IF NOT EXISTS idx_ticket_replies_admin ON ticket_replies(admin_account_id,created_at);
CREATE UNIQUE INDEX IF NOT EXISTS uniq_ticket_replies_request ON ticket_replies(user_id,request_key) WHERE request_key IS NOT NULL;
CREATE UNIQUE INDEX IF NOT EXISTS uniq_ticket_replies_admin_request ON ticket_replies(admin_account_id,request_key) WHERE request_key IS NOT NULL;

COMMIT;
PRAGMA foreign_keys=ON;
