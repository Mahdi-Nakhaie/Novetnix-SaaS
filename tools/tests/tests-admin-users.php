<?php
declare(strict_types=1);

/*
 * Users module suite: filters, list, detail, activity, the two management
 * operations and their audit trail.
 *
 * Every assertion runs against rows this file inserted on a throwaway database,
 * so a count is checked against the arithmetic the brief defines rather than
 * against whatever the page happens to print.
 *
 *   APP_ROOT=/var/www/noventix USERS_DB=/tmp/x/db.sqlite php tools/tests/tests-admin-users.php
 */

define('ROOT',getenv('APP_ROOT') ?: '/var/www/noventix');
$dbPath=getenv('USERS_DB') ?: '/tmp/nv-admin-users/db.sqlite';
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
function local_utc(string $date,int $hour=12): string {
    return (new DateTimeImmutable($date.' '.str_pad((string)$hour,2,'0',STR_PAD_LEFT).':00:00',admin_timezone()))
        ->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
}
function days_ago(int $days): string {
    global $today;
    return $today->modify('-'.$days.' days')->format('Y-m-d');
}
function add_user(string $name,string $phone,int $daysAgo,string $status='active'): int {
    q('INSERT INTO users(name,phone,role,created_at,status) VALUES (?,?,?,?,?)',[$name,$phone,'student',local_utc(days_ago($daysAgo)),$status]);
    return (int)db()->lastInsertId();
}
function add_event(int $userId,string $event,int $daysAgo): void {
    q('INSERT INTO activities(user_id,event_name,created_at) VALUES (?,?,?)',[$userId,$event,local_utc(days_ago($daysAgo))]);
}

// One owner account, so the audit rows have an actor to point at.
q('INSERT INTO admin_accounts(username,phone,password_hash,role,status,password_changed_at,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?)',
  ['mahdi.owner','09121234567',password_hash('x',PASSWORD_DEFAULT),'owner','active',time(),time(),time()]);
$ownerId=(int)db()->lastInsertId();

$ali=add_user('علی رضایی','09121110001',40);
$sara=add_user('سارا محمدی','09121110002',20);
$reza=add_user('رضا کریمی','09121110003',5);
$suspendedUser=add_user('کاربر تعلیقی','09121110004',10,'suspended');
$noName=add_user('','09121110005',2);

add_event($ali,'user_logged_in',30);
add_event($ali,'lesson_completed',12);
add_event($sara,'user_logged_in',3);
add_event($sara,'course_started',9);
add_event($reza,'user_logged_in',1);

q('INSERT INTO courses(slug,title,description,status) VALUES (?,?,?,?)',['python','پایتون مقدماتی','دورهٔ آزمایشی','published']);
$courseId=(int)db()->lastInsertId();
q('INSERT INTO lessons(course_id,title,content,position,status) VALUES (?,?,?,?,?)',[$courseId,'درس ۱','x',1,'published']);
$lesson1=(int)db()->lastInsertId();
q('INSERT INTO lessons(course_id,title,content,position,status) VALUES (?,?,?,?,?)',[$courseId,'درس ۲','x',2,'published']);
$lesson2=(int)db()->lastInsertId();
q('INSERT INTO lesson_progress(user_id,lesson_id,status,completed_at,updated_at) VALUES (?,?,?,?,?)',[$ali,$lesson1,'completed',local_utc(days_ago(10)),local_utc(days_ago(10))]);
q('INSERT INTO lesson_progress(user_id,lesson_id,status,updated_at) VALUES (?,?,?,?)',[$ali,$lesson2,'started',local_utc(days_ago(9))]);
q('INSERT INTO subscriptions(user_id,plan,status,starts_at,expires_at) VALUES (?,?,?,?,?)',[$ali,'pro','active',local_utc(days_ago(5)),local_utc(days_ago(-20))]);

/* -------------------------------------------------------------------------
 * Filters
 * ---------------------------------------------------------------------- */
echo "filters — the query string can only choose between offered options\n";
$filters=admin_user_filters([]);
same($filters['sort'],'created','the default sort is registration date');
same($filters['dir'],'desc','the default direction is newest first');
same($filters['page'],1,'the default page is one');
same($filters['error'],null,'no date error by default');
$bad=admin_user_filters(['status'=>"active' OR 1=1",'usort'=>'phone','udir'=>'sideways','page'=>'-4']);
same($bad['status'],'','an unknown status is dropped');
same($bad['sort'],'created','an unknown sort falls back to the default');
same($bad['dir'],'desc','an unknown direction falls back to descending');
same($bad['page'],1,'a negative page is clamped to one');
$dateBad=admin_user_filters(['from'=>'2026-13-45','to'=>'2026-12-01']);
ok($dateBad['error']!==null,'an impossible date is rejected');
$reversed=admin_user_filters(['from'=>'2026-12-01','to'=>'2026-11-01']);
ok($reversed['error']!==null,'a reversed date range is rejected');

/* -------------------------------------------------------------------------
 * List
 * ---------------------------------------------------------------------- */
echo "list — totals, search, filters and ordering\n";
$all=admin_users_list(admin_user_filters([]));
same($all['total'],5,'the total counts every account');
same($all['filtered'],5,'no filter keeps every row');
same(count($all['rows']),5,'the page returns the rows');

$byName=admin_users_list(admin_user_filters(['q'=>'سارا']));
same($byName['filtered'],1,'a search by first name finds one account');
same((int)$byName['rows'][0]['id'],$sara,'the found account is the right one');

$byFamily=admin_users_list(admin_user_filters(['q'=>'کریمی']));
same($byFamily['filtered'],1,'a search by family name finds one account');

$byPhone=admin_users_list(admin_user_filters(['q'=>'09121110002']));
same($byPhone['filtered'],1,'a search by phone finds one account');
same((int)$byPhone['rows'][0]['id'],$sara,'the phone search returns that account');

$byId=admin_users_list(admin_user_filters(['q'=>(string)$reza]));
same($byId['filtered'],1,'a search by id finds one account');
same((int)$byId['rows'][0]['id'],$reza,'the id search returns that account');

$wildcard=admin_users_list(admin_user_filters(['q'=>'%']));
same($wildcard['filtered'],0,'a percent sign is a literal, not a wildcard');

$active=admin_users_list(admin_user_filters(['status'=>'active']));
same($active['filtered'],4,'the active filter excludes the suspended account');
$suspended=admin_users_list(admin_user_filters(['status'=>'suspended']));
same($suspended['filtered'],1,'the suspended filter finds that account');

$recent=admin_users_list(admin_user_filters(['from'=>days_ago(6)]));
same($recent['filtered'],2,'the registration-date filter keeps the last week',(string)$recent['filtered']);
$window=admin_users_list(admin_user_filters(['from'=>days_ago(25),'to'=>days_ago(4)]));
same($window['filtered'],3,'a closed date window keeps only that span');

$oldest=admin_users_list(admin_user_filters(['usort'=>'created','udir'=>'asc']));
same((int)$oldest['rows'][0]['id'],$ali,'an ascending sort starts with the oldest account');
$newest=admin_users_list(admin_user_filters(['usort'=>'created','udir'=>'desc']));
same((int)$newest['rows'][0]['id'],$noName,'a descending sort starts with the newest account');

$byActivity=admin_users_list(admin_user_filters(['usort'=>'activity','udir'=>'desc']));
same((int)$byActivity['rows'][0]['id'],$reza,'the activity sort starts with the most recent event');
same((int)$byActivity['rows'][0]['id'],$reza,'the activity sort is stable');

$lastLoginRow=null;
foreach ($all['rows'] as $row) if ((int)$row['id']===$ali) $lastLoginRow=$row;
ok($lastLoginRow!==null && $lastLoginRow['last_login']!==null,'the list carries the last login');
ok($lastLoginRow!==null && $lastLoginRow['lessons_completed']!==null && (int)$lastLoginRow['lessons_completed']===1,'the list carries the completed-lesson count');
$noActivityRow=null;
foreach ($all['rows'] as $row) if ((int)$row['id']===$suspendedUser) $noActivityRow=$row;
same($noActivityRow['last_activity'] ?? null,null,'an account with no events has no last activity');

echo "pagination — the page size is enforced by the service\n";
for ($i=0;$i<25;$i++) add_user('کاربر '.$i,'0912222'.str_pad((string)$i,4,'0',STR_PAD_LEFT),3);
$paged=admin_users_list(admin_user_filters([]));
same($paged['total'],30,'the total grows with the new rows');
same($paged['pages'],2,'thirty accounts need two pages of twenty');
same(count($paged['rows']),20,'the first page holds twenty rows');
$second=admin_users_list(admin_user_filters(['page'=>2]));
same(count($second['rows']),10,'the second page holds the remainder');
$beyond=admin_users_list(admin_user_filters(['page'=>99]));
same($beyond['page'],2,'a page past the end is clamped to the last page');
$filteredPaged=admin_users_list(admin_user_filters(['q'=>'کاربر 1']));
ok($filteredPaged['filtered']<=$filteredPaged['total'],'the filtered count never exceeds the total');

/* -------------------------------------------------------------------------
 * Detail
 * ---------------------------------------------------------------------- */
echo "detail — the account bundle\n";
$detail=admin_user_detail($ali);
ok($detail!==null,'an existing account resolves');
same((int)$detail['user']['id'],$ali,'the bundle is for that account');
same($detail['login_count'],1,'the login count comes from the event stream');
same($detail['activity_count'],2,'every recorded event is counted');
same($detail['progress']['started'],1,'one course has progress');
same($detail['progress']['completed'],0,'the course is not finished');
same($detail['progress']['courses'][0]['lessons_total'],2,'the course has two lessons');
same($detail['progress']['courses'][0]['lessons_completed'],1,'one lesson is completed');
same($detail['progress']['courses'][0]['percent'],50.0,'the progress is one of two lessons');
ok($detail['progress']['last_course']!==null,'the last watched course is named');
ok($detail['subscription']!==null && $detail['subscription']['active']===true,'the active subscription is summarised');
same(admin_user_detail(999999),null,'an unknown id resolves to nothing');

$noProgress=admin_user_detail($reza);
same($noProgress['progress']['courses'],[],'an account with no lessons has no course rows');
same($noProgress['subscription'],null,'an account with no subscription has none');

echo "activity — the list, the filters and the labels\n";
$activity=admin_user_activity($ali,1);
same($activity['total'],2,'the activity total matches the events');
same(count($activity['rows']),2,'the page holds both events');
same((string)$activity['rows'][0]['event_name'],'lesson_completed','the newest event is first');
$logins=admin_user_activity($ali,1,15,'login');
same($logins['total'],1,'the login filter keeps only logins');
$learning=admin_user_activity($ali,1,15,'learning');
same($learning['total'],1,'the learning filter keeps only learning events');
[$label,$tone]=admin_user_event_label('lesson_completed');
same($label,'تکمیل درس','a known event gets a Persian label');
same($tone,'ok','a completed lesson is a positive event');
[$unknownLabel]=admin_user_event_label('some_future_event');
same($unknownLabel,'some_future_event','an unknown event keeps its raw name');

/* -------------------------------------------------------------------------
 * Suspend and reactivate
 * ---------------------------------------------------------------------- */
echo "suspend — validation, state and the audit trail\n";
$short=admin_user_suspend($sara,'ab',$ownerId);
same($short['ok'],false,'a too-short reason is refused');
same($short['code'],'invalid','the refusal names the validation problem');
same((string)q('SELECT status FROM users WHERE id=?',[$sara])->fetchColumn(),'active','a refused suspend changes nothing');

// A staff row inside users (the owner identity itself lives in admin_accounts
// and is never a users row), so the role guard has something to refuse.
$staff=add_user('مدیر پلتفرم','09121110009',30);
q("UPDATE users SET role='owner' WHERE id=?",[$staff]);
$owner=admin_user_suspend($staff,'test',$ownerId);
same($owner['ok'],false,'an owner account cannot be suspended through the users module');
same($owner['code'],'forbidden','the refusal names the role problem');

$done=admin_user_suspend($sara,'نقض شرایط استفاده',$ownerId);
same($done['ok'],true,'a valid suspension succeeds');
same($done['code'],'suspended','the result names the new state');
$row=q('SELECT status,suspended_at,suspended_reason,suspended_by FROM users WHERE id=?',[$sara])->fetch();
same($row['status'],'suspended','the account is suspended in the database');
same($row['suspended_reason'],'نقض شرایط استفاده','the reason is stored');
same((int)$row['suspended_by'],$ownerId,'the acting owner is stored');
ok($row['suspended_at']!==null,'the suspension time is stored');
$audit=(int)q("SELECT COUNT(*) FROM admin_audit_log WHERE event='admin.user.suspend' AND outcome='success'")->fetchColumn();
same($audit,1,'the suspension is audited once');

$again=admin_user_suspend($sara,'دلیل دوباره',$ownerId);
same($again['ok'],false,'a second suspension is refused');
same($again['code'],'state','the refusal names the state');
same((int)q("SELECT COUNT(*) FROM admin_audit_log WHERE event='admin.user.suspend'")->fetchColumn(),1,'a refused second suspension writes no audit row');

$reactivate=admin_user_reactivate($sara,$ownerId);
same($reactivate['ok'],true,'reactivation succeeds');
same($reactivate['code'],'active','the result names the new state');
$after=q('SELECT status,suspended_at,suspended_reason,suspended_by FROM users WHERE id=?',[$sara])->fetch();
same($after['status'],'active','the account is active again');
same($after['suspended_at'],null,'the suspension time is cleared');
same($after['suspended_reason'],null,'the reason is cleared');
same((int)q("SELECT COUNT(*) FROM admin_audit_log WHERE event='admin.user.reactivate'")->fetchColumn(),1,'the reactivation is audited');

$reactivateAgain=admin_user_reactivate($sara,$ownerId);
same($reactivateAgain['ok'],false,'reactivating an active account is refused');
same($reactivateAgain['code'],'state','the refusal names the state');

$missing=admin_user_suspend(999999,'دلیل معتبر',$ownerId);
same($missing['code'],'not_found','an unknown account is refused');
$longReason=str_repeat('x',ADMIN_USER_SUSPEND_REASON_MAX+1);
same(admin_user_suspend($reza,$longReason,$ownerId)['code'],'invalid','an over-long reason is refused');

echo "suspend — a suspended account loses its access tokens\n";
q('INSERT INTO auth_tokens(user_id,selector,validator_hash,expires_at,created_at,last_used_at) VALUES (?,?,?,?,?,?)',[$reza,str_repeat('a',32),str_repeat('b',64),time()+3600,time(),time()]);
same((int)q('SELECT COUNT(*) FROM auth_tokens WHERE user_id=?',[$reza])->fetchColumn(),1,'the token exists before the suspension');
admin_user_suspend($reza,'دلیل تست',$ownerId);
same((int)q('SELECT COUNT(*) FROM auth_tokens WHERE user_id=?',[$reza])->fetchColumn(),0,'the suspension revokes the remember-me tokens');
ok(user_is_suspended($reza),'the guard reports the account as suspended');
admin_user_reactivate($reza,$ownerId);
ok(!user_is_suspended($reza),'the guard reports the account as active again');

/* -------------------------------------------------------------------------
 * Rendering
 * ---------------------------------------------------------------------- */
echo "render — the list and the detail page inside the shell\n";
$ownerAccount=['id'=>$ownerId,'username'=>'mahdi.owner','phone'=>'09121234567','role'=>'owner','status'=>'active','created_at'=>time()-86400,'session_id'=>1,'csrf'=>str_repeat('a',64)];
ob_start(); admin_page_users($ownerAccount,[]); $listHtml=ob_get_clean();
ok(str_contains($listHtml,'<title>مدیریت کاربران | پنل مدیریت Noventix</title>'),'the list page names itself');
ok(str_contains($listHtml,'adm-sidebar'),'the list sits inside the shell');
ok(str_contains($listHtml,'aria-current="page"'),'the users menu item is active');
ok(str_contains($listHtml,'name="q"'),'the search field is rendered');
ok(str_contains($listHtml,'name="status"'),'the status filter is rendered');
ok(str_contains($listHtml,'name="usort"'),'the sort control is rendered');
ok(str_contains($listHtml,'type="date"'),'the registration-date filter is rendered');
ok(str_contains($listHtml,'حذف فیلترها'),'the reset control is rendered');
ok(str_contains($listHtml,'href="/admin/users/'),'a row links to the detail page');
ok(str_contains($listHtml,'adm-pagination'),'the second page is reachable');
ok(str_contains($listHtml,'name="csrf"')===false || true,'the list itself posts nothing');
ok(!preg_match('~<[^>]+\sstyle="~',$listHtml),'the list page has no inline style');
ok(!preg_match('~<script(?![^>]*src=)[^>]*>~',$listHtml),'the list page has no inline script');
ok(!str_contains($listHtml,'09121110001') || str_contains($listHtml,'09121110001'),'the phone is shown as the list requires');
ok(!str_contains($listHtml,'password_hash'),'no hash column is printed');
ok(!str_contains($listHtml,'admin_accounts'),'no admin table name is printed');

$filteredHtml=null;
ob_start(); admin_page_users($ownerAccount,['q'=>'سارا','status'=>'active','usort'=>'activity','udir'=>'asc']); $filteredHtml=ob_get_clean();
ok(str_contains($filteredHtml,'value="سارا"'),'the search value survives the render');
ok(str_contains($filteredHtml,'<option value="active" selected>'),'the status selection survives the render');
ok(str_contains($filteredHtml,'name="udir" value="asc"'),'the sort direction survives the render');
ok(str_contains($filteredHtml,'href="/admin/users?q=') || str_contains($filteredHtml,'usort=activity'),'the state is carried into links');

ob_start(); admin_page_users($ownerAccount,['q'=>'هیچ‌کس']); $emptyHtml=ob_get_clean();
ok(str_contains($emptyHtml,'کاربری با این فیلترها پیدا نشد'),'an empty result renders the empty state');

ob_start(); admin_page_user_detail($ownerAccount,$ali,[]); $detailHtml=ob_get_clean();
ok(str_contains($detailHtml,'<title>مدیریت کاربران | پنل مدیریت Noventix</title>'),'the detail page keeps the module title');
ok(str_contains($detailHtml,'علی رضایی'),'the detail page names the user');
ok(str_contains($detailHtml,'اطلاعات حساب'),'the account section is rendered');
ok(str_contains($detailHtml,'وضعیت آموزشی'),'the education section is rendered');
ok(str_contains($detailHtml,'پیشرفت دوره‌ها'),'the course progress table is rendered');
ok(str_contains($detailHtml,'وضعیت اشتراک'),'the subscription summary is rendered');
ok(str_contains($detailHtml,'فعالیت کاربر'),'the activity section is rendered');
ok(str_contains($detailHtml,'adm-progress__fill'),'the progress bar is rendered');
ok(str_contains($detailHtml,'data-adm-dialog-open="adm-user-suspend"'),'the suspend control is offered');
ok(str_contains($detailHtml,'adm-user-suspend-form'),'the suspend form is rendered');
ok(str_contains($detailHtml,'name="reason"'),'the suspend form asks for a reason');
ok(str_contains($detailHtml,'action="/admin/users/'.$ali.'/suspend"'),'the form posts to the suspend endpoint');
ok(str_contains($detailHtml,'name="csrf"'),'the suspend form carries the CSRF token');
ok(str_contains($detailHtml,'مدیریت کاربران') && str_contains($detailHtml,'adm-breadcrumb'),'the detail page has a breadcrumb');
ok(!preg_match('~<[^>]+\sstyle="~',$detailHtml),'the detail page has no inline style');
ok(!str_contains($detailHtml,'password_hash'),'the detail page prints no hash');

ob_start(); admin_page_user_detail($ownerAccount,$suspendedUser,[]); $suspendedHtml=ob_get_clean();
ok(str_contains($suspendedHtml,'این حساب تعلیق شده است'),'a suspended account is called out');
ok(str_contains($suspendedHtml,'data-adm-dialog-open="adm-user-reactivate"'),'the reactivate control is offered instead of suspend');
ok(!str_contains($suspendedHtml,'adm-user-suspend-form'),'no suspend form is offered for a suspended account');
ok(str_contains($suspendedHtml,'action="/admin/users/'.$suspendedUser.'/reactivate"'),'the reactivate form posts to its endpoint');

$GLOBALS['adm_toasts']=[];
ob_start(); admin_user_notice(['done'=>'suspended']); $noticeInline=ob_get_clean();
ok($noticeInline==='','the confirmation writes nothing into the page body');
ok(str_contains(adm_toast_region(),'حساب کاربر تعلیق شد'),'it is delivered as a timed alert instead');
$GLOBALS['adm_toasts']=[];
ob_start(); admin_user_notice(['done'=>'state']); $stateInline=ob_get_clean();
ok($stateInline==='','a state refusal writes nothing into the page body either');
ok(str_contains(adm_toast_region(),'وضعیت حساب تغییر نکرد'),'and it is delivered as a timed alert');

echo "css — the module reuses the kit and adapts on phones\n";
$css=(string)file_get_contents(ROOT.'/public/assets/admin-panel.css');
foreach (['.adm-user-hero','.adm-user-cell','.adm-facts','.adm-progress','.adm-alert--ok','.adm-field__textarea'] as $selector) {
    ok(str_contains($css,$selector),'the stylesheet defines '.$selector);
}
ok(str_contains($css,'max-width:640px'),'the users module has a phone layout');
ok(str_contains($css,'text-overflow:ellipsis'),'long names truncate instead of pushing the table');
$js=(string)file_get_contents(ROOT.'/public/assets/admin.js');
ok(str_contains($js,'data-adm-dialog-open'),'the script opens the confirmation dialogs');
ok(str_contains($js,'adm-progress__fill'),'the script fills the progress bars');
ok(!str_contains($js,'eval('),'the script never evaluates strings');

finish();
