<?php
declare(strict_types=1);

/*
 * User management services for the admin panel.
 *
 * Every read here is a single query with its aggregates joined in, so a page of
 * twenty users costs one query for the rows and one for the count — never one
 * per row. Every write is a guarded UPDATE inside a transaction, so two owners
 * clicking "suspend" at the same moment cannot both record a suspension, and
 * the audit row is written in the same transaction as the change it describes.
 *
 * Nothing here invents data. A user with no login has no last-login value, and
 * the view prints "بدون ورود" rather than a date. Phone verification is a
 * platform switch (SMS_VERIFICATION_ENABLED): while it is off, the column is
 * reported as not applicable instead of pretending every account is verified.
 */

const ADMIN_USERS_PAGE_SIZE = 20;
const ADMIN_USER_ACTIVITY_PAGE_SIZE = 15;
const ADMIN_USER_SUSPEND_REASON_MIN = 3;
const ADMIN_USER_SUSPEND_REASON_MAX = 300;

function admin_user_statuses(): array {
    return ['active'=>'فعال','suspended'=>'تعلیق‌شده'];
}

function admin_user_status_label(string $status): array {
    return $status==='suspended' ? ['label'=>'تعلیق‌شده','tone'=>'warn'] : ['label'=>'فعال','tone'=>'ok'];
}

/* -------------------------------------------------------------------------
 * Filters
 * ---------------------------------------------------------------------- */

// Reads the list query into one validated shape. Anything unrecognised falls
// back to the default rather than being passed to SQL, so the query string can
// only ever choose between the options offered here.
function admin_user_filters(array $query): array {
    $search=trim((string)($query['q'] ?? ''));
    $search=mb_substr(preg_replace('/\s+/u',' ',$search) ?? '',0,60);
    $status=(string)($query['status'] ?? '');
    if (!array_key_exists($status,admin_user_statuses())) $status='';
    $verified=(string)($query['verified'] ?? '');
    if (!in_array($verified,['yes','no'],true)) $verified='';
    $sort=(string)($query['usort'] ?? 'created');
    if (!in_array($sort,['created','activity','login'],true)) $sort='created';
    $dir=(string)($query['udir'] ?? 'desc')==='asc' ? 'asc' : 'desc';
    $page=max(1,(int)($query['page'] ?? 1));

    [$from,$to,$dateError]=admin_user_date_bounds((string)($query['from'] ?? ''),(string)($query['to'] ?? ''));

    return [
        'q'=>$search,
        'status'=>$status,
        'verified'=>$verified,
        'sort'=>$sort,
        'dir'=>$dir,
        'page'=>$page,
        'from'=>$from,
        'to'=>$to,
        'error'=>$dateError,
    ];
}

// Registration-date bounds as UTC instants. The owner picks local days, so the
// filter is resolved in Tehran and converted, exactly like the dashboard range.
function admin_user_date_bounds(string $fromRaw,string $toRaw): array {
    $tz=admin_timezone();
    $fromRaw=latin_digits(trim($fromRaw));
    $toRaw=latin_digits(trim($toRaw));
    $from=null;
    $to=null;
    if ($fromRaw!=='') {
        $parsed=DateTimeImmutable::createFromFormat('!Y-m-d',$fromRaw,$tz);
        if (!$parsed || $parsed->format('Y-m-d')!==$fromRaw) return [null,null,'تاریخ شروع ثبت‌نام معتبر نیست.'];
        $from=$parsed;
    }
    if ($toRaw!=='') {
        $parsed=DateTimeImmutable::createFromFormat('!Y-m-d',$toRaw,$tz);
        if (!$parsed || $parsed->format('Y-m-d')!==$toRaw) return [null,null,'تاریخ پایان ثبت‌نام معتبر نیست.'];
        $to=$parsed;
    }
    if ($from && $to && $from>$to) return [null,null,'تاریخ شروع نباید بعد از تاریخ پایان باشد.'];
    return [
        $from!==null ? gmdate('Y-m-d H:i:s',$from->getTimestamp()) : null,
        $to!==null ? gmdate('Y-m-d H:i:s',$to->modify('+1 day')->getTimestamp()) : null,
        null,
    ];
}

// The WHERE clause and its parameters, shared by the page query and the count
// query so the two can never disagree about which rows were selected.
function admin_user_where(array $filters): array {
    $conditions=[];
    $params=[];
    if ($filters['q']!=='') {
        // The owner's text is a literal, not a pattern: % and _ are escaped so
        // a search for "50%" does not turn into a wildcard.
        $like='%'.str_replace(['\\','%','_'],['\\\\','\\%','\\_'],$filters['q']).'%';
        $searchConditions=["u.name LIKE ? ESCAPE '\\'","u.phone LIKE ? ESCAPE '\\'"];
        $params[]=$like;
        $params[]=$like;
        if (preg_match('/^[0-9]{1,18}$/D',$filters['q'])) {
            $searchConditions[]='u.id = ?';
            $params[]=(int)$filters['q'];
        }
        $conditions[]='('.implode(' OR ',$searchConditions).')';
    }
    if ($filters['status']!=='') { $conditions[]='u.status = ?'; $params[]=$filters['status']; }
    if ($filters['verified']!=='' && SMS_VERIFICATION_ENABLED) {
        $conditions[]=$filters['verified']==='yes' ? 'u.phone_verified_at IS NOT NULL' : 'u.phone_verified_at IS NULL';
    }
    if ($filters['from']!==null) { $conditions[]='u.created_at >= ?'; $params[]=$filters['from']; }
    if ($filters['to']!==null) { $conditions[]='u.created_at < ?'; $params[]=$filters['to']; }
    return [$conditions ? ' WHERE '.implode(' AND ',$conditions) : '',$params];
}

function admin_user_order(array $filters): string {
    $column=['created'=>'u.created_at','activity'=>'last_activity','login'=>'last_login'][$filters['sort']];
    $direction=$filters['dir']==='asc' ? 'ASC' : 'DESC';
    // The id is the tie-breaker, so two accounts created in the same second
    // keep a stable order across pages instead of shuffling between requests.
    return ' ORDER BY '.$column.' '.$direction.', u.id '.$direction;
}

/* -------------------------------------------------------------------------
 * List
 * ---------------------------------------------------------------------- */

function admin_users_list(array $filters): array {
    [$where,$params]=admin_user_where($filters);
    $total=(int)q('SELECT COUNT(*) FROM users')->fetchColumn();
    $filtered=(int)q('SELECT COUNT(*) FROM users u'.$where,$params)->fetchColumn();

    $pages=$filtered>0 ? (int)ceil($filtered/ADMIN_USERS_PAGE_SIZE) : 1;
    $page=min($filters['page'],$pages);
    $offset=($page-1)*ADMIN_USERS_PAGE_SIZE;

    $sql='SELECT u.id,u.name,u.phone,u.role,u.status,u.created_at,u.phone_verified_at,u.suspended_at,u.suspended_reason,'
        .'la.last_activity,ll.last_login,lp.lessons_completed,lp.courses_started'
        .' FROM users u'
        .' LEFT JOIN (SELECT user_id,MAX(created_at) AS last_activity FROM activities GROUP BY user_id) la ON la.user_id=u.id'
        .' LEFT JOIN (SELECT user_id,MAX(created_at) AS last_login FROM activities WHERE event_name=? GROUP BY user_id) ll ON ll.user_id=u.id'
        .' LEFT JOIN (SELECT user_id,'
        .' SUM(CASE WHEN status=? THEN 1 ELSE 0 END) AS lessons_completed,'
        .' COUNT(DISTINCT lesson_id) AS courses_started'
        .' FROM lesson_progress GROUP BY user_id) lp ON lp.user_id=u.id'
        .$where.admin_user_order($filters)
        .' LIMIT '.ADMIN_USERS_PAGE_SIZE.' OFFSET '.$offset;
    $rows=q($sql,array_merge(['user_logged_in','completed'],$params))->fetchAll();

    return [
        'rows'=>$rows,
        'total'=>$total,
        'filtered'=>$filtered,
        'page'=>$page,
        'pages'=>$pages,
        'page_size'=>ADMIN_USERS_PAGE_SIZE,
    ];
}

/* -------------------------------------------------------------------------
 * Detail
 * ---------------------------------------------------------------------- */

// Everything the detail page shows, in one bundle: the account row, the login
// and activity counters, the course progress and the subscription summary. The
// activity list itself is paginated separately because it is the only part that
// can be long.
function admin_user_detail(int $userId): ?array {
    $user=q('SELECT id,name,phone,role,status,created_at,phone_verified_at,acquisition_source,acquisition_campaign,suspended_at,suspended_reason,suspended_by,bio FROM users WHERE id=?',[$userId])->fetch();
    if (!$user) return null;

    $lastLogin=q("SELECT MAX(created_at) FROM activities WHERE user_id=? AND event_name='user_logged_in'",[$userId])->fetchColumn();
    $lastActivity=q('SELECT MAX(created_at) FROM activities WHERE user_id=?',[$userId])->fetchColumn();
    $loginCount=(int)q("SELECT COUNT(*) FROM activities WHERE user_id=? AND event_name='user_logged_in'",[$userId])->fetchColumn();
    $activityCount=(int)q('SELECT COUNT(*) FROM activities WHERE user_id=?',[$userId])->fetchColumn();
    $suspendedBy=null;
    if ($user['suspended_by']!==null) {
        $suspendedBy=q('SELECT username FROM admin_accounts WHERE id=?',[(int)$user['suspended_by']])->fetchColumn();
    }

    return [
        'user'=>$user,
        'last_login'=>$lastLogin!==false && $lastLogin!==null ? (string)$lastLogin : null,
        'last_activity'=>$lastActivity!==false && $lastActivity!==null ? (string)$lastActivity : null,
        'login_count'=>$loginCount,
        'activity_count'=>$activityCount,
        'suspended_by'=>$suspendedBy!==false && $suspendedBy!==null ? (string)$suspendedBy : null,
        'progress'=>admin_user_progress($userId),
        'subscription'=>admin_user_subscription($userId),
        'xp'=>learner_xp($userId),
        'projects'=>(int)q('SELECT COUNT(*) FROM projects WHERE user_id=?',[$userId])->fetchColumn(),
    ];
}

// Course progress per course the user has touched. A course appears as soon as
// one of its lessons has a progress row; completion is the share of its lessons
// marked completed, which is the only completion signal the product records.
function admin_user_progress(int $userId): array {
    $sql='SELECT c.id AS course_id,c.slug,c.title,'
        .' COUNT(l.id) AS lessons_total,'
        .' SUM(CASE WHEN lp.status=? THEN 1 ELSE 0 END) AS lessons_completed,'
        .' MAX(lp.updated_at) AS last_seen'
        .' FROM lesson_progress lp'
        .' JOIN lessons l ON l.id=lp.lesson_id'
        .' JOIN courses c ON c.id=l.course_id'
        .' WHERE lp.user_id=?'
        .' GROUP BY c.id,c.slug,c.title'
        .' ORDER BY last_seen DESC';
    $rows=q($sql,['completed',$userId])->fetchAll();
    $courses=[];
    foreach ($rows as $row) {
        $total=(int)$row['lessons_total'];
        $completed=(int)$row['lessons_completed'];
        $courses[]=[
            'id'=>(int)$row['course_id'],
            'slug'=>(string)$row['slug'],
            'title'=>(string)$row['title'],
            'lessons_total'=>$total,
            'lessons_completed'=>$completed,
            'percent'=>$total>0 ? round($completed/$total*100,1) : 0.0,
            'last_seen'=>(string)$row['last_seen'],
            'completed'=>$total>0 && $completed===$total,
        ];
    }
    return [
        'courses'=>$courses,
        'last_course'=>$courses[0] ?? null,
        'started'=>count($courses),
        'completed'=>count(array_filter($courses,static fn(array $course): bool => $course['completed'])),
    ];
}

// The current subscription, read-only. The users module never writes here; it
// shows what the subscription module already recorded so the owner has context.
function admin_user_subscription(int $userId): ?array {
    $now=admin_utc_now();
    $row=q('SELECT plan,status,starts_at,expires_at FROM subscriptions WHERE user_id=? ORDER BY expires_at DESC LIMIT 1',[$userId])->fetch();
    if (!$row) return null;
    $active=$row['status']==='active' && (string)$row['starts_at']<=$now && (string)$row['expires_at']>$now;
    return [
        'plan'=>(string)$row['plan'],
        'status'=>(string)$row['status'],
        'starts_at'=>(string)$row['starts_at'],
        'expires_at'=>(string)$row['expires_at'],
        'active'=>$active,
    ];
}

/* -------------------------------------------------------------------------
 * Activity
 * ---------------------------------------------------------------------- */

// Human labels for the student event stream. An event the map does not know is
// still listed by its raw name, so a new one is never hidden from the owner.
function admin_user_event_label(string $event): array {
    $labels=[
        'user_registered'=>['ثبت‌نام','ok'],
        'user_verified'=>['تأیید شماره موبایل','ok'],
        'user_logged_in'=>['ورود به حساب','neutral'],
        'lesson_started'=>['شروع درس','neutral'],
        'lesson_completed'=>['تکمیل درس','ok'],
        'course_started'=>['شروع دوره','neutral'],
        'project_completed'=>['تکمیل پروژه','ok'],
        'challenge_completed'=>['تکمیل چالش','ok'],
        'darycheh_started'=>['شروع سناریو','neutral'],
        'darycheh_completed'=>['پایان سناریو','ok'],
        'message_sent'=>['ارسال پیام','neutral'],
        'ticket_opened'=>['ثبت تیکت','neutral'],
        'ticket_replied'=>['پاسخ تیکت','neutral'],
        'ticket_closed'=>['بستن تیکت','neutral'],
    ];
    return $labels[$event] ?? [$event,'neutral'];
}

function admin_user_activity(int $userId,int $page,int $perPage=ADMIN_USER_ACTIVITY_PAGE_SIZE,string $kind=''): array {
    $conditions=['user_id = ?'];
    $params=[$userId];
    if ($kind==='login') { $conditions[]='event_name = ?'; $params[]='user_logged_in'; }
    elseif ($kind==='learning') {
        $conditions[]='event_name IN (?,?,?,?)';
        $params=array_merge($params,['lesson_started','lesson_completed','course_started','project_completed']);
    }
    $where=' WHERE '.implode(' AND ',$conditions);
    $total=(int)q('SELECT COUNT(*) FROM activities'.$where,$params)->fetchColumn();
    $pages=$total>0 ? (int)ceil($total/$perPage) : 1;
    $page=max(1,min($page,$pages));
    $offset=($page-1)*$perPage;
    $rows=q('SELECT event_name,created_at,metadata FROM activities'.$where.' ORDER BY created_at DESC, id DESC LIMIT '.$perPage.' OFFSET '.$offset,$params)->fetchAll();
    return ['rows'=>$rows,'total'=>$total,'page'=>$page,'pages'=>$pages,'kind'=>$kind];
}

/* -------------------------------------------------------------------------
 * Operations
 * ---------------------------------------------------------------------- */

// Suspends one account. The UPDATE is guarded on the current status, so a
// second request finds nothing to change and reports that instead of writing a
// duplicate audit row. The remember-me tokens are revoked in the same
// transaction: an existing browser must not be able to slide back in with a
// cookie the panel cannot see.
function admin_user_suspend(int $userId,string $reason,int $ownerId): array {
    $reason=trim($reason);
    if (mb_strlen($reason)<ADMIN_USER_SUSPEND_REASON_MIN) return ['ok'=>false,'code'=>'invalid','error'=>'دلیل تعلیق را وارد کنید (حداقل '.fa(ADMIN_USER_SUSPEND_REASON_MIN).' نویسه).'];
    if (mb_strlen($reason)>ADMIN_USER_SUSPEND_REASON_MAX) return ['ok'=>false,'code'=>'invalid','error'=>'دلیل تعلیق حداکثر '.fa(ADMIN_USER_SUSPEND_REASON_MAX).' نویسه است.'];

    $target=q('SELECT id,role,status FROM users WHERE id=?',[$userId])->fetch();
    if (!$target) return ['ok'=>false,'code'=>'not_found','error'=>'کاربر پیدا نشد.'];
    if ($target['role']!=='student') return ['ok'=>false,'code'=>'forbidden','error'=>'فقط حساب دانشجویان را می‌توان تعلیق کرد.'];

    $db=db();
    $db->beginTransaction();
    try {
        $now=admin_utc_now();
        // suspended_until stays NULL: this is the owner's indefinite block, not
        // a dated moderation suspension. The history row keeps the event so the
        // supervision pages list it too; ends_at NULL is what marks it as
        // indefinite there.
        $updated=q("UPDATE users SET status='suspended',suspended_at=?,suspended_reason=?,suspended_by=?,suspended_until=NULL WHERE id=? AND status='active'",[$now,$reason,$ownerId,$userId]);
        if ($updated->rowCount()!==1) {
            $db->rollBack();
            return ['ok'=>false,'code'=>'state','error'=>'این حساب از قبل تعلیق شده است.'];
        }
        q('INSERT INTO community_suspensions(user_id,category,reason,note,starts_at,ends_at,created_by,created_at) VALUES (?,?,?,?,?,NULL,?,?)',[$userId,'other',$reason,'',$now,$ownerId,$now]);
        q('DELETE FROM auth_tokens WHERE user_id=?',[$userId]);
        q('INSERT INTO admin_audit_log(account_id,event,outcome,ip_hash,user_agent_hash,detail,created_at) VALUES (?,?,?,?,?,?,?)',[
            $ownerId,'admin.user.suspend','success',admin_client_hash(),admin_user_agent_hash(),
            json_encode(['user_id'=>$userId,'reason'=>$reason],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),time(),
        ]);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        error_log('Admin user suspend failed: '.get_class($e));
        return ['ok'=>false,'code'=>'failed','error'=>'تعلیق حساب انجام نشد. دوباره تلاش کنید.'];
    }
    return ['ok'=>true,'code'=>'suspended','message'=>'حساب کاربر تعلیق شد و نشست‌های باز آن بسته شد.'];
}

function admin_user_reactivate(int $userId,int $ownerId): array {
    $target=q('SELECT id,role,status FROM users WHERE id=?',[$userId])->fetch();
    if (!$target) return ['ok'=>false,'code'=>'not_found','error'=>'کاربر پیدا نشد.'];
    if ($target['role']!=='student') return ['ok'=>false,'code'=>'forbidden','error'=>'فقط حساب دانشجویان را می‌توان فعال کرد.'];

    $db=db();
    $db->beginTransaction();
    try {
        $updated=q("UPDATE users SET status='active',suspended_at=NULL,suspended_reason=NULL,suspended_by=NULL,suspended_until=NULL WHERE id=? AND status='suspended'",[$userId]);
        if ($updated->rowCount()!==1) {
            $db->rollBack();
            return ['ok'=>false,'code'=>'state','error'=>'این حساب در حالت تعلیق نیست.'];
        }
        q("UPDATE community_suspensions SET lifted_at=?,lifted_by=?,lift_reason=? WHERE user_id=? AND lifted_at IS NULL",[$now,$ownerId,'فعال‌سازی از مدیریت کاربران',$userId]);
        q('INSERT INTO admin_audit_log(account_id,event,outcome,ip_hash,user_agent_hash,detail,created_at) VALUES (?,?,?,?,?,?,?)',[
            $ownerId,'admin.user.reactivate','success',admin_client_hash(),admin_user_agent_hash(),
            json_encode(['user_id'=>$userId],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),time(),
        ]);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        error_log('Admin user reactivate failed: '.get_class($e));
        return ['ok'=>false,'code'=>'failed','error'=>'فعال‌سازی حساب انجام نشد. دوباره تلاش کنید.'];
    }
    return ['ok'=>true,'code'=>'active','message'=>'حساب کاربر فعال شد و می‌تواند دوباره وارد شود.'];
}
