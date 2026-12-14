<?php
declare(strict_types=1);

/**
 * The post page's data layer: one post, its comment thread and every write
 * the thread accepts.
 *
 * Rules this file owns, and that no template repeats:
 *   - a comment belongs to exactly one post, and a reply's parent must be a
 *     top-level comment of that same post;
 *   - the thread is two levels deep at most: a reply to a reply is stored
 *     under the same root, so no branch can grow a third level;
 *   - a deleted comment keeps its row only while it still has replies, and a
 *     deleted row never contributes text, a counter or a notification;
 *   - every write is authorised here from the session's own user id, never
 *     from a value the form supplied.
 */

/** Top-level comments shown before "مشاهدهٔ بقیهٔ کامنت‌ها". */
const COMMUNITY_COMMENTS_INITIAL = 4;

/** Replies shown under one comment before "مشاهدهٔ پاسخ‌های بیشتر". */
const COMMUNITY_REPLIES_INITIAL = 3;

/** Hard ceiling for one page of comments or replies. */
const COMMUNITY_THREAD_PAGE_MAX = 30;

/** Body limits, mirrored by the textarea's maxlength. */
const COMMUNITY_COMMENT_MIN = 2;
const COMMUNITY_COMMENT_MAX = 2000;

/** A thread error carries the HTTP status the caller should answer with. */
final class CommunityThreadError extends RuntimeException {
    public function __construct(string $message, public readonly int $status=422) {
        parent::__construct($message);
    }
}

/** One published post with its author, counters and the viewer's own state. */
function community_post_detail(int $postId, ?array $viewer): ?array {
    if ($postId<=0) return null;
    $row=q("SELECT p.id,p.user_id,p.admin_account_id,p.title,p.body,p.created_at,p.updated_at,p.kind,p.category,p.image,u.name,u.profile_image FROM community_posts p LEFT JOIN users u ON u.id=p.user_id WHERE p.id=? AND p.status='published' AND p.deleted_at IS NULL",[$postId])->fetch();
    if (!$row) return null;
    $viewerId=$viewer ? (int)$viewer['id'] : 0;
    $posts=community_feed_hydrate([$row],$viewerId);
    $post=$posts[0];
    $post['author_level']=skill_level((int)$post['author_xp']);
    $post['comment_total']=community_thread_comment_count($postId);
    return $post;
}

/** Every visible comment and reply under one post, without their text limits. */
function community_thread_comment_count(int $postId): int {
    return (int)q('SELECT COUNT(*) FROM community_replies WHERE post_id=? AND deleted_at IS NULL',[$postId])->fetchColumn();
}

/**
 * One page of top-level comments, oldest first, with each comment's reply
 * count and first replies already attached.
 *
 * `$cursorId` is the last id of the previous page, so a page boundary is exact
 * even while new comments arrive below it.
 */
function community_thread_comments(int $postId, ?array $viewer, ?int $cursorId=null, int $limit=COMMUNITY_COMMENTS_INITIAL, bool $withReplies=true): array {
    $limit=max(1,min(COMMUNITY_THREAD_PAGE_MAX,$limit));
    $where=['r.post_id=?','r.parent_id IS NULL'];
    $params=[$postId];
    // A deleted top-level comment stays visible only while it still has
    // replies; one with none has nothing left to show and is skipped.
    $where[]="(r.deleted_at IS NULL OR EXISTS (SELECT 1 FROM community_replies c WHERE c.parent_id=r.id AND c.deleted_at IS NULL))";
    if ($cursorId!==null) { $where[]='r.id>?'; $params[]=$cursorId; }
    $rows=q('SELECT r.id,r.parent_id,r.user_id,r.admin_account_id,r.body,r.created_at,r.updated_at,r.deleted_at,u.name,u.profile_image FROM community_replies r LEFT JOIN users u ON u.id=r.user_id WHERE '.implode(' AND ',$where).' ORDER BY r.id ASC LIMIT '.($limit+1),$params)->fetchAll();
    $hasMore=count($rows)>$limit;
    if ($hasMore) array_pop($rows);
    $comments=community_thread_hydrate($rows,$viewer,$withReplies);
    return ['comments'=>$comments,'next'=>$hasMore && $comments ? (int)end($comments)['id'] : null];
}

/** The next page of replies under one comment, oldest first. */
function community_thread_replies(int $postId, int $parentId, ?array $viewer, ?int $afterId=null, int $limit=COMMUNITY_REPLIES_INITIAL): array {
    $limit=max(1,min(COMMUNITY_THREAD_PAGE_MAX,$limit));
    $where=['r.post_id=?','r.parent_id=?','r.deleted_at IS NULL'];
    $params=[$postId,$parentId];
    if ($afterId!==null) { $where[]='r.id>?'; $params[]=$afterId; }
    $rows=q('SELECT r.id,r.parent_id,r.user_id,r.admin_account_id,r.body,r.created_at,r.updated_at,r.deleted_at,u.name,u.profile_image FROM community_replies r LEFT JOIN users u ON u.id=r.user_id WHERE '.implode(' AND ',$where).' ORDER BY r.id ASC LIMIT '.($limit+1),$params)->fetchAll();
    $hasMore=count($rows)>$limit;
    if ($hasMore) array_pop($rows);
    $replies=community_thread_hydrate($rows,$viewer,false);
    return ['replies'=>$replies,'next'=>$hasMore && $replies ? (int)end($replies)['id'] : null];
}

/**
 * Turns reply rows into the shape the template renders: author identity, the
 * viewer's own permissions, the reply counters and (optionally) the first
 * replies of a top-level comment.
 *
 * Every lookup for a page is one grouped query, so a page of comments is a
 * fixed number of reads rather than one per card.
 */
function community_thread_hydrate(array $rows, ?array $viewer, bool $withReplies): array {
    if (!$rows) return [];
    $viewerId=$viewer ? (int)$viewer['id'] : 0;
    $isAdmin=$viewer!==null && ($viewer['role'] ?? '')==='admin';
    $ids=[];
    foreach ($rows as $row) $ids[]=(int)$row['id'];

    // Reply counts for the top-level comments on this page, in one read.
    $replyCounts=[];
    if ($withReplies) {
        foreach (community_feed_id_chunks($ids) as $chunk) {
            foreach (q('SELECT parent_id, COUNT(*) AS n FROM community_replies WHERE parent_id IN ('.community_feed_in_placeholders($chunk).') AND deleted_at IS NULL GROUP BY parent_id',$chunk)->fetchAll() as $count) {
                $replyCounts[(int)$count['parent_id']]=(int)$count['n'];
            }
        }
    }

    // The first replies of every comment on the page, still one query.
    $firstReplies=[];
    if ($withReplies) {
        foreach (community_feed_id_chunks($ids) as $chunk) {
            $marks=community_feed_in_placeholders($chunk);
            $rowsForPage=q("SELECT r.id,r.parent_id,r.user_id,r.admin_account_id,r.body,r.created_at,r.updated_at,r.deleted_at,u.name,u.profile_image FROM community_replies r LEFT JOIN users u ON u.id=r.user_id WHERE r.parent_id IN ($marks) AND r.deleted_at IS NULL ORDER BY r.id ASC",$chunk)->fetchAll();
            foreach ($rowsForPage as $reply) $firstReplies[(int)$reply['parent_id']][]=$reply;
        }
    }

    $comments=[];
    foreach ($rows as $row) {
        $id=(int)$row['id'];
        $authorFields=community_author_fields($row);
        $authorId=$authorFields['user_id'];
        $deleted=$row['deleted_at']!==null;
        $replies=[];
        if ($withReplies) {
            foreach (array_slice($firstReplies[$id] ?? [], 0, COMMUNITY_REPLIES_INITIAL) as $reply) {
                $replies[]=community_thread_reply_shape($reply,$viewerId,$isAdmin);
            }
        }
        $comments[]=[
            'id'=>$id,
            'parent_id'=>$row['parent_id']!==null ? (int)$row['parent_id'] : null,
            'user_id'=>$authorId,
            'author_is_admin'=>$authorFields['author_is_admin'],
            'author_name'=>$authorFields['author_name'],
            'author_image'=>$authorFields['author_image'],
            'body'=>(string)$row['body'],
            'created_at'=>(string)$row['created_at'],
            'updated_at'=>$row['updated_at']!==null ? (string)$row['updated_at'] : null,
            'deleted'=>$deleted,
            'is_own'=>!$deleted && $authorId!==null && $viewerId>0 && $viewerId===$authorId,
            'can_edit'=>!$deleted && $authorId!==null && $viewerId>0 && $viewerId===$authorId,
            'can_delete'=>!$deleted && $authorId!==null && $viewerId>0 && ($viewerId===$authorId || $isAdmin),
            'can_report'=>!$deleted && !$authorFields['author_is_admin'] && $authorId!==null && $viewerId>0 && $viewerId!==$authorId,
            'reply_count'=>$withReplies ? ($replyCounts[$id] ?? 0) : 0,
            'replies'=>$replies,
            'replies_next'=>($withReplies && ($replyCounts[$id] ?? 0)>count($replies)) ? (int)end($replies)['id'] : null,
        ];
    }
    return $comments;
}

/** One reply row in the template's shape. */
function community_thread_reply_shape(array $row, int $viewerId, bool $isAdmin): array {
    $authorFields=community_author_fields($row);
    $authorId=$authorFields['user_id'];
    return [
        'id'=>(int)$row['id'],
        'parent_id'=>$row['parent_id']!==null ? (int)$row['parent_id'] : null,
        'user_id'=>$authorId,
        'author_is_admin'=>$authorFields['author_is_admin'],
        'author_name'=>$authorFields['author_name'],
        'author_image'=>$authorFields['author_image'],
        'body'=>(string)$row['body'],
        'created_at'=>(string)$row['created_at'],
        'updated_at'=>$row['updated_at']!==null ? (string)$row['updated_at'] : null,
        'deleted'=>false,
        'is_own'=>$authorId!==null && $viewerId>0 && $viewerId===$authorId,
        'can_edit'=>$authorId!==null && $viewerId>0 && $viewerId===$authorId,
        'can_delete'=>$authorId!==null && $viewerId>0 && ($viewerId===$authorId || $isAdmin),
        'can_report'=>!$authorFields['author_is_admin'] && $authorId!==null && $viewerId>0 && $viewerId!==$authorId,
        'reply_count'=>0,
        'replies'=>[],
        'replies_next'=>null,
    ];
}

/** Validates a comment body once, for both a new comment and an edit. */
function community_comment_body(mixed $raw): string {
    $body=trim((string)$raw);
    $length=mb_strlen($body);
    if ($length<COMMUNITY_COMMENT_MIN) throw new CommunityThreadError('متن نظر را بنویسید.');
    if ($length>COMMUNITY_COMMENT_MAX) throw new CommunityThreadError('متن نظر حداکثر '.fa(COMMUNITY_COMMENT_MAX).' نویسه است.');
    return $body;
}

/** The post a write targets, or an error the caller can answer with. */
function community_post_published(int $postId): array {
    $post=q("SELECT id,user_id,title FROM community_posts WHERE id=? AND status='published' AND deleted_at IS NULL",[$postId])->fetch();
    if (!$post) throw new CommunityThreadError('این پست پیدا نشد یا دیگر در دسترس نیست.',404);
    return $post;
}

/**
 * The comment a reply attaches to.
 *
 * The parent must exist, belong to the same post and be visible. A reply to a
 * reply is folded into the same root, so the thread never grows a third level
 * — the person being answered still reads in the right place.
 */
function community_thread_parent(int $postId, int $parentId): array {
    $parent=q('SELECT id,parent_id,user_id FROM community_replies WHERE id=? AND post_id=?',[$parentId,$postId])->fetch();
    if (!$parent) throw new CommunityThreadError('نظری که می‌خواهید به آن پاسخ دهید پیدا نشد.',404);
    if ($parent['parent_id']!==null) {
        $root=q('SELECT id,parent_id,user_id FROM community_replies WHERE id=? AND post_id=?',[(int)$parent['parent_id'],$postId])->fetch();
        if (!$root) throw new CommunityThreadError('نظری که می‌خواهید به آن پاسخ دهید پیدا نشد.',404);
        return $root;
    }
    return $parent;
}

/**
 * Adds a comment or a reply and returns the row in the template's shape.
 *
 * A short per-session throttle keeps a script from filling a thread; the
 * unique write path is the same one the form posts to, so a hand-crafted
 * request is validated exactly like a browser's.
 */
function community_comment_add(int $userId, int $postId, ?int $parentId, string $body): array {
    try { community_user_require_active($userId,'ارسال نظر یا پاسخ جدید'); }
    catch (CommunityModerationError $e) { throw new CommunityThreadError($e->getMessage(),403); }
    $post=community_post_published($postId);
    $parent=$parentId!==null ? community_thread_parent($postId,$parentId) : null;
    $now=time();
    $recent=[];
    foreach ((array)($_SESSION['cf_comment_rate'] ?? []) as $stamp) if (is_int($stamp) && $stamp>$now-60) $recent[]=$stamp;
    if (count($recent)>=12) throw new CommunityThreadError('در یک دقیقه بیش از حد نظر فرستاده‌اید؛ کمی صبر کنید.',429);
    $recent[]=$now;
    $_SESSION['cf_comment_rate']=$recent;

    q('INSERT INTO community_replies(post_id,user_id,body,parent_id) VALUES (?,?,?,?)',[$postId,$userId,$body,$parent!==null ? (int)$parent['id'] : null]);
    $id=(int)db()->lastInsertId();
    community_moderation_flag_content('comment',$id);
    // A reply to another member's post is the fact the gamification layer may
    // later reward; a reply under one's own post is conversation, not
    // contribution, so it is not reported. The rule, not this line, decides
    // what the fact is worth.
    $postAuthorId=(int)($post['user_id'] ?? 0);
    if ($postAuthorId>0 && $postAuthorId!==$userId) {
        gamification_emit_safe(['event_type'=>'community.reply_published','user_id'=>$userId,'source_module'=>'community','source_entity_type'=>'reply','source_entity_id'=>$id,'source_event_id'=>'reply:'.$id,'payload'=>['reply_id'=>$id,'post_id'=>$postId]]);
    }
    $row=q('SELECT r.id,r.parent_id,r.user_id,r.admin_account_id,r.body,r.created_at,r.updated_at,r.deleted_at,u.name,u.profile_image FROM community_replies r LEFT JOIN users u ON u.id=r.user_id WHERE r.id=?',[$id])->fetch();
    $shaped=$parent!==null
        ? community_thread_reply_shape($row,$userId,false)
        : community_thread_hydrate([$row],['id'=>$userId,'role'=>'student'],false)[0];
    // The author is looking at their own fresh comment: it is theirs to edit
    // and delete from the moment it appears.
    $shaped['can_edit']=true;
    $shaped['can_delete']=true;
    $shaped['is_own']=true;
    return $shaped;
}

/**
 * Saves an edit. Only the author may edit, and only their own visible text.
 * The first edit records the time; later edits keep that first stamp, which is
 * what a reader needs to know — that the comment was changed at all.
 */
function community_comment_edit(int $userId, int $commentId, string $body): array {
    $row=q('SELECT id,user_id,post_id,parent_id,deleted_at FROM community_replies WHERE id=?',[$commentId])->fetch();
    if (!$row) throw new CommunityThreadError('این نظر پیدا نشد.',404);
    if ((int)$row['user_id']!==$userId) throw new CommunityThreadError('فقط نویسندهٔ همین نظر می‌تواند آن را ویرایش کند.',403);
    if ($row['deleted_at']!==null) throw new CommunityThreadError('این نظر حذف شده و ویرایش نمی‌شود.',410);
    try { community_user_require_active($userId,'ویرایش نظر'); }
    catch (CommunityModerationError $e) { throw new CommunityThreadError($e->getMessage(),403); }
    q("UPDATE community_replies SET body=?, updated_at=COALESCE(updated_at,?) WHERE id=?",[$body,gmdate('Y-m-d H:i:s'),$commentId]);
    return q('SELECT r.id,r.parent_id,r.user_id,r.body,r.created_at,r.updated_at,r.deleted_at,u.name,u.profile_image FROM community_replies r JOIN users u ON u.id=r.user_id WHERE r.id=?',[$commentId])->fetch();
}

/**
 * Deletes a comment or reply.
 *
 * A reply is removed outright: nothing hangs from it. A top-level comment that
 * still has visible replies is soft-deleted — its body is cleared and the page
 * shows a marker in its place — so the replies keep their parent and the
 * conversation keeps its shape. A top-level comment with no replies is removed
 * outright, because nothing would be left to show.
 *
 * The result says which of the two happened, so the caller can tell the author
 * the truth about what they will see.
 */
function community_comment_delete(int $userId, bool $isAdmin, int $commentId): array {
    $pdo=db();
    $pdo->beginTransaction();
    try {
        $row=q('SELECT id,user_id,post_id,parent_id FROM community_replies WHERE id=?'.($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':''),[$commentId])->fetch();
        if (!$row) { $pdo->rollBack(); throw new CommunityThreadError('این نظر پیدا نشد.',404); }
        if ((int)$row['user_id']!==$userId && !$isAdmin) { $pdo->rollBack(); throw new CommunityThreadError('فقط نویسندهٔ همین نظر می‌تواند آن را حذف کند.',403); }
        $isReply=$row['parent_id']!==null;
        $hasReplies=false;
        if (!$isReply) {
            $hasReplies=(bool)q('SELECT 1 FROM community_replies WHERE parent_id=? AND deleted_at IS NULL LIMIT 1',[$commentId])->fetchColumn();
        }
        if ($isReply || !$hasReplies) {
            q('DELETE FROM community_replies WHERE id=?',[$commentId]);
            $mode='removed';
        } else {
            // The text goes with the deletion; the row stays as the parent of
            // the replies that were written under it.
            q('UPDATE community_replies SET body=?, deleted_at=? WHERE id=?',['',gmdate('Y-m-d H:i:s'),$commentId]);
            $mode='placeholder';
        }
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
    return ['mode'=>$mode,'id'=>$commentId,'post_id'=>(int)$row['post_id'],'parent_id'=>$row['parent_id']!==null ? (int)$row['parent_id'] : null];
}
