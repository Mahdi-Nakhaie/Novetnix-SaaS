<?php
declare(strict_types=1);

/*
 * End-to-end HTTP suite for the community administration module.
 *
 * The real application runs on a loopback port with its own database, so every
 * request goes through public/index.php, the owner guard, the module's own CSRF
 * check and the real services — exactly as a browser's would. The suite covers
 * the post list and its filters, the detail page, every management write, the
 * public consequences of each one (feed, post page, notifications), the paths
 * that must stay closed and the audit trail.
 *
 *   APP_ROOT=/var/www/noventix php tools/tests/tests-admin-community-http.php
 */

define('ROOT',getenv('APP_ROOT') ?: '/var/www/noventix');
$work=sys_get_temp_dir().'/nv-community-http-'.bin2hex(random_bytes(4));
$dbPath=getenv('COMMUNITY_HTTP_DB') ?: $work.'/db.sqlite';
$sessionDir=$work.'/sessions';
$port=(int)(getenv('COMMUNITY_HTTP_PORT') ?: (10000+random_int(0,250)));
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

$tz=admin_timezone();
$today=new DateTimeImmutable('today',$tz);
function days_ago(int $days): string {
    global $today;
    return $today->modify('-'.$days.' days')->format('Y-m-d');
}
function local_utc(int $daysAgo,int $hour=12): string {
    return (new DateTimeImmutable(days_ago($daysAgo).' '.str_pad((string)$hour,2,'0',STR_PAD_LEFT).':00:00',admin_timezone()))
        ->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
}

/* -------------------------------------------------------------------------
 * Fixture: two members, twenty-two published posts, one hidden, one removed,
 * real likes, replies and views.
 * ---------------------------------------------------------------------- */
q('INSERT INTO users(name,phone,role,created_at) VALUES (?,?,?,?)',['علی رضایی','09121110001','student',local_utc(40)]);
$ali=(int)db()->lastInsertId();
q('INSERT INTO users(name,phone,role,created_at) VALUES (?,?,?,?)',['سارا محمدی','09121110002','student',local_utc(30)]);
$sara=(int)db()->lastInsertId();
// Ten more members, because a like and a view each name a real account: the
// unique (post, member, kind) key is what keeps one member's like at one.
$others=[];
for ($i=1;$i<=10;$i++) {
    q('INSERT INTO users(name,phone,role,created_at) VALUES (?,?,?,?)',['عضو '.$i,sprintf('0912999%04d',$i),'student',local_utc(20)]);
    $others[]=(int)db()->lastInsertId();
}

$postIds=[];
for ($i=1;$i<=22;$i++) {
    q("INSERT INTO community_posts(user_id,title,body,kind,category,status,created_at) VALUES (?,?,?,?,?,'published',?)",[
        $ali,
        'پست شماره '.$i,
        'متن کامل پست شماره '.$i.' برای بررسی در پنل مدیریت.',
        $i%4===0 ? 'question' : 'discussion',
        ['programming','ai','data','projects','questions','general'][$i%6],
        local_utc(60-$i*2),
    ]);
    $postIds[$i]=(int)db()->lastInsertId();
}
q("INSERT INTO community_posts(user_id,title,body,status,created_at) VALUES (?,?,?,'hidden',?)",[$ali,'پست مخفی','این پست از دید عمومی خارج شده است.',local_utc(3)]);
$hiddenPost=(int)db()->lastInsertId();
q("INSERT INTO community_posts(user_id,title,body,status,deleted_at,created_at) VALUES (?,?,?,'published',?,?)",[$ali,'پست حذف‌شده','این پست حذف نرم شده است.',gmdate('Y-m-d H:i:s'),local_utc(9)]);
$deletedPost=(int)db()->lastInsertId();

// The last post is the most liked and the most viewed, so an ordering test has
// one unambiguous winner.
foreach (array_slice($others,0,6) as $member) q('INSERT INTO post_reactions(post_id,user_id,kind) VALUES (?,?,?)',[$postIds[22],$member,'like']);
foreach (array_slice($others,0,9) as $member) q('INSERT OR IGNORE INTO community_post_views(post_id,viewer_id) VALUES (?,?)',[$postIds[22],$member]);

q('INSERT INTO community_replies(post_id,user_id,body,created_at) VALUES (?,?,?,?)',[$postIds[1],$sara,'نظر اول سارا روی پست یک',local_utc(10)]);
$commentWithReplies=(int)db()->lastInsertId();
q('INSERT INTO community_replies(post_id,user_id,body,parent_id,created_at) VALUES (?,?,?,?,?)',[$postIds[1],$ali,'پاسخ علی به سارا',$commentWithReplies,local_utc(9)]);
q('INSERT INTO community_replies(post_id,user_id,body,parent_id,created_at) VALUES (?,?,?,?,?)',[$postIds[1],$sara,'پاسخ دوم سارا',$commentWithReplies,local_utc(8)]);
q('INSERT INTO community_replies(post_id,user_id,body,created_at) VALUES (?,?,?,?)',[$postIds[1],$ali,'نظر دوم علی بدون پاسخ',local_utc(7)]);
$leafComment=(int)db()->lastInsertId();
q('INSERT INTO community_replies(post_id,user_id,body,created_at) VALUES (?,?,?,?)',[$postIds[2],$sara,'نظر روی پست دو',local_utc(6)]);
$otherPostComment=(int)db()->lastInsertId();

function session_file(string $dir,string $sid,array $data): void {
    ini_set('session.save_path',$dir);
    ini_set('session.use_cookies','0');
    ini_set('session.cache_limiter','');
    session_id($sid);
    @session_start();
    $_SESSION=$data;
    session_write_close();
}
$studentSid='comsid'.bin2hex(random_bytes(5));
$now=time();
session_file($sessionDir,$studentSid,['uid'=>$ali,'authenticated_at'=>$now,'last_seen'=>$now,'csrf'=>'student-csrf']);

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
     * Access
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
    $adminId=(int)q('SELECT id FROM admin_accounts LIMIT 1')->fetchColumn();

    $anonymous=$jar; unset($anonymous['noventix_admin']);
    foreach (['/admin/community','/admin/community/posts/create','/admin/community/rules','/admin/community/posts/'.$postIds[1]] as $path) {
        $response=http_request('GET',$path,$anonymous);
        ok($response['status']===303,'an anonymous request to '.$path.' is sent to the gate',(string)$response['status']);
        ok(!str_contains($response['body'],'adm-sidebar'),'no panel markup leaks for '.$path);
    }
    $studentJar=['PHPSESSID'=>$studentSid];
    $studentList=http_request('GET','/admin/community',$studentJar);
    ok($studentList['status']===303,'a student session is redirected away from the list',(string)$studentList['status']);
    $studentWrite=http_request('POST','/admin/community/posts/create',$studentJar,['title'=>'نفوذ','body'=>'تلاش غیرمجاز برای انتشار']);
    ok($studentWrite['status']===303,'a student session cannot write',(string)$studentWrite['status']);
    ok((int)q("SELECT COUNT(*) FROM community_posts WHERE title='نفوذ'")->fetchColumn()===0,'the refused write created nothing');

    /* ------------------------------------------------------------------
     * The list
     * --------------------------------------------------------------- */
    echo "list — the whole catalogue with its counters\n";
    $list=http_request('GET','/admin/community',$jar);
    ok($list['status']===200,'the list answers 200',(string)$list['status']);
    ok(str_contains($list['body'],'<title>مدیریت پست‌های انجمن | پنل مدیریت Noventix</title>'),'the list names itself');
    ok(str_contains($list['body'],'مشاهده، بررسی و مدیریت محتوای منتشرشده توسط کاربران انجمن'),'the required description is present');
    ok(str_contains($list['body'],'aria-current="page"'),'the community menu item is active');
    ok(str_contains($list['body'],'کل پست‌ها'),'the total card exists');
    ok(str_contains($list['body'],'کل کامنت‌ها'),'the comments card exists');
    ok(substr_count($list['body'],'class="cc lp-rise"')===0,'no public card markup leaks into the panel');
    ok(str_contains($list['body'],'پست شماره 1'),'the first seeded post is listed');
    ok(str_contains($list['body'],'پست حذف‌شده'),'a removed post is still listed for the owner');
    ok(str_contains($list['body'],'پست مخفی'),'a hidden post is still listed for the owner');
    ok(str_contains($list['body'],'صفحهٔ ۱ از ۲'),'the list is paginated');
    ok(str_contains($list['body'],'href="/admin/community/posts/'.$postIds[22].'"'),'a row links to its detail page');
    ok(str_contains($list['body'],'data-adm-live-form'),'the filters apply without a reload');
    ok(!preg_match('~<[^>]+\sstyle="~',$list['body']),'the list has no inline style');

    $page2=http_request('GET','/admin/community?page=2',$jar);
    ok(str_contains($page2['body'],'صفحهٔ ۲ از ۲'),'the second page is reachable');
    ok(!str_contains($page2['body'],'پست شماره 22'),'the second page does not repeat the first');

    echo "filters — search, status, category and ordering are applied by the server\n";
    $search=http_request('GET','/admin/community?q='.rawurlencode('شماره 7'),$jar);
    ok(str_contains($search['body'],'پست شماره 7'),'a title search finds the post');
    ok(!str_contains($search['body'],'پست شماره 8<'),'the title search excludes other posts');

    $bodySearch=http_request('GET','/admin/community?q='.rawurlencode('بررسی در پنل'),$jar);
    ok(str_contains($bodySearch['body'],'پست شماره 1'),'a body search finds the post');

    $authorSearch=http_request('GET','/admin/community?q='.rawurlencode('سارا'),$jar);
    ok(str_contains($authorSearch['body'],'پستی با این فیلترها پیدا نشد'),'an author with no posts in the seed returns an honest empty state');

    $idSearch=http_request('GET','/admin/community?q='.$postIds[3],$jar);
    ok(str_contains($idSearch['body'],'پست شماره 3'),'an id search finds the post');

    $hidden=http_request('GET','/admin/community?status=hidden',$jar);
    ok(str_contains($hidden['body'],'پست مخفی'),'the hidden filter keeps the hidden post');
    ok(!str_contains($hidden['body'],'پست شماره 1<'),'the hidden filter drops published posts');

    $deleted=http_request('GET','/admin/community?status=deleted',$jar);
    ok(str_contains($deleted['body'],'پست حذف‌شده'),'the removed filter finds the soft-deleted post');

    $category=http_request('GET','/admin/community?category=ai',$jar);
    ok(str_contains($category['body'],'adm-card__count'),'a category filter renders a count');
    ok(!str_contains($category['body'],'پست شماره 2<'),'a category filter drops other categories');

    $withComments=http_request('GET','/admin/community?comments=yes',$jar);
    ok(str_contains($withComments['body'],'پست شماره 1'),'the "has comments" filter keeps the commented post');
    ok(!str_contains($withComments['body'],'پست شماره 5<'),'the "has comments" filter drops a post without comments');

    $engaged=http_request('GET','/admin/community?engaged=yes',$jar);
    ok(str_contains($engaged['body'],'پست شماره 1'),'the engagement filter keeps a post with a like or comment');
    ok(!str_contains($engaged['body'],'پست شماره 5<'),'the engagement filter drops an untouched post');
    $quiet=http_request('GET','/admin/community?engaged=no',$jar);
    ok(!str_contains($quiet['body'],'پست شماره 1<'),'the "no engagement" filter drops the commented post');

    $liked=http_request('GET','/admin/community?csort=likes',$jar);
    ok(strpos($liked['body'],'پست شماره 22')<strpos($liked['body'],'پست شماره 21'),'ordering by likes puts the most liked post first');

    $injection=http_request('GET','/admin/community?q='.rawurlencode("' OR 1=1 --").'&status='.rawurlencode("published' OR 1=1 --"),$jar);
    ok($injection['status']===200,'an injected filter renders normally',(string)$injection['status']);
    ok(str_contains($injection['body'],'پستی با این فیلترها پیدا نشد'),'the injected text is treated as a literal');

    $badDate=http_request('GET','/admin/community?from=2026-13-45',$jar);
    ok(str_contains($badDate['body'],'تاریخ شروع ثبت‌نام معتبر نیست'),'an invalid date is explained');

    /* ------------------------------------------------------------------
     * Detail
     * --------------------------------------------------------------- */
    echo "detail — one post with its thread\n";
    $detail=http_request('GET','/admin/community/posts/'.$postIds[1],$jar);
    ok($detail['status']===200,'the detail page answers 200',(string)$detail['status']);
    ok(str_contains($detail['body'],'پست شماره 1'),'the detail page names the post');
    ok(str_contains($detail['body'],'متن کامل پست شماره 1'),'the full body is shown');
    ok(str_contains($detail['body'],'علی رضایی'),'the author is shown');
    ok(str_contains($detail['body'],'شناسهٔ پست'),'the management facts are shown');
    ok(str_contains($detail['body'],'نظر اول سارا روی پست یک'),'the comments are shown');
    ok(str_contains($detail['body'],'پاسخ علی به سارا'),'the replies are shown under their comment');
    ok(str_contains($detail['body'],'data-adm-dialog-open="adm-community-hide"'),'the hide action is offered');
    ok(str_contains($detail['body'],'data-adm-dialog-open="adm-community-delete"'),'the delete action is offered');
    ok(str_contains($detail['body'],'action="/admin/community/posts/'.$postIds[1].'/comments/'.$commentWithReplies.'/reply"'),'a reply form targets the real comment');
    ok(str_contains($detail['body'],'تغییری ثبت نشده'),'the audit card is honest before any change');

    $missing=http_request('GET','/admin/community/posts/999999',$jar);
    ok($missing['status']===404,'an unknown post answers 404',(string)$missing['status']);

    /* ------------------------------------------------------------------
     * Create
     * --------------------------------------------------------------- */
    echo "create — an owner-written post\n";
    $form=http_request('GET','/admin/community/posts/create',$jar);
    ok($form['status']===200,'the create page answers 200',(string)$form['status']);
    ok(str_contains($form['body'],'ایجاد پست جدید'),'the create page names itself');
    ok(str_contains($form['body'],'مدیریت Noventix'),'the page states who the post is from');
    ok(!str_contains($form['body'],'name="user_id"'),'the form offers no author field');
    $csrf=csrf_from($form['body']);

    $noCsrf=http_request('POST','/admin/community/posts/create',$jar,['title'=>'بدون توکن','body'=>'این درخواست باید رد شود.']);
    ok($noCsrf['status']===419,'a write without a CSRF token is refused',(string)$noCsrf['status']);
    ok((int)q("SELECT COUNT(*) FROM community_posts WHERE title='بدون توکن'")->fetchColumn()===0,'the refused write created nothing');

    $badToken=http_request('POST','/admin/community/posts/create',$jar,['csrf'=>str_repeat('b',64),'title'=>'توکن غلط','body'=>'این درخواست باید رد شود.']);
    ok($badToken['status']===419,'a write with a wrong CSRF token is refused',(string)$badToken['status']);

    $invalid=http_request('POST','/admin/community/posts/create',$jar,['csrf'=>$csrf,'title'=>'کم','body'=>'کوتاه']);
    ok($invalid['status']===200,'an invalid form is answered with the form',(string)$invalid['status']);
    ok(str_contains($invalid['body'],'فرم کامل نشد'),'the invalid form explains itself');
    ok((int)q("SELECT COUNT(*) FROM community_posts WHERE title='کم'")->fetchColumn()===0,'the invalid form created nothing');

    $createdPost=http_request('POST','/admin/community/posts/create',$jar,[
        'csrf'=>$csrf,'title'=>'اطلاعیهٔ مدیریتی','body'=>'این پست از طرف مدیریت انجمن منتشر شده است.','kind'=>'discussion','category'=>'general','status'=>'published',
    ]);
    ok($createdPost['status']===303,'a valid create redirects',(string)$createdPost['status']);
    $newPost=(int)q("SELECT id FROM community_posts WHERE title='اطلاعیهٔ مدیریتی'")->fetchColumn();
    ok($newPost>0,'the post is stored');
    $newRow=q('SELECT user_id,admin_account_id,status,created_at FROM community_posts WHERE id=?',[$newPost])->fetch();
    ok($newRow['user_id']===null,'an owner post has no member author');
    ok((int)$newRow['admin_account_id']===$adminId,'an owner post names the signed-in admin account');
    ok($newRow['status']==='published','the post is published');
    ok(str_contains($createdPost['location'],'done=created'),'the redirect carries the outcome');

    $feed=http_request('GET','/community/feed',$jar);
    ok(str_contains($feed['body'],'اطلاعیهٔ مدیریتی'),'the new post appears in the public feed');
    ok(str_contains($feed['body'],'مدیریت Noventix'),'the feed shows the management identity');
    ok(str_contains($feed['body'],'cf-admin-badge'),'the feed marks the post as management');
    $publicPost=http_request('GET','/community/post/'.$newPost,$jar);
    ok($publicPost['status']===200,'the public post page answers 200',(string)$publicPost['status']);
    ok(str_contains($publicPost['body'],'این پست از طرف مدیریت انجمن منتشر شده است.'),'the public page shows the body');

    /* ------------------------------------------------------------------
     * Edit
     * --------------------------------------------------------------- */
    echo "edit — the author and the publication date are preserved\n";
    $editPage=http_request('GET','/admin/community/posts/'.$newPost.'/edit',$jar);
    ok($editPage['status']===200,'the edit page answers 200',(string)$editPage['status']);
    ok(str_contains($editPage['body'],'value="اطلاعیهٔ مدیریتی"'),'the current title is loaded into the form');
    $editCsrf=csrf_from($editPage['body']);
    $createdAt=(string)$newRow['created_at'];

    $edited=http_request('POST','/admin/community/posts/'.$newPost,$jar,[
        'csrf'=>$editCsrf,'title'=>'اطلاعیهٔ اصلاح‌شده','body'=>'متن اصلاح‌شده توسط مدیریت انجمن.','kind'=>'discussion','category'=>'general',
    ]);
    ok($edited['status']===303,'a valid edit redirects',(string)$edited['status']);
    $afterEdit=q('SELECT user_id,admin_account_id,title,created_at,updated_at FROM community_posts WHERE id=?',[$newPost])->fetch();
    ok($afterEdit['title']==='اطلاعیهٔ اصلاح‌شده','the title is saved');
    ok($afterEdit['user_id']===null && (int)$afterEdit['admin_account_id']===$adminId,'the author is unchanged');
    ok((string)$afterEdit['created_at']===$createdAt,'the publication date is unchanged');
    ok($afterEdit['updated_at']!==null,'the edit is timestamped');
    ok((int)q("SELECT COUNT(*) FROM admin_audit_log WHERE event='admin.community.post.update' AND detail LIKE '%\"post_id\":".$newPost."%'")->fetchColumn()===1,'the edit is audited');

    $xss=http_request('POST','/admin/community/posts/'.$newPost,$jar,[
        'csrf'=>$editCsrf,'title'=>'<script>alert(1)</script>','body'=>'متن <b>تست</b> امنیت.','kind'=>'discussion','category'=>'general',
    ]);
    ok($xss['status']===303,'a title with markup is accepted as text',(string)$xss['status']);
    $publicXss=http_request('GET','/community/post/'.$newPost,$jar);
    ok(!str_contains($publicXss['body'],'<script>alert(1)</script>'),'the public page escapes the title');
    ok(str_contains($publicXss['body'],'&lt;script&gt;alert(1)&lt;/script&gt;'),'the title is printed as text');
    $adminXss=http_request('GET','/admin/community/posts/'.$newPost,$jar);
    ok(!str_contains($adminXss['body'],'<script>alert(1)</script>'),'the panel escapes the title too');
    // Put the readable title back for the remaining assertions.
    http_request('POST','/admin/community/posts/'.$newPost,$jar,[
        'csrf'=>$editCsrf,'title'=>'اطلاعیهٔ اصلاح‌شده','body'=>'متن اصلاح‌شده توسط مدیریت انجمن.','kind'=>'discussion','category'=>'general',
    ]);

    /* ------------------------------------------------------------------
     * Hide, publish, delete, restore
     * --------------------------------------------------------------- */
    echo "hide and delete — the public consequences are real\n";
    $hide=http_request('POST','/admin/community/posts/'.$newPost.'/hide',$jar,['csrf'=>$editCsrf]);
    ok($hide['status']===303,'hiding redirects',(string)$hide['status']);
    ok((string)q('SELECT status FROM community_posts WHERE id=?',[$newPost])->fetchColumn()==='hidden','the post is hidden');
    $feedAfterHide=http_request('GET','/community/feed',$jar);
    ok(!str_contains($feedAfterHide['body'],'اطلاعیهٔ اصلاح‌شده'),'a hidden post leaves the public feed');
    $publicAfterHide=http_request('GET','/community/post/'.$newPost,$jar);
    ok($publicAfterHide['status']===404,'a hidden post answers 404 on its direct link',(string)$publicAfterHide['status']);
    $adminAfterHide=http_request('GET','/admin/community/posts/'.$newPost,$jar);
    ok(str_contains($adminAfterHide['body'],'اطلاعیهٔ اصلاح‌شده'),'the panel still shows the hidden post');
    ok(str_contains($adminAfterHide['body'],'این پست مخفی است'),'the panel explains that it is hidden');

    $publish=http_request('POST','/admin/community/posts/'.$newPost.'/publish',$jar,['csrf'=>$editCsrf]);
    ok($publish['status']===303,'publishing redirects',(string)$publish['status']);
    ok(str_contains(http_request('GET','/community/feed',$jar)['body'],'اطلاعیهٔ اصلاح‌شده'),'a republished post returns to the feed');

    $delete=http_request('POST','/admin/community/posts/'.$postIds[1].'/delete',$jar,['csrf'=>$editCsrf]);
    ok($delete['status']===303,'deleting redirects',(string)$delete['status']);
    $deletedRow=q('SELECT status,deleted_at,deleted_by FROM community_posts WHERE id=?',[$postIds[1]])->fetch();
    ok($deletedRow['deleted_at']!==null,'the post is soft-deleted');
    ok($deletedRow['status']==='published','the stored status is untouched by the removal');
    ok($deletedRow['deleted_by']===null,'an owner removal is attributed through the audit log, not a member id');
    ok((int)q('SELECT COUNT(*) FROM community_replies WHERE post_id=?',[$postIds[1]])->fetchColumn()===4,'the comments keep their post');
    ok(http_request('GET','/community/post/'.$postIds[1],$jar)['status']===404,'a removed post answers 404 publicly');
    ok(!str_contains(http_request('GET','/community/feed',$jar)['body'],'پست شماره 1<'),'a removed post leaves the feed');
    ok(str_contains(http_request('GET','/admin/community/posts/'.$postIds[1],$jar)['body'],'این پست حذف شده است'),'the panel still manages the removed post');
    ok((int)q("SELECT COUNT(*) FROM admin_audit_log WHERE event='admin.community.post.delete'")->fetchColumn()===1,'the removal is audited');

    $restore=http_request('POST','/admin/community/posts/'.$postIds[1].'/restore',$jar,['csrf'=>$editCsrf]);
    ok($restore['status']===303,'restoring redirects',(string)$restore['status']);
    ok(http_request('GET','/community/post/'.$postIds[1],$jar)['status']===200,'a restored post is public again');
    ok((int)q("SELECT COUNT(*) FROM admin_audit_log WHERE event='admin.community.post.restore'")->fetchColumn()===1,'the restore is audited');

    /* ------------------------------------------------------------------
     * Comments
     * --------------------------------------------------------------- */
    echo "comments — the owner replies and moderates in the thread\n";
    $reply=http_request('POST','/admin/community/posts/'.$postIds[1].'/comments/'.$commentWithReplies.'/reply',$jar,[
        'csrf'=>$editCsrf,'body'=>'پاسخ رسمی مدیریت به این گفت‌وگو.',
    ]);
    ok($reply['status']===303,'the reply redirects',(string)$reply['status']);
    $replyRow=q('SELECT user_id,admin_account_id,parent_id,body FROM community_replies WHERE body=?',['پاسخ رسمی مدیریت به این گفت‌وگو.'])->fetch();
    ok($replyRow!==false,'the reply is stored');
    ok($replyRow['user_id']===null && (int)$replyRow['admin_account_id']===$adminId,'the reply is authored by the admin account');
    ok((int)$replyRow['parent_id']===$commentWithReplies,'the reply is attached to the right parent');
    $publicThread=http_request('GET','/community/post/'.$postIds[1],$jar);
    ok(str_contains($publicThread['body'],'پاسخ رسمی مدیریت به این گفت‌وگو.'),'the reply appears on the public post page');
    ok(str_contains($publicThread['body'],'cp-admin-badge'),'the public reply carries the management mark');
    $notified=(int)q("SELECT COUNT(*) FROM community_replies r INNER JOIN community_posts p ON p.id=r.post_id WHERE p.user_id=? AND r.admin_account_id IS NOT NULL",[$ali])->fetchColumn();
    ok($notified>=1,'the owner reply is visible to the post author notification query');
    ok((int)q("SELECT COUNT(*) FROM admin_audit_log WHERE event='admin.community.comment.reply'")->fetchColumn()===1,'the reply is audited');

    $leafDelete=http_request('POST','/admin/community/posts/'.$postIds[1].'/comments/'.$leafComment.'/delete',$jar,['csrf'=>$editCsrf]);
    ok($leafDelete['status']===303,'deleting a leaf comment redirects',(string)$leafDelete['status']);
    ok((int)q('SELECT COUNT(*) FROM community_replies WHERE id=?',[$leafComment])->fetchColumn()===0,'a comment with no replies is removed outright');

    $parentDelete=http_request('POST','/admin/community/posts/'.$postIds[1].'/comments/'.$commentWithReplies.'/delete',$jar,['csrf'=>$editCsrf]);
    ok($parentDelete['status']===303,'deleting a parent comment redirects',(string)$parentDelete['status']);
    $parentRow=q('SELECT body,deleted_at FROM community_replies WHERE id=?',[$commentWithReplies])->fetch();
    ok($parentRow['deleted_at']!==null,'a comment with replies is soft-deleted');
    ok($parentRow['body']==='','its text is cleared');
    ok((int)q('SELECT COUNT(*) FROM community_replies WHERE parent_id=?',[$commentWithReplies])->fetchColumn()===3,'the replies keep their parent');
    ok(str_contains(http_request('GET','/community/post/'.$postIds[1],$jar)['body'],'این نظر حذف شده است'),'the public thread shows the deleted marker');

    $idor=http_request('POST','/admin/community/posts/'.$postIds[1].'/comments/'.$otherPostComment.'/delete',$jar,['csrf'=>$editCsrf]);
    ok($idor['status']===404,'a comment from another post is refused',(string)$idor['status']);
    ok((int)q('SELECT COUNT(*) FROM community_replies WHERE id=?',[$otherPostComment])->fetchColumn()===1,'the other post comment is untouched');
    $idorReply=http_request('POST','/admin/community/posts/'.$postIds[1].'/comments/'.$otherPostComment.'/reply',$jar,['csrf'=>$editCsrf,'body'=>'پاسخ به نظر پست دیگر']);
    ok($idorReply['status']===404,'a reply to another post comment is refused',(string)$idorReply['status']);
    ok((int)q("SELECT COUNT(*) FROM community_replies WHERE body='پاسخ به نظر پست دیگر'")->fetchColumn()===0,'the refused reply created nothing');

    /* ------------------------------------------------------------------
     * Rules and audit
     * --------------------------------------------------------------- */
    echo "rules and audit\n";
    $rules=http_request('GET','/admin/community/rules',$jar);
    ok($rules['status']===200,'the rules page answers 200',(string)$rules['status']);
    ok(substr_count($rules['body'],'adm-rules__item')===8,'the eight rules are shown');
    ok(str_contains($rules['body'],'احترام به سایر اعضا الزامی است.'),'the first rule is the required text');
    ok(str_contains($rules['body'],'تبلیغات نامرتبط خودداری کنند.'),'the last rule is the required text');

    $audit=http_request('GET','/admin/community/posts/'.$newPost,$jar);
    ok(str_contains($audit['body'],'ایجاد پست مدیریتی'),'the audit card lists the creation');
    ok(str_contains($audit['body'],'ویرایش پست'),'the audit card lists the edit');
    $auditDetail=(string)q("SELECT detail FROM admin_audit_log WHERE event LIKE 'admin.community.%' LIMIT 1")->fetchColumn();
    ok(!preg_match('~password|token|csrf~i',$auditDetail),'the audit detail holds no secret');

    /* ------------------------------------------------------------------
     * Public regression
     * --------------------------------------------------------------- */
    echo "regression — the public community still works\n";
    $feed=http_request('GET','/community/feed',$jar);
    ok($feed['status']===200,'the feed answers 200',(string)$feed['status']);
    ok(str_contains($feed['body'],'پست شماره 20'),'member posts still reach the feed');
    ok(!str_contains($feed['body'],'پست مخفی'),'a hidden post is absent from the feed');
    $memberPost=http_request('GET','/community/post/'.$postIds[5],$jar);
    ok($memberPost['status']===200,'a member post page answers 200',(string)$memberPost['status']);
    ok(str_contains($memberPost['body'],'علی رضایی'),'a member post still names its author');
    ok(!str_contains($memberPost['body'],'cp-admin-badge'),'a member post carries no management mark');
    $memberList=http_request('GET','/dashboard/community',$studentJar);
    ok($memberList['status']===200,'the member panel community page still answers 200',(string)$memberList['status']);

    $serverLog=(string)@file_get_contents($log);
    ok(!preg_match('~PHP (Warning|Notice|Fatal|Parse)~',$serverLog),'the server log has no PHP warning',substr($serverLog,0,300));
} catch (Throwable $e) {
    $fail++;
    echo '  FAIL suite aborted — '.$e->getMessage()."\n";
} finally {
    echo "\n$pass passed, $fail failed\n";
    echo "log: $log\n";
}
exit($fail===0 ? 0 : 1);
