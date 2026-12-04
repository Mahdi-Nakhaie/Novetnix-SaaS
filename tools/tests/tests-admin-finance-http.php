<?php
declare(strict_types=1);

/*
 * End-to-end HTTP suite for the finance module.
 *
 * The real application runs on a loopback port with its own database, so every
 * request goes through public/index.php and the owner guard. The suite covers
 * the owner-only pages, the filters, the transaction and subscription detail
 * pages, the CSV export, the manual renewal with its CSRF check and audit row,
 * and the paths that must stay closed. No order is ever marked paid here: the
 * only writes the module allows are a subscription renewal.
 *
 *   APP_ROOT=/var/www/noventix php tools/tests/tests-admin-finance-http.php
 */

define('ROOT',getenv('APP_ROOT') ?: '/var/www/noventix');
$work=sys_get_temp_dir().'/nv-finance-http-'.bin2hex(random_bytes(4));
$dbPath=getenv('FINANCE_HTTP_DB') ?: $work.'/db.sqlite';
$sessionDir=$work.'/sessions';
$port=(int)(getenv('FINANCE_HTTP_PORT') ?: (10100+random_int(0,250)));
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
    ok($got===$want,$label,'got '.var_export($got,true));
}

putenv('DB_DSN=sqlite:'.$dbPath);
putenv('ADMIN_BOOTSTRAP_KEY='.$bootstrapKey);
putenv('PAYMENT_SANDBOX=1');
require ROOT.'/src/app.php';

$tz=admin_timezone();
$today=new DateTimeImmutable('today',$tz);
function local_utc(int $daysAgo,int $hour=12): string {
    global $today;
    return (new DateTimeImmutable($today->modify(($daysAgo>=0?'-':'').abs($daysAgo).' days')->format('Y-m-d').' '.str_pad((string)$hour,2,'0',STR_PAD_LEFT).':00:00',admin_timezone()))
        ->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
}
function seed_user(string $name,string $phone): int {
    q('INSERT INTO users(name,phone,role,created_at) VALUES (?,?,?,?)',[$name,$phone,'student',local_utc(90)]);
    return (int)db()->lastInsertId();
}
function seed_order(array $o): int {
    q('INSERT INTO payment_orders(user_id,plan,amount_rial,amount_toman,request_key,status,authority,ref_id,subscription_id,cart_json,created_at,paid_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)',[
        $o['user_id'],$o['plan'],$o['amount_rial'],$o['amount_toman'] ?? null,$o['request_key'],$o['status'],
        $o['authority'] ?? null,$o['ref_id'] ?? null,$o['subscription_id'] ?? null,
        isset($o['cart']) ? json_encode($o['cart'],JSON_UNESCAPED_UNICODE) : null,
        $o['created_at'],$o['paid_at'] ?? null,
    ]);
    return (int)db()->lastInsertId();
}
function seed_subscription(int $userId,string $plan,string $status,int $startsDaysAgo,int $expiresInDays): int {
    q('INSERT INTO subscriptions(user_id,plan,status,starts_at,expires_at) VALUES (?,?,?,?,?)',[$userId,$plan,$status,local_utc($startsDaysAgo),local_utc(-$expiresInDays)]);
    return (int)db()->lastInsertId();
}

$ali=seed_user('علی رضایی','09121110001');
$sara=seed_user('سارا محمدی','09121110002');
$sub1=seed_subscription($ali,'pro','active',2,28);
$sub2=seed_subscription($sara,'pro','expired',60,-30);
$proPaid=seed_order(['user_id'=>$ali,'plan'=>'pro','amount_rial'=>89900000,'request_key'=>'h1','status'=>'paid','authority'=>'Saaaa','ref_id'=>'111111111','subscription_id'=>$sub1,'created_at'=>local_utc(2),'paid_at'=>local_utc(2)]);
$coursePaid=seed_order(['user_id'=>$sara,'plan'=>'cart','amount_rial'=>49000000,'amount_toman'=>4900000,'request_key'=>'h2','status'=>'paid','authority'=>'Sbbbb','ref_id'=>'222222222','cart'=>[['key'=>'course:ai-foundations','type'=>'course','slug'=>'ai-foundations','title'=>'ورود به هوش مصنوعی','price'=>4900000]],'created_at'=>local_utc(6),'paid_at'=>local_utc(6)]);
$failed=seed_order(['user_id'=>$sara,'plan'=>'pro','amount_rial'=>89900000,'request_key'=>'h3','status'=>'request_failed','created_at'=>local_utc(3)]);

function session_file(string $dir,string $sid,array $data): void {
    ini_set('session.save_path',$dir);
    ini_set('session.use_cookies','0');
    ini_set('session.cache_limiter','');
    session_id($sid);
    @session_start();
    $_SESSION=$data;
    session_write_close();
}
$studentSid='finsid'.bin2hex(random_bytes(5));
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
function has_header(array $response,string $needle): bool {
    return stripos($response['headers'],$needle)!==false;
}
function json_of(string $body): array {
    $decoded=json_decode($body,true);
    return is_array($decoded) ? $decoded : [];
}
function day(int $offset): string {
    global $today;
    return $today->modify(($offset>=0?'+':'').$offset.' days')->format('Y-m-d');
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
    $anonymous=$jar; unset($anonymous['noventix_admin']);

    foreach (['/admin/revenue','/admin/subscriptions','/admin/subscriptions/'.$sub1,'/admin/revenue/'.$proPaid,'/admin/revenue/export?what=transactions'] as $path) {
        $response=http_request('GET',$path,$anonymous);
        ok($response['status']===303,'an anonymous request to '.$path.' is sent to the gate',(string)$response['status']);
        ok(!str_contains($response['body'],'adm-sidebar'),'no panel markup leaks for '.$path);
    }
    $studentJar=['PHPSESSID'=>$studentSid];
    $studentFinance=http_request('GET','/admin/revenue',$studentJar);
    ok($studentFinance['status']===303,'a student session is redirected away from the finance pages',(string)$studentFinance['status']);
    $studentExport=http_request('GET','/admin/revenue/export?what=transactions',$studentJar);
    ok($studentExport['status']===303,'a student session cannot export the finance data',(string)$studentExport['status']);

    echo "dashboard — real figures, no invented ones\n";
    $revenue=http_request('GET','/admin/revenue?range=30d',$jar);
    ok($revenue['status']===200,'the revenue page answers 200',(string)$revenue['status']);
    ok(str_contains($revenue['body'],'<title>درآمد و گزارش مالی | پنل مدیریت Noventix</title>'),'the revenue page names itself');
    ok(str_contains($revenue['body'],'data-adm-metric="total_revenue"'),'the total revenue card is rendered');
    ok(str_contains($revenue['body'],'data-adm-metric="course_revenue"'),'the course revenue card is rendered');
    ok(str_contains($revenue['body'],'data-adm-metric="refunded_amount"'),'the refund card is rendered');
    ok(str_contains($revenue['body'],'adm-metric__na'),'the unsupported refund shows a dash');
    ok(substr_count($revenue['body'],'data-adm-chart=')===6,'six charts are rendered',(string)substr_count($revenue['body'],'data-adm-chart='));
    ok(str_contains($revenue['body'],'تفکیک و تطبیق درآمد'),'the reconciliation is rendered');
    ok(str_contains($revenue['body'],'aria-current="page"'),'the revenue menu item is active');
    ok(has_header($revenue,'Cache-Control: private, no-store'),'the revenue page is never cached');
    ok(!preg_match('~<[^>]+\sstyle="~',$revenue['body']),'the revenue page has no inline style');
    ok(!str_contains($revenue['body'],$phone),'the owner phone is not printed');
    ok(!str_contains($revenue['body'],'payment_orders'),'no table name is printed');

    // The rendered figures must equal the service, and the service must equal
    // a direct count over the seeded rows.
    $range=admin_range_parse(['range'=>'30d']);
    $metrics=finance_metrics($range);
    [$from,$to]=admin_range_bounds($range);
    $reference=(int)q("SELECT COALESCE(SUM(COALESCE(amount_toman,amount_rial/10)),0) FROM payment_orders WHERE status='paid' AND COALESCE(paid_at,created_at)>=? AND COALESCE(paid_at,created_at)<?",[$from,$to])->fetchColumn();
    same($metrics['total_revenue']['value'],$reference,'the revenue card equals a direct sum over the paid rows');
    same($metrics['total_revenue']['value'],13890000,'the seeded paid orders add up');
    same($metrics['subscription_revenue']['value'],8990000,'subscription revenue is the Pro payment');
    same($metrics['course_revenue']['value'],4900000,'course revenue is the course payment');
    same($metrics['failed_payments']['value'],1,'the failed order is counted as a failure');
    same($metrics['active_pro']['value'],1,'one subscription is valid right now');
    ok(str_contains($revenue['body'],'۱۳٬۸۹۰٬۰۰۰ تومان'),'the total is printed in Persian Toman');

    echo "range — every preset is a working page and a working payload\n";
    // The regression this guards: each of these used to end in "data not
    // loaded". The page must render, and the JSON the range control fetches
    // must carry the same numbers for the same range.
    $presetQueries=['today','yesterday','7d','30d','90d','this_month','last_month'];
    foreach ($presetQueries as $preset) {
        $page=http_request('GET','/admin/revenue?range='.$preset,$jar);
        ok($page['status']===200,'the '.$preset.' page answers 200',(string)$page['status']);
        ok(str_contains($page['body'],'data-adm-metric="total_revenue"'),'the '.$preset.' page renders its cards');
        ok(!str_contains($page['body'],'گزارش مالی بارگذاری نشد'),'the '.$preset.' page is not a load failure');
        $api=http_request('GET','/admin/api/revenue?range='.$preset,$jar);
        ok($api['status']===200,'the '.$preset.' payload answers 200',(string)$api['status']);
        $json=json_of($api['body']);
        same($json['range']['key'] ?? '',$preset,'the '.$preset.' payload names its range');
        ok(isset($json['series']['charts']['revenue']),'the '.$preset.' payload carries the revenue chart');
        $range=admin_range_parse(['range'=>$preset]);
        same($json['metrics']['total_revenue']['value'] ?? null,finance_revenue_summary($range)['total'],'the '.$preset.' payload total equals the page total');
        $expectedBuckets=(int)(new DateTimeImmutable($range['from_date']))->diff(new DateTimeImmutable($range['to_date']))->days+1;
        same(count($json['series']['labels'] ?? []),$expectedBuckets,'the '.$preset.' payload has one bucket per day');
        same(array_sum($json['series']['charts']['revenue']),$json['metrics']['total_revenue']['value'],'the '.$preset.' chart sums to its card');
    }

    $custom=http_request('GET','/admin/revenue?range=custom&from='.day(-45).'&to='.day(-15),$jar);
    ok($custom['status']===200,'a long custom range renders',(string)$custom['status']);
    ok(str_contains($custom['body'],'value="'.day(-45).'"'),'the custom start is kept');
    ok(str_contains($custom['body'],'value="'.day(-15).'"'),'the custom end is kept');
    $customApi=http_request('GET','/admin/api/revenue?range=custom&from='.day(-45).'&to='.day(-15),$jar);
    ok($customApi['status']===200,'the custom payload answers 200',(string)$customApi['status']);
    same(count(json_of($customApi['body'])['series']['labels'] ?? []),31,'a thirty-one day custom window has thirty-one buckets');

    $badApi=http_request('GET','/admin/api/revenue?range=custom&from=2026-13-40&to='.day(0),$jar);
    ok($badApi['status']===400,'an invalid custom range is refused with 400',(string)$badApi['status']);
    same(json_of($badApi['body'])['error'] ?? '','invalid_range','the refusal names the invalid range');
    $anonApi=http_request('GET','/admin/api/revenue?range=30d',$anonymous);
    ok($anonApi['status']===401,'the payload refuses an anonymous caller',(string)$anonApi['status']);

    $emptyRange=http_request('GET','/admin/revenue?range=custom&from='.day(-200).'&to='.day(-190),$jar);
    ok(str_contains($emptyRange['body'],'در این بازه تراکنشی ثبت نشده است'),'an empty range says so instead of failing');
    ok(!str_contains($emptyRange['body'],'گزارش مالی بارگذاری نشد'),'an empty range is not a load failure');

    $todayPage=http_request('GET','/admin/revenue?range=today',$jar);
    ok($todayPage['status']===200 && str_contains($todayPage['body'],'aria-current="true"'),'the today preset renders and is marked');
    $badRange=http_request('GET','/admin/revenue?range=custom&from=2026-05-10&to=2026-05-01',$jar);
    ok($badRange['status']===200,'a rejected range still renders the page',(string)$badRange['status']);
    ok(str_contains($badRange['body'],'role="alert"'),'the rejected range explains itself');

    echo "transactions — filters applied in SQL\n";
    $tx=http_request('GET','/admin/revenue?tab=transactions',$jar);
    ok($tx['status']===200,'the transactions tab answers 200',(string)$tx['status']);
    ok(str_contains($tx['body'],'#'.$proPaid),'a paid order is listed');
    ok(str_contains($tx['body'],'درگاه آزمایشی'),'the sandbox gateway is named');
    ok(str_contains($tx['body'],'href="/admin/revenue/'.$proPaid.'"'),'the row links to its detail page');
    $paidOnly=http_request('GET','/admin/revenue?tab=transactions&status=paid',$jar);
    ok(str_contains($paidOnly['body'],'href="/admin/revenue/'.$proPaid.'"'),'the paid filter keeps the paid order');
    ok(!str_contains($paidOnly['body'],'href="/admin/revenue/'.$failed.'"'),'the paid filter drops the failed order');
    $failedOnly=http_request('GET','/admin/revenue?tab=transactions&status=failed',$jar);
    ok(str_contains($failedOnly['body'],'href="/admin/revenue/'.$failed.'"'),'the failed filter keeps the failed order');
    ok(!str_contains($failedOnly['body'],'href="/admin/revenue/'.$proPaid.'"'),'the failed filter drops the paid order');
    $courseOnly=http_request('GET','/admin/revenue?tab=transactions&kind=course',$jar);
    ok(str_contains($courseOnly['body'],'href="/admin/revenue/'.$coursePaid.'"'),'the course filter keeps the course order');
    ok(!str_contains($courseOnly['body'],'href="/admin/revenue/'.$proPaid.'"'),'the course filter drops the subscription order');
    $bySearch=http_request('GET','/admin/revenue?tab=transactions&q='.rawurlencode('سارا'),$jar);
    ok(str_contains($bySearch['body'],'سارا محمدی'),'a name search finds that user orders');
    ok(!str_contains($bySearch['body'],'علی رضایی'),'the name search drops the other user');
    $byRef=http_request('GET','/admin/revenue?tab=transactions&q=222222222',$jar);
    ok(str_contains($byRef['body'],'href="/admin/revenue/'.$coursePaid.'"'),'a reference search finds the order');
    $byAmount=http_request('GET','/admin/revenue?tab=transactions&min=8000000&max=9000000',$jar);
    ok(str_contains($byAmount['body'],'href="/admin/revenue/'.$proPaid.'"'),'the amount window keeps the Pro order');
    ok(!str_contains($byAmount['body'],'href="/admin/revenue/'.$coursePaid.'"'),'the amount window drops the cheaper order');
    $injection=http_request('GET','/admin/revenue?tab=transactions&q='.rawurlencode("' OR 1=1 --"),$jar);
    ok(str_contains($injection['body'],'تراکنشی با این فیلترها نیست'),'an injected search matches nothing');
    same((int)q('SELECT COUNT(*) FROM payment_orders')->fetchColumn(),3,'no request wrote to the order table');

    echo "detail — the transaction page\n";
    $detail=http_request('GET','/admin/revenue/'.$proPaid,$jar);
    ok($detail['status']===200,'the transaction detail answers 200',(string)$detail['status']);
    ok(str_contains($detail['body'],'اطلاعات تراکنش'),'the facts are rendered');
    ok(str_contains($detail['body'],'اقلام سفارش'),'the items are rendered');
    ok(str_contains($detail['body'],'اشتراک مرتبط'),'the linked subscription is rendered');
    ok(str_contains($detail['body'],'این صفحه فقط می‌خواند'),'the page states it cannot change a payment');
    ok(str_contains($detail['body'],'adm-breadcrumb'),'the detail has a breadcrumb');
    ok(!str_contains($detail['body'],'authority'),'the raw authority is not printed');
    ok(!str_contains($detail['body'],'password'),'no credential is printed');
    $missing=http_request('GET','/admin/revenue/999999',$jar);
    ok($missing['status']===404,'an unknown order answers 404',(string)$missing['status']);
    $malformed=http_request('GET','/admin/revenue/abc',$jar);
    ok($malformed['status']===404,'a non-numeric id answers 404',(string)$malformed['status']);

    echo "subscriptions — list, filters and detail\n";
    $subs=http_request('GET','/admin/subscriptions',$jar);
    ok($subs['status']===200,'the subscriptions page answers 200',(string)$subs['status']);
    ok(str_contains($subs['body'],'<title>اشتراک‌ها | پنل مدیریت Noventix</title>'),'the page names itself');
    ok(str_contains($subs['body'],'علی رضایی'),'the active subscription is listed');
    ok(str_contains($subs['body'],'فعال'),'its state is shown');
    ok(str_contains($subs['body'],'منقضی'),'the expired subscription is shown too');
    ok(str_contains($subs['body'],'name="plan"'),'the plan filter is rendered');
    $activeSubs=http_request('GET','/admin/subscriptions?status=active',$jar);
    ok(str_contains($activeSubs['body'],'علی رضایی'),'the active filter keeps the valid subscription');
    ok(!str_contains($activeSubs['body'],'سارا محمدی'),'the active filter drops the expired one');
    $expiredSubs=http_request('GET','/admin/subscriptions?status=expired',$jar);
    ok(str_contains($expiredSubs['body'],'سارا محمدی'),'the expired filter keeps the expired one');
    $byName=http_request('GET','/admin/subscriptions?q='.rawurlencode('سارا'),$jar);
    ok(str_contains($byName['body'],'سارا محمدی'),'a name search finds the subscription');
    $noPlan=http_request('GET','/admin/subscriptions?plan=free',$jar);
    ok(str_contains($noPlan['body'],'اشتراکی با این فیلترها نیست'),'a plan nobody bought returns the empty state');

    $subDetail=http_request('GET','/admin/subscriptions/'.$sub1,$jar);
    ok($subDetail['status']===200,'the subscription detail answers 200',(string)$subDetail['status']);
    ok(str_contains($subDetail['body'],'اطلاعات اشتراک'),'the facts are rendered');
    ok(str_contains($subDetail['body'],'پرداخت مرتبط'),'the linked payment is rendered');
    ok(str_contains($subDetail['body'],'adm-subscription-renew-form'),'the renewal form is rendered');
    ok(str_contains($subDetail['body'],'action="/admin/subscriptions/'.$sub1.'/renew"'),'the form targets the subscription');
    ok(str_contains($subDetail['body'],'href="/admin/revenue/'.$proPaid.'"'),'the payment links back to the order');
    $missingSub=http_request('GET','/admin/subscriptions/999999',$jar);
    ok($missingSub['status']===404,'an unknown subscription answers 404',(string)$missingSub['status']);

    /* ------------------------------------------------------------------
     * Manual renewal
     * --------------------------------------------------------------- */
    echo "renew — CSRF, validation, audit and no payment row\n";
    $csrf=csrf_from($subDetail['body']);
    ok(strlen($csrf)===64,'the detail page carries a CSRF token');
    $ordersBefore=(int)q('SELECT COUNT(*) FROM payment_orders')->fetchColumn();
    $beforeExpiry=(string)q('SELECT expires_at FROM subscriptions WHERE id=?',[$sub1])->fetchColumn();
    $noToken=http_request('POST','/admin/subscriptions/'.$sub1.'/renew',$jar,['reason'=>'دلیل تست']);
    ok($noToken['status']===419,'a renewal without a token is refused',(string)$noToken['status']);
    same((string)q('SELECT expires_at FROM subscriptions WHERE id=?',[$sub1])->fetchColumn(),$beforeExpiry,'the refused request changed nothing');
    $short=http_request('POST','/admin/subscriptions/'.$sub1.'/renew',$jar,['csrf'=>$csrf,'reason'=>'ab']);
    ok(str_contains($short['location'],'done=invalid'),'a short reason is refused');
    same((string)q('SELECT expires_at FROM subscriptions WHERE id=?',[$sub1])->fetchColumn(),$beforeExpiry,'a short reason changes nothing');
    $renew=http_request('POST','/admin/subscriptions/'.$sub1.'/renew',$jar,['csrf'=>$csrf,'reason'=>'پرداخت خارج از درگاه تأیید شد']);
    ok($renew['status']===303,'a valid renewal redirects',(string)$renew['status']);
    ok(str_contains($renew['location'],'done=renewed'),'the redirect marks the renewal');
    $afterExpiry=(string)q('SELECT expires_at FROM subscriptions WHERE id=?',[$sub1])->fetchColumn();
    ok($afterExpiry>$beforeExpiry,'the expiry moved forward');
    same(gmdate('Y-m-d H:i:s',(strtotime($beforeExpiry.' UTC') ?: 0)+BILLING_PERIOD_DAYS*86400),$afterExpiry,'the expiry moved exactly one period');
    same((int)q('SELECT COUNT(*) FROM payment_orders')->fetchColumn(),$ordersBefore,'a manual renewal writes no payment order');
    $audit=q("SELECT detail FROM admin_audit_log WHERE event='admin.subscription.renew' ORDER BY id DESC LIMIT 1")->fetch();
    ok($audit!==false,'the renewal is audited');
    ok($audit!==false && str_contains((string)$audit['detail'],'"subscription_id":'.$sub1),'the audit row names the subscription');
    ok($audit!==false && str_contains((string)$audit['detail'],'پرداخت خارج از درگاه'),'the audit row keeps the reason');
    $afterPage=http_request('GET','/admin/subscriptions/'.$sub1.'?done=renewed',$jar);
    ok(str_contains($afterPage['body'],'اشتراک تمدید شد'),'the success notice is rendered');
    ok(str_contains($afterPage['body'],'دستی'),'the renewal is marked as manual');
    $unknown=http_request('POST','/admin/subscriptions/999999/renew',$jar,['csrf'=>$csrf,'reason'=>'دلیل معتبر']);
    ok($unknown['status']===404,'an unknown subscription answers 404',(string)$unknown['status']);
    $unknownAction=http_request('POST','/admin/subscriptions/'.$sub1.'/delete',$jar,['csrf'=>$csrf]);
    ok($unknownAction['status']===404,'an unregistered action answers 404',(string)$unknownAction['status']);
    same((int)q('SELECT COUNT(*) FROM subscriptions')->fetchColumn(),2,'no subscription was deleted');

    /* ------------------------------------------------------------------
     * CSV
     * --------------------------------------------------------------- */
    echo "csv — owner-only, filtered and defused\n";
    $export=http_request('GET','/admin/revenue/export?what=transactions&status=paid',$jar);
    ok($export['status']===200,'the export answers 200',(string)$export['status']);
    ok(has_header($export,'Content-Type: text/csv'),'the export is a CSV');
    ok(has_header($export,'Content-Disposition: attachment'),'the export downloads instead of rendering');
    ok(str_starts_with($export['body'],"\xEF\xBB\xBF"),'the export starts with a UTF-8 BOM');
    ok(str_contains($export['body'],'شناسه سفارش'),'the export carries its header row');
    ok(str_contains($export['body'],'۱۳۸۹۰۰۰۰') || str_contains($export['body'],'13890000') || str_contains($export['body'],'8990000'),'the export carries the real amounts');
    ok(str_contains($export['body'],'111111111'),'the paid export carries the paid reference');
    $failedExport=http_request('GET','/admin/revenue/export?what=transactions&status=failed',$jar);
    ok(str_contains($failedExport['body'],'سارا'),'the failed export keeps the failed order');
    ok(!str_contains($failedExport['body'],'111111111'),'the failed export drops the paid orders');
    ok(!str_contains($export['body'],'password'),'the export carries no credential');
    $subExport=http_request('GET','/admin/revenue/export?what=subscriptions',$jar);
    ok($subExport['status']===200 && str_contains($subExport['body'],'شناسه اشتراک'),'the subscription export renders');
    $revExport=http_request('GET','/admin/revenue/export?what=revenue&range=30d',$jar);
    ok($revExport['status']===200 && str_contains($revExport['body'],'درآمد کل'),'the revenue export renders');
    $badExport=http_request('GET','/admin/revenue/export?what=secrets',$jar);
    ok($badExport['status']===404,'an unknown export answers 404',(string)$badExport['status']);

    /* ------------------------------------------------------------------
     * Regression
     * --------------------------------------------------------------- */
    echo "regression — the rest of the panel and the site still work\n";
    $home=http_request('GET','/admin',$jar);
    ok($home['status']===200 && str_contains($home['body'],'adm-sidebar'),'the dashboard still renders',(string)$home['status']);
    ok(str_contains($home['body'],'href="/admin/subscriptions"'),'the subscriptions module is a link');
    ok(str_contains($home['body'],'href="/admin/revenue"'),'the revenue module is a link');
    ok(substr_count($home['body'],'adm-nav__soon')===1,'only the support module is still reserved',(string)substr_count($home['body'],'adm-nav__soon'));
    $users=http_request('GET','/admin/users',$jar);
    ok($users['status']===200,'the users module still renders',(string)$users['status']);
    $analytics=http_request('GET','/admin/analytics',$jar);
    ok($analytics['status']===200,'the analytics page still renders',(string)$analytics['status']);
    $support=http_request('GET','/admin/support',$jar);
    ok($support['status']===404,'the still-unbuilt support module answers 404',(string)$support['status']);
    $site=http_request('GET','/',[]);
    ok($site['status']===200,'the public home page still answers 200',(string)$site['status']);
    $login=http_request('GET','/login',[]);
    ok($login['status']===200,'the student login page still answers 200',(string)$login['status']);
    $subscriptionPage=http_request('GET','/dashboard/subscription',$studentJar);
    ok($subscriptionPage['status']===200,'the student subscription page still answers',(string)$subscriptionPage['status']);
} catch (Throwable $e) {
    $fail++;
    echo '  FAIL suite aborted — '.$e->getMessage()."\n";
} finally {
    echo "\n$pass passed, $fail failed\n";
    echo "log: $log\n";
}
exit($fail===0 ? 0 : 1);
