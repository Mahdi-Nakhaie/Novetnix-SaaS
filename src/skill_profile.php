<?php
declare(strict_types=1);

// Skill profile: progress is derived from stored completions only, so a viewer
// never sees a number the learner has not actually earned.
//
// The thresholds moved to src/levels.php in task 03, where the curve is
// versioned and continues past level 10 instead of stopping there. The
// constants below are kept as the shipped table's name so nothing that reads
// them breaks; the curve itself is xp_level_for().
const SKILL_LEVELS = XP_LEGACY_THRESHOLDS;

/* The level of a total. It keeps the shape every caller already reads —
   level, xp, floor, next, progress — and adds the formula version and the XP
   remaining, so a page can show the distance to the next level without a
   second query. */
function skill_level(int $xp): array {
    $level=xp_level_for($xp);
    return [
        'level'=>$level['level'],
        'xp'=>$level['xp'],
        'floor'=>$level['floor'],
        'next'=>$level['next'],
        'remaining'=>$level['remaining'],
        'progress'=>$level['progress'],
        'formula_version'=>$level['formula_version'],
    ];
}

function skill_topic_stats(int $userId): array {
    $topics=[];
    foreach (PROJECTS as $project) {
        $topic=$project['topic'];
        $topics[$topic]??=['topic'=>$topic,'max'=>0,'earned'=>0,'completed'=>0,'total'=>0];
        $topics[$topic]['max']+=(int)$project['xp'];
        $topics[$topic]['total']++;
    }
    foreach (q('SELECT learning_key,xp FROM project_completions WHERE user_id=?',[$userId])->fetchAll() as $row) {
        foreach (PROJECTS as $project) {
            if ($project['key']!==$row['learning_key']) continue;
            $topic=$project['topic'];
            if (!isset($topics[$topic])) $topics[$topic]=['topic'=>$topic,'max'=>(int)$project['xp'],'earned'=>0,'completed'=>0,'total'=>1];
            $topics[$topic]['earned']+=(int)$row['xp'];
            $topics[$topic]['completed']++;
        }
    }
    foreach ($topics as &$topic) $topic['percent']=$topic['max']>0 ? (int)round($topic['earned']/$topic['max']*100) : 0;
    unset($topic);
    // A skill carries its own level on the same scale as the overall profile,
    // so "level" and "XP to the next level" are read from the ledger, not typed
    // into the page.
    foreach ($topics as &$topic) $topic['level']=skill_level((int)$topic['earned']);
    unset($topic);
    usort($topics,fn(array $a,array $b): int=>$b['earned']<=>$a['earned'] ?: strcmp($a['topic'],$b['topic']));
    return $topics;
}

// The one skill whose catalogue topic is an English phrase rather than a
// product name; the card shows it in Persian like the rest of the panel.
function skill_topic_label(string $topic): string {
    return $topic === 'Data Analysis' ? 'تحلیل داده' : $topic;
}

function profile_image_url(?string $image): string {
    return $image && preg_match('/^[a-f0-9]{32}\.(?:jpg|jpeg|png|webp)$/', $image) ? '/uploads/profiles/'.$image : '';
}

function skill_profile_for(int $userId): ?array {
    $user=q('SELECT id,name,role,created_at,profile_image,bio FROM users WHERE id=?',[$userId])->fetch();
    if (!$user) return null;
    $completions=q('SELECT learning_key,xp,completed_at FROM project_completions WHERE user_id=? ORDER BY completed_at DESC,learning_key',[$userId])->fetchAll();
    $lessons=(int)q('SELECT COUNT(*) FROM lesson_progress WHERE user_id=? AND status=?',[$userId,'completed'])->fetchColumn();
    // Only what a visitor can actually open is counted: a hidden post and a
    // deleted reply are not part of the member's public activity.
    $posts=(int)q("SELECT COUNT(*) FROM community_posts WHERE user_id=? AND status='published' AND deleted_at IS NULL",[$userId])->fetchColumn();
    $replies=(int)q('SELECT COUNT(*) FROM community_replies r INNER JOIN community_posts p ON p.id=r.post_id WHERE r.user_id=? AND r.deleted_at IS NULL AND p.status=? AND p.deleted_at IS NULL',[$userId,'published'])->fetchColumn();
    $followers=follow_counts($userId)['followers'];
    $following=follow_counts($userId)['following'];
    $xp=learner_xp($userId);
    // The global medal and the featured specialist badges are read from their
    // own modules; the profile only carries the result, never a copy.
    $medal=function_exists('medal_current') ? medal_current($userId) : null;
    $medalView=$medal!==null ? [
        'key'=>(string)$medal['key'],
        'order'=>(int)$medal['order'],
        'title'=>(string)$medal['title'],
        'title_en'=>(string)($medal['title_en'] ?? ''),
    ] : null;
    return [
        'id'=>(int)$user['id'],
        'profile_image'=>(string)($user['profile_image'] ?? ''),
        'bio'=>(string)($user['bio'] ?? ''),
        'name'=>trim((string)$user['name'])!=='' ? (string)$user['name'] : 'عضو Noventix',
        'role'=>(string)$user['role'],
        'joined'=>(string)$user['created_at'],
        'xp'=>$xp,
        'level'=>skill_level($xp),
        'completions'=>$completions,
        'lessons'=>$lessons,
        'posts'=>$posts,
        'replies'=>$replies,
        'followers'=>$followers,
        'following'=>$following,
        'topics'=>skill_topic_stats((int)$user['id']),
        'medal'=>$medalView,
        'selected_badges'=>function_exists('badge_featured_list') ? badge_featured_list((int)$user['id']) : [],
    ];
}

function learner_directory(string $query,int $page): array {
    // An indefinitely blocked account cannot sign in, so it is not part of the
    // public directory a visitor is browsing. A member on a dated suspension
    // keeps their profile readable, so they stay listed.
    $where=[member_phone_condition('u.phone_verified_at'),"trim(u.name)<>''","u.role<>'admin'",user_not_blocked_sql('u')];
    $params=[];
    if ($query!=='') {
        $where[]='(u.name LIKE ? OR EXISTS (SELECT 1 FROM projects p INNER JOIN project_completions c ON c.project_id=p.id WHERE p.user_id=u.id AND c.learning_key LIKE ?))';
        $params[]='%'.$query.'%'; $params[]='%'.$query.'%';
    }
    $perPage=24; $page=max(1,$page);
    $condition=implode(' AND ',$where);
    $total=(int)q('SELECT COUNT(*) FROM users u WHERE '.$condition,$params)->fetchColumn();
    // No LIMIT/OFFSET placeholders: neither driver accepts them as bound params in this shape.
    $rows=q('SELECT u.id,u.name,u.created_at,u.profile_image,(SELECT COALESCE(SUM(x.amount),0) FROM xp_transactions x WHERE x.user_id=u.id) AS xp,(SELECT COUNT(*) FROM project_completions c WHERE c.user_id=u.id) AS completed FROM users u WHERE '.$condition.' ORDER BY xp DESC,u.id ASC LIMIT '.$perPage.' OFFSET '.min($page-1,10000)*$perPage,$params)->fetchAll();
    // One grouped read carries the global medal of every card on the page.
    $ids=array_map(static fn(array $row): int => (int)$row['id'],$rows);
    $medals=function_exists('medal_map_for_users') ? medal_map_for_users($ids) : [];
    $learners=[];
    foreach ($rows as $row) {
        $xp=(int)$row['xp'];
        $learners[]=['id'=>(int)$row['id'],'name'=>(string)$row['name'],'profile_image'=>(string)($row['profile_image'] ?? ''),'joined'=>(string)$row['created_at'],'xp'=>$xp,'completed'=>(int)$row['completed'],'level'=>skill_level($xp),'medal'=>$medals[(int)$row['id']] ?? null];
    }
    return ['learners'=>$learners,'total'=>$total,'page'=>$page,'pages'=>max(1,(int)ceil($total/$perPage))];
}
