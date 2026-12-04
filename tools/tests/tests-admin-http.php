<?php
declare(strict_types=1);

/*
 * End-to-end HTTP suite for the admin panel: one-time bootstrap, login with all
 * three credentials, the independent admin session, route protection, logout,
 * CSRF, throttling and the student-side regression.
 *
 * The real application is started on a loopback port with a throwaway database
 * and its own session directory. Every request goes through public/index.php,
 * exactly as a browser's would; nothing is simulated at the service layer.
 *
 *   APP_ROOT=/var/www/noventix php tools/tests/tests-admin-http.php
 */

define('ROOT',getenv('APP_ROOT') ?: '/var/www/noventix');
$work=sys_get_temp_dir().'/nv-admin-http-'.bin2hex(random_bytes(4));
$dbPath=getenv('ADMIN_HTTP_DB') ?: $work.'/db.sqlite';
$sessionDir=$work.'/sessions';
$port=(int)(getenv('ADMIN_HTTP_PORT') ?: (8500+random_int(0,300)));
mkdir($work,0770,true);
mkdir($sessionDir,0770,true);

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

// The test process reads the same database the server writes, for assertions
// about what actually landed on disk.
putenv('DB_DSN=sqlite:'.$dbPath);
putenv('ADMIN_BOOTSTRAP_KEY='.$bootstrapKey);
require ROOT.'/src/app.php';

// A student account and a real student session file, so the isolation test uses
// the same mechanism the site uses.
q('INSERT INTO users(name,phone,role) VALUES (?,?,?)',['دانشجوی آزمایشی','09120000001','student']);
$studentId=(int)db()->lastInsertId();
function session_file(string $dir,string $sid,array $data): void {
    ini_set('session.save_path',$dir);
    ini_set('session.use_cookies','0');
    ini_set('session.cache_limiter','');
    session_id($sid);
    @session_start();
    $_SESSION=$data;
    session_write_close();
}
$studentSid='adminsid'.bin2hex(random_bytes(6));
$now=time();
session_file($sessionDir,$studentSid,['uid'=>$studentId,'authenticated_at'=>$now,'last_seen'=>$now,'csrf'=>'student-csrf']);

// ---- server ---------------------------------------------------------------
$log=$work.'/server.log';
$command=sprintf(
    'env APP_ROOT=%s DB_DSN=%s ADMIN_BOOTSTRAP_KEY=%s %s -d session.save_path=%s -d display_errors=0 -S 127.0.0.1:%d -t %s %s >%s 2>&1 & echo $!',
    escapeshellarg(ROOT),escapeshellarg('sqlite:'.$dbPath),escapeshellarg($bootstrapKey),escapeshellarg(PHP_BINARY),escapeshellarg($sessionDir),
    $port,escapeshellarg(ROOT.'/public'),escapeshellarg(ROOT.'/public/index.php'),escapeshellarg($log)
);
$pid=(int)trim((string)shell_exec($command));
$origin='http://127.0.0.1:'.$port;
register_shutdown_function(static function() use ($pid): void { if ($pid>0) exec('kill '.$pid.' 2>/dev/null'); });

// ---- HTTP client ----------------------------------------------------------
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

try {
    $ready=false;
    for ($i=0;$i<100;$i++) {
        $probe=@file_get_contents($origin.'/',false,stream_context_create(['http'=>['timeout'=>1]]));
        if ($probe!==false) { $ready=true; break; }
        usleep(75000);
    }
    if (!$ready) throw new RuntimeException('the test server did not start: '.substr((string)@file_get_contents($log),0,500));

    /* ---------------------------------------------------------------------
     * Bootstrap page
     * ------------------------------------------------------------------ */
    echo "bootstrap page — shown only while the gate is open\n";
    $jar=[];
    $page=http_request('GET','/admin',$jar);
    absorb($jar,$page);
    ok($page['status']===200,'/admin answers 200 when the key is set and no owner exists',$page['status']);
    ok(str_contains($page['body'],'ساخت حساب مالک'),'the setup form is rendered');
    ok(str_contains($page['body'],'name="password_confirmation"'),'the password confirmation field exists');
    ok(str_contains($page['body'],'name="bootstrap_key"'),'the bootstrap key field exists');
    ok(str_contains($page['body'],'data-password-toggle'),'the password can be shown and hidden');
    ok(str_contains($page['body'],'/assets/admin-auth.css'),'the admin stylesheet is loaded');
    ok(str_contains($page['body'],'/assets/admin-auth.js'),'the admin script is loaded');
    ok(!str_contains($page['body'],'ثبت‌نام'),'no public admin registration link is shown');
    ok(!str_contains($page['body'],'ADMIN_BOOTSTRAP_KEY'),'the environment variable name is not shown');
    ok(!str_contains($page['body'],'admin_accounts'),'no table or schema name is shown');
    ok(!str_contains($page['body'],'Argon2'),'no hashing detail is shown');
    ok(isset($page['set_cookies']['noventix_admin_csrf']),'a pre-login CSRF cookie is set');
    $csrfCookie=$page['set_cookies']['noventix_admin_csrf']['raw'] ?? '';
    ok(stripos($csrfCookie,'HttpOnly')!==false,'the CSRF cookie is HttpOnly',$csrfCookie);
    ok(stripos($csrfCookie,'SameSite=Lax')!==false,'the CSRF cookie is SameSite=Lax',$csrfCookie);
    ok(stripos($csrfCookie,'path=/admin')!==false || stripos($csrfCookie,'Path=/admin')!==false,'the CSRF cookie is scoped to /admin',$csrfCookie);
    ok(has_header($page,'Cache-Control: private, no-store'),'the page is never cached');
    ok(has_header($page,'X-Robots-Tag: noindex'),'the page is marked noindex');
    ok(has_header($page,'X-Frame-Options: DENY'),'the page cannot be framed');
    ok(has_header($page,'Content-Security-Policy:'),'the site CSP is still in force');
    ok(!preg_match('~<[^>]+\sstyle="~',$page['body']),'the page uses no inline style attribute');
    ok(!preg_match('~<script(?![^>]*src=)[^>]*>~',$page['body']),'the page uses no inline script');
    $setupCsrf=csrf_from($page['body']);
    ok(strlen($setupCsrf)===64,'the setup form carries a CSRF token');

    $setupPage=http_request('GET','/admin/setup',$jar);
    absorb($jar,$setupPage);
    ok($setupPage['status']===200,'/admin/setup answers 200 while the gate is open',$setupPage['status']);
    ok(str_contains($setupPage['body'],'ساخت حساب مالک'),'the direct setup path renders the same form');

    /* ---------------------------------------------------------------------
     * Bootstrap abuse and validation
     * ------------------------------------------------------------------ */
    echo "bootstrap — CSRF, key and input are enforced server-side\n";
    $noCsrf=http_request('POST','/admin/setup',$jar,['username'=>$username,'phone'=>$phone,'password'=>$password,'password_confirmation'=>$password,'bootstrap_key'=>$bootstrapKey]);
    ok($noCsrf['status']===419,'a setup POST without a CSRF token is refused',(string)$noCsrf['status']);
    ok((int)q('SELECT COUNT(*) FROM admin_accounts')->fetchColumn()===0,'the refused POST created no owner');

    $wrongKey=http_request('POST','/admin/setup',$jar,['csrf'=>$setupCsrf,'username'=>$username,'phone'=>$phone,'password'=>$password,'password_confirmation'=>$password,'bootstrap_key'=>str_repeat('x',64)]);
    absorb($jar,$wrongKey);
    ok($wrongKey['status']===200,'a wrong bootstrap key is answered as a form error',(string)$wrongKey['status']);
    ok(str_contains($wrongKey['body'],'کلید راه‌اندازی معتبر نیست'),'the wrong key is named as the problem');
    ok((int)q('SELECT COUNT(*) FROM admin_accounts')->fetchColumn()===0,'the wrong key created no owner');

    $badUsername=http_request('POST','/admin/setup',$jar,['csrf'=>$setupCsrf,'username'=>'ab','phone'=>$phone,'password'=>$password,'password_confirmation'=>$password,'bootstrap_key'=>$bootstrapKey]);
    absorb($jar,$badUsername);
    ok($badUsername['status']===200,'an invalid username is answered as a form error',(string)$badUsername['status']);
    ok(str_contains($badUsername['body'],'نام کاربری باید'),'the username rule is explained');
    $badPhone=http_request('POST','/admin/setup',$jar,['csrf'=>$setupCsrf,'username'=>$username,'phone'=>'123','password'=>$password,'password_confirmation'=>$password,'bootstrap_key'=>$bootstrapKey]);
    absorb($jar,$badPhone);
    ok($badPhone['status']===200,'an invalid mobile is answered as a form error',(string)$badPhone['status']);
    ok(str_contains($badPhone['body'],'شماره موبایل معتبر'),'the mobile rule is explained');
    $weakPassword=http_request('POST','/admin/setup',$jar,['csrf'=>$setupCsrf,'username'=>$username,'phone'=>$phone,'password'=>'short','password_confirmation'=>'short','bootstrap_key'=>$bootstrapKey]);
    absorb($jar,$weakPassword);
    ok(str_contains($weakPassword['body'],'رمز عبور باید بین'),'the password length rule is explained');
    $mismatch=http_request('POST','/admin/setup',$jar,['csrf'=>$setupCsrf,'username'=>$username,'phone'=>$phone,'password'=>$password,'password_confirmation'=>'Noventix2025!','bootstrap_key'=>$bootstrapKey]);
    absorb($jar,$mismatch);
    ok(str_contains($mismatch['body'],'تکرار رمز عبور'),'a password mismatch is explained');
    ok((int)q('SELECT COUNT(*) FROM admin_accounts')->fetchColumn()===0,'invalid input created no owner');
    $badInput=$mismatch;

    /* ---------------------------------------------------------------------
     * Successful bootstrap
     * ------------------------------------------------------------------ */
    echo "bootstrap — one valid submission creates the owner and closes the gate\n";
    $setupCsrf=csrf_from($badInput['body']);
    $created=http_request('POST','/admin/setup',$jar,['csrf'=>$setupCsrf,'username'=>$username,'phone'=>$phone,'password'=>$password,'password_confirmation'=>$password,'bootstrap_key'=>$bootstrapKey]);
    absorb($jar,$created);
    ok($created['status']===303,'a successful setup redirects',(string)$created['status']);
    ok(str_contains($created['location'],'/admin'),'the redirect target is /admin',$created['location']);
    ok(isset($created['set_cookies']['noventix_admin']),'an admin session cookie is issued');
    $sessionCookieRaw=$created['set_cookies']['noventix_admin']['raw'] ?? '';
    ok(stripos($sessionCookieRaw,'HttpOnly')!==false,'the session cookie is HttpOnly',$sessionCookieRaw);
    ok(stripos($sessionCookieRaw,'SameSite=Lax')!==false,'the session cookie is SameSite=Lax',$sessionCookieRaw);
    ok(stripos($sessionCookieRaw,'path=/admin')!==false || stripos($sessionCookieRaw,'Path=/admin')!==false,'the session cookie is scoped to /admin',$sessionCookieRaw);
    ok(stripos($sessionCookieRaw,'Secure')===false,'the Secure flag follows HTTPS (absent on this HTTP probe)',$sessionCookieRaw);
    $ownerRow=q('SELECT * FROM admin_accounts')->fetch();
    ok($ownerRow!==false,'the owner row exists');
    ok(str_starts_with((string)($ownerRow['password_hash'] ?? ''),'$argon2id$') || str_starts_with((string)($ownerRow['password_hash'] ?? ''),'$2y$'),'the password is stored as a hash');
    ok(!str_contains((string)file_get_contents($dbPath),$password),'the raw password is not in the database file');
    ok((string)q('SELECT state FROM admin_bootstrap WHERE id=1')->fetchColumn()==='consumed','the bootstrap guard is consumed');
    ok((int)q('SELECT COUNT(*) FROM admin_audit_log WHERE event=?',['admin.bootstrap.success'])->fetchColumn()===1,'the bootstrap is audited');

    echo "bootstrap — the owner page proves the session and the guard\n";
    $home=http_request('GET','/admin',$jar);
    ok($home['status']===200,'the owner page answers 200',$home['status']);
    ok(str_contains($home['body'],'پنل مدیریت Noventix'),'the panel title is shown');
    ok(str_contains($home['body'],'مالک وارد شده است'),'the owner login status is shown');
    ok(str_contains($home['body'],$username),'the signed-in username is shown');
    ok(str_contains($home['body'],'خروج از پنل'),'the logout control is shown');
    ok(!str_contains($home['body'],'ساخت حساب مالک'),'the setup form is gone');
    ok(has_header($home,'Cache-Control: private, no-store'),'the owner page is never cached');

    echo "bootstrap — setup stays closed for everyone afterwards\n";
    $setupAsOwner=http_request('GET','/admin/setup',$jar);
    ok($setupAsOwner['status']===303,'a signed-in owner is redirected away from setup',(string)$setupAsOwner['status']);
    ok(str_contains($setupAsOwner['location'],'/admin'),'the redirect goes to the panel',$setupAsOwner['location']);
    $freshJar=[];
    $freshPage=http_request('GET','/admin',$freshJar);
    absorb($freshJar,$freshPage);
    ok($freshPage['status']===200 && str_contains($freshPage['body'],'ورود به پنل مدیریت'),'a fresh visitor now sees the login form');
    $freshCsrf=csrf_from($freshPage['body']);
    $replay=http_request('POST','/admin/setup',$freshJar,['csrf'=>$freshCsrf,'username'=>'second.owner','phone'=>'09129999999','password'=>$password,'password_confirmation'=>$password,'bootstrap_key'=>$bootstrapKey]);
    ok(in_array($replay['status'],[404,303],true),'a second setup POST cannot create another owner',(string)$replay['status']);
    ok((int)q('SELECT COUNT(*) FROM admin_accounts')->fetchColumn()===1,'the database still holds exactly one owner');

    /* ---------------------------------------------------------------------
     * Logout
     * ------------------------------------------------------------------ */
    echo "logout — POST only, CSRF-checked, and the old cookie dies\n";
    $oldSessionCookie=$jar['noventix_admin'] ?? '';
    $logoutPage=http_request('GET','/admin',$jar);
    $logoutCsrf=csrf_from($logoutPage['body']);
    $logoutNoCsrf=http_request('POST','/admin/logout',$jar,[]);
    ok($logoutNoCsrf['status']===419,'a logout POST without a token is refused',(string)$logoutNoCsrf['status']);
    $logoutGet=http_request('GET','/admin/logout',$jar);
    ok($logoutGet['status']===303,'a GET on the logout path does not sign out',(string)$logoutGet['status']);
    $stillIn=http_request('GET','/admin',$jar);
    ok(str_contains($stillIn['body'],'مالک وارد شده است'),'the session survives the GET');
    $logout=http_request('POST','/admin/logout',$jar,['csrf'=>$logoutCsrf]);
    absorb($jar,$logout);
    ok($logout['status']===303,'a valid logout redirects',(string)$logout['status']);
    ok(str_contains($logout['location'],'out=1'),'the redirect marks the sign-out',$logout['location']);
    ok((int)q('SELECT COUNT(*) FROM admin_sessions')->fetchColumn()===0,'the session row is deleted');
    $afterLogout=http_request('GET','/admin',$jar);
    ok(str_contains($afterLogout['body'],'ورود به پنل مدیریت'),'the panel shows the login form again');
    $replayJar=['noventix_admin'=>$oldSessionCookie];
    $replayOld=http_request('GET','/admin',$replayJar);
    ok($replayOld['status']===200 && str_contains($replayOld['body'],'ورود به پنل مدیریت'),'the old session cookie cannot be replayed');
    ok(!str_contains($replayOld['body'],'مالک وارد شده است'),'the replayed cookie grants nothing');

    /* ---------------------------------------------------------------------
     * Login
     * ------------------------------------------------------------------ */
    echo "login — the three credentials are checked together\n";
    $loginJar=[];
    $loginPage=http_request('GET','/admin',$loginJar);
    absorb($loginJar,$loginPage);
    ok($loginPage['status']===200,'the login form answers 200');
    ok(str_contains($loginPage['body'],'ورود به پنل مدیریت'),'the login heading is shown');
    ok(!str_contains($loginPage['body'],'ثبت‌نام'),'the login page offers no admin registration');
    ok(!str_contains($loginPage['body'],'Bootstrap') && !str_contains($loginPage['body'],'bootstrap_key'),'the login page says nothing about bootstrap');
    $loginCsrf=csrf_from($loginPage['body']);

    $generic='نام کاربری، شماره موبایل یا رمز عبور صحیح نیست.';
    $wrongUsername=http_request('POST','/admin/login',$loginJar,['csrf'=>$loginCsrf,'username'=>'nobody','phone'=>$phone,'password'=>$password]);
    ok($wrongUsername['status']===200,'a wrong username is answered as a form error',(string)$wrongUsername['status']);
    ok(str_contains($wrongUsername['body'],$generic),'the wrong username gets the generic message');
    ok(!str_contains($wrongUsername['body'],'<script>alert'),'the failure page contains no injected markup');
    $loginCsrf=csrf_from($wrongUsername['body']);
    $wrongPhone=http_request('POST','/admin/login',$loginJar,['csrf'=>$loginCsrf,'username'=>$username,'phone'=>'09120000000','password'=>$password]);
    ok(str_contains($wrongPhone['body'],$generic),'the wrong mobile gets the same generic message');
    $loginCsrf=csrf_from($wrongPhone['body']);
    $wrongPassword=http_request('POST','/admin/login',$loginJar,['csrf'=>$loginCsrf,'username'=>$username,'phone'=>$phone,'password'=>'WrongPassword1']);
    ok(str_contains($wrongPassword['body'],$generic),'the wrong password gets the same generic message');
    ok(!str_contains($wrongPassword['body'],'WrongPassword1'),'the submitted password is never echoed back');
    ok((int)q('SELECT COUNT(*) FROM admin_sessions')->fetchColumn()===0,'no session was issued for the failures');
    $loginCsrf=csrf_from($wrongPassword['body']);

    $noLoginCsrf=http_request('POST','/admin/login',$loginJar,['username'=>$username,'phone'=>$phone,'password'=>$password]);
    ok($noLoginCsrf['status']===419,'a login POST without a token is refused',(string)$noLoginCsrf['status']);
    ok((int)q('SELECT COUNT(*) FROM admin_sessions')->fetchColumn()===0,'the refused login issued no session');

    $beforeCookie=$loginJar['noventix_admin'] ?? '';
    $login=http_request('POST','/admin/login',$loginJar,['csrf'=>$loginCsrf,'username'=>$username,'phone'=>$phone,'password'=>$password]);
    absorb($loginJar,$login);
    ok($login['status']===303,'the correct three credentials sign in',(string)$login['status']);
    ok(str_contains($login['location'],'/admin'),'the sign-in redirects to the panel',$login['location']);
    $afterCookie=$loginJar['noventix_admin'] ?? '';
    ok($afterCookie!=='' && $afterCookie!==$beforeCookie,'a new admin session is issued at sign-in');
    $signedIn=http_request('GET','/admin',$loginJar);
    ok(str_contains($signedIn['body'],'مالک وارد شده است'),'the owner page is reachable after login');
    ok(str_contains($signedIn['body'],$username),'the owner page names the account');

    echo "login — every sign-in issues a fresh session, and a planted cookie is replaced\n";
    $firstCookie=$loginJar['noventix_admin'];
    $signOut=http_request('POST','/admin/logout',$loginJar,['csrf'=>csrf_from($signedIn['body'])]);
    absorb($loginJar,$signOut);
    ok($signOut['status']===303,'the owner can sign out from the panel',(string)$signOut['status']);
    $loginPage=http_request('GET','/admin',$loginJar);
    absorb($loginJar,$loginPage);
    $secondLogin=http_request('POST','/admin/login',$loginJar,['csrf'=>csrf_from($loginPage['body']),'username'=>$username,'phone'=>$phone,'password'=>$password]);
    absorb($loginJar,$secondLogin);
    ok($secondLogin['status']===303,'a second sign-in succeeds',(string)$secondLogin['status']);
    $secondCookie=$loginJar['noventix_admin'];
    ok($secondCookie!==$firstCookie,'the session value changed after signing in again');
    $replaced=http_request('GET','/admin',['noventix_admin'=>$firstCookie]);
    ok(!str_contains($replaced['body'],'مالک وارد شده است'),'the previous session no longer works');

    // Session fixation: a cookie planted before login is not the one that ends
    // up authenticated, and the planted value never resolves to an owner.
    $planted=str_repeat('a',32).':'.str_repeat('b',64);
    $fixJar=['noventix_admin'=>$planted];
    $fixPage=http_request('GET','/admin',$fixJar);
    absorb($fixJar,$fixPage);
    $fixLogin=http_request('POST','/admin/login',$fixJar,['csrf'=>csrf_from($fixPage['body']),'username'=>$username,'phone'=>$phone,'password'=>$password]);
    absorb($fixJar,$fixLogin);
    ok($fixLogin['status']===303,'login succeeds with a planted cookie present',(string)$fixLogin['status']);
    ok(($fixJar['noventix_admin'] ?? '')!==$planted,'the planted cookie value is replaced at sign-in');
    $fixReplay=http_request('GET','/admin',['noventix_admin'=>$planted]);
    ok(!str_contains($fixReplay['body'],'مالک وارد شده است'),'the planted cookie never grants access');

    /* ---------------------------------------------------------------------
     * Access control and student isolation
     * ------------------------------------------------------------------ */
    echo "access control — only the admin cookie opens the panel\n";
    $sessionsBeforeStudent=(int)q('SELECT COUNT(*) FROM admin_sessions')->fetchColumn();
    $anonymous=http_request('GET','/admin',[]);
    ok($anonymous['status']===200 && str_contains($anonymous['body'],'ورود به پنل مدیریت'),'an anonymous visitor gets the login form');
    $deepLink=http_request('GET','/admin/settings/users',[]);
    ok($deepLink['status']===303 && str_contains($deepLink['location'],'/admin'),'an anonymous deep link is redirected to the gate',(string)$deepLink['status']);
    $studentJar=['PHPSESSID'=>$studentSid];
    $studentOnAdmin=http_request('GET','/admin',$studentJar);
    ok($studentOnAdmin['status']===200 && str_contains($studentOnAdmin['body'],'ورود به پنل مدیریت'),'a student session alone does not open the panel');
    ok(!str_contains($studentOnAdmin['body'],'مالک وارد شده است'),'the student session grants no owner identity');
    ok(!isset($studentOnAdmin['set_cookies']['noventix_admin']),'the student request received no admin session');
    $studentDeep=http_request('GET','/admin/settings/users',$studentJar);
    ok($studentDeep['status']===303 && str_contains($studentDeep['location'],'/admin'),'a student session is redirected away from admin internals');

    echo "regression — the student side is untouched\n";
    $homePage=http_request('GET','/',[]);
    ok($homePage['status']===200,'the public home page still answers 200',$homePage['status']);
    $loginPage=http_request('GET','/login',[]);
    ok($loginPage['status']===200,'the student login page still answers 200',$loginPage['status']);
    $dashboard=http_request('GET','/dashboard/support',[]);
    ok($dashboard['status']===303 && str_contains($dashboard['location'],'/login'),'an anonymous student dashboard still redirects to login',(string)$dashboard['status']);
    $studentDash=http_request('GET','/dashboard/support',$studentJar);
    ok($studentDash['status']===200,'a signed-in student still reaches the support center',(string)$studentDash['status']);
    ok((int)q('SELECT COUNT(*) FROM admin_sessions')->fetchColumn()===$sessionsBeforeStudent,'student traffic created no extra admin session');

    // The student panel had its own admin/* POST endpoints before this panel
    // existed. They must keep running on the student session, not be captured
    // by the new /admin namespace: a valid student CSRF reaching the handler
    // proves the session was opened and the token checked there.
    $legacy=http_request('POST','/admin/activate',$studentJar,['csrf'=>'student-csrf','phone'=>'09120000001','plan'=>'pro']);
    ok($legacy['status']===403,'the legacy student-admin endpoint still uses the student session and CSRF',(string)$legacy['status']);
    ok(!str_contains($legacy['body'],'ورود به پنل مدیریت'),'the legacy endpoint is not answered by the owner panel');

    /* ---------------------------------------------------------------------
     * Injection and throttling
     * ------------------------------------------------------------------ */
    echo "security — injection attempts and repeated failures\n";
    $xssJar=[];
    $xssPage=http_request('GET','/admin',$xssJar);
    absorb($xssJar,$xssPage);
    $xss=http_request('POST','/admin/login',$xssJar,['csrf'=>csrf_from($xssPage['body']),'username'=>'<script>alert(1)</script>','phone'=>'<img src=x onerror=alert(1)>','password'=>'<svg/onload=alert(1)>']);
    ok(!str_contains($xss['body'],'<script>alert(1)</script>'),'the submitted script is not reflected raw');
    ok(!str_contains($xss['body'],'<img src=x onerror=alert(1)>'),'the submitted image payload is not reflected raw');
    ok(str_contains($xss['body'],'&lt;') || str_contains($xss['body'],'نام کاربری'),'the page still renders its own form');

    q('DELETE FROM admin_login_throttle');
    $sessionsBeforeBrute=(int)q('SELECT COUNT(*) FROM admin_sessions')->fetchColumn();
    $bruteJar=[];
    $brutePage=http_request('GET','/admin',$bruteJar);
    absorb($bruteJar,$brutePage);
    $bruteCsrf=csrf_from($brutePage['body']);
    for ($i=0;$i<5;$i++) {
        $attempt=http_request('POST','/admin/login',$bruteJar,['csrf'=>$bruteCsrf,'username'=>$username,'phone'=>$phone,'password'=>'WrongPassword'.$i]);
        absorb($bruteJar,$attempt);
        ok($attempt['status']===200,"failed login $i is refused as a form error",(string)$attempt['status']);
        $bruteCsrf=csrf_from($attempt['body']);
    }
    $locked=http_request('POST','/admin/login',$bruteJar,['csrf'=>$bruteCsrf,'username'=>$username,'phone'=>$phone,'password'=>$password]);
    absorb($bruteJar,$locked);
    ok($locked['status']===429,'the correct password is delayed after repeated failures',(string)$locked['status']);
    ok(str_contains($locked['body'],'ثانیه دیگر'),'the delay tells the person how long to wait');
    ok((int)q('SELECT COUNT(*) FROM admin_sessions')->fetchColumn()===$sessionsBeforeBrute,'the failures did not create a session');
    ok((int)q("SELECT COUNT(*) FROM admin_accounts WHERE status='active'")->fetchColumn()===1,'the account is not locked or disabled');
    q('DELETE FROM admin_login_throttle');
    $recovered=http_request('POST','/admin/login',$bruteJar,['csrf'=>csrf_from($locked['body']),'username'=>$username,'phone'=>$phone,'password'=>$password]);
    absorb($bruteJar,$recovered);
    ok($recovered['status']===303,'the owner can sign in once the temporary delay clears',(string)$recovered['status']);

    /* ---------------------------------------------------------------------
     * Session expiry over HTTP
     * ------------------------------------------------------------------ */
    echo "session — expiry and revocation over HTTP\n";
    $live=http_request('GET','/admin',$bruteJar);
    ok(str_contains($live['body'],'مالک وارد شده است'),'the fresh session works');
    q('UPDATE admin_sessions SET expires_at=?',[time()-1]);
    $expired=http_request('GET','/admin',$bruteJar);
    ok($expired['status']===200 && str_contains($expired['body'],'ورود به پنل مدیریت'),'an expired session is sent back to the login form');
    ok(!str_contains($expired['body'],'مالک وارد شده است'),'an expired session grants nothing');
} catch (Throwable $e) {
    $fail++;
    echo '  FAIL suite aborted — '.$e->getMessage()."\n";
} finally {
    echo "\n$pass passed, $fail failed\n";
    echo "log: $log\n";
}
exit($fail===0 ? 0 : 1);
