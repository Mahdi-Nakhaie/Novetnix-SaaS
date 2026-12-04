<?php
declare(strict_types=1);

/*
 * End-to-end HTTP suite for the users module.
 *
 * The real application runs on a loopback port with its own database, so every
 * request goes through public/index.php, the owner guard and the module's own
 * CSRF check exactly as a browser's would. The suite covers the list and its
 * filters, the detail page, the two management operations, the audit trail, the
 * suspension guard on the student side, and the paths that must stay closed.
 *
 *   APP_ROOT=/var/www/noventix php tools/tests/tests-admin-users-http.php
 */

define('ROOT',getenv('APP_ROOT') ?: '/var/www/noventix');
$work=sys_get_temp_dir().'/nv-users-http-'.bin2hex(random_bytes(4));
$dbPath=getenv('USERS_HTTP_DB') ?: $work.'/db.sqlite';
$sessionDir=$work.'/sessions';
$port=(int)(getenv('USERS_HTTP_PORT') ?: (9700+random_int(0,250)));
mkdir($work,0770,true);
mkdir($sessionDir,0770,true);
if (!is_file($dbPath)) {
    $pdo=new PDO('sqlite:'.$dbPath);
    $pdo->exec((string)file_get_contents(ROOT.'/database/schema.sqlite.sql'));
    foreach (glob(ROOT.'/database/migrations/*.sqlite.sql') ?: [] as $migration) {
        try { $pdo->exec((string)file_get_contents($migration)); } catch (Throwable $e) { }
    }
    $pdo=null;
}

$bootstrapKey=bin2hex(random_bytes(32));
$username='mahdi.owner';
$phone='09121234567';
$password='Noventix2026!';

$pass=0; $fail=0;
function ok(bool $condition,string $label,mixed $detail=''): void {
    global $pass,$fail;
    $detail=(string)$detail;
    if ($condition) { $pass++; echo "  ok  $label\n"; }
    else { $fail++; echo "  FAIL $label".($detail!==''?' — '.$detail:'')."\n"; }
}
function same(mixed $got,mixed $want,string $label): void {
    ok($got===$want,$label,'got '.var_export($got,true));
}

putenv('DB_DSN=sqlite:'.$dbPath);
putenv('ADMIN_BOOTSTRAP_KEY='.$bootstrapKey);
require ROOT.'/src/app.php';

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
function seed_user(string $name,string $phone,int $daysAgo): int {
    q('INSERT INTO users(name,phone,role,created_at) VALUES (?,?,?,?)',[$name,$phone,'student',local_utc(days_ago($daysAgo))]);
    return (int)db()->lastInsertId();
}

$ali=seed_user('علی رضایی','09121110001',40);
$sara=seed_user('سارا محمدی','09121110002',20);
$reza=seed_user('رضا کریمی','09121110003',5);
q('INSERT INTO activities(user_id,event_name,created_at) VALUES (?,?,?)',[$ali,'user_logged_in',local_utc(days_ago(30))]);
q('INSERT INTO activities(user_id,event_name,created_at) VALUES (?,?,?)',[$sara,'lesson_completed',local_utc(days_ago(4))]);

function session_file(string $dir,string $sid,array $data): void {
    ini_set('session.save_path',$dir);
    ini_set('session.use_cookies','0');
    ini_set('session.cache_limiter','');
    session_id($sid);
    @session_start();
    $_SESSION=$data;
    session_write_close();
}
$studentSid='usersid'.bin2hex(random_bytes(5));
$now=time();
session_file($sessionDir,$studentSid,['uid'=>$sara,'authenticated_at'=>$now,'last_seen'=>$now,'csrf'=>'student-csrf']);

$log=$work.'/server.log';
$command=sprintf(
    'env APP_ROOT=%s DB_DSN=%s ADMIN_BOOTSTRAP_KEY=%s %s -d session.save_path=%s -d display_errors=0 -S 127.0.0.1:%d -t %s %s >%s 2>&1 & echo $!',
    escapeshellarg(ROOT),escapeshellarg('sqlite:'.$dbPath),escapeshellarg($bootstrapKey),escapeshellarg(PHP_BINARY),escapeshellarg($sessionDir),
    $port,escapeshellarg(ROOT.'/public'),escapeshellarg(ROOT.'/public/index.php'),escapeshellarg($log)
);
$pid=(int)trim((string)shell_exec($command));
$origin='http://127.0.0.1:'.$port;
register_shutdown_function(static function() use ($pid): void { if ($pid>0) exec('kill '.$pid.' 2>/dev/null'); });

function http_request(string $method,string $path,array $jar,?array $form=null): array {
    global $origin;
    $pairs=[];
    foreach ($jar as $name=>$value) $pairs[]=$name.'='.$value;
    $ch=curl_init($origin.$path);
    $headers=[];
    if ($pairs) $headers[]='Cookie: '.implode('; ',$pairs);
    if ($form!==null) {
        curl_setopt($ch,CURLOPT_POSTFIELDS,http_build_query($form));
        $headers[]='Content-Type: application/x-www-form-urlencoded';
    }
    curl_setopt_array($ch,[
        CURLOPT_CUSTOMREQUEST=>$method,
        CURLOPT_RETURNTRANSFER=>true,
        CURLOPT_FOLLOWLOCATION=>false,
        CURLOPT_HEADER=>true,
        CURLOPT_TIMEOUT=>15,
        CURLOPT_HTTPHEADER=>$headers,
    ]);
    $raw=(string)curl_exec($ch);
    $status=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);
    $headerSize=(int)curl_getinfo($ch,CURLINFO_HEADER_SIZE);
    curl_close($ch);
    $rawHeaders=substr($raw,0,$headerSize);
    $body=substr($raw,$headerSize);
    $location='';
    if (preg_match('~^Location:\s*(.+)$~mi',$rawHeaders,$m)) $location=trim($m[1]);
    $setCookies=[];
    if (preg_match_all('~^Set-Cookie:\s*([^=]+)=([^;]*)(;[^\r\n]*)?\r?$~mi',$rawHeaders,$m,PREG_SET_ORDER)) {
        foreach ($m as $one) $setCookies[trim($one[1])]=['value'=>$one[2],'raw'=>trim($one[0])];
    }
    return ['status'=>$status,'body'=>$body,'headers'=>$rawHeaders,'location'=>$location,'set_cookies'=>$setCookies];
}
function absorb(array &$jar,array $response): void {
    foreach ($response['set_cookies'] as $name=>$cookie) {
        if ($cookie['value']==='' || stripos($cookie['raw'],'Max-Age=0')!==false) unset($jar[$name]);
        else $jar[$name]=$cookie['value'];
    }
}
function has_header(array $response,string $needle): bool {
    return stripos($response['headers'],$needle)!==false;
}
function csrf_from(string $body): string {
    return preg_match('~name="csrf" value="([a-f0-9]{64})"~',$body,$m) ? $m[1] : '';
}

try {
    $ready=false;
    for ($i=0;$i<100;$i++) {
        $probe=@file_get_contents($origin.'/',false,stream_context_create(['http'=>['timeout'=>1]]));
        if ($probe!==false) { $ready=true; break; }
        usleep(75000);
    }
    if (!$ready) throw new RuntimeException('the test server did not start: '.substr((string)@file_get_contents($log),0,500));

    /* ------------------------------------------------------------------
     * Owner sign-in
     * --------------------------------------------------------------- */
    echo "access — the module is owner-only\n";
    $jar=[];
    $gate=http_request('GET','/admin',$jar);
    absorb($jar,$gate);
    $created=http_request('POST','/admin/setup',$jar,[
        'csrf'=>csrf_from($gate['body']),'username'=>$username,'phone'=>$phone,'password'=>$password,
        'password_confirmation'=>$password,'bootstrap_key'=>$bootstrapKey,
    ]);
    absorb($jar,$created);
    ok($created['status']===303,'the owner is created and signed in',(string)$created['status']);
    $anonymous=$jar; unset($anonymous['noventix_admin']);

    foreach (['/admin/users','/admin/users/'.$ali] as $path) {
        $response=http_request('GET',$path,$anonymous);
        ok($response['status']===303,'an anonymous request to '.$path.' is sent to the gate',(string)$response['status']);
        ok(!str_contains($response['body'],'adm-sidebar'),'no panel markup leaks for '.$path);
    }
    $studentJar=['PHPSESSID'=>$studentSid];
    $studentList=http_request('GET','/admin/users',$studentJar);
    ok($studentList['status']===303,'a student session is redirected away from the list',(string)$studentList['status']);
    $studentDetail=http_request('GET','/admin/users/'.$ali,$studentJar);
    ok($studentDetail['status']===303,'a student session is redirected away from a detail page',(string)$studentDetail['status']);

    echo "list — filters are applied by the server\n";
    $list=http_request('GET','/admin/users',$jar);
    ok($list['status']===200,'the list answers 200',(string)$list['status']);
    ok(str_contains($list['body'],'<title>مدیریت کاربران | پنل مدیریت Noventix</title>'),'the list names itself');
    ok(str_contains($list['body'],'علی رضایی'),'the seeded account is listed');
    ok(str_contains($list['body'],'aria-current="page"'),'the users menu item is active');
    ok(str_contains($list['body'],'href="/admin/users/'.$ali.'"'),'the row links to its detail page');
    ok(str_contains($list['body'],'adm-card__count'),'the account count is shown');
    ok(has_header($list,'Cache-Control: private, no-store'),'the list is never cached');
    ok(!preg_match('~<[^>]+\sstyle="~',$list['body']),'the list has no inline style');
    ok(!str_contains($list['body'],'password_hash'),'no hash column is printed');

    $search=http_request('GET','/admin/users?q='.rawurlencode('سارا'),$jar);
    ok(str_contains($search['body'],'سارا محمدی'),'a name search finds the account');
    ok(!str_contains($search['body'],'علی رضایی'),'the name search excludes other accounts');
    ok(str_contains($search['body'],'value="سارا"'),'the search value survives the render');

    $phoneSearch=http_request('GET','/admin/users?q=09121110003',$jar);
    ok(str_contains($phoneSearch['body'],'رضا کریمی'),'a phone search finds the account');
    ok(!str_contains($phoneSearch['body'],'سارا محمدی'),'the phone search excludes other accounts');

    $idSearch=http_request('GET','/admin/users?q='.$sara,$jar);
    ok(str_contains($idSearch['body'],'سارا محمدی'),'an id search finds the account');

    $filtered=http_request('GET','/admin/users?status=suspended',$jar);
    ok(str_contains($filtered['body'],'کاربری با این فیلترها پیدا نشد'),'the suspended filter is empty before any suspension');

    $dated=http_request('GET','/admin/users?from='.days_ago(10).'&to='.days_ago(1),$jar);
    ok(str_contains($dated['body'],'رضا کریمی'),'the date window keeps the account inside it');
    ok(!str_contains($dated['body'],'علی رضایی'),'the date window drops the account outside it');
    $badDate=http_request('GET','/admin/users?from=2026-13-45',$jar);
    ok(str_contains($badDate['body'],'تاریخ شروع ثبت‌نام معتبر نیست'),'an invalid date is explained');

    $sorted=http_request('GET','/admin/users?usort=created&udir=asc',$jar);
    ok(str_contains($sorted['body'],'علی رضایی'),'the ascending sort still lists every account');
    $injection=http_request('GET','/admin/users?q='.rawurlencode("' OR 1=1 --").'&status='.rawurlencode("active' OR 1=1 --"),$jar);
    ok($injection['status']===200,'an injected filter renders normally',(string)$injection['status']);
    ok(str_contains($injection['body'],'کاربری با این فیلترها پیدا نشد'),'the injected text is treated as a literal search');

    echo "detail — the account bundle over HTTP\n";
    $detail=http_request('GET','/admin/users/'.$ali,$jar);
    ok($detail['status']===200,'the detail page answers 200',(string)$detail['status']);
    ok(str_contains($detail['body'],'علی رضایی'),'the detail page names the user');
    ok(str_contains($detail['body'],'اطلاعات حساب'),'the account section is rendered');
    ok(str_contains($detail['body'],'فعالیت کاربر'),'the activity section is rendered');
    ok(str_contains($detail['body'],'وضعیت آموزشی'),'the education section is rendered');
    ok(str_contains($detail['body'],'adm-user-suspend-form'),'the suspend form is present');
    ok(str_contains($detail['body'],'action="/admin/users/'.$ali.'/suspend"'),'the suspend form targets the account');
    ok(str_contains($detail['body'],'adm-breadcrumb'),'the detail page has a breadcrumb');
    ok(!str_contains($detail['body'],'password_hash'),'the detail page prints no hash');
    $missing=http_request('GET','/admin/users/999999',$jar);
    ok($missing['status']===404,'an unknown account answers 404',(string)$missing['status']);
    ok(str_contains($missing['body'],'این صفحه در دسترس نیست'),'the 404 is the panel 404');
    $malformed=http_request('GET','/admin/users/abc',$jar);
    ok($malformed['status']===404,'a non-numeric id answers 404',(string)$malformed['status']);
    $zero=http_request('GET','/admin/users/0',$jar);
    ok($zero['status']===404,'a zero id answers 404',(string)$zero['status']);

    /* ------------------------------------------------------------------
     * Management operations
     * --------------------------------------------------------------- */
    echo "suspend — CSRF, validation, state and audit\n";
    $csrf=csrf_from($detail['body']);
    ok(strlen($csrf)===64,'the detail page carries a CSRF token');
    $noToken=http_request('POST','/admin/users/'.$sara.'/suspend',$jar,['reason'=>'دلیل تست']);
    ok($noToken['status']===419,'a suspension without a token is refused',(string)$noToken['status']);
    same((string)q('SELECT status FROM users WHERE id=?',[$sara])->fetchColumn(),'active','the refused request changed nothing');

    $shortReason=http_request('POST','/admin/users/'.$sara.'/suspend',$jar,['csrf'=>$csrf,'reason'=>'ab']);
    ok($shortReason['status']===303,'a short reason is answered with a redirect',(string)$shortReason['status']);
    ok(str_contains($shortReason['location'],'done=invalid'),'the redirect names the validation problem');
    same((string)q('SELECT status FROM users WHERE id=?',[$sara])->fetchColumn(),'active','a short reason changes nothing');

    $suspended=http_request('POST','/admin/users/'.$sara.'/suspend',$jar,['csrf'=>$csrf,'reason'=>'نقض شرایط استفاده']);
    ok($suspended['status']===303,'a valid suspension redirects',(string)$suspended['status']);
    ok(str_contains($suspended['location'],'done=suspended'),'the redirect marks the suspension');
    same((string)q('SELECT status FROM users WHERE id=?',[$sara])->fetchColumn(),'suspended','the account is suspended in the database');
    same((string)q('SELECT suspended_reason FROM users WHERE id=?',[$sara])->fetchColumn(),'نقض شرایط استفاده','the reason is stored');
    $auditRow=q("SELECT detail FROM admin_audit_log WHERE event='admin.user.suspend' ORDER BY id DESC LIMIT 1")->fetch();
    ok($auditRow!==false && str_contains((string)$auditRow['detail'],'"user_id":'.$sara),'the audit row names the account');
    ok($auditRow!==false && !str_contains((string)$auditRow['detail'],$phone),'the audit row carries no personal data beyond the id');

    $afterSuspend=http_request('GET','/admin/users/'.$sara,$jar);
    ok(str_contains($afterSuspend['body'],'این حساب تعلیق شده است'),'the detail page shows the suspension');
    ok(str_contains($afterSuspend['body'],'data-adm-dialog-open="adm-user-reactivate"'),'the reactivate control replaces suspend');
    $listAfter=http_request('GET','/admin/users?status=suspended',$jar);
    ok(str_contains($listAfter['body'],'سارا محمدی'),'the suspended filter now finds the account');

    echo "suspend — the student side is really blocked\n";
    $blockedLogin=http_request('POST','/auth/login',$studentJar,['csrf'=>'student-csrf','phone'=>'09121110002','password'=>'wrong-password']);
    ok($blockedLogin['status']===303,'a login attempt is answered',(string)$blockedLogin['status']);
    $studentPage=http_request('GET','/dashboard/support',$studentJar);
    ok($studentPage['status']===303,'the suspended student session no longer reaches a protected page',(string)$studentPage['status']);
    ok(str_contains($studentPage['location'],'/login'),'the suspended session is sent to the login page');
    $studentAgain=http_request('GET','/dashboard/support',['PHPSESSID'=>$studentSid]);
    ok($studentAgain['status']===303,'the session stays closed on the next request',(string)$studentAgain['status']);

    echo "reactivate — CSRF, state and audit\n";
    $reactivatePage=http_request('GET','/admin/users/'.$sara,$jar);
    $reactivateCsrf=csrf_from($reactivatePage['body']);
    $noReactivateToken=http_request('POST','/admin/users/'.$sara.'/reactivate',$jar,[]);
    ok($noReactivateToken['status']===419,'a reactivation without a token is refused',(string)$noReactivateToken['status']);
    same((string)q('SELECT status FROM users WHERE id=?',[$sara])->fetchColumn(),'suspended','the refused reactivation changed nothing');
    $reactivated=http_request('POST','/admin/users/'.$sara.'/reactivate',$jar,['csrf'=>$reactivateCsrf]);
    ok($reactivated['status']===303,'a valid reactivation redirects',(string)$reactivated['status']);
    ok(str_contains($reactivated['location'],'done=active'),'the redirect marks the new state');
    same((string)q('SELECT status FROM users WHERE id=?',[$sara])->fetchColumn(),'active','the account is active again');
    same((int)q("SELECT COUNT(*) FROM admin_audit_log WHERE event='admin.user.reactivate'")->fetchColumn(),1,'the reactivation is audited');
    $again=http_request('POST','/admin/users/'.$sara.'/reactivate',$jar,['csrf'=>$reactivateCsrf]);
    ok(str_contains($again['location'],'done=state'),'a second reactivation reports the state');
    same((int)q("SELECT COUNT(*) FROM admin_audit_log WHERE event='admin.user.reactivate'")->fetchColumn(),1,'a refused second reactivation writes no audit row');

    echo "scope — the module cannot touch staff or unknown paths\n";
    $staff=seed_user('مدیر','09121110009',10);
    q("UPDATE users SET role='owner' WHERE id=?",[$staff]);
    $staffDetail=http_request('GET','/admin/users/'.$staff,$jar);
    ok(str_contains($staffDetail['body'],'مدیر'),'a staff account is visible read-only');
    ok(!str_contains($staffDetail['body'],'adm-user-suspend-form'),'no suspend form is offered for staff');
    $staffSuspend=http_request('POST','/admin/users/'.$staff.'/suspend',$jar,['csrf'=>$csrf,'reason'=>'تلاش غیرمجاز']);
    ok(str_contains($staffSuspend['location'],'done=forbidden'),'suspending staff is refused');
    same((string)q('SELECT status FROM users WHERE id=?',[$staff])->fetchColumn(),'active','the staff account is untouched');
    $unknownAction=http_request('POST','/admin/users/'.$ali.'/delete',$jar,['csrf'=>$csrf]);
    ok($unknownAction['status']===404,'an unregistered action answers 404',(string)$unknownAction['status']);
    ok((int)q('SELECT COUNT(*) FROM users')->fetchColumn()>=4,'no account was deleted');

    echo "regression — the rest of the panel and the site still work\n";
    $home=http_request('GET','/admin',$jar);
    ok($home['status']===200 && str_contains($home['body'],'adm-sidebar'),'the dashboard still renders',(string)$home['status']);
    $analytics=http_request('GET','/admin/analytics',$jar);
    ok($analytics['status']===200,'the analytics page still renders',(string)$analytics['status']);
    $cohort=http_request('GET','/admin/cohort',$jar);
    ok($cohort['status']===200,'the cohort page still renders',(string)$cohort['status']);
    $account=http_request('GET','/admin/account',$jar);
    ok($account['status']===200,'the account page still renders',(string)$account['status']);
    $reserved=http_request('GET','/admin/subscriptions',$jar);
    ok($reserved['status']===404,'the still-unbuilt subscriptions module answers 404',(string)$reserved['status']);
    $site=http_request('GET','/',[]);
    ok($site['status']===200,'the public home page still answers 200',(string)$site['status']);
    $login=http_request('GET','/login',[]);
    ok($login['status']===200,'the student login page still answers 200',(string)$login['status']);
} catch (Throwable $e) {
    $fail++;
    echo '  FAIL suite aborted — '.$e->getMessage()."\n";
} finally {
    echo "\n$pass passed, $fail failed\n";
    echo "log: $log\n";
}
exit($fail===0 ? 0 : 1);
