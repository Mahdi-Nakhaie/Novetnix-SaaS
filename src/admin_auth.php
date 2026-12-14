<?php
declare(strict_types=1);

// public/index.php loads this file before src/app.php, and its catch blocks
// report through the shared logger, so the logger is loaded here rather than
// assumed.
require_once __DIR__.'/logger.php';

/*
 * Admin authentication services.
 *
 * Responsibility map (kept apart on purpose):
 *   owner identity      admin_accounts, admin_username_canonical(), the
 *                       validators below and admin_bootstrap_create()
 *   authentication      admin_login() — the three credentials against one row
 *   session management  admin_issue_session() / admin_current() / admin_logout()
 *   authorization       admin_require()
 *   route protection    src/admin_views.php calls admin_require() before it
 *                       renders anything administrative
 *   audit logging       admin_audit()
 *
 * None of these functions read or write the student session ($_SESSION['uid']).
 * The admin's state is one row in admin_sessions, named by the noventix_admin
 * cookie, so a student session can never become an admin session and logging
 * out of one leaves the other untouched.
 */

const ADMIN_SESSION_COOKIE='noventix_admin';
const ADMIN_CSRF_COOKIE='noventix_admin_csrf';
const ADMIN_COOKIE_PATH='/admin';
const ADMIN_SESSION_IDLE_SECONDS=1800;
const ADMIN_SESSION_ABSOLUTE_SECONDS=43200;
const ADMIN_LOGIN_MAX_FAILURES=5;
const ADMIN_LOGIN_WINDOW_SECONDS=900;
const ADMIN_LOGIN_MAX_LOCK_SECONDS=900;
const ADMIN_BOOTSTRAP_MIN_KEY_LENGTH=32;
const ADMIN_BOOTSTRAP_MAX_FAILURES=5;

function admin_secure_request(): bool {
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS']!=='off') || (int)($_SERVER['SERVER_PORT'] ?? 0)===443;
}

// True when a request belongs to the owner panel rather than the student site.
// The panel's own paths never open a student session. The student panel has a
// few older POST endpoints under admin/ (course-save, lesson-save, quiz-save,
// activate, seed-demo); they predate this panel and keep their own session, so
// only a GET under admin/ is treated as panel traffic for them.
function admin_panel_request(string $path,string $method='GET'): bool {
    if (in_array($path,['admin','admin/setup','admin/login','admin/logout'],true)) return true;
    return strtoupper($method)==='GET' && str_starts_with($path,'admin/');
}

function admin_cookie_options(int $expires): array {
    return ['expires'=>$expires,'path'=>ADMIN_COOKIE_PATH,'secure'=>admin_secure_request(),'httponly'=>true,'samesite'=>'Lax'];
}

function admin_client_hash(): string {
    return hash('sha256','ip:'.(string)($_SERVER['REMOTE_ADDR'] ?? ''));
}

function admin_user_agent_hash(): string {
    return hash('sha256','ua:'.substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''),0,255));
}

function admin_redirect(string $path): never {
    header('Location: '.url($path),true,303);
    exit;
}

/* -------------------------------------------------------------------------
 * Owner identity
 * ---------------------------------------------------------------------- */

// Usernames are a technical identifier: ASCII, lower case, no surrounding
// space. Case is folded so "Owner" and "owner" cannot become two accounts.
function admin_username_canonical(string $raw): ?string {
    $value=mb_strtolower(trim($raw));
    return preg_match('/^[a-z0-9][a-z0-9._-]{3,31}$/D',$value) ? $value : null;
}

function admin_validate_password(string $password): ?string {
    if (strlen($password)<12 || strlen($password)>72) return 'رمز عبور باید بین ۱۲ تا ۷۲ نویسه باشد.';
    if (!preg_match('/[A-Za-z]/',$password) || !preg_match('/[0-9]/',$password)) return 'رمز عبور باید دست‌کم یک حرف انگلیسی و یک عدد داشته باشد.';
    return null;
}

function admin_password_options(): array {
    return defined('PASSWORD_ARGON2ID') ? ['memory_cost'=>32768,'time_cost'=>4,'threads'=>2] : ['cost'=>12];
}

function admin_password_algorithm(): string|int {
    return defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT;
}

function admin_password_hash(string $password): string {
    return password_hash($password,admin_password_algorithm(),admin_password_options());
}

function admin_password_needs_rehash(string $hash): bool {
    return password_needs_rehash($hash,admin_password_algorithm(),admin_password_options());
}

// A fixed-cost verification target for an unknown username, so a missing
// account and a wrong password take the same work.
function admin_dummy_hash(): string {
    static $hash;
    return $hash ??= admin_password_hash('noventix-admin-timing-equalizer');
}

function admin_owner_exists(): bool {
    return (bool)q('SELECT 1 FROM admin_accounts LIMIT 1')->fetchColumn();
}

function admin_owner_by_id(int $id): ?array {
    $row=q('SELECT id,username,phone,role,status,password_hash,created_at,password_changed_at FROM admin_accounts WHERE id=?',[$id])->fetch();
    return $row ?: null;
}

/* -------------------------------------------------------------------------
 * One-time bootstrap
 *
 * Setup is available only while all of these hold:
 *   - no owner exists yet,
 *   - ADMIN_BOOTSTRAP_KEY is configured and at least 32 characters long,
 *   - the single guard row still reads 'armed'.
 * The guard row is consumed inside the same transaction that creates the
 * owner, so the endpoint dies with the first successful request.
 * ---------------------------------------------------------------------- */

function admin_bootstrap_key(): ?string {
    $key=trim((string)config_value('ADMIN_BOOTSTRAP_KEY',''));
    return strlen($key)>=ADMIN_BOOTSTRAP_MIN_KEY_LENGTH ? $key : null;
}

function admin_bootstrap_row(): array {
    $row=q('SELECT state,owner_id,consumed_at FROM admin_bootstrap WHERE id=1')->fetch();
    if ($row) return $row;
    $now=time();
    if (db()->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql') q("INSERT IGNORE INTO admin_bootstrap(id,state,updated_at) VALUES (1,'armed',?)",[$now]);
    else q("INSERT OR IGNORE INTO admin_bootstrap(id,state,updated_at) VALUES (1,'armed',?)",[$now]);
    return ['state'=>'armed','owner_id'=>null,'consumed_at'=>null];
}

function admin_bootstrap_available(): bool {
    if (admin_bootstrap_key()===null) return false;
    if (admin_owner_exists()) return false;
    return (string)admin_bootstrap_row()['state']==='armed';
}

// Creates the owner. Returns ['ok'=>bool,'code'=>string,'error'=>?string,
// 'field'=>?string]. Codes: ok, denied, invalid, mismatch, duplicate, busy.
function admin_bootstrap_create(string $usernameRaw,string $phoneRaw,string $password,string $confirmation,string $key): array {
    if (!admin_bootstrap_available()) return ['ok'=>false,'code'=>'denied','error'=>'راه‌اندازی اولیه در دسترس نیست.','field'=>null];
    $username=admin_username_canonical($usernameRaw);
    if ($username===null) return ['ok'=>false,'code'=>'invalid','error'=>'نام کاربری باید ۴ تا ۳۲ نویسه و شامل حروف انگلیسی، رقم، نقطه، خط تیره یا زیرخط باشد و با حرف یا رقم شروع شود.','field'=>'username'];
    $phone=normalized_phone($phoneRaw);
    if ($phone===null) return ['ok'=>false,'code'=>'invalid','error'=>'شماره موبایل معتبر وارد کنید؛ مثلاً 09123456789.','field'=>'phone'];
    $passwordError=admin_validate_password($password);
    if ($passwordError!==null) return ['ok'=>false,'code'=>'invalid','error'=>$passwordError,'field'=>'password'];
    if (!hash_equals($password,$confirmation)) return ['ok'=>false,'code'=>'mismatch','error'=>'تکرار رمز عبور با رمز واردشده یکسان نیست.','field'=>'password_confirmation'];

    $expected=admin_bootstrap_key();
    $wait=admin_throttle_wait('bootstrap:'.admin_client_hash());
    if ($wait>0) {
        admin_audit('admin.bootstrap.throttled','denied',null,['wait'=>$wait]);
        return ['ok'=>false,'code'=>'busy','error'=>'تلاش‌های ناموفق زیاد بوده است؛ '.fa($wait).' ثانیه دیگر دوباره تلاش کنید.','field'=>null];
    }
    if ($expected===null || !hash_equals($expected,$key)) {
        admin_throttle_fail('bootstrap:'.admin_client_hash());
        admin_audit('admin.bootstrap.failed','failure',null,['reason'=>'key_mismatch']);
        return ['ok'=>false,'code'=>'denied','error'=>'کلید راه‌اندازی معتبر نیست.','field'=>'bootstrap_key'];
    }

    $db=db();
    // SQLite serializes the guarded UPDATE below; the wait lets a simultaneous
    // request finish instead of failing with "database is locked".
    if ($db->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite') $db->exec('PRAGMA busy_timeout=5000');
    $now=time();
    $db->beginTransaction();
    try {
        // The claim is the first statement, so the row lock is taken before any
        // read. Exactly one of several simultaneous requests can change it.
        $claimed=q("UPDATE admin_bootstrap SET state='consumed',consumed_at=?,updated_at=? WHERE id=1 AND state='armed'",[$now,$now]);
        if ($claimed->rowCount()!==1) {
            $db->rollBack();
            admin_audit('admin.bootstrap.failed','denied',null,['reason'=>'already_consumed']);
            return ['ok'=>false,'code'=>'denied','error'=>'راه‌اندازی اولیه پیش‌تر انجام شده است.','field'=>null];
        }
        if ((int)q('SELECT COUNT(*) FROM admin_accounts')->fetchColumn()>0) {
            $db->rollBack();
            admin_audit('admin.bootstrap.failed','denied',null,['reason'=>'owner_exists']);
            return ['ok'=>false,'code'=>'denied','error'=>'حساب مالک از قبل ساخته شده است.','field'=>null];
        }
        q('INSERT INTO admin_accounts(username,phone,password_hash,role,status,password_changed_at,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?)',[$username,$phone,admin_password_hash($password),'owner','active',$now,$now,$now]);
        $ownerId=(int)$db->lastInsertId();
        q('UPDATE admin_bootstrap SET owner_id=? WHERE id=1',[$ownerId]);
        $db->commit();
    } catch (PDOException $e) {
        if ($db->inTransaction()) $db->rollBack();
        if ($e->getCode()==='23000') {
            admin_audit('admin.bootstrap.failed','failure',null,['reason'=>'duplicate']);
            return ['ok'=>false,'code'=>'duplicate','error'=>'این نام کاربری یا شماره موبایل قبلاً ثبت شده است.','field'=>null];
        }
        app_error_log('Admin bootstrap failed',$e);
        return ['ok'=>false,'code'=>'busy','error'=>'ثبت حساب کامل نشد؛ کمی بعد دوباره تلاش کنید.','field'=>null];
    }
    admin_throttle_clear('bootstrap:'.admin_client_hash());
    admin_audit('admin.bootstrap.success','success',$ownerId,['username'=>$username]);
    admin_issue_session($ownerId);
    return ['ok'=>true,'code'=>'ok','error'=>null,'field'=>null];
}

/* -------------------------------------------------------------------------
 * Session management
 * ---------------------------------------------------------------------- */

function admin_session_cookie_value(): ?string {
    $raw=$_COOKIE[ADMIN_SESSION_COOKIE] ?? null;
    return is_string($raw) && preg_match('/^([a-f0-9]{32}):([a-f0-9]{64})$/D',$raw) ? $raw : null;
}

function admin_clear_cookie(): void {
    if (isset($_COOKIE[ADMIN_SESSION_COOKIE])) setcookie(ADMIN_SESSION_COOKIE,'',admin_cookie_options(time()-42000));
    unset($_COOKIE[ADMIN_SESSION_COOKIE]);
}

function admin_issue_session(int $accountId): void {
    admin_revoke_current_session();
    $selector=bin2hex(random_bytes(16));
    $validator=bin2hex(random_bytes(32));
    $csrf=bin2hex(random_bytes(32));
    $now=time();
    q('DELETE FROM admin_sessions WHERE expires_at<=? OR absolute_expires_at<=?',[$now,$now]);
    q('INSERT INTO admin_sessions(account_id,selector,validator_hash,csrf_secret,created_at,last_seen_at,expires_at,absolute_expires_at,ip_hash,user_agent_hash) VALUES (?,?,?,?,?,?,?,?,?,?)',[
        $accountId,$selector,hash('sha256',$validator),$csrf,$now,$now,
        min($now+ADMIN_SESSION_IDLE_SECONDS,$now+ADMIN_SESSION_ABSOLUTE_SECONDS),
        $now+ADMIN_SESSION_ABSOLUTE_SECONDS,
        admin_client_hash(),admin_user_agent_hash(),
    ]);
    setcookie(ADMIN_SESSION_COOKIE,$selector.':'.$validator,admin_cookie_options($now+ADMIN_SESSION_ABSOLUTE_SECONDS));
    $_COOKIE[ADMIN_SESSION_COOKIE]=$selector.':'.$validator;
    admin_cache_reset();
}

function admin_revoke_current_session(): void {
    $raw=admin_session_cookie_value();
    if ($raw!==null) {
        [$selector]=explode(':',$raw,2);
        q('DELETE FROM admin_sessions WHERE selector=?',[$selector]);
    }
    admin_clear_cookie();
    admin_cache_reset();
}

function admin_cache_reset(): void {
    $GLOBALS['admin_cached_owner']=null;
    $GLOBALS['admin_cached_resolved']=false;
}

// Returns the signed-in owner, or null. Never consults the student session.
function admin_current(bool $touch=true): ?array {
    if ($GLOBALS['admin_cached_resolved'] ?? false) return $GLOBALS['admin_cached_owner'] ?? null;
    $raw=admin_session_cookie_value();
    if ($raw===null) { admin_cache_reset(); $GLOBALS['admin_cached_resolved']=true; return null; }
    [$selector,$validator]=explode(':',$raw,2);
    $row=q('SELECT s.id AS session_id,s.account_id,s.validator_hash,s.csrf_secret,s.last_seen_at,s.expires_at,s.absolute_expires_at,a.username,a.phone,a.role,a.status,a.created_at AS account_created_at FROM admin_sessions s JOIN admin_accounts a ON a.id=s.account_id WHERE s.selector=?',[$selector])->fetch();
    if (!$row) { admin_clear_cookie(); admin_cache_reset(); $GLOBALS['admin_cached_resolved']=true; return null; }
    $sessionId=(int)$row['session_id'];
    if (!hash_equals((string)$row['validator_hash'],hash('sha256',$validator))) {
        // A copied or forged validator revokes the session it names.
        q('DELETE FROM admin_sessions WHERE id=?',[$sessionId]);
        admin_clear_cookie();
        admin_audit('admin.session.invalid','denied',(int)$row['account_id']);
        admin_cache_reset(); $GLOBALS['admin_cached_resolved']=true;
        return null;
    }
    $now=time();
    if ($now>=(int)$row['expires_at'] || $now>=(int)$row['absolute_expires_at']) {
        q('DELETE FROM admin_sessions WHERE id=?',[$sessionId]);
        admin_clear_cookie();
        admin_audit('admin.session.expired','denied',(int)$row['account_id']);
        admin_cache_reset(); $GLOBALS['admin_cached_resolved']=true;
        return null;
    }
    if ((string)$row['status']!=='active') {
        q('DELETE FROM admin_sessions WHERE account_id=?',[(int)$row['account_id']]);
        admin_clear_cookie();
        admin_audit('admin.session.disabled','denied',(int)$row['account_id']);
        admin_cache_reset(); $GLOBALS['admin_cached_resolved']=true;
        return null;
    }
    if ($touch && $now-(int)$row['last_seen_at']>=60) {
        q('UPDATE admin_sessions SET last_seen_at=?,expires_at=? WHERE id=?',[$now,min($now+ADMIN_SESSION_IDLE_SECONDS,(int)$row['absolute_expires_at']),$sessionId]);
    }
    $owner=['id'=>(int)$row['account_id'],'username'=>(string)$row['username'],'phone'=>(string)$row['phone'],'role'=>(string)$row['role'],'status'=>(string)$row['status'],'created_at'=>(int)$row['account_created_at'],'session_id'=>$sessionId,'csrf'=>(string)$row['csrf_secret']];
    $GLOBALS['admin_cached_owner']=$owner;
    $GLOBALS['admin_cached_resolved']=true;
    return $owner;
}

// The single guard every administrative page and endpoint calls.
function admin_require(): array {
    $owner=admin_current();
    if ($owner===null) {
        admin_audit('admin.access.denied','denied',null,['path'=>substr((string)($_SERVER['REQUEST_URI'] ?? ''),0,120)]);
        admin_redirect('admin');
    }
    return $owner;
}

function admin_logout(): void {
    $owner=admin_current(false);
    admin_revoke_current_session();
    if ($owner!==null) admin_audit('admin.logout','success',$owner['id']);
    admin_rotate_preauth_csrf();
}

/* -------------------------------------------------------------------------
 * CSRF
 *
 * Before login there is no session row to hold a token, so the token is a
 * random value in an HttpOnly cookie on /admin; the form echoes it and the two
 * are compared in constant time. After login the token lives in the session
 * row, so it dies with the session.
 * ---------------------------------------------------------------------- */

function admin_preauth_csrf(): string {
    $token=$_COOKIE[ADMIN_CSRF_COOKIE] ?? '';
    if (!is_string($token) || !preg_match('/^[a-f0-9]{64}$/D',$token)) $token=admin_rotate_preauth_csrf();
    return $token;
}

function admin_rotate_preauth_csrf(): string {
    $token=bin2hex(random_bytes(32));
    setcookie(ADMIN_CSRF_COOKIE,$token,admin_cookie_options(0));
    $_COOKIE[ADMIN_CSRF_COOKIE]=$token;
    return $token;
}

function admin_preauth_csrf_valid(): bool {
    $given=$_POST['csrf'] ?? '';
    $stored=$_COOKIE[ADMIN_CSRF_COOKIE] ?? '';
    return is_string($given) && is_string($stored) && strlen($stored)===64 && hash_equals($stored,$given);
}

function admin_csrf_token(): string {
    $owner=admin_current(false);
    return $owner['csrf'] ?? admin_preauth_csrf();
}

function admin_csrf_valid(): bool {
    $given=$_POST['csrf'] ?? '';
    $owner=admin_current(false);
    if ($owner===null) return admin_preauth_csrf_valid();
    return is_string($given) && $given!=='' && hash_equals($owner['csrf'],$given);
}

function admin_csrf_refuse(): never {
    http_response_code(419);
    header('Cache-Control: private, no-store');
    header('X-Robots-Tag: noindex, nofollow');
    header('Content-Type: text/html; charset=utf-8');
    // Class-based, like every other admin page: the site's CSP allows no inline
    // style or script, and a refusal must render the same way as the form did.
    echo '<!doctype html><html lang="fa" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><title>درخواست نامعتبر | Noventix</title><link rel="stylesheet" href="/assets/style.css?v=48"><link rel="stylesheet" href="/assets/admin-auth.css"></head><body class="nv-admin"><main class="auth-page nv-admin__page"><div class="auth-shell nv-admin__shell"><section class="auth-card nv-admin__card"><span class="nv-admin__eyebrow">پنل مدیریت</span><h1 class="nv-admin__title">درخواست نامعتبر است</h1><p class="nv-admin__lead">فرم منقضی شده یا از صفحهٔ دیگری ارسال شده است. صفحه را دوباره بارگذاری کنید و از فرم خودش اقدام کنید.</p><p class="nv-admin__help"><a href="/admin">بازگشت به صفحهٔ ورود</a></p></section></div></main></body></html>';
    exit;
}

/* -------------------------------------------------------------------------
 * Audit
 * ---------------------------------------------------------------------- */

function admin_audit(string $event,string $outcome,?int $accountId=null,array $detail=[]): void {
    try {
        $encoded=null;
        if ($detail) {
            $json=json_encode($detail,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
            $encoded=is_string($json) ? mb_substr($json,0,500) : null;
        }
        q('INSERT INTO admin_audit_log(account_id,event,outcome,ip_hash,user_agent_hash,detail,created_at) VALUES (?,?,?,?,?,?,?)',[$accountId,$event,$outcome,admin_client_hash(),admin_user_agent_hash(),$encoded,time()]);
    } catch (Throwable $e) {
        // An audit write must never turn a login into a 503.
        app_error_log('Admin audit write failed',$e);
    }
}

/* -------------------------------------------------------------------------
 * Login throttling
 *
 * Two keys are counted: (username, client) and client alone. A lock is a
 * temporary delay, capped at fifteen minutes, and it is never written to the
 * account row, so repeated failures can slow an attacker but cannot disable
 * the owner.
 * ---------------------------------------------------------------------- */

function admin_throttle_key_username(string $username): string {
    return 'login:'.hash('sha256',$username).':'.admin_client_hash();
}

function admin_throttle_key_client(): string {
    return 'login-client:'.admin_client_hash();
}

function admin_throttle_wait(string $key): int {
    $row=q('SELECT locked_until FROM admin_login_throttle WHERE tkey=?',[$key])->fetch();
    if (!$row) return 0;
    $wait=(int)$row['locked_until']-time();
    return $wait>0 ? $wait : 0;
}

function admin_throttle_fail(string $key): void {
    $now=time();
    $row=q('SELECT failures,window_start FROM admin_login_throttle WHERE tkey=?',[$key])->fetch();
    if (!$row) {
        try { q('INSERT INTO admin_login_throttle(tkey,failures,window_start,locked_until,updated_at) VALUES (?,?,?,?,?)',[$key,1,$now,0,$now]); return; }
        catch (PDOException $e) { $row=['failures'=>0,'window_start'=>$now]; }
    }
    $expired=(int)$row['window_start']<=$now-ADMIN_LOGIN_WINDOW_SECONDS;
    $failures=$expired ? 1 : (int)$row['failures']+1;
    $window=$expired ? $now : (int)$row['window_start'];
    $lock=$failures>=ADMIN_LOGIN_MAX_FAILURES ? min(ADMIN_LOGIN_MAX_LOCK_SECONDS,60*(2**min(5,$failures-ADMIN_LOGIN_MAX_FAILURES))) : 0;
    q('UPDATE admin_login_throttle SET failures=?,window_start=?,locked_until=?,updated_at=? WHERE tkey=?',[$failures,$window,$lock>0?$now+$lock:0,$now,$key]);
}

function admin_throttle_clear(string $key): void {
    q('DELETE FROM admin_login_throttle WHERE tkey=?',[$key]);
}

/* -------------------------------------------------------------------------
 * Authentication
 * ---------------------------------------------------------------------- */

// Returns ['ok'=>bool,'error'=>?string,'throttled'=>int,'owner'=>?array].
// Every failure answers with the same sentence, so the response never says
// whether the username, the phone or the password was the wrong part.
function admin_login(string $usernameRaw,string $phoneRaw,string $password): array {
    $username=admin_username_canonical($usernameRaw);
    $phone=normalized_phone($phoneRaw);
    if ($username===null || $phone===null || $password==='' || strlen($password)>200) {
        admin_audit('admin.login.failed','failure',null,['reason'=>'invalid_input']);
        return ['ok'=>false,'error'=>'نام کاربری، شماره موبایل و رمز عبور را کامل و درست وارد کنید.','throttled'=>0,'owner'=>null];
    }
    $userKey=admin_throttle_key_username($username);
    $clientKey=admin_throttle_key_client();
    $wait=max(admin_throttle_wait($userKey),admin_throttle_wait($clientKey));
    if ($wait>0) {
        admin_audit('admin.login.throttled','denied',null,['wait'=>$wait]);
        return ['ok'=>false,'error'=>'تلاش‌های ناموفق زیاد بوده است؛ '.fa($wait).' ثانیه دیگر دوباره تلاش کنید.','throttled'=>$wait,'owner'=>null];
    }
    $account=q('SELECT id,username,phone,password_hash,status FROM admin_accounts WHERE username=?',[$username])->fetch();
    // One verification either way, so a missing account costs the same work.
    $hash=$account ? (string)$account['password_hash'] : admin_dummy_hash();
    $passwordOk=password_verify($password,$hash);
    $reason=null;
    if (!$account) $reason='unknown_username';
    elseif (!hash_equals((string)$account['phone'],$phone)) $reason='phone_mismatch';
    elseif (!$passwordOk) $reason='password_mismatch';
    elseif ((string)$account['status']!=='active') $reason='disabled';
    if ($reason!==null) {
        admin_throttle_fail($userKey);
        admin_throttle_fail($clientKey);
        admin_audit('admin.login.failed','failure',$account ? (int)$account['id'] : null,['reason'=>$reason,'username_hash'=>substr(hash('sha256',$username),0,12)]);
        return ['ok'=>false,'error'=>'نام کاربری، شماره موبایل یا رمز عبور صحیح نیست.','throttled'=>0,'owner'=>null];
    }
    admin_throttle_clear($userKey);
    admin_throttle_clear($clientKey);
    if (admin_password_needs_rehash($hash)) q('UPDATE admin_accounts SET password_hash=?,updated_at=? WHERE id=?',[admin_password_hash($password),time(),(int)$account['id']]);
    admin_issue_session((int)$account['id']);
    admin_audit('admin.login.success','success',(int)$account['id'],['username'=>(string)$account['username']]);
    return ['ok'=>true,'error'=>null,'throttled'=>0,'owner'=>admin_current(false)];
}
