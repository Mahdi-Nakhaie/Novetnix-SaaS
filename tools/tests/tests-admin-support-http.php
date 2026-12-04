<?php
declare(strict_types=1);

/*
 * End-to-end HTTP suite for the support module.
 *
 * The real application runs on a loopback port with its own database, so every
 * request goes through public/index.php, the owner guard and the support
 * service. The suite proves the two panels agree: the owner's reply and status
 * change are read back through the learner's own API, and the learner's message
 * is what the owner's queue shows.
 *
 *   APP_ROOT=/var/www/noventix php tools/tests/tests-admin-support-http.php
 */

define('ROOT',getenv('APP_ROOT') ?: '/var/www/noventix');
$work=sys_get_temp_dir().'/nv-support-http-'.bin2hex(random_bytes(4));
$dbPath=getenv('SUPPORT_HTTP_DB') ?: $work.'/db.sqlite';
$sessionDir=$work.'/sessions';
$port=(int)(getenv('SUPPORT_HTTP_PORT') ?: (10500+random_int(0,250)));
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
function seed_user(string $name,string $phone): int {
    q('INSERT INTO users(name,phone,role,created_at) VALUES (?,?,?,?)',[$name,$phone,'student',local_utc(60)]);
    return (int)db()->lastInsertId();
}
function seed_ticket(int $userId,string $subject,string $status,string $category,string $priority,int $daysAgo): array {
    $public='NV-'.strtoupper(bin2hex(random_bytes(6)));
    $at=local_utc($daysAgo);
    q('INSERT INTO tickets(user_id,public_id,subject,category,priority,status,created_at,updated_at,last_message_at) VALUES (?,?,?,?,?,?,?,?,?)',[
        $userId,$public,$subject,$category,support_priority_label($priority),$status,$at,$at,$at,
    ]);
    return ['id'=>(int)db()->lastInsertId(),'public_id'=>$public,'subject'=>$subject];
}
function seed_message(int $ticketId,int $userId,string $type,string $body,int $daysAgo): int {
    $at=local_utc($daysAgo);
    q('INSERT INTO ticket_replies(ticket_id,user_id,sender_type,body,created_at,updated_at) VALUES (?,?,?,?,?,?)',[$ticketId,$userId,$type,$body,$at,$at]);
    return (int)db()->lastInsertId();
}

$ali=seed_user('علی رضایی','09121110001');
$sara=seed_user('سارا محمدی','09121110002');
$tOpen=seed_ticket($ali,'مشکل در ورود به حساب','open','account','high',2);
$tUrgent=seed_ticket($sara,'پرداخت دو بار انجام شد','awaiting_support','billing','urgent',5);
$tClosed=seed_ticket($sara,'سؤال دربارهٔ دوره','closed','course','low',30);
seed_message($tOpen['id'],$ali,'student','سلام، رمزم را درست وارد می‌کنم اما وارد نمی‌شوم.',2);
seed_message($tUrgent['id'],$sara,'student','دو بار از حسابم کسر شد.',5);
seed_message($tClosed['id'],$sara,'student','دوره کی شروع می‌شود؟',30);

function session_file(string $dir,string $sid,array $data): void {
    ini_set('session.save_path',$dir);
    ini_set('session.use_cookies','0');
    ini_set('session.cache_limiter','');
    session_id($sid);
    @session_start();
    $_SESSION=$data;
    session_write_close();
}
$studentSid='supsid'.bin2hex(random_bytes(5));
$otherSid='supsid'.bin2hex(random_bytes(5));
$now=time();
session_file($sessionDir,$studentSid,['uid'=>$ali,'authenticated_at'=>$now,'last_seen'=>$now,'csrf'=>'student-csrf']);
session_file($sessionDir,$otherSid,['uid'=>$sara,'authenticated_at'=>$now,'last_seen'=>$now,'csrf'=>'student-csrf']);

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

    /* ------------------------------------------------------------------
     * Access
     * --------------------------------------------------------------- */
    echo "access — the support queue is owner-only\n";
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

    foreach (['/admin/support','/admin/support/'.$tOpen['public_id']] as $path) {
        $response=http_request('GET',$path,$anonymous);
        ok($response['status']===303,'an anonymous request to '.$path.' is sent to the gate',(string)$response['status']);
        ok(!str_contains($response['body'],'adm-sidebar'),'no panel markup leaks for '.$path);
    }
    $studentJar=['PHPSESSID'=>$studentSid];
    $studentSupport=http_request('GET','/admin/support',$studentJar);
    ok($studentSupport['status']===303,'a student session is redirected away from the queue',(string)$studentSupport['status']);
    $studentDetail=http_request('GET','/admin/support/'.$tOpen['public_id'],$studentJar);
    ok($studentDetail['status']===303,'a student session is redirected away from a ticket',(string)$studentDetail['status']);

    echo "queue — counters, rows and filters from real data\n";
    $queue=http_request('GET','/admin/support',$jar);
    ok($queue['status']===200,'the queue answers 200',(string)$queue['status']);
    ok(str_contains($queue['body'],'<title>پشتیبانی | پنل مدیریت Noventix</title>'),'the queue names itself');
    ok(str_contains($queue['body'],'data-adm-metric="total"'),'the total counter is rendered');
    ok(str_contains($queue['body'],'data-adm-metric="unread_messages"'),'the unread counter is rendered');
    ok(str_contains($queue['body'],$tOpen['subject']),'the ticket subject is listed');
    ok(str_contains($queue['body'],'علی رضایی'),'the user name is listed');
    ok(str_contains($queue['body'],'href="/admin/support/'.$tOpen['public_id'].'"'),'the row links to the ticket');
    ok(str_contains($queue['body'],'aria-current="page"'),'the support menu item is active');
    ok(!preg_match('~<[^>]+\sstyle="~',$queue['body']),'the queue has no inline style');
    ok(!str_contains($queue['body'],'ticket_replies'),'no table name is printed');
    ok(!str_contains($queue['body'],$phone),'the owner phone is not printed');

    $byStatus=http_request('GET','/admin/support?status=open',$jar);
    ok(str_contains($byStatus['body'],$tOpen['subject']),'the status filter keeps the open ticket');
    ok(!str_contains($byStatus['body'],$tUrgent['subject']),'the status filter drops the awaiting_support ticket');
    $byPriority=http_request('GET','/admin/support?priority=urgent',$jar);
    ok(str_contains($byPriority['body'],$tUrgent['subject']),'the priority filter keeps the urgent ticket');
    ok(!str_contains($byPriority['body'],$tOpen['subject']),'the priority filter drops the others');
    $byCategory=http_request('GET','/admin/support?category=billing',$jar);
    ok(str_contains($byCategory['body'],$tUrgent['subject']),'the category filter keeps the billing ticket');
    $bySearch=http_request('GET','/admin/support?q='.rawurlencode('ترمینال')  ,$jar);
    ok($bySearch['status']===200,'a search renders');
    $byNumber=http_request('GET','/admin/support?q='.$tUrgent['public_id'],$jar);
    ok(str_contains($byNumber['body'],$tUrgent['subject']),'a search by ticket number finds it');
    $byName=http_request('GET','/admin/support?q='.rawurlencode('سارا'),$jar);
    ok(str_contains($byName['body'],$tUrgent['subject']),'a search by name finds that user tickets');
    ok(!str_contains($byName['body'],$tOpen['subject']),'the name search drops the other user');
    $injection=http_request('GET','/admin/support?q='.rawurlencode("' OR 1=1 --"),$jar);
    ok(str_contains($injection['body'],'تیکتی با این فیلترها نیست'),'an injected search matches nothing');
    same((int)q('SELECT COUNT(*) FROM tickets')->fetchColumn(),3,'no request wrote to the tickets table');

    echo "detail — the conversation and the two panels agree\n";
    $detail=http_request('GET','/admin/support/'.$tOpen['public_id'],$jar);
    ok($detail['status']===200,'the ticket answers 200',(string)$detail['status']);
    ok(str_contains($detail['body'],'اطلاعات تیکت'),'the ticket facts are rendered');
    ok(str_contains($detail['body'],'مکالمه'),'the conversation is rendered');
    ok(str_contains($detail['body'],'رمزم را درست وارد می‌کنم'),'the learner message is rendered');
    ok(str_contains($detail['body'],'adm-msg--user'),'the learner side is marked');
    ok(str_contains($detail['body'],'adm-support-reply-form'),'the reply form is rendered');
    ok(str_contains($detail['body'],'action="/admin/support/'.$tOpen['public_id'].'/reply"'),'the form targets the ticket');
    ok(str_contains($detail['body'],'href="/admin/users/'.$ali.'"'),'the user card links to the users module');
    ok(str_contains($detail['body'],'adm-support-status-form'),'the status form is rendered');
    ok(!str_contains($detail['body'],'password'),'no credential is printed');
    $missing=http_request('GET','/admin/support/NV-000000000000',$jar);
    ok($missing['status']===404,'an unknown ticket answers 404',(string)$missing['status']);
    $malformed=http_request('GET','/admin/support/not-a-ticket',$jar);
    ok($malformed['status']===404,'a malformed ticket number answers 404',(string)$malformed['status']);

    /* ------------------------------------------------------------------
     * Reply
     * --------------------------------------------------------------- */
    echo "reply — CSRF, validation, deduplication and the learner's view\n";
    $csrf=csrf_from($detail['body']);
    ok(strlen($csrf)===64,'the ticket carries a CSRF token');
    $before=(int)q('SELECT COUNT(*) FROM ticket_replies WHERE ticket_id=?',[$tOpen['id']])->fetchColumn();
    $noToken=http_request('POST','/admin/support/'.$tOpen['public_id'].'/reply',$jar,['message'=>'سلام']);
    ok($noToken['status']===419,'a reply without a token is refused',(string)$noToken['status']);
    same((int)q('SELECT COUNT(*) FROM ticket_replies WHERE ticket_id=?',[$tOpen['id']])->fetchColumn(),$before,'the refused reply writes nothing');

    $empty=http_request('POST','/admin/support/'.$tOpen['public_id'].'/reply',$jar,['csrf'=>$csrf,'message'=>'   ','request_key'=>'rk-'.bin2hex(random_bytes(4))]);
    ok(str_contains($empty['location'],'done=invalid'),'an empty reply is refused');
    same((int)q('SELECT COUNT(*) FROM ticket_replies WHERE ticket_id=?',[$tOpen['id']])->fetchColumn(),$before,'an empty reply writes nothing');

    $key='rk-'.bin2hex(random_bytes(6));
    $reply=http_request('POST','/admin/support/'.$tOpen['public_id'].'/reply',$jar,['csrf'=>$csrf,'message'=>'سلام، لطفاً یک بار رمز را بازنشانی کنید.','request_key'=>$key]);
    ok($reply['status']===303,'a valid reply redirects',(string)$reply['status']);
    ok(str_contains($reply['location'],'done=replied'),'the redirect marks the reply');
    same((int)q('SELECT COUNT(*) FROM ticket_replies WHERE ticket_id=?',[$tOpen['id']])->fetchColumn(),$before+1,'exactly one message is written');
    $row=q('SELECT user_id,admin_account_id,sender_type FROM ticket_replies WHERE ticket_id=? ORDER BY id DESC LIMIT 1',[$tOpen['id']])->fetch();
    same($row['sender_type'],'admin','the message is marked as support');
    same($row['user_id'],null,'the message does not borrow a learner row');
    ok($row['admin_account_id']!==null,'the message records the owner identity');
    same((string)q('SELECT status FROM tickets WHERE id=?',[$tOpen['id']])->fetchColumn(),'answered','the reply moves the ticket to answered');
    $audit=(int)q("SELECT COUNT(*) FROM admin_audit_log WHERE event='admin.support.reply'")->fetchColumn();
    same($audit,1,'the reply is audited');

    $again=http_request('POST','/admin/support/'.$tOpen['public_id'].'/reply',$jar,['csrf'=>$csrf,'message'=>'سلام، لطفاً یک بار رمز را بازنشانی کنید.','request_key'=>$key]);
    ok(str_contains($again['location'],'done=duplicate'),'a repeated submit is recognised');
    same((int)q('SELECT COUNT(*) FROM ticket_replies WHERE ticket_id=?',[$tOpen['id']])->fetchColumn(),$before+1,'the repeated submit writes no second message');

    $studentApi=http_request('GET','/api/support/tickets/'.$tOpen['public_id'].'/messages',$studentJar);
    ok($studentApi['status']===200,'the learner API answers 200',(string)$studentApi['status']);
    $thread=json_of($studentApi['body']);
    $last=$thread['data']['items'][count($thread['data']['items'])-1] ?? [];
    same($last['sender_type'] ?? null,'admin','the learner sees the reply as support');
    ok(str_contains((string)($last['message'] ?? ''),'بازنشانی'),'the learner reads the same text');
    $studentPage=http_request('GET','/dashboard/support/t/'.$tOpen['public_id'],$studentJar);
    ok($studentPage['status']===200,'the learner conversation page still answers',(string)$studentPage['status']);
    ok(str_contains($studentPage['body'],'بازنشانی'),'the reply appears on the learner page');

    /* ------------------------------------------------------------------
     * Status
     * --------------------------------------------------------------- */
    echo "status — valid, invalid and reflected in the learner panel\n";
    $badStatus=http_request('POST','/admin/support/'.$tUrgent['public_id'].'/status',$jar,['csrf'=>$csrf,'status'=>'nonsense']);
    ok(str_contains($badStatus['location'],'done=invalid_status'),'an unknown status is refused');
    same((string)q('SELECT status FROM tickets WHERE id=?',[$tUrgent['id']])->fetchColumn(),'awaiting_support','the refused status changes nothing');

    $closedJump=http_request('POST','/admin/support/'.$tClosed['public_id'].'/status',$jar,['csrf'=>$csrf,'status'=>'answered']);
    ok(str_contains($closedJump['location'],'done=transition'),'a closed ticket cannot jump to answered');

    $reopen=http_request('POST','/admin/support/'.$tClosed['public_id'].'/status',$jar,['csrf'=>$csrf,'status'=>'open','reason'=>'درخواست کاربر']);
    ok(str_contains($reopen['location'],'done=status'),'a closed ticket can be reopened');
    same((string)q('SELECT status FROM tickets WHERE id=?',[$tClosed['id']])->fetchColumn(),'open','the ticket is open again');

    $move=http_request('POST','/admin/support/'.$tUrgent['public_id'].'/status',$jar,['csrf'=>$csrf,'status'=>'awaiting_user','reason'=>'اطلاعات تکمیلی لازم است']);
    ok(str_contains($move['location'],'done=status'),'a direct move is accepted');
    $studentTicket=http_request('GET','/api/support/tickets/'.$tUrgent['public_id'],$otherSid ? ['PHPSESSID'=>$otherSid] : []);
    $studentTicketJson=json_of($studentTicket['body']);
    same($studentTicketJson['data']['status'] ?? null,'awaiting_user','the learner API sees the new status');
    same($studentTicketJson['data']['status_label'] ?? null,'منتظر پاسخ شما','the learner label is the learner-facing one');
    $statusAudit=q("SELECT detail FROM admin_audit_log WHERE event='admin.support.status' ORDER BY id DESC LIMIT 1")->fetch();
    ok($statusAudit!==false && str_contains((string)$statusAudit['detail'],'اطلاعات تکمیلی لازم است'),'the status change and its reason are audited');
    $noTokenStatus=http_request('POST','/admin/support/'.$tUrgent['public_id'].'/status',$jar,['status'=>'closed']);
    ok($noTokenStatus['status']===419,'a status change without a token is refused',(string)$noTokenStatus['status']);

    echo "idempotency — a repeated POST is not a repeated message\n";
    $rowsBefore=(int)q('SELECT COUNT(*) FROM ticket_replies')->fetchColumn();
    $replay=http_request('POST','/admin/support/'.$tUrgent['public_id'].'/reply',$jar,['csrf'=>$csrf,'message'=>'پاسخ دوم','request_key'=>$key]);
    ok(str_contains($replay['location'],'done=key_conflict'),'a key already used on another ticket is reported as a key conflict');
    same((int)q('SELECT COUNT(*) FROM ticket_replies')->fetchColumn(),$rowsBefore,'no message was written for the replayed key');

    /* ------------------------------------------------------------------
     * Attachments
     * --------------------------------------------------------------- */
    echo "attachments — owner-only download, no traversal\n";
    $dir=support_attachment_dir();
    $storedName=bin2hex(random_bytes(16)).'.txt';
    file_put_contents($dir.'/'.$storedName,"پیوست آزمایشی\n");
    q('INSERT INTO ticket_attachments(ticket_id,uploaded_by,storage_path,original_name,mime_type,size_bytes,created_at) VALUES (?,?,?,?,?,?,?)',[
        $tOpen['id'],$ali,$storedName,'گزارش.txt','text/plain',18,local_utc(1),
    ]);
    $attachmentId=(int)db()->lastInsertId();
    $download=http_request('GET','/admin/support/attachment/'.$attachmentId,$jar);
    ok($download['status']===200,'the owner can download the attachment',(string)$download['status']);
    ok(stripos($download['headers'],'text/plain')!==false,'the file is served with its own type');
ok(stripos($download['headers'],'X-Content-Type-Options: nosniff')!==false,'the download cannot be sniffed as another type');
    ok(str_contains($download['body'],'پیوست آزمایشی'),'the file content is served');
    $otherJar=['PHPSESSID'=>$otherSid];
    $denied=http_request('GET','/admin/support/attachment/'.$attachmentId,$otherJar);
    ok($denied['status']===303,'a learner cannot use the panel download route',(string)$denied['status']);
    $studentOwn=http_request('GET','/tickets/attachment/'.$attachmentId,$studentJar);
    ok($studentOwn['status']===200,'the owning learner still downloads through the student route',(string)$studentOwn['status']);
    $studentOther=http_request('GET','/tickets/attachment/'.$attachmentId,$otherJar);
    ok($studentOther['status']===404,'another learner cannot download it',(string)$studentOther['status']);
    q('UPDATE ticket_attachments SET storage_path=? WHERE id=?',['../../etc/passwd',$attachmentId]);
    $traversal=http_request('GET','/admin/support/attachment/'.$attachmentId,$jar);
    ok($traversal['status']===404,'a traversal in the stored name answers 404',(string)$traversal['status']);

    /* ------------------------------------------------------------------
     * Regression
     * --------------------------------------------------------------- */
    echo "regression — the rest of the panel and the learner side still work\n";
    $home=http_request('GET','/admin',$jar);
    ok($home['status']===200 && str_contains($home['body'],'adm-sidebar'),'the dashboard still renders',(string)$home['status']);
    ok(str_contains($home['body'],'href="/admin/support"'),'the support module is a link');
    ok(substr_count($home['body'],'adm-nav__soon')===0,'no module is left reserved',(string)substr_count($home['body'],'adm-nav__soon'));
    foreach (['/admin/users','/admin/analytics','/admin/cohort','/admin/revenue','/admin/subscriptions','/admin/account'] as $path) {
        $page=http_request('GET',$path,$jar);
        ok($page['status']===200,'the '.$path.' page still renders',(string)$page['status']);
    }
    $site=http_request('GET','/',[]);
    ok($site['status']===200,'the public home page still answers 200',(string)$site['status']);
    $login=http_request('GET','/login',[]);
    ok($login['status']===200,'the student login page still answers 200',(string)$login['status']);
    $supportCenter=http_request('GET','/dashboard/support',$studentJar);
    ok($supportCenter['status']===200,'the student support center still answers',(string)$supportCenter['status']);
} catch (Throwable $e) {
    $fail++;
    echo '  FAIL suite aborted — '.$e->getMessage()."\n";
} finally {
    echo "\n$pass passed, $fail failed\n";
    echo "log: $log\n";
}
exit($fail===0 ? 0 : 1);
