<?php
declare(strict_types=1);

/*
 * Direct messages, read from the owner's side.
 *
 * The learner panel writes direct_messages and message_requests; this module
 * only reads them. It never sends, edits or deletes a message, and it never
 * changes a read flag on a learner's behalf. The one write the owner can do from
 * here is the existing suspension, which lives in admin_users.php.
 *
 * Search uses INSTR() rather than LIKE so a message that contains % or _ is
 * searched literally, and the same WHERE builder feeds the page and the CSV, so
 * the file always matches the list on screen.
 */

const ADMIN_MESSAGES_PAGE_SIZE = 40;
const ADMIN_MESSAGES_THREAD_LIMIT = 300;

function admin_messages_filters(array $query): array {
    $search=trim((string)($query['q'] ?? ''));
    $search=mb_substr(preg_replace('/\s+/u',' ',$search) ?? '',0,60);
    $state=(string)($query['state'] ?? '');
    if (!in_array($state,['unread','read'],true)) $state='';
    $userId=max(0,(int)($query['user'] ?? 0));
    [$from,$to,$error]=admin_user_date_bounds((string)($query['from'] ?? ''),(string)($query['to'] ?? ''));
    return [
        'q'=>$search,
        'state'=>$state,
        'user'=>$userId,
        'from'=>$from,
        'to'=>$to,
        'page'=>max(1,(int)($query['page'] ?? 1)),
        'error'=>$error,
    ];
}

// The query state a link has to carry so filters survive pagination.
function admin_messages_query_state(array $filters): array {
    $state=[];
    if ($filters['q']!=='') $state['q']=$filters['q'];
    if ($filters['state']!=='') $state['state']=$filters['state'];
    if ($filters['user']>0) $state['user']=$filters['user'];
    if ($filters['from']!==null) $state['from']=admin_local_day($filters['from']);
    if ($filters['to']!==null) $state['to']=admin_local_day(gmdate('Y-m-d H:i:s',strtotime($filters['to'].' UTC')-86400));
    return $state;
}

function admin_messages_where(array $filters): array {
    $where=[];
    $params=[];
    if ($filters['q']!=='') {
        $where[]='(INSTR(dm.body, ?) > 0 OR INSTR(s.name, ?) > 0 OR INSTR(r.name, ?) > 0 OR INSTR(s.phone, ?) > 0 OR INSTR(r.phone, ?) > 0)';
        for ($i=0;$i<5;$i++) $params[]=$filters['q'];
    }
    if ($filters['state']==='unread') $where[]='dm.read_at IS NULL';
    if ($filters['state']==='read') $where[]='dm.read_at IS NOT NULL';
    if ($filters['user']>0) {
        $where[]='(dm.sender_id=? OR dm.recipient_id=?)';
        $params[]=$filters['user'];
        $params[]=$filters['user'];
    }
    if ($filters['from']!==null) { $where[]='dm.created_at>=?'; $params[]=$filters['from']; }
    if ($filters['to']!==null) { $where[]='dm.created_at<?'; $params[]=$filters['to']; }
    return [$where,$params];
}

function admin_messages_join(): string {
    return ' FROM direct_messages dm INNER JOIN users s ON s.id=dm.sender_id INNER JOIN users r ON r.id=dm.recipient_id';
}

function admin_messages_list(array $filters): array {
    [$where,$params]=admin_messages_where($filters);
    $whereSql=$where ? ' WHERE '.implode(' AND ',$where) : '';
    $base=admin_messages_join().$whereSql;
    $total=(int)q('SELECT COUNT(*)'.$base,$params)->fetchColumn();
    $pages=max(1,(int)ceil($total/ADMIN_MESSAGES_PAGE_SIZE));
    $page=min($filters['page'],$pages);
    $offset=($page-1)*ADMIN_MESSAGES_PAGE_SIZE;
    $rows=q('SELECT dm.id,dm.sender_id,dm.recipient_id,dm.body,dm.created_at,dm.read_at,'
        .'s.name AS sender_name,s.phone AS sender_phone,s.status AS sender_status,s.role AS sender_role,'
        .'r.name AS recipient_name,r.phone AS recipient_phone,r.status AS recipient_status,r.role AS recipient_role'
        .$base.' ORDER BY dm.id DESC LIMIT '.ADMIN_MESSAGES_PAGE_SIZE.' OFFSET '.$offset,$params)->fetchAll();
    return ['rows'=>$rows,'total'=>$total,'page'=>$page,'pages'=>$pages,'per_page'=>ADMIN_MESSAGES_PAGE_SIZE];
}

// Every message the current filters match, for the CSV download.
function admin_messages_export_rows(array $filters,?int $limit=null): array {
    $limit=max(1,min(ADMIN_EXPORT_ROW_LIMIT,(int)($limit ?? ADMIN_EXPORT_ROW_LIMIT)));
    [$where,$params]=admin_messages_where($filters);
    $whereSql=$where ? ' WHERE '.implode(' AND ',$where) : '';
    return q('SELECT dm.id,dm.sender_id,dm.recipient_id,dm.body,dm.created_at,dm.read_at,'
        .'s.name AS sender_name,s.phone AS sender_phone,r.name AS recipient_name,r.phone AS recipient_phone'
        .admin_messages_join().$whereSql
        .' ORDER BY dm.id DESC LIMIT '.$limit,$params)->fetchAll();
}

function admin_messages_counts(): array {
    $total=(int)q('SELECT COUNT(*) FROM direct_messages')->fetchColumn();
    $unread=(int)q('SELECT COUNT(*) FROM direct_messages WHERE read_at IS NULL')->fetchColumn();
    $threads=(int)q('SELECT COUNT(*) FROM (SELECT CASE WHEN sender_id<recipient_id THEN sender_id ELSE recipient_id END AS a,'
        .' CASE WHEN sender_id<recipient_id THEN recipient_id ELSE sender_id END AS b'
        .' FROM direct_messages GROUP BY a,b) t')->fetchColumn();
    return ['total'=>$total,'unread'=>$unread,'threads'=>$threads];
}

// The whole conversation between two accounts, oldest first. A long thread is
// cut at the recent end so the page stays usable; the cut is reported.
function admin_messages_thread(int $a,int $b): array {
    $rows=q('SELECT dm.id,dm.sender_id,dm.recipient_id,dm.body,dm.created_at,dm.read_at'
        .' FROM direct_messages dm WHERE (dm.sender_id=? AND dm.recipient_id=?) OR (dm.sender_id=? AND dm.recipient_id=?)'
        .' ORDER BY dm.id ASC LIMIT '.(ADMIN_MESSAGES_THREAD_LIMIT+1),[$a,$b,$b,$a])->fetchAll();
    $truncated=count($rows)>ADMIN_MESSAGES_THREAD_LIMIT;
    if ($truncated) $rows=array_slice($rows,-ADMIN_MESSAGES_THREAD_LIMIT);
    return ['rows'=>$rows,'truncated'=>$truncated];
}

function admin_message_user(int $id): ?array {
    $row=q('SELECT id,name,phone,role,status,created_at FROM users WHERE id=?',[$id])->fetch();
    return $row===false ? null : $row;
}
