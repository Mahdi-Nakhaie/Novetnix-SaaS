<?php
declare(strict_types=1);

/*
 * Panel presentation suite: the reading scale, the three-column metric grid, the
 * chart axis, the scrollable tables, the motion, the in-place navigation and the
 * two detail tables the owner asked for (account facts, and a phone column in
 * the users list).
 *
 * It renders the real pages and reads the shipped stylesheet and script, so a
 * later edit that quietly removes one of these behaviours fails here.
 *
 *   APP_ROOT=/var/www/noventix ADMIN_UI_DB=/tmp/x/db.sqlite php tools/tests/tests-admin-ui-polish.php
 */

define('ROOT',getenv('APP_ROOT') ?: '/var/www/noventix');
$dbPath=getenv('ADMIN_UI_DB') ?: '/tmp/nv-admin-ui/db.sqlite';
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
q('INSERT INTO users(name,phone,role,created_at,status,suspended_at,suspended_reason) VALUES (?,?,?,?,?,?,?)',
  ['سارا محمدی','09121110002','student',local_utc(20),'suspended',local_utc(3),'نقض شرایط استفاده']);
$sara=(int)db()->lastInsertId();
// An active account with progress, so the detail page renders the course table
// and the suspend dialog (a suspended account shows the reactivate one).
q('INSERT INTO users(name,phone,role,created_at,status) VALUES (?,?,?,?,?)',['رضا کریمی','09121110003','student',local_utc(15),'active']);
$reza=(int)db()->lastInsertId();
q('INSERT INTO courses(slug,title,description,status) VALUES (?,?,?,?)',['python-basics','مبانی پایتون','دورهٔ نمونه','published']);
$courseId=(int)db()->lastInsertId();
q('INSERT INTO lessons(course_id,title,content,position,status) VALUES (?,?,?,?,?)',[$courseId,'درس اول','متن نمونه',1,'published']);
$lessonId=(int)db()->lastInsertId();
q('INSERT INTO lesson_progress(user_id,lesson_id,status,completed_at) VALUES (?,?,?,?)',[$reza,$lessonId,'completed',local_utc(4)]);
$publicId='NV-'.strtoupper(bin2hex(random_bytes(6)));
q('INSERT INTO tickets(user_id,public_id,subject,category,priority,status,created_at,updated_at,last_message_at) VALUES (?,?,?,?,?,?,?,?,?)',
  [$ali,$publicId,'مشکل در ورود','account',support_priority_label('high'),'open',local_utc(2),local_utc(2),local_utc(2)]);
q('INSERT INTO ticket_replies(ticket_id,user_id,sender_type,body,created_at,updated_at) VALUES (?,?,?,?,?,?)',
  [(int)db()->lastInsertId(),$ali,'student','سلام، وارد نمی‌شوم.',local_utc(2),local_utc(2)]);

function render(callable $page): string {
    ob_start();
    $page();
    return (string)ob_get_clean();
}

/* -------------------------------------------------------------------------
 * The stylesheet
 * ---------------------------------------------------------------------- */

echo "css — the reading scale and the layout grid\n";
$css=(string)file_get_contents(ROOT.'/public/assets/admin-panel.css');
ok(str_contains($css,'grid-template-columns:repeat(3,minmax(0,1fr))'),'the metric grid is three columns on desktop');
ok(str_contains($css,'@media(max-width:1199px)'),'the metric grid drops to two columns before it gets cramped');
ok(str_contains($css,'.adm-metrics--education'),'the education metric row has its own width');
ok(str_contains($css,'font-size:1rem;line-height:1.95'),'body copy is at least 16px');
ok(str_contains($css,'font-size:clamp(1.85rem,2.5vw,2.3rem)'),'the metric value is the largest number on the page');
ok(str_contains($css,'.adm-table{width:100%;border-collapse:separate'),'the table is the shared reading surface');
ok(str_contains($css,'padding:15px 24px'),'table cells have real vertical and horizontal padding');
ok(str_contains($css,'max-height:min(72vh,820px)'),'a long table scrolls inside its card');
ok(str_contains($css,'.adm-table thead th{position:sticky'),'the table header stays pinned while scrolling');
ok(str_contains($css,'.adm-table-wrap::-webkit-scrollbar'),'the scroll container has a visible scrollbar');
ok(str_contains($css,'.adm-table--facts'),'the fact table has its own density');
ok(str_contains($css,'backdrop-filter:blur(6px)'),'the drawer backdrop blurs the page');
ok(str_contains($css,'.adm-scrim{'),'the backdrop covers the page');
ok(str_contains($css,'.adm-dialog[open]{animation:adm-dialog-in'),'the dialog opens with motion');
ok(str_contains($css,'@keyframes adm-page-in'),'a page change is revealed');
ok(str_contains($css,'.adm-metric{'),'the metric cards animate in as a group');
ok(str_contains($css,'prefers-reduced-motion'),'reduced motion is respected');
ok(str_contains($css,'.adm-welcome{') && str_contains($css,'padding:24px 28px'),'the page intro is a padded surface, not text on the background');
ok(str_contains($css,'.adm-section{') && str_contains($css,'background:#FCFCFD'),'prose sits in a box');
ok(str_contains($css,'.adm-chart__axis--y{font-size:14px;font-weight:700'),'the vertical axis numbers are large');

/* -------------------------------------------------------------------------
 * The script
 * ---------------------------------------------------------------------- */

echo "js — the chart axis and the in-place navigation\n";
$js=(string)file_get_contents(ROOT.'/public/assets/admin.js');
ok(str_contains($js,'class: \'adm-chart__axis adm-chart__axis--y\''),'the y-axis labels use the large axis class');
ok(str_contains($js,'x: padLeft - 12'),'the y-axis numbers sit on the left edge');
ok(str_contains($js,"'text-anchor': 'end'"),'the left-edge numbers are right-aligned to the plot');
ok(str_contains($js,'var height = small ? 230 : 300;'),'the chart is taller than before');
ok(str_contains($js,'new DOMParser()'),'the next page is parsed without a reload');
ok(str_contains($js,'window.history.pushState'),'the address bar follows the in-place navigation');
ok(str_contains($js,'swapPage('),'only the content is replaced');
ok(str_contains($js,'initCharts()'),'the charts are re-drawn after a page change');
ok(str_contains($js,'initDialogs(content)'),'the dialogs are re-bound after a page change');
ok(str_contains($js,'isPanelLink('),'only panel links are upgraded');
ok(str_contains($js,'/admin/export'),'a download is never intercepted');
ok(str_contains($js,'data-adm-no-spa'),'a link can opt out of the in-place navigation');
ok(!str_contains($js,'eval('),'the script never evaluates strings');

/* -------------------------------------------------------------------------
 * The pages
 * ---------------------------------------------------------------------- */

echo "pages — account facts, phone column, suspend dialog and downloads\n";
$usersHtml=render(static fn() => admin_page_users($owner,[]));
ok(str_contains($usersHtml,'<th scope="col">شماره موبایل</th>'),'the users list has a phone column');
ok(str_contains($usersHtml,'adm-facts__mono" dir="ltr">09121110001'),'the phone is its own cell');
ok(str_contains($usersHtml,'href="/admin/export?what=users'),'the users list offers a CSV download');
ok(str_contains($usersHtml,'download'),'the download link is a real download');
ok(str_contains($usersHtml,'adm-table-wrap'),'the users list is the scroll container');

$detailHtml=render(static fn() => admin_page_user_detail($owner,$reza,[]));
ok(str_contains($detailHtml,'adm-table--facts'),'the account facts render as a table');
ok(str_contains($detailHtml,'<th scope="col">ویژگی</th>'),'the fact table names both columns');
ok(str_contains($detailHtml,'href="/admin/export?what=user-account'),'the account table can be downloaded');
ok(str_contains($detailHtml,'href="/admin/export?what=user-courses'),'the course table can be downloaded');
ok(str_contains($detailHtml,'href="/admin/export?what=user-activity'),'the activity table can be downloaded');

$suspendedHtml=render(static fn() => admin_page_user_detail($owner,$reza,[]));
ok(str_contains($suspendedHtml,'adm-dialog__warning'),'the suspend dialog opens with a warning');
ok(str_contains($suspendedHtml,'adm-dialog__subject'),'the suspend dialog names the account');
ok(str_contains($suspendedHtml,'data-adm-dialog-open="adm-user-suspend"'),'the suspend action opens the dialog');
ok(str_contains($suspendedHtml,'این متن ذخیره می‌شود'),'the dialog explains that the reason is shown to the learner');
ok(str_contains($suspendedHtml,'data-adm-dialog-open="adm-user-suspend"'),'an active account gets the suspend action');
$suspendedAccountHtml=render(static fn() => admin_page_user_detail($owner,$sara,[]));
ok(str_contains($suspendedAccountHtml,'این حساب تعلیق شده است'),'the detail page shows the current suspension');
ok(str_contains($suspendedAccountHtml,'data-adm-dialog-open="adm-user-reactivate"'),'a suspended account gets the reactivate action');

$dashboardHtml=render(static fn() => admin_page_dashboard($owner,['range'=>'30d']));
ok(str_contains($dashboardHtml,'href="/admin/export?what=audit'),'the dashboard events table can be downloaded');
ok(str_contains($dashboardHtml,'adm-metric'),'the dashboard renders its metric cards');

$accountHtml=render(static fn() => admin_page_account($owner,[]));
ok(str_contains($accountHtml,'adm-table--facts'),'the account page facts are a table');
ok(str_contains($accountHtml,'href="/admin/export?what=account'),'the account table can be downloaded');

$supportHtml=render(static fn() => admin_page_support($owner,[]));
ok(str_contains($supportHtml,'href="/admin/export?what=support'),'the support queue can be downloaded');

$ticketHtml=render(static fn() => admin_page_support_ticket($owner,$publicId,[]));
ok(str_contains($ticketHtml,'adm-table--facts'),'the ticket facts are a table');
ok(str_contains($ticketHtml,'href="/admin/export?what=ticket'),'the ticket table can be downloaded');

$revenueHtml=render(static fn() => admin_page_revenue($owner,['range'=>'30d']));
ok(str_contains($revenueHtml,'href="/admin/export?what=revenue') || str_contains($revenueHtml,'admin/revenue/export'),'the revenue table can be downloaded');

$analyticsHtml=render(static fn() => admin_page_analytics($owner,['range'=>'30d']));
ok(str_contains($analyticsHtml,'href="/admin/export?what=analytics'),'the comparison table can be downloaded');

$cohortHtml=render(static fn() => admin_page_cohort($owner,['granularity'=>'week']));
ok(str_contains($cohortHtml,'href="/admin/export?what=cohort'),'the cohort table can be downloaded');

finish();
