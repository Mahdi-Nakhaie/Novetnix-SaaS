<?php
declare(strict_types=1);

/*
 * End-to-end HTTP suite for the whole community epic (task 08).
 *
 * The real application runs on a loopback port with its own database and
 * sessions, so every step goes through public/index.php, the real guards, the
 * real services and the real views. The suite walks the twelve end-to-end
 * scenarios the task defines, then the feed ranking, the security checks and
 * the integration points that tie the modules together.
 *
 *   APP_ROOT=/var/www/noventix php tools/tests/tests-community-e2e-http.php
 */

define('ROOT',getenv('APP_ROOT') ?: '/var/www/noventix');
$work=sys_get_temp_dir().'/nv-community-e2e-'.bin2hex(random_bytes(4));
$dbPath=getenv('COMMUNITY_E2E_DB') ?: $work.'/db.sqlite';
$sessionDir=$work.'/sessions';
$port=(int)(getenv('COMMUNITY_E2E_PORT') ?: (10450+random_int(0,250)));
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
$username='e2e.owner';
$phone='09129876543';
$password='Noventix2026!';

$pass=0; $fail=0;
function ok(bool $condition,string $label,mixed $detail=''): void {
    global $pass,$fail;
    $detail=(string)$detail;
    if ($condition) { $pass++; echo "  ok  $label\n"; }
    else { $fail++; echo "  FAIL $label".($detail!==''?' — '.$detail:'')."\n"; }
}
function scenario(string $number,string $title): void { echo "\n### سناریو $number — $title\n"; }

putenv('DB_DSN=sqlite:'.$dbPath);
putenv('ADMIN_BOOTSTRAP_KEY='.$bootstrapKey);
require ROOT.'/src/app.php';

/* -------------------------------------------------------------------------
 * Fixture: three members and a body of posts that the flows then act on.
 * ---------------------------------------------------------------------- */
function utc_hours_ago(int $hours): string { return gmdate('Y-m-d H:i:s',time()-$hours*3600); }

function add_member(string $name,string $phone): int {
    q("INSERT INTO users(name,phone,role,phone_verified_at,created_at) VALUES (?,?,'student',?,?)",[$name,$phone,utc_hours_ago(500),utc_hours_ago(500)]);
    return (int)db()->lastInsertId();
}
$ali=add_member('علی رضایی','09121110001');
$sara=add_member('سارا محمدی','09121110002');
$neda=add_member('ندا کریمی','09121110003');

// Fourteen safe posts, alternating authors, newest first, so the latest tab
// has two pages and every later scenario has a real post to act on.
$postIds=[];
for ($i=1;$i<=14;$i++) {
    q("INSERT INTO community_posts(user_id,title,body,kind,category,status,created_at) VALUES (?,?,?,?,?,'published',?)",[
        $i%2===0 ? $ali : $sara,
        'پست آموزشی شمارهٔ '.$i,
        'این متن آموزشی دربارهٔ برنامه‌نویسی و مسیر یادگیری است؛ پست شمارهٔ '.$i.' برای آزمون جریان کامل.',
        $i%5===0 ? 'question' : 'discussion',
        ['programming','ai','data','projects','questions','general'][$i%6],
        utc_hours_ago(100-$i*2),
    ]);
    $postIds[$i]=(int)db()->lastInsertId();
}
// A hidden post and a removed post: neither may reach any public surface.
q("INSERT INTO community_posts(user_id,title,body,status,created_at) VALUES (?,?,?,'hidden',?)",[$ali,'پست مخفی‌شدهٔ مدیریتی','این متن نباید در هیچ فید عمومی دیده شود.',utc_hours_ago(30)]);
$hiddenPost=(int)db()->lastInsertId();
q("INSERT INTO community_posts(user_id,title,body,status,deleted_at,created_at) VALUES (?,?,?,'published',?,?)",[$sara,'پست حذف‌شده','این متن هم نباید در فید دیده شود.',utc_hours_ago(29),utc_hours_ago(29)]);
$deletedPost=(int)db()->lastInsertId();
// A post whose title tries to inject a script, to prove the output is escaped.
q("INSERT INTO community_posts(user_id,title,body,status,created_at) VALUES (?,?,?,'published',?)",[$sara,'عنوان <script>alert(1)</script>','متن سالم برای آزمون خروجی امن.',utc_hours_ago(28)]);
$xssPost=(int)db()->lastInsertId();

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
$aliSid='e2eali'.bin2hex(random_bytes(5));
session_file($sessionDir,$aliSid,['uid'=>$ali,'authenticated_at'=>$now,'last_seen'=>$now,'csrf'=>'ali-csrf']);
$saraSid='e2esara'.bin2hex(random_bytes(5));
session_file($sessionDir,$saraSid,['uid'=>$sara,'authenticated_at'=>$now,'last_seen'=>$now,'csrf'=>'sara-csrf']);
$nedaSid='e2eneda'.bin2hex(random_bytes(5));
session_file($sessionDir,$nedaSid,['uid'=>$neda,'authenticated_at'=>$now,'last_seen'=>$now,'csrf'=>'neda-csrf']);
$guestSid='e2eguest'.bin2hex(random_bytes(5));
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
/** The post ids a feed page rendered, in order. */
function feed_ids(string $html): array {
    preg_match_all('~id="post-([0-9]+)"~',$html,$m);
    return array_map('intval',$m[1]);
}
function feed_cursor(string $html): string {
    return preg_match('~data-cursor="([^"]*)"~',$html,$m) ? $m[1] : '';
}

try {
    $ready=false;
    for ($i=0;$i<100;$i++) {
        $probe=@file_get_contents($origin.'/',false,stream_context_create(['http'=>['timeout'=>1]]));
        if ($probe!==false) { $ready=true; break; }
        usleep(75000);
    }
    if (!$ready) throw new RuntimeException('the test server did not start: '.substr((string)@file_get_contents($log),0,500));

    $jar=[];                       // the owner's panel cookie jar
    $gate=http_request('GET','/admin',$jar);
    absorb($jar,$gate);
    $created=http_request('POST','/admin/setup',$jar,[
        'csrf'=>csrf_from($gate['body']),'username'=>$username,'phone'=>$phone,'password'=>$password,
        'password_confirmation'=>$password,'bootstrap_key'=>$bootstrapKey,
    ]);
    absorb($jar,$created);
    ok($created['status']===303,'حساب Owner ساخته شد و وارد شد',(string)$created['status']);
    $ownerId=(int)q('SELECT id FROM admin_accounts LIMIT 1')->fetchColumn();
    $aliJar=['PHPSESSID'=>$aliSid];
    $saraJar=['PHPSESSID'=>$saraSid];
    $nedaJar=['PHPSESSID'=>$nedaSid];

    /* ==================================================================
     * Scenario 01 — entering the community and reading the feed
     * =============================================================== */
    scenario('۰۱','ورود به انجمن و مشاهدهٔ فید');
    $landing=http_request('GET','/community',[]);
    ok($landing['status']===200,'صفحهٔ معرفی انجمن پاسخ ۲۰۰ می‌دهد',(string)$landing['status']);
    ok(str_contains($landing['body'],'ورود به انجمن'),'CTA ورود به انجمن در صفحه هست');
    ok(str_contains($landing['body'],'جامعهٔ Noventix'),'Hero صفحهٔ معرفی رندر می‌شود');
    ok(!str_contains($landing['body'],'class="post-card"'),'صفحهٔ معرفی فید نیست و پست نمایش نمی‌دهد');

    $feed=http_request('GET','/community/feed',[]);
    ok($feed['status']===200,'فید عمومی برای مهمان باز است',(string)$feed['status']);
    ok(str_contains($feed['body'],'پست آموزشی شمارهٔ 14'),'فید پست واقعی دیتابیس را نشان می‌دهد');
    ok(!str_contains($feed['body'],'پست مخفی‌شدهٔ مدیریتی'),'پست مخفی در فید عمومی نیست');
    ok(!str_contains($feed['body'],'پست حذف‌شده'),'پست حذف‌شده در فید عمومی نیست');
    $latestIds=feed_ids($feed['body']);
    ok($latestIds!==[] && $latestIds[0]===$xssPost,'جدیدترین پست منتشرشده اول فید است',(string)($latestIds[0] ?? 0));

    /* ==================================================================
     * Scenario 02 — publishing a post and seeing it everywhere
     * =============================================================== */
    scenario('۰۲','ایجاد پست و نمایش در فید');
    $publish=http_request('POST','/community/create',$aliJar,[
        'csrf'=>'ali-csrf','title'=>'تجربهٔ من از تنظیم مدل دسته‌بندی','body'=>'در این پست تجربهٔ عملی خودم را از تنظیم پارامترهای مدل و اعتبارسنجی متقاطع می‌نویسم.','kind'=>'discussion','category'=>'ai','request_key'=>bin2hex(random_bytes(16)),
    ]);
    ok($publish['status']===303,'انتشار پست پاسخ ریدایرکت می‌دهد',(string)$publish['status']);
    $newPostId=(int)(preg_match('~community/post/([0-9]+)~',$publish['location'],$m) ? $m[1] : 0);
    ok($newPostId>0,'پاسخ به صفحهٔ پست تازه اشاره می‌کند',$publish['location']);
    $stored=q('SELECT id,user_id,title,status FROM community_posts WHERE id=?',[$newPostId])->fetch();
    ok($stored && (int)$stored['user_id']===$ali,'پست با نویسندهٔ نشست ثبت شد');
    ok($stored && (string)$stored['status']==='published','وضعیت پست منتشرشده است');
    $feed2=http_request('GET','/community/feed',[]);
    ok(str_contains($feed2['body'],'تجربهٔ من از تنظیم مدل دسته‌بندی'),'پست تازه در فید عمومی دیده می‌شود');
    $profile=http_request('GET','/member/'.$ali,[]);
    ok($profile['status']===200 && str_contains($profile['body'],'تجربهٔ من از تنظیم مدل دسته‌بندی'),'پست در پروفایل نویسنده دیده می‌شود');
    $detail=http_request('GET','/community/post/'.$newPostId,[]);
    ok($detail['status']===200 && str_contains($detail['body'],'اعتبارسنجی متقاطع'),'صفحهٔ اختصاصی پست متن کامل را نشان می‌دهد');

    /* ==================================================================
     * Scenario 03 — the author edits, a stranger is refused
     * =============================================================== */
    scenario('۰۳','ویرایش پست توسط نویسنده');
    $edit=http_request('POST','/community/post-update',$aliJar,[
        'csrf'=>'ali-csrf','post_id'=>$newPostId,'title'=>'تجربهٔ من از تنظیم مدل (ویرایش‌شده)','body'=>'متن ویرایش‌شده با جزئیات بیشتر دربارهٔ اعتبارسنجی متقاطع و انتخاب پارامتر.','kind'=>'discussion','category'=>'ai',
    ]);
    ok($edit['status']===303,'ویرایش توسط نویسنده پذیرفته می‌شود',(string)$edit['status']);
    ok((string)q('SELECT title FROM community_posts WHERE id=?',[$newPostId])->fetchColumn()==='تجربهٔ من از تنظیم مدل (ویرایش‌شده)','عنوان در دیتابیس به‌روز شد');
    $stranger=http_request('POST','/community/post-update',$saraJar,[
        'csrf'=>'sara-csrf','post_id'=>$newPostId,'title'=>'تلاش برای ویرایش پست دیگری','body'=>'این تغییر نباید ذخیره شود و باید رد شود.','kind'=>'discussion','category'=>'ai',
    ]);
    ok($stranger['status']===403,'ویرایش پست دیگری با ۴۰۳ رد می‌شود',(string)$stranger['status']);
    ok((string)q('SELECT title FROM community_posts WHERE id=?',[$newPostId])->fetchColumn()==='تجربهٔ من از تنظیم مدل (ویرایش‌شده)','محتوای پست پس از درخواست غیرمجاز تغییر نکرد');

    /* ==================================================================
     * Scenario 04 — like once, view once
     * =============================================================== */
    scenario('۰۴','ثبت Like و جلوگیری از Like تکراری');
    $like=http_request('POST','/community/react',$saraJar,[
        'csrf'=>'sara-csrf','post_id'=>$newPostId,'kind'=>'like','active'=>'1','return_to'=>'community/post/'.$newPostId,
    ]);
    ok($like['status']===303,'Like ثبت شد',(string)$like['status']);
    ok((int)q("SELECT COUNT(*) FROM post_reactions WHERE post_id=? AND user_id=? AND kind='like'",[$newPostId,$sara])->fetchColumn()===1,'یک ردیف Like وجود دارد');
    $again=http_request('POST','/community/react',$saraJar,[
        'csrf'=>'sara-csrf','post_id'=>$newPostId,'kind'=>'like','active'=>'1','return_to'=>'community/post/'.$newPostId,
    ]);
    ok($again['status']===303,'درخواست Like دوباره پاسخ می‌گیرد',(string)$again['status']);
    ok((int)q("SELECT COUNT(*) FROM post_reactions WHERE post_id=? AND user_id=? AND kind='like'",[$newPostId,$sara])->fetchColumn()===1,'Like تکراری ساخته نشد');
    $view=http_request('GET','/community/post/'.$newPostId,$saraJar);
    ok($view['status']===200,'صفحهٔ پست برای عضو باز است');
    ok((int)q('SELECT COUNT(*) FROM community_post_views WHERE post_id=? AND viewer_id=?',[$newPostId,$sara])->fetchColumn()===1,'بازدید عضو یک‌بار ثبت شد');
    $unlike=http_request('POST','/community/react',$saraJar,[
        'csrf'=>'sara-csrf','post_id'=>$newPostId,'kind'=>'like','active'=>'0','return_to'=>'community/post/'.$newPostId,
    ]);
    ok($unlike['status']===303 && (int)q("SELECT COUNT(*) FROM post_reactions WHERE post_id=? AND user_id=? AND kind='like'",[$newPostId,$sara])->fetchColumn()===0,'برداشتن Like کار می‌کند');

    /* ==================================================================
     * Scenario 05 — comment, reply, reply-to-reply
     * =============================================================== */
    scenario('۰۵','ثبت کامنت و پاسخ');
    $comment=http_request('POST','/community/comment-add',$saraJar,[
        'csrf'=>'sara-csrf','post_id'=>$newPostId,'body'=>'پاسخ من به این پست: تجربهٔ مشابهی داشتم و این نکته کمک کرد.',
    ]);
    ok($comment['status']===303,'کامنت ثبت شد',(string)$comment['status']);
    $commentRow=q('SELECT id,parent_id,user_id FROM community_replies WHERE post_id=? ORDER BY id DESC LIMIT 1',[$newPostId])->fetch();
    ok($commentRow && (int)$commentRow['user_id']===$sara,'کامنت با نویسندهٔ درست ذخیره شد');
    ok($commentRow && $commentRow['parent_id']===null,'کامنت سطح اول است');
    $commentId=(int)($commentRow['id'] ?? 0);
    $reply=http_request('POST','/community/comment-add',$nedaJar,[
        'csrf'=>'neda-csrf','post_id'=>$newPostId,'parent_id'=>$commentId,'body'=>'پاسخ به همان کامنت: موافقم و یک منبع هم اضافه می‌کنم.',
    ]);
    ok($reply['status']===303,'پاسخ به کامنت ثبت شد',(string)$reply['status']);
    $replyRow=q('SELECT id,parent_id FROM community_replies WHERE post_id=? ORDER BY id DESC LIMIT 1',[$newPostId])->fetch();
    ok($replyRow && (int)$replyRow['parent_id']===$commentId,'پاسخ به Parent صحیح متصل شد');
    $replyId=(int)($replyRow['id'] ?? 0);
    $nested=http_request('POST','/community/comment-add',$aliJar,[
        'csrf'=>'ali-csrf','post_id'=>$newPostId,'parent_id'=>$replyId,'body'=>'پاسخ به پاسخ: این هم باید زیر همان گفت‌وگو بماند.',
    ]);
    ok($nested['status']===303,'پاسخ به پاسخ ثبت شد',(string)$nested['status']);
    $nestedRow=q('SELECT parent_id FROM community_replies WHERE post_id=? ORDER BY id DESC LIMIT 1',[$newPostId])->fetch();
    ok($nestedRow && (int)$nestedRow['parent_id']===$commentId,'پاسخ به پاسخ زیر ریشهٔ همان گفت‌وگو جمع شد');
    $thread=http_request('GET','/community/post/'.$newPostId,[]);
    ok(str_contains($thread['body'],'پاسخ من به این پست'),'کامنت در صفحه دیده می‌شود');
    ok(str_contains($thread['body'],'موافقم و یک منبع هم اضافه می‌کنم'),'پاسخ در صفحه دیده می‌شود');
    ok((int)q('SELECT COUNT(*) FROM community_replies WHERE post_id=? AND deleted_at IS NULL',[$newPostId])->fetchColumn()===3,'تعداد کامنت‌های قابل‌مشاهده سه است');

    /* ==================================================================
     * Scenario 06 — follow and the following feed
     * =============================================================== */
    scenario('۰۶','Follow و مشاهدهٔ Following Feed');
    $follow=http_request('POST','/community/follow',$saraJar,[
        'csrf'=>'sara-csrf','user_id'=>$ali,'active'=>'1','return_to'=>'member/'.$ali,
    ]);
    ok($follow['status']===303,'Follow ثبت شد',(string)$follow['status']);
    ok((int)q('SELECT COUNT(*) FROM user_follows WHERE follower_id=? AND followed_id=?',[$sara,$ali])->fetchColumn()===1,'رابطهٔ Follow وجود دارد');
    $followAgain=http_request('POST','/community/follow',$saraJar,[
        'csrf'=>'sara-csrf','user_id'=>$ali,'active'=>'1','return_to'=>'member/'.$ali,
    ]);
    ok($followAgain['status']===303 && (int)q('SELECT COUNT(*) FROM user_follows WHERE follower_id=? AND followed_id=?',[$sara,$ali])->fetchColumn()===1,'Follow تکراری ساخته نشد');
    $following=http_request('GET','/community/feed?tab=following',$saraJar);
    ok($following['status']===200,'Following Feed برای عضو باز است',(string)$following['status']);
    ok(str_contains($following['body'],'تجربهٔ من از تنظیم مدل (ویرایش‌شده)'),'پست کاربر دنبال‌شده در Following Feed هست');
    $aliProfile=http_request('GET','/member/'.$ali,[]);
    ok(str_contains($aliProfile['body'],'سارا محمدی'),'دنبال‌کننده در فهرست پروفایل دیده می‌شود');
    $unfollow=http_request('POST','/community/follow',$saraJar,[
        'csrf'=>'sara-csrf','user_id'=>$ali,'active'=>'0','return_to'=>'member/'.$ali,
    ]);
    ok($unfollow['status']===303 && (int)q('SELECT COUNT(*) FROM user_follows WHERE follower_id=? AND followed_id=?',[$sara,$ali])->fetchColumn()===0,'Unfollow کار می‌کند');

    /* ==================================================================
     * Scenario 07 — a member's profile and posts
     * =============================================================== */
    scenario('۰۷','مشاهدهٔ پروفایل و پست‌های کاربر');
    ok($profile['status']===200,'پروفایل عمومی پاسخ ۲۰۰ می‌دهد',(string)$profile['status']);
    ok(str_contains($profile['body'],'علی رضایی'),'نام عضو در پروفایل هست');
    ok(str_contains($profile['body'],'مهارت') || str_contains($profile['body'],'سطح'),'بخش مهارت/سطح پروفایل رندر می‌شود');
    ok(str_contains($profile['body'],'پست آموزشی شمارهٔ 12'),'پست‌های عضو در پروفایل فهرست می‌شوند');

    /* ==================================================================
     * Scenario 08 — reporting a post
     * =============================================================== */
    scenario('۰۸','گزارش یک پست');
    $reportTarget=$postIds[3];
    $report=http_request('POST','/community/report',$nedaJar,[
        'csrf'=>'neda-csrf','content_type'=>'post','content_id'=>$reportTarget,'post_id'=>$reportTarget,'reason'=>'abuse','note'=>'لحن این پست توهین‌آمیز است.',
    ]);
    ok($report['status']===303,'گزارش عضو ثبت شد',(string)$report['status']);
    $reportRow=q('SELECT id,status,reporter_id,author_id FROM community_reports WHERE content_type=? AND content_id=?',['post',$reportTarget])->fetch();
    ok($reportRow && (string)$reportRow['status']==='new','وضعیت اولیهٔ گزارش new است');
    ok($reportRow && (int)$reportRow['reporter_id']===$neda,'گزارش‌دهنده ذخیره شد');
    ok($reportRow && (int)$reportRow['author_id']===((int)q('SELECT user_id FROM community_posts WHERE id=?',[$reportTarget])->fetchColumn()),'نویسندهٔ محتوا ذخیره شد');
    $reportId=(int)($reportRow['id'] ?? 0);
    $dup=http_request('POST','/community/report',$nedaJar,[
        'csrf'=>'neda-csrf','content_type'=>'post','content_id'=>$reportTarget,'post_id'=>$reportTarget,'reason'=>'abuse','note'=>'',
    ]);
    ok($dup['status']===303 && (int)q('SELECT COUNT(*) FROM community_reports WHERE reporter_id=? AND content_type=? AND content_id=?',[$neda,'post',$reportTarget])->fetchColumn()===1,'گزارش تکراری ثبت نشد');
    $self=http_request('POST','/community/report',$saraJar,[
        'csrf'=>'sara-csrf','content_type'=>'post','content_id'=>$reportTarget,'post_id'=>$reportTarget,'reason'=>'abuse','note'=>'',
    ]);
    ok($self['status']===303 && (int)q('SELECT COUNT(*) FROM community_reports WHERE reporter_id=? AND content_id=?',[$sara,$reportTarget])->fetchColumn()===0,'گزارش محتوای خود رد شد');
    $anon=http_request('POST','/community/report',['PHPSESSID'=>$guestSid],[
        'csrf'=>'guest-csrf','content_type'=>'post','content_id'=>$reportTarget,'post_id'=>$reportTarget,'reason'=>'abuse','note'=>'',
    ]);
    ok($anon['status']===303 && str_contains($anon['location'],'login'),'گزارش بدون ورود به صفحهٔ ورود می‌رود');
    $noToken=http_request('POST','/community/report',$nedaJar,[
        'content_type'=>'post','content_id'=>$reportTarget,'post_id'=>$reportTarget,'reason'=>'abuse',
    ]);
    ok($noToken['status']===419,'گزارش بدون توکن CSRF با ۴۱۹ رد می‌شود',(string)$noToken['status']);
    ok(!str_contains($detail['body'],'ندا کریمی'),'هویت گزارش‌دهنده در صفحهٔ عمومی پست دیده نمی‌شود');

    /* ==================================================================
     * Scenario 09 — the owner reviews and confirms the report
     * =============================================================== */
    scenario('۰۹','بررسی و تأیید گزارش توسط ادمین');
    $list=http_request('GET','/admin/community/reports',$jar);
    ok($list['status']===200,'فهرست گزارش‌ها برای Owner باز است',(string)$list['status']);
    ok(str_contains($list['body'],'گزارش‌های کاربران'),'عنوان صفحهٔ گزارش‌ها رندر می‌شود');
    $reportPage=http_request('GET','/admin/community/reports/'.$reportId,$jar);
    ok($reportPage['status']===200,'صفحهٔ جزئیات گزارش باز است',(string)$reportPage['status']);
    ok(str_contains($reportPage['body'],'لحن این پست توهین‌آمیز است'),'توضیح گزارش‌دهنده در جزئیات هست');
    ok(str_contains($reportPage['body'],'این متن آموزشی دربارهٔ برنامه‌نویسی'),'متن اصلی محتوای گزارش‌شده در همان صفحه دیده می‌شود');
    $csrf=csrf_from($reportPage['body']);
    $confirm=http_request('POST','/admin/community/reports/'.$reportId.'/decide',$jar,[
        'csrf'=>$csrf,'decision'=>'confirmed','reason'=>'لحن توهین‌آمیز در متن گزارش تأیید شد.',
    ]);
    ok($confirm['status']===303,'تأیید گزارش پذیرفته شد',(string)$confirm['status']);
    ok((string)q('SELECT status FROM community_reports WHERE id=?',[$reportId])->fetchColumn()==='confirmed','وضعیت گزارش confirmed شد');
    ok((string)q('SELECT decision_reason FROM community_reports WHERE id=?',[$reportId])->fetchColumn()==='لحن توهین‌آمیز در متن گزارش تأیید شد.','دلیل تصمیم ذخیره شد');
    ok((int)q('SELECT decided_by FROM community_reports WHERE id=?',[$reportId])->fetchColumn()===$ownerId,'تصمیم‌گیرنده ثبت شد');
    $authorId=(int)q('SELECT author_id FROM community_reports WHERE id=?',[$reportId])->fetchColumn();
    ok((int)q('SELECT COUNT(*) FROM community_violations WHERE report_id=? AND user_id=?',[$reportId,$authorId])->fetchColumn()===1,'تأیید گزارش یک تخلف برای نویسنده ثبت کرد');
    ok((int)q("SELECT COUNT(*) FROM admin_audit_log WHERE event='community.report.confirmed' AND detail LIKE ?",['%"report_id":'.$reportId.'%'])->fetchColumn()===1,'تصمیم در Audit Log ثبت شد');
    $reDecide=http_request('POST','/admin/community/reports/'.$reportId.'/decide',$jar,[
        'csrf'=>$csrf,'decision'=>'rejected','reason'=>'تلاش برای تغییر تصمیم بسته‌شده.',
    ]);
    ok($reDecide['status']===303 && (string)q('SELECT status FROM community_reports WHERE id=?',[$reportId])->fetchColumn()==='confirmed','گزارش بسته‌شده دوباره تصمیم‌گیری نشد');

    // A second report on the fresh comment, rejected: no violation is written.
    $commentReport=http_request('POST','/community/report',$nedaJar,[
        'csrf'=>'neda-csrf','content_type'=>'comment','content_id'=>$commentId,'post_id'=>$newPostId,'reason'=>'irrelevant','note'=>'به موضوع ربطی ندارد.',
    ]);
    ok($commentReport['status']===303,'گزارش کامنت ثبت شد',(string)$commentReport['status']);
    $commentReportRow=q('SELECT id FROM community_reports WHERE content_type=? AND content_id=?',['comment',$commentId])->fetch();
    $commentReportId=(int)($commentReportRow['id'] ?? 0);
    $commentPage=http_request('GET','/admin/community/reports/'.$commentReportId,$jar);
    $rejectCsrf=csrf_from($commentPage['body']);
    $reject=http_request('POST','/admin/community/reports/'.$commentReportId.'/decide',$jar,[
        'csrf'=>$rejectCsrf,'decision'=>'rejected','reason'=>'کامنت مرتبط با موضوع است و تخلفی ندارد.',
    ]);
    ok($reject['status']===303,'رد گزارش پذیرفته شد',(string)$reject['status']);
    ok((string)q('SELECT status FROM community_reports WHERE id=?',[$commentReportId])->fetchColumn()==='rejected','وضعیت گزارش rejected شد');
    ok((int)q('SELECT COUNT(*) FROM community_violations WHERE report_id=?',[$commentReportId])->fetchColumn()===0,'گزارش ردشده تخلف ثبت نکرد');

    /* ==================================================================
     * Scenario 10 — warning the author
     * =============================================================== */
    scenario('۱۰','ارسال اخطار به کاربر');
    $warn=http_request('POST','/admin/community/reports/'.$reportId.'/warn',$jar,[
        'csrf'=>$csrf,'category'=>'abuse','reason'=>'لحن پست شما با بند دوم قوانین انجمن سازگار نیست؛ لطفاً گفت‌وگو را محترمانه ادامه دهید.',
    ]);
    ok($warn['status']===303,'اخطار ثبت شد',(string)$warn['status']);
    $warning=q('SELECT id,user_id,category,issued_by,read_at FROM community_warnings WHERE report_id=? ORDER BY id DESC LIMIT 1',[$reportId])->fetch();
    ok($warning && (int)$warning['user_id']===$authorId,'اخطار برای گیرندهٔ درست ثبت شد');
    ok($warning && (int)$warning['issued_by']===$ownerId,'ادمین صادرکننده ثبت شد');
    ok($warning && $warning['read_at']===null,'اخطار در ابتدا خوانده‌نشده است');
    $warningFeed=notifications_warnings($authorId,10);
    ok(count($warningFeed)>=1 && str_contains($warningFeed[0]['title'],'اخطار'),'اخطار در مرکز اعلان گیرنده دیده می‌شود');
    $notices=http_request('GET','/community/notices',['PHPSESSID'=>$authorId===$ali?$aliSid:$saraSid]);
    ok($notices['status']===200 && str_contains($notices['body'],'اخطارها'),'صفحهٔ اعلان‌های مدیریتی عضو باز می‌شود');
    ok(!str_contains($notices['body'],'لحن این پست توهین‌آمیز است'),'توضیح گزارش‌دهنده در اعلان عضو دیده نمی‌شود');

    /* ==================================================================
     * Scenario 11 — suspension and the backend restrictions
     * =============================================================== */
    scenario('۱۱','تعلیق کاربر و جلوگیری از تعامل');
    $saraPostsBefore=(int)q("SELECT COUNT(*) FROM community_posts WHERE user_id=? AND status='published' AND deleted_at IS NULL",[$sara])->fetchColumn();
    $suspend=http_request('POST','/admin/community/reports/'.$reportId.'/suspend',$jar,[
        'csrf'=>$csrf,'category'=>'abuse','reason'=>'تکرار لحن توهین‌آمیز پس از اخطار.','note'=>'یادداشت داخلی بررسی.','days'=>'3',
    ]);
    ok($suspend['status']===303,'تعلیق موقت ثبت شد',(string)$suspend['status']);
    $suspendedRow=q('SELECT status,suspended_until FROM users WHERE id=?',[$authorId])->fetch();
    ok($suspendedRow && (string)$suspendedRow['status']==='suspended','وضعیت حساب suspended شد');
    ok($suspendedRow && $suspendedRow['suspended_until']!==null,'پایان تعلیق ثبت شد');
    $history=q('SELECT id,ends_at,lifted_at FROM community_suspensions WHERE user_id=? ORDER BY id DESC LIMIT 1',[$authorId])->fetch();
    ok((bool)$history && $history['ends_at']!==null,'سابقهٔ تعلیق با زمان پایان ثبت شد');
    $suspensionId=(int)($history['id'] ?? 0);
    $authorJar=$authorId===$ali?$aliJar:$saraJar;
    $authorSid=$authorId===$ali?$aliSid:$saraSid;
    $dashboard=http_request('GET','/dashboard',$authorJar);
    ok($dashboard['status']===200,'عضو تعلیق‌شده همچنان وارد می‌شود',(string)$dashboard['status']);
    ok(str_contains($dashboard['body'],'حساب شما تعلیق شده است'),'پیام تعلیق با دلیل عمومی نمایش داده می‌شود');
    $blockedPost=http_request('POST','/community/create',$authorJar,[
        'csrf'=>$authorSid===$aliSid?'ali-csrf':'sara-csrf','title'=>'تلاش برای انتشار در زمان تعلیق','body'=>'این پست نباید ثبت شود چون حساب تعلیق است.','kind'=>'discussion','category'=>'general','request_key'=>bin2hex(random_bytes(16)),
    ]);
    ok($blockedPost['status']===303 && (int)q('SELECT COUNT(*) FROM community_posts WHERE title=?',['تلاش برای انتشار در زمان تعلیق'])->fetchColumn()===0,'انتشار پست در زمان تعلیق در Backend رد شد');
    $blockedComment=http_request('POST','/community/comment-add',$authorJar,[
        'csrf'=>$authorSid===$aliSid?'ali-csrf':'sara-csrf','post_id'=>$newPostId,'body'=>'تلاش برای ارسال کامنت در زمان تعلیق.',
    ]);
    ok($blockedComment['status']===303,'ارسال کامنت در زمان تعلیق با خطا برگردانده شد',(string)$blockedComment['status']);
    ok((int)q('SELECT COUNT(*) FROM community_replies WHERE body=?',['تلاش برای ارسال کامنت در زمان تعلیق.'])->fetchColumn()===0,'کامنت تعلیق‌شده ذخیره نشد');
    $blockedFollow=http_request('POST','/community/follow',$authorJar,[
        'csrf'=>$authorSid===$aliSid?'ali-csrf':'sara-csrf','user_id'=>$neda,'active'=>'1','return_to'=>'member/'.$neda,
    ]);
    ok($blockedFollow['status']===303 && (int)q('SELECT COUNT(*) FROM user_follows WHERE follower_id=? AND followed_id=?',[$authorId,$neda])->fetchColumn()===0,'Follow در زمان تعلیق رد شد');
    $blockedLike=http_request('POST','/community/react',$authorJar,[
        'csrf'=>$authorSid===$aliSid?'ali-csrf':'sara-csrf','post_id'=>$postIds[1],'kind'=>'like','active'=>'1','return_to'=>'community/feed',
    ]);
    ok($blockedLike['status']===303 && (int)q("SELECT COUNT(*) FROM post_reactions WHERE post_id=? AND user_id=? AND kind='like'",[$postIds[1],$authorId])->fetchColumn()===0,'Like در زمان تعلیق ثبت نشد');
    ok((int)q("SELECT COUNT(*) FROM community_posts WHERE user_id=? AND status='published' AND deleted_at IS NULL",[$sara])->fetchColumn()>=$saraPostsBefore,'محتوای قبلی عضو تعلیق‌شده حذف نشد');
    $ownProfile=http_request('GET','/member/'.$authorId,[]);
    ok($ownProfile['status']===200,'پروفایل عمومی عضو با تعلیق موقت همچنان در دسترس است',(string)$ownProfile['status']);
    $learners=http_request('GET','/learners',[]);
    ok(str_contains($learners['body'],$authorId===$ali?'علی رضایی':'سارا محمدی'),'عضو با تعلیق موقت از فهرست یادگیرندگان حذف نشد');

    /* ==================================================================
     * Scenario 12 — lifting and automatic expiry restore access
     * =============================================================== */
    scenario('۱۲','رفع تعلیق یا انقضای خودکار و بازگشت دسترسی');
    $suspendPage=http_request('GET','/admin/community/suspended-users/'.$suspensionId,$jar);
    ok($suspendPage['status']===200,'صفحهٔ تعلیق در پنل باز است',(string)$suspendPage['status']);
    $liftCsrf=csrf_from($suspendPage['body']);
    $lift=http_request('POST','/admin/community/suspended-users/'.$suspensionId.'/lift',$jar,[
        'csrf'=>$liftCsrf,'reason'=>'بررسی مجدد نشان داد تخلف تکرار نشده است.',
    ]);
    ok($lift['status']===303,'رفع تعلیق پذیرفته شد',(string)$lift['status']);
    ok((string)q('SELECT status FROM users WHERE id=?',[$authorId])->fetchColumn()==='active','حساب به active برگشت');
    ok((string)q('SELECT lifted_at FROM community_suspensions WHERE id=?',[$suspensionId])->fetchColumn()!=='','سابقهٔ تعلیق حفظ و زمان رفع ثبت شد');
    $afterLift=http_request('POST','/community/comment-add',$authorJar,[
        'csrf'=>$authorSid===$aliSid?'ali-csrf':'sara-csrf','post_id'=>$newPostId,'body'=>'پس از رفع تعلیق دوباره می‌توانم نظر بنویسم.',
    ]);
    ok($afterLift['status']===303,'عضو پس از رفع تعلیق دوباره کامنت می‌گذارد',(string)$afterLift['status']);

    // A second, dated suspension that is then allowed to expire on its own.
    $suspend2=http_request('POST','/admin/community/reports/'.$reportId.'/suspend',$jar,[
        'csrf'=>$csrf,'category'=>'abuse','reason'=>'تعلیق کوتاه برای آزمون انقضای خودکار.','note'=>'','days'=>'1',
    ]);
    ok($suspend2['status']===303,'تعلیق دوم ثبت شد',(string)$suspend2['status']);
    $suspension2Id=(int)q('SELECT id FROM community_suspensions WHERE user_id=? ORDER BY id DESC LIMIT 1',[$authorId])->fetchColumn();
    // Move the end into the past: that is what the clock does over a day.
    q('UPDATE users SET suspended_until=? WHERE id=?',[utc_hours_ago(1),$authorId]);
    q('UPDATE community_suspensions SET ends_at=? WHERE id=?',[utc_hours_ago(1),$suspension2Id]);
    $afterExpiry=http_request('POST','/community/comment-add',$authorJar,[
        'csrf'=>$authorSid===$aliSid?'ali-csrf':'sara-csrf','post_id'=>$newPostId,'body'=>'پس از پایان زمان تعلیق، بدون اقدام دستی دوباره می‌نویسم.',
    ]);
    ok($afterExpiry['status']===303,'انقضای تعلیق دسترسی را در Backend برمی‌گرداند',(string)$afterExpiry['status']);
    ok((int)q('SELECT COUNT(*) FROM community_replies WHERE body=?',['پس از پایان زمان تعلیق، بدون اقدام دستی دوباره می‌نویسم.'])->fetchColumn()===1,'کامنت پس از انقضا ذخیره شد');
    http_request('GET','/admin/community/suspended-users',$jar);   // the sweep runs on render
    ok((string)q('SELECT status FROM users WHERE id=?',[$authorId])->fetchColumn()==='active','وضعیت ذخیره‌شده پس از sweep هم active است');
    ok((int)q("SELECT COUNT(*) FROM admin_audit_log WHERE event='community.suspension.expired'")->fetchColumn()>=1,'انقضای خودکار یک‌بار در Audit ثبت شد');

    /* ==================================================================
     * Feed ranking (phase 4)
     * =============================================================== */
    echo "\n### رتبه‌بندی فید\n";
    $rankPostA=$postIds[2];   // gets real engagement
    $rankPostB=$postIds[4];   // same era, no engagement
    q("INSERT INTO post_reactions(post_id,user_id,kind) VALUES (?,?,'like')",[$rankPostA,$ali]);
    q("INSERT INTO post_reactions(post_id,user_id,kind) VALUES (?,?,'like')",[$rankPostA,$neda]);
    q('INSERT INTO community_replies(post_id,user_id,body) VALUES (?,?,?)',[$rankPostA,$neda,'پاسخ واقعی برای آزمون رتبه‌بندی.']);
    $popular=http_request('GET','/community/feed?tab=popular',[]);
    ok($popular['status']===200,'تب محبوب‌ترین‌ها پاسخ ۲۰۰ می‌دهد',(string)$popular['status']);
    $popularIds=feed_ids($popular['body']);
    $posA=array_search($rankPostA,$popularIds,true);
    $posB=array_search($rankPostB,$popularIds,true);
    ok($posA!==false && ($posB===false || $posA<$posB),'پست دارای تعامل واقعی بالاتر از پست بدون تعامل است',"A=$posA B=$posB");
    ok(!in_array($hiddenPost,$popularIds,true),'پست مخفی در محبوب‌ترین‌ها نیست');
    ok(!in_array($deletedPost,$popularIds,true),'پست حذف‌شده در محبوب‌ترین‌ها نیست');
    $zeroPost=$postIds[1];
    $zeroStats=['likes'=>0,'comments'=>0,'views'=>0,'author_likes'=>0,'author_comments'=>0];
    ok(community_rank_score($zeroStats,(int)strtotime(utc_hours_ago(1).' UTC'),time())===0.0,'پست بدون تعامل امتیاز صفر می‌گیرد');
    ok(community_rank_score(['likes'=>3,'comments'=>1,'views'=>20,'author_likes'=>0,'author_comments'=>0],(int)strtotime(utc_hours_ago(2).' UTC'),time())>0.0,'تعامل واقعی امتیاز مثبت می‌سازد');

    // Pagination: the latest tab pages forward with a cursor, no repeats.
    $page1=http_request('GET','/community/feed?tab=latest',[]);
    $page1Ids=feed_ids($page1['body']);
    $cursor=feed_cursor($page1['body']);
    ok(count($page1Ids)===10,'صفحهٔ اول ده پست دارد',(string)count($page1Ids));
    ok($cursor!=='','صفحهٔ اول کرسر صفحهٔ بعد را می‌دهد');
    $more=http_request('GET','/community/feed/more?tab=latest&cursor='.rawurlencode($cursor),[]);
    $moreJson=json_decode($more['body'],true);
    ok($more['status']===200 && is_array($moreJson) && ($moreJson['ok'] ?? false)===true,'بارگذاری صفحهٔ بعد پاسخ JSON معتبر می‌دهد',(string)$more['status']);
    $page2Ids=is_array($moreJson) ? feed_ids((string)($moreJson['html'] ?? '')) : [];
    ok($page2Ids!==[] && array_intersect($page1Ids,$page2Ids)===[] ,'بین دو صفحه پست تکراری وجود ندارد');

    /* ==================================================================
     * Security and integration checks (phases 10 and 2)
     * =============================================================== */
    echo "\n### امنیت و یکپارچگی\n";
    $studentAdmin=http_request('GET','/admin/community/reports',$saraJar);
    ok($studentAdmin['status']===303,'نشست دانشجو به پنل مدیریت دسترسی ندارد',(string)$studentAdmin['status']);
    ok(!str_contains($studentAdmin['body'],'adm-sidebar'),'مارک‌آپ پنل برای دانشجو لو نمی‌رود');
    $hiddenOnPanel=http_request('GET','/dashboard/community',$aliJar);
    ok(!str_contains($hiddenOnPanel['body'],'پست مخفی‌شدهٔ مدیریتی'),'پست مخفی در صفحهٔ پنل انجمن هم دیده نمی‌شود');
    $xssFeed=http_request('GET','/community/feed',[]);
    ok(!str_contains($xssFeed['body'],'<script>alert(1)</script>'),'عنوان حاوی اسکریپت در فید escape شده است');
    ok(str_contains($xssFeed['body'],'&lt;script&gt;alert(1)&lt;/script&gt;'),'عنوان مخرب به‌صورت متن امن نمایش داده می‌شود');
    $xssPost=http_request('GET','/community/post/'.$xssPost,[]);
    ok($xssPost['status']===200 && !str_contains($xssPost['body'],'<script>alert(1)</script>'),'صفحهٔ پست هم عنوان مخرب را اجرا نمی‌کند');
    $foreignReport=http_request('GET','/admin/community/reports/'.$reportId,$saraJar);
    ok($foreignReport['status']===303,'عضو عادی صفحهٔ گزارش را نمی‌بیند',(string)$foreignReport['status']);
    ok((int)q('SELECT COUNT(*) FROM community_reports WHERE status=?',['confirmed'])->fetchColumn()===1,'گزارش تأییدشده بدون تغییر ماند');
    $forgedDecide=http_request('POST','/admin/community/reports/'.$reportId.'/decide',$saraJar,[
        'csrf'=>'sara-csrf','decision'=>'rejected','reason'=>'تلاش غیرمجاز برای تغییر وضعیت.',
    ]);
    ok($forgedDecide['status']===303 && (string)q('SELECT status FROM community_reports WHERE id=?',[$reportId])->fetchColumn()==='confirmed','عضو عادی نتوانست وضعیت گزارش را تغییر دهد');
    $foreignMark=http_request('POST','/notifications/read',$nedaJar,['csrf'=>'neda-csrf','kind'=>'warning','id'=>(int)($warning['id'] ?? 0)]);
    ok($foreignMark['status']===200 && (int)(json_decode($foreignMark['body'],true)['marked'] ?? -1)===0,'عضو نمی‌تواند اعلان کاربر دیگر را خوانده کند');
    $orphanReply=http_request('POST','/community/comment-add',$saraJar,[
        'csrf'=>'sara-csrf','post_id'=>$newPostId,'parent_id'=>999999,'body'=>'پاسخ به کامنت ناموجود.',
    ]);
    ok($orphanReply['status']===303 && (int)q('SELECT COUNT(*) FROM community_replies WHERE body=?',['پاسخ به کامنت ناموجود.'])->fetchColumn()===0,'پاسخ با Parent نامعتبر رد شد و ذخیره نشد');
    $audit=q("SELECT COUNT(*) FROM admin_audit_log WHERE event LIKE 'community.%'")->fetchColumn();
    ok((int)$audit>=8,'رخدادهای انجمن در Audit Log ثبت شده‌اند',(string)$audit);
    $leak=(int)q("SELECT COUNT(*) FROM admin_audit_log WHERE detail LIKE '%password%' OR detail LIKE '%csrf%' OR detail LIKE '%token%'")->fetchColumn();
    ok($leak===0,'هیچ راز یا توکنی در جزئیات Audit ثبت نشده است',(string)$leak);

    /* ------------------------------------------------------------------
     * The server log must stay free of PHP warnings and errors.
     * --------------------------------------------------------------- */
    echo "\n### لاگ سرور\n";
    $serverLog=(string)@file_get_contents($log);
    $warnings=preg_match_all('~PHP (Warning|Notice|Fatal error|Parse error)~',$serverLog);
    ok($warnings===0,'لاگ سرور هیچ هشدار یا خطای PHP ندارد',(string)$warnings);

    echo "\n".str_repeat('-',60)."\n";
    printf("%d passed, %d failed\n",$pass,$fail);
    exit($fail>0?1:0);
} catch (Throwable $e) {
    fwrite(STDERR,'suite failed: '.$e->getMessage()."\n".$e->getTraceAsString()."\n");
    if (is_file($log)) fwrite(STDERR,substr((string)file_get_contents($log),-2000)."\n");
    exit(2);
}
