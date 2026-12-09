<?php
declare(strict_types=1);

/*
 * End-to-end HTTP suite for community moderation (task 07).
 *
 * The real application runs on a loopback port with its own database, so every
 * request goes through public/index.php, the owner guard, the module's CSRF
 * check and the real services. The suite covers the member report flow, the
 * panel review workflow, warnings, temporary suspension and its automatic
 * expiry, the detection queue, the audit trail and the paths that must stay
 * closed.
 *
 *   APP_ROOT=/var/www/noventix php tools/tests/tests-community-moderation-http.php
 */

define('ROOT',getenv('APP_ROOT') ?: '/var/www/noventix');
$work=sys_get_temp_dir().'/nv-moderation-http-'.bin2hex(random_bytes(4));
$dbPath=getenv('MODERATION_HTTP_DB') ?: $work.'/db.sqlite';
$sessionDir=$work.'/sessions';
$port=(int)(getenv('MODERATION_HTTP_PORT') ?: (10250+random_int(0,250)));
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

putenv('DB_DSN=sqlite:'.$dbPath);
putenv('ADMIN_BOOTSTRAP_KEY='.$bootstrapKey);
require ROOT.'/src/app.php';

/* -------------------------------------------------------------------------
 * Fixture: three members, thirty posts, comments, one obviously abusive post,
 * one post with personal data, one spam post and one report-ready comment.
 * ---------------------------------------------------------------------- */
function utc_hours_ago(int $hours): string { return gmdate('Y-m-d H:i:s',time()-$hours*3600); }

q('INSERT INTO users(name,phone,role,created_at) VALUES (?,?,?,?)',['علی رضایی','09121110001','student',utc_hours_ago(400)]);
$ali=(int)db()->lastInsertId();
q('INSERT INTO users(name,phone,role,created_at) VALUES (?,?,?,?)',['سارا محمدی','09121110002','student',utc_hours_ago(300)]);
$sara=(int)db()->lastInsertId();
q('INSERT INTO users(name,phone,role,created_at) VALUES (?,?,?,?)',['ندا کریمی','09121110003','student',utc_hours_ago(200)]);
$neda=(int)db()->lastInsertId();

$postIds=[];
for ($i=1;$i<=30;$i++) {
    q("INSERT INTO community_posts(user_id,title,body,kind,category,status,created_at) VALUES (?,?,?,?,?,'published',?)",[
        $i%2===0 ? $ali : $sara,
        'پست شماره '.$i,
        'متن آموزشی و محترمانهٔ پست شماره '.$i.' دربارهٔ برنامه‌نویسی و یادگیری.',
        $i%5===0 ? 'question' : 'discussion',
        ['programming','ai','data','projects','questions','general'][$i%6],
        utc_hours_ago(200-$i*3),
    ]);
    $postIds[$i]=(int)db()->lastInsertId();
}
// The obviously abusive post and the spam post are authored by Ali, so a
// confirmed report can be traced back to a real member.
q("INSERT INTO community_posts(user_id,title,body,status,created_at) VALUES (?,?,?,'published',?)",[$ali,'پست توهین‌آمیز','این جمله توهین است: احمق و ابله و بی‌شعور.',utc_hours_ago(20)]);
$abusivePost=(int)db()->lastInsertId();
q("INSERT INTO community_posts(user_id,title,body,status,created_at) VALUES (?,?,?,'published',?)",[$ali,'پست تبلیغاتی','کلیک کنید و کد تخفیف ویژه بگیرید؛ فرصت محدود! t.me/spamchannel',utc_hours_ago(18)]);
$spamPost=(int)db()->lastInsertId();
q("INSERT INTO community_posts(user_id,title,body,status,created_at) VALUES (?,?,?,'published',?)",[$sara,'پست با عنوان <script>alert(1)</script>','متن سالم برای آزمون خروجی امن.',utc_hours_ago(16)]);
$xssPost=(int)db()->lastInsertId();

q('INSERT INTO community_replies(post_id,user_id,body,created_at) VALUES (?,?,?,?)',[$postIds[1],$neda,'شمارهٔ تماس من 09121234567 است؛ لطفاً تماس بگیرید.',utc_hours_ago(15)]);
$privacyComment=(int)db()->lastInsertId();
q('INSERT INTO community_replies(post_id,user_id,body,created_at) VALUES (?,?,?,?)',[$postIds[2],$neda,'نظر کاملاً سالم دربارهٔ تجربهٔ یادگیری.',utc_hours_ago(14)]);
$cleanComment=(int)db()->lastInsertId();

// Twenty-one extra reports on distinct posts, so the panel list has two pages.
for ($i=1;$i<=21;$i++) {
    q("INSERT INTO community_reports(content_type,content_id,post_id,reporter_id,author_id,reason,note,status,created_at) VALUES ('post',?,?,?,?,'irrelevant','',?,?)",[
        $postIds[$i],$postIds[$i],$neda,$i%2===0 ? $ali : $sara,'new',utc_hours_ago(10-$i%5),
    ]);
}

// Eight posts by Neda, all safe, so Sara can reach the hourly report limit
// without ever reporting her own content.
$ratePosts=[];
for ($i=1;$i<=8;$i++) {
    q("INSERT INTO community_posts(user_id,title,body,status,created_at) VALUES (?,?,?,'published',?)",[$neda,'پست محدودیت '.$i,'متن سالم برای آزمون محدودیت نرخ گزارش.',utc_hours_ago(5)]);
    $ratePosts[]=(int)db()->lastInsertId();
}

function session_file(string $dir,string $sid,array $data): void {
    ini_set('session.save_path',$dir);
    ini_set('session.use_cookies','0');
    ini_set('session.cache_limiter','');
    session_id($sid);
    @session_start();
    $_SESSION=$data;
    session_write_close();
}
$now=time();
$saraSid='modsara'.bin2hex(random_bytes(5));
session_file($sessionDir,$saraSid,['uid'=>$sara,'authenticated_at'=>$now,'last_seen'=>$now,'csrf'=>'sara-csrf']);
$aliSid='modali'.bin2hex(random_bytes(5));
session_file($sessionDir,$aliSid,['uid'=>$ali,'authenticated_at'=>$now,'last_seen'=>$now,'csrf'=>'ali-csrf']);
$guestSid='modguest'.bin2hex(random_bytes(5));
session_file($sessionDir,$guestSid,['csrf'=>'guest-csrf','authenticated_at'=>$now,'last_seen'=>$now]);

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
        CURLOPT_TIMEOUT=>20,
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

    /* ------------------------------------------------------------------
     * Owner session
     * --------------------------------------------------------------- */
    echo "access — the supervision module is owner-only\n";
    $jar=[];
    $gate=http_request('GET','/admin',$jar);
    absorb($jar,$gate);
    $created=http_request('POST','/admin/setup',$jar,[
        'csrf'=>csrf_from($gate['body']),'username'=>$username,'phone'=>$phone,'password'=>$password,
        'password_confirmation'=>$password,'bootstrap_key'=>$bootstrapKey,
    ]);
    absorb($jar,$created);
    ok($created['status']===303,'the owner is created and signed in',(string)$created['status']);
    $adminId=(int)q('SELECT id FROM admin_accounts LIMIT 1')->fetchColumn();

    $paths=['/admin/community/moderation','/admin/community/reports','/admin/community/moderation/queue','/admin/community/violations','/admin/community/suspended-users'];
    $anonymous=$jar; unset($anonymous['noventix_admin']);
    foreach ($paths as $path) {
        $response=http_request('GET',$path,$anonymous);
        ok($response['status']===303,'an anonymous request to '.$path.' is sent to the gate',(string)$response['status']);
        ok(!str_contains($response['body'],'adm-sidebar'),'no panel markup leaks for '.$path);
    }
    $studentJar=['PHPSESSID'=>$saraSid];
    foreach ($paths as $path) {
        $response=http_request('GET',$path,$studentJar);
        ok($response['status']===303,'a student session cannot open '.$path,(string)$response['status']);
    }
    $studentWrite=http_request('POST','/admin/community/reports/1/decide',$studentJar,['decision'=>'confirmed','reason'=>'تلاش غیرمجاز']);
    ok($studentWrite['status']===303,'a student session cannot decide a report',(string)$studentWrite['status']);
    ok((int)q("SELECT COUNT(*) FROM community_reports WHERE status='confirmed'")->fetchColumn()===0,'the refused student decision changed nothing');

    /* ------------------------------------------------------------------
     * Member reporting
     * --------------------------------------------------------------- */
    echo "reports — a member files a report against real content\n";
    $anonReport=http_request('POST','/community/report',['PHPSESSID'=>$guestSid],[
        'csrf'=>'guest-csrf','content_type'=>'post','content_id'=>$abusivePost,'post_id'=>$abusivePost,'reason'=>'abuse','note'=>'',
    ]);
    ok($anonReport['status']===303,'a signed-out report is sent to the login page',(string)$anonReport['status']);
    ok((int)q('SELECT COUNT(*) FROM community_reports WHERE content_id=?',[$abusivePost])->fetchColumn()===0,'the signed-out report stored nothing');

    $report=http_request('POST','/community/report',['PHPSESSID'=>$saraSid],[
        'csrf'=>'sara-csrf','content_type'=>'post','content_id'=>$abusivePost,'post_id'=>$abusivePost,'reason'=>'abuse','note'=>'توهین صریح در متن پست.',
    ]);
    ok($report['status']===303,'a signed-in member report is accepted',(string)$report['status']);
    $reportRow=q('SELECT id,status,reporter_id,author_id FROM community_reports WHERE content_type=? AND content_id=?',['post',$abusivePost])->fetch();
    ok((bool)$reportRow,'the report is stored');
    ok($reportRow && (string)$reportRow['status']==='new','the initial status is new');
    ok($reportRow && (int)$reportRow['reporter_id']===$sara,'the reporter is the signed-in member');
    ok($reportRow && (int)$reportRow['author_id']===$ali,'the content author is stored with the report');
    $firstReportId=(int)($reportRow['id'] ?? 0);
    $auditCreated=(int)q("SELECT COUNT(*) FROM admin_audit_log WHERE event='community.report.created' AND account_id IS NULL AND detail LIKE ?",['%"report_id":'.$firstReportId.'%'])->fetchColumn();
    ok($auditCreated===1,'filing a report writes an audit row');

    $duplicate=http_request('POST','/community/report',['PHPSESSID'=>$saraSid],[
        'csrf'=>'sara-csrf','content_type'=>'post','content_id'=>$abusivePost,'post_id'=>$abusivePost,'reason'=>'abuse','note'=>'',
    ]);
    ok($duplicate['status']===303,'a duplicate report is answered with a redirect',(string)$duplicate['status']);
    ok((int)q('SELECT COUNT(*) FROM community_reports WHERE content_type=? AND content_id=? AND reporter_id=?',['post',$abusivePost,$sara])->fetchColumn()===1,'a duplicate report does not create a second row');

    $own=http_request('POST','/community/report',['PHPSESSID'=>$aliSid],[
        'csrf'=>'ali-csrf','content_type'=>'post','content_id'=>$abusivePost,'post_id'=>$abusivePost,'reason'=>'abuse','note'=>'',
    ]);
    ok($own['status']===303,'reporting one\'s own content is refused',(string)$own['status']);
    ok((int)q('SELECT COUNT(*) FROM community_reports WHERE reporter_id=? AND content_id=?',[$ali,$abusivePost])->fetchColumn()===0,'the self-report stored nothing');

    $missing=http_request('POST','/community/report',['PHPSESSID'=>$saraSid],[
        'csrf'=>'sara-csrf','content_type'=>'post','content_id'=>999999,'post_id'=>999999,'reason'=>'spam','note'=>'',
    ]);
    ok($missing['status']===303,'reporting a missing post is refused',(string)$missing['status']);
    ok((int)q('SELECT COUNT(*) FROM community_reports WHERE content_id=999999')->fetchColumn()===0,'the missing-content report stored nothing');

    $badReason=http_request('POST','/community/report',['PHPSESSID'=>$saraSid],[
        'csrf'=>'sara-csrf','content_type'=>'post','content_id'=>$spamPost,'post_id'=>$spamPost,'reason'=>'made-up','note'=>'',
    ]);
    ok($badReason['status']===303,'an unknown reason is refused',(string)$badReason['status']);
    ok((int)q('SELECT COUNT(*) FROM community_reports WHERE reason=?',['made-up'])->fetchColumn()===0,'the unknown reason stored nothing');

    $commentReport=http_request('POST','/community/report',['PHPSESSID'=>$aliSid],[
        'csrf'=>'ali-csrf','content_type'=>'comment','content_id'=>$privacyComment,'post_id'=>$postIds[1],'reason'=>'privacy','note'=>'شمارهٔ تماس منتشر شده است.',
    ]);
    ok($commentReport['status']===303,'a comment can be reported',(string)$commentReport['status']);
    $commentReportRow=q('SELECT id,post_id,author_id FROM community_reports WHERE content_type=? AND content_id=?',['comment',$privacyComment])->fetch();
    ok($commentReportRow && (int)$commentReportRow['post_id']===$postIds[1],'a comment report is attached to its real post');
    ok($commentReportRow && (int)$commentReportRow['author_id']===$neda,'a comment report names the comment author');
    $commentReportId=(int)($commentReportRow['id'] ?? 0);

    // Rate limit: five more reports in the hour reach the cap of six.
    foreach ($ratePosts as $ratePost) {
        http_request('POST','/community/report',['PHPSESSID'=>$saraSid],[
            'csrf'=>'sara-csrf','content_type'=>'post','content_id'=>$ratePost,'post_id'=>$ratePost,'reason'=>'other','note'=>'',
        ]);
    }
    $rateCount=(int)q("SELECT COUNT(*) FROM community_reports WHERE reporter_id=? AND created_at>=?",[$sara,gmdate('Y-m-d H:i:s',time()-3600)])->fetchColumn();
    ok($rateCount===6,'the hourly report limit stops the seventh report',(string)$rateCount);

    $publicPost=http_request('GET','/community/post/'.$abusivePost,['PHPSESSID'=>$guestSid]);
    ok($publicPost['status']===200,'the reported post still has a public page',(string)$publicPost['status']);
    ok(!str_contains($publicPost['body'],'سارا محمدی'),'the reporter identity is not shown on the public post');
    ok(!str_contains($publicPost['body'],'گزارش‌دهنده'),'no reporter label leaks publicly');

    /* ------------------------------------------------------------------
     * Panel review
     * --------------------------------------------------------------- */
    echo "panel — the owner reviews and decides a report\n";
    $dashboard=http_request('GET','/admin/community/moderation',$jar);
    ok($dashboard['status']===200,'the supervision dashboard answers 200',(string)$dashboard['status']);
    ok(str_contains($dashboard['body'],'داشبورد نظارت بر انجمن'),'the dashboard names itself');
    ok(str_contains($dashboard['body'],'گزارش‌های بررسی‌نشده'),'the unread-reports card exists');
    ok(str_contains($dashboard['body'],'کاربران با تعلیق فعال'),'the suspended card exists');
    ok(str_contains($dashboard['body'],'data-adm-chart'),'the dashboard renders real charts');
    ok(str_contains($dashboard['body'],'aria-current="page"'),'the supervision menu item is active');
    ok(!preg_match('~<[^>]+\sstyle="~',$dashboard['body']),'the dashboard has no inline style');

    $list=http_request('GET','/admin/community/reports',$jar);
    ok($list['status']===200,'the reports list answers 200',(string)$list['status']);
    ok(str_contains($list['body'],'گزارش‌های کاربران'),'the list names itself');
    ok(str_contains($list['body'],'صفحهٔ ۱ از ۲'),'the list is paginated');
    ok(str_contains($list['body'],'data-adm-live-form'),'the report filters apply without a reload');
    $page2=http_request('GET','/admin/community/reports?page=2',$jar);
    ok(str_contains($page2['body'],'صفحهٔ ۲ از ۲'),'the second report page is reachable');

    $filtered=http_request('GET','/admin/community/reports?type=comment',$jar);
    ok(str_contains($filtered['body'],'#'.$commentReportId),'the comment filter finds the comment report');
    ok(!str_contains($filtered['body'],'#'.$firstReportId.'<'),'the comment filter drops post reports');

    $reasonFilter=http_request('GET','/admin/community/reports?reason=privacy',$jar);
    ok(str_contains($reasonFilter['body'],'انتشار اطلاعات شخصی'),'the reason filter is applied');
    $authorFilter=http_request('GET','/admin/community/reports?author='.$neda,$jar);
    ok(str_contains($authorFilter['body'],'#'.$commentReportId),'the author filter finds reports about that author');
    $search=http_request('GET','/admin/community/reports?q='.rawurlencode('توهین صریح'),$jar);
    ok(str_contains($search['body'],'#'.$firstReportId),'the note search finds the report');

    $detail=http_request('GET','/admin/community/reports/'.$firstReportId,$jar);
    ok($detail['status']===200,'the report page answers 200',(string)$detail['status']);
    ok(str_contains($detail['body'],'محتوای گزارش‌شده'),'the report page shows the reported content');
    ok(str_contains($detail['body'],'احمق'),'the reported text is visible to the owner');
    ok(str_contains($detail['body'],'سارا محمدی'),'the owner sees the reporter');
    ok(str_contains($detail['body'],'علی رضایی'),'the owner sees the content author');
    ok(str_contains($detail['body'],'توهین و ناسزا'),'the reason is shown');
    ok(str_contains($detail['body'],'قانون مرتبط'),'the linked community rule is shown');

    $csrf=csrf_from($detail['body']);
    ok($csrf!=='','the review page carries a CSRF token');
    $noToken=http_request('POST','/admin/community/reports/'.$firstReportId.'/decide',$jar,['decision'=>'confirmed','reason'=>'بدون توکن']);
    ok($noToken['status']===419,'a decision without a CSRF token is refused',(string)$noToken['status']);
    $noReason=http_request('POST','/admin/community/reports/'.$firstReportId.'/decide',$jar,['csrf'=>$csrf,'decision'=>'confirmed','reason'=>'']);
    ok($noReason['status']===303,'a decision without a reason is refused',(string)$noReason['status']);
    ok((string)q('SELECT status FROM community_reports WHERE id=?',[$firstReportId])->fetchColumn()==='new','the refused decision left the report new');

    $reviewing=http_request('POST','/admin/community/reports/'.$firstReportId.'/decide',$jar,['csrf'=>$csrf,'decision'=>'reviewing','reason'=>'نیاز به بررسی متن کامل پست.']);
    ok($reviewing['status']===303,'a keep-reviewing decision is accepted',(string)$reviewing['status']);
    ok((string)q('SELECT status FROM community_reports WHERE id=?',[$firstReportId])->fetchColumn()==='reviewing','the report moves to reviewing');
    ok((int)q('SELECT COUNT(*) FROM community_violations WHERE report_id=?',[$firstReportId])->fetchColumn()===0,'a reviewing decision records no violation');

    $confirmed=http_request('POST','/admin/community/reports/'.$firstReportId.'/decide',$jar,['csrf'=>$csrf,'decision'=>'confirmed','reason'=>'توهین صریح تأیید شد.']);
    ok($confirmed['status']===303,'a confirm decision is accepted',(string)$confirmed['status']);
    ok((string)q('SELECT status FROM community_reports WHERE id=?',[$firstReportId])->fetchColumn()==='confirmed','the report is confirmed');
    ok((string)q('SELECT decision_reason FROM community_reports WHERE id=?',[$firstReportId])->fetchColumn()==='توهین صریح تأیید شد.','the decision reason is stored');
    ok((int)q('SELECT decided_by FROM community_reports WHERE id=?',[$firstReportId])->fetchColumn()===$adminId,'the deciding owner is stored');
    $violation=q('SELECT id,user_id,category,source FROM community_violations WHERE report_id=?',[$firstReportId])->fetch();
    ok((bool)$violation,'confirming the report records a violation');
    ok($violation && (int)$violation['user_id']===$ali,'the violation belongs to the content author');
    ok($violation && (string)$violation['source']==='report','the violation names the report as its source');
    $violationId=(int)($violation['id'] ?? 0);

    $closedAgain=http_request('POST','/admin/community/reports/'.$firstReportId.'/decide',$jar,['csrf'=>$csrf,'decision'=>'rejected','reason'=>'تلاش برای تغییر تصمیم.']);
    ok($closedAgain['status']===303,'a closed report cannot be decided again',(string)$closedAgain['status']);
    ok((string)q('SELECT status FROM community_reports WHERE id=?',[$firstReportId])->fetchColumn()==='confirmed','the confirmed status is not overwritten');

    $rejectDetail=http_request('GET','/admin/community/reports/'.$commentReportId,$jar);
    $rejectCsrf=csrf_from($rejectDetail['body']);
    $rejected=http_request('POST','/admin/community/reports/'.$commentReportId.'/decide',$jar,['csrf'=>$rejectCsrf,'decision'=>'rejected','reason'=>'شماره متعلق به خود کاربر و با رضایت منتشر شده است.']);
    ok($rejected['status']===303,'a reject decision is accepted',(string)$rejected['status']);
    ok((string)q('SELECT status FROM community_reports WHERE id=?',[$commentReportId])->fetchColumn()==='rejected','the report is rejected');
    ok((int)q('SELECT COUNT(*) FROM community_violations WHERE report_id=?',[$commentReportId])->fetchColumn()===0,'a rejected report records no violation');

    /* ------------------------------------------------------------------
     * Warnings, suspension and lifting
     * --------------------------------------------------------------- */
    echo "enforcement — warning, temporary suspension, automatic expiry\n";
    $warn=http_request('POST','/admin/community/reports/'.$firstReportId.'/warn',$jar,[
        'csrf'=>$csrf,'category'=>'abuse','reason'=>'لحن این پست توهین‌آمیز است؛ لطفاً قوانین انجمن را رعایت کنید.',
    ]);
    ok($warn['status']===303,'a warning is accepted',(string)$warn['status']);
    $warning=q('SELECT id,user_id,category,reason,issued_by,read_at FROM community_warnings WHERE user_id=? ORDER BY id DESC LIMIT 1',[$ali])->fetch();
    ok((bool)$warning,'the warning is stored');
    ok($warning && (int)$warning['issued_by']===$adminId,'the warning names the issuing owner');
    ok($warning && $warning['read_at']===null,'a new warning is unread');
    $warningId=(int)($warning['id'] ?? 0);

    $suspend=http_request('POST','/admin/community/reports/'.$firstReportId.'/suspend',$jar,[
        'csrf'=>$csrf,'category'=>'abuse','reason'=>'توهین مکرر به اعضای انجمن.','days'=>'3','note'=>'یادداشت داخلی.',
    ]);
    ok($suspend['status']===303,'a temporary suspension is accepted',(string)$suspend['status']);
    $suspended=q('SELECT status,suspended_until,suspended_reason FROM users WHERE id=?',[$ali])->fetch();
    ok($suspended && (string)$suspended['status']==='suspended','the account status becomes suspended');
    ok($suspended && $suspended['suspended_until']!==null,'a temporary suspension has an end date');
    $suspension=q('SELECT id,user_id,ends_at,lifted_at,reason FROM community_suspensions WHERE user_id=? ORDER BY id DESC LIMIT 1',[$ali])->fetch();
    ok((bool)$suspension,'the suspension history row is stored');
    ok($suspension && (int)$suspension['user_id']===$ali,'the history row names the member');
    ok($suspension && $suspension['lifted_at']===null,'the new suspension is active');
    $suspensionId=(int)($suspension['id'] ?? 0);
    ok((int)q('SELECT COUNT(*) FROM admin_audit_log WHERE event=?',['community.suspension.started'])->fetchColumn()>=1,'starting a suspension is audited');

    $suspendedPage=http_request('GET','/admin/community/suspended-users',$jar);
    ok($suspendedPage['status']===200,'the suspended-users page answers 200',(string)$suspendedPage['status']);
    ok(str_contains($suspendedPage['body'],'علی رضایی'),'the suspended member is listed');
    ok(str_contains($suspendedPage['body'],'تعلیق فعال'),'the active state is shown');
    $suspensionDetail=http_request('GET','/admin/community/suspended-users/'.$suspensionId,$jar);
    ok($suspensionDetail['status']===200,'the suspension detail page answers 200',(string)$suspensionDetail['status']);
    ok(str_contains($suspensionDetail['body'],'رفع تعلیق'),'the lift control is present');

    $suspendedJar=['PHPSESSID'=>$aliSid];
    $memberDashboard=http_request('GET','/dashboard',$suspendedJar);
    ok($memberDashboard['status']===200,'a temporarily suspended member can still open the dashboard',(string)$memberDashboard['status']);
    ok(str_contains($memberDashboard['body'],'حساب شما تعلیق شده است'),'the member sees their suspension notice');
    $noticePage=http_request('GET','/community/notices',$suspendedJar);
    ok($noticePage['status']===200,'the member notices page answers 200',(string)$noticePage['status']);
    ok(str_contains($noticePage['body'],'توهین مکرر'),'the notice page shows the public reason');
    ok(str_contains($noticePage['body'],'لحن این پست توهین‌آمیز'),'the notice page shows the warning text');

    $blockedPost=http_request('POST','/community/create',$suspendedJar,[
        'csrf'=>'ali-csrf','title'=>'پست جدید در تعلیق','body'=>'این متن نباید منتشر شود.','kind'=>'discussion','category'=>'general',
    ]);
    ok($blockedPost['status']===303,'a suspended member cannot publish',(string)$blockedPost['status']);
    ok((int)q("SELECT COUNT(*) FROM community_posts WHERE title='پست جدید در تعلیق'")->fetchColumn()===0,'the blocked post was not stored');

    $blockedComment=http_request('POST','/community/comment-add',$suspendedJar,[
        'csrf'=>'ali-csrf','post_id'=>$postIds[2],'parent_id'=>'','body'=>'این نظر نباید ثبت شود.',
    ]);
    ok($blockedComment['status']===303,'a suspended member cannot comment',(string)$blockedComment['status']);
    ok((int)q("SELECT COUNT(*) FROM community_replies WHERE body='این نظر نباید ثبت شود.'")->fetchColumn()===0,'the blocked comment was not stored');

    $blockedFollow=http_request('POST','/community/follow',$suspendedJar,['csrf'=>'ali-csrf','user_id'=>$sara,'active'=>'1']);
    ok($blockedFollow['status']===303,'a suspended member cannot follow',(string)$blockedFollow['status']);
    ok((int)q('SELECT COUNT(*) FROM user_follows WHERE follower_id=?',[$ali])->fetchColumn()===0,'the blocked follow stored nothing');

    $blockedLike=http_request('POST','/community/react',$suspendedJar,['csrf'=>'ali-csrf','post_id'=>$postIds[2],'kind'=>'like','active'=>'1']);
    ok($blockedLike['status']===303,'a suspended member cannot like',(string)$blockedLike['status']);
    ok((int)q('SELECT COUNT(*) FROM post_reactions WHERE user_id=?',[$ali])->fetchColumn()===0,'the blocked like stored nothing');

    // The member can still read, and their previous content is untouched.
    $stillThere=http_request('GET','/community/post/'.$abusivePost,['PHPSESSID'=>$guestSid]);
    ok(str_contains($stillThere['body'],'پست توهین‌آمیز'),'the suspended member\'s existing content is not deleted');
    $profile=http_request('GET','/member/'.$ali,['PHPSESSID'=>$guestSid]);
    ok($profile['status']===200,'the suspended member\'s profile still answers',(string)$profile['status']);

    $liftDetail=http_request('GET','/admin/community/suspended-users/'.$suspensionId,$jar);
    $liftCsrf=csrf_from($liftDetail['body']);
    $lift=http_request('POST','/admin/community/suspended-users/'.$suspensionId.'/lift',$jar,['csrf'=>$liftCsrf,'reason'=>'تعهد به رعایت قوانین و پایان بررسی.']);
    ok($lift['status']===303,'lifting the suspension is accepted',(string)$lift['status']);
    $lifted=q('SELECT status,suspended_until FROM users WHERE id=?',[$ali])->fetch();
    ok($lifted && (string)$lifted['status']==='active','the account returns to active');
    ok($lifted && $lifted['suspended_until']===null,'the end date is cleared');
    $history=q('SELECT lifted_at,lift_reason FROM community_suspensions WHERE id=?',[$suspensionId])->fetch();
    ok($history && $history['lifted_at']!==null,'the history keeps the lift time');
    ok($history && (string)$history['lift_reason']==='تعهد به رعایت قوانین و پایان بررسی.','the history keeps the lift reason');
    ok((int)q('SELECT COUNT(*) FROM community_violations WHERE user_id=?',[$ali])->fetchColumn()>=1,'lifting does not erase the violation history');

    $afterLift=http_request('POST','/community/comment-add',['PHPSESSID'=>$aliSid],[
        'csrf'=>'ali-csrf','post_id'=>$postIds[2],'parent_id'=>'','body'=>'بازگشت به گفت‌وگو پس از رفع تعلیق.',
    ]);
    ok($afterLift['status']===303,'the lifted member can comment again',(string)$afterLift['status']);
    ok((int)q("SELECT COUNT(*) FROM community_replies WHERE body='بازگشت به گفت‌وگو پس از رفع تعلیق.'")->fetchColumn()===1,'the lifted comment is stored');

    // Automatic expiry: a dated suspension that has already ended is active in
    // the database until the next panel read, and then returns to active.
    $pastStart=gmdate('Y-m-d H:i:s',time()-3*86400);
    $pastEnd=gmdate('Y-m-d H:i:s',time()-3600);
    q("UPDATE users SET status='suspended',suspended_at=?,suspended_reason=?,suspended_until=? WHERE id=?",[$pastStart,'تعلیق منقضی‌شده',$pastEnd,$neda]);
    q('INSERT INTO community_suspensions(user_id,category,reason,starts_at,ends_at,created_by,created_at) VALUES (?,?,?,?,?,?,?)',[$neda,'spam','تعلیق منقضی‌شده',$pastStart,$pastEnd,$adminId,$pastStart]);
    $expiredSuspensionId=(int)db()->lastInsertId();
    http_request('GET','/admin/community/moderation',$jar);
    $expired=q('SELECT status,suspended_until FROM users WHERE id=?',[$neda])->fetch();
    ok($expired && (string)$expired['status']==='active','an expired suspension returns the account to active on read');
    ok((int)q("SELECT COUNT(*) FROM admin_audit_log WHERE event='community.suspension.expired' AND detail LIKE ?",['%"user_id":'.$neda.'%'])->fetchColumn()===1,'the automatic expiry is audited once');
    ok((int)q('SELECT COUNT(*) FROM community_suspensions WHERE id=? AND lifted_at IS NULL',[$expiredSuspensionId])->fetchColumn()===1,'the expired history row is kept');

    /* ------------------------------------------------------------------
     * Detection queue
     * --------------------------------------------------------------- */
    echo "detection — rules queue content, a human decides\n";
    $scan=http_request('POST','/admin/community/moderation/queue/scan',$jar,['csrf'=>$csrf]);
    ok($scan['status']===303,'the scan action is accepted',(string)$scan['status']);
    $abuseFlag=q('SELECT id,category,matches,state FROM community_moderation_flags WHERE content_type=? AND content_id=?',['post',$abusivePost])->fetch();
    ok((bool)$abuseFlag,'the abusive post is queued');
    ok($abuseFlag && (string)$abuseFlag['category']==='abuse','the abuse rule is the strongest category');
    ok($abuseFlag && str_contains((string)$abuseFlag['matches'],'insult_common'),'the matched rule key is stored');
    $spamFlag=q('SELECT id,category FROM community_moderation_flags WHERE content_type=? AND content_id=?',['post',$spamPost])->fetch();
    ok($spamFlag && (string)$spamFlag['category']==='spam','the spam post is queued as spam');
    $privacyFlag=q('SELECT id,category FROM community_moderation_flags WHERE content_type=? AND content_id=?',['comment',$privacyComment])->fetch();
    ok($privacyFlag && (string)$privacyFlag['category']==='privacy','the phone number queues the comment as privacy');
    $cleanFlag=(int)q('SELECT COUNT(*) FROM community_moderation_flags WHERE content_type=? AND content_id=?',['comment',$cleanComment])->fetchColumn();
    ok($cleanFlag===0,'a clean comment is not queued');
    $xssFlag=(int)q('SELECT COUNT(*) FROM community_moderation_flags WHERE content_type=? AND content_id=?',['post',$xssPost])->fetchColumn();
    ok($xssFlag===0,'a respectful post with a code tag is not queued');
    $abusePostStatus=(string)q('SELECT status FROM community_posts WHERE id=?',[$abusivePost])->fetchColumn();
    ok($abusePostStatus==='published','detection never hides content by itself');

    $queue=http_request('GET','/admin/community/moderation/queue',$jar);
    ok($queue['status']===200,'the queue page answers 200',(string)$queue['status']);
    ok(str_contains($queue['body'],'محتوای مشکوک'),'the queue names itself');
    ok(str_contains($queue['body'],'توهین صریح'),'the queue shows the matched rule in Persian');
    ok(str_contains($queue['body'],'rules-v1'),'the queue shows the detection method version');
    ok(str_contains($queue['body'],'بررسی محتوای تازه'),'the bounded scan control is present');

    $flagId=(int)($abuseFlag['id'] ?? 0);
    $flagDecide=http_request('POST','/admin/community/moderation/queue/'.$flagId.'/decide',$jar,['csrf'=>$csrf,'decision'=>'confirmed','note'=>'متن توهین‌آمیز است.']);
    ok($flagDecide['status']===303,'a flag can be confirmed',(string)$flagDecide['status']);
    ok((string)q('SELECT state FROM community_moderation_flags WHERE id=?',[$flagId])->fetchColumn()==='confirmed','the flag state becomes confirmed');
    ok((int)q('SELECT COUNT(*) FROM community_violations WHERE flag_id=?',[$flagId])->fetchColumn()===1,'confirming a flag records a violation');
    $flagTwice=http_request('POST','/admin/community/moderation/queue/'.$flagId.'/decide',$jar,['csrf'=>$csrf,'decision'=>'cleared','note'=>'']);
    ok($flagTwice['status']===303,'a reviewed flag cannot be decided again',(string)$flagTwice['status']);
    ok((string)q('SELECT state FROM community_moderation_flags WHERE id=?',[$flagId])->fetchColumn()==='confirmed','the reviewed state is not overwritten');
    $spamFlagId=(int)($spamFlag['id'] ?? 0);
    http_request('POST','/admin/community/moderation/queue/'.$spamFlagId.'/decide',$jar,['csrf'=>$csrf,'decision'=>'cleared','note'=>'تبلیغ نیست؛ معرفی منبع.']);
    ok((string)q('SELECT state FROM community_moderation_flags WHERE id=?',[$spamFlagId])->fetchColumn()==='cleared','a flag can be cleared');
    ok((int)q('SELECT COUNT(*) FROM community_violations WHERE flag_id=?',[$spamFlagId])->fetchColumn()===0,'clearing a flag records no violation');

    $violationsPage=http_request('GET','/admin/community/violations',$jar);
    ok($violationsPage['status']===200,'the violations page answers 200',(string)$violationsPage['status']);
    ok(str_contains($violationsPage['body'],'علی رضایی'),'the violation lists the member');
    ok(str_contains($violationsPage['body'],'توهین و ناسزا'),'the violation shows its category');
    ok(str_contains($violationsPage['body'],'گزارش کاربر'),'the violation shows its source');

    /* ------------------------------------------------------------------
     * User history, notices and notifications
     * --------------------------------------------------------------- */
    echo "history — the user page carries the moderation record\n";
    $userPage=http_request('GET','/admin/users/'.$ali,$jar);
    ok($userPage['status']===200,'the user page answers 200',(string)$userPage['status']);
    ok(str_contains($userPage['body'],'سوابق نظارت انجمن'),'the moderation history section exists');
    ok(str_contains($userPage['body'],'گزارش‌های تأییدشده'),'the confirmed-report count exists');
    ok(str_contains($userPage['body'],'اخطارها'),'the warning list exists');
    ok(str_contains($userPage['body'],'تعلیق موقت انجمن'),'the temporary suspension control exists');
    ok(str_contains($userPage['body'],'ارسال اخطار'),'the warning control exists');

    $notices=http_request('GET','/community/notices',['PHPSESSID'=>$aliSid]);
    ok(str_contains($notices['body'],'اعلان‌های مدیریتی'),'the member notices page names itself');
    ok(str_contains($notices['body'],'رفع‌شده'),'the lifted suspension state is shown');
    ok(!str_contains($notices['body'],'یادداشت داخلی'),'the internal note is never shown to the member');

    $feed=http_request('GET','/dashboard',['PHPSESSID'=>$aliSid]);
    ok($feed['status']===200,'the notification centre answers 200',(string)$feed['status']);
    ok(str_contains($feed['body'],'اخطار مدیریت انجمن'),'the warning reaches the notification centre');
    ok(str_contains($feed['body'],'تعلیق حساب شما'),'the suspension reaches the notification centre');

    $markRead=http_request('POST','/notifications/read',['PHPSESSID'=>$aliSid],['csrf'=>'ali-csrf','kind'=>'warning','id'=>$warningId]);
    ok($markRead['status']===200,'a warning notification can be marked read',(string)$markRead['status']);
    ok(str_contains($markRead['body'],'"marked":1'),'the warning was marked read');
    ok(q('SELECT read_at FROM community_warnings WHERE id=?',[$warningId])->fetchColumn()!==null,'the warning read state is stored');
    $markAgain=http_request('POST','/notifications/read',['PHPSESSID'=>$saraSid],['csrf'=>'sara-csrf','kind'=>'warning','id'=>$warningId]);
    ok($markAgain['status']===200,'another member cannot mark someone else\'s warning',(string)$markAgain['status']);
    ok(str_contains($markAgain['body'],'"marked":0'),'a foreign warning id marks nothing');

    /* ------------------------------------------------------------------
     * Rules, XSS and audit
     * --------------------------------------------------------------- */
    echo "rules and safety\n";
    $rules=http_request('GET','/community/rules',['PHPSESSID'=>$guestSid]);
    ok($rules['status']===200,'the public rules page answers 200',(string)$rules['status']);
    ok(substr_count($rules['body'],'class="cp-rule"')===8,'the page shows the eight official rules');
    ok(str_contains($rules['body'],'احترام به سایر اعضا الزامی است.'),'the first rule is the official text');

    $xssReport=http_request('POST','/community/report',['PHPSESSID'=>$aliSid],[
        'csrf'=>'ali-csrf','content_type'=>'post','content_id'=>$xssPost,'post_id'=>$xssPost,'reason'=>'misleading','note'=>'',
    ]);
    ok($xssReport['status']===303,'the XSS-titled post can be reported',(string)$xssReport['status']);
    $xssReportId=(int)q('SELECT id FROM community_reports WHERE content_type=? AND content_id=?',['post',$xssPost])->fetchColumn();
    $xssDetail=http_request('GET','/admin/community/reports/'.$xssReportId,$jar);
    ok($xssDetail['status']===200,'the XSS report page answers 200',(string)$xssDetail['status']);
    ok(!str_contains($xssDetail['body'],'<script>alert(1)</script>'),'the report page escapes the title');
    ok(str_contains($xssDetail['body'],'&lt;script&gt;alert(1)&lt;/script&gt;'),'the escaped title is shown as text');

    $events=q("SELECT event,detail FROM admin_audit_log WHERE event LIKE 'community.%'")->fetchAll();
    ok(count($events)>=8,'the moderation workflow writes audit rows',(string)count($events));
    $leak=false;
    foreach ($events as $event) {
        if (preg_match('~password|token|secret|csrf~i',(string)$event['detail'])) $leak=true;
    }
    ok(!$leak,'no audit detail contains a password, token or secret');
    ok((int)q("SELECT COUNT(*) FROM admin_audit_log WHERE event='community.report.rejected'")->fetchColumn()===1,'the rejection is audited');
    ok((int)q("SELECT COUNT(*) FROM admin_audit_log WHERE event='community.warning.issued'")->fetchColumn()===1,'the warning is audited');
    ok((int)q("SELECT COUNT(*) FROM admin_audit_log WHERE event='community.suspension.lifted'")->fetchColumn()===1,'the lift is audited');

    /* ------------------------------------------------------------------
     * Public regression
     * --------------------------------------------------------------- */
    echo "regression — the community still works for everyone else\n";
    foreach (['/','/community','/community/feed','/community/post/'.$postIds[2],'/community/rules'] as $path) {
        $response=http_request('GET',$path,['PHPSESSID'=>$guestSid]);
        ok($response['status']===200,'the public page '.$path.' still answers 200',(string)$response['status']);
    }
    $cleanCommentPost=http_request('POST','/community/comment-add',['PHPSESSID'=>$saraSid],[
        'csrf'=>'sara-csrf','post_id'=>$postIds[3],'parent_id'=>'','body'=>'یک نظر سالم برای آزمون رگرسیون.',
    ]);
    ok($cleanCommentPost['status']===303,'a normal member can still comment',(string)$cleanCommentPost['status']);
    ok((int)q("SELECT COUNT(*) FROM community_replies WHERE body='یک نظر سالم برای آزمون رگرسیون.'")->fetchColumn()===1,'the normal comment is stored');
    $normalFollow=http_request('POST','/community/follow',['PHPSESSID'=>$saraSid],['csrf'=>'sara-csrf','user_id'=>$neda,'active'=>'1']);
    ok($normalFollow['status']===303,'a normal member can still follow',(string)$normalFollow['status']);
    $normalLike=http_request('POST','/community/react',['PHPSESSID'=>$saraSid],['csrf'=>'sara-csrf','post_id'=>$postIds[3],'kind'=>'like','active'=>'1']);
    ok($normalLike['status']===303,'a normal member can still like',(string)$normalLike['status']);

    $logText=(string)@file_get_contents($log);
    ok(!preg_match('~PHP (Warning|Notice|Fatal|Deprecated)~',$logText),'the server log holds no PHP warning');

} catch (Throwable $e) {
    echo 'FAIL harness — '.$e->getMessage()."\n";
    $fail++;
}

echo "\n".($fail===0 ? 'ALL PASSED' : 'FAILURES')." — $pass passed, $fail failed\n";
exit($fail===0 ? 0 : 1);
