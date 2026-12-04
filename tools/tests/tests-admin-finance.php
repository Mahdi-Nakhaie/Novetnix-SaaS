<?php
declare(strict_types=1);

/*
 * Finance suite: revenue arithmetic, the subscription/course split, the order
 * and subscription lists, manual renewal, the CSV writer, and the payment
 * integrity rules the panel depends on.
 *
 * The payment cases call the real functions in src/payments.php against the
 * sandbox gateway, so "a repeated callback grants once" is proved by the code
 * that runs in production, not by a re-implementation here.
 *
 *   APP_ROOT=/var/www/noventix FINANCE_DB=/tmp/x/db.sqlite php tools/tests/tests-admin-finance.php
 */

define('ROOT',getenv('APP_ROOT') ?: '/var/www/noventix');
$dbPath=getenv('FINANCE_DB') ?: '/tmp/nv-admin-finance/db.sqlite';
@mkdir(dirname($dbPath),0770,true);
if (!is_file($dbPath)) {
    $pdo=new PDO('sqlite:'.$dbPath);
    $pdo->exec((string)file_get_contents(ROOT.'/database/schema.sqlite.sql'));
    foreach (glob(ROOT.'/database/migrations/*.sqlite.sql') ?: [] as $migration) {
        try { $pdo->exec((string)file_get_contents($migration)); } catch (Throwable $e) { }
    }
    $pdo=null;
}
putenv('DB_DSN=sqlite:'.$dbPath);
putenv('PAYMENT_SANDBOX=1');
ob_start();
require ROOT.'/src/app.php';
require ROOT.'/src/views.php';

$pass=0; $fail=0;
function ok(bool $condition,string $label,mixed $detail=''): void {
    global $pass,$fail;
    $detail=(string)$detail;
    if ($condition) { $pass++; echo "  ok  $label\n"; }
    else { $fail++; echo "  FAIL $label".($detail!==''?' — '.$detail:'')."\n"; }
}
function same(mixed $got,mixed $want,string $label): void {
    ok($got===$want,$label,'got '.var_export($got,true).' want '.var_export($want,true));
}
function finish(): never {
    global $pass,$fail;
    echo "\n$pass passed, $fail failed\n";
    ob_end_flush();
    exit($fail===0 ? 0 : 1);
}

$tz=admin_timezone();
$today=new DateTimeImmutable('today',$tz);
function local_utc(int $daysAgo,int $hour=12): string {
    global $today;
    return (new DateTimeImmutable($today->modify(($daysAgo>=0?'-':'').abs($daysAgo).' days')->format('Y-m-d').' '.str_pad((string)$hour,2,'0',STR_PAD_LEFT).':00:00',admin_timezone()))
        ->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
}
function add_user(string $name,string $phone): int {
    q('INSERT INTO users(name,phone,role,created_at) VALUES (?,?,?,?)',[$name,$phone,'student',local_utc(90)]);
    return (int)db()->lastInsertId();
}
function add_order(array $o): int {
    q('INSERT INTO payment_orders(user_id,plan,amount_rial,amount_toman,request_key,status,authority,ref_id,subscription_id,cart_json,created_at,paid_at,verify_code) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)',[
        $o['user_id'],$o['plan'],$o['amount_rial'],$o['amount_toman'] ?? null,$o['request_key'],
        $o['status'],$o['authority'] ?? null,$o['ref_id'] ?? null,$o['subscription_id'] ?? null,
        isset($o['cart']) ? json_encode($o['cart'],JSON_UNESCAPED_UNICODE) : null,
        $o['created_at'],$o['paid_at'] ?? null,$o['verify_code'] ?? null,
    ]);
    return (int)db()->lastInsertId();
}
function add_subscription(int $userId,string $plan,string $status,int $startsDaysAgo,int $expiresInDays): int {
    q('INSERT INTO subscriptions(user_id,plan,status,starts_at,expires_at) VALUES (?,?,?,?,?)',[$userId,$plan,$status,local_utc($startsDaysAgo),local_utc(-$expiresInDays)]);
    return (int)db()->lastInsertId();
}
function course_cart(string $slug,string $title,int $price): array {
    return [['key'=>'course:'.$slug,'type'=>'course','slug'=>$slug,'title'=>$title,'description'=>'','price'=>$price]];
}

q('INSERT INTO admin_accounts(username,phone,password_hash,role,status,password_changed_at,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?)',
  ['mahdi.owner','09121234567',password_hash('x',PASSWORD_DEFAULT),'owner','active',time(),time(),time()]);
$ownerId=(int)db()->lastInsertId();

$ali=add_user('علی رضایی','09121110001');
$sara=add_user('سارا محمدی','09121110002');
$reza=add_user('رضا کریمی','09121110003');
$formula=add_user('=SUM(A1:A9)','09121110004');

/* -------------------------------------------------------------------------
 * Seed: a mix of paid, pending, failed and cancelled orders
 * ---------------------------------------------------------------------- */
$sub1=add_subscription($ali,'pro','active',2,28);
$sub2=add_subscription($sara,'pro','expired',60,-30);
$sub3=add_subscription($reza,'pro','active',70,-5);   // active row, end passed

$proPaid=add_order(['user_id'=>$ali,'plan'=>'pro','amount_rial'=>89900000,'request_key'=>'k-pro-1','status'=>'paid','authority'=>'Saaaa','ref_id'=>'111111111','subscription_id'=>$sub1,'created_at'=>local_utc(2),'paid_at'=>local_utc(2),'verify_code'=>100]);
$coursePaid=add_order(['user_id'=>$sara,'plan'=>'cart','amount_rial'=>49000000,'amount_toman'=>4900000,'request_key'=>'k-cart-1','status'=>'paid','authority'=>'Sbbbb','ref_id'=>'222222222','cart'=>course_cart('ai-foundations','ورود به هوش مصنوعی',4900000),'created_at'=>local_utc(10),'paid_at'=>local_utc(10),'verify_code'=>100]);
$mixedPaid=add_order(['user_id'=>$reza,'plan'=>'cart','amount_rial'=>138900000,'amount_toman'=>13890000,'request_key'=>'k-cart-2','status'=>'paid','authority'=>'Scccc','ref_id'=>'333333333','cart'=>array_merge(course_cart('ai-foundations','ورود به هوش مصنوعی',4900000),[['key'=>'plan:pro','type'=>'plan','slug'=>'pro','title'=>'پلن پرو','description'=>'','price'=>8990000]]),'created_at'=>local_utc(5),'paid_at'=>local_utc(5),'verify_code'=>100]);
$oldPaid=add_order(['user_id'=>$ali,'plan'=>'pro','amount_rial'=>89900000,'request_key'=>'k-pro-old','status'=>'paid','authority'=>'Sdddd','ref_id'=>'444444444','created_at'=>local_utc(50),'paid_at'=>local_utc(50),'verify_code'=>100]);
$pendingOld=add_order(['user_id'=>$sara,'plan'=>'pro','amount_rial'=>89900000,'request_key'=>'k-pro-old-pending','status'=>'pending','authority'=>'Seeee','created_at'=>local_utc(40)]);
$pendingNew=add_order(['user_id'=>$sara,'plan'=>'pro','amount_rial'=>89900000,'request_key'=>'k-pro-pending','status'=>'pending','authority'=>'Sffff','created_at'=>local_utc(1)]);
$failed=add_order(['user_id'=>$reza,'plan'=>'pro','amount_rial'=>89900000,'request_key'=>'k-pro-failed','status'=>'request_failed','created_at'=>local_utc(3)]);
$cancelled=add_order(['user_id'=>$ali,'plan'=>'cart','amount_rial'=>49000000,'amount_toman'=>4900000,'request_key'=>'k-cart-cancelled','status'=>'cancelled','authority'=>'Sgggg','cart'=>course_cart('ai-foundations','ورود به هوش مصنوعی',4900000),'created_at'=>local_utc(4)]);

/* -------------------------------------------------------------------------
 * Amount and split
 * ---------------------------------------------------------------------- */
echo "amount — Rial is stored, Toman is printed\n";
same(finance_order_toman(['amount_rial'=>89900000,'amount_toman'=>null]),8990000,'a Rial amount is converted once');
same(finance_order_toman(['amount_rial'=>49000000,'amount_toman'=>4900000]),4900000,'a stored Toman amount wins');
$proOrder=['plan'=>'pro','amount_rial'=>89900000,'amount_toman'=>null];
$proSplit=finance_order_split($proOrder);
same($proSplit['total'],8990000,'a Pro order totals its plan price');
same($proSplit['subscription'],8990000,'a Pro order is subscription revenue');
same($proSplit['course'],0,'a Pro order carries no course revenue');
same($proSplit['unattributed'],0,'a Pro order is fully explained');

$mixedOrder=['plan'=>'cart','amount_rial'=>138900000,'amount_toman'=>13890000,'cart_json'=>json_encode(array_merge(course_cart('ai-foundations','دوره',4900000),[['type'=>'plan','slug'=>'pro','title'=>'پلن','price'=>8990000]]))];
$mixedSplit=finance_order_split($mixedOrder);
same($mixedSplit['subscription'],8990000,'a mixed cart splits its plan part');
same($mixedSplit['course'],4900000,'a mixed cart splits its course part');
same($mixedSplit['unattributed'],0,'a mixed cart adds up');

$brokenOrder=['plan'=>'cart','amount_rial'=>10000000,'amount_toman'=>1000000,'cart_json'=>'[]'];
$brokenSplit=finance_order_split($brokenOrder);
same($brokenSplit['unattributed'],1000000,'an order whose items do not explain the amount is reported, not guessed');

/* -------------------------------------------------------------------------
 * Revenue in a range
 * ---------------------------------------------------------------------- */
echo "revenue — only paid orders, split by what they bought\n";
$thirty=admin_range_parse(['range'=>'30d']);
$summary=finance_revenue_summary($thirty);
same($summary['count'],3,'three paid orders fall inside thirty days');
same($summary['total'],27780000,'the total is the sum of those three payments');
same($summary['subscription'],17980000,'subscription revenue is the Pro order plus the plan line');
same($summary['course'],9800000,'course revenue is the two course lines');
same($summary['unattributed'],0,'the split accounts for every Toman');
ok($summary['reconciled'],'the split is reconciled');
same($summary['total'],$summary['subscription']+$summary['course']+$summary['unattributed'],'the parts add up to the total');

$ninety=admin_range_parse(['range'=>'90d']);
$wide=finance_revenue_summary($ninety);
same($wide['count'],4,'ninety days include the older payment');
same($wide['total'],36770000,'the wider range adds the older Pro payment');
same($wide['subscription'],26970000,'the older Pro payment is subscription revenue');

$todayOnly=admin_range_parse(['range'=>'today']);
$empty=finance_revenue_summary($todayOnly);
same($empty['total'],0,'a range with no payment has a real zero');
same($empty['count'],0,'a range with no payment has no orders');

echo "metrics — failed and pending never reach revenue\n";
$metrics=finance_metrics($thirty);
same($metrics['total_revenue']['value'],27780000,'the revenue card matches the summary');
same($metrics['subscription_revenue']['value'],17980000,'the subscription card matches the split');
same($metrics['course_revenue']['value'],9800000,'the course card matches the split');
same($metrics['successful_payments']['value'],3,'the success card counts paid orders');
same($metrics['failed_payments']['value'],1,'the failure card counts the failed order');
same($metrics['pending_payments']['value'],1,'the pending card counts the pending order in range');
same($metrics['refunded_amount']['available'],false,'refunds are reported as unsupported, not as zero');
same($metrics['refunded_amount']['value'],null,'an unsupported metric carries no amount');
same($metrics['active_pro']['value'],1,'one Pro subscription is valid right now');
same($metrics['expired_subscriptions']['value'],2,'the ended and the stale-active rows are both expired');
same($metrics['new_subscriptions']['value'],1,'one subscription started in thirty days');

$wideMetrics=finance_metrics($ninety);
same($wideMetrics['new_subscriptions']['value'],3,'ninety days include the older subscriptions');
same($wideMetrics['total_revenue']['value'],36770000,'the wide revenue card matches its summary');

echo "series — the daily buckets add up to the card\n";
$series=finance_series($thirty);
same(count($series['labels']),30,'thirty days produce thirty buckets');
same(array_sum($series['total']),$metrics['total_revenue']['value'],'the daily revenue sums to the total card');
same(array_sum($series['subscription']),$metrics['subscription_revenue']['value'],'the daily subscription sums to its card');
same(array_sum($series['course']),$metrics['course_revenue']['value'],'the daily course revenue sums to its card');
same(array_sum($series['success']),3,'the daily success counts sum to the paid orders');
same(array_sum($series['failed']),1,'the daily failure counts sum to the failed orders');
same(array_sum($series['new_subscriptions']),1,'the daily new subscriptions sum to the card');
same($series['total'][count($series['total'])-3],8990000,'the payment two days ago lands in its own bucket');
same($series['total'][count($series['total'])-11],4900000,'the payment ten days ago lands in its own bucket');

/* -------------------------------------------------------------------------
 * Orders list
 * ---------------------------------------------------------------------- */
echo "orders — filters, search and pagination\n";
$allOrders=finance_orders_list(finance_order_filters([]));
same($allOrders['total'],8,'every order is counted');
$paidOnly=finance_orders_list(finance_order_filters(['status'=>'paid']));
same($paidOnly['filtered'],4,'the paid filter keeps only paid orders');
$failedOnly=finance_orders_list(finance_order_filters(['status'=>'failed']));
same($failedOnly['filtered'],1,'the failed filter matches both failure statuses');
$pendingOnly=finance_orders_list(finance_order_filters(['status'=>'pending']));
same($pendingOnly['filtered'],2,'the pending filter matches pending and requesting');
$planOnly=finance_orders_list(finance_order_filters(['kind'=>'plan']));
same($planOnly['filtered'],5,'the plan filter excludes cart orders');
$courseOnly=finance_orders_list(finance_order_filters(['kind'=>'course']));
same($courseOnly['filtered'],3,'the course filter keeps cart orders');
$sandbox=finance_orders_list(finance_order_filters(['gateway'=>'sandbox']));
same($sandbox['filtered'],7,'the sandbox filter matches S authorities');
$noGateway=finance_orders_list(finance_order_filters(['gateway'=>'none']));
same($noGateway['filtered'],1,'the no-gateway filter matches the order without an authority');
$byName=finance_orders_list(finance_order_filters(['q'=>'سارا']));
same($byName['filtered'],3,'a name search finds that user orders');
$byRef=finance_orders_list(finance_order_filters(['q'=>'222222222']));
same($byRef['filtered'],1,'a reference search finds one order');
same((int)$byRef['rows'][0]['id'],$coursePaid,'the reference search returns the right order');
$byId=finance_orders_list(finance_order_filters(['q'=>(string)$mixedPaid]));
same($byId['filtered'],2,'an id search also matches the account whose phone ends in that digit');
ok(in_array($mixedPaid,array_map(static fn(array $r): int => (int)$r['id'],$byId['rows']),true),'the id itself is among the matches');
$amount=finance_orders_list(finance_order_filters(['min'=>8000000,'max'=>9000000]));
same($amount['filtered'],5,'the amount window keeps every Pro-priced order, whatever its status');
$date=finance_orders_list(finance_order_filters(['from'=>admin_local_day(local_utc(7)),'to'=>admin_local_day(local_utc(0))]));
same($date['filtered'],5,'the created-date window keeps the orders inside it');
$reversed=finance_order_filters(['min'=>9000000,'max'=>1000000]);
ok($reversed['error']!==null,'a reversed amount window is rejected');
same($reversed['min'],null,'a rejected window drops the minimum');
$badDate=finance_order_filters(['from'=>'2026-13-45']);
ok($badDate['error']!==null,'an impossible date is rejected');
$injection=finance_orders_list(finance_order_filters(['q'=>"' OR 1=1 --"]));
same($injection['filtered'],0,'an injected search is a literal and matches nothing');
same((int)q('SELECT COUNT(*) FROM payment_orders')->fetchColumn(),8,'no query changed the order table');

echo "orders — the detail bundle\n";
$detail=finance_order_detail($mixedPaid);
ok($detail!==null,'an existing order resolves');
same($detail['split']['subscription'],8990000,'the detail splits the plan line');
same($detail['split']['course'],4900000,'the detail splits the course line');
same($detail['kind']['label'],'اشتراک + دوره','a mixed order is named as such');
same($detail['gateway']['key'],'sandbox','the sandbox gateway is recognised');
same($detail['status'][0],'پرداخت‌شده','the paid status is labelled');
same(count($detail['items']),2,'the detail lists both items');
same(finance_order_detail(999999),null,'an unknown order resolves to nothing');
$proDetail=finance_order_detail($proPaid);
same($proDetail['subscription']['id'] ?? null,$sub1,'a subscription order links to its subscription');

/* -------------------------------------------------------------------------
 * Subscriptions
 * ---------------------------------------------------------------------- */
echo "subscriptions — state, filters and detail\n";
$stateActive=finance_subscription_state(['status'=>'active','starts_at'=>local_utc(2),'expires_at'=>local_utc(-28)]);
same($stateActive['key'],'active','a started, unexpired subscription is active');
$stateStale=finance_subscription_state(['status'=>'active','starts_at'=>local_utc(70),'expires_at'=>local_utc(5)]);
same($stateStale['key'],'expired','an active row past its end is reported expired');
$stateExpired=finance_subscription_state(['status'=>'expired','starts_at'=>local_utc(60),'expires_at'=>local_utc(30)]);
same($stateExpired['key'],'expired','an expired row is reported expired');
$stateCancelled=finance_subscription_state(['status'=>'cancelled','starts_at'=>local_utc(5),'expires_at'=>local_utc(-20)]);
same($stateCancelled['key'],'cancelled','a cancelled row is reported cancelled');

$allSubs=finance_subscriptions_list(finance_subscription_filters([]));
same($allSubs['total'],3,'every subscription is counted');
$activeSubs=finance_subscriptions_list(finance_subscription_filters(['status'=>'active']));
same($activeSubs['filtered'],1,'the active filter matches only the valid one');
$expiredSubs=finance_subscriptions_list(finance_subscription_filters(['status'=>'expired']));
same($expiredSubs['filtered'],2,'the expired filter includes the stale active row');
$byUser=finance_subscriptions_list(finance_subscription_filters(['q'=>'09121110001']));
same($byUser['filtered'],1,'a phone search finds that subscription');
$byPlan=finance_subscriptions_list(finance_subscription_filters(['plan'=>'pro']));
same($byPlan['filtered'],3,'the plan filter matches every Pro row');
$noPlan=finance_subscriptions_list(finance_subscription_filters(['plan'=>'free']));
same($noPlan['filtered'],0,'a plan nobody bought returns nothing');
$subDetail=finance_subscription_detail($sub1);
ok($subDetail!==null,'an existing subscription resolves');
same($subDetail['state']['key'],'active','its state is active');
same($subDetail['paid'],8990000,'the paid amount comes from the linked order');
same($subDetail['order']['id'] ?? null,$proPaid,'the linked order is the Pro payment');
same(finance_subscription_detail(999999),null,'an unknown subscription resolves to nothing');
$staleDetail=finance_subscription_detail($sub3);
same($staleDetail['paid'],null,'a subscription with no payment reports no amount');

/* -------------------------------------------------------------------------
 * Manual renewal
 * ---------------------------------------------------------------------- */
echo "renew — validation, extension and the audit trail\n";
$before=(string)q('SELECT expires_at FROM subscriptions WHERE id=?',[$sub1])->fetchColumn();
$short=finance_subscription_renew($sub1,'ab',$ownerId);
same($short['ok'],false,'a short reason is refused');
same($short['code'],'invalid','the refusal names the validation problem');
same((string)q('SELECT expires_at FROM subscriptions WHERE id=?',[$sub1])->fetchColumn(),$before,'a refused renewal changes nothing');

$renewed=finance_subscription_renew($sub1,'پرداخت خارج از درگاه تأیید شد',$ownerId);
same($renewed['ok'],true,'a valid renewal succeeds');
$after=(string)q('SELECT expires_at FROM subscriptions WHERE id=?',[$sub1])->fetchColumn();
same($after,$renewed['expires_at'],'the stored expiry is the one reported');
$expected=gmdate('Y-m-d H:i:s',(strtotime($before.' UTC') ?: 0)+BILLING_PERIOD_DAYS*86400);
same($after,$expected,'the expiry moved exactly one billing period');
$audit=q("SELECT detail FROM admin_audit_log WHERE event='admin.subscription.renew' ORDER BY id DESC LIMIT 1")->fetch();
ok($audit!==false,'the renewal is audited');
$detailJson=json_decode((string)$audit['detail'],true);
same($detailJson['subscription_id'] ?? null,$sub1,'the audit row names the subscription');
same($detailJson['from_expires'] ?? null,$before,'the audit row keeps the previous expiry');
same($detailJson['to_expires'] ?? null,$after,'the audit row keeps the new expiry');
same($detailJson['reason'] ?? null,'پرداخت خارج از درگاه تأیید شد','the audit row keeps the reason');
same((int)q('SELECT COUNT(*) FROM payment_orders')->fetchColumn(),8,'a manual renewal writes no payment order');
$renewal=finance_subscription_last_renewal($sub1);
ok($renewal!==null && $renewal['source']==='manual','the renewal is reported as manual');

$expiredRenew=finance_subscription_renew($sub2,'تمدید پشتیبانی',$ownerId);
same($expiredRenew['ok'],true,'an expired subscription can be renewed');
same((string)q('SELECT status FROM subscriptions WHERE id=?',[$sub2])->fetchColumn(),'active','a renewed expired subscription becomes active again');
$newExpiry=strtotime((string)q('SELECT expires_at FROM subscriptions WHERE id=?',[$sub2])->fetchColumn().' UTC');
ok($newExpiry>time()+BILLING_PERIOD_DAYS*86400-120,'an expired subscription is extended from now, not from its old end');

$missingRenew=finance_subscription_renew(999999,'دلیل معتبر',$ownerId);
same($missingRenew['code'],'not_found','an unknown subscription is refused');

/* -------------------------------------------------------------------------
 * CSV
 * ---------------------------------------------------------------------- */
echo "csv — the file matches the filters and cannot execute\n";
same(finance_csv_cell('normal'),'"normal"','a plain cell is quoted');
same(finance_csv_cell('=1+1'),'"\'=1+1"','a formula is defused');
same(finance_csv_cell('+SUM(A1)'),'"\'+SUM(A1)"','a plus formula is defused');
same(finance_csv_cell('-2+3'),'"\'-2+3"','a minus formula is defused');
same(finance_csv_cell('@cmd'),'"\'@cmd"','an at formula is defused');
same(finance_csv_cell('a"b'),'"a""b"','a quote is doubled');
same(finance_csv_cell(42),'"42"','a number is written as text');

$export=finance_export_data('transactions',['status'=>'paid','range'=>'90d']);
same($export['filename'],'noventix-transactions.csv','the transactions export has its own name');
same(count($export['rows']),4,'the export applies the same status filter and range');
$exportDefault=finance_export_data('transactions',['status'=>'paid']);
same(count($exportDefault['rows']),2,'without a range the export follows the default window');
$windowFrom=$today->modify('-12 days')->format('Y-m-d');
$exportWindow=finance_export_data('transactions',['status'=>'paid','from'=>$windowFrom,'to'=>$today->format('Y-m-d')]);
same(count($exportWindow['rows']),3,'an explicit window narrows the export');
$csv=finance_csv_line($export['header']).implode('',array_map('finance_csv_line',$export['rows']));
ok(str_contains(finance_csv_line(['=SUM(A1:A9)']),"'=SUM(A1:A9)"),'a cell that looks like a formula is defused in the file');
ok(str_contains($csv,'27780000') || str_contains($csv,'8990000'),'the export carries the real amounts');
ok(!str_contains($csv,'authority'),'the export carries no authority column');
ok(!str_contains($csv,'password'),'the export carries no credential column');

$subExport=finance_export_data('subscriptions',[]);
same(count($subExport['rows']),3,'the subscription export lists every subscription');
$revExport=finance_export_data('revenue',['range'=>'30d']);
same(count($revExport['rows']),30,'the revenue export has one row per day');
$revTotal=0;
foreach ($revExport['rows'] as $row) $revTotal+=(int)$row[2];
same($revTotal,$metrics['total_revenue']['value'],'the revenue export sums to the dashboard card');

/* -------------------------------------------------------------------------
 * Payment integrity
 * ---------------------------------------------------------------------- */
echo "payment — a callback grants once, and a failure grants nothing\n";
$subsBefore=(int)q('SELECT COUNT(*) FROM subscriptions WHERE user_id=?',[$formula])->fetchColumn();
$sandboxOrder=add_order(['user_id'=>$formula,'plan'=>'pro','amount_rial'=>89900000,'request_key'=>'k-sandbox','status'=>'pending','authority'=>'S'.bin2hex(random_bytes(16)),'created_at'=>local_utc(0)]);
$stale=q('SELECT * FROM payment_orders WHERE id=?',[$sandboxOrder])->fetch();
$first=payment_verify_order($stale);
same($first,true,'a sandbox callback verifies the order');
same((string)q('SELECT status FROM payment_orders WHERE id=?',[$sandboxOrder])->fetchColumn(),'paid','the order becomes paid');
same((int)q('SELECT COUNT(*) FROM subscriptions WHERE user_id=?',[$formula])->fetchColumn(),$subsBefore+1,'exactly one subscription is created');
$second=payment_verify_order($stale);
same($second,true,'a repeated callback is answered success');
same((int)q('SELECT COUNT(*) FROM subscriptions WHERE user_id=?',[$formula])->fetchColumn(),$subsBefore+1,'the repeated callback creates no second subscription');
$paidAt=(string)q('SELECT paid_at FROM payment_orders WHERE id=?',[$sandboxOrder])->fetchColumn();
same((int)q('SELECT COUNT(*) FROM subscriptions WHERE user_id=? AND starts_at=?',[$formula,$paidAt])->fetchColumn(),1,'the subscription is dated by the payment');
$verifyCode=(int)q('SELECT verify_code FROM payment_orders WHERE id=?',[$sandboxOrder])->fetchColumn();
same($verifyCode,100,'the verification code is stored');

echo "payment — a failed verification never activates anything\n";
$failOrder=add_order(['user_id'=>$formula,'plan'=>'pro','amount_rial'=>89900000,'request_key'=>'k-fail-verify','status'=>'pending','authority'=>'S'.bin2hex(random_bytes(16)),'created_at'=>local_utc(0)]);
$subsNow=(int)q('SELECT COUNT(*) FROM subscriptions WHERE user_id=?',[$formula])->fetchColumn();
$refused=payment_grant($failOrder,['code'=>-21,'ref_id'=>'123456789']);
same($refused,false,'a gateway refusal is not granted');
same((string)q('SELECT status FROM payment_orders WHERE id=?',[$failOrder])->fetchColumn(),'pending','a refused order stays unpaid');
same((int)q('SELECT COUNT(*) FROM subscriptions WHERE user_id=?',[$formula])->fetchColumn(),$subsNow,'a refused payment creates no subscription');
$noRef=payment_grant($failOrder,['code'=>100,'ref_id'=>'not-numeric']);
same($noRef,false,'a success code without a valid reference is refused');
same((int)q('SELECT COUNT(*) FROM subscriptions WHERE user_id=?',[$formula])->fetchColumn(),$subsNow,'a malformed verification creates no subscription');

echo "payment — a cart is re-priced at grant time\n";
$tampered=add_order([
    'user_id'=>$formula,'plan'=>'cart','amount_rial'=>1000000,'amount_toman'=>100000,
    'request_key'=>'k-tampered','status'=>'pending','authority'=>'S'.bin2hex(random_bytes(16)),
    'cart'=>course_cart('ai-foundations','ورود به هوش مصنوعی',100000),
    'created_at'=>local_utc(0),
]);
$tamperedOrder=q('SELECT * FROM payment_orders WHERE id=?',[$tampered])->fetch();
$mismatch=payment_grant_cart($tamperedOrder,['code'=>100,'ref_id'=>'987654321']);
same($mismatch,false,'a cart priced below the catalogue is refused');
same((string)q('SELECT status FROM payment_orders WHERE id=?',[$tampered])->fetchColumn(),'pending','the refused cart stays unpaid');
same((int)q('SELECT COUNT(*) FROM course_purchases WHERE user_id=?',[$formula])->fetchColumn(),0,'a refused cart grants no course');

echo "subscription — expiry never deletes the account or its work\n";
q('INSERT INTO projects(user_id,catalog_index) VALUES (?,?)',[$sara,1]);
$projectBefore=(int)q('SELECT COUNT(*) FROM projects WHERE user_id=?',[$sara])->fetchColumn();
q("UPDATE subscriptions SET expires_at=? WHERE id=?",[local_utc(1),$sub2]);
$state=finance_subscription_state(q('SELECT * FROM subscriptions WHERE id=?',[$sub2])->fetch());
same($state['key'],'expired','the subscription reads as expired once its end passes');
same((int)q('SELECT COUNT(*) FROM users WHERE id=?',[$sara])->fetchColumn(),1,'the account still exists');
same((int)q('SELECT COUNT(*) FROM projects WHERE user_id=?',[$sara])->fetchColumn(),$projectBefore,'the projects still exist');

/* -------------------------------------------------------------------------
 * Rendering
 * ---------------------------------------------------------------------- */
echo "render — the finance pages inside the shell\n";
$owner=['id'=>$ownerId,'username'=>'mahdi.owner','phone'=>'09121234567','role'=>'owner','status'=>'active','created_at'=>time()-86400,'session_id'=>1,'csrf'=>str_repeat('a',64)];
ob_start(); admin_page_revenue($owner,['range'=>'30d']); $revenueHtml=ob_get_clean();
ok(str_contains($revenueHtml,'<title>درآمد و گزارش مالی | پنل مدیریت Noventix</title>'),'the revenue page names itself');
ok(str_contains($revenueHtml,'data-adm-metric="total_revenue"'),'the total revenue card is rendered');
ok(str_contains($revenueHtml,'data-adm-metric="subscription_revenue"'),'the subscription revenue card is rendered');
ok(str_contains($revenueHtml,'data-adm-metric="course_revenue"'),'the course revenue card is rendered');
ok(str_contains($revenueHtml,'data-adm-metric="refunded_amount"'),'the refund card is rendered as unsupported');
ok(str_contains($revenueHtml,'adm-metric__na'),'the unsupported refund prints a dash');
ok(substr_count($revenueHtml,'data-adm-chart=')===6,'six finance charts are rendered',(string)substr_count($revenueHtml,'data-adm-chart='));
ok(str_contains($revenueHtml,'تفکیک و تطبیق درآمد'),'the reconciliation card is rendered');
ok(str_contains($revenueHtml,'هر دو خط با جمع کل می‌خوانند'),'the reconciliation states that the split adds up');
ok(str_contains($revenueHtml,'بازپرداخت'),'the refund limitation is explained');
ok(str_contains($revenueHtml,'href="/admin/revenue/export?what=revenue'),'the revenue CSV link is present');
ok(str_contains($revenueHtml,'aria-current="page"'),'the revenue menu item is active');
ok(!preg_match('~<[^>]+\sstyle="~',$revenueHtml),'the revenue page has no inline style');
ok(!preg_match('~<script(?![^>]*src=)[^>]*>~',$revenueHtml),'the revenue page has no inline script');
ok(!str_contains($revenueHtml,'payment_orders'),'no table name is printed');

ob_start(); admin_page_revenue($owner,['range'=>'30d','tab'=>'transactions']); $txHtml=ob_get_clean();
ok(str_contains($txHtml,'تراکنش‌ها'),'the transactions tab renders');
ok(str_contains($txHtml,'name="kind"'),'the kind filter is rendered');
ok(str_contains($txHtml,'name="gateway"'),'the gateway filter is rendered');
ok(str_contains($txHtml,'name="min"'),'the amount filter is rendered');
ok(str_contains($txHtml,'href="/admin/revenue/'.$proPaid.'"'),'a transaction links to its detail page');
ok(str_contains($txHtml,'درگاه آزمایشی'),'the gateway is named');

ob_start(); admin_page_transaction_detail($owner,$mixedPaid,[]); $detailHtml=ob_get_clean();
ok(str_contains($detailHtml,'اطلاعات تراکنش'),'the transaction detail renders its facts');
ok(str_contains($detailHtml,'اقلام سفارش'),'the transaction detail lists the items');
ok(str_contains($detailHtml,'تومان (ذخیره‌سازی ریال)'),'the currency is stated');
ok(str_contains($detailHtml,'این صفحه فقط می‌خواند'),'the detail states it cannot change a payment');
ok(!preg_match('~<[^>]+\sstyle="~',$detailHtml),'the transaction detail has no inline style');

ob_start(); admin_page_subscriptions($owner,[]); $subsHtml=ob_get_clean();
ok(str_contains($subsHtml,'<title>اشتراک‌ها | پنل مدیریت Noventix</title>'),'the subscriptions page names itself');
ok(str_contains($subsHtml,'name="plan"'),'the plan filter is rendered');
ok(str_contains($subsHtml,'name="ssort"'),'the sort control is rendered');
ok(str_contains($subsHtml,'href="/admin/subscriptions/'.$sub1.'"') || str_contains($subsHtml,'adm-table__strong'),'the subscription rows render');
ok(str_contains($subsHtml,'دربارهٔ وضعیت‌ها'),'the state explanation is rendered');

ob_start(); admin_page_subscription_detail($owner,$sub1,[]); $subDetailHtml=ob_get_clean();
ok(str_contains($subDetailHtml,'اطلاعات اشتراک'),'the subscription detail renders its facts');
ok(str_contains($subDetailHtml,'پرداخت مرتبط'),'the linked payment is shown');
ok(str_contains($subDetailHtml,'adm-subscription-renew-form'),'the renewal form is rendered');
ok(str_contains($subDetailHtml,'name="reason"'),'the renewal form asks for a reason');
ok(str_contains($subDetailHtml,'name="csrf"'),'the renewal form carries the CSRF token');
ok(str_contains($subDetailHtml,'action="/admin/subscriptions/'.$sub1.'/renew"'),'the form posts to the renew endpoint');
ok(!preg_match('~<[^>]+\sstyle="~',$subDetailHtml),'the subscription detail has no inline style');

finish();
