<?php
declare(strict_types=1);

/* End-to-end HTTP suite for the Student Support Center.
 *
 * It starts the real application on a loopback port with its own throwaway
 * database and session directory, signs in by pre-creating the same session the
 * login flow would create, and then speaks HTTP: pages, JSON endpoints, CSRF,
 * redirects, ownership and pagination. Nothing is simulated at the service
 * layer — the requests go through public/index.php exactly as a browser's do.
 *
 *   APP_ROOT=/var/www/noventix php tools/tests/tests-support-http.php
 */

define('ROOT',getenv('APP_ROOT') ?: '/var/www/noventix');
$work=sys_get_temp_dir().'/nv-support-http-'.bin2hex(random_bytes(4));
$dbPath=$work.'/db.sqlite';
$sessionDir=$work.'/sessions';
$port=(int)(getenv('SUPPORT_HTTP_PORT') ?: (8200+random_int(0,300)));
mkdir($work,0770,true);
mkdir($sessionDir,0770,true);
copy(ROOT.'/database/schema.sqlite.sql',$work.'/schema.sql');

$pass=0; $fail=0;
function ok(bool $condition,string $label,mixed $detail=''): void {
    $detail=(string)$detail;
    global $pass,$fail;
    if ($condition) { $pass++; echo "  ok  $label\n"; }
    else { $fail++; echo "  FAIL $label".($detail!==''?' — '.$detail:'')."\n"; }
}

// ---- database -------------------------------------------------------------
putenv('DB_DSN=sqlite:'.$dbPath);
require ROOT.'/src/app.php';

function account(string $phone,string $name,string $role='student'): int {
    q('INSERT INTO users(name,phone,role) VALUES (?,?,?)',[$name,$phone,$role]);
    return (int)db()->lastInsertId();
}
$owner=account('09997000001','مریم احمدی');
$stranger=account('09997000002','کاربر دیگر');
$agent=account('09997000003','پشتیبانی','admin');

// A third account with plenty of tickets, so a second page really exists.
$pager=account('09997000004','کاربر پرمشغله');
$random=static fn(): string=>'NV-'.strtoupper(bin2hex(random_bytes(6)));
for ($i=1;$i<=24;$i++) {
    $at=gmdate('Y-m-d H:i:s',time()-$i*120);
    q('INSERT INTO tickets(user_id,public_id,subject,category,priority,status,created_at,updated_at,last_message_at) VALUES (?,?,?,?,?,?,?,?,?)',[
        $pager,$random(),'تیکت شمارهٔ '.$i,'other','متوسط','open',$at,$at,$at,
    ]);
}

$csrf='http-test-csrf-token-0123456789abcdef';
function session_file(string $dir,string $sid,array $data): void {
    ini_set('session.save_path',$dir);
    ini_set('session.use_cookies','0');
    ini_set('session.cache_limiter','');
    session_id($sid);
    @session_start();
    $_SESSION=$data;
    session_write_close();
}
$ownerSid='supowner'.bin2hex(random_bytes(6));
$strangerSid='supother'.bin2hex(random_bytes(6));
$agentSid='supagent'.bin2hex(random_bytes(6));
$pagerSid='suppager'.bin2hex(random_bytes(6));
$now=time();
$base=['authenticated_at'=>$now,'last_seen'=>$now,'csrf'=>$csrf];
session_file($sessionDir,$ownerSid,$base+['uid'=>$owner]);
session_file($sessionDir,$strangerSid,$base+['uid'=>$stranger]);
session_file($sessionDir,$agentSid,$base+['uid'=>$agent,'admin_verified_uid'=>$agent,'admin_password_version'=>0]);
session_file($sessionDir,$pagerSid,$base+['uid'=>$pager]);

// ---- server ---------------------------------------------------------------
$log=$work.'/server.log';
$command=sprintf(
    'env APP_ROOT=%s DB_DSN=%s ADMIN_PHONE=%s %s -d session.save_path=%s -d display_errors=0 -S 127.0.0.1:%d -t %s %s >%s 2>&1 & echo $!',
    escapeshellarg(ROOT),escapeshellarg('sqlite:'.$dbPath),escapeshellarg('09997000003'),escapeshellarg(PHP_BINARY),escapeshellarg($sessionDir),
    $port,escapeshellarg(ROOT.'/public'),escapeshellarg(ROOT.'/public/index.php'),escapeshellarg($log)
);
$pid=(int)trim((string)shell_exec($command));
$origin='http://127.0.0.1:'.$port;
$stop=static function() use ($pid): void {
    if ($pid>0) { exec('kill '.$pid.' 2>/dev/null'); }
};

try {
    $ready=false;
    for ($i=0;$i<80;$i++) {
        $probe=@file_get_contents($origin.'/api/plans',false,stream_context_create(['http'=>['timeout'=>1]]));
        if ($probe!==false) { $ready=true; break; }
        usleep(75000);
    }
    if (!$ready) { throw new RuntimeException('the test server did not start: '.substr((string)@file_get_contents($log),0,400)); }

    $request=function(string $method,string $path,?string $sid=null,array $options=[]) use ($origin): array {
        $ch=curl_init($origin.$path);
        $headers=['Accept: application/json'];
        if ($sid!==null) $headers[]='Cookie: PHPSESSID='.$sid;
        if (isset($options['json'])) {
            $headers[]='Content-Type: application/json';
            curl_setopt($ch,CURLOPT_POSTFIELDS,json_encode($options['json'],JSON_UNESCAPED_UNICODE));
        } elseif (isset($options['form'])) {
            curl_setopt($ch,CURLOPT_POSTFIELDS,http_build_query($options['form']));
        }
        if (isset($options['csrf'])) $headers[]='X-CSRF-Token: '.$options['csrf'];
        curl_setopt_array($ch,[
            CURLOPT_CUSTOMREQUEST=>$method,
            CURLOPT_RETURNTRANSFER=>true,
            CURLOPT_FOLLOWLOCATION=>false,
            CURLOPT_HEADER=>true,
            CURLOPT_TIMEOUT=>10,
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
        return ['status'=>$status,'body'=>$body,'headers'=>$rawHeaders,'location'=>$location,'json'=>json_decode($body,true)];
    };

    echo "pages — the student reaches the Support Center\n";
    $page=$request('GET','/dashboard/support',$ownerSid);
    ok($page['status']===200,'the support page answers 200',$page['status'].' '.substr($page['body'],0,120));
    ok(str_contains($page['body'],'مرکز پشتیبانی'),'the page is the Support Center');
    ok(str_contains($page['body'],'هنوز تیکتی ثبت نکرده‌اید'),'a new account sees the empty state');
    ok(str_contains($page['body'],'ثبت اولین تیکت'),'the empty state offers the first ticket');
    ok(str_contains($page['body'],'/assets/support.css'),'the page loads its own stylesheet');
    ok(str_contains($page['body'],'/assets/support.js'),'the page loads its own script');
    ok(str_contains($page['body'],'data-pn-spa'),'the panel shell is still the normal one');

    echo "pages — anonymous visitors are sent to login\n";
    $anon=$request('GET','/dashboard/support');
    ok($anon['status']===303,'an anonymous page request redirects',(string)$anon['status']);
    ok(str_contains($anon['location'],'/login'),'the redirect target is the login page',$anon['location']);

    echo "api — CSRF and authentication guards\n";
    $noToken=$request('POST','/api/support/tickets',$ownerSid,['json'=>['subject'=>'بدون توکن امنیتی','message'=>'این درخواست باید رد شود.','category'=>'other']]);
    ok($noToken['status']===419,'a write without the CSRF token is refused',(string)$noToken['status']);
    ok(($noToken['json']['error']['code'] ?? '')==='csrf_invalid','the refusal is a JSON error',substr($noToken['body'],0,160));
    $anonApi=$request('GET','/api/support/tickets');
    ok($anonApi['status']===401,'an anonymous API read is 401',(string)$anonApi['status']);
    ok(($anonApi['json']['error']['code'] ?? '')==='auth_required','the API says authentication is required');

    echo "create — the server issues the real ticket\n";
    $create=$request('POST','/api/support/tickets',$ownerSid,[
        'csrf'=>$csrf,
        'json'=>['subject'=>'ورود به حساب ممکن نیست','message'=>'بعد از تغییر رمز نمی‌توانم وارد حساب شوم؛ پیام خطا هم می‌بینم.','category'=>'account','priority'=>'high','request_key'=>'http-create-0001'],
    ]);
    ok($create['status']===201,'creating a ticket answers 201',(string)$create['status'].' '.substr($create['body'],0,200));
    $publicId=(string)($create['json']['data']['ticket']['public_id'] ?? '');
    ok((bool)preg_match('/^NV-[A-F0-9]{12}$/D',$publicId),'the ticket has a real public number',$publicId);
    ok(($create['json']['data']['ticket']['status'] ?? '')==='open','the new ticket is open');
    ok(($create['json']['data']['ticket']['status_label'] ?? '')==='باز','the label comes from the server');
    $stored=q('SELECT COUNT(*) FROM tickets WHERE public_id=? AND user_id=?',[$publicId,$owner])->fetchColumn();
    ok((int)$stored===1,'the ticket is in the database for its owner');
    $firstMessage=q('SELECT body FROM ticket_replies r JOIN tickets t ON t.id=r.ticket_id WHERE t.public_id=? ORDER BY r.id',[$publicId])->fetchColumn();
    ok($firstMessage==='بعد از تغییر رمز نمی‌توانم وارد حساب شوم؛ پیام خطا هم می‌بینم.','the opening message was stored with it');

    $repeat=$request('POST','/api/support/tickets',$ownerSid,[
        'csrf'=>$csrf,
        'json'=>['subject'=>'ورود به حساب ممکن نیست','message'=>'بعد از تغییر رمز نمی‌توانم وارد حساب شوم؛ پیام خطا هم می‌بینم.','category'=>'account','priority'=>'high','request_key'=>'http-create-0001'],
    ]);
    ok($repeat['status']===200,'a repeated request key is recognised',(string)$repeat['status']);
    ok(($repeat['json']['data']['deduplicated'] ?? false)===true,'the repeat is marked deduplicated');
    ok(($repeat['json']['data']['ticket']['public_id'] ?? '')===$publicId,'the repeat returns the same ticket');
    ok((int)q('SELECT COUNT(*) FROM tickets WHERE user_id=?',[$owner])->fetchColumn()===1,'the repeat created no second ticket');

    echo "list — the ticket appears with its real count\n";
    $list=$request('GET','/dashboard/support',$ownerSid);
    ok($list['status']===200,'the list answers 200');
    ok(str_contains($list['body'],$publicId),'the list shows the new ticket');
    ok(str_contains($list['body'],'<span>'.fa(1).'</span><small>تیکت ثبت‌شده</small>'),'the total comes from the backend');
    ok(str_contains($list['body'],'ورود به حساب ممکن نیست'),'the subject is listed');
    ok(!str_contains($list['body'],'هنوز تیکتی ثبت نکرده‌اید'),'the empty state is gone');

    echo "conversation — the opening message survives a reload\n";
    $conv=$request('GET','/dashboard/support/t/'.$publicId,$ownerSid);
    ok($conv['status']===200,'the conversation answers 200',$conv['status']);
    ok(str_contains($conv['body'],'بعد از تغییر رمز نمی‌توانم وارد حساب شوم'),'the opening message is in the history');
    ok(str_contains($conv['body'],'data-sup-conversation'),'the conversation hooks are present');
    ok(str_contains($conv['body'],'data-sup-status="open"'),'the status is rendered from the server');
    ok(str_contains($conv['body'],'بازگشت به فهرست تیکت‌ها'),'the back navigation exists');

    echo "send — a student message changes the status\n";
    $send=$request('POST','/api/support/tickets/'.$publicId.'/messages',$ownerSid,[
        'csrf'=>$csrf,
        'json'=>['message'=>'یک پیام پیگیری از مسیر HTTP.','request_key'=>'http-msg-0001'],
    ]);
    ok($send['status']===201,'sending a message answers 201',(string)$send['status'].' '.substr($send['body'],0,200));
    ok(($send['json']['data']['ticket']['status'] ?? '')==='awaiting_support','the ticket moves to awaiting_support');
    $reload=$request('GET','/dashboard/support/t/'.$publicId,$ownerSid);
    ok(str_contains($reload['body'],'یک پیام پیگیری از مسیر HTTP.'),'the message is there after a reload');

    echo "support reply — the admin endpoint uses the verified admin session\n";
    $agentReply=$request('POST','/api/support/admin/tickets/'.$publicId.'/messages',$agentSid,[
        'csrf'=>$csrf,
        'json'=>['message'=>'سلام؛ مشکل را بررسی کردیم و رفع شد.','request_key'=>'http-agent-0001'],
    ]);
    ok($agentReply['status']===201,'the admin reply answers 201',(string)$agentReply['status'].' '.substr($agentReply['body'],0,200));
    ok(($agentReply['json']['data']['ticket']['status'] ?? '')==='answered','a support reply marks the ticket answered');
    $studentView=$request('GET','/dashboard/support/t/'.$publicId,$ownerSid);
    ok(str_contains($studentView['body'],'سلام؛ مشکل را بررسی کردیم'),'the student sees the support reply');
    ok(str_contains($studentView['body'],'data-sup-status="answered"'),'the student page shows the answered status');
    ok(str_contains($studentView['body'],'پاسخ داده شده'),'the answered label is the server label');

    $ownerOnAdmin=$request('GET','/api/support/admin/tickets',$ownerSid);
    ok($ownerOnAdmin['status']===403,'a student cannot read the admin queue',(string)$ownerOnAdmin['status']);
    ok(($ownerOnAdmin['json']['error']['code'] ?? '')==='forbidden','the refusal names the reason');

    echo "read — marking the reply read moves the ticket to the student\n";
    $read=$request('POST','/api/support/tickets/'.$publicId.'/read',$ownerSid,['csrf'=>$csrf]);
    ok($read['status']===200,'marking read answers 200',(string)$read['status']);
    ok(($read['json']['data']['status'] ?? '')==='awaiting_user','the ticket now waits for the student');
    ok(($read['json']['data']['status_label'] ?? '')==='منتظر پاسخ شما','the wording addresses the student');
    $counts=$request('GET','/api/support/counts',$ownerSid);
    ok(($counts['json']['data']['unread_messages'] ?? -1)===0,'the unread count reaches zero');
    ok(($counts['json']['data']['total'] ?? 0)===1,'the count endpoint agrees with the page');

    echo "ownership — another student cannot read the conversation\n";
    $foreignPage=$request('GET','/dashboard/support/t/'.$publicId,$strangerSid);
    ok($foreignPage['status']===404,'a stranger gets 404 for the page',(string)$foreignPage['status']);
    ok(str_contains($foreignPage['body'],'این تیکت پیدا نشد'),'the page says the ticket was not found');
    ok(!str_contains($foreignPage['body'],'بعد از تغییر رمز'),'no message leaks into the stranger page');
    $foreignApi=$request('GET','/api/support/tickets/'.$publicId,$strangerSid);
    ok($foreignApi['status']===404,'a stranger gets 404 from the API',(string)$foreignApi['status']);
    $foreignWrite=$request('POST','/api/support/tickets/'.$publicId.'/messages',$strangerSid,[
        'csrf'=>$csrf,'json'=>['message'=>'پیام غیرمجاز به تیکت دیگری.'],
    ]);
    ok($foreignWrite['status']===404,'a stranger cannot write to the ticket',(string)$foreignWrite['status']);

    echo "no-JS fallbacks — the plain forms work\n";
    $formReply=$request('POST','/tickets/reply',$ownerSid,[
        'form'=>['csrf'=>$csrf,'ticket'=>$publicId,'body'=>'پاسخ از فرم بدون جاوااسکریپت.','request_key'=>'http-form-0001'],
    ]);
    ok($formReply['status']===303,'the fallback form redirects after a real write',(string)$formReply['status']);
    ok(str_contains($formReply['location'],'/dashboard/support/t/'.$publicId),'it returns to the conversation',$formReply['location']);
    $afterForm=$request('GET','/dashboard/support/t/'.$publicId,$ownerSid);
    ok(str_contains($afterForm['body'],'پاسخ از فرم بدون جاوااسکریپت.'),'the fallback message is stored');

    $newPage=$request('GET','/dashboard/support/new',$ownerSid);
    ok($newPage['status']===200,'the new-ticket page answers 200');
    ok(str_contains($newPage['body'],'action="/tickets/create"'),'the form has its fallback action');
    ok(str_contains($newPage['body'],'name="request_key"'),'the form carries an idempotency key');
    $createForm=$request('POST','/tickets/create',$ownerSid,[
        'form'=>['csrf'=>$csrf,'request_key'=>'http-form-create-1','subject'=>'تیکت از فرم بدون اسکریپت','message'=>'این متن از فرم معمولی ارسال شده است.','category'=>'course','priority'=>'low'],
    ]);
    ok($createForm['status']===303,'the fallback create redirects',(string)$createForm['status']);
    ok((bool)preg_match('~/dashboard/support/t/NV-[A-F0-9]{12}$~',$createForm['location']),'it lands on the new conversation',$createForm['location']);
    ok((int)q('SELECT COUNT(*) FROM tickets WHERE user_id=?',[$owner])->fetchColumn()===2,'the fallback create stored the ticket');

    echo "pagination — the second page is a real page\n";
    $pageOne=$request('GET','/dashboard/support',$pagerSid);
    $pageTwo=$request('GET','/dashboard/support?page=2',$pagerSid);
    ok($pageOne['status']===200 && $pageTwo['status']===200,'both pages answer 200');
    ok(str_contains($pageOne['body'],'صفحهٔ '.fa(1).' از '.fa(2)),'the first page names its place');
    ok(str_contains($pageTwo['body'],'صفحهٔ '.fa(2).' از '.fa(2)),'the second page names its place');
    ok(str_contains($pageOne['body'],'<span>'.fa(24).'</span><small>تیکت ثبت‌شده</small>'),'the total counts every ticket');
    $firstIds=preg_match_all('~sup-id" dir="ltr">(NV-[A-F0-9]{12})~',$pageOne['body'],$m1);
    $secondIds=preg_match_all('~sup-id" dir="ltr">(NV-[A-F0-9]{12})~',$pageTwo['body'],$m2);
    ok($firstIds>0 && $secondIds>0,'both pages carry tickets');
    ok(count(array_intersect($m1[1],$m2[1]))===0,'no ticket appears on two pages');

    echo "filters — status and ordering apply server-side\n";
    $closedPage=$request('GET','/dashboard/support?status=closed',$pagerSid);
    ok(str_contains($closedPage['body'],'تیکتی با این وضعیت نیست'),'the closed filter returns the honest empty state');
    // The filter is checked against the status the row really has now: reading
    // the reply moved it once, and the fallback message moved it again.
    $currentStatus=(string)q('SELECT status FROM tickets WHERE public_id=?',[$publicId])->fetchColumn();
    $byStatus=$request('GET','/dashboard/support?status='.$currentStatus,$ownerSid);
    ok(str_contains($byStatus['body'],$publicId),'the status filter finds the ticket by its real state ('.$currentStatus.')');
    $otherStatus=$currentStatus==='closed' ? 'open' : 'closed';
    $wrongFilter=$request('GET','/dashboard/support?status='.$otherStatus,$ownerSid);
    ok(!str_contains($wrongFilter['body'],$publicId),'a ticket outside the filter is left out');

    echo "errors — unknown routes keep the documented shapes\n";
    $missing=$request('GET','/api/support/tickets/NV-000000000000',$ownerSid);
    ok($missing['status']===404,'an unknown ticket is 404',(string)$missing['status']);
    $badRoute=$request('GET','/api/support/nope',$ownerSid);
    ok($badRoute['status']===404,'an unknown support route is 404',(string)$badRoute['status']);
    $badPage=$request('GET','/dashboard/support/t/NV-000000000000',$ownerSid);
    ok($badPage['status']===404,'an unknown conversation page is 404',(string)$badPage['status']);

    echo "\nSUPPORT HTTP SUITE ".($fail===0?'PASSED':'FAILED')." — {$pass} passed, {$fail} failed\n";
} catch (Throwable $e) {
    echo '  FAIL suite crashed — '.$e->getMessage()."\n";
    $fail++;
} finally {
    $stop();
    exec('rm -rf '.escapeshellarg($work));
}
exit($fail===0 ? 0 : 1);
