<?php
declare(strict_types=1);

/*
 * End-to-end HTTP suite for the admin panel shell.
 *
 * The real application is started on a loopback port with a throwaway database,
 * and every request goes through public/index.php exactly as a browser's would.
 * It checks the owner's path through the panel: the dashboard, the reserved
 * routes, the JSON endpoint, the account page, logout from inside the panel, the
 * student isolation and the undamaged public pages.
 *
 *   APP_ROOT=/var/www/noventix php tools/tests/tests-admin-panel-http.php
 */

define('ROOT',getenv('APP_ROOT') ?: '/var/www/noventix');
$work=sys_get_temp_dir().'/nv-admin-panel-http-'.bin2hex(random_bytes(4));
$dbPath=getenv('ADMIN_HTTP_DB') ?: $work.'/db.sqlite';
$sessionDir=$work.'/sessions';
$port=(int)(getenv('ADMIN_HTTP_PORT') ?: (8900+random_int(0,300)));
mkdir($work,0770,true);
mkdir($sessionDir,0770,true);
// run.sh builds the database from the deployed schema; a direct run gets the same shape.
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

q('INSERT INTO users(name,phone,role,created_at) VALUES (?,?,?,?)',['دانشجوی آزمایشی','09120000001','student',gmdate('Y-m-d H:i:s')]);
$studentId=(int)db()->lastInsertId();
q('INSERT INTO activities(user_id,event_name,created_at) VALUES (?,?,?)',[$studentId,'lesson.open',gmdate('Y-m-d H:i:s')]);

function session_file(string $dir,string $sid,array $data): void {
    ini_set('session.save_path',$dir);
    ini_set('session.use_cookies','0');
    ini_set('session.cache_limiter','');
    session_id($sid);
    @session_start();
    $_SESSION=$data;
    session_write_close();
}
$studentSid='pansid'.bin2hex(random_bytes(6));
$now=time();
session_file($sessionDir,$studentSid,['uid'=>$studentId,'authenticated_at'=>$now,'last_seen'=>$now,'csrf'=>'student-csrf']);

$log=$work.'/server.log';
$command=sprintf(
    'env APP_ROOT=%s DB_DSN=%s ADMIN_BOOTSTRAP_KEY=%s %s -d session.save_path=%s -d display_errors=0 -S 127.0.0.1:%d -t %s %s >%s 2>&1 & echo $!',
    escapeshellarg(ROOT),escapeshellarg('sqlite:'.$dbPath),escapeshellarg($bootstrapKey),escapeshellarg(PHP_BINARY),escapeshellarg($sessionDir),
    $port,escapeshellarg(ROOT.'/public'),escapeshellarg(ROOT.'/public/index.php'),escapeshellarg($log)
);
$pid=(int)trim((string)shell_exec($command));
$origin='http://127.0.0.1:'.$port;
register_shutdown_function(static function() use ($pid): void { if ($pid>0) exec('kill '.$pid.' 2>/dev/null'); });

function http_request(string $method,string $path,array $jar,?array $form=null,array $extraCookies=[]): array {
    global $origin;
    $cookies=array_merge($jar,$extraCookies);
    $pairs=[];
    foreach ($cookies as $name=>$value) $pairs[]=$name.'='.$value;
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
        if ($cookie['value']==='' || stripos($cookie['raw'],'Max-Age=0')!==false || stripos($cookie['raw'],'expires=Thu, 01 Jan 1970')!==false) unset($jar[$name]);
        else $jar[$name]=$cookie['value'];
    }
}
function csrf_from(string $body): string {
    return preg_match('~name="csrf" value="([a-f0-9]{64})"~',$body,$m) ? $m[1] : '';
}
function has_header(array $response,string $needle): bool {
    return stripos($response['headers'],$needle)!==false;
}
function json_of(string $body): array {
    $decoded=json_decode($body,true);
    return is_array($decoded) ? $decoded : [];
}

try {
    $ready=false;
    for ($i=0;$i<100;$i++) {
        $probe=@file_get_contents($origin.'/',false,stream_context_create(['http'=>['timeout'=>1]]));
        if ($probe!==false) { $ready=true; break; }
        usleep(75000);
    }
    if (!$ready) throw new RuntimeException('the test server did not start: '.substr((string)@file_get_contents($log),0,500));

    /* ---------------------------------------------------------------------
     * Anonymous access
     * ------------------------------------------------------------------ */
    echo "anonymous — nothing internal is reachable without a session\n";
    $jar=[];
    $gate=http_request('GET','/admin',$jar);
    absorb($jar,$gate);
    ok($gate['status']===200,'/admin shows the setup form before an owner exists',(string)$gate['status']);
    $setupCsrf=csrf_from($gate['body']);
    $created=http_request('POST','/admin/setup',$jar,['csrf'=>$setupCsrf,'username'=>$username,'phone'=>$phone,'password'=>$password,'password_confirmation'=>$password,'bootstrap_key'=>$bootstrapKey]);
    absorb($jar,$created);
    ok($created['status']===303,'the owner is created and signed in',(string)$created['status']);
    $signedOut=$jar;
    unset($signedOut['noventix_admin']);

    foreach (['/admin/users','/admin/analytics','/admin/account','/admin/cohort'] as $path) {
        $response=http_request('GET',$path,$signedOut);
        ok($response['status']===303 && str_contains($response['location'],'/admin'),'an anonymous request to '.$path.' is sent to the gate',(string)$response['status']);
        ok(!str_contains($response['body'],'adm-sidebar'),'the anonymous response for '.$path.' leaks no panel markup');
    }
    $api=http_request('GET','/admin/api/dashboard?range=7d',$signedOut);
    ok($api['status']===401,'the dashboard API answers an anonymous caller with 401',(string)$api['status']);
    ok(has_header($api,'Content-Type: application/json'),'the API answers JSON');
    same(json_of($api['body'])['error'] ?? '', 'unauthorized','the API names the reason');
    ok(!str_contains($api['body'],'<html'),'the API never answers with a login page');

    /* ---------------------------------------------------------------------
     * Dashboard
     * ------------------------------------------------------------------ */
    echo "dashboard — the first page the owner sees\n";
    $home=http_request('GET','/admin',$jar);
    ok($home['status']===200,'the dashboard answers 200',(string)$home['status']);
    ok(str_contains($home['body'],'<title>داشبورد مدیریت | پنل مدیریت Noventix</title>'),'the page title names the dashboard');
    ok(str_contains($home['body'],'خوش آمدید'),'the owner is greeted');
    ok(str_contains($home['body'],$username),'the owner username is shown');
    ok(str_contains($home['body'],'adm-sidebar'),'the sidebar is rendered');
    ok(str_contains($home['body'],'adm-topbar'),'the header is rendered');
    ok(str_contains($home['body'],'aria-current="page"'),'the current page is marked');
    ok(str_contains($home['body'],'adm-breadcrumb'),'the breadcrumb is rendered');
    ok(str_contains($home['body'],'data-adm-metric="users_total"'),'the user card is rendered');
    ok(str_contains($home['body'],'data-adm-metric="revenue"'),'the revenue card is rendered');
    ok(str_contains($home['body'],'data-adm-metric="tickets_open"'),'the ticket card is rendered');
    ok(str_contains($home['body'],'data-adm-metric="paid_ratio"'),'the ratio card is rendered');
    ok(substr_count($home['body'],'data-adm-chart=')===2,'two charts are rendered');
    ok(str_contains($home['body'],'رویدادهای پنل'),'the panel activity table is rendered');
    ok(str_contains($home['body'],'href="/admin?range=today"'),'the time range is a working link');
    ok(str_contains($home['body'],'خروج از پنل'),'logout is reachable');
    ok(str_contains($home['body'],'/assets/admin-panel.css'),'the panel stylesheet is linked');
    ok(str_contains($home['body'],'/assets/admin.js'),'the panel script is linked');
    ok(!preg_match('~<[^>]+\sstyle="~',$home['body']),'the page uses no inline style');
    ok(!preg_match('~<script(?![^>]*src=)[^>]*>~',$home['body']),'the page uses no inline script');
    ok(!str_contains($home['body'],$phone),'the full owner phone is not printed');
    ok(has_header($home,'Cache-Control: private, no-store'),'the dashboard is never cached');
    ok(has_header($home,'Content-Security-Policy:'),'the site CSP is still in force');

    // Static files are served by nginx in production; the loopback server hands
    // every path to index.php, so the asset check reads the shipped files.
    foreach (['admin-panel.css','admin.js','admin-auth.css'] as $asset) {
        $file=ROOT.'/public/assets/'.$asset;
        ok(is_file($file),'the asset '.$asset.' is shipped');
        ok(is_file($file) && filesize($file)>1000,'the asset '.$asset.' has content',(string)(is_file($file) ? filesize($file) : 0));
    }

    foreach (['admin/support'] as $path) {
        ok(!str_contains($home['body'],'href="/'.$path.'"'),'the reserved route '.$path.' is not a link');
    }
    ok(substr_count($home['body'],'adm-nav__soon')===1,'only the support module is still reserved',(string)substr_count($home['body'],'adm-nav__soon'));
    ok(str_contains($home['body'],'href="/admin/subscriptions"'),'the subscriptions module is a link');
    ok(str_contains($home['body'],'href="/admin/revenue"'),'the revenue module is a link');
    ok(str_contains($home['body'],'href="/admin/users"'),'the users module is a link');
    ok(str_contains($home['body'],'href="/admin/analytics"'),'the analytics module is a link');
    ok(str_contains($home['body'],'href="/admin/cohort"'),'the cohort module is a link');

    echo "dashboard — the range changes the real numbers\n";
    $today=http_request('GET','/admin?range=today',$jar);
    ok($today['status']===200,'the today range renders',(string)$today['status']);
    ok(str_contains($today['body'],'is-active'),'the active preset is marked');
    ok(str_contains($today['body'],'value="'.gmdate('Y-m-d').'"') || preg_match('~name="from" value="\d{4}-\d{2}-\d{2}"~',$today['body'])===1,'the custom form carries a real date');
    $bad=http_request('GET','/admin?range=custom&from=2026-05-10&to=2026-05-01',$jar);
    ok($bad['status']===200,'a rejected custom range still renders the page',(string)$bad['status']);
    ok(str_contains($bad['body'],'role="alert"'),'the rejected range explains itself');
    ok(str_contains($bad['body'],'تاریخ شروع نباید بعد'),'the reason is the reversed dates');

    echo "dashboard — the JSON endpoint is the same payload\n";
    $api=http_request('GET','/admin/api/dashboard?range=7d',$jar);
    ok($api['status']===200,'the API answers an owner with 200',(string)$api['status']);
    $payload=json_of($api['body']);
    ok(isset($payload['metrics']['users_total']),'the payload has the user metric');
    ok(isset($payload['series']['labels']),'the payload has series labels');
    same(count($payload['series']['labels']??[]),7,'seven days produce seven labels');
    same($payload['range']['key']??'','7d','the payload names its range');
    ok($payload['metrics']['users_total']['value']===1,'the user count matches the seeded row',(string)($payload['metrics']['users_total']['value']??''));
    ok($payload['metrics']['users_active']['value']===1,'the active count matches the seeded activity');
    ok(has_header($api,'Cache-Control: private, no-store'),'the API is never cached');
    $apiBad=http_request('GET','/admin/api/dashboard?range=custom&from=bad&to=worse',$jar);
    ok($apiBad['status']===400,'an invalid range is refused with 400',(string)$apiBad['status']);
    same(json_of($apiBad['body'])['error'] ?? '','invalid_range','the API names the invalid range');

    /* ---------------------------------------------------------------------
     * Unknown and reserved routes
     * ------------------------------------------------------------------ */
    echo "routes — unknown and reserved paths answer in the panel's voice\n";
    $unknown=http_request('GET','/admin/not-a-page',$jar);
    ok($unknown['status']===404,'an unknown path answers 404',(string)$unknown['status']);
    ok(str_contains($unknown['body'],'this page'.'') || str_contains($unknown['body'],'این صفحه در دسترس نیست'),'the 404 says the page is missing');
    ok(str_contains($unknown['body'],'adm-sidebar'),'the 404 is inside the shell, so the menu still works');
    $reserved=http_request('GET','/admin/support',$jar);
    ok($reserved['status']===404,'a reserved route answers 404 until its page exists',(string)$reserved['status']);
    ok(!str_contains($reserved['body'],'adm-table'),'the reserved route renders no fake table');
    ok((int)q("SELECT COUNT(*) FROM admin_audit_log WHERE event='admin.route.unknown'")->fetchColumn()>=2,'the refused routes are audited');

    /* ---------------------------------------------------------------------
     * Account page and logout from inside
     * ------------------------------------------------------------------ */
    echo "account — the owner's own page\n";
    $account=http_request('GET','/admin/account',$jar);
    ok($account['status']===200,'the account page answers 200',(string)$account['status']);
    ok(str_contains($account['body'],'<title>حساب و تنظیمات | پنل مدیریت Noventix</title>'),'the account page names itself');
    ok(str_contains($account['body'],$username),'the account page shows the username');
    ok(str_contains($account['body'],'مالک پلتفرم'),'the account page shows the role');
    ok(str_contains($account['body'],'۰۹۱۲') || str_contains($account['body'],'0912***67'),'the phone is shown');
    ok(!str_contains($account['body'],$phone),'the phone is masked');
    ok(str_contains($account['body'],'tab=sessions'),'the sessions tab is a link');
    ok(str_contains($account['body'],'aria-current="page"'),'the account page marks the current menu item');
    $sessions=http_request('GET','/admin/account?tab=sessions',$jar);
    ok($sessions['status']===200 && str_contains($sessions['body'],'نشست‌های فعال'),'the sessions tab renders');
    ok(str_contains($sessions['body'],'این مرورگر'),'the current session is labelled');
    ok(str_contains($sessions['body'],$username),'the shell is unchanged on the second tab');

    echo "logout — from inside the panel, with CSRF\n";
    $csrf=csrf_from($account['body']);
    ok(strlen($csrf)===64,'the account page carries a CSRF token');
    $noCsrf=http_request('POST','/admin/logout',$jar,[]);
    ok($noCsrf['status']===419,'a logout without a token is refused',(string)$noCsrf['status']);
    $still=http_request('GET','/admin/account',$jar);
    ok($still['status']===200,'the session survives the refused logout');
    $logout=http_request('POST','/admin/logout',$jar,['csrf'=>$csrf]);
    absorb($jar,$logout);
    ok($logout['status']===303,'the logout redirects',(string)$logout['status']);
    ok(str_contains($logout['location'],'out=1'),'the redirect marks the sign-out');
    $after=http_request('GET','/admin/account',$jar);
    ok($after['status']===303 && str_contains($after['location'],'/admin'),'the account page is no longer reachable',(string)$after['status']);
    $gate=http_request('GET','/admin',$jar);
    ok(str_contains($gate['body'],'ورود به پنل مدیریت') && !str_contains($gate['body'],'adm-sidebar'),'the gate shows the login form again');

    /* ---------------------------------------------------------------------
     * Student isolation and regression
     * ------------------------------------------------------------------ */
    echo "isolation — a student session never opens the panel\n";
    $studentJar=['PHPSESSID'=>$studentSid];
    $onAdmin=http_request('GET','/admin',$studentJar);
    ok($onAdmin['status']===200 && str_contains($onAdmin['body'],'ورود به پنل مدیریت'),'a student session alone gets the login form');
    ok(!str_contains($onAdmin['body'],'adm-sidebar'),'the student session sees no panel shell');
    $deep=http_request('GET','/admin/users',$studentJar);
    ok($deep['status']===303,'a student deep link is redirected',(string)$deep['status']);
    $studentApi=http_request('GET','/admin/api/dashboard',$studentJar);
    ok($studentApi['status']===401,'the API refuses a student session',(string)$studentApi['status']);

    echo "regression — the public site and the student login are untouched\n";
    $site=http_request('GET','/',[]);
    ok($site['status']===200,'the home page still answers 200',(string)$site['status']);
    $studentLogin=http_request('GET','/login',[]);
    ok($studentLogin['status']===200,'the student login page still answers 200',(string)$studentLogin['status']);
    $dash=http_request('GET','/dashboard/support',[]);
    ok($dash['status']===303 && str_contains($dash['location'],'/login'),'an anonymous student dashboard still redirects to login');
    $studentDash=http_request('GET','/dashboard/support',$studentJar);
    ok($studentDash['status']===200,'a signed-in student still reaches the support center',(string)$studentDash['status']);
    $legacy=http_request('POST','/admin/activate',$studentJar,['csrf'=>'student-csrf','phone'=>'09120000001','plan'=>'pro']);
    ok($legacy['status']===403,'the legacy student admin endpoint still uses the student session',(string)$legacy['status']);

    echo "expiry — an expired session is handled the same over every route\n";
    $loginJar=[];
    $page=http_request('GET','/admin',$loginJar);
    absorb($loginJar,$page);
    $login=http_request('POST','/admin/login',$loginJar,['csrf'=>csrf_from($page['body']),'username'=>$username,'phone'=>$phone,'password'=>$password]);
    absorb($loginJar,$login);
    ok($login['status']===303,'the owner signs in again',(string)$login['status']);
    q('UPDATE admin_sessions SET expires_at=?',[time()-1]);
    $expired=http_request('GET','/admin',$loginJar);
    ok($expired['status']===200 && str_contains($expired['body'],'ورود به پنل مدیریت'),'an expired session returns to the login form');
    ok(!str_contains($expired['body'],'adm-sidebar'),'an expired session sees no panel');
    $expiredApi=http_request('GET','/admin/api/dashboard',$loginJar);
    ok($expiredApi['status']===401,'the API rejects the expired session',(string)$expiredApi['status']);
} catch (Throwable $e) {
    $fail++;
    echo '  FAIL suite aborted — '.$e->getMessage()."\n";
} finally {
    echo "\n$pass passed, $fail failed\n";
    echo "log: $log\n";
}
exit($fail===0 ? 0 : 1);
