<?php
declare(strict_types=1);

/**
 * The follow relationship: the only place a follow is created, removed or
 * counted.
 *
 * The table it reads is the one the product already had — user_follows with a
 * primary key on (follower, followed), a CHECK that refuses a self-follow and
 * an index on the followed column. Nothing here duplicates it, and no counter
 * is stored anywhere: a follower count is always a COUNT over the real rows,
 * so it can never drift from the relationship it describes.
 *
 * Separate from the profile service on purpose: a profile describes a member,
 * a follow describes the edge between two members, and the two change for
 * different reasons.
 */

/** How many follow actions one session may take in a minute. */
const FOLLOW_RATE_LIMIT = 30;

/** Members per page in the followers and following lists. */
const FOLLOW_LIST_PAGE_SIZE = 20;

/** A follow error carries the HTTP status the caller should answer with. */
final class FollowError extends RuntimeException {
    public function __construct(string $message, public readonly int $status=422) {
        parent::__construct($message);
    }
}

/**
 * The member a follow would point at, or an error.
 *
 * An indefinitely blocked account is not a valid target: its owner cannot sign
 * in, so a follow would describe a relationship nobody can take part in. A
 * member on a dated suspension stays a valid target — they can still sign in
 * and their profile is readable, so they must not vanish from the lists. An
 * owner account is not a member of the community, so it is not a target either.
 */
function follow_target(int $targetId): array {
    if ($targetId<=0) throw new FollowError('کاربر انتخاب‌شده معتبر نیست.',404);
    $user=q("SELECT id,name,status,suspended_until,role FROM users WHERE id=?",[$targetId])->fetch();
    if (!$user) throw new FollowError('این کاربر پیدا نشد.',404);
    if (user_blocked_by_suspension($user)) throw new FollowError('این حساب در دسترس نیست.',404);
    if (($user['role'] ?? 'student')==='admin') throw new FollowError('این حساب عضو جامعه نیست.',404);
    return $user;
}

/** Whether $followerId already follows $targetId. */
function follow_is(int $followerId, int $targetId): bool {
    if ($followerId<=0 || $targetId<=0) return false;
    return (bool)q('SELECT 1 FROM user_follows WHERE follower_id=? AND followed_id=?',[$followerId,$targetId])->fetchColumn();
}

/**
 * The two counts for one member, in one round trip.
 *
 * Both are COUNTs over user_follows, so a number on the page is the number of
 * rows that actually exist at that moment.
 */
function follow_counts(int $userId): array {
    if ($userId<=0) return ['followers'=>0,'following'=>0];
    $row=q('SELECT
        (SELECT COUNT(*) FROM user_follows f INNER JOIN users u ON u.id=f.follower_id WHERE f.followed_id=? AND '.user_not_blocked_sql('u').') AS followers,
        (SELECT COUNT(*) FROM user_follows f INNER JOIN users u ON u.id=f.followed_id WHERE f.follower_id=? AND '.user_not_blocked_sql('u').') AS following',[$userId,$userId])->fetch();
    return ['followers'=>(int)($row['followers'] ?? 0),'following'=>(int)($row['following'] ?? 0)];
}

/** A short per-session throttle so a script cannot follow the whole directory. */
function follow_rate_check(): void {
    $now=time();
    $recent=[];
    foreach ((array)($_SESSION['follow_rate'] ?? []) as $stamp) if (is_int($stamp) && $stamp>$now-60) $recent[]=$stamp;
    if (count($recent)>=FOLLOW_RATE_LIMIT) throw new FollowError('در یک دقیقه بیش از حد دنبال کردن ثبت شده است؛ کمی صبر کنید.',429);
    $recent[]=$now;
    $_SESSION['follow_rate']=$recent;
}

/**
 * Follows a member and answers with the relationship as it now stands.
 *
 * The insert is a no-op when the row already exists — the primary key refuses
 * the duplicate — so pressing the button twice changes nothing and reports
 * the same state, which is what the caller needs to render.
 */
function follow_add(int $followerId, int $targetId): array {
    if ($followerId<=0) throw new FollowError('برای دنبال کردن ابتدا وارد حساب خود شوید.',401);
    try { community_user_require_active($followerId,'دنبال کردن اعضای جدید'); }
    catch (CommunityModerationError $e) { throw new FollowError($e->getMessage(),403); }
    if ($followerId===$targetId) throw new FollowError('دنبال کردن حساب خودتان ممکن نیست.',422);
    follow_target($targetId);
    follow_rate_check();
    if (db()->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql') q('INSERT IGNORE INTO user_follows(follower_id,followed_id) VALUES (?,?)',[$followerId,$targetId]);
    else q('INSERT OR IGNORE INTO user_follows(follower_id,followed_id) VALUES (?,?)',[$followerId,$targetId]);
    return ['following'=>true,'followers'=>follow_counts($targetId)['followers']];
}

/**
 * Removes a follow. Only the follower's own row can be removed: the WHERE
 * clause names both ids, so a crafted request cannot delete someone else's
 * relationship.
 */
function follow_remove(int $followerId, int $targetId): array {
    if ($followerId<=0) throw new FollowError('برای لغو دنبال کردن ابتدا وارد حساب خود شوید.',401);
    if ($followerId===$targetId) throw new FollowError('این رابطه معتبر نیست.',422);
    follow_target($targetId);
    follow_rate_check();
    q('DELETE FROM user_follows WHERE follower_id=? AND followed_id=?',[$followerId,$targetId]);
    return ['following'=>false,'followers'=>follow_counts($targetId)['followers']];
}

/** Follow or unfollow from one control; `$follow` is the desired state. */
function follow_set(int $followerId, int $targetId, bool $follow): array {
    return $follow ? follow_add($followerId,$targetId) : follow_remove($followerId,$targetId);
}

/**
 * One page of a member's followers or following list.
 *
 * `$direction` is 'followers' (who follows this member) or 'following' (who
 * this member follows). Suspended accounts and the owner account are left out
 * of both lists: they are not part of the community a reader is browsing.
 *
 * The viewer's own relationship to every row on the page is read in one query,
 * so a page of twenty members is a fixed number of reads rather than twenty.
 */
function follow_members(int $userId, string $direction, ?array $viewer, int $page=1, string $query=''): array {
    $direction=$direction==='following' ? 'following' : 'followers';
    $page=max(1,$page);
    $perPage=FOLLOW_LIST_PAGE_SIZE;
    $self=(int)($viewer['id'] ?? 0);

    // The edge column and the member column swap with the direction.
    [$edgeUser,$edgeOther]=$direction==='followers' ? ['f.follower_id','f.followed_id'] : ['f.followed_id','f.follower_id'];
    $where=[$edgeOther.'=?',user_not_blocked_sql('u'),"u.role<>'admin'","trim(u.name)<>''"];
    $params=[$userId];
    if ($query!=='') {
        $where[]='u.name LIKE ?';
        $params[]='%'.$query.'%';
    }
    $condition=implode(' AND ',$where);
    $total=(int)q('SELECT COUNT(*) FROM user_follows f INNER JOIN users u ON u.id='.$edgeUser.' WHERE '.$condition,$params)->fetchColumn();
    $offset=min($page-1,10000)*$perPage;
    $rows=q('SELECT u.id,u.name,u.bio,u.profile_image,u.created_at,f.created_at AS followed_at,
        (SELECT COALESCE(SUM(x.amount),0) FROM xp_transactions x WHERE x.user_id=u.id) AS xp,
        (SELECT COUNT(*) FROM project_completions c WHERE c.user_id=u.id) AS completed
        FROM user_follows f INNER JOIN users u ON u.id='.$edgeUser.'
        WHERE '.$condition.'
        ORDER BY f.created_at DESC, u.id DESC LIMIT '.$perPage.' OFFSET '.$offset,$params)->fetchAll();

    $ids=array_map(static fn(array $row): int => (int)$row['id'],$rows);
    $viewerFollows=[];
    if ($self>0 && $ids) {
        foreach (community_feed_id_chunks($ids) as $chunk) {
            foreach (q('SELECT followed_id FROM user_follows WHERE follower_id=? AND followed_id IN ('.community_feed_in_placeholders($chunk).')',array_merge([$self],$chunk))->fetchAll() as $followed) {
                $viewerFollows[(int)$followed['followed_id']]=true;
            }
        }
    }

    $medalMap=function_exists('medal_map_for_users') ? medal_map_for_users($ids) : [];
    $members=[];
    foreach ($rows as $row) {
        $xp=(int)$row['xp'];
        $id=(int)$row['id'];
        $members[]=[
            'id'=>$id,
            'name'=>trim((string)$row['name'])!=='' ? (string)$row['name'] : 'عضو Noventix',
            'bio'=>trim((string)($row['bio'] ?? '')),
            'profile_image'=>(string)($row['profile_image'] ?? ''),
            'joined'=>(string)$row['created_at'],
            'followed_at'=>(string)$row['followed_at'],
            'xp'=>$xp,
            'completed'=>(int)$row['completed'],
            'level'=>skill_level($xp),
            'medal'=>$medalMap[$id] ?? null,
            'following'=>isset($viewerFollows[$id]),
            'is_self'=>$self>0 && $self===$id,
        ];
    }
    return ['members'=>$members,'total'=>$total,'page'=>$page,'pages'=>max(1,(int)ceil($total/$perPage)),'direction'=>$direction];
}

/**
 * Members worth following, from real activity only.
 *
 * A suggestion is a real account that has a name, is not blocked, is not the
 * owner, is not the viewer and is not already followed. The order is the
 * activity the platform already records — XP from approved projects, then
 * published posts, then how recently the account joined — so the list never
 * claims a ranking the data cannot support.
 */
function follow_suggestions(?array $viewer, int $limit=6): array {
    $self=(int)($viewer['id'] ?? 0);
    $where=[user_not_blocked_sql('u'),"u.role<>'admin'","trim(u.name)<>''"];
    $params=[];
    if ($self>0) {
        $where[]='u.id<>?';
        $params[]=$self;
        $where[]='NOT EXISTS (SELECT 1 FROM user_follows f WHERE f.follower_id=? AND f.followed_id=u.id)';
        $params[]=$self;
    }
    $rows=q('SELECT u.id,u.name,u.bio,u.profile_image,u.created_at,
        (SELECT COALESCE(SUM(x.amount),0) FROM xp_transactions x WHERE x.user_id=u.id) AS xp,
        (SELECT COUNT(*) FROM project_completions c WHERE c.user_id=u.id) AS completed,
        (SELECT COUNT(*) FROM community_posts p WHERE p.user_id=u.id AND p.status=\'published\' AND p.deleted_at IS NULL) AS posts
        FROM users u WHERE '.implode(' AND ',$where).'
        ORDER BY xp DESC, posts DESC, u.created_at DESC, u.id DESC LIMIT '.max(1,min(12,$limit)),$params)->fetchAll();
    $suggestionMedals=function_exists('medal_map_for_users') ? medal_map_for_users(array_map(static fn(array $row): int => (int)$row['id'],$rows)) : [];
    $suggestions=[];
    foreach ($rows as $row) {
        $xp=(int)$row['xp'];
        $suggestions[]=[
            'id'=>(int)$row['id'],
            'name'=>(string)$row['name'],
            'bio'=>trim((string)($row['bio'] ?? '')),
            'profile_image'=>(string)($row['profile_image'] ?? ''),
            'xp'=>$xp,
            'completed'=>(int)$row['completed'],
            'posts'=>(int)$row['posts'],
            'level'=>skill_level($xp),
            'medal'=>$suggestionMedals[(int)$row['id']] ?? null,
            'following'=>false,
            'is_self'=>false,
        ];
    }
    return $suggestions;
}
