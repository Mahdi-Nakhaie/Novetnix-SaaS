<?php
declare(strict_types=1);

/*
 * End-to-end HTTP suite for the CSV downloads and the suspension message.
 *
 * The real application runs on a loopback port with its own database, so every
 * request goes through public/index.php, the owner guard and the export route.
 * It proves three things the panel promises: every table can be downloaded by
 * the owner and nobody else, the file is a real UTF-8 CSV whose cells cannot
 * become spreadsheet formulas, and a suspended learner is told why.
 *
 *   APP_ROOT=/var/www/noventix php tools/tests/tests-admin-export-http.php
 */

define('ROOT',getenv('APP_ROOT') ?: '/var/www/noventix');
$work=sys_get_temp_dir().'/nv-export-http-'.bin2hex(random_bytes(4));
$dbPath=getenv('ADMIN_EXPORT_HTTP_DB') ?: $work.'/db.sqlite';
$sessionDir=$work.'/sessions';
$port=(int)(getenv('ADMIN_EXPORT_HTTP_PORT') ?: (10800+random_int(0,250)));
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
    ok($got===$want,$label,'got '.var_export($got,true).' want '.var_export($want,true));
}

putenv('DB_DSN=sqlite:'.$dbPath);
putenv('ADMIN_BOOTSTRAP_KEY='.$bootstrapKey);
require ROOT.'/src/app.php';

function local_utc(int $daysAgo,int $hour=12): string {
    $today=new DateTimeImmutable('today',admin_timezone());
    return (new DateTimeImmutable($today->modify(($daysAgo>=0?'-':'').abs($daysAgo).' days')->format('Y-m-d').' '.str_pad((string)$hour,2,'0',STR_PAD_LEFT).':00:00',admin_timezone()))
        ->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
}

q('INSERT INTO users(name,phone,role,created_at,status,password_hash) VALUES (?,?,?,?,?,?)',
  ['علی رضایی','09121110001','student',local_utc(30),'active',password_hash('Student2026!',PASSWORD_DEFAULT)]);
$ali=(int)db()->lastInsertId();
q('INSERT INTO users(name,phone,role,created_at,status,suspended_at,suspended_reason) VALUES (?,?,?,?,?,?,?)',
  ['سارا محمدی','09121110002','student',local_utc(20),'suspended',local_utc(3),'نقض شرایط استفاده']);
$sara=(int)db()->lastInsertId();
q('INSERT INTO users(name,phone,role,created_at,status) VALUES (?,?,?,?,?)',
  ['=SUM(A1:A9)','09121110003','student',local_utc(10),'active']);

$publicId='NV-'.strtoupper(bin2hex(random_bytes(6)));
q('INSERT INTO tickets(user_id,public_id,subject,category,priority,status,created_at,updated_at,last_message_at) VALUES (?,?,?,?,?,?,?,?,?)',
  [$ali,$publicId,'مشکل در ورود','account',support_priority_label('high'),'open',local_utc(2),local_utc(2),local_utc(2)]);
$ticketId=(int)db()->lastInsertId();
q('INSERT INTO ticket_replies(ticket_id,user_id,sender_type,body,created_at,updated_at) VALUES (?,?,?,?,?,?)',
  [$ticketId,$ali,'student','سلام، وارد نمی‌شوم.',local_utc(2),local_utc(2)]);

q('INSERT INTO subscriptions(user_id,plan,status,starts_at,expires_at) VALUES (?,?,?,?,?)',
  [$ali,'pro','active',local_utc(10),local_utc(-20)]);
$subscriptionId=(int)db()->lastInsertId();
q('INSERT INTO payment_orders(user_id,plan,amount_rial,amount_toman,request_key,authority,status,ref_id,subscription_id,created_at,paid_at) VALUES (?,?,?,?,?,?,?,?,?,?,?)',
  [$ali,'pro',3000000,300000,'rk-export-http-1','A000000000000000000000000000000009','paid','ref-export-http-1',$subscriptionId,local_utc(10),local_utc(10)]);

admin_audit('admin.login.success','success',null);
admin_audit('admin.access.denied','denied',null,['path'=>'/admin/users']);

function session_file(string $dir,string $sid,array $data): void {
    ini_set('session.save_path',$dir);
    ini_set('session.use_cookies','0');
    ini_set('session.cache_limiter','');
    session_id($sid);
    @session_start();
    $_SESSION=$data;
    session_write_close();
}
$studentSid='expsid'.bin2hex(random_bytes(5));
$studentSid2='expsid'.bin2hex(random_bytes(5));
$now=time();
session_file($sessionDir,$studentSid,['csrf'=>'student-csrf','captcha'=>'ABCDE','authenticated_at'=>$now,'last_seen'=>$now]);
// A second, independent session: the captcha is consumed by the first attempt.
session_file($sessionDir,$studentSid2,['csrf'=>'student-csrf-2','captcha'=>'FGHIJ','authenticated_at'=>$now,'last_seen'=>$now]);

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

    echo "access — a download is owner-only\n";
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
    foreach (['users','support','audit'] as $what) {
        $response=http_request('GET','/admin/export?what='.$what,$anonymous);
        ok($response['status']===303,'an anonymous download of '.$what.' is sent to the gate',(string)$response['status']);
        ok(!str_contains($response['body'],'شناسه'),'no rows leak for '.$what);
    }
    $studentJar=['PHPSESSID'=>$studentSid];
    $studentExport=http_request('GET','/admin/export?what=users',$studentJar);
    ok($studentExport['status']===303,'a student session cannot download the owner export',(string)$studentExport['status']);

    echo "users — a real UTF-8 CSV with the phone column\n";
    $users=http_request('GET','/admin/export?what=users',$jar);
    same($users['status'],200,'the users download answers 200');
    ok(stripos($users['headers'],'Content-Type: text/csv')!==false,'the response is a CSV');
    ok(str_contains($users['headers'],'attachment; filename="noventix-users.csv"'),'the file is an attachment with a stable name');
    ok(str_starts_with($users['body'],"\xEF\xBB\xBF"),'the file starts with a UTF-8 BOM');
    ok(str_contains($users['body'],'"موبایل"'),'the phone column is in the header');
    ok(str_contains($users['body'],'"09121110001"'),'the phone number is in the file');
    ok(str_contains($users['body'],'"تعلیق‌شده"'),'the suspended state is labelled');
    ok(str_contains($users['body'],'"نقض شرایط استفاده"'),'the suspension reason is in the file');
    ok(str_contains($users['body'],"\"'=SUM(A1:A9)\""),'a formula-like name is neutralised');

    $filtered=http_request('GET','/admin/export?what=users&status=suspended',$jar);
    ok(str_contains($filtered['body'],'09121110002'),'the status filter keeps the matching account');
    ok(!str_contains($filtered['body'],'09121110001'),'the status filter drops the others');
    $searched=http_request('GET','/admin/export?what=users&q=09121110001',$jar);
    ok(str_contains($searched['body'],'09121110001'),'the search filter keeps the matching account');
    ok(!str_contains($searched['body'],'09121110003'),'the search filter drops the others');

    echo "tables — every list downloads its own file\n";
    $support=http_request('GET','/admin/export?what=support',$jar);
    same($support['status'],200,'the support download answers 200');
    ok(str_contains($support['body'],$publicId),'the ticket is in the support file');
    ok(str_contains($support['body'],'"مشکل در ورود"'),'the subject is in the support file');

    $audit=http_request('GET','/admin/export?what=audit',$jar);
    same($audit['status'],200,'the audit download answers 200');
    ok(str_contains($audit['body'],'admin.login.success'),'the audit file carries the event name');
    $denied=http_request('GET','/admin/export?what=audit&aoutcome=denied',$jar);
    ok(str_contains($denied['body'],'admin.access.denied'),'the outcome filter keeps the denied event');
    ok(!str_contains($denied['body'],'admin.login.success'),'the outcome filter drops the others');

    $transactions=http_request('GET','/admin/export?what=transactions&range=30d',$jar);
    same($transactions['status'],200,'the transactions download answers 200');
    ok(stripos($transactions['headers'],'Content-Type: text/csv')!==false,'the transactions file is a CSV');

    $account=http_request('GET','/admin/export?what=account',$jar);
    same($account['status'],200,'the account download answers 200');
    ok(str_contains($account['body'],$username),'the account file names the owner');
    ok(!str_contains($account['body'],$password),'the account file never contains the password');

    $ticket=http_request('GET','/admin/export?what=ticket&id='.rawurlencode($publicId),$jar);
    same($ticket['status'],200,'the ticket download answers 200');
    ok(str_contains($ticket['body'],$publicId),'the ticket file names the ticket');

    $unknown=http_request('GET','/admin/export?what=nonsense',$jar);
    same($unknown['status'],404,'an unknown export is a panel 404');

    echo "suspension — the learner is told why\n";
    $login=http_request('POST','/auth/login',['PHPSESSID'=>$studentSid],[
        'csrf'=>'student-csrf','captcha'=>'ABCDE','phone'=>'09121110002','password'=>'wrong-password',
    ]);
    ok($login['status']===303,'a wrong password is refused',(string)$login['status']);
    $loginPage=http_request('GET','/login',['PHPSESSID'=>$studentSid]);
    ok(!str_contains($loginPage['body'],'نقض شرایط استفاده'),'the reason is not revealed before the password is right');

    q('UPDATE users SET password_hash=? WHERE id=?',[password_hash('Student2026!',PASSWORD_DEFAULT),$sara]);
    $suspended=http_request('POST','/auth/login',['PHPSESSID'=>$studentSid2],[
        'csrf'=>'student-csrf-2','captcha'=>'FGHIJ','phone'=>'09121110002','password'=>'Student2026!',
    ]);
    ok($suspended['status']===303,'the suspended account is refused after the password checks out',(string)$suspended['status']);
    ok(str_contains($suspended['location'],'/login'),'the suspended account is sent to the login page');
    $after=http_request('GET','/login',['PHPSESSID'=>$studentSid2]);
    ok(str_contains($after['body'],'تعلیق شده است'),'the login page says the account is suspended');
    ok(str_contains($after['body'],'نقض شرایط استفاده'),'the login page shows the recorded reason');
} finally {
    echo "\n$pass passed, $fail failed\n";
    if ($fail>0) { echo "log: $log\n"; exit(1); }
    echo "ALL EXPORT HTTP CASES PASSED\n";
    exit(0);
}
