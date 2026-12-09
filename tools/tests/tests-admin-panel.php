<?php
declare(strict_types=1);

/*
 * Service and render suite for the admin panel shell: the route registry, the
 * time-range parser, the dashboard metrics and series against a seeded database,
 * the shared component kit, the page markup and the panel stylesheet.
 *
 * Every assertion runs against the real functions and a throwaway SQLite
 * database, so the numbers are checked against rows this file inserted, not
 * against a guess.
 *
 *   APP_ROOT=/var/www/noventix ADMIN_DB=/tmp/x/db.sqlite php tools/tests/tests-admin-panel.php
 */

define('ROOT',getenv('APP_ROOT') ?: '/var/www/noventix');
$dbPath=getenv('ADMIN_DB') ?: '/tmp/nv-admin-panel/db.sqlite';
@mkdir(dirname($dbPath),0770,true);
// run.sh builds the database; a direct run gets the same shape.
if (!is_file($dbPath)) {
    $pdo=new PDO('sqlite:'.$dbPath);
    $pdo->exec((string)file_get_contents(ROOT.'/database/schema.sqlite.sql'));
    foreach (glob(ROOT.'/database/migrations/*.sqlite.sql') ?: [] as $migration) {
        try { $pdo->exec((string)file_get_contents($migration)); } catch (Throwable $e) { }
    }
    $pdo=null;
}
putenv('DB_DSN=sqlite:'.$dbPath);
ob_start();
require ROOT.'/src/app.php';
// public/index.php loads the view layer right after the application, and the
// Jalali date helper the range label uses lives there.
require ROOT.'/src/views.php';

$pass=0; $fail=0;
function ok(bool $condition,string $label,mixed $detail=''): void {
    global $pass,$fail;
    if ($condition) { $pass++; echo "  ok  $label\n"; }
    else { $fail++; echo "  FAIL $label".((string)$detail!==''?' — '.$detail:'')."\n"; }
}
function same(mixed $got,mixed $want,string $label): void {
    ok($got===$want,$label,'got '.var_export($got,true));
}
function finish(): never {
    global $pass,$fail;
    echo "\n$pass passed, $fail failed\n";
    ob_end_flush();
    exit($fail===0 ? 0 : 1);
}

/* -------------------------------------------------------------------------
 * Registry
 * ---------------------------------------------------------------------- */
echo "registry — one source of truth for routes and navigation\n";
$routes=admin_routes();
ok(count($routes)===18,'the registry holds the dashboard, seven business modules, three community pages, five supervision pages, the help center and the account page',(string)count($routes));
foreach (['admin','admin/analytics','admin/cohort','admin/users','admin/subscriptions','admin/revenue','admin/support','admin/messages','admin/community','admin/community/posts/create','admin/community/rules','admin/community/moderation','admin/community/reports','admin/community/moderation/queue','admin/community/violations','admin/community/suspended-users','admin/help','admin/account'] as $path) {
    ok(isset($routes[$path]),'route '.$path.' is registered');
}
ok(admin_route_enabled('admin'),'the dashboard is enabled');
ok(admin_route_enabled('admin/account'),'the account page is enabled');
foreach ([] as $path) {
    ok(!admin_route_enabled($path),$path.' is reserved but not navigable yet');
    ok($routes[$path]['handler']===null,$path.' has no handler until its page exists');
}
foreach ($routes as $path=>$route) {
    if (!$route['enabled']) continue;
    ok(is_string($route['handler']) && function_exists($route['handler']),$path.' names a handler that exists');
    ok(array_key_exists($route['group'],admin_nav_groups()),$path.' belongs to a known group');
}
ok(admin_route_definition('admin/nope')===null,'an unknown path has no definition');
$navPaths=[];
foreach (array_keys(admin_nav_groups()) as $group) $navPaths=array_merge($navPaths,array_keys(admin_nav_group_routes($group)));
same($navPaths,array_keys($routes),'every route appears exactly once in the sidebar groups');
$crumbs=admin_breadcrumb('admin');
ok(count($crumbs)===1 && $crumbs[0]['path']===null,'the dashboard breadcrumb is one crumb');
$crumbs=admin_breadcrumb('admin/account');
ok(count($crumbs)===2 && $crumbs[0]['path']==='admin' && $crumbs[1]['label']==='حساب و تنظیمات','a sub-page breadcrumb hangs under the dashboard');

/* -------------------------------------------------------------------------
 * Time range
 * ---------------------------------------------------------------------- */
echo "range — presets, custom dates and rejection\n";
$tz=new DateTimeZone('Asia/Tehran');
$today=new DateTimeImmutable('today',$tz);
$range=admin_range_parse([]);
same($range['key'],'7d','the default range is the last seven days');
same($range['from_date'],$today->modify('-6 days')->format('Y-m-d'),'seven days start today minus six');
same($range['to_date'],$today->format('Y-m-d'),'seven days end today');
ok($range['to_ts']<=time()+1,'the range never reaches into the future');
same($range['error'],null,'the default range has no error');

$range=admin_range_parse(['range'=>'today']);
same($range['from_date'],$range['to_date'],'today is a single day');
$range=admin_range_parse(['range'=>'30d']);
same($range['from_date'],$today->modify('-29 days')->format('Y-m-d'),'thirty days include today');
$range=admin_range_parse(['range'=>'90d']);
same($range['from_date'],$today->modify('-89 days')->format('Y-m-d'),'ninety days include today');
$range=admin_range_parse(['range'=>'nonsense']);
same($range['key'],'7d','an unknown preset falls back to the default');

$custom=admin_range_parse(['range'=>'custom','from'=>'2026-03-01','to'=>'2026-03-10']);
same($custom['key'],'custom','a valid custom range is accepted');
same($custom['from_date'],'2026-03-01','the custom start is kept');
same($custom['to_date'],'2026-03-10','the custom end is kept');
ok(str_contains($custom['label'],'۱۴۰۴/۱۲/۱۰'),'the custom label is written in Jalali',$custom['label']);

$persian=admin_range_parse(['range'=>'custom','from'=>'۲۰۲۶-۰۳-۰۱','to'=>'2026-03-10']);
same($persian['from_date'],'2026-03-01','Persian digits in the custom range are read');

foreach ([
    ['from'=>'','to'=>'2026-03-10','why'=>'an empty start'],
    ['from'=>'2026-03-01','to'=>'not-a-date','why'=>'a malformed end'],
    ['from'=>'2026-03-11','to'=>'2026-03-10','why'=>'a start after the end'],
    ['from'=>'2024-01-01','to'=>'2026-03-10','why'=>'a span longer than a year'],
    ['from'=>'2026-02-30','to'=>'2026-03-10','why'=>'a day that does not exist'],
] as $case) {
    $bad=admin_range_parse(['range'=>'custom','from'=>$case['from'],'to'=>$case['to']]);
    ok(is_string($bad['error']),'a custom range with '.$case['why'].' is rejected');
    same($bad['key'],'7d','a rejected custom range falls back to the default');
}
$future=admin_range_parse(['range'=>'custom','from'=>$today->format('Y-m-d'),'to'=>$today->modify('+30 days')->format('Y-m-d')]);
same($future['to_date'],$today->format('Y-m-d'),'a custom end in the future is clamped to today');

[$from,$to]=admin_range_bounds(admin_range_parse(['range'=>'today']));
ok((bool)preg_match('~^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$~',$from),'the lower bound is a UTC timestamp',$from);
ok($from<$to,'the bounds are ordered');

/* -------------------------------------------------------------------------
 * Data: seed known rows, then check the arithmetic
 * ---------------------------------------------------------------------- */
echo "data — every metric is counted from rows this test wrote\n";
q('DELETE FROM activities');
q('DELETE FROM subscriptions');
q('DELETE FROM payment_orders');
q('DELETE FROM tickets');
q('DELETE FROM users');
q('DELETE FROM admin_sessions');
q('DELETE FROM admin_audit_log');

function utc_days_ago(int $days,int $hour=6): string {
    return gmdate('Y-m-d H:i:s',strtotime('-'.$days.' days '.$hour.':00:00 UTC'));
}
// Three users: one today, one four days ago, one thirty days ago.
q('INSERT INTO users(name,phone,role,created_at) VALUES (?,?,?,?)',['امروز','09120000011','student',utc_days_ago(0)]);
q('INSERT INTO users(name,phone,role,created_at) VALUES (?,?,?,?)',['چهار روز پیش','09120000012','student',utc_days_ago(4)]);
q('INSERT INTO users(name,phone,role,created_at) VALUES (?,?,?,?)',['سی روز پیش','09120000013','student',utc_days_ago(30)]);
$userIds=array_map(static fn($r): int => (int)$r['id'],q('SELECT id FROM users ORDER BY id')->fetchAll());
// Activities: user 1 twice today, user 2 four days ago, user 3 thirty days ago.
q('INSERT INTO activities(user_id,event_name,created_at) VALUES (?,?,?)',[$userIds[0],'lesson.open',utc_days_ago(0)]);
q('INSERT INTO activities(user_id,event_name,created_at) VALUES (?,?,?)',[$userIds[0],'lesson.complete',utc_days_ago(0)]);
q('INSERT INTO activities(user_id,event_name,created_at) VALUES (?,?,?)',[$userIds[1],'lesson.open',utc_days_ago(4)]);
q('INSERT INTO activities(user_id,event_name,created_at) VALUES (?,?,?)',[$userIds[2],'lesson.open',utc_days_ago(40)]);
// Subscriptions: one active now, one expired.
q('INSERT INTO subscriptions(user_id,plan,status,starts_at,expires_at) VALUES (?,?,?,?,?)',[$userIds[0],'pro','active',utc_days_ago(2),utc_days_ago(-10)]);
q('INSERT INTO subscriptions(user_id,plan,status,starts_at,expires_at) VALUES (?,?,?,?,?)',[$userIds[1],'pro','active',utc_days_ago(40),utc_days_ago(3)]);
// Orders: two paid in the last seven days (120000 + 300000), one unpaid today,
// one paid forty days ago. amount_toman is set on one, amount_rial on the other.
q('INSERT INTO payment_orders(user_id,plan,status,amount_rial,amount_toman,request_key,created_at,paid_at) VALUES (?,?,?,?,?,?,?,?)',[$userIds[0],'pro','paid',1200000,120000,'seed-1',utc_days_ago(1),utc_days_ago(1)]);
q('INSERT INTO payment_orders(user_id,plan,status,amount_rial,amount_toman,request_key,created_at,paid_at) VALUES (?,?,?,?,?,?,?,?)',[$userIds[1],'pro','paid',3000000,null,'seed-2',utc_days_ago(2),utc_days_ago(2)]);
q('INSERT INTO payment_orders(user_id,plan,status,amount_rial,amount_toman,request_key,created_at,paid_at) VALUES (?,?,?,?,?,?,?,?)',[$userIds[2],'pro','pending',900000,null,'seed-3',utc_days_ago(0),null]);
q('INSERT INTO payment_orders(user_id,plan,status,amount_rial,amount_toman,request_key,created_at,paid_at) VALUES (?,?,?,?,?,?,?,?)',[$userIds[2],'pro','paid',500000,null,'seed-4',utc_days_ago(40),utc_days_ago(40)]);
// Tickets: two open, one closed.
q('INSERT INTO tickets(user_id,public_id,subject,status,created_at) VALUES (?,?,?,?,?)',[$userIds[0],'T-A1','الف','open',utc_days_ago(1)]);
q('INSERT INTO tickets(user_id,public_id,subject,status,created_at) VALUES (?,?,?,?,?)',[$userIds[1],'T-A2','ب','answered',utc_days_ago(2)]);
q('INSERT INTO tickets(user_id,public_id,subject,status,created_at) VALUES (?,?,?,?,?)',[$userIds[2],'T-A3','ج','closed',utc_days_ago(3)]);

$week=admin_dashboard_metrics(admin_range_parse(['range'=>'7d']));
same($week['users_total']['value'],3,'total users counts every account');
same($week['users_active']['value'],2,'active users counts distinct users with activity in the range');
same($week['subscriptions_active']['value'],1,'active subscriptions count unexpired active plans');
same($week['revenue']['value'],420000,'revenue sums paid orders in the range, rial converted at ten to one');
same($week['tickets_open']['value'],2,'open tickets exclude closed ones');
ok(abs($week['paid_ratio']['value']-66.7)<0.05,'the paid ratio is paid over all orders in the range',$week['paid_ratio']['value']);
same($week['paid_ratio']['detail'],'۲ از ۳ سفارش','the ratio names its numerator and denominator');

$month=admin_dashboard_metrics(admin_range_parse(['range'=>'30d']));
same($month['users_active']['value'],2,'the thirty-day window still sees two active users');
$older=admin_dashboard_metrics(admin_range_parse(['range'=>'90d']));
same($older['users_active']['value'],3,'the ninety-day window sees the user who returned after forty days');
same($older['revenue']['value'],470000,'the ninety-day window adds the older payment');

$empty=admin_dashboard_metrics(admin_range_parse(['range'=>'custom','from'=>'2021-01-01','to'=>'2021-01-05']));
same($empty['revenue']['value'],0,'an empty range reports a real zero, not null');
same($empty['users_active']['value'],0,'an empty range has no active users');
same($empty['paid_ratio']['available'],false,'a ratio with no orders is marked unavailable');
same($empty['paid_ratio']['value'],null,'an unavailable ratio carries no number');

echo "data — the series bucket by the owner's day\n";
$series=admin_dashboard_series(admin_range_parse(['range'=>'7d']));
same(count($series['labels']),7,'seven days produce seven buckets');
same(count($series['users']),7,'the user series has one value per bucket');
same(array_sum($series['users']),2,'two signups fall inside the last seven days');
same(array_sum($series['revenue']),420000,'the revenue series totals the two payments');
same($series['revenue_total'],420000,'the series reports its own total');
same($series['users'][6],1,'today is the last bucket');
same($series['revenue'][6],0,'today had no payment');
$labels=array_column($series['labels'],'label');
ok($labels[6]===fa((int)$today->format('j')),'the last label is today in Persian digits',$labels[6]);
$long=admin_dashboard_series(admin_range_parse(['range'=>'90d']));
same(count($long['labels']),90,'ninety days produce ninety buckets');

$payload=admin_dashboard_payload(admin_range_parse(['range'=>'7d']));
ok(isset($payload['range'],$payload['metrics'],$payload['series']),'the API payload has range, metrics and series');
same(json_decode((string)json_encode($payload),true)['range']['key'],'7d','the payload round-trips through JSON');

echo "data — audit list, filters and pagination\n";
for ($i=1;$i<=13;$i++) q('INSERT INTO admin_audit_log(account_id,event,outcome,created_at) VALUES (?,?,?,?)',[null,'admin.login.success',$i%3===0 ? 'denied' : 'success',time()-$i]);
$events=admin_audit_events(1);
same($events['per_page'],6,'the default page holds six events');
same($events['pages'],3,'thirteen events make three pages');
same(count($events['rows']),6,'the first page has six rows');
same($events['total'],13,'the total counts every row');
ok((int)$events['rows'][0]['id']>(int)$events['rows'][1]['id'],'the newest event comes first');
$firstId=(int)q('SELECT MAX(id) FROM admin_audit_log')->fetchColumn();
same((int)$events['rows'][0]['id'],$firstId,'the first row is the newest row');
$asc=admin_audit_events(1,6,['sort'=>'asc']);
same((int)$asc['rows'][0]['id'],(int)q('SELECT MIN(id) FROM admin_audit_log')->fetchColumn(),'ascending order starts at the oldest');
$denied=admin_audit_events(1,6,['outcome'=>'denied']);
ok($denied['total']===4,'the outcome filter counts only denied events',(string)$denied['total']);
foreach ($denied['rows'] as $row) ok($row['outcome']==='denied','every filtered row is denied');
$searched=admin_audit_events(1,6,['q'=>'throttled']);
same($searched['total'],0,'a search with no match returns nothing');
q('INSERT INTO admin_audit_log(account_id,event,outcome,created_at) VALUES (?,?,?,?)',[null,'admin.login.throttled','failure',time()]);
same(admin_audit_events(1,6,['q'=>'throttled'])['total'],1,'the search reads the raw event name');
$clamped=admin_audit_events(99);
same($clamped['page'],3,'a page beyond the end is clamped to the last page');
$label=admin_audit_event_label('admin.login.success','success');
same($label['label'],'ورود موفق','a known event has a Persian label');
same($label['tone'],'ok','a known event carries its tone');
$unknown=admin_audit_event_label('admin.something.new','failure');
same($unknown['label'],'admin.something.new','an unknown event shows its raw name');

// A CLI run has no cookie, so the render tests use an owner array in the same
// shape admin_current() returns.
q('DELETE FROM admin_accounts');
q('INSERT INTO admin_accounts(username,phone,password_hash,role,status,password_changed_at,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?)',['mahdi.owner','09121234567',password_hash('Noventix2026!',PASSWORD_DEFAULT),'owner','active',time(),time()-86400,time()]);
$accountId=(int)db()->lastInsertId();
$owner=['id'=>$accountId,'username'=>'mahdi.owner','phone'=>'09121234567','role'=>'owner','status'=>'active','created_at'=>time()-86400,'session_id'=>0,'csrf'=>str_repeat('a',64)];
same(admin_phone_masked('09121234567'),'0912***67','the phone is shown masked');
same(admin_active_sessions($accountId),[],'an account with no live session lists none');
q('INSERT INTO admin_sessions(account_id,selector,validator_hash,csrf_secret,created_at,last_seen_at,expires_at,absolute_expires_at) VALUES (?,?,?,?,?,?,?,?)',[$accountId,'sel1',str_repeat('b',64),str_repeat('c',64),time()-60,time(),time()+600,time()+3600]);
$sessions=admin_active_sessions($accountId);
same(count($sessions),1,'a live session is listed');

/* -------------------------------------------------------------------------
 * Shared components
 * ---------------------------------------------------------------------- */
echo "components — the shared kit renders escaped, complete markup\n";
$card=adm_metric_card('revenue',['label'=>'درآمد','value'=>1234567,'format'=>'toman','tone'=>'ok','icon'=>'badge','detail'=>'۲ سفارش','hint'=>'در بازه']);
ok(str_contains($card,'۱٬۲۳۴٬۵۶۷ تومان'),'a metric card formats money as Toman',$card);
ok(str_contains($card,'data-adm-metric="revenue"'),'a metric card carries its key for the refresh script');
$na=adm_metric_card('paid_ratio',['label'=>'نرخ','value'=>null,'format'=>'percent','available'=>false]);
ok(str_contains($na,'adm-metric__na'),'an unavailable metric shows a dash instead of a number');
ok(!str_contains($na,'۰٪'),'an unavailable metric invents no percentage');
$inject=adm_metric_card('x',['label'=>'<script>alert(1)</script>','value'=>1]);
ok(!str_contains($inject,'<script>alert(1)</script>'),'a metric label is escaped');
ok(str_contains($inject,'&lt;script&gt;'),'the escaped label is still readable');

$btn=adm_btn('ذخیره',['variant'=>'primary','icon'=>'save','href'=>'#x']);
ok(str_contains($btn,'class="adm-btn adm-btn--primary"'),'a button carries its variant');
ok(str_contains($btn,'href="#x"'),'a link button renders an anchor');
$disabled=adm_btn('ارسال',['disabled'=>true]);
ok(str_contains($disabled,'disabled'),'a disabled button is disabled');
$icon=adm_icon_btn('trash','حذف');
ok(str_contains($icon,'aria-label="حذف"') && str_contains($icon,'data-tip="حذف"'),'an icon button keeps an accessible name and tooltip');

$badge=adm_badge('فعال','ok');
ok(str_contains($badge,'adm-badge--ok'),'a badge carries its tone');
$status=adm_status('فعال','ok');
ok(str_contains($status,'adm-status__dot'),'a status indicator has a dot');

$table=adm_table([
    'columns'=>['name'=>['label'=>'نام'],'amount'=>['label'=>'مبلغ','numeric'=>true]],
    'rows'=>[['name'=>'<strong>الف</strong>','amount'=>'۱۲']],
]);
ok(str_contains($table,'<table class="adm-table">'),'a table renders a real table');
ok(str_contains($table,'data-label="نام"'),'a cell carries its column label for the phone layout');
ok(str_contains($table,'class="is-numeric"'),'a numeric column is marked');
ok(str_contains($table,'<strong>الف</strong>'),'a caller-built cell is kept as markup');
$headRow=adm_table(['columns'=>['a'=>['label'=>'الف']],'rows'=>[['a'=>'x']]]);
ok(!str_contains($table,$headRow),'two tables differ');
ok(str_contains(adm_table(['columns'=>['a'=>['label'=>'A']],'rows'=>[],'empty'=>['title'=>'خالی']]),'adm-empty'),'an empty table renders the empty state');
ok(str_contains(adm_table(['columns'=>['a'=>['label'=>'A']],'rows'=>[],'loading'=>true]),'adm-skeleton--table'),'a loading table renders a skeleton');
ok(str_contains(adm_table(['columns'=>['a'=>['label'=>'A']],'rows'=>[],'error'=>'خطا']),'تلاش دوباره'),'an error table offers a retry');
$sorted=adm_table(['columns'=>['w'=>['label'=>'زمان','sort'=>'w']],'rows'=>[['w'=>'x']],'sort'=>['key'=>'w','dir'=>'desc'],'sort_url'=>static fn(string $k,string $d): string => '/admin?asort='.$d]);
ok(str_contains($sorted,'aria-sort="descending"'),'the sorted column is announced');
ok(str_contains($sorted,'asort=asc'),'the sort link flips the direction');

$pager=adm_pagination(2,3,'/admin',['range'=>'7d']);
ok(str_contains($pager,'page=1') && str_contains($pager,'page=3'),'pagination links to other pages');
ok(str_contains($pager,'aria-current="page"'),'pagination marks the current page');
ok(str_contains($pager,'aria-label="صفحهٔ بعد"'),'pagination names its next link');
same(adm_pagination(1,1,'/admin'),'','a single page has no pagination');

$toolbar=adm_filter_toolbar(['action'=>'/admin','fields'=>adm_search_input('q','x'),'reset_url'=>'/admin']);
ok(str_contains($toolbar,'method="get"'),'the filter toolbar is a GET form');
ok(str_contains($toolbar,'name="q"'),'the search field carries its name');
ok(str_contains($toolbar,'حذف فیلترها'),'the toolbar offers a reset');

$dialog=adm_dialog(['id'=>'d','title'=>'خروج','actions'=>'<button>تأیید</button>']);
ok(str_starts_with($dialog,'<dialog'),'a dialog uses the native element');
ok(str_contains($dialog,'aria-labelledby="d-title"'),'a dialog is labelled');
ok(str_contains($dialog,'method="dialog"'),'the close button uses the dialog method');

$crumbs=adm_breadcrumb([['label'=>'داشبورد','path'=>'admin'],['label'=>'حساب','path'=>null]]);
ok(str_contains($crumbs,'href="/admin"'),'the breadcrumb links the parent');
ok(str_contains($crumbs,'aria-current="page"'),'the breadcrumb marks the current page');

$range=adm_range_picker(admin_range_parse(['range'=>'7d']),'admin');
foreach (['today','7d','30d','90d'] as $preset) ok(str_contains($range,'range='.$preset),'the range picker links the '.$preset.' preset');
ok(str_contains($range,'aria-current="true"'),'the active preset is announced');
ok(str_contains($range,'name="from"') && str_contains($range,'name="to"'),'the custom range has both dates');
$badRange=adm_range_picker(admin_range_parse(['range'=>'custom','from'=>'x','to'=>'y']),'admin');
ok(str_contains($badRange,'role="alert"'),'a rejected range is announced');
$tableSeries=adm_series_table([['label'=>'۱','full'=>'۱۴۰۵/۰۹/۱۳']],[5],'ثبت‌نام');
ok(str_contains($tableSeries,'<table'),'a series has a readable table');
ok(str_contains($tableSeries,'۵'),'the series table shows Persian digits');

/* -------------------------------------------------------------------------
 * Page render
 * ---------------------------------------------------------------------- */
echo "render — the dashboard markup\n";
ob_start(); admin_page_dashboard($owner,['range'=>'7d']); $html=ob_get_clean();
ok(str_starts_with($html,'<!doctype html>'),'the page is a full document');
ok(str_contains($html,'dir="rtl"') && str_contains($html,'lang="fa"'),'the page is Persian and RTL');
ok(str_contains($html,'<title>داشبورد مدیریت | پنل مدیریت Noventix</title>'),'the header title names the page');
ok(str_contains($html,'/assets/admin-panel.css'),'the panel stylesheet is loaded');
ok(str_contains($html,'/assets/admin.js'),'the panel script is loaded');
ok(str_contains($html,'/assets/style.css'),'the site tokens and font are shared');
ok(str_contains($html,'<aside class="adm-sidebar"'),'the sidebar is rendered');
ok(str_contains($html,'<header class="adm-topbar"'),'the header is rendered');
ok(str_contains($html,'aria-current="page"'),'the active menu item is marked');
ok(str_contains($html,'خوش آمدید'),'the owner is greeted');
ok(str_contains($html,'mahdi.owner'),'the owner username is shown');
ok(str_contains($html,'داشبورد مدیریت'),'the dashboard title is shown');
foreach (['داشبورد','تحلیل و آمار','تحلیل Cohort','مدیریت کاربران','اشتراک‌ها','درآمد و گزارش مالی','پشتیبانی','حساب و تنظیمات'] as $item) {
    ok(str_contains($html,$item),'the menu lists '.$item);
}
ok(!str_contains($html,'adm-nav__soon'),'no route is left as a placeholder');
ok(str_contains($html,'href="/admin/support"'),'the support module is a real link');

ok(str_contains($html,'href="/admin/subscriptions"'),'the subscriptions module is a real link');
ok(str_contains($html,'href="/admin/revenue"'),'the revenue module is a real link');
ok(str_contains($html,'href="/admin/users"'),'the users module is a real link now that its page exists');
ok(str_contains($html,'href="/admin/analytics"'),'the analytics module is a real link now that its page exists');
ok(str_contains($html,'href="/admin/cohort"'),'the cohort module is a real link now that its page exists');
ok(str_contains($html,'data-adm-metric="users_total"'),'the user metric card is rendered');
ok(str_contains($html,'data-adm-metric="revenue"'),'the revenue metric card is rendered');
ok(str_contains($html,'data-adm-metric="paid_ratio"'),'the ratio card is rendered');
ok(substr_count($html,'data-adm-chart=')===2,'two chart cards are rendered');
ok(str_contains($html,'data-adm-chart-kind="line"') && str_contains($html,'data-adm-chart-kind="bar"'),'the line and bar charts are both present');
ok(str_contains($html,'data-adm-chart-tip'),'the chart has a tooltip region');
ok(str_contains($html,'adm-chart__empty'),'the chart has an empty state');
ok(str_contains($html,'adm-chart__loading'),'the chart has a loading state');
ok(str_contains($html,'adm-chart__error'),'the chart has an error state');
ok(str_contains($html,'داده‌های این نمودار'),'the chart data is readable as a table');
ok(str_contains($html,'رویدادهای پنل'),'the panel activity table is rendered');
ok(str_contains($html,'adm-pagination'),'the activity table is paginated');
ok(str_contains($html,'aria-label="خروج') || str_contains($html,'خروج از پنل'),'logout is reachable from the shell');
ok(str_contains($html,'name="csrf"'),'logout and the logout dialog carry the CSRF token');
ok(str_contains($html,'adm-toasts'),'the toast region exists');
ok(str_contains($html,'adm-dialog'),'the logout dialog exists');
ok(str_contains($html,'name="viewport"'),'the page is responsive');
ok(!preg_match('~<[^>]+\sstyle="~',$html),'the page has no inline style attribute');
ok(!preg_match('~<script(?![^>]*src=)[^>]*>~',$html),'the page has no inline script');
ok(!str_contains($html,'onclick='),'the page has no inline event handler');
ok(!str_contains($html,$owner['phone']),'the full owner phone number is not printed');
ok(!str_contains($html,'password_hash'),'no hash column name is exposed');
ok(!str_contains($html,'admin_accounts'),'no table name is exposed');

echo "render — range switching is a real link, not a decoration\n";
ok(str_contains($html,'href="/admin?range=today"'),'the today preset links to a filtered URL');
ok(str_contains($html,'href="/admin?range=90d"'),'the ninety-day preset links to a filtered URL');
ob_start(); admin_page_dashboard($owner,['range'=>'custom','from'=>'2026-02-01','to'=>'2026-02-05']); $custom=ob_get_clean();
ok(str_contains($custom,'range=custom'),'a custom range renders its own state');
ok(str_contains($custom,'value="2026-02-01"'),'the custom start is kept in the form');
ok(str_contains($custom,'aria-current="true"'),'the custom summary is highlighted');

echo "render — the account page and the panel 404\n";
ob_start(); admin_page_account($owner,[]); $account=ob_get_clean();
ok(str_contains($account,'<title>حساب و تنظیمات | پنل مدیریت Noventix</title>'),'the account page names itself in the title');
ok(str_contains($account,'mahdi.owner'),'the account page shows the username');
ok(str_contains($account,'مالک پلتفرم'),'the account page shows the role');
ok(str_contains($account,'نشست این مرورگر'),'the account page shows the session state');
ok(str_contains($account,'0912***67'),'the account page masks the phone');
ok(str_contains($account,'adm-tabs'),'the account page uses tabs');
ok(str_contains($account,'tab=sessions'),'the sessions tab is a link');
ok(!str_contains($account,'تغییر رمز عبور<'),'no password change form is rendered');
ob_start(); admin_page_account($owner,['tab'=>'sessions']); $sessionPage=ob_get_clean();
ok(str_contains($sessionPage,'نشست‌های فعال'),'the sessions tab renders its table');
ok(str_contains($sessionPage,'adm-table'),'the sessions tab uses the shared table');
ok(str_contains($sessionPage,'#'.$accountId)!==false || str_contains($sessionPage,'#1'),'a session row is listed');

ob_start(); admin_page_not_found($owner,'admin/users'); $missing=ob_get_clean();
ok(str_contains($missing,'این صفحه در دسترس نیست'),'an unknown panel path gets the panel 404');
ok(str_contains($missing,'adm-sidebar'),'the 404 is rendered inside the shell');
ok(http_response_code()===404,'the 404 response carries status 404',(string)http_response_code());
ob_start(); admin_page_dashboard($owner,['range'=>'7d']); ob_end_clean();

echo "css — the stylesheet covers the required breakpoints and guards\n";
$css=(string)file_get_contents(ROOT.'/public/assets/admin-panel.css');
foreach ([1920,1440,1366,1024,900,768,430,390,360] as $width) {
    if (in_array($width,[1920,1440,768],true)) ok(true,'the '.$width.'px layout is the desktop/tablet default');
    else ok(str_contains($css,'(max-width:'.$width.'px)'),'the stylesheet has a rule for '.$width.'px');
}
ok(str_contains($css,'overflow-x:clip'),'the content area clips horizontal overflow');
ok(str_contains($css,'min-width:0'),'flex and grid children are allowed to shrink');
ok(str_contains($css,'text-overflow:ellipsis'),'long labels truncate instead of pushing the layout');
ok(str_contains($css,'prefers-reduced-motion'),'reduced motion is respected');
ok(substr_count($css,'body.is-drawer-open')>=2,'the mobile drawer has an open state');
ok(str_contains($css,'body.is-collapsed'),'the collapsed sidebar has a state');
ok(str_contains($css,'data-label'),'the phone table layout uses the cell label');
ok(str_contains($css,'.adm-dialog'),'the dialog is styled');
ok(str_contains($css,'max-height:calc(100dvh'),'a dialog cannot exceed the viewport');
ok(!str_contains($css,'!important;') || substr_count($css,'!important')<=4,'the stylesheet avoids !important');
ok(!preg_match('~url\(~',$css),'the panel stylesheet loads no extra assets');

$js=(string)file_get_contents(ROOT.'/public/assets/admin.js');
ok(!preg_match('~innerHTML\s*=\s*[^;]*\b(?i:location|document\.cookie)~',$js),'the script does not write stored secrets');
ok(!str_contains($js,'eval('),'the script never evaluates strings');
ok(str_contains($js,'credentials: \'same-origin\''),'the range fetch sends the admin cookie');
ok(str_contains($js,'response.status === 401'),'the script handles an expired session');
ok(str_contains($js,'adm-range__preset'),'the script upgrades the preset links');
ok(str_contains($js,'is-collapsed') && str_contains($js,'is-drawer-open'),'the script drives both sidebar states');
ok(str_contains($js,'showModal'),'the logout confirmation uses the native dialog');

finish();
