<?php
declare(strict_types=1);

/*
 * End-to-end HTTP suite for the analytics module.
 *
 * The real application runs on a loopback port with its own database, so every
 * request goes through public/index.php and the owner guard exactly as a
 * browser's would. The suite checks that the two new pages and their JSON
 * endpoints are owner-only, that the numbers they return agree with a direct
 * count over the seeded rows, and that the rest of the panel and the student
 * side are untouched.
 *
 *   APP_ROOT=/var/www/noventix php tools/tests/tests-analytics-http.php
 */

define('ROOT',getenv('APP_ROOT') ?: '/var/www/noventix');
$work=sys_get_temp_dir().'/nv-analytics-http-'.bin2hex(random_bytes(4));
$dbPath=getenv('ANALYTICS_HTTP_DB') ?: $work.'/db.sqlite';
$sessionDir=$work.'/sessions';
$port=(int)(getenv('ANALYTICS_HTTP_PORT') ?: (9300+random_int(0,300)));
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
require ROOT.'/src/app.php';

$tz=admin_timezone();
$today=new DateTimeImmutable('today',$tz);
function local_utc(string $localDate,string $time='12:00:00'): string {
    return (new DateTimeImmutable($localDate.' '.$time,admin_timezone()))
        ->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
}
function days_ago(int $days,string $time='12:00:00'): string {
    global $today;
    return local_utc($today->modify('-'.$days.' days')->format('Y-m-d'),$time);
}
function seed_user(string $name,string $phone,int $daysAgo): int {
    q('INSERT INTO users(name,phone,role,created_at) VALUES (?,?,?,?)',[$name,$phone,'student',days_ago($daysAgo)]);
    return (int)db()->lastInsertId();
}
function seed_event(int $userId,string $event,int $daysAgo): void {
    q('INSERT INTO activities(user_id,event_name,created_at) VALUES (?,?,?)',[$userId,$event,days_ago($daysAgo)]);
}

// Three engaged users, one login-only user and one inactive registration. The
// login-only account is the one that must not appear in the active count.
$alpha=seed_user('آلفا','09120000301',40);
$beta=seed_user('بتا','09120000302',35);
$gamma=seed_user('گاما','09120000303',20);
$loginOnly=seed_user('ورود تنها','09120000304',10);
$inactive=seed_user('بدون فعالیت','09120000305',5);
seed_event($alpha,'lesson_completed',3);
seed_event($alpha,'lesson_started',8);
seed_event($beta,'course_started',4);
seed_event($gamma,'lesson_started',2);
seed_event($loginOnly,'user_logged_in',1);
seed_event($loginOnly,'user_logged_in',2);

function session_file(string $dir,string $sid,array $data): void {
    ini_set('session.save_path',$dir);
    ini_set('session.use_cookies','0');
    ini_set('session.cache_limiter','');
    session_id($sid);
    @session_start();
    $_SESSION=$data;
    session_write_close();
}
$studentSid='analsid'.bin2hex(random_bytes(5));
$now=time();
session_file($sessionDir,$studentSid,['uid'=>$alpha,'authenticated_at'=>$now,'last_seen'=>$now,'csrf'=>'student-csrf']);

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

    /* ------------------------------------------------------------------
     * Anonymous
     * --------------------------------------------------------------- */
    echo "anonymous — the module is closed before anything is rendered\n";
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

    foreach (['/admin/analytics','/admin/cohort'] as $path) {
        $response=http_request('GET',$path,$anonymous);
        ok($response['status']===303,'an anonymous request to '.$path.' is sent to the gate',(string)$response['status']);
        ok(!str_contains($response['body'],'adm-sidebar'),'no panel markup leaks to an anonymous caller on '.$path);
    }
    foreach (['/admin/api/analytics','/admin/api/cohort'] as $path) {
        $response=http_request('GET',$path,$anonymous);
        ok($response['status']===401,'the API '.$path.' refuses an anonymous caller',(string)$response['status']);
        ok(has_header($response,'Content-Type: application/json'),'the API '.$path.' answers JSON');
        same(json_of($response['body'])['error'] ?? '','unauthorized','the API '.$path.' names the reason');
        ok(!str_contains($response['body'],'<html'),'the API '.$path.' never answers with a login page');
    }

    /* ------------------------------------------------------------------
     * Pages
     * --------------------------------------------------------------- */
    echo "pages — analytics and cohort render inside the shell\n";
    $analytics=http_request('GET','/admin/analytics?range=30d',$jar);
    ok($analytics['status']===200,'the analytics page answers 200',(string)$analytics['status']);
    ok(str_contains($analytics['body'],'<title>تحلیل و آمار | پنل مدیریت Noventix</title>'),'the analytics page names itself');
    ok(str_contains($analytics['body'],'data-adm-metric="dau"'),'the DAU card is present');
    ok(substr_count($analytics['body'],'data-adm-chart=')===6,'six charts are rendered',(string)substr_count($analytics['body'],'data-adm-chart='));
    ok(str_contains($analytics['body'],'مقایسه با دورهٔ قبل'),'the comparison section is present');
    ok(str_contains($analytics['body'],'شاخص‌های آموزشی'),'the education section is present');
    ok(str_contains($analytics['body'],'aria-current="page"'),'the analytics menu item is active');
    ok(str_contains($analytics['body'],'href="/admin/analytics?range=today"'),'the range control is a working link');
    ok(!preg_match('~<[^>]+\sstyle="~',$analytics['body']),'the page has no inline style');
    ok(!preg_match('~<script(?![^>]*src=)[^>]*>~',$analytics['body']),'the page has no inline script');
    ok(!str_contains($analytics['body'],$phone),'the owner phone is not printed');
    ok(!str_contains($analytics['body'],'activities'),'no table name is printed');
    ok(has_header($analytics,'Cache-Control: private, no-store'),'the analytics page is never cached');

    $todayPage=http_request('GET','/admin/analytics?range=today',$jar);
    ok($todayPage['status']===200 && str_contains($todayPage['body'],'aria-current="true"'),'the today preset renders and is marked');
    $badPage=http_request('GET','/admin/analytics?range=custom&from=2026-05-10&to=2026-05-01',$jar);
    ok($badPage['status']===200,'a rejected range still renders the page',(string)$badPage['status']);
    ok(str_contains($badPage['body'],'role="alert"'),'the rejected range explains itself');

    $cohort=http_request('GET','/admin/cohort?granularity=week',$jar);
    ok($cohort['status']===200,'the cohort page answers 200',(string)$cohort['status']);
    ok(str_contains($cohort['body'],'<title>تحلیل Cohort | پنل مدیریت Noventix</title>'),'the cohort page names itself');
    ok(str_contains($cohort['body'],'نقشهٔ حرارتی ماندگاری'),'the heatmap is rendered');
    ok(str_contains($cohort['body'],'adm-heat'),'heatmap cells are rendered');
    ok(str_contains($cohort['body'],'data-adm-metric="week1"'),'week-one retention is summarised');
    ok(str_contains($cohort['body'],'href="/admin/cohort?tab=month') || str_contains($cohort['body'],'granularity=month'),'the monthly toggle is a real link');
    ok(!preg_match('~<[^>]+\sstyle="~',$cohort['body']),'the cohort page has no inline style');
    $monthCohort=http_request('GET','/admin/cohort?granularity=month',$jar);
    ok($monthCohort['status']===200 && str_contains($monthCohort['body'],'ماه ثبت‌نام'),'the monthly cohort renders',(string)$monthCohort['status']);

    /* ------------------------------------------------------------------
     * APIs against the seeded rows
     * --------------------------------------------------------------- */
    echo "api — the payload agrees with the rows in the database\n";
    $api=http_request('GET','/admin/api/analytics?range=30d',$jar);
    ok($api['status']===200,'the analytics API answers an owner with 200',(string)$api['status']);
    $payload=json_of($api['body']);
    same($payload['range']['key'] ?? '','30d','the payload names its range');
    same(count($payload['series']['labels'] ?? []),30,'thirty days produce thirty buckets');

    $range=admin_range_parse(['range'=>'30d']);
    [$from,$to]=admin_range_bounds($range);
    $expectedActive=[];
    foreach (q('SELECT user_id,event_name FROM activities WHERE created_at>=? AND created_at<?',[$from,$to])->fetchAll() as $row) {
        if (in_array($row['event_name'],ANALYTICS_ACTIVE_EVENTS,true)) $expectedActive[(int)$row['user_id']]=true;
    }
    same($payload['metrics']['active_users']['value'] ?? null,count($expectedActive),'the active count matches the meaningful events in the range');
    same($payload['metrics']['active_users']['value'] ?? null,3,'the login-only user is excluded');
    same($payload['metrics']['new_users']['value'] ?? null,3,'three registrations fall inside the last thirty days');
    same($payload['metrics']['total_users']['value'] ?? null,5,'the total counts all five seeded accounts');
    ok(isset($payload['comparison']['rows']),'the payload carries the comparison rows');
    ok(isset($payload['education']['course_completions']),'the payload carries the education contract');
    same($payload['education']['course_completions']['available'] ?? null,false,'course completion stays unavailable');
    ok(!str_contains($api['body'],$phone),'the API leaks no phone number');
    ok(!str_contains($api['body'],'"name":'),'the API carries no per-user name');
    ok(has_header($api,'Cache-Control: private, no-store'),'the API is never cached');

    $badApi=http_request('GET','/admin/api/analytics?range=custom&from=bad&to=worse',$jar);
    ok($badApi['status']===400,'an invalid range is refused with 400',(string)$badApi['status']);
    same(json_of($badApi['body'])['error'] ?? '','invalid_range','the API names the invalid range');

    $cohortApi=http_request('GET','/admin/api/cohort?granularity=week',$jar);
    ok($cohortApi['status']===200,'the cohort API answers 200',(string)$cohortApi['status']);
    $cohortPayload=json_of($cohortApi['body']);
    same($cohortPayload['granularity'] ?? '','week','the cohort payload names its granularity');
    ok(isset($cohortPayload['rows'][0]['cells']),'the cohort payload carries the matrix');
    $firstCell=$cohortPayload['rows'][0]['cells'][0] ?? [];
    same((float)($firstCell['percent'] ?? 0),100.0,'period zero is 100 percent in the API too');
    ok(!str_contains($cohortApi['body'],'"user_id"'),'the cohort API exposes no individual user id');
    $badCohort=http_request('GET','/admin/api/cohort?granularity=week&from=2026-05-10&to=2026-05-01',$jar);
    ok($badCohort['status']===400,'a reversed cohort filter is refused with 400',(string)$badCohort['status']);

    echo "security — parameters cannot reach SQL and nothing is written\n";
    $before=(int)q('SELECT COUNT(*) FROM activities')->fetchColumn();
    $injection=http_request('GET','/admin/api/analytics?range='.rawurlencode("7d' OR 1=1 --"),$jar);
    ok($injection['status']===200,'an injected range falls back to the default preset',(string)$injection['status']);
    same(json_of($injection['body'])['range']['key'] ?? '','7d','the unknown preset resolves to the default');
    $cohortInjection=http_request('GET','/admin/api/cohort?granularity='.rawurlencode("week'; DROP TABLE activities;--"),$jar);
    ok($cohortInjection['status']===200,'an injected granularity falls back to weekly',(string)$cohortInjection['status']);
    same((int)q('SELECT COUNT(*) FROM activities')->fetchColumn(),$before,'no request wrote to the activity table');

    echo "isolation — a student session never reaches the module\n";
    $studentJar=['PHPSESSID'=>$studentSid];
    foreach (['/admin/analytics','/admin/cohort'] as $path) {
        $response=http_request('GET',$path,$studentJar);
        ok($response['status']===303,'a student session is redirected away from '.$path,(string)$response['status']);
        ok(!str_contains($response['body'],'adm-sidebar'),'the student session sees no panel on '.$path);
    }
    $studentApi=http_request('GET','/admin/api/analytics',$studentJar);
    ok($studentApi['status']===401,'the API refuses a student session',(string)$studentApi['status']);

    echo "regression — the panel and the public site still work\n";
    $home=http_request('GET','/admin',$jar);
    ok($home['status']===200 && str_contains($home['body'],'adm-sidebar'),'the dashboard still renders for the owner',(string)$home['status']);
    $account=http_request('GET','/admin/account',$jar);
    ok($account['status']===200,'the account page still renders',(string)$account['status']);
    $reserved=http_request('GET','/admin/subscriptions',$jar);
    ok($reserved['status']===404,'the still-unbuilt subscriptions module answers 404',(string)$reserved['status']);
    $site=http_request('GET','/',[]);
    ok($site['status']===200,'the public home page still answers 200',(string)$site['status']);
    $login=http_request('GET','/login',[]);
    ok($login['status']===200,'the student login page still answers 200',(string)$login['status']);
} catch (Throwable $e) {
    $fail++;
    echo '  FAIL suite aborted — '.$e->getMessage()."\n";
} finally {
    echo "\n$pass passed, $fail failed\n";
    echo "log: $log\n";
}
exit($fail===0 ? 0 : 1);
