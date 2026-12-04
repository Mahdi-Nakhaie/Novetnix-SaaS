<?php
declare(strict_types=1);

/*
 * CSV downloads for the panel's tables.
 *
 * One route, one dispatcher and one writer: every list that can be filtered
 * exports exactly the rows the owner is looking at, because the export calls the
 * same filter parser and the same WHERE builder as the page. The file is written
 * with the finance module's cell escaping, so a value that starts with =, +, -
 * or @ can never execute as a formula in a spreadsheet.
 *
 * Nothing here changes state: an export is a read with a Content-Disposition.
 */

const ADMIN_EXPORT_ROW_LIMIT = 5000;

// The tables that offer a download, and the file each one produces.
function admin_export_kinds(): array {
    return [
        'users'=>'کاربران',
        'account'=>'اطلاعات حساب',
        'user-activity'=>'فعالیت کاربر',
        'user-courses'=>'پیشرفت دوره‌های کاربر',
        'user-account'=>'اطلاعات حساب کاربر',
        'user-subscription'=>'اشتراک کاربر',
        'order'=>'اطلاعات سفارش',
        'order-items'=>'اقلام سفارش',
        'subscription'=>'اطلاعات اشتراک',
        'subscription-history'=>'تاریخچهٔ اشتراک‌های کاربر',
        'ticket'=>'اطلاعات تیکت',
        'sessions'=>'نشست‌های فعال',
        'support'=>'تیکت‌های پشتیبانی',
        'messages'=>'پیام‌های کاربران',
        'audit'=>'رویدادهای پنل',
        'analytics'=>'مقایسهٔ شاخص‌ها',
        'cohort'=>'نقشهٔ ماندگاری',
        'transactions'=>'تراکنش‌ها',
        'subscriptions'=>'اشتراک‌ها',
        'revenue'=>'درآمد روزانه',
    ];
}

function admin_export_dispatch(string $what,array $query,array $owner): void {
    // The finance tables already have their own exporter; routing through it
    // keeps one implementation of the money columns.
    if (in_array($what,['transactions','subscriptions','revenue'],true)) {
        finance_export($what,$query);
        return;
    }
    $data=match ($what) {
        'users'=>admin_export_users($query),
        'account'=>admin_export_account($owner),
        'user-activity'=>admin_export_user_activity($query),
        'user-courses'=>admin_export_user_courses($query),
        'user-account'=>admin_export_user_account($query),
        'user-subscription'=>admin_export_user_subscription($query),
        'order'=>admin_export_order($query),
        'order-items'=>admin_export_order_items($query),
        'subscription'=>admin_export_subscription($query),
        'subscription-history'=>admin_export_subscription_history($query),
        'ticket'=>admin_export_ticket($query,$owner),
        'sessions'=>admin_export_sessions($owner),
        'support'=>admin_export_support($query),
        'messages'=>admin_export_messages($query),
        'audit'=>admin_export_audit($query),
        'analytics'=>admin_export_analytics($query),
        'cohort'=>admin_export_cohort($query),
        default=>throw new RuntimeException('Unknown export.'),
    };
    admin_csv_send($data);
}

// The bytes of the file. The BOM makes Excel read the Persian text as UTF-8
// instead of guessing a legacy code page.
function admin_csv_send(array $data): void {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="'.$data['filename'].'"');
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');
    echo "\xEF\xBB\xBF";
    echo finance_csv_line($data['header']);
    foreach ($data['rows'] as $row) echo finance_csv_line($row);
}

// A stored UTC timestamp written as the Jalali date the owner reads, with the
// Gregorian value beside it so the file stays unambiguous outside the panel.
function admin_export_date(mixed $utc): string {
    $value=trim((string)$utc);
    if ($value==='') return '';
    $timestamp=strtotime($value.' UTC');
    if ($timestamp===false) return $value;
    return jdate(gmdate('Y-m-d',$timestamp).' 12:00:00');
}

/* -------------------------------------------------------------------------
 * Tables
 * ---------------------------------------------------------------------- */

function admin_export_account(array $owner): array {
    $body=[
        ['نام کاربری',(string)$owner['username']],
        ['نقش','مالک پلتفرم'],
        ['وضعیت حساب','فعال'],
        ['شماره موبایل',admin_phone_masked((string)$owner['phone'])],
        ['تاریخ ساخت حساب',admin_export_date(gmdate('Y-m-d H:i:s',(int)$owner['created_at']))],
    ];
    return ['filename'=>'noventix-account.csv','header'=>['ویژگی','مقدار'],'rows'=>$body];
}

function admin_export_users(array $query): array {
    $filters=admin_user_filters($query);
    [$where,$params]=admin_user_where($filters);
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
        .' LIMIT '.ADMIN_EXPORT_ROW_LIMIT;
    $rows=q($sql,array_merge(['user_logged_in','completed'],$params))->fetchAll();
    $body=[];
    foreach ($rows as $row) {
        $status=admin_user_status_label((string)$row['status']);
        $body[]=[
            (int)$row['id'],
            admin_user_display_name((string)$row['name'],(string)$row['phone']),
            (string)$row['phone'],
            $status['label'],
            (string)$row['role'],
            $row['phone_verified_at']!==null ? 'بله' : 'خیر',
            admin_export_date($row['created_at']),
            admin_export_date($row['last_login'] ?? null),
            admin_export_date($row['last_activity'] ?? null),
            (int)($row['courses_started'] ?? 0),
            (int)($row['lessons_completed'] ?? 0),
            (string)($row['suspended_reason'] ?? ''),
        ];
    }
    return [
        'filename'=>'noventix-users.csv',
        'header'=>['شناسه','نام','موبایل','وضعیت','نقش','تأیید موبایل','ثبت‌نام','آخرین ورود','آخرین فعالیت','دوره‌های شروع‌شده','درس‌های تکمیل‌شده','دلیل تعلیق'],
        'rows'=>$body,
    ];
}

function admin_export_user_activity(array $query): array {
    $userId=(int)($query['id'] ?? 0);
    $kind=(string)($query['kind'] ?? '');
    if (!in_array($kind,['','login','learning'],true)) $kind='';
    $conditions=['user_id = ?'];
    $params=[$userId];
    if ($kind==='login') { $conditions[]='event_name = ?'; $params[]='user_logged_in'; }
    elseif ($kind==='learning') {
        $conditions[]='event_name IN (?,?,?,?)';
        $params=array_merge($params,['lesson_started','lesson_completed','course_started','project_completed']);
    }
    $rows=q('SELECT event_name,created_at FROM activities WHERE '.implode(' AND ',$conditions)
        .' ORDER BY created_at DESC, id DESC LIMIT '.ADMIN_EXPORT_ROW_LIMIT,$params)->fetchAll();
    $body=[];
    foreach ($rows as $row) {
        $label=admin_user_event_label((string)$row['event_name']);
        $body[]=[(string)$row['event_name'],$label[0],admin_export_date($row['created_at'])];
    }
    return ['filename'=>'noventix-user-'.$userId.'-activity.csv','header'=>['رویداد','برچسب','زمان'],'rows'=>$body];
}

function admin_export_user_courses(array $query): array {
    $userId=(int)($query['id'] ?? 0);
    $progress=admin_user_progress($userId);
    $body=[];
    foreach ($progress['courses'] as $course) {
        $body[]=[
            (string)$course['title'],
            (int)$course['lessons_completed'],
            (int)$course['lessons_total'],
            (float)$course['percent'],
            admin_export_date($course['last_seen']),
        ];
    }
    return ['filename'=>'noventix-user-'.$userId.'-courses.csv','header'=>['دوره','درس‌های تکمیل‌شده','کل درس‌ها','درصد','آخرین مشاهده'],'rows'=>$body];
}

function admin_export_order_items(array $query): array {
    $orderId=(int)($query['id'] ?? 0);
    $detail=finance_order_detail($orderId);
    if ($detail===null) return ['filename'=>'noventix-order-'.$orderId.'.csv','header'=>['قلم','شناسه','نوع','مبلغ (تومان)'],'rows'=>[]];
    $body=[];
    foreach ($detail['items'] as $item) {
        $body[]=[(string)$item['title'],(string)$item['slug'],$item['type']==='plan'?'اشتراک':'دوره',(int)$item['price']];
    }
    return ['filename'=>'noventix-order-'.$orderId.'-items.csv','header'=>['قلم','شناسه','نوع','مبلغ (تومان)'],'rows'=>$body];
}

function admin_export_subscription_history(array $query): array {
    $subscriptionId=(int)($query['id'] ?? 0);
    $detail=finance_subscription_detail($subscriptionId);
    $body=[];
    if ($detail!==null) {
        foreach ($detail['history'] as $row) {
            $body[]=[
                (int)$row['id'],
                (string)$row['plan'],
                finance_subscription_state($row)['label'],
                admin_export_date($row['starts_at']),
                admin_export_date($row['expires_at']),
            ];
        }
    }
    return ['filename'=>'noventix-subscription-'.$subscriptionId.'-history.csv','header'=>['شناسه','پلن','وضعیت','شروع','پایان'],'rows'=>$body];
}

function admin_export_user_account(array $query): array {
    $userId=(int)($query['id'] ?? 0);
    $detail=admin_user_detail($userId);
    $rows=[];
    if ($detail!==null) {
        $user=$detail['user'];
        $rows=[
            ['نام و نام خانوادگی',admin_user_display_name((string)$user['name'],(string)$user['phone'])],
            ['شماره موبایل',(string)$user['phone']],
            ['شناسه کاربری',(string)$user['id']],
            ['تاریخ ثبت‌نام',admin_export_date($user['created_at'])],
            ['وضعیت حساب',admin_user_status_label((string)$user['status'])['label']],
            ['تأیید موبایل',$user['phone_verified_at']!==null ? 'بله' : 'خیر'],
            ['آخرین ورود',admin_export_date($detail['last_login'])],
            ['آخرین فعالیت',admin_export_date($detail['last_activity'])],
            ['دلیل تعلیق',(string)($user['suspended_reason'] ?? '')],
        ];
    }
    return ['filename'=>'noventix-user-'.$userId.'-account.csv','header'=>['ویژگی','مقدار'],'rows'=>$rows];
}

function admin_export_user_subscription(array $query): array {
    $userId=(int)($query['id'] ?? 0);
    $subscription=admin_user_subscription($userId);
    $rows=[];
    if ($subscription!==null) {
        $rows=[
            ['پلن',(string)$subscription['plan']],
            ['وضعیت',$subscription['active'] ? 'فعال' : 'غیرفعال'],
            ['شروع',admin_export_date($subscription['starts_at'])],
            ['پایان',admin_export_date($subscription['expires_at'])],
        ];
    }
    return ['filename'=>'noventix-user-'.$userId.'-subscription.csv','header'=>['ویژگی','مقدار'],'rows'=>$rows];
}

function admin_export_order(array $query): array {
    $orderId=(int)($query['id'] ?? 0);
    $detail=finance_order_detail($orderId);
    $rows=[];
    if ($detail!==null) {
        $order=$detail['order'];
        $rows=[
            ['شناسه سفارش',(string)$order['id']],
            ['کاربر',admin_user_display_name((string)($order['name'] ?? ''),(string)($order['phone'] ?? ''))],
            ['شماره موبایل',(string)($order['phone'] ?? '')],
            ['نوع خرید',$detail['kind']['label']],
            ['مبلغ (تومان)',(string)$detail['split']['total']],
            ['درگاه',$detail['gateway']['label']],
            ['وضعیت',$detail['status'][0]],
            ['تاریخ ایجاد',admin_export_date($order['created_at'])],
            ['تاریخ پرداخت',admin_export_date($order['paid_at'])],
            ['شماره پیگیری',(string)($order['ref_id'] ?? '')],
        ];
    }
    return ['filename'=>'noventix-order-'.$orderId.'.csv','header'=>['ویژگی','مقدار'],'rows'=>$rows];
}

function admin_export_subscription(array $query): array {
    $subscriptionId=(int)($query['id'] ?? 0);
    $detail=finance_subscription_detail($subscriptionId);
    $rows=[];
    if ($detail!==null) {
        $subscription=$detail['subscription'];
        $rows=[
            ['شناسه اشتراک',(string)$subscription['id']],
            ['کاربر',admin_user_display_name((string)($subscription['name'] ?? ''),(string)($subscription['phone'] ?? ''))],
            ['شماره موبایل',(string)($subscription['phone'] ?? '')],
            ['پلن',(string)$subscription['plan']],
            ['وضعیت',$detail['state']['label']],
            ['تاریخ شروع',admin_export_date($subscription['starts_at'])],
            ['تاریخ پایان',admin_export_date($subscription['expires_at'])],
            ['مبلغ پرداخت‌شده (تومان)',$detail['paid']!==null ? (string)$detail['paid'] : ''],
        ];
    }
    return ['filename'=>'noventix-subscription-'.$subscriptionId.'.csv','header'=>['ویژگی','مقدار'],'rows'=>$rows];
}

function admin_export_ticket(array $query,array $owner): array {
    $publicId=(string)($query['id'] ?? '');
    $detail=admin_support_detail($owner,$publicId);
    $rows=[];
    if ($detail!==null) {
        $ticket=$detail['ticket'];
        $rows=[
            ['شناسه تیکت',(string)$ticket['public_id']],
            ['موضوع',(string)$ticket['subject']],
            ['وضعیت',(string)$ticket['status_label']],
            ['اولویت',(string)$ticket['priority_label']],
            ['دسته',(string)$ticket['category_label']],
            ['کاربر',(string)($ticket['owner']['name'] ?? '')],
            ['شماره موبایل',(string)($ticket['owner']['phone'] ?? '')],
            ['تاریخ ایجاد',admin_export_date($ticket['created_at'])],
            ['آخرین فعالیت',admin_export_date(($ticket['last_message_at'] ?? '')!=='' ? $ticket['last_message_at'] : $ticket['created_at'])],
        ];
    }
    return ['filename'=>'noventix-ticket-'.$publicId.'.csv','header'=>['ویژگی','مقدار'],'rows'=>$rows];
}

function admin_export_sessions(array $owner): array {
    $body=[];
    $current=(int)($owner['session_id'] ?? 0);
    foreach (admin_active_sessions((int)$owner['id']) as $session) {
        $body[]=[
            (int)$session['id'],
            (int)$session['id']===$current ? 'بله' : 'خیر',
            admin_export_date(gmdate('Y-m-d H:i:s',(int)$session['created_at'])),
            admin_export_date(gmdate('Y-m-d H:i:s',(int)$session['last_seen_at'])),
            admin_export_date(gmdate('Y-m-d H:i:s',(int)$session['expires_at'])),
        ];
    }
    return ['filename'=>'noventix-admin-sessions.csv','header'=>['شناسه','این مرورگر','شروع','آخرین فعالیت','انقضا'],'rows'=>$body];
}

function admin_export_support(array $query): array {
    $filters=admin_support_filters($query);
    $body=[];
    foreach (admin_support_export_rows($filters) as $ticket) {
        $body[]=[
            (string)$ticket['public_id'],
            (string)$ticket['subject'],
            (string)($ticket['owner']['name'] ?? ''),
            (string)($ticket['owner']['phone'] ?? ''),
            (string)$ticket['category_label'],
            (string)$ticket['priority_label'],
            (string)$ticket['status_label'],
            admin_export_date($ticket['created_at']),
            admin_export_date(($ticket['last_message_at'] ?? '')!=='' ? $ticket['last_message_at'] : $ticket['created_at']),
            (int)($ticket['unread_count'] ?? 0),
        ];
    }
    return [
        'filename'=>'noventix-support-tickets.csv',
        'header'=>['شناسه','موضوع','کاربر','موبایل','دسته','اولویت','وضعیت','ثبت','آخرین فعالیت','خوانده‌نشده'],
        'rows'=>$body,
    ];
}

function admin_export_messages(array $query): array {
    $filters=admin_messages_filters($query);
    $body=[];
    foreach (admin_messages_export_rows($filters) as $message) {
        $body[]=[
            (int)$message['id'],
            (string)$message['sender_name'],
            (string)$message['sender_phone'],
            (string)$message['recipient_name'],
            (string)$message['recipient_phone'],
            (string)$message['body'],
            admin_export_date($message['created_at']),
            $message['read_at']===null ? 'خوانده‌نشده' : 'خوانده‌شده',
        ];
    }
    return [
        'filename'=>'noventix-messages.csv',
        'header'=>['شناسه پیام','فرستنده','موبایل فرستنده','گیرنده','موبایل گیرنده','متن پیام','زمان ارسال','وضعیت خواندن'],
        'rows'=>$body,
    ];
}

function admin_export_audit(array $query): array {
    $outcome=(string)($query['aoutcome'] ?? '');
    if (!in_array($outcome,['success','failure','denied'],true)) $outcome='';
    $search=trim((string)($query['aq'] ?? ''));
    $sort=(string)($query['asort'] ?? 'desc')==='asc' ? 'ASC' : 'DESC';
    $where=[];
    $params=[];
    if ($outcome!=='') { $where[]='outcome=?'; $params[]=$outcome; }
    if ($search!=='') { $where[]='INSTR(event, ?) > 0'; $params[]=mb_substr($search,0,40); }
    $rows=q('SELECT event,outcome,created_at FROM admin_audit_log'
        .($where ? ' WHERE '.implode(' AND ',$where) : '')
        .' ORDER BY id '.$sort.' LIMIT '.ADMIN_EXPORT_ROW_LIMIT,$params)->fetchAll();
    $body=[];
    foreach ($rows as $row) {
        $label=admin_audit_event_label((string)$row['event'],(string)$row['outcome']);
        $body[]=[
            (string)$row['event'],
            $label['label'],
            ['success'=>'موفق','failure'=>'ناموفق','denied'=>'رد شده'][(string)$row['outcome']] ?? (string)$row['outcome'],
            admin_export_date(gmdate('Y-m-d H:i:s',(int)$row['created_at'])),
        ];
    }
    return ['filename'=>'noventix-panel-events.csv','header'=>['رویداد','برچسب','نتیجه','زمان'],'rows'=>$body];
}

function admin_export_analytics(array $query): array {
    $range=admin_range_parse($query);
    $payload=analytics_payload($range);
    $body=[];
    foreach ($payload['comparison']['rows'] as $row) {
        $body[]=[
            (string)$row['label'],
            $row['current']===null ? '' : $row['current'],
            $row['previous']===null ? '' : $row['previous'],
            analytics_change_label($row['change']),
        ];
    }
    return [
        'filename'=>'noventix-analytics-'.$range['from_date'].'-'.$range['to_date'].'.csv',
        'header'=>['شاخص','بازهٔ جاری','دورهٔ قبل','تغییر'],
        'rows'=>$body,
    ];
}

// The heatmap as a matrix: one row per cohort, one column per retention period.
function admin_export_cohort(array $query): array {
    $options=analytics_cohort_options($query);
    $payload=analytics_cohort_payload($options);
    $header=['Cohort','اندازه'];
    foreach ($payload['columns'] as $column) $header[]=(string)$column['label'];
    $body=[];
    foreach ($payload['rows'] as $row) {
        $line=[(string)$row['label'],(int)$row['size']];
        foreach ($row['cells'] as $cell) {
            $line[]=$cell['complete']===true && $cell['percent']!==null ? (string)$cell['percent'] : '';
        }
        $body[]=$line;
    }
    return [
        'filename'=>'noventix-cohort-'.$options['granularity'].'-'.$options['from_date'].'-'.$options['to_date'].'.csv',
        'header'=>$header,
        'rows'=>$body,
    ];
}
