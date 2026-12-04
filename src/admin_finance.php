<?php
declare(strict_types=1);

/*
 * Subscription and revenue services for the admin panel.
 *
 * The module is read-only over the money the product already recorded, with one
 * deliberate exception: an owner can extend an existing subscription by hand
 * (a support decision) and that write never touches a payment row.
 *
 * Three rules hold everywhere here:
 *
 *   1. Revenue means paid. An order counts only while its status is 'paid' and
 *      it is dated by paid_at. Pending, cancelled and failed orders are never
 *      added to a revenue figure; they are counted as orders.
 *   2. A subscription and a course are different products. A paid order is
 *      split by what it actually contains (the stored cart), so the two revenue
 *      lines always add up to the total, and the remainder, if any, is reported
 *      as unattributed instead of being folded into a line.
 *   3. The panel never asserts a payment. There is no button here that marks an
 *      order paid; that decision belongs to the gateway callback and the
 *      server-side verification in src/payments.php, which this module reads
 *      and never rewrites.
 *
 * Amounts are stored in Rial. Every figure the panel prints is Toman, converted
 * once by finance_order_toman().
 */

const FINANCE_PAGE_SIZE = 20;
const FINANCE_RENEW_REASON_MIN = 3;
const FINANCE_RENEW_REASON_MAX = 300;

/* -------------------------------------------------------------------------
 * Reading an order
 * ---------------------------------------------------------------------- */

// The order's amount in Toman. amount_toman is written for cart orders, so it
// wins; otherwise the stored Rial amount is converted once, here.
function finance_order_toman(array $order): int {
    if (isset($order['amount_toman']) && $order['amount_toman']!==null && $order['amount_toman']!=='') {
        return (int)$order['amount_toman'];
    }
    return intdiv((int)($order['amount_rial'] ?? 0),10);
}

// The items of a cart order. A subscription order stores no cart; it is one
// line by itself.
function finance_order_items(array $order): array {
    if (($order['plan'] ?? '')!=='cart') {
        $plan=(string)($order['plan'] ?? '');
        return [[
            'type'=>'plan',
            'title'=>isset(PLANS[$plan]) ? 'اشتراک '.PLANS[$plan]['name'] : 'اشتراک '.$plan,
            'slug'=>$plan,
            'price'=>finance_order_toman($order),
        ]];
    }
    $decoded=json_decode((string)($order['cart_json'] ?? ''),true);
    if (!is_array($decoded)) return [];
    $items=[];
    foreach ($decoded as $item) {
        if (!is_array($item)) continue;
        $items[]=[
            'type'=>(string)($item['type'] ?? 'course'),
            'title'=>(string)($item['title'] ?? ''),
            'slug'=>(string)($item['slug'] ?? ''),
            'price'=>(int)($item['price'] ?? 0),
        ];
    }
    return $items;
}

// Revenue split for one paid order. The remainder is what the stored items do
// not explain; with a correctly granted order it is zero.
function finance_order_split(array $order): array {
    $total=finance_order_toman($order);
    $subscription=0;
    $course=0;
    foreach (finance_order_items($order) as $item) {
        if ($item['type']==='plan') $subscription+=$item['price'];
        else $course+=$item['price'];
    }
    $explained=$subscription+$course;
    if ($explained===0 && ($order['plan'] ?? '')!=='cart') $subscription=$total;
    return [
        'total'=>$total,
        'subscription'=>$subscription,
        'course'=>$course,
        'unattributed'=>max(0,$total-$subscription-$course),
    ];
}

function finance_order_kind(array $order): array {
    $split=finance_order_split($order);
    if ($split['course']>0 && $split['subscription']>0) return ['label'=>'اشتراک + دوره','tone'=>'gold'];
    if ($split['course']>0) return ['label'=>'خرید دوره','tone'=>'slate'];
    if (($order['plan'] ?? '')==='cart') return ['label'=>'سبد خرید','tone'=>'neutral'];
    return ['label'=>'اشتراک','tone'=>'brand'];
}

// The gateway is derived from the authority the checkout stored: the sandbox
// issues authorities starting with S, Zarinpal issues A-prefixed ones. An order
// that never reached a gateway has no authority at all.
function finance_order_gateway(?string $authority): array {
    $authority=(string)$authority;
    if ($authority==='') return ['key'=>'none','label'=>'بدون درگاه','tone'=>'neutral'];
    if (str_starts_with($authority,'S')) return ['key'=>'sandbox','label'=>'درگاه آزمایشی','tone'=>'warn'];
    return ['key'=>'zarinpal','label'=>'زرین‌پال','tone'=>'ok'];
}

function finance_order_status_label(string $status): array {
    return [
        'paid'=>['پرداخت‌شده','ok'],
        'pending'=>['در انتظار پرداخت','warn'],
        'requesting'=>['در حال ثبت','neutral'],
        'cancelled'=>['لغوشده','neutral'],
        'failed'=>['ناموفق','err'],
        'request_failed'=>['ناموفق','err'],
    ][$status] ?? [$status,'neutral'];
}

function finance_order_statuses(): array {
    return ['paid'=>'پرداخت‌شده','pending'=>'در انتظار','cancelled'=>'لغوشده','failed'=>'ناموفق'];
}

// The statuses an order passes through without ever being money. Kept in one
// place so the revenue query and the "failed" card cannot drift apart.
function finance_status_sql(string $alias=''): array {
    $prefix=$alias==='' ? '' : $alias.'.';
    return [
        'paid'=>$prefix."status='paid'",
        'failed'=>$prefix."status IN ('failed','request_failed')",
        'pending'=>$prefix."status IN ('pending','requesting')",
        'cancelled'=>$prefix."status='cancelled'",
    ];
}

/* -------------------------------------------------------------------------
 * Range
 * ---------------------------------------------------------------------- */

function finance_range_bounds(array $range): array {
    return admin_range_bounds($range);
}

/* -------------------------------------------------------------------------
 * Revenue
 * ---------------------------------------------------------------------- */

// Paid orders in the range, with their split. This is the single source of the
// revenue numbers: the cards, the charts, the reconciliation line and the CSV
// all read it, so they cannot disagree.
function finance_paid_orders(array $range): array {
    [$from,$to]=finance_range_bounds($range);
    $rows=q("SELECT id,user_id,plan,amount_rial,amount_toman,cart_json,paid_at,created_at,ref_id,subscription_id
        FROM payment_orders
        WHERE status='paid' AND COALESCE(paid_at,created_at)>=? AND COALESCE(paid_at,created_at)<?
        ORDER BY COALESCE(paid_at,created_at),id",[$from,$to])->fetchAll();
    $orders=[];
    foreach ($rows as $row) {
        $split=finance_order_split($row);
        $orders[]=$row+['split'=>$split,'at'=>(string)($row['paid_at'] ?? $row['created_at'])];
    }
    return $orders;
}

function finance_revenue_summary(array $range): array {
    $orders=finance_paid_orders($range);
    $total=0;
    $subscription=0;
    $course=0;
    $unattributed=0;
    foreach ($orders as $order) {
        $total+=$order['split']['total'];
        $subscription+=$order['split']['subscription'];
        $course+=$order['split']['course'];
        $unattributed+=$order['split']['unattributed'];
    }
    return [
        'orders'=>$orders,
        'count'=>count($orders),
        'total'=>$total,
        'subscription'=>$subscription,
        'course'=>$course,
        'unattributed'=>$unattributed,
        'reconciled'=>$unattributed===0,
    ];
}

// The figures on the dashboard. Every card names the exact window it measures:
// money and new subscriptions follow the selected range, while "active now" is
// a state at this moment and says so.
function finance_metrics(array $range): array {
    $summary=finance_revenue_summary($range);
    [$from,$to]=finance_range_bounds($range);
    $now=admin_utc_now();
    $statuses=finance_status_sql();

    $failed=(int)q('SELECT COUNT(*) FROM payment_orders WHERE '.$statuses['failed'].' AND created_at>=? AND created_at<?',[$from,$to])->fetchColumn();
    $pending=(int)q('SELECT COUNT(*) FROM payment_orders WHERE '.$statuses['pending'].' AND created_at>=? AND created_at<?',[$from,$to])->fetchColumn();
    $activePro=(int)q("SELECT COUNT(*) FROM subscriptions WHERE plan='pro' AND status='active' AND starts_at<=? AND expires_at>?",[$now,$now])->fetchColumn();
    $expired=(int)q("SELECT COUNT(*) FROM subscriptions WHERE status='expired' OR (status='active' AND expires_at<=?)",[$now])->fetchColumn();
    $newSubscriptions=(int)q('SELECT COUNT(*) FROM subscriptions WHERE starts_at>=? AND starts_at<?',[$from,$to])->fetchColumn();

    return [
        'total_revenue'=>[
            'label'=>'درآمد کل','value'=>$summary['total'],'format'=>'toman','available'=>true,
            'hint'=>'پرداخت‌های تأییدشده در بازه','detail'=>fa($summary['count']).' سفارش پرداخت‌شده',
            'icon'=>'badge','tone'=>'ok',
        ],
        'subscription_revenue'=>[
            'label'=>'درآمد اشتراک','value'=>$summary['subscription'],'format'=>'toman','available'=>true,
            'hint'=>'سهم پلن‌ها از سفارش‌های پرداخت‌شده','detail'=>'شامل مبلغ دوره‌ها نیست',
            'icon'=>'card','tone'=>'brand',
        ],
        'course_revenue'=>[
            'label'=>'درآمد دوره','value'=>$summary['course'],'format'=>'toman','available'=>true,
            'hint'=>'سهم دوره‌ها از سفارش‌های پرداخت‌شده','detail'=>'خرید مادام‌العمر دوره',
            'icon'=>'folder','tone'=>'gold',
        ],
        'successful_payments'=>[
            'label'=>'پرداخت موفق','value'=>$summary['count'],'format'=>'number','available'=>true,
            'hint'=>'سفارش با وضعیت پرداخت‌شده','detail'=>'در بازهٔ انتخابی',
            'icon'=>'check','tone'=>'ok',
        ],
        'failed_payments'=>[
            'label'=>'پرداخت ناموفق','value'=>$failed,'format'=>'number','available'=>true,
            'hint'=>'ثبت درگاه ناموفق','detail'=>'از درآمد کسر نمی‌شود',
            'icon'=>'alert','tone'=>'slate',
        ],
        'pending_payments'=>[
            'label'=>'پرداخت در انتظار','value'=>$pending,'format'=>'number','available'=>true,
            'hint'=>'سفارش ناتمام در بازه','detail'=>'درآمد محسوب نمی‌شود',
            'icon'=>'clock','tone'=>'slate',
        ],
        'refunded_amount'=>[
            'label'=>'مبلغ بازپرداخت','value'=>null,'format'=>'toman','available'=>false,
            'hint'=>'این سیستم Refund ندارد','detail'=>'هیچ بازپرداختی ثبت نمی‌شود',
            'icon'=>'refresh','tone'=>'neutral',
        ],
        'active_pro'=>[
            'label'=>'اشتراک Pro فعال','value'=>$activePro,'format'=>'number','available'=>true,
            'hint'=>'در همین لحظه معتبر','detail'=>'شروع‌شده و منقضی‌نشده',
            'icon'=>'users','tone'=>'brand',
        ],
        'expired_subscriptions'=>[
            'label'=>'اشتراک منقضی','value'=>$expired,'format'=>'number','available'=>true,
            'hint'=>'در همین لحظه','detail'=>'دسترسی پلن بسته است',
            'icon'=>'calendar','tone'=>'slate',
        ],
        'new_subscriptions'=>[
            'label'=>'اشتراک جدید','value'=>$newSubscriptions,'format'=>'number','available'=>true,
            'hint'=>'شروع‌شده در بازه','detail'=>'بر پایهٔ تاریخ شروع',
            'icon'=>'spark','tone'=>'brand',
        ],
    ];
}

// One bucket per local day. Revenue is bucketed by the local day the payment
// happened on, not the UTC day, because a payment at 01:00 Tehran belongs to
// that day for the owner reading the chart.
function finance_series(array $range): array {
    $summary=finance_revenue_summary($range);
    $tz=admin_timezone();
    $start=new DateTimeImmutable($range['from_date'].' 00:00:00',$tz);
    $end=new DateTimeImmutable($range['to_date'].' 00:00:00',$tz);
    $labels=[];
    $full=[];
    $index=[];
    for ($cursor=$start;$cursor<=$end;$cursor=$cursor->modify('+1 day')) {
        $day=$cursor->format('Y-m-d');
        $index[$day]=count($labels);
        $labels[]=fa((int)$cursor->format('j'));
        $full[]=jdate($day.' 12:00:00');
    }
    $count=count($labels);
    $total=array_fill(0,$count,0);
    $subscription=array_fill(0,$count,0);
    $course=array_fill(0,$count,0);
    $success=array_fill(0,$count,0);
    foreach ($summary['orders'] as $order) {
        $day=admin_local_day($order['at']);
        if (!isset($index[$day])) continue;
        $slot=$index[$day];
        $total[$slot]+=$order['split']['total'];
        $subscription[$slot]+=$order['split']['subscription'];
        $course[$slot]+=$order['split']['course'];
        $success[$slot]++;
    }

    [$from,$to]=finance_range_bounds($range);
    $failed=array_fill(0,$count,0);
    $statuses=finance_status_sql();
    foreach (q('SELECT created_at FROM payment_orders WHERE '.$statuses['failed'].' AND created_at>=? AND created_at<?',[$from,$to])->fetchAll() as $row) {
        $day=admin_local_day((string)$row['created_at']);
        if (isset($index[$day])) $failed[$index[$day]]++;
    }
    $newSubscriptions=array_fill(0,$count,0);
    foreach (q('SELECT starts_at FROM subscriptions WHERE starts_at>=? AND starts_at<?',[$from,$to])->fetchAll() as $row) {
        $day=admin_local_day((string)$row['starts_at']);
        if (isset($index[$day])) $newSubscriptions[$index[$day]]++;
    }

    return [
        'labels'=>$labels,
        'full'=>$full,
        'total'=>$total,
        'subscription'=>$subscription,
        'course'=>$course,
        'success'=>$success,
        'failed'=>$failed,
        'new_subscriptions'=>$newSubscriptions,
        'total_sum'=>array_sum($total),
    ];
}

/* -------------------------------------------------------------------------
 * Orders list and detail
 * ---------------------------------------------------------------------- */

function finance_order_filters(array $query): array {
    $search=trim((string)($query['q'] ?? ''));
    $search=mb_substr(preg_replace('/\s+/u',' ',$search) ?? '',0,60);
    $status=(string)($query['status'] ?? '');
    if (!array_key_exists($status,finance_order_statuses())) $status='';
    $kind=(string)($query['kind'] ?? '');
    if (!in_array($kind,['plan','course'],true)) $kind='';
    $gateway=(string)($query['gateway'] ?? '');
    if (!in_array($gateway,['sandbox','zarinpal','none'],true)) $gateway='';
    $minRaw=latin_digits(trim((string)($query['min'] ?? '')));
    $maxRaw=latin_digits(trim((string)($query['max'] ?? '')));
    $min=$minRaw!=='' && preg_match('/^[0-9]{1,15}$/D',$minRaw) ? (int)$minRaw : null;
    $max=$maxRaw!=='' && preg_match('/^[0-9]{1,15}$/D',$maxRaw) ? (int)$maxRaw : null;
    $error=null;
    if ($min!==null && $max!==null && $min>$max) { $error='کمینهٔ مبلغ نباید از بیشینه بیشتر باشد.'; $min=null; $max=null; }
    [$from,$to,$dateError]=admin_user_date_bounds((string)($query['from'] ?? ''),(string)($query['to'] ?? ''));
    if ($error===null) $error=$dateError;
    return [
        'q'=>$search,
        'status'=>$status,
        'kind'=>$kind,
        'gateway'=>$gateway,
        'min'=>$min,
        'max'=>$max,
        'from'=>$from,
        'to'=>$to,
        'page'=>max(1,(int)($query['page'] ?? 1)),
        'error'=>$error,
    ];
}

// The order list follows the page's range unless the owner narrowed it with an
// explicit date in the filter bar. One helper so the page, the page count and
// the CSV export can never disagree about which orders are in view.
function finance_order_filters_for_range(array $query,array $range): array {
    $filters=finance_order_filters($query);
    if ($filters['from']===null && $filters['to']===null) {
        [$filters['from'],$filters['to']]=admin_range_bounds($range);
    }
    return $filters;
}

function finance_order_where(array $filters): array {
    $conditions=[];
    $params=[];
    if ($filters['q']!=='') {
        $like='%'.str_replace(['\\','%','_'],['\\\\','\\%','\\_'],$filters['q']).'%';
        $searchConditions=["o.ref_id LIKE ? ESCAPE '\\'","u.name LIKE ? ESCAPE '\\'","u.phone LIKE ? ESCAPE '\\'"];
        $params[]=$like;
        $params[]=$like;
        $params[]=$like;
        if (preg_match('/^[0-9]{1,18}$/D',$filters['q'])) {
            $searchConditions[]='o.id = ?';
            $params[]=(int)$filters['q'];
        }
        $conditions[]='('.implode(' OR ',$searchConditions).')';
    }
    if ($filters['status']!=='') {
        $conditions[]=$filters['status']==='failed' ? "o.status IN ('failed','request_failed')" : 'o.status = ?';
        if ($filters['status']!=='failed') $params[]=$filters['status'];
    }
    if ($filters['kind']==='plan') { $conditions[]="o.plan<>'cart'"; }
    elseif ($filters['kind']==='course') { $conditions[]="o.plan='cart'"; }
    if ($filters['gateway']==='sandbox') $conditions[]="o.authority LIKE 'S%'";
    elseif ($filters['gateway']==='zarinpal') $conditions[]="o.authority IS NOT NULL AND o.authority NOT LIKE 'S%'";
    elseif ($filters['gateway']==='none') $conditions[]='o.authority IS NULL';
    // The amount is a validated integer, written into the SQL directly: SQLite
    // compares a bound parameter as text, and an integer column against text
    // never matches. The value has already passed the digits-only check above.
    if ($filters['min']!==null) $conditions[]='COALESCE(o.amount_toman,o.amount_rial/10) >= '.(int)$filters['min'];
    if ($filters['max']!==null) $conditions[]='COALESCE(o.amount_toman,o.amount_rial/10) <= '.(int)$filters['max'];
    if ($filters['from']!==null) { $conditions[]='o.created_at >= ?'; $params[]=$filters['from']; }
    if ($filters['to']!==null) { $conditions[]='o.created_at < ?'; $params[]=$filters['to']; }
    return [$conditions ? ' WHERE '.implode(' AND ',$conditions) : '',$params];
}

function finance_orders_list(array $filters): array {
    [$where,$params]=finance_order_where($filters);
    $base=' FROM payment_orders o LEFT JOIN users u ON u.id=o.user_id'.$where;
    $total=(int)q('SELECT COUNT(*) FROM payment_orders')->fetchColumn();
    $filtered=(int)q('SELECT COUNT(*)'.$base,$params)->fetchColumn();
    $pages=$filtered>0 ? (int)ceil($filtered/FINANCE_PAGE_SIZE) : 1;
    $page=min($filters['page'],$pages);
    $offset=($page-1)*FINANCE_PAGE_SIZE;
    $rows=q('SELECT o.id,o.user_id,o.plan,o.amount_rial,o.amount_toman,o.cart_json,o.status,o.authority,o.ref_id,o.subscription_id,o.created_at,o.paid_at,u.name,u.phone'
        .$base.' ORDER BY o.created_at DESC, o.id DESC LIMIT '.FINANCE_PAGE_SIZE.' OFFSET '.$offset,$params)->fetchAll();
    return ['rows'=>$rows,'total'=>$total,'filtered'=>$filtered,'page'=>$page,'pages'=>$pages];
}

function finance_order_detail(int $orderId): ?array {
    $order=q('SELECT o.*,u.name,u.phone FROM payment_orders o LEFT JOIN users u ON u.id=o.user_id WHERE o.id=?',[$orderId])->fetch();
    if (!$order) return null;
    $subscription=null;
    if ($order['subscription_id']!==null) {
        $subscription=q('SELECT id,plan,status,starts_at,expires_at FROM subscriptions WHERE id=?',[(int)$order['subscription_id']])->fetch() ?: null;
    }
    return [
        'order'=>$order,
        'items'=>finance_order_items($order),
        'split'=>finance_order_split($order),
        'kind'=>finance_order_kind($order),
        'gateway'=>finance_order_gateway($order['authority']),
        'status'=>finance_order_status_label((string)$order['status']),
        'subscription'=>$subscription,
    ];
}

/* -------------------------------------------------------------------------
 * Subscriptions
 * ---------------------------------------------------------------------- */

function finance_plan_options(): array {
    $options=[];
    foreach (PLANS as $key=>$plan) $options[$key]=$plan['name'];
    return $options;
}

// The state the panel shows is the one the product enforces: an 'active' row
// whose end has passed is expired, because plan_for() already ignores it.
function finance_subscription_state(array $subscription): array {
    $now=admin_utc_now();
    $status=(string)$subscription['status'];
    if ($status==='cancelled') return ['key'=>'cancelled','label'=>'لغوشده','tone'=>'neutral'];
    if ($status==='expired' || (string)$subscription['expires_at']<=$now) return ['key'=>'expired','label'=>'منقضی','tone'=>'slate'];
    if ((string)$subscription['starts_at']>$now) return ['key'=>'pending','label'=>'در انتظار شروع','tone'=>'warn'];
    return ['key'=>'active','label'=>'فعال','tone'=>'ok'];
}

function finance_subscription_filters(array $query): array {
    $search=trim((string)($query['q'] ?? ''));
    $search=mb_substr(preg_replace('/\s+/u',' ',$search) ?? '',0,60);
    $plan=(string)($query['plan'] ?? '');
    if (!array_key_exists($plan,PLANS)) $plan='';
    $status=(string)($query['status'] ?? '');
    if (!in_array($status,['active','expired','cancelled'],true)) $status='';
    $sort=(string)($query['ssort'] ?? 'starts')==='expires' ? 'expires' : 'starts';
    $dir=(string)($query['sdir'] ?? 'desc')==='asc' ? 'asc' : 'desc';
    [$from,$to,$error]=admin_user_date_bounds((string)($query['from'] ?? ''),(string)($query['to'] ?? ''));
    return [
        'q'=>$search,'plan'=>$plan,'status'=>$status,'sort'=>$sort,'dir'=>$dir,
        'from'=>$from,'to'=>$to,'page'=>max(1,(int)($query['page'] ?? 1)),'error'=>$error,
    ];
}

function finance_subscription_where(array $filters): array {
    $conditions=[];
    $params=[];
    if ($filters['q']!=='') {
        $like='%'.str_replace(['\\','%','_'],['\\\\','\\%','\\_'],$filters['q']).'%';
        $searchConditions=["u.name LIKE ? ESCAPE '\\'","u.phone LIKE ? ESCAPE '\\'"];
        $params[]=$like;
        $params[]=$like;
        $conditions[]='('.implode(' OR ',$searchConditions).')';
    }
    if ($filters['plan']!=='') { $conditions[]='s.plan = ?'; $params[]=$filters['plan']; }
    $now=admin_utc_now();
    if ($filters['status']==='active') { $conditions[]="s.status='active' AND s.starts_at<=? AND s.expires_at>?"; $params[]=$now; $params[]=$now; }
    elseif ($filters['status']==='expired') { $conditions[]="(s.status='expired' OR (s.status='active' AND s.expires_at<=?))"; $params[]=$now; }
    elseif ($filters['status']==='cancelled') { $conditions[]="s.status='cancelled'"; }
    if ($filters['from']!==null) { $conditions[]='s.starts_at >= ?'; $params[]=$filters['from']; }
    if ($filters['to']!==null) { $conditions[]='s.starts_at < ?'; $params[]=$filters['to']; }
    return [$conditions ? ' WHERE '.implode(' AND ',$conditions) : '',$params];
}

function finance_subscriptions_list(array $filters): array {
    [$where,$params]=finance_subscription_where($filters);
    $base=' FROM subscriptions s LEFT JOIN users u ON u.id=s.user_id'
        .' LEFT JOIN payment_orders o ON o.subscription_id=s.id'.$where;
    $total=(int)q('SELECT COUNT(*) FROM subscriptions')->fetchColumn();
    $filtered=(int)q('SELECT COUNT(*)'.$base,$params)->fetchColumn();
    $pages=$filtered>0 ? (int)ceil($filtered/FINANCE_PAGE_SIZE) : 1;
    $page=min($filters['page'],$pages);
    $offset=($page-1)*FINANCE_PAGE_SIZE;
    $column=$filters['sort']==='expires' ? 's.expires_at' : 's.starts_at';
    $direction=$filters['dir']==='asc' ? 'ASC' : 'DESC';
    $rows=q('SELECT s.id,s.user_id,s.plan,s.status,s.starts_at,s.expires_at,u.name,u.phone,'
        .'o.id AS order_id,o.amount_rial,o.amount_toman,o.paid_at'
        .$base.' ORDER BY '.$column.' '.$direction.', s.id '.$direction
        .' LIMIT '.FINANCE_PAGE_SIZE.' OFFSET '.$offset,$params)->fetchAll();
    return ['rows'=>$rows,'total'=>$total,'filtered'=>$filtered,'page'=>$page,'pages'=>$pages];
}

function finance_subscription_detail(int $subscriptionId): ?array {
    $subscription=q('SELECT s.*,u.name,u.phone FROM subscriptions s LEFT JOIN users u ON u.id=s.user_id WHERE s.id=?',[$subscriptionId])->fetch();
    if (!$subscription) return null;
    $order=q('SELECT id,status,amount_rial,amount_toman,ref_id,authority,created_at,paid_at FROM payment_orders WHERE subscription_id=?',[$subscriptionId])->fetch() ?: null;
    $previous=q('SELECT id,plan,status,starts_at,expires_at FROM subscriptions WHERE user_id=? AND id<>? ORDER BY starts_at DESC LIMIT 6',[(int)$subscription['user_id'],$subscriptionId])->fetchAll();
    return [
        'subscription'=>$subscription,
        'state'=>finance_subscription_state($subscription),
        'order'=>$order,
        'paid'=>finance_subscription_paid_toman($order),
        'last_renewal'=>finance_subscription_last_renewal($subscriptionId),
        'history'=>$previous,
    ];
}

function finance_subscription_paid_toman(?array $order): ?int {
    if ($order===null) return null;
    return finance_order_toman($order);
}

// The most recent event that extended this subscription: a manual renewal from
// the audit trail, or the payment that created it. Both are real records; the
// source is reported so the owner can tell them apart.
function finance_subscription_last_renewal(int $subscriptionId): ?array {
    $manual=q("SELECT created_at FROM admin_audit_log WHERE event='admin.subscription.renew' AND detail LIKE ? ORDER BY created_at DESC LIMIT 1",['%"subscription_id":'.$subscriptionId.'%'])->fetchColumn();
    $manualAt=$manual!==false && $manual!==null ? gmdate('Y-m-d H:i:s',(int)$manual) : null;
    $paymentAt=q('SELECT MAX(paid_at) FROM payment_orders WHERE subscription_id=?',[$subscriptionId])->fetchColumn();
    $paymentAt=$paymentAt!==false && $paymentAt!==null ? (string)$paymentAt : null;
    if ($manualAt===null && $paymentAt===null) return null;
    if ($manualAt!==null && ($paymentAt===null || $manualAt>=$paymentAt)) return ['at'=>$manualAt,'source'=>'manual'];
    return ['at'=>$paymentAt,'source'=>'payment'];
}

// Manual renewal: extends an existing subscription by one billing period. It
// writes the subscription and an audit row in one transaction and never touches
// payment_orders, so the payment history stays exactly what the gateway wrote.
function finance_subscription_renew(int $subscriptionId,string $reason,int $ownerId): array {
    $reason=trim($reason);
    if (mb_strlen($reason)<FINANCE_RENEW_REASON_MIN) return ['ok'=>false,'code'=>'invalid','error'=>'دلیل تمدید را وارد کنید (حداقل '.fa(FINANCE_RENEW_REASON_MIN).' نویسه).'];
    if (mb_strlen($reason)>FINANCE_RENEW_REASON_MAX) return ['ok'=>false,'code'=>'invalid','error'=>'دلیل تمدید حداکثر '.fa(FINANCE_RENEW_REASON_MAX).' نویسه است.'];

    $subscription=q('SELECT id,user_id,plan,status,starts_at,expires_at FROM subscriptions WHERE id=?',[$subscriptionId])->fetch();
    if (!$subscription) return ['ok'=>false,'code'=>'not_found','error'=>'اشتراک پیدا نشد.'];
    if ($subscription['status']==='cancelled') return ['ok'=>false,'code'=>'state','error'=>'اشتراک لغوشده را نمی‌توان تمدید کرد.'];

    $now=time();
    $base=max($now,strtotime((string)$subscription['expires_at'].' UTC') ?: $now);
    $newExpiry=gmdate('Y-m-d H:i:s',$base+BILLING_PERIOD_DAYS*86400);
    $oldExpiry=(string)$subscription['expires_at'];

    $db=db();
    $db->beginTransaction();
    try {
        // Guarded on the expiry the decision was made from, so two owners
        // renewing at the same moment extend once each from a known base rather
        // than silently overwriting each other.
        $updated=q("UPDATE subscriptions SET status='active',expires_at=? WHERE id=? AND expires_at=? AND status<>'cancelled'",[$newExpiry,$subscriptionId,$oldExpiry]);
        if ($updated->rowCount()!==1) {
            $db->rollBack();
            return ['ok'=>false,'code'=>'state','error'=>'این اشتراک هم‌زمان تغییر کرده است؛ صفحه را دوباره بارگذاری کنید.'];
        }
        q('INSERT INTO admin_audit_log(account_id,event,outcome,ip_hash,user_agent_hash,detail,created_at) VALUES (?,?,?,?,?,?,?)',[
            $ownerId,'admin.subscription.renew','success',admin_client_hash(),admin_user_agent_hash(),
            json_encode([
                'subscription_id'=>$subscriptionId,
                'user_id'=>(int)$subscription['user_id'],
                'plan'=>(string)$subscription['plan'],
                'from_expires'=>$oldExpiry,
                'to_expires'=>$newExpiry,
                'reason'=>$reason,
            ],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES),
            time(),
        ]);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        error_log('Admin subscription renew failed: '.get_class($e));
        return ['ok'=>false,'code'=>'failed','error'=>'تمدید اشتراک انجام نشد. دوباره تلاش کنید.'];
    }
    return ['ok'=>true,'code'=>'renewed','message'=>'اشتراک '.fa(BILLING_PERIOD_DAYS).' روز تمدید شد و در گزارش پنل ثبت شد.','expires_at'=>$newExpiry];
}

/* -------------------------------------------------------------------------
 * CSV
 * ---------------------------------------------------------------------- */

// A cell that a spreadsheet would execute. Prefixing with an apostrophe keeps
// the text visible and stops =, +, -, @ and the control characters from being
// interpreted as a formula.
function finance_csv_cell(mixed $value): string {
    $text=(string)$value;
    if ($text!=='' && (str_contains("=+-@\t\r",$text[0]))) $text="'".$text;
    return '"'.str_replace('"','""',$text).'"';
}

function finance_csv_line(array $cells): string {
    return implode(',',array_map('finance_csv_cell',$cells))."\r\n";
}

// The rows an export writes. The same filters the page used are passed in, so
// the file is exactly the list the owner was looking at.
function finance_export_data(string $what,array $query): array {
    if ($what==='transactions') {
        $filters=finance_order_filters_for_range($query,admin_range_parse($query));
        [$where,$params]=finance_order_where($filters);
        $rows=q('SELECT o.id,o.plan,o.amount_rial,o.amount_toman,o.status,o.authority,o.ref_id,o.created_at,o.paid_at,u.name,u.phone'
            .' FROM payment_orders o LEFT JOIN users u ON u.id=o.user_id'.$where
            .' ORDER BY o.created_at DESC,o.id DESC LIMIT 5000',$params)->fetchAll();
        $header=['شناسه سفارش','کاربر','موبایل','نوع','مبلغ (تومان)','درگاه','وضعیت','تاریخ ایجاد','تاریخ پرداخت','پیگیری'];
        $body=[];
        foreach ($rows as $row) {
            $body[]=[
                (int)$row['id'],
                admin_user_display_name((string)($row['name'] ?? ''),(string)($row['phone'] ?? '')),
                (string)($row['phone'] ?? ''),
                finance_order_kind($row)['label'],
                finance_order_toman($row),
                finance_order_gateway($row['authority'])['label'],
                finance_order_status_label((string)$row['status'])[0],
                (string)$row['created_at'],
                (string)($row['paid_at'] ?? ''),
                (string)($row['ref_id'] ?? ''),
            ];
        }
        return ['filename'=>'noventix-transactions.csv','header'=>$header,'rows'=>$body];
    }

    if ($what==='subscriptions') {
        $filters=finance_subscription_filters($query);
        [$where,$params]=finance_subscription_where($filters);
        $rows=q('SELECT s.id,s.plan,s.status,s.starts_at,s.expires_at,u.name,u.phone,o.id AS order_id,o.amount_rial,o.amount_toman'
            .' FROM subscriptions s LEFT JOIN users u ON u.id=s.user_id LEFT JOIN payment_orders o ON o.subscription_id=s.id'
            .$where.' ORDER BY s.starts_at DESC,s.id DESC LIMIT 5000',$params)->fetchAll();
        $header=['شناسه اشتراک','کاربر','موبایل','پلن','وضعیت','شروع','پایان','مبلغ پرداخت (تومان)','سفارش'];
        $body=[];
        foreach ($rows as $row) {
            $body[]=[
                (int)$row['id'],
                admin_user_display_name((string)($row['name'] ?? ''),(string)($row['phone'] ?? '')),
                (string)($row['phone'] ?? ''),
                (string)($row['plan']),
                finance_subscription_state($row)['label'],
                (string)$row['starts_at'],
                (string)$row['expires_at'],
                $row['order_id']!==null ? finance_order_toman($row) : '',
                (string)($row['order_id'] ?? ''),
            ];
        }
        return ['filename'=>'noventix-subscriptions.csv','header'=>$header,'rows'=>$body];
    }

    // Daily revenue: the same buckets the dashboard chart draws, so a total in
    // the file matches the total on the page.
    $range=admin_range_parse($query);
    $series=finance_series($range);
    $header=['تاریخ (شمسی)','تاریخ (میلادی)','درآمد کل (تومان)','درآمد اشتراک','درآمد دوره','پرداخت موفق','پرداخت ناموفق','اشتراک جدید'];
    $body=[];
    foreach ($series['labels'] as $index=>$label) {
        $body[]=[
            (string)$label,
            (string)$series['full'][$index],
            (int)$series['total'][$index],
            (int)$series['subscription'][$index],
            (int)$series['course'][$index],
            (int)$series['success'][$index],
            (int)$series['failed'][$index],
            (int)$series['new_subscriptions'][$index],
        ];
    }
    return ['filename'=>'noventix-revenue-'.$range['from_date'].'-'.$range['to_date'].'.csv','header'=>$header,'rows'=>$body];
}

function finance_export(string $what,array $query): void {
    $data=finance_export_data($what,$query);
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="'.$data['filename'].'"');
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');
    echo "\xEF\xBB\xBF";
    echo finance_csv_line($data['header']);
    foreach ($data['rows'] as $row) echo finance_csv_line($row);
}

/* -------------------------------------------------------------------------
 * JSON payload for the range control
 * ---------------------------------------------------------------------- */

// The same numbers the page rendered, in the shape the panel's script updates
// from. Charts are keyed by the card that draws them, so a page can carry any
// number of charts without the script knowing their ids.
function finance_payload(array $range): array {
    $summary=finance_revenue_summary($range);
    $series=finance_series($range);
    return [
        'range'=>[
            'key'=>$range['key'],
            'label'=>$range['label'],
            'from'=>$range['from_date'],
            'to'=>$range['to_date'],
        ],
        'metrics'=>finance_metrics($range),
        'series'=>[
            'labels'=>array_map(static fn(string $label,string $full): array => ['label'=>$label,'full'=>$full],$series['labels'],$series['full']),
            'charts'=>[
                'revenue'=>$series['total'],
                'subscription_revenue'=>$series['subscription'],
                'course_revenue'=>$series['course'],
                'paid_count'=>$series['success'],
                'failed_count'=>$series['failed'],
                'new_subscriptions'=>$series['new_subscriptions'],
            ],
        ],
        'has_paid_orders'=>$summary['count']>0,
        'reconciled'=>$summary['reconciled'],
        'unattributed'=>$summary['unattributed'],
    ];
}
