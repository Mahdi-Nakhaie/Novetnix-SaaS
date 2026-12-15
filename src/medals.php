<?php
declare(strict_types=1);

/* The global Skill Medal: the seven approved ranks, the learner's current rank
   and its permanent history.

   Boundaries that keep this module independent from the other three:

   * It imports nothing from src/badges.php. A medal is about verified skill,
     not about how many badges a learner holds.
   * It reads no XP. `medal_auto_enabled` ships at 0 and there is no scoring
     function, because no formula, threshold or evaluation rule is approved.
   * Only one row can exist per learner: `user_medals.user_id` is the primary
     key, so "one overall medal" is a database rule, not a convention.
   * No row means "no earned rank". Nothing writes a default Copper row.

   The only writer is medal_assign(), reachable from trusted backend code and
   from the operator CLI (which requires an active administrator). There is no
   HTTP route that can change a rank. */

/* The version of the (as-yet undefined) scoring rule an assignment was made
   under. It is stored with every assignment so a future formula can say which
   rule set an old rank came from. */
const MEDAL_RULES_VERSION = 1;
const MEDAL_REASON_MIN = 8;
const MEDAL_REASON_MAX = 500;
/* One slug shape for a rank key and for an assignment source: both are
   stable machine identifiers, never display text. */
const MEDAL_SLUG_PATTERN = '/^[a-z0-9]+(-[a-z0-9]+)*$/D';

// ------------------------------------------------------------------ reading

function medal_ranks_all(): array {
    return array_map('medal_rank_decode',q('SELECT * FROM medal_ranks ORDER BY rank_order ASC')->fetchAll());
}

function medal_ranks_active(): array {
    return array_map('medal_rank_decode',q('SELECT * FROM medal_ranks WHERE active=1 ORDER BY rank_order ASC')->fetchAll());
}

function medal_rank_by_key(string $key): ?array {
    if (!preg_match(MEDAL_SLUG_PATTERN,$key)) return null;
    $row=q('SELECT * FROM medal_ranks WHERE rank_key=?',[$key])->fetch();
    return $row ? medal_rank_decode($row) : null;
}

function medal_rank_decode(array $row): array {
    return [
        'key'=>(string)$row['rank_key'],
        'order'=>(int)$row['rank_order'],
        'title'=>(string)$row['title'],
        'title_en'=>(string)($row['title_en'] ?? ''),
        'description'=>(string)($row['description'] ?? ''),
        'description_en'=>(string)($row['description_en'] ?? ''),
        'active'=>(int)$row['active']===1,
        // Optional metadata for artwork the product owner supplies. It is
        // returned as stored and is null until the owner provides one; no path
        // is ever invented here.
        'artwork_ref'=>isset($row['artwork_ref']) && $row['artwork_ref']!==null ? (string)$row['artwork_ref'] : null,
    ];
}

/* The learner's current rank, or null when they have none. */
function medal_current(int $userId): ?array {
    if ($userId<=0) return null;
    $row=q('SELECT m.rank_key,m.assigned_at,m.reason,m.source,m.rule_version,m.assigned_by,r.rank_order,r.title,r.title_en,r.description,r.description_en,r.artwork_ref'
        .' FROM user_medals m JOIN medal_ranks r ON r.rank_key=m.rank_key WHERE m.user_id=?',[$userId])->fetch();
    if (!$row) return null;
    return [
        'key'=>(string)$row['rank_key'],
        'order'=>(int)$row['rank_order'],
        'title'=>(string)$row['title'],
        'title_en'=>(string)($row['title_en'] ?? ''),
        'description'=>(string)($row['description'] ?? ''),
        'description_en'=>(string)($row['description_en'] ?? ''),
        'artwork_ref'=>isset($row['artwork_ref']) && $row['artwork_ref']!==null ? (string)$row['artwork_ref'] : null,
        'assigned_at'=>(string)$row['assigned_at'],
        'reason'=>(string)$row['reason'],
        'source'=>(string)$row['source'],
        'rule_version'=>(int)$row['rule_version'],
        'assigned_by'=>(string)$row['assigned_by'],
    ];
}

/* The permanent record of every rank change, oldest first. */
function medal_history(int $userId,int $limit=50): array {
    if ($userId<=0) return [];
    $limit=max(1,min(200,$limit));
    $rows=q('SELECT h.previous_rank,h.new_rank,h.reason,h.source,h.rule_version,h.assigned_by,h.created_at,p.title AS previous_title,p.title_en AS previous_title_en,n.title AS new_title,n.title_en AS new_title_en'
        .' FROM user_medal_history h'
        .' LEFT JOIN medal_ranks p ON p.rank_key=h.previous_rank'
        .' LEFT JOIN medal_ranks n ON n.rank_key=h.new_rank'
        .' WHERE h.user_id=? ORDER BY h.id ASC LIMIT '.$limit,[$userId])->fetchAll();
    $history=[];
    foreach ($rows as $row) {
        $history[]=[
            'previous_rank'=>$row['previous_rank']===null ? null : (string)$row['previous_rank'],
            'previous_title'=>$row['previous_title']===null ? null : (string)$row['previous_title'],
            'new_rank'=>(string)$row['new_rank'],
            'new_title'=>(string)($row['new_title'] ?? ''),
            'new_title_en'=>(string)($row['new_title_en'] ?? ''),
            'reason'=>(string)$row['reason'],
            'source'=>(string)$row['source'],
            'rule_version'=>(int)$row['rule_version'],
            'assigned_by'=>(string)$row['assigned_by'],
            'created_at'=>(string)$row['created_at'],
        ];
    }
    return $history;
}

/* Automatic calculation stays off until the scoring rules are approved. The
   switch is read from configuration so it can be turned on without a deploy —
   but no code path in this task would act on it, which is documented. */
function medal_auto_enabled(): bool {
    return trim((string)q("SELECT svalue FROM gamification_config WHERE skey='medal_auto_enabled'")->fetchColumn())==='1';
}

// ---------------------------------------------------------- assignment service

/* Assigns a rank to a learner. Everything happens in one transaction: the
   current row and the history row commit together or not at all.

   `already` is returned when the learner already holds the requested rank:
   a repeated call is not an error and writes no second history row. */
function medal_assign(int $userId,string $rankKey,string $reason,string $source,string $assignedBy='system',?int $actorId=null): array {
    if ($userId<=0) return medal_result(false,'user_not_found','کاربر مشخص نیست.');
    $user=q('SELECT id FROM users WHERE id=?',[$userId])->fetch();
    if (!$user) return medal_result(false,'user_not_found','کاربر موردنظر وجود ندارد.');
    $rank=medal_rank_by_key($rankKey);
    if ($rank===null) return medal_result(false,'invalid_rank','این رتبه در کاتالوگ مدال‌ها نیست.');
    if (!$rank['active']) return medal_result(false,'rank_inactive','این رتبه فعال نیست.');
    $reason=trim($reason);
    if (mb_strlen($reason)<MEDAL_REASON_MIN || mb_strlen($reason)>MEDAL_REASON_MAX) {
        return medal_result(false,'invalid_reason','دلیل تغییر رتبه باید بین ۸ تا ۵۰۰ نویسه باشد.');
    }
    $source=trim($source);
    if ($source==='' || strlen($source)>64 || !preg_match(MEDAL_SLUG_PATTERN,$source)) {
        return medal_result(false,'invalid_source','منبع تخصیص رتبه معتبر نیست.');
    }
    if (!in_array($assignedBy,['system','admin'],true)) {
        return medal_result(false,'invalid_actor','عامل تخصیص رتبه معتبر نیست.');
    }

    $existing=q('SELECT rank_key FROM user_medals WHERE user_id=?',[$userId])->fetch();
    $previousKey=$existing ? (string)$existing['rank_key'] : null;
    if ($previousKey===$rankKey) {
        return medal_result(true,'already','همین رتبه از قبل ثبت شده است.',['previous'=>$previousKey,'rank'=>$rankKey,'changed'=>false]);
    }

    $pdo=db();
    $ownTransaction=!$pdo->inTransaction();
    if ($ownTransaction) $pdo->beginTransaction();
    try {
        $now=gmdate('Y-m-d H:i:s');
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql') {
            q('INSERT INTO user_medals(user_id,rank_key,assigned_at,reason,source,rule_version,assigned_by,actor_id) VALUES (?,?,?,?,?,?,?,?)'
                .' ON DUPLICATE KEY UPDATE rank_key=VALUES(rank_key),assigned_at=VALUES(assigned_at),reason=VALUES(reason),source=VALUES(source),rule_version=VALUES(rule_version),assigned_by=VALUES(assigned_by),actor_id=VALUES(actor_id)',
                [$userId,$rankKey,$now,$reason,$source,MEDAL_RULES_VERSION,$assignedBy,$actorId]);
        } else {
            q('INSERT INTO user_medals(user_id,rank_key,assigned_at,reason,source,rule_version,assigned_by,actor_id) VALUES (?,?,?,?,?,?,?,?)'
                .' ON CONFLICT(user_id) DO UPDATE SET rank_key=excluded.rank_key,assigned_at=excluded.assigned_at,reason=excluded.reason,source=excluded.source,rule_version=excluded.rule_version,assigned_by=excluded.assigned_by,actor_id=excluded.actor_id',
                [$userId,$rankKey,$now,$reason,$source,MEDAL_RULES_VERSION,$assignedBy,$actorId]);
        }
        q('INSERT INTO user_medal_history(user_id,previous_rank,new_rank,reason,source,rule_version,assigned_by,actor_id) VALUES (?,?,?,?,?,?,?,?)',[
            $userId,$previousKey,$rankKey,$reason,$source,MEDAL_RULES_VERSION,$assignedBy,$actorId,
        ]);
        if ($ownTransaction) $pdo->commit();
    } catch (Throwable $error) {
        if ($ownTransaction && $pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
    // Logged after the commit: a line written inside the transaction would
    // survive a rollback and claim a rank the learner does not hold.
    log_info('medals','assign','Medal rank assigned',[
        'user_id'=>$userId,
        'rank_key'=>$rankKey,
        'previous_rank'=>$previousKey,
        'rule_version'=>MEDAL_RULES_VERSION,
        'assigned_by'=>$assignedBy,
        'actor_id'=>$actorId,
    ]);
    return medal_result(true,'assigned','رتبه ثبت شد.',['previous'=>$previousKey,'rank'=>$rankKey,'changed'=>true]);
}

/* The authorized form of the same operation. An active administrator account is
   required, exactly like gamification_event_retry(): a rank change is a
   trusted act, and "who did it" must always be answerable. */
function medal_assign_authorized(int $userId,string $rankKey,string $reason,string $source,int $adminId): array {
    if ($adminId<=0) throw new InvalidArgumentException('Authorization is required to assign a medal rank.');
    $admin=q("SELECT id FROM admin_accounts WHERE id=? AND status='active'",[$adminId])->fetch();
    if (!$admin) throw new InvalidArgumentException('Authorization is required to assign a medal rank.');
    $result=medal_assign($userId,$rankKey,$reason,$source,'admin',$adminId);
    gamification_audit_log([
        'subject_type'=>'medal','subject_id'=>null,'event_key'=>null,
        'action'=>$result['ok'] ? 'accepted' : 'rejected',
        'outcome'=>$result['ok'] ? ($result['changed'] ? 'success' : 'duplicate') : 'denied',
        'actor_type'=>'admin','actor_id'=>$adminId,
        'failure_category'=>$result['ok'] ? null : $result['reason'],
        'detail_json'=>['rank_key'=>$rankKey,'previous_rank'=>$result['previous'] ?? null,'reason'=>$reason,'source'=>$source,'rule_version'=>MEDAL_RULES_VERSION,'result'=>$result['reason']],
    ]);
    return $result;
}

function medal_result(bool $ok,string $reason,string $message,array $extra=[]): array {
    return array_merge(['ok'=>$ok,'reason'=>$reason,'message'=>$message,'previous'=>null],$extra);
}

// ---------------------------------------------------------------- read model

/* The payload GET /gamification/medal returns. A learner without a rank gets
   `earned:false` and `rank:null`, never a Copper fallback. */
/* Batch read for lists of cards: the current rank of several learners in one
   query, keyed by user id. A learner with no rank is absent from the map. */
function medal_map_for_users(array $userIds): array {
    $ids=array_values(array_unique(array_filter(array_map('intval',$userIds),static fn(int $id): bool=>$id>0)));
    if (!$ids) return [];
    $ranks=[];
    foreach (medal_ranks_all() as $rank) $ranks[$rank['key']]=$rank;
    $map=[];
    foreach (array_chunk($ids,300) as $chunk) {
        $marks=implode(',',array_fill(0,count($chunk),'?'));
        foreach (q('SELECT user_id,rank_key FROM user_medals WHERE user_id IN ('.$marks.')',$chunk)->fetchAll() as $row) {
            $rank=$ranks[(string)$row['rank_key']] ?? null;
            if ($rank===null) continue;
            $map[(int)$row['user_id']]=['key'=>$rank['key'],'order'=>$rank['order'],'title'=>$rank['title'],'title_en'=>$rank['title_en']];
        }
    }
    return $map;
}

function medal_read(int $userId): array {
    $current=medal_current($userId);
    $earnedKeys=[];
    if ($current!==null) $earnedKeys[(string)$current['key']]=true;
    $ranks=[];
    foreach (medal_ranks_active() as $rank) {
        $ranks[]=[
            'key'=>$rank['key'],
            'order'=>$rank['order'],
            'title'=>$rank['title'],
            'title_en'=>$rank['title_en'],
            'earned'=>isset($earnedKeys[$rank['key']]),
        ];
    }
    return [
        'earned'=>$current!==null,
        'rank'=>$current,
        'history'=>medal_history($userId,50),
        'ranks'=>$ranks,
        'auto_enabled'=>medal_auto_enabled(),
        'rules_version'=>MEDAL_RULES_VERSION,
    ];
}

/* Diagnostics: the catalog and how many learners hold each rank. */
function medal_stats(int $limit=20): array {
    $limit=max(1,min(100,$limit));
    $counts=[];
    foreach (q('SELECT rank_key,COUNT(*) AS total FROM user_medals GROUP BY rank_key')->fetchAll() as $row) {
        $counts[(string)$row['rank_key']]=(int)$row['total'];
    }
    $items=[];
    foreach (medal_ranks_all() as $rank) {
        $items[]=[
            'key'=>$rank['key'],
            'order'=>$rank['order'],
            'title'=>$rank['title'],
            'title_en'=>$rank['title_en'],
            'active'=>$rank['active'],
            'holders'=>$counts[$rank['key']] ?? 0,
        ];
    }
    return [
        'ranks'=>count($items),
        'active'=>count(array_filter($items,static fn(array $item): bool => $item['active'])),
        'assigned'=>array_sum($counts),
        'auto_enabled'=>medal_auto_enabled(),
        'items'=>array_slice($items,0,$limit),
    ];
}
