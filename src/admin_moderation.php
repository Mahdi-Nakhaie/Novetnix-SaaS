<?php
declare(strict_types=1);

/*
 * The moderation module's read model: every list, count, filter and chart the
 * five supervision pages show. It is deliberately separate from
 * community_moderation.php, which owns the rules and the writes: a page can
 * only display what this file returns, and a test can assert a number without
 * going through HTML.
 *
 * Every filter is resolved on the server and every list is paginated; no page
 * ever loads all reports, flags or suspensions at once.
 */

const ADMIN_MODERATION_PAGE_SIZE = 20;

function admin_moderation_report_statuses(): array {
    return ['new'=>'جدید','reviewing'=>'در حال بررسی','confirmed'=>'تأییدشده','rejected'=>'ردشده'];
}

function admin_moderation_status_label(string $status): array {
    return match ($status) {
        'new'=>['label'=>'جدید','tone'=>'brand'],
        'reviewing'=>['label'=>'در حال بررسی','tone'=>'warn'],
        'confirmed'=>['label'=>'تأییدشده','tone'=>'ok'],
        'rejected'=>['label'=>'ردشده','tone'=>'neutral'],
        default=>['label'=>'نامشخص','tone'=>'neutral'],
    };
}

function admin_moderation_type_label(string $type): string {
    return $type==='comment' ? 'کامنت' : 'پست';
}

function admin_moderation_flag_states(): array {
    return ['queued'=>'در صف بررسی','cleared'=>'تأیید سالم','confirmed'=>'تأیید تخلف'];
}

function admin_moderation_page(int $page,int $total,int $perPage=ADMIN_MODERATION_PAGE_SIZE): array {
    $pages=max(1,(int)ceil($total/$perPage));
    $page=max(1,min($pages,$page));
    return ['page'=>$page,'pages'=>$pages,'offset'=>($page-1)*$perPage,'per_page'=>$perPage,'total'=>$total];
}

function admin_moderation_like(string $query): string {
    return '%'.str_replace(['\\','%','_'],['\\\\','\\%','\\_'],$query).'%';
}

/* -------------------------------------------------------------------------
 * Reports
 * ---------------------------------------------------------------------- */

function admin_moderation_report_filters(array $query): array {
    $status=(string)($query['status'] ?? '');
    if (!isset(admin_moderation_report_statuses()[$status])) $status='';
    $type=(string)($query['type'] ?? '');
    if (!in_array($type,['post','comment'],true)) $type='';
    $reason=(string)($query['reason'] ?? '');
    if (!isset(community_report_reasons()[$reason])) $reason='';
    $q=trim((string)($query['q'] ?? ''));
    if (mb_strlen($q)>80) $q=mb_substr($q,0,80);
    $author=trim((string)($query['author'] ?? ''));
    if ($author!=='' && !preg_match('/^[0-9]{1,18}$/D',$author)) $author='';
    [$from,$to,$error]=admin_user_date_bounds((string)($query['from'] ?? ''),(string)($query['to'] ?? ''));
    $sort=(string)($query['rsort'] ?? 'newest');
    if (!in_array($sort,['newest','oldest'],true)) $sort='newest';
    return [
        'status'=>$status,'type'=>$type,'reason'=>$reason,'q'=>$q,'author'=>$author,
        'from'=>$from,'to'=>$to,'error'=>$error,'sort'=>$sort,
        'page'=>(int)(filter_var($query['page'] ?? 1,FILTER_VALIDATE_INT) ?: 1),
    ];
}

function admin_moderation_report_where(array $filters): array {
    $conditions=[];
    $params=[];
    if ($filters['status']!=='') { $conditions[]='r.status=?'; $params[]=$filters['status']; }
    if ($filters['type']!=='') { $conditions[]='r.content_type=?'; $params[]=$filters['type']; }
    if ($filters['reason']!=='') { $conditions[]='r.reason=?'; $params[]=$filters['reason']; }
    if ($filters['author']!=='') { $conditions[]='r.author_id=?'; $params[]=(int)$filters['author']; }
    if ($filters['from']!==null) { $conditions[]='r.created_at>=?'; $params[]=$filters['from']; }
    if ($filters['to']!==null) { $conditions[]='r.created_at<?'; $params[]=$filters['to']; }
    if ($filters['q']!=='') {
        $like=admin_moderation_like($filters['q']);
        $search=["COALESCE(ru.name,'') LIKE ? ESCAPE '\\'","COALESCE(au.name,'') LIKE ? ESCAPE '\\'","COALESCE(p.title,'') LIKE ? ESCAPE '\\'","COALESCE(c.body,'') LIKE ? ESCAPE '\\'","COALESCE(r.note,'') LIKE ? ESCAPE '\\'"];
        $params[]=$like;$params[]=$like;$params[]=$like;$params[]=$like;$params[]=$like;
        if (preg_match('/^[0-9]{1,18}$/D',$filters['q'])) { $search[]='r.id=?'; $params[]=(int)$filters['q']; }
        $conditions[]='('.implode(' OR ',$search).')';
    }
    return [$conditions ? ' WHERE '.implode(' AND ',$conditions) : '',$params];
}

function admin_moderation_reports_list(array $filters): array {
    [$where,$params]=admin_moderation_report_where($filters);
    $total=(int)q('SELECT COUNT(*) FROM community_reports r LEFT JOIN users ru ON ru.id=r.reporter_id LEFT JOIN users au ON au.id=r.author_id LEFT JOIN community_posts p ON p.id=r.post_id LEFT JOIN community_replies c ON r.content_type=? AND c.id=r.content_id'.$where,array_merge(['comment'],$params))->fetchColumn();
    $paging=admin_moderation_page($filters['page'],$total);
    $order=$filters['sort']==='oldest' ? 'r.id ASC' : 'r.id DESC';
    $rows=q('SELECT r.id,r.content_type,r.content_id,r.post_id,r.reason,r.status,r.created_at,r.decided_at,'
        .'COALESCE(NULLIF(ru.name,\'\'),\'کاربر\') AS reporter_name,ru.id AS reporter_user_id,'
        .'COALESCE(NULLIF(au.name,\'\'),\'حساب حذف‌شده\') AS author_name,au.id AS author_user_id,'
        .'p.title AS post_title,c.body AS comment_body,c.parent_id AS comment_parent_id '
        .'FROM community_reports r LEFT JOIN users ru ON ru.id=r.reporter_id LEFT JOIN users au ON au.id=r.author_id '
        .'LEFT JOIN community_posts p ON p.id=r.post_id LEFT JOIN community_replies c ON r.content_type=? AND c.id=r.content_id'
        .$where.' ORDER BY '.$order.' LIMIT '.$paging['per_page'].' OFFSET '.$paging['offset'],array_merge(['comment'],$params))->fetchAll();
    return ['rows'=>$rows]+$paging;
}

/** One report with everything the review page shows. */
function admin_moderation_report_detail(int $reportId): ?array {
    $row=q('SELECT r.*,COALESCE(NULLIF(ru.name,\'\'),\'کاربر\') AS reporter_name,ru.id AS reporter_user_id,'
        .'COALESCE(NULLIF(au.name,\'\'),\'حساب حذف‌شده\') AS author_name,au.id AS author_user_id,'
        .'p.title AS post_title,p.body AS post_body,p.status AS post_status,p.deleted_at AS post_deleted_at,'
        .'c.body AS comment_body,c.parent_id AS comment_parent_id,c.deleted_at AS comment_deleted_at '
        .'FROM community_reports r LEFT JOIN users ru ON ru.id=r.reporter_id LEFT JOIN users au ON au.id=r.author_id '
        .'LEFT JOIN community_posts p ON p.id=r.post_id LEFT JOIN community_replies c ON r.content_type=\'comment\' AND c.id=r.content_id '
        .'WHERE r.id=?',[$reportId])->fetch();
    if (!$row) return null;
    $row['related']=q('SELECT id,status,reason,created_at FROM community_reports WHERE content_type=? AND content_id=? AND id<>? ORDER BY id DESC LIMIT 20',[$row['content_type'],$row['content_id'],$reportId])->fetchAll();
    $row['violation']=q('SELECT id,user_id,category,created_at FROM community_violations WHERE report_id=? ORDER BY id DESC LIMIT 1',[$reportId])->fetch() ?: null;
    $row['audit']=q("SELECT a.id,a.event,a.outcome,a.detail,a.created_at,ac.username FROM admin_audit_log a LEFT JOIN admin_accounts ac ON ac.id=a.account_id WHERE a.event LIKE 'community.%' AND a.detail LIKE ? ORDER BY a.id DESC LIMIT 20",['%"report_id":'.(int)$reportId.'%'])->fetchAll();
    return $row;
}

/* -------------------------------------------------------------------------
 * Detection queue
 * ---------------------------------------------------------------------- */

function admin_moderation_flag_filters(array $query): array {
    $state=(string)($query['state'] ?? 'queued');
    if (!isset(admin_moderation_flag_states()[$state])) $state='queued';
    $type=(string)($query['type'] ?? '');
    if (!in_array($type,['post','comment'],true)) $type='';
    $category=(string)($query['category'] ?? '');
    if (!isset(community_report_reasons()[$category])) $category='';
    $q=trim((string)($query['q'] ?? ''));
    if (mb_strlen($q)>80) $q=mb_substr($q,0,80);
    [$from,$to,$error]=admin_user_date_bounds((string)($query['from'] ?? ''),(string)($query['to'] ?? ''));
    return ['state'=>$state,'type'=>$type,'category'=>$category,'q'=>$q,'from'=>$from,'to'=>$to,'error'=>$error,
        'page'=>(int)(filter_var($query['page'] ?? 1,FILTER_VALIDATE_INT) ?: 1)];
}

function admin_moderation_flags_list(array $filters): array {
    $conditions=['f.state=?'];
    $params=[$filters['state']];
    if ($filters['type']!=='') { $conditions[]='f.content_type=?'; $params[]=$filters['type']; }
    if ($filters['category']!=='') { $conditions[]='f.category=?'; $params[]=$filters['category']; }
    if ($filters['from']!==null) { $conditions[]='f.created_at>=?'; $params[]=$filters['from']; }
    if ($filters['to']!==null) { $conditions[]='f.created_at<?'; $params[]=$filters['to']; }
    if ($filters['q']!=='') {
        $like=admin_moderation_like($filters['q']);
        $conditions[]="(COALESCE(au.name,'') LIKE ? ESCAPE '\\' OR COALESCE(p.title,'') LIKE ? ESCAPE '\\' OR COALESCE(c.body,'') LIKE ? ESCAPE '\\')";
        $params[]=$like;$params[]=$like;$params[]=$like;
    }
    $where=' WHERE '.implode(' AND ',$conditions);
    $base='FROM community_moderation_flags f LEFT JOIN users au ON au.id=f.author_id LEFT JOIN community_posts p ON p.id=f.post_id LEFT JOIN community_replies c ON f.content_type=? AND c.id=f.content_id';
    $total=(int)q('SELECT COUNT(*) '.$base.$where,array_merge(['comment'],$params))->fetchColumn();
    $paging=admin_moderation_page($filters['page'],$total);
    $rows=q('SELECT f.id,f.content_type,f.content_id,f.post_id,f.category,f.matches,f.score,f.method,f.method_version,f.state,f.created_at,f.reviewed_at,f.review_note,'
        .'COALESCE(NULLIF(au.name,\'\'),\'حساب حذف‌شده\') AS author_name,au.id AS author_user_id,p.title AS post_title,c.body AS comment_body,c.parent_id AS comment_parent_id '
        .$base.$where.' ORDER BY f.id DESC LIMIT '.$paging['per_page'].' OFFSET '.$paging['offset'],array_merge(['comment'],$params))->fetchAll();
    return ['rows'=>$rows]+$paging;
}

/* -------------------------------------------------------------------------
 * Violations
 * ---------------------------------------------------------------------- */

function admin_moderation_violation_filters(array $query): array {
    $category=(string)($query['category'] ?? '');
    if (!isset(community_report_reasons()[$category])) $category='';
    $source=(string)($query['source'] ?? '');
    if (!in_array($source,['report','detection','manual'],true)) $source='';
    $user=trim((string)($query['user'] ?? ''));
    if ($user!=='' && !preg_match('/^[0-9]{1,18}$/D',$user)) $user='';
    $q=trim((string)($query['q'] ?? ''));
    if (mb_strlen($q)>80) $q=mb_substr($q,0,80);
    [$from,$to,$error]=admin_user_date_bounds((string)($query['from'] ?? ''),(string)($query['to'] ?? ''));
    return ['category'=>$category,'source'=>$source,'user'=>$user,'q'=>$q,'from'=>$from,'to'=>$to,'error'=>$error,
        'page'=>(int)(filter_var($query['page'] ?? 1,FILTER_VALIDATE_INT) ?: 1)];
}

function admin_moderation_violations_list(array $filters): array {
    $conditions=[];
    $params=[];
    if ($filters['category']!=='') { $conditions[]='v.category=?'; $params[]=$filters['category']; }
    if ($filters['source']!=='') { $conditions[]='v.source=?'; $params[]=$filters['source']; }
    if ($filters['user']!=='') { $conditions[]='v.user_id=?'; $params[]=(int)$filters['user']; }
    if ($filters['from']!==null) { $conditions[]='v.created_at>=?'; $params[]=$filters['from']; }
    if ($filters['to']!==null) { $conditions[]='v.created_at<?'; $params[]=$filters['to']; }
    if ($filters['q']!=='') {
        $like=admin_moderation_like($filters['q']);
        $conditions[]="(COALESCE(u.name,'') LIKE ? ESCAPE '\\' OR COALESCE(p.title,'') LIKE ? ESCAPE '\\')";
        $params[]=$like;$params[]=$like;
    }
    $where=$conditions ? ' WHERE '.implode(' AND ',$conditions) : '';
    $base='FROM community_violations v LEFT JOIN users u ON u.id=v.user_id LEFT JOIN community_posts p ON p.id=v.post_id '
        .'LEFT JOIN community_replies c ON v.content_type=\'comment\' AND c.id=v.content_id';
    $total=(int)q('SELECT COUNT(*) '.$base.$where,$params)->fetchColumn();
    $paging=admin_moderation_page($filters['page'],$total);
    $rows=q('SELECT v.id,v.user_id,v.category,v.content_type,v.content_id,v.post_id,v.source,v.report_id,v.flag_id,v.note,v.created_at,'
        .'COALESCE(NULLIF(u.name,\'\'),\'حساب حذف‌شده\') AS user_name,p.title AS post_title,c.body AS comment_body,c.parent_id AS comment_parent_id,'
        .'(SELECT COUNT(*) FROM community_warnings w WHERE w.violation_id=v.id) AS warnings,'
        .'(SELECT COUNT(*) FROM community_suspensions s WHERE s.violation_id=v.id) AS suspensions '
        .$base.$where.' ORDER BY v.id DESC LIMIT '.$paging['per_page'].' OFFSET '.$paging['offset'],$params)->fetchAll();
    return ['rows'=>$rows]+$paging;
}

/** Everything the panel knows about one member's moderation history. */
function admin_moderation_user_history(int $userId): array {
    $user=q('SELECT id,name,phone,status,suspended_at,suspended_reason,suspended_until,profile_image,created_at FROM users WHERE id=?',[$userId])->fetch();
    if (!$user) return [];
    $confirmedReports=(int)q("SELECT COUNT(*) FROM community_reports WHERE author_id=? AND status='confirmed'",[$userId])->fetchColumn();
    $rejectedReports=(int)q("SELECT COUNT(*) FROM community_reports WHERE author_id=? AND status='rejected'",[$userId])->fetchColumn();
    $warnings=(int)q('SELECT COUNT(*) FROM community_warnings WHERE user_id=?',[$userId])->fetchColumn();
    $suspensions=(int)q('SELECT COUNT(*) FROM community_suspensions WHERE user_id=?',[$userId])->fetchColumn();
    $violations=q('SELECT v.id,v.category,v.content_type,v.content_id,v.post_id,v.source,v.created_at,v.note FROM community_violations v WHERE v.user_id=? ORDER BY v.id DESC LIMIT 30',[$userId])->fetchAll();
    $warningRows=q('SELECT id,category,reason,created_at,read_at FROM community_warnings WHERE user_id=? ORDER BY id DESC LIMIT 30',[$userId])->fetchAll();
    $suspensionRows=q('SELECT id,category,reason,starts_at,ends_at,lifted_at,lift_reason FROM community_suspensions WHERE user_id=? ORDER BY id DESC LIMIT 30',[$userId])->fetchAll();
    return [
        'user'=>$user,
        'confirmed_reports'=>$confirmedReports,
        'rejected_reports'=>$rejectedReports,
        'warnings_count'=>$warnings,
        'suspensions_count'=>$suspensions,
        'last_violation'=>$violations[0] ?? null,
        'violations'=>$violations,
        'warnings'=>$warningRows,
        'suspensions'=>$suspensionRows,
    ];
}

/* -------------------------------------------------------------------------
 * Suspensions
 * ---------------------------------------------------------------------- */

function admin_moderation_suspension_filters(array $query): array {
    $state=(string)($query['state'] ?? '');
    if (!in_array($state,['active','expired','lifted'],true)) $state='';
    $category=(string)($query['category'] ?? '');
    if (!isset(community_report_reasons()[$category])) $category='';
    $q=trim((string)($query['q'] ?? ''));
    if (mb_strlen($q)>80) $q=mb_substr($q,0,80);
    [$from,$to,$error]=admin_user_date_bounds((string)($query['from'] ?? ''),(string)($query['to'] ?? ''));
    return ['state'=>$state,'category'=>$category,'q'=>$q,'from'=>$from,'to'=>$to,'error'=>$error,
        'page'=>(int)(filter_var($query['page'] ?? 1,FILTER_VALIDATE_INT) ?: 1)];
}

function admin_moderation_suspensions_list(array $filters): array {
    $now=gmdate('Y-m-d H:i:s');
    $conditions=[];
    $params=[];
    if ($filters['state']==='active') { $conditions[]='s.lifted_at IS NULL AND (s.ends_at IS NULL OR s.ends_at>?)'; $params[]=$now; }
    elseif ($filters['state']==='expired') { $conditions[]='s.lifted_at IS NULL AND s.ends_at IS NOT NULL AND s.ends_at<=?'; $params[]=$now; }
    elseif ($filters['state']==='lifted') { $conditions[]='s.lifted_at IS NOT NULL'; }
    if ($filters['category']!=='') { $conditions[]='s.category=?'; $params[]=$filters['category']; }
    if ($filters['from']!==null) { $conditions[]='s.starts_at>=?'; $params[]=$filters['from']; }
    if ($filters['to']!==null) { $conditions[]='s.starts_at<?'; $params[]=$filters['to']; }
    if ($filters['q']!=='') {
        $like=admin_moderation_like($filters['q']);
        $conditions[]="(COALESCE(u.name,'') LIKE ? ESCAPE '\\' OR COALESCE(u.phone,'') LIKE ? ESCAPE '\\'"
            .(preg_match('/^[0-9]{1,18}$/D',$filters['q']) ? ' OR u.id=?' : '').')';
        $params[]=$like;$params[]=$like;
        if (preg_match('/^[0-9]{1,18}$/D',$filters['q'])) $params[]=(int)$filters['q'];
    }
    $where=$conditions ? ' WHERE '.implode(' AND ',$conditions) : '';
    $base='FROM community_suspensions s LEFT JOIN users u ON u.id=s.user_id';
    $total=(int)q('SELECT COUNT(*) '.$base.$where,$params)->fetchColumn();
    $paging=admin_moderation_page($filters['page'],$total);
    $rows=q('SELECT s.id,s.user_id,s.category,s.reason,s.note,s.starts_at,s.ends_at,s.lifted_at,s.lift_reason,s.created_at,'
        .'COALESCE(NULLIF(u.name,\'\'),\'حساب حذف‌شده\') AS user_name,u.phone,u.profile_image,u.status AS account_status '
        .$base.$where.' ORDER BY s.id DESC LIMIT '.$paging['per_page'].' OFFSET '.$paging['offset'],$params)->fetchAll();
    foreach ($rows as &$row) $row['state']=community_suspension_state($row);
    unset($row);
    return ['rows'=>$rows]+$paging;
}

function admin_moderation_suspension_detail(int $suspensionId): ?array {
    $row=q('SELECT s.*,COALESCE(NULLIF(u.name,\'\'),\'حساب حذف‌شده\') AS user_name,u.phone,u.profile_image,u.status AS account_status '
        .'FROM community_suspensions s LEFT JOIN users u ON u.id=s.user_id WHERE s.id=?',[$suspensionId])->fetch();
    if (!$row) return null;
    $row['state']=community_suspension_state($row);
    $row['history']=q('SELECT id,reason,starts_at,ends_at,lifted_at FROM community_suspensions WHERE user_id=? AND id<>? ORDER BY id DESC LIMIT 10',[(int)$row['user_id'],$suspensionId])->fetchAll();
    return $row;
}

/* -------------------------------------------------------------------------
 * Dashboard
 * ---------------------------------------------------------------------- */

function admin_moderation_stats(array $range): array {
    [$from,$to]=admin_range_bounds($range);
    // Every card follows the one selected range, so the dashboard never mixes
    // a lifetime total with a range total. A backlog older than the range is
    // still reachable from the reports list, which filters by status.
    return [
        'new_reports'=>(int)q("SELECT COUNT(*) FROM community_reports WHERE status='new' AND created_at>=? AND created_at<?",[$from,$to])->fetchColumn(),
        'reviewing'=>(int)q("SELECT COUNT(*) FROM community_reports WHERE status='reviewing' AND created_at>=? AND created_at<?",[$from,$to])->fetchColumn(),
        'decided'=>(int)q("SELECT COUNT(*) FROM community_reports WHERE status IN ('confirmed','rejected') AND decided_at>=? AND decided_at<?",[$from,$to])->fetchColumn(),
        'queued'=>(int)q("SELECT COUNT(*) FROM community_moderation_flags WHERE state='queued' AND created_at>=? AND created_at<?",[$from,$to])->fetchColumn(),
        'suspended'=>(int)q('SELECT COUNT(*) FROM community_suspensions WHERE starts_at>=? AND starts_at<?',[$from,$to])->fetchColumn(),
        'warnings'=>(int)q('SELECT COUNT(*) FROM community_warnings WHERE created_at>=? AND created_at<?',[$from,$to])->fetchColumn(),
    ];
}

/** Daily buckets and the category split, all inside the one selected range. */
function admin_moderation_series(array $range): array {
    [$from,$to]=admin_range_bounds($range);
    $tz=admin_timezone();
    $start=new DateTimeImmutable($range['from_date'].' 00:00:00',$tz);
    $end=new DateTimeImmutable($range['to_date'].' 00:00:00',$tz);
    $labels=[];
    $index=[];
    for ($cursor=$start;$cursor<=$end;$cursor=$cursor->modify('+1 day')) {
        $day=$cursor->format('Y-m-d');
        $index[$day]=count($labels);
        $labels[]=['label'=>fa((int)$cursor->format('j')),'full'=>jdate($day.' 12:00:00')];
    }
    $reports=array_fill(0,count($labels),0);
    $violations=array_fill(0,count($labels),0);
    $suspensions=array_fill(0,count($labels),0);
    $lifts=array_fill(0,count($labels),0);
    foreach (q('SELECT created_at FROM community_reports WHERE created_at>=? AND created_at<?',[$from,$to])->fetchAll() as $row) {
        $day=admin_local_day((string)$row['created_at']);
        if (isset($index[$day])) $reports[$index[$day]]++;
    }
    foreach (q('SELECT created_at FROM community_violations WHERE created_at>=? AND created_at<?',[$from,$to])->fetchAll() as $row) {
        $day=admin_local_day((string)$row['created_at']);
        if (isset($index[$day])) $violations[$index[$day]]++;
    }
    foreach (q('SELECT starts_at FROM community_suspensions WHERE starts_at>=? AND starts_at<?',[$from,$to])->fetchAll() as $row) {
        $day=admin_local_day((string)$row['starts_at']);
        if (isset($index[$day])) $suspensions[$index[$day]]++;
    }
    foreach (q('SELECT lifted_at FROM community_suspensions WHERE lifted_at>=? AND lifted_at<?',[$from,$to])->fetchAll() as $row) {
        $day=admin_local_day((string)$row['lifted_at']);
        if (isset($index[$day])) $lifts[$index[$day]]++;
    }
    $categories=[];
    foreach (q('SELECT category,COUNT(*) AS n FROM community_violations WHERE created_at>=? AND created_at<? GROUP BY category',[$from,$to])->fetchAll() as $row) {
        $categories[(string)$row['category']]=(int)$row['n'];
    }
    return ['labels'=>$labels,'reports'=>$reports,'violations'=>$violations,'suspensions'=>$suspensions,'lifts'=>$lifts,'categories'=>$categories];
}

/* -------------------------------------------------------------------------
 * Presentation helpers shared by the pages
 * ---------------------------------------------------------------------- */

/** The public URL of the reported content, or null when it is no longer visible. */
function admin_moderation_public_href(array $row): ?string {
    if (($row['content_type'] ?? '')==='post') {
        if (($row['post_status'] ?? '')!=='published' || ($row['post_deleted_at'] ?? null)!==null) return null;
        return 'community/post/'.(int)$row['post_id'];
    }
    if (($row['comment_deleted_at'] ?? null)!==null) return null;
    $anchor=($row['comment_parent_id'] ?? null)!==null ? 'cp-reply-' : 'cp-comment-';
    return 'community/post/'.(int)$row['post_id'].'#'.$anchor.(int)$row['content_id'];
}

function admin_moderation_content_summary(array $row,int $limit=70): string {
    $text=(string)($row['content_type']==='post' ? ($row['post_title'] ?? '') : ($row['comment_body'] ?? ''));
    $text=trim(preg_replace('~\s+~u',' ',$text) ?? '');
    return mb_strlen($text)>$limit ? mb_substr($text,0,$limit).'…' : ($text!=='' ? $text : 'محتوای حذف‌شده');
}
