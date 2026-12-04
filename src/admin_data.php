<?php
declare(strict_types=1);

/*
 * Data services for the admin panel.
 *
 * The dashboard reads only from tables the product already writes. Nothing here
 * invents a number: a metric with no rows in the selected range is a real zero,
 * and a ratio whose denominator is zero is returned as unavailable so the view
 * can print a dash instead of a made-up percentage.
 *
 * Every timestamp in the database is UTC; the owner reads the panel in Tehran
 * time. The range is therefore resolved in Tehran first (the day the owner
 * picked), and only the resulting instants are converted back to UTC for the
 * queries, so "today" means the owner's today.
 */

function admin_timezone(): DateTimeZone {
    static $tz;
    return $tz ??= new DateTimeZone('Asia/Tehran');
}

function admin_utc_now(): string {
    return gmdate('Y-m-d H:i:s');
}

// The local calendar day a stored UTC timestamp falls on.
function admin_local_day(string $utc): string {
    $parsed=new DateTimeImmutable($utc,new DateTimeZone('UTC'));
    return $parsed->setTimezone(admin_timezone())->format('Y-m-d');
}

function admin_range_presets(): array {
    return [
        'today'=>'امروز',
        'yesterday'=>'دیروز',
        '7d'=>'۷ روز گذشته',
        '30d'=>'۳۰ روز گذشته',
        '90d'=>'۹۰ روز گذشته',
        'this_month'=>'این ماه',
        'last_month'=>'ماه گذشته',
    ];
}

// Resolves ?range=today|7d|30d|90d or ?range=custom&from=Y-m-d&to=Y-m-d.
// Returns the same shape for every case, with 'error' set when a custom range
// was rejected; the caller then keeps the default range and shows the message.
function admin_range_parse(array $query): array {
    $presets=admin_range_presets();
    $key=(string)($query['range'] ?? '7d');
    $tz=admin_timezone();
    $today=new DateTimeImmutable('today',$tz);
    $from=$today;
    $to=$today;
    $error=null;
    $requested=$key;

    if ($key==='custom') {
        $fromRaw=latin_digits(trim((string)($query['from'] ?? '')));
        $toRaw=latin_digits(trim((string)($query['to'] ?? '')));
        $fromParsed=DateTimeImmutable::createFromFormat('!Y-m-d',$fromRaw,$tz);
        $toParsed=DateTimeImmutable::createFromFormat('!Y-m-d',$toRaw,$tz);
        if (!$fromParsed || !$toParsed || $fromParsed->format('Y-m-d')!==$fromRaw || $toParsed->format('Y-m-d')!==$toRaw) {
            $error='تاریخ شروع و پایان را به‌شکل ۱۴۰۵/۰۹/۱۳ یا 2026-12-04 وارد کنید.';
        } elseif ($fromParsed>$toParsed) {
            $error='تاریخ شروع نباید بعد از تاریخ پایان باشد.';
        } elseif ((int)$fromParsed->diff($toParsed)->days>365) {
            $error='بازهٔ زمانی حداکثر یک سال (۳۶۵ روز) است.';
        } else {
            $from=$fromParsed;
            $to=$toParsed;
            if ($to>$today) $to=$today;
        }
    } elseif (!isset($presets[$key])) {
        $key='7d';
    }

    if ($error===null && $key!=='custom') {
        if ($key==='this_month') {
            $from=$today->modify('first day of this month');
            $to=$today;
        } elseif ($key==='last_month') {
            $from=$today->modify('first day of last month');
            $to=$from->modify('last day of this month');
        } else {
            $days=['today'=>1,'yesterday'=>1,'7d'=>7,'30d'=>30,'90d'=>90][$key];
            $to=$key==='yesterday' ? $today->modify('-1 day') : $today;
            $from=$days===1 ? $to : $to->modify('-'.($days-1).' days');
        }
    }
    if ($error!==null) {
        // A rejected custom range still has to render a page; it falls back to
        // the default range and the toolbar explains what was wrong.
        $key='7d';
        $from=$today->modify('-6 days');
        $to=$today;
    }

    $fromTs=$from->getTimestamp();
    $toTs=min(time(),$to->modify('+1 day')->getTimestamp());
    $label=$key==='custom'
        ? 'از '.jdate($from->format('Y-m-d').' 12:00:00').' تا '.jdate($to->format('Y-m-d').' 12:00:00')
        : $presets[$key];
    return [
        'key'=>$key,
        'requested'=>$requested,
        'label'=>$label,
        'from_date'=>$from->format('Y-m-d'),
        'to_date'=>$to->format('Y-m-d'),
        'from_ts'=>$fromTs,
        'to_ts'=>$toTs,
        'error'=>$error,
    ];
}

// Inclusive UTC bounds of the selected range, as the strings the tables store.
function admin_range_bounds(array $range): array {
    return [gmdate('Y-m-d H:i:s',$range['from_ts']),gmdate('Y-m-d H:i:s',$range['to_ts'])];
}

function admin_dashboard_metrics(array $range): array {
    [$from,$to]=admin_range_bounds($range);
    $now=admin_utc_now();

    $totalUsers=(int)q('SELECT COUNT(*) FROM users')->fetchColumn();
    $newUsers=(int)q('SELECT COUNT(*) FROM users WHERE created_at>=? AND created_at<?',[$from,$to])->fetchColumn();
    $activeUsers=(int)q('SELECT COUNT(DISTINCT user_id) FROM activities WHERE created_at>=? AND created_at<?',[$from,$to])->fetchColumn();
    $activeSubscriptions=(int)q("SELECT COUNT(*) FROM subscriptions WHERE status='active' AND starts_at<=? AND expires_at>?",[$now,$now])->fetchColumn();
    $revenue=(int)q("SELECT COALESCE(SUM(COALESCE(amount_toman,amount_rial/10)),0) FROM payment_orders WHERE status='paid' AND COALESCE(paid_at,created_at)>=? AND COALESCE(paid_at,created_at)<?",[$from,$to])->fetchColumn();
    $openTickets=(int)q("SELECT COUNT(*) FROM tickets WHERE status<>'closed'")->fetchColumn();
    $orders=q('SELECT COUNT(*) AS total, COALESCE(SUM(CASE WHEN status=? THEN 1 ELSE 0 END),0) AS paid FROM payment_orders WHERE created_at>=? AND created_at<?',['paid',$from,$to])->fetch();
    $orderTotal=(int)($orders['total'] ?? 0);
    $orderPaid=(int)($orders['paid'] ?? 0);

    return [
        'users_total'=>[
            'label'=>'کل کاربران',
            'value'=>$totalUsers,
            'format'=>'number',
            'hint'=>'حساب‌های ثبت‌شده',
            'detail'=>$newUsers>0 ? fa($newUsers).' ثبت‌نام در این بازه' : 'بدون ثبت‌نام در این بازه',
            'icon'=>'users',
            'tone'=>'brand',
            'available'=>true,
        ],
        'users_active'=>[
            'label'=>'کاربران فعال',
            'value'=>$activeUsers,
            'format'=>'number',
            'hint'=>'با فعالیت ثبت‌شده در این بازه',
            'detail'=>'بر پایهٔ رویدادهای پلتفرم',
            'icon'=>'spark',
            'tone'=>'slate',
            'available'=>true,
        ],
        'subscriptions_active'=>[
            'label'=>'اشتراک‌های فعال',
            'value'=>$activeSubscriptions,
            'format'=>'number',
            'hint'=>'در همین لحظه',
            'detail'=>'پلن جاری و منقضی‌نشده',
            'icon'=>'card',
            'tone'=>'gold',
            'available'=>true,
        ],
        'revenue'=>[
            'label'=>'درآمد بازه',
            'value'=>$revenue,
            'format'=>'toman',
            'hint'=>'پرداخت‌های موفق',
            'detail'=>'بدون احتساب سفارش‌های ناتمام',
            'icon'=>'badge',
            'tone'=>'ok',
            'available'=>true,
        ],
        'tickets_open'=>[
            'label'=>'تیکت‌های باز',
            'value'=>$openTickets,
            'format'=>'number',
            'hint'=>'در انتظار بررسی یا پاسخ',
            'detail'=>'در همین لحظه',
            'icon'=>'lifebuoy',
            'tone'=>'slate',
            'available'=>true,
        ],
        'paid_ratio'=>[
            'label'=>'نرخ پرداخت موفق',
            'value'=>$orderTotal>0 ? round($orderPaid/$orderTotal*100,1) : null,
            'format'=>'percent',
            'hint'=>'از سفارش‌های این بازه',
            'detail'=>$orderTotal>0 ? fa($orderPaid).' از '.fa($orderTotal).' سفارش' : 'در این بازه سفارشی ثبت نشده است',
            'icon'=>'chart',
            'tone'=>'brand',
            'available'=>$orderTotal>0,
        ],
    ];
}

// One bucket per local day in the range, oldest first. The charts draw these
// arrays directly, so the same numbers the cards total are the numbers the
// series sums to.
function admin_dashboard_series(array $range): array {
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
    $users=array_fill(0,count($labels),0);
    $revenue=array_fill(0,count($labels),0);
    foreach (q('SELECT created_at FROM users WHERE created_at>=? AND created_at<?',[$from,$to])->fetchAll() as $row) {
        $day=admin_local_day((string)$row['created_at']);
        if (isset($index[$day])) $users[$index[$day]]++;
    }
    foreach (q("SELECT COALESCE(paid_at,created_at) AS at, COALESCE(amount_toman,amount_rial/10) AS amount FROM payment_orders WHERE status='paid' AND COALESCE(paid_at,created_at)>=? AND COALESCE(paid_at,created_at)<?",[$from,$to])->fetchAll() as $row) {
        $day=admin_local_day((string)$row['at']);
        if (isset($index[$day])) $revenue[$index[$day]]+=(int)$row['amount'];
    }
    return [
        'labels'=>$labels,
        'users'=>$users,
        'revenue'=>$revenue,
        'users_total'=>array_sum($users),
        'revenue_total'=>array_sum($revenue),
    ];
}

// The JSON contract the panel's own script uses to refresh the dashboard
// without a full reload. It is the same shape the first server render used, so
// the script only has to format numbers, not reinterpret them.
function admin_dashboard_payload(array $range): array {
    return [
        'range'=>[
            'key'=>$range['key'],
            'label'=>$range['label'],
            'from'=>$range['from_date'],
            'to'=>$range['to_date'],
        ],
        'metrics'=>admin_dashboard_metrics($range),
        'series'=>($series=admin_dashboard_series($range))+[
            'charts'=>['users'=>$series['users'],'revenue'=>$series['revenue']],
        ],
    ];
}

/* -------------------------------------------------------------------------
 * Panel activity
 * ---------------------------------------------------------------------- */

// Human labels for the audit events this panel writes. An event the map does
// not know is still shown, by its raw name, so a new one is never hidden.
function admin_audit_event_label(string $event,string $outcome): array {
    $labels=[
        'admin.login.success'=>['ورود موفق','ok'],
        'admin.login.failed'=>['تلاش ناموفق ورود','err'],
        'admin.login.throttled'=>['ورود موقتاً محدود شد','warn'],
        'admin.logout'=>['خروج از پنل','neutral'],
        'admin.access.denied'=>['دسترسی رد شد','err'],
        'admin.session.invalid'=>['نشست نامعتبر','err'],
        'admin.session.expired'=>['نشست منقضی شد','warn'],
        'admin.session.disabled'=>['نشست غیرفعال','warn'],
        'admin.bootstrap.success'=>['ساخت حساب مالک','ok'],
        'admin.bootstrap.failed'=>['تلاش ناموفق راه‌اندازی','err'],
        'admin.bootstrap.throttled'=>['راه‌اندازی موقتاً محدود شد','warn'],
        'admin.route.unknown'=>['مسیر ناشناس','warn'],
    ];
    if (isset($labels[$event])) return ['label'=>$labels[$event][0],'tone'=>$labels[$event][1]];
    return ['label'=>$event,'tone'=>$outcome==='success' ? 'ok' : 'neutral'];
}

// One page of the panel's own audit trail. The filters are applied in SQL, not
// by hiding rows afterwards, so the page count matches what the owner sees.
// LIMIT/OFFSET are validated integers rather than bound parameters: MySQL's
// native prepares reject a string-bound LIMIT, and both values come from this
// function only.
function admin_audit_events(int $page,int $perPage=6,array $filters=[]): array {
    $perPage=max(1,min(50,$perPage));
    $where=[];
    $params=[];
    $outcome=(string)($filters['outcome'] ?? '');
    if (in_array($outcome,['success','failure','denied'],true)) {
        $where[]='outcome=?';
        $params[]=$outcome;
    }
    $search=trim((string)($filters['q'] ?? ''));
    if ($search!=='') {
        $where[]='INSTR(event, ?) > 0';
        $params[]=mb_substr($search,0,40);
    }
    $whereSql=$where ? ' WHERE '.implode(' AND ',$where) : '';
    $order=(string)($filters['sort'] ?? 'desc')==='asc' ? 'ASC' : 'DESC';
    $total=(int)q('SELECT COUNT(*) FROM admin_audit_log'.$whereSql,$params)->fetchColumn();
    $pages=max(1,(int)ceil($total/$perPage));
    $page=max(1,min($pages,$page));
    $offset=($page-1)*$perPage;
    $rows=q('SELECT id,event,outcome,created_at FROM admin_audit_log'.$whereSql.' ORDER BY id '.$order.' LIMIT '.$perPage.' OFFSET '.$offset,$params)->fetchAll();
    foreach ($rows as &$row) {
        $label=admin_audit_event_label((string)$row['event'],(string)$row['outcome']);
        $row['label']=$label['label'];
        $row['tone']=$label['tone'];
        $row['when']=admin_datetime_fa((int)$row['created_at']);
    }
    unset($row);
    return ['rows'=>$rows,'page'=>$page,'pages'=>$pages,'total'=>$total,'per_page'=>$perPage];
}

function admin_active_sessions(int $accountId): array {
    $now=time();
    return q('SELECT id,created_at,last_seen_at,expires_at,absolute_expires_at FROM admin_sessions WHERE account_id=? AND expires_at>? AND absolute_expires_at>? ORDER BY last_seen_at DESC',[$accountId,$now,$now])->fetchAll();
}

// The owner can recognise their own number without the panel printing it whole.
function admin_phone_masked(string $phone): string {
    if (strlen($phone)<7) return '—';
    return substr($phone,0,4).'***'.substr($phone,-2);
}

// A stored unix timestamp written the way the owner reads it: Jalali date and
// Tehran time. The server keeps UTC; only this presentation is local.
function admin_datetime_fa(int $timestamp): string {
    $local=(new DateTimeImmutable('@'.$timestamp))->setTimezone(admin_timezone());
    return jdate($local->format('Y-m-d').' 12:00:00').'، ساعت '.fa($local->format('H:i'));
}
