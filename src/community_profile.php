<?php
declare(strict_types=1);

/**
 * What a member's public profile shows of their community activity: their
 * published posts, the replies they wrote (always with the conversation they
 * belong to), and the counters the header states.
 *
 * Only rows a visitor is allowed to see leave this file: a hidden or deleted
 * post is not listed, a deleted reply is not listed, and a reply is never
 * shown without the post it answers. The skill profile itself stays in
 * skill_profile.php; this file only adds the community side.
 */

/** Posts and replies per page on a profile. */
const PROFILE_ACTIVITY_PAGE_SIZE = 6;

/** How many completed projects the profile highlights, and how many its tab lists. */
const PROFILE_PROJECTS_CARD = 4;
const PROFILE_PROJECTS_TAB = 6;

/**
 * The strongest completed projects of a member, best first.
 *
 * The rows are the same stored completions the skill section reads; nothing is
 * invented and no project is listed twice. A completed project carries the XP
 * the assessment awarded, so "top" is the awarded XP and, for equal values,
 * the newer completion.
 */
function profile_top_projects(array $completions, int $limit): array {
    usort($completions, static function (array $a, array $b): int {
        $xp=(int)($b['xp'] ?? 0) <=> (int)($a['xp'] ?? 0);
        if ($xp!==0) return $xp;
        return strcmp((string)($b['completed_at'] ?? ''), (string)($a['completed_at'] ?? ''));
    });
    return $limit>0 ? array_slice($completions,0,$limit) : $completions;
}

/**
 * One page of a member's published posts, newest first.
 *
 * The rows carry their real counters, read in grouped queries rather than one
 * per card, so a page of six posts is a fixed number of reads.
 */
function profile_posts(int $userId, int $page=1): array {
    $page=max(1,$page);
    $perPage=PROFILE_ACTIVITY_PAGE_SIZE;
    $total=(int)q("SELECT COUNT(*) FROM community_posts WHERE user_id=? AND status='published' AND deleted_at IS NULL",[$userId])->fetchColumn();
    $rows=q("SELECT p.id,p.user_id,p.title,p.body,p.created_at,p.updated_at,p.kind,p.category,p.image,u.name,u.profile_image
        FROM community_posts p INNER JOIN users u ON u.id=p.user_id
        WHERE p.user_id=? AND p.status='published' AND p.deleted_at IS NULL
        ORDER BY p.created_at DESC, p.id DESC LIMIT ".$perPage.' OFFSET '.min($page-1,10000)*$perPage,[$userId])->fetchAll();
    $posts=community_feed_hydrate($rows,0);
    return ['posts'=>$posts,'total'=>$total,'page'=>$page,'pages'=>max(1,(int)ceil($total/$perPage))];
}

/**
 * One page of a member's visible replies, newest first.
 *
 * Each row names the post it belongs to and, for a reply to a comment, the
 * comment it answers — a reply is never presented as a standalone remark.
 * A reply under a hidden post is left out: its conversation is not public.
 */
function profile_replies(int $userId, int $page=1): array {
    $page=max(1,$page);
    $perPage=PROFILE_ACTIVITY_PAGE_SIZE;
    $where="r.user_id=? AND r.deleted_at IS NULL AND p.status='published' AND p.deleted_at IS NULL";
    $total=(int)q('SELECT COUNT(*) FROM community_replies r INNER JOIN community_posts p ON p.id=r.post_id WHERE '.$where,[$userId])->fetchColumn();
    $rows=q('SELECT r.id,r.post_id,r.parent_id,r.body,r.created_at,r.updated_at,p.title AS post_title,p.kind AS post_kind,
        (SELECT substr(pr.body,1,160) FROM community_replies pr WHERE pr.id=r.parent_id) AS parent_body,
        (SELECT pr.user_id FROM community_replies pr WHERE pr.id=r.parent_id) AS parent_user,
        (SELECT NULLIF(trim(pu.name),\'\') FROM community_replies pr INNER JOIN users pu ON pu.id=pr.user_id WHERE pr.id=r.parent_id) AS parent_name
        FROM community_replies r INNER JOIN community_posts p ON p.id=r.post_id
        WHERE '.$where.'
        ORDER BY r.created_at DESC, r.id DESC LIMIT '.$perPage.' OFFSET '.min($page-1,10000)*$perPage,[$userId])->fetchAll();
    $replies=[];
    foreach ($rows as $row) {
        $replies[]=[
            'id'=>(int)$row['id'],
            'post_id'=>(int)$row['post_id'],
            'post_title'=>(string)$row['post_title'],
            'post_kind'=>(string)$row['post_kind'],
            'parent_id'=>$row['parent_id']!==null ? (int)$row['parent_id'] : null,
            'parent_body'=>$row['parent_body']!==null ? trim((string)$row['parent_body']) : null,
            'parent_name'=>$row['parent_name']!==null ? (string)$row['parent_name'] : null,
            'body'=>(string)$row['body'],
            'created_at'=>(string)$row['created_at'],
            'updated_at'=>$row['updated_at']!==null ? (string)$row['updated_at'] : null,
        ];
    }
    return ['replies'=>$replies,'total'=>$total,'page'=>$page,'pages'=>max(1,(int)ceil($total/$perPage))];
}

/** The three counters a profile header states, from stored rows only. */
function profile_community_counts(int $userId): array {
    return [
        'posts'=>(int)q("SELECT COUNT(*) FROM community_posts WHERE user_id=? AND status='published' AND deleted_at IS NULL",[$userId])->fetchColumn(),
        'replies'=>(int)q('SELECT COUNT(*) FROM community_replies r INNER JOIN community_posts p ON p.id=r.post_id WHERE r.user_id=? AND r.deleted_at IS NULL AND p.status=? AND p.deleted_at IS NULL',[$userId,'published'])->fetchColumn(),
    ];
}

/** A profile URL that keeps the open tab and the page number. */
function profile_activity_url(int $userId, string $tab, int $page=1): string {
    $params=[];
    if ($tab!=='posts') $params['tab']=$tab;
    if ($page>1) $params['page']=$page;
    return url('member/'.$userId.($params?'?'.http_build_query($params):''));
}

/** A followers or following URL that keeps its search term while paging. */
function follow_list_url(int $userId, string $direction, int $page=1, string $query=''): string {
    $params=[];
    if ($query!=='') $params['q']=$query;
    if ($page>1) $params['page']=$page;
    return url('member/'.$userId.'/'.$direction.($params?'?'.http_build_query($params):''));
}

/**
 * The public profile of a member, or null when there is nothing to show.
 *
 * A missing account, a suspended one and the owner account all resolve to
 * null: a suspended member cannot sign in, so their profile is not a public
 * page, and the owner is not a member of the community.
 */
function member_public_profile(int $userId): ?array {
    if ($userId<=0) return null;
    $row=q('SELECT id,status,suspended_until,role FROM users WHERE id=?',[$userId])->fetch();
    if (!$row) return null;
    // Only an indefinite block hides the profile. A dated moderation
    // suspension keeps the member readable: their posts stay in the feed, so
    // their name must not lead to a 404.
    if (user_blocked_by_suspension($row)) return null;
    if (($row['role'] ?? 'student')==='admin') return null;
    return skill_profile_for($userId);
}
