-- Community administration (task 06): a post or a comment may be written by
-- the panel owner.
--
-- The owner is an admin_accounts row, not a users row: the two identities are
-- deliberately separate (see 027_support_admin_author, which made the same
-- change for support replies). Recording an owner's post as a learner's row
-- would misattribute it, and creating a fake users row would inflate every
-- user count in the product. So both community tables gain a nullable
-- admin_account_id, and user_id becomes nullable because exactly one of the
-- two is set for any row.
--
-- Nothing is dropped: both tables are rebuilt with the same columns, every row
-- is copied across with its id, and the indexes are recreated. Student content
-- keeps its user_id and behaves exactly as before.
--
-- SQLite cannot drop NOT NULL in place, hence the rebuild. The connection guard
-- runs this only while admin_account_id is missing, so a database that already
-- has it is never rebuilt again.

PRAGMA foreign_keys=OFF;
BEGIN;

DROP TABLE IF EXISTS community_posts_new;
CREATE TABLE community_posts_new (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER,
    admin_account_id INTEGER,
    title TEXT NOT NULL,
    body TEXT NOT NULL,
    kind TEXT NOT NULL DEFAULT 'discussion' CHECK(kind IN ('question','discussion')),
    category TEXT NOT NULL DEFAULT 'general' CHECK(category IN ('programming','ai','data','projects','questions','general')),
    status TEXT NOT NULL DEFAULT 'published' CHECK(status IN ('published','hidden','pending')),
    image TEXT NOT NULL DEFAULT '',
    updated_at TEXT,
    deleted_at TEXT,
    deleted_by INTEGER,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY(user_id) REFERENCES users(id),
    FOREIGN KEY(admin_account_id) REFERENCES admin_accounts(id) ON DELETE SET NULL
);

INSERT INTO community_posts_new(id,user_id,title,body,kind,category,status,image,updated_at,deleted_at,deleted_by,created_at)
SELECT id,user_id,title,body,kind,category,status,image,updated_at,deleted_at,deleted_by,created_at FROM community_posts;

DROP TABLE community_posts;
ALTER TABLE community_posts_new RENAME TO community_posts;

CREATE INDEX IF NOT EXISTS idx_posts_created ON community_posts(created_at);
CREATE INDEX IF NOT EXISTS idx_posts_user ON community_posts(user_id,id);
CREATE INDEX IF NOT EXISTS idx_posts_feed ON community_posts(status,created_at,id);
CREATE INDEX IF NOT EXISTS idx_posts_kind ON community_posts(kind,status,created_at,id);
CREATE INDEX IF NOT EXISTS idx_posts_category ON community_posts(category,status,created_at,id);
CREATE INDEX IF NOT EXISTS idx_posts_author_visible ON community_posts(user_id,status,deleted_at,id);
CREATE INDEX IF NOT EXISTS idx_posts_admin_visible ON community_posts(admin_account_id,status,deleted_at,id);

DROP TABLE IF EXISTS community_replies_new;
CREATE TABLE community_replies_new (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    post_id INTEGER NOT NULL,
    user_id INTEGER,
    admin_account_id INTEGER,
    body TEXT NOT NULL,
    parent_id INTEGER,
    updated_at TEXT,
    deleted_at TEXT,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY(post_id) REFERENCES community_posts(id),
    FOREIGN KEY(user_id) REFERENCES users(id),
    FOREIGN KEY(parent_id) REFERENCES community_replies(id),
    FOREIGN KEY(admin_account_id) REFERENCES admin_accounts(id) ON DELETE SET NULL
);

INSERT INTO community_replies_new(id,post_id,user_id,body,parent_id,updated_at,deleted_at,created_at)
SELECT id,post_id,user_id,body,parent_id,updated_at,deleted_at,created_at FROM community_replies;

DROP TABLE community_replies;
ALTER TABLE community_replies_new RENAME TO community_replies;

CREATE INDEX IF NOT EXISTS idx_replies_user ON community_replies(user_id,id);
CREATE INDEX IF NOT EXISTS idx_community_replies_post ON community_replies(post_id,id);
CREATE INDEX IF NOT EXISTS idx_replies_thread ON community_replies(post_id,parent_id,id);
CREATE INDEX IF NOT EXISTS idx_replies_admin ON community_replies(admin_account_id,created_at);

COMMIT;
PRAGMA foreign_keys=ON;
