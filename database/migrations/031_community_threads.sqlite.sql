-- Community post page (task 03): replies become a real two-level thread.
--
-- parent_id  — a reply points at its top-level comment. A reply to a reply is
--              stored under the same root, so the thread never grows deeper
--              than two levels and the UI stays readable.
-- updated_at — set the first time an author saves an edit; NULL means the
--              comment has never been edited.
-- deleted_at — soft delete. A top-level comment that still has replies keeps
--              its row so the replies do not lose their parent; its body is
--              cleared and the page shows a "deleted" marker instead.
--
-- Additive only: existing replies keep their text and become top-level
-- comments (parent_id NULL), which is exactly what they were before.
ALTER TABLE community_replies ADD COLUMN parent_id INTEGER;
ALTER TABLE community_replies ADD COLUMN updated_at TEXT;
ALTER TABLE community_replies ADD COLUMN deleted_at TEXT;

-- The thread page reads one post's top-level comments in id order, then the
-- replies of one comment. Both walks are covered by the first index; the
-- second serves the reply count per comment.
CREATE INDEX IF NOT EXISTS idx_replies_thread ON community_replies(post_id,parent_id,id);
