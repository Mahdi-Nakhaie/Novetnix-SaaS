<?php
declare(strict_types=1);

/*
 * Service-level suite for the admin panel's owner identity, one-time bootstrap,
 * login, session and audit layer.
 *
 * Every assertion runs against the real functions in src/admin_auth.php and a
 * throwaway SQLite database built from the deployed schema plus migrations.
 * The concurrency case is real: six separate PHP processes are started at the
 * same moment against one database, and exactly one of them may create the
 * owner.
 *
 *   APP_ROOT=/var/www/noventix ADMIN_DB=/tmp/x/db.sqlite php tools/tests/tests-admin-auth.php
 */

define('ROOT',getenv('APP_ROOT') ?: '/var/www/noventix');
$dbPath=getenv('ADMIN_DB') ?: '/tmp/nv-admin-auth/db.sqlite';
@mkdir(dirname($dbPath),0770,true);
if (!is_file($dbPath)) {
    // run.sh builds the database; a direct run gets the same shape.
    $pdo=new PDO('sqlite:'.$dbPath);
    $pdo->exec((string)file_get_contents(ROOT.'/database/schema.sqlite.sql'));
    foreach (glob(ROOT.'/database/migrations/*.sqlite.sql') ?: [] as $migration) {
        try { $pdo->exec((string)file_get_contents($migration)); } catch (Throwable $e) { }
    }
    $pdo=null;
}

$bootstrapKey=str_repeat('k7Qm2',13).'Zx';   // 68 characters, never leaves the test
putenv('DB_DSN=sqlite:'.$dbPath);
putenv('ADMIN_BOOTSTRAP_KEY='.$bootstrapKey);

// Headers are irrelevant to a CLI run, but setcookie() must not warn once the
// progress lines start printing.
ob_start();
require ROOT.'/src/app.php';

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
 * Identity validation
 * ---------------------------------------------------------------------- */
echo "identity — username and password rules\n";
same(admin_username_canonical('Mahdi.Owner'),'mahdi.owner','an upper-case username folds to lower case');
same(admin_username_canonical('  owner_2026 '),'owner_2026','surrounding space is trimmed');
same(admin_username_canonical('ab'),null,'a two-character username is rejected');
same(admin_username_canonical('-leading'),null,'a username cannot start with a separator');
same(admin_username_canonical('مهدی'),null,'a Persian username is rejected');
same(admin_username_canonical(str_repeat('a',33)),null,'a 33-character username is rejected');
same(admin_username_canonical('owner name'),null,'a space inside the username is rejected');

same(admin_validate_password('short1'),'رمز عبور باید بین ۱۲ تا ۷۲ نویسه باشد.','a short password is rejected');
same(admin_validate_password('allletterslongenough'),'رمز عبور باید دست‌کم یک حرف انگلیسی و یک عدد داشته باشد.','a password without a digit is rejected');
same(admin_validate_password(str_repeat('9',12)),'رمز عبور باید دست‌کم یک حرف انگلیسی و یک عدد داشته باشد.','a password without a letter is rejected');
same(admin_validate_password('Noventix2026!'),null,'a valid password passes');
same(admin_validate_password(str_repeat('a1',37)),'رمز عبور باید بین ۱۲ تا ۷۲ نویسه باشد.','a 74-character password is rejected');

/* -------------------------------------------------------------------------
 * Bootstrap gate
 * ---------------------------------------------------------------------- */
echo "bootstrap — the gate stays shut until the server allows it\n";
putenv('ADMIN_BOOTSTRAP_KEY');
same(admin_bootstrap_key(),null,'no key in the environment means no key');
ok(!admin_bootstrap_available(),'setup is unavailable without a key');
putenv('ADMIN_BOOTSTRAP_KEY=too-short-key');
same(admin_bootstrap_key(),null,'a key shorter than 32 characters is refused');
ok(!admin_bootstrap_available(),'a short key does not open setup');
putenv('ADMIN_BOOTSTRAP_KEY='.$bootstrapKey);
same(admin_bootstrap_key(),$bootstrapKey,'a 32+ character key is accepted');
ok(!admin_owner_exists(),'the database starts with no owner');
ok(admin_bootstrap_available(),'setup is available with the key and an armed guard');
same((string)admin_bootstrap_row()['state'],'armed','the guard row is armed');

echo "bootstrap — invalid submissions create nothing\n";
$invalid=[
    ['ab','09121234567','Noventix2026!','Noventix2026!','short_username'],
    ['mahdi_owner','0912','Noventix2026!','Noventix2026!','bad_phone'],
    ['mahdi_owner','09121234567','short','short','weak_password'],
    ['mahdi_owner','09121234567','Noventix2026!','Noventix2025!','password_mismatch'],
];
foreach ($invalid as [$u,$p,$pw,$confirm,$label]) {
    $result=admin_bootstrap_create($u,$p,$pw,$confirm,$bootstrapKey);
    ok($result['ok']===false,"invalid submission rejected: $label",$result['code']);
}
ok(!admin_owner_exists(),'no owner row exists after invalid submissions');
same((string)admin_bootstrap_row()['state'],'armed','the guard is still armed after invalid submissions');

echo "bootstrap — a wrong key is refused and counted\n";
$wrong=admin_bootstrap_create('mahdi_owner','09121234567','Noventix2026!','Noventix2026!','not-the-key');
ok($wrong['ok']===false,'a wrong key does not create the owner');
same($wrong['field'],'bootstrap_key','the refusal names the key field');
ok(!admin_owner_exists(),'still no owner');
$throttle=q('SELECT failures FROM admin_login_throttle WHERE tkey LIKE ?',['bootstrap:%'])->fetchColumn();
same((int)$throttle,1,'the failed key attempt was counted');

echo "bootstrap — one valid request creates the owner\n";
$created=admin_bootstrap_create('Mahdi.Owner','+989121234567','Noventix2026!','Noventix2026!',$bootstrapKey);
ok($created['ok']===true,'the owner is created',$created['code']);
$ownerRow=q('SELECT * FROM admin_accounts')->fetch();
ok($ownerRow!==false,'exactly one owner row exists');
same((string)$ownerRow['username'],'mahdi.owner','the username is stored canonically');
same((string)$ownerRow['phone'],'09121234567','the mobile is normalised to 09…');
same((string)$ownerRow['role'],'owner','the role is owner');
same((string)$ownerRow['status'],'active','the account is active');
ok(str_starts_with((string)$ownerRow['password_hash'],'$argon2id$') || str_starts_with((string)$ownerRow['password_hash'],'$2y$'),'the password is stored as an Argon2id (or bcrypt fallback) hash',substr((string)$ownerRow['password_hash'],0,12));
ok(!str_contains((string)$ownerRow['password_hash'],'Noventix2026!'),'the raw password is not in the hash column');
ok(password_verify('Noventix2026!',(string)$ownerRow['password_hash']),'the stored hash verifies the password');
same((string)admin_bootstrap_row()['state'],'consumed','the guard row is consumed');
same((int)admin_bootstrap_row()['owner_id'],(int)$ownerRow['id'],'the guard row names the owner');
ok(!admin_bootstrap_available(),'setup is closed after the owner exists');
$auditEvents=q('SELECT event FROM admin_audit_log ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
ok(in_array('admin.bootstrap.success',$auditEvents,true),'the success is audited');
ok(in_array('admin.bootstrap.failed',$auditEvents,true),'the failed attempt is audited');

echo "bootstrap — a second request cannot create a second owner\n";
$second=admin_bootstrap_create('other_owner','09121234568','Noventix2026!','Noventix2026!',$bootstrapKey);
ok($second['ok']===false,'the second request is refused',$second['code']);
same((int)q('SELECT COUNT(*) FROM admin_accounts')->fetchColumn(),1,'the database still holds one owner');

/* -------------------------------------------------------------------------
 * Real concurrency: six processes, one database, one owner
 * ---------------------------------------------------------------------- */
echo "bootstrap — six simultaneous processes create exactly one owner\n";
$raceDir=sys_get_temp_dir().'/nv-admin-race-'.bin2hex(random_bytes(4));
mkdir($raceDir,0770,true);
$raceDb=$raceDir.'/db.sqlite';
$pdo=new PDO('sqlite:'.$raceDb);
$pdo->exec((string)file_get_contents(ROOT.'/database/schema.sqlite.sql'));
$pdo=null;
$child=$raceDir.'/child.php';
file_put_contents($child,<<<'PHP'
<?php
require getenv('APP_ROOT').'/src/app.php';
$r=admin_bootstrap_create(getenv('C_USER'),'09121234567','Noventix2026!','Noventix2026!',getenv('ADMIN_BOOTSTRAP_KEY'));
echo json_encode(['ok'=>$r['ok'],'code'=>$r['code']]);
PHP);
$procs=[]; $pipes=[];
for ($i=0;$i<6;$i++) {
    $env=['APP_ROOT'=>ROOT,'DB_DSN'=>'sqlite:'.$raceDb,'ADMIN_BOOTSTRAP_KEY'=>$bootstrapKey,'C_USER'=>'owner_'.$i];
    $pipes[$i]=[];
    $procs[$i]=proc_open([PHP_BINARY,$child], [1=>['pipe','w'],2=>['pipe','w']], $pipes[$i], null, $env);
}
$results=[];
foreach ($procs as $i=>$proc) {
    $out=stream_get_contents($pipes[$i][1]);
    $err=stream_get_contents($pipes[$i][2]);
    fclose($pipes[$i][1]); fclose($pipes[$i][2]);
    $status=proc_close($proc);
    $decoded=json_decode((string)$out,true);
    $results[]=['ok'=>(bool)($decoded['ok'] ?? false),'code'=>(string)($decoded['code'] ?? 'no-output'),'exit'=>$status,'err'=>substr((string)$err,0,160)];
}
$winners=count(array_filter($results,static fn(array $r): bool => $r['ok']));
same($winners,1,'exactly one process created the owner');
$pdo=new PDO('sqlite:'.$raceDb);
same((int)$pdo->query('SELECT COUNT(*) FROM admin_accounts')->fetchColumn(),1,'the raced database holds one owner');
same((string)$pdo->query('SELECT state FROM admin_bootstrap WHERE id=1')->fetchColumn(),'consumed','the raced guard is consumed once');
$pdo=null;
if ($winners!==1) foreach ($results as $r) echo '    child: '.json_encode($r,JSON_UNESCAPED_UNICODE)."\n";

/* -------------------------------------------------------------------------
 * Login
 * ---------------------------------------------------------------------- */
echo "login — all three credentials are checked against one owner\n";
q('DELETE FROM admin_sessions');
$_COOKIE=[];
admin_cache_reset();
$generic='نام کاربری، شماره موبایل یا رمز عبور صحیح نیست.';
$cases=[
    ['mahdi.owner','09121234567','WrongPassword1','wrong password'],
    ['mahdi.owner','09129999999','Noventix2026!','wrong mobile'],
    ['nobody','09121234567','Noventix2026!','unknown username'],
];
foreach ($cases as [$u,$p,$pw,$label]) {
    $_COOKIE=[]; admin_cache_reset();
    $result=admin_login($u,$p,$pw);
    ok($result['ok']===false,"login refused: $label");
    same($result['error'],$generic,"the same generic message for: $label");
}
$_COOKIE=[]; admin_cache_reset();
$malformed=admin_login("' OR 1=1 --",'09121234567','Noventix2026!');
ok($malformed['ok']===false,'a SQL injection attempt is refused');
same($malformed['error'],'نام کاربری، شماره موبایل و رمز عبور را کامل و درست وارد کنید.','a malformed username is refused as invalid input');
$_COOKIE=[]; admin_cache_reset();
$empty=admin_login('mahdi.owner','09121234567','');
ok($empty['ok']===false,'an empty password is refused');
same($empty['error'],'نام کاربری، شماره موبایل و رمز عبور را کامل و درست وارد کنید.','an empty password is refused as invalid input');
same((int)q('SELECT COUNT(*) FROM admin_sessions')->fetchColumn(),0,'no session was issued for a failed login');

echo "login — throttling slows repeated failures without locking the account\n";
q('DELETE FROM admin_login_throttle');
for ($i=0;$i<ADMIN_LOGIN_MAX_FAILURES;$i++) {
    $_COOKIE=[]; admin_cache_reset();
    admin_login('mahdi.owner','09121234567','WrongPassword'.$i);
}
$_COOKIE=[]; admin_cache_reset();
$throttled=admin_login('mahdi.owner','09121234567','Noventix2026!');
ok($throttled['ok']===false,'a correct password is still delayed during the lock');
ok($throttled['throttled']>0,'the response reports a wait in seconds',$throttled['throttled']);
ok(str_contains((string)$throttled['error'],'ثانیه دیگر'),'the message tells the person how long to wait');
ok((int)q('SELECT locked_until FROM admin_login_throttle ORDER BY locked_until DESC LIMIT 1')->fetchColumn()>time(),'the lock is stored as a future timestamp');
ok((int)q("SELECT COUNT(*) FROM admin_accounts WHERE status='active'")->fetchColumn()===1,'the owner account is not disabled by the failures');
q('DELETE FROM admin_login_throttle');

echo "login — the correct three credentials sign the owner in\n";
$_COOKIE=[]; admin_cache_reset();
$okLogin=admin_login('mahdi.owner','09121234567','Noventix2026!');
ok($okLogin['ok']===true,'the correct username, mobile and password are accepted',$okLogin['error']);
ok($okLogin['owner']!==null && $okLogin['owner']['username']==='mahdi.owner','the returned owner is the signed-in account');
ok(isset($_COOKIE[ADMIN_SESSION_COOKIE]),'a session cookie was issued');
ok((bool)preg_match('/^[a-f0-9]{32}:[a-f0-9]{64}$/D',(string)($_COOKIE[ADMIN_SESSION_COOKIE] ?? '')),'the cookie carries a selector and a validator');
same((int)q('SELECT COUNT(*) FROM admin_login_throttle')->fetchColumn(),0,'a successful login clears the throttle counters');
$events=q('SELECT event FROM admin_audit_log ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
ok(in_array('admin.login.success',$events,true),'the successful login is audited');
ok(in_array('admin.login.failed',$events,true),'the failed logins are audited');
$detail=(string)q("SELECT detail FROM admin_audit_log WHERE event='admin.login.failed' LIMIT 1")->fetchColumn();
ok(!str_contains($detail,'Noventix2026!') && !str_contains($detail,'WrongPassword'),'the audit trail never stores a password');
$detailSuccess=(string)q("SELECT detail FROM admin_audit_log WHERE event='admin.login.success' LIMIT 1")->fetchColumn();
ok(!str_contains($detailSuccess,'09121234567'),'the audit trail never stores the mobile number');

/* -------------------------------------------------------------------------
 * Sessions
 * ---------------------------------------------------------------------- */
echo "session — resolution, tampering, expiry and separation from students\n";
q('DELETE FROM admin_sessions');
$ownerId=(int)$ownerRow['id'];
$_COOKIE=[]; admin_cache_reset();
ok(admin_current()===null,'no admin cookie means no admin identity');
$_SESSION['uid']=$ownerId;   // a student session naming the same person
admin_cache_reset();
ok(admin_current()===null,'a student session alone never authenticates the admin panel');
unset($_SESSION['uid']);

$_COOKIE=[]; admin_cache_reset();
admin_issue_session($ownerId);
$cookieA=(string)$_COOKIE[ADMIN_SESSION_COOKIE];
$current=admin_current();
ok($current!==null && $current['id']===$ownerId,'a valid session cookie resolves the owner');
ok(admin_csrf_token()===$current['csrf'] && strlen($current['csrf'])===64,'the CSRF token comes from the session row');
$_SESSION['uid']=$ownerId;
admin_cache_reset();
ok(admin_current()!==null,'a student session does not disturb a valid admin session');
unset($_SESSION['uid']);

[$selectorA,$validatorA]=explode(':',$cookieA,2);
$_COOKIE[ADMIN_SESSION_COOKIE]=$selectorA.':'.str_repeat('a',64);
admin_cache_reset();
ok(admin_current()===null,'a forged validator is rejected');
same((int)q('SELECT COUNT(*) FROM admin_sessions WHERE selector=?',[$selectorA])->fetchColumn(),0,'the forged attempt revokes the named session');

$_COOKIE=[]; admin_cache_reset();
admin_issue_session($ownerId);
$cookieB=(string)$_COOKIE[ADMIN_SESSION_COOKIE];
admin_issue_session($ownerId);
$cookieC=(string)$_COOKIE[ADMIN_SESSION_COOKIE];
ok($cookieB!==$cookieC,'a second sign-in issues a different session');
$_COOKIE[ADMIN_SESSION_COOKIE]=$cookieB;
admin_cache_reset();
ok(admin_current()===null,'the replaced session no longer works');
$_COOKIE[ADMIN_SESSION_COOKIE]=$cookieC;
admin_cache_reset();
ok(admin_current()!==null,'the newest session works');

q('UPDATE admin_sessions SET expires_at=?',[time()-1]);
admin_cache_reset();
ok(admin_current()===null,'an expired session is refused');
same((int)q('SELECT COUNT(*) FROM admin_sessions')->fetchColumn(),0,'the expired row is removed');

$_COOKIE=[]; admin_cache_reset();
admin_issue_session($ownerId);
$sessionCookie=(string)$_COOKIE[ADMIN_SESSION_COOKIE];
q("UPDATE admin_accounts SET status='disabled' WHERE id=?",[$ownerId]);
admin_cache_reset();
ok(admin_current()===null,'a disabled owner cannot keep an admin session');
same((int)q('SELECT COUNT(*) FROM admin_sessions')->fetchColumn(),0,'the disabled account loses every session');
q("UPDATE admin_accounts SET status='active' WHERE id=?",[$ownerId]);

$_COOKIE=[]; admin_cache_reset();
admin_issue_session($ownerId);
$cookieD=(string)$_COOKIE[ADMIN_SESSION_COOKIE];
admin_logout();
same((int)q('SELECT COUNT(*) FROM admin_sessions')->fetchColumn(),0,'logout deletes the session row');
$_COOKIE[ADMIN_SESSION_COOKIE]=$cookieD;
admin_cache_reset();
ok(admin_current()===null,'the old cookie cannot be replayed after logout');

echo "session — cookie flags follow HTTPS\n";
$_SERVER['HTTPS']='on';
$secure=admin_cookie_options(time()+60);
ok($secure['secure']===true,'over HTTPS the cookie is Secure');
same($secure['httponly'],true,'the cookie is HttpOnly');
same($secure['samesite'],'Lax','the cookie is SameSite=Lax');
same($secure['path'],'/admin','the cookie is scoped to /admin');
$_SERVER['HTTPS']='off';
$plain=admin_cookie_options(time()+60);
ok($plain['secure']===false,'over plain HTTP the Secure flag is not claimed');

/* -------------------------------------------------------------------------
 * CSRF
 * ---------------------------------------------------------------------- */
echo "csrf — pre-login token and post-login token are both enforced\n";
$_COOKIE=[]; $_POST=[];
$token=admin_preauth_csrf();
ok((bool)preg_match('/^[a-f0-9]{64}$/D',$token),'a pre-login token is generated');
ok(admin_preauth_csrf()===$token,'the same token is reused for the page');
$_POST['csrf']=$token;
ok(admin_preauth_csrf_valid(),'the matching token is accepted');
$_POST['csrf']=str_repeat('0',64);
ok(!admin_preauth_csrf_valid(),'a different token is refused');
$_POST['csrf']='';
ok(!admin_preauth_csrf_valid(),'an empty token is refused');

$_COOKIE=[]; admin_cache_reset();
admin_issue_session($ownerId);
$sessionToken=admin_csrf_token();
$_POST['csrf']=$sessionToken;
ok(admin_csrf_valid(),'the session token is accepted while signed in');
$_POST['csrf']=$token;
ok(!admin_csrf_valid(),'the old pre-login token is refused while signed in');

/* -------------------------------------------------------------------------
 * Raw password never reaches storage
 * ---------------------------------------------------------------------- */
echo "storage — the raw password is nowhere in the database file\n";
$bytes=(string)file_get_contents($dbPath);
ok(!str_contains($bytes,'Noventix2026!'),'the raw password does not appear in the database file');
ok(!str_contains($bytes,$bootstrapKey),'the bootstrap key does not appear in the database file');
$tables=q("SELECT name FROM sqlite_master WHERE type='table' AND name LIKE 'admin_%'")->fetchAll(PDO::FETCH_COLUMN);
foreach (['admin_accounts','admin_audit_log','admin_bootstrap','admin_login_throttle','admin_sessions'] as $table) {
    ok(in_array($table,$tables,true),"the admin schema includes $table");
}
$userColumns=q('SELECT * FROM users LIMIT 0');
$userNames=[];
for ($i=0;$i<$userColumns->columnCount();$i++) $userNames[]=$userColumns->getColumnMeta($i)['name'];
ok(!in_array('username',$userNames,true) && !in_array('owner',$userNames,true),'the owner identity does not live on the users table');

finish();
