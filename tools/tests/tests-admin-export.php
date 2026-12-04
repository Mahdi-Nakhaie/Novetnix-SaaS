<?php
declare(strict_types=1);

/*
 * CSV export suite: every table in the panel has a download, the file holds the
 * rows the owner filtered, and a value that looks like a spreadsheet formula is
 * neutralised instead of being written as an instruction.
 *
 *   APP_ROOT=/var/www/noventix ADMIN_EXPORT_DB=/tmp/x/db.sqlite php tools/tests/tests-admin-export.php
 */

define('ROOT',getenv('APP_ROOT') ?: '/var/www/noventix');
$dbPath=getenv('ADMIN_EXPORT_DB') ?: '/tmp/nv-admin-export/db.sqlite';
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

q('INSERT INTO admin_accounts(username,phone,password_hash,role,status,password_changed_at,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?)',
  ['mahdi.owner','09121234567',password_hash('x',PASSWORD_DEFAULT),'owner','active',time(),time(),time()]);
$ownerAccountId=(int)db()->lastInsertId();
$owner=['id'=>$ownerAccountId,'username'=>'mahdi.owner','phone'=>'09121234567','role'=>'owner','status'=>'active','created_at'=>time()-86400,'session_id'=>1,'csrf'=>str_repeat('a',64)];

q('INSERT INTO users(name,phone,role,created_at,status) VALUES (?,?,?,?,?)',['علی رضایی','09121110001','student',local_utc(30),'active']);
$ali=(int)db()->lastInsertId();
// A name that a spreadsheet would treat as a formula. The export must not let
// it start a cell unquoted.
q('INSERT INTO users(name,phone,role,created_at,status,suspended_at,suspended_reason) VALUES (?,?,?,?,?,?,?)',
  ['=SUM(A1:A9)','09121110002','student',local_utc(20),'suspended',local_utc(3),'نقض شرایط استفاده']);
$sara=(int)db()->lastInsertId();

// An earlier, expired subscription, so the detail page's history table has a row.
q('INSERT INTO subscriptions(user_id,plan,status,starts_at,expires_at) VALUES (?,?,?,?,?)',
  [$ali,'pro','expired',local_utc(60),local_utc(40)]);
q('INSERT INTO subscriptions(user_id,plan,status,starts_at,expires_at) VALUES (?,?,?,?,?)',
  [$ali,'pro','active',local_utc(10),local_utc(-20)]);
$subscriptionId=(int)db()->lastInsertId();
q('INSERT INTO payment_orders(user_id,plan,amount_rial,amount_toman,request_key,authority,status,ref_id,subscription_id,cart_json,created_at,paid_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)',
  [$ali,'cart',5000000,500000,'rk-export-1','A000000000000000000000000000000001','paid','ref-export-1',$subscriptionId,
   json_encode([['type'=>'plan','title'=>'اشتراک Pro','slug'=>'pro','price'=>300000],['type'=>'course','title'=>'دوره پایتون','slug'=>'python','price'=>200000]],JSON_UNESCAPED_UNICODE),
   local_utc(10),local_utc(10)]);
$orderId=(int)db()->lastInsertId();

$publicId='NV-'.strtoupper(bin2hex(random_bytes(6)));
q('INSERT INTO tickets(user_id,public_id,subject,category,priority,status,created_at,updated_at,last_message_at) VALUES (?,?,?,?,?,?,?,?,?)',
  [$ali,$publicId,'مشکل در ورود','account',support_priority_label('high'),'open',local_utc(2),local_utc(2),local_utc(2)]);
$ticketId=(int)db()->lastInsertId();
q('INSERT INTO ticket_replies(ticket_id,user_id,sender_type,body,created_at,updated_at) VALUES (?,?,?,?,?,?)',
  [$ticketId,$ali,'student','سلام، وارد نمی‌شوم.',local_utc(2),local_utc(2)]);

q('INSERT INTO activities(user_id,event_name,created_at) VALUES (?,?,?)',[$ali,'user_logged_in',local_utc(1)]);
q('INSERT INTO activities(user_id,event_name,created_at) VALUES (?,?,?)',[$ali,'lesson_completed',local_utc(4)]);
q('INSERT INTO courses(slug,title,description,status) VALUES (?,?,?,?)',['python-basics','مبانی پایتون','دورهٔ نمونه','published']);
$courseId=(int)db()->lastInsertId();
q('INSERT INTO lessons(course_id,title,content,position,status) VALUES (?,?,?,?,?)',[$courseId,'درس اول','متن نمونه',1,'published']);
$lessonId=(int)db()->lastInsertId();
q('INSERT INTO lesson_progress(user_id,lesson_id,status,completed_at) VALUES (?,?,?,?)',[$ali,$lessonId,'completed',local_utc(4)]);

admin_audit('admin.login.success','success',$ownerAccountId);
admin_audit('admin.access.denied','denied',null,['path'=>'/admin/users']);

/* -------------------------------------------------------------------------
 * The catalogue
 * ---------------------------------------------------------------------- */

echo "catalogue — every table has a download\n";
$kinds=admin_export_kinds();
foreach (['users','account','user-account','user-courses','user-activity','order','order-items','subscription','subscription-history','ticket','sessions','support','audit','analytics','cohort','transactions','subscriptions','revenue'] as $kind) {
    ok(array_key_exists($kind,$kinds),'the export catalogue lists '.$kind);
}

/* -------------------------------------------------------------------------
 * Users
 * ---------------------------------------------------------------------- */

echo "users — the file is the filtered list, phone included\n";
$data=admin_export_users([]);
same($data['filename'],'noventix-users.csv','the users file has a stable name');
same($data['header'][2],'موبایل','the phone has its own column');
same(count($data['rows']),2,'both accounts are exported');
$phones=array_column($data['rows'],2);
ok(in_array('09121110001',$phones,true) && in_array('09121110002',$phones,true),'both phone numbers are in the file');
$suspendedRow=null;
foreach ($data['rows'] as $row) if ($row[1]==='=SUM(A1:A9)') $suspendedRow=$row;
ok($suspendedRow!==null,'the formula-like name is exported as text');
ok($suspendedRow[3]==='تعلیق‌شده','the suspended state is labelled');
same($suspendedRow[11],'نقض شرایط استفاده','the suspension reason travels with the row');

$filtered=admin_export_users(['status'=>'suspended']);
same(count($filtered['rows']),1,'the status filter narrows the file');
$searched=admin_export_users(['q'=>'09121110001']);
same(count($searched['rows']),1,'the search narrows the file');
same($searched['rows'][0][2],'09121110001','the search returned the right account');

/* -------------------------------------------------------------------------
 * CSV escaping
 * ---------------------------------------------------------------------- */

echo "escaping — a cell can never become a formula\n";
same(finance_csv_cell('=SUM(A1)'),'"\'=SUM(A1)"','a leading equals is prefixed');
same(finance_csv_cell('+1'),'"\'+1"','a leading plus is prefixed');
same(finance_csv_cell('-1'),'"\'-1"','a leading minus is prefixed');
same(finance_csv_cell('@cmd'),'"\'@cmd"','a leading at is prefixed');
same(finance_csv_cell('سلام'),'"سلام"','ordinary text is only quoted');
same(finance_csv_cell('a"b'),'"a""b"','an inner quote is doubled');

/* -------------------------------------------------------------------------
 * Detail exports
 * ---------------------------------------------------------------------- */

echo "detail — each detail table exports its own facts\n";
$account=admin_export_user_account(['id'=>$ali]);
same($account['header'],['ویژگی','مقدار'],'the account export is label/value');
$accountMap=array_column($account['rows'],1,0);
same($accountMap['شماره موبایل'],'09121110001','the account export carries the phone');
same($accountMap['وضعیت حساب'],'فعال','the account export carries the state');

$courses=admin_export_user_courses(['id'=>$ali]);
same(count($courses['rows']),1,'the course progress is exported');
same($courses['rows'][0][1],1,'the completed lesson count is real');

$activity=admin_export_user_activity(['id'=>$ali]);
same(count($activity['rows']),2,'both activity rows are exported');
$logins=admin_export_user_activity(['id'=>$ali,'kind'=>'login']);
same(count($logins['rows']),1,'the login filter is applied to the export');

$order=admin_export_order(['id'=>$orderId]);
$orderMap=array_column($order['rows'],1,0);
same($orderMap['شناسه سفارش'],(string)$orderId,'the order export names the order');
same($orderMap['مبلغ (تومان)'],'500000','the order total is the stored Toman amount');

$items=admin_export_order_items(['id'=>$orderId]);
same(count($items['rows']),2,'both order items are exported');
same($items['rows'][1][2],'دوره','the item type is labelled');

$subscription=admin_export_subscription(['id'=>$subscriptionId]);
$subscriptionMap=array_column($subscription['rows'],1,0);
same($subscriptionMap['پلن'],'pro','the subscription export carries the plan');

$history=admin_export_subscription_history(['id'=>$subscriptionId]);
same(count($history['rows']),1,'the subscription history is exported');

$ticket=admin_export_ticket(['id'=>$publicId],$owner);
$ticketMap=array_column($ticket['rows'],1,0);
same($ticketMap['شناسه تیکت'],$publicId,'the ticket export names the ticket');
same($ticketMap['موضوع'],'مشکل در ورود','the ticket export carries the subject');

/* -------------------------------------------------------------------------
 * Lists
 * ---------------------------------------------------------------------- */

echo "lists — support, audit, analytics and cohort\n";
$support=admin_export_support(admin_support_filters([]));
same(count($support['rows']),1,'the ticket queue is exported');
same($support['rows'][0][0],$publicId,'the queue export starts with the public id');
$closedSupport=admin_export_support(admin_support_filters(['status'=>'closed']));
same(count($closedSupport['rows']),0,'the queue filter is applied to the export');

$audit=admin_export_audit([]);
ok(count($audit['rows'])>=2,'the audit export holds the panel events');
$denied=admin_export_audit(['aoutcome'=>'denied']);
same(count($denied['rows']),1,'the outcome filter is applied to the export');

$analytics=admin_export_analytics(['range'=>'30d']);
ok(count($analytics['rows'])>0,'the comparison export has rows');
same($analytics['header'][0],'شاخص','the comparison export names its first column');

$cohort=admin_export_cohort(['granularity'=>'week','from'=>admin_local_day(local_utc(60)),'to'=>admin_local_day(local_utc(0))]);
same($cohort['header'][0],'Cohort','the cohort export is a matrix');
ok(count($cohort['header'])>2,'the cohort export has retention columns');

$sessions=admin_export_sessions($owner);
ok(is_array($sessions['rows']),'the sessions export always returns a table');

finish();
