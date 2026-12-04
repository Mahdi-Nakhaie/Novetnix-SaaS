<?php
declare(strict_types=1);

/*
 * Support management for the admin panel.
 *
 * This module is a thin, owner-facing adapter over the support service the
 * product already runs (src/support.php). It does not create a ticket, a
 * message or a status of its own: every read and write goes through
 * ticket_list(), ticket_get(), ticket_message_list(), ticket_message_add(),
 * ticket_set_status() and ticket_attachment_*(), so the student panel and the
 * admin panel can never disagree about a thread.
 *
 * The one difference is identity. The support service calls an administrator a
 * users row with role 'admin'; the panel owner lives in admin_accounts. The
 * actor built here is therefore admin-shaped for authorization, and the owner's
 * own account id travels separately into ticket_message_add() so a reply is
 * recorded against the owner — not against the learner and not against a
 * fabricated user row.
 */

// The support service's authorization shape. id stays 0: the owner has no users
// row, and every admin-side branch keys on the role, not the id.
function admin_support_actor(array $owner): array {
    return ['id'=>0,'name'=>(string)$owner['username'],'role'=>'admin'];
}

function admin_support_filters(array $query): array {
    $status=(string)($query['status'] ?? '');
    if (!support_status_valid($status)) $status='';
    $priority=(string)($query['priority'] ?? '');
    if (!isset(SUPPORT_PRIORITIES[$priority])) $priority='';
    $category=(string)($query['category'] ?? '');
    if (!isset(SUPPORT_CATEGORIES[$category])) $category='';
    $sort=(string)($query['tsort'] ?? 'activity');
    if (!in_array($sort,['activity','created','oldest'],true)) $sort='activity';
    $search=trim((string)($query['q'] ?? ''));
    $search=mb_substr(preg_replace('/\s+/u',' ',$search) ?? '',0,60);
    [$from,$to,$error]=admin_user_date_bounds((string)($query['from'] ?? ''),(string)($query['to'] ?? ''));
    return [
        'q'=>$search,
        'status'=>$status,
        'priority'=>$priority,
        'category'=>$category,
        'sort'=>$sort,
        'from'=>$from,
        'to'=>$to,
        'page'=>max(1,(int)($query['page'] ?? 1)),
        'error'=>$error,
    ];
}

function admin_support_query_state(array $filters): array {
    $state=[];
    if ($filters['q']!=='') $state['q']=$filters['q'];
    if ($filters['status']!=='') $state['status']=$filters['status'];
    if ($filters['priority']!=='') $state['priority']=$filters['priority'];
    if ($filters['category']!=='') $state['category']=$filters['category'];
    if ($filters['from']!==null) $state['from']=admin_local_day($filters['from']);
    if ($filters['to']!==null) $state['to']=admin_local_day(gmdate('Y-m-d H:i:s',strtotime($filters['to'].' UTC')-86400));
    if ($filters['sort']!=='activity') $state['tsort']=$filters['sort'];
    return $state;
}

function admin_support_list(array $owner,array $filters): array {
    $serviceFilters=[
        'status'=>$filters['status'],
        'priority'=>$filters['priority'],
        'category'=>$filters['category'],
        'q'=>$filters['q'],
        'sort'=>$filters['sort'],
    ];
    if ($filters['from']!==null) $serviceFilters['from']=$filters['from'];
    if ($filters['to']!==null) $serviceFilters['to']=$filters['to'];
    return ticket_list(admin_support_actor($owner),$serviceFilters,$filters['page'],SUPPORT_PAGE_DEFAULT);
}

// Every ticket the current filters match, for the CSV download. It uses the
// service's own filter builder, so the file and the queue can never disagree.
function admin_support_export_rows(array $filters,int $limit=5000): array {
    [$whereSql,$whereParams]=ticket_filter_sql([
        'status'=>$filters['status'],
        'priority'=>$filters['priority'],
        'category'=>$filters['category'],
        'q'=>$filters['q'],
        'from'=>$filters['from'] ?? '',
        'to'=>$filters['to'] ?? '',
    ],true,0,'student');
    $orders=[
        'activity'=>'COALESCE(t.last_message_at,t.created_at) DESC, t.id DESC',
        'created'=>'t.created_at DESC, t.id DESC',
        'oldest'=>'t.created_at ASC, t.id ASC',
    ];
    $order=$orders[(string)($filters['sort'] ?? '')] ?? $orders['activity'];
    $rows=q('SELECT t.*,u.name AS owner_name,u.phone AS owner_phone,'
        .'(SELECT COUNT(*) FROM ticket_replies r WHERE r.ticket_id=t.id AND r.sender_type=? AND r.read_at IS NULL) AS unread_count'
        .' FROM tickets t INNER JOIN users u ON u.id=t.user_id'.$whereSql
        .' ORDER BY '.$order.' LIMIT '.max(1,min(5000,$limit)),
        array_merge(['student'],$whereParams))->fetchAll();
    return array_map(static fn(array $row): array => ticket_payload($row,true),$rows);
}

// The numbers at the top of the page. Every one is a COUNT over the tickets
// table at this moment; nothing is derived from a cached or seeded value. A
// status the product never produces simply stays at zero.
function admin_support_counts(): array {
    $now=admin_utc_now();
    // "Today" is the owner's day, resolved in Tehran and converted once, the
    // same way every other panel range is.
    $todayStart=(new DateTimeImmutable(admin_local_day($now).' 00:00:00',admin_timezone()))
        ->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    $byStatus=array_fill_keys(SUPPORT_TICKET_STATUSES,0);
    foreach (q('SELECT status,COUNT(*) AS total FROM tickets GROUP BY status')->fetchAll() as $row) {
        $status=(string)$row['status'];
        if (isset($byStatus[$status])) $byStatus[$status]=(int)$row['total'];
    }
    $total=array_sum($byStatus);
    $unread=(int)q("SELECT COUNT(*) FROM ticket_replies r INNER JOIN tickets t ON t.id=r.ticket_id WHERE r.sender_type='student' AND r.read_at IS NULL")->fetchColumn();
    $today=(int)q('SELECT COUNT(*) FROM tickets WHERE created_at>=?',[$todayStart])->fetchColumn();
    return [
        'total'=>$total,
        'open'=>$total-$byStatus['closed'],
        'awaiting_support'=>$byStatus['awaiting_support']+$byStatus['open'],
        'awaiting_user'=>$byStatus['awaiting_user']+$byStatus['answered'],
        'closed'=>$byStatus['closed'],
        'new_today'=>$today,
        'unread_messages'=>$unread,
        'by_status'=>$byStatus,
    ];
}

function admin_support_detail(array $owner,string $publicId): ?array {
    if (!support_public_id_valid($publicId)) return null;
    $actor=admin_support_actor($owner);
    try {
        $ticket=ticket_get($actor,$publicId);
        $thread=ticket_message_list($actor,$publicId,null,SUPPORT_MESSAGE_PAGE_MAX);
        $attachments=ticket_attachment_list($actor,$publicId);
    } catch (TicketError $e) {
        if ($e->status===404) return null;
        throw $e;
    }
    $ownerId=(int)q('SELECT user_id FROM tickets WHERE public_id=?',[$publicId])->fetchColumn();
    return [
        'ticket'=>$ticket,
        'messages'=>$thread['items'],
        'attachments'=>$attachments,
        'owner_id'=>$ownerId,
        'statuses'=>admin_support_status_options(),
    ];
}

// The statuses an owner may move a ticket to from here, with the product's own
// labels. The list is the service's list, not a second one.
function admin_support_status_options(): array {
    $options=[];
    foreach (SUPPORT_TICKET_STATUSES as $status) $options[$status]=support_status_label($status);
    return $options;
}

// One reply from the panel. The message text, length and rate rules are the
// service's; this wrapper adds the owner's identity and the audit row.
function admin_support_reply(array $owner,string $publicId,string $message,string $requestKey): array {
    $actor=admin_support_actor($owner);
    try {
        $result=ticket_message_add($actor,$publicId,$message,$requestKey!=='' ? $requestKey : null,(int)$owner['id']);
    } catch (TicketError $e) {
        return ['ok'=>false,'code'=>$e->errorCode,'error'=>$e->getMessage(),'fields'=>$e->fields];
    }
    if (!$result['deduplicated']) {
        admin_audit('admin.support.reply','success',(int)$owner['id'],[
            'ticket'=>$publicId,
            'message_id'=>(int)$result['message']['id'],
        ]);
    }
    return ['ok'=>true,'deduplicated'=>(bool)$result['deduplicated'],'message'=>$result['message'],'ticket'=>$result['ticket']];
}

// A status change with a reason. The transition rules stay in
// ticket_status_transition_allowed(); this wrapper refuses an unknown target,
// records the reason and the actor, and lets the service notify the student.
function admin_support_set_status(array $owner,string $publicId,string $target,string $reason): array {
    if (!support_status_valid($target)) return ['ok'=>false,'code'=>'invalid_status','error'=>'وضعیت انتخاب‌شده معتبر نیست.'];
    $reason=trim($reason);
    if (mb_strlen($reason)>300) return ['ok'=>false,'code'=>'invalid_reason','error'=>'توضیح تغییر وضعیت حداکثر ۳۰۰ نویسه است.'];
    $actor=admin_support_actor($owner);
    try {
        $before=ticket_get($actor,$publicId);
        $result=ticket_set_status($actor,$publicId,$target);
    } catch (TicketError $e) {
        return ['ok'=>false,'code'=>$e->errorCode,'error'=>$e->getMessage()];
    }
    if ($result['changed']) {
        admin_audit('admin.support.status','success',(int)$owner['id'],[
            'ticket'=>$publicId,
            'from'=>(string)$before['status'],
            'to'=>$target,
            'reason'=>$reason,
        ]);
    }
    return ['ok'=>true,'changed'=>(bool)$result['changed'],'ticket'=>$result['ticket']];
}

// Marks the learner's messages read, so the queue's unread counter reflects what
// the owner has actually looked at. It is the service's own read event, so an
// answered ticket still moves to awaiting_user exactly as it does for a student.
function admin_support_mark_read(array $owner,string $publicId): array {
    try {
        return ticket_message_mark_read(admin_support_actor($owner),$publicId);
    } catch (TicketError $e) {
        return ['marked'=>0,'status'=>null];
    }
}

function admin_support_attachment_open(array $owner,int $attachmentId): array {
    return ticket_attachment_open(admin_support_actor($owner),$attachmentId);
}
