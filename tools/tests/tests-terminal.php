<?php
declare(strict_types=1);

// End-to-end test of the NOVENTIX terminal backend.
//   php tests-terminal.php seed   — root: throwaway DB + docroot + session files
//   php tests-terminal.php cases  — www-data: real endpoints through php-fpm

define('ROOT', getenv('APP_ROOT') ?: '/var/www/noventix');
const TEST_T_ROOT='/tmp/noventix-terminal-test';
const TEST_T_DB=TEST_T_ROOT.'/db.sqlite';
const TEST_T_PUBLIC=TEST_T_ROOT.'/public';
const TEST_T_SESSIONS='/var/lib/php/sessions';
const TEST_T_CAPTCHA='K7M2Q';
const TEST_T_CSRF_FILE='/tmp/noventix-terminal-test/csrf-';

function t_fail(string $message): never { fwrite(STDERR,"FAIL: $message\n"); exit(1); }
function t_ok(string $message): void { echo "  ok  $message\n"; }

// ── seed ────────────────────────────────────────────────────────────────────
function t_seed(): void {
    require_once ROOT.'/database/connection.php';
    require_once ROOT.'/src/app.php';
    require_once ROOT.'/src/workspace.php';
    if (is_dir(TEST_T_ROOT)) shell_exec('rm -rf '.escapeshellarg(TEST_T_ROOT));
    mkdir(TEST_T_PUBLIC,0755,true);
    putenv('DB_DSN=sqlite:'.TEST_T_DB);
    $db=db();
    q("INSERT INTO settings(skey,svalue) VALUES('workspace_terminal_commands','2'),('workspace_terminal_seconds','20'),('workspace_terminal_sessions','2')");

    $labels=['free','bronze','silver','silvercfg','gold'];
    $users=[];
    $main='print("hi")\n';
    foreach ($labels as $i=>$label) {
        $phone='0912'.str_pad((string)(7000000+$i),7,'0',STR_PAD_LEFT);
        q('INSERT INTO users(phone,name,password_hash) VALUES(?,?,?)',[$phone,'u'.$label,'x']);
        $id=(int)$db->lastInsertId();
        if (in_array($label,['bronze','silver','silvercfg','gold'],true)) {
            $plan=$label==='silvercfg'?'silver':$label;
            q("INSERT INTO subscriptions(user_id,plan,status,starts_at,expires_at) VALUES(?,?,'active',?,?)",[$id,$plan,gmdate('Y-m-d H:i:s',time()-3600),gmdate('Y-m-d H:i:s',time()+86400)]);
        }
        $users[$label]=$id;
        // A real multi-file layout on the gold account: a package imported by
        // the entry script, a nested script, and a CSV under datasets/ read by
        // relative path.
        $bundle=[
            'main.py'=>['kind'=>'file','data'=>base64_encode("from lib.shapes import area\nimport csv\nrows=list(csv.reader(open('datasets/course/scores.csv')))\nprint(area(3), rows[1][1])\n")],
            'lib/shapes.py'=>['kind'=>'file','data'=>base64_encode("def area(side):\n    return side * side\n")],
            'lib/show.py'=>['kind'=>'file','data'=>base64_encode("import shapes\nprint(shapes.area(4))\n")],
            'datasets/course/scores.csv'=>['kind'=>'file','data'=>base64_encode("name,score\nada,10\n")],
            'data.txt'=>['kind'=>'file','data'=>base64_encode("alpha\nbeta\n")],
        ];
        // ws_create() validates and normalises the raw file map itself; passing
        // it a finished manifest would normalise it twice and reject it.
        $project=ws_create($id,0,'p-'.$label,null,$label==='gold'?$bundle:[
            'main.py'=>['kind'=>'file','data'=>base64_encode($main)],
            'data.txt'=>['kind'=>'file','data'=>base64_encode("alpha\nbeta\n")],
        ]);
        $password='Test'.str_pad((string)($i+1),6,'0',STR_PAD_LEFT).'x';
        q('UPDATE users SET password_hash=? WHERE id=?',[password_hash($password,PASSWORD_DEFAULT),$id]);
        file_put_contents(TEST_T_ROOT.'/pw-'.$label,$password);
        file_put_contents(TEST_T_ROOT.'/login-'.$label,json_encode(['phone'=>$phone],JSON_THROW_ON_ERROR));
        file_put_contents(TEST_T_ROOT.'/u-'.$label,$project);
    }
    $silver=$users['silvercfg'];
    file_put_contents(TEST_T_ROOT.'/u-silver2',ws_create($silver,0,'p-silver-2',null,['main.py'=>['kind'=>'file','data'=>base64_encode("print('2')\n")]]));
    file_put_contents(TEST_T_ROOT.'/u-gold2',ws_create($users['gold'],0,'p-gold-2',null,['main.py'=>['kind'=>'file','data'=>base64_encode($main)]]));
    $bronze=$users['bronze'];
    file_put_contents(TEST_T_ROOT.'/u-bronze-owned',ws_create($bronze,0,'p-bronze-owned',null,['main.py'=>['kind'=>'file','data'=>base64_encode("print('b')\n")]]));
    chmod(TEST_T_DB,0666);
    chmod(TEST_T_ROOT,0755);
    foreach (glob(TEST_T_ROOT.'/u-*') as $file) chmod($file,0644);

    // The temporary document root only adds a DB override; runner URL and
    // token still come from the FPM pool environment.
    file_put_contents(TEST_T_PUBLIC.'/index.php',"<?php\ndeclare(strict_types=1);\nputenv('DB_DSN=sqlite:".TEST_T_DB."');\nputenv('NT_DEBUG=1');\nrequire '/var/www/noventix/public/index.php';\n");
    // Session bootstrap: opens the session inside PHP-FPM with the same
    // helpers the login page uses, so the jar and CSRF token are real.
    $boot=<<<'BOOT'
<?php
declare(strict_types=1);
putenv('DB_DSN=sqlite:__DSN__');
session_start();
require '/var/www/noventix/src/data.php';
header('Content-Type: application/json');
if (isset($_GET['csrf'])) {
    echo json_encode(['csrf'=>$_SESSION['csrf'] ??= bin2hex(random_bytes(32))]);
    exit;
}
if (isset($_GET['me'])) {
    echo json_encode(['uid'=>$_SESSION['uid'] ?? null]);
    exit;
}
$_SESSION['csrf'] ??= bin2hex(random_bytes(32));
$_SESSION['captcha']='__CAPTCHA__';
echo json_encode(['csrf'=>$_SESSION['csrf'],'captcha'=>$_SESSION['captcha']]);
BOOT;
    file_put_contents(TEST_T_PUBLIC.'/__boot.php',str_replace(['__DSN__','__CAPTCHA__'],[TEST_T_DB,TEST_T_CAPTCHA],$boot));
    shell_exec('chown -R www-data:www-data '.escapeshellarg(TEST_T_ROOT));
    echo "seeded\n";
}

// ── http ────────────────────────────────────────────────────────────────────
// Each account owns a cookie jar. The CSRF token is read from the session the
// PHP process created, exactly as the page would read it.
function t_jar(string $label): string { return TEST_T_ROOT.'/jar-'.$label; }
function t_state(string $label): array {
    static $cache=[];
    return $cache[$label] ??= json_decode((string)file_get_contents(TEST_T_ROOT.'/login-'.$label),true,512,JSON_THROW_ON_ERROR);
}
function t_curl(string $label,string $method,string $url,array $fields=[],array $extra=[]): string {
    $cmd='curl -s -k --max-time 50 -b '.escapeshellarg(t_jar($label)).' -c '.escapeshellarg(t_jar($label));
    if ($method!=='GET') $cmd.=' -X '.$method;
    foreach ($fields as $key=>$value) $cmd.=' --data-urlencode '.escapeshellarg($key.'='.(string)$value);
    foreach ($extra as $raw) $cmd.=' '.$raw;
    return (string)shell_exec($cmd.' -w "\n%{http_code}" '.escapeshellarg('http://127.0.0.1:'.(getenv('TEST_PORT') ?: '8088').'/'.ltrim($url,'/')).' -H '.escapeshellarg('Host: noventix.local'));
}
function t_parse(string $raw): array {
    if (!preg_match('/^(.*)\n([0-9]{3})$/s',$raw,$m)) return [0,null,$raw];
    return [(int)$m[2],json_decode($m[1],true),$m[1]];
}
function t_csrf(string $label): string {
    static $cache=[];
    if (isset($cache[$label])) return $cache[$label];
    [, $result]=t_parse(t_curl($label,'GET','__boot.php?csrf=1'));
    if (!is_array($result) || empty($result['csrf'])) t_fail("no csrf for $label");
    return $cache[$label]=(string)$result['csrf'];
}
function t_post(string $label,string $path,array $fields=[]): array {
    return t_parse(t_curl($label,'POST',$path,['csrf'=>t_csrf($label)]+$fields));
}
function t_get(string $label,string $path,array $query=[]): array {
    return t_parse(t_curl($label,'GET',$path.($query ? '?'.http_build_query($query) : '')));
}
function t_login(string $label): void {
    $state=t_state($label);
    // The session is created by the PHP process that will use it, through a
    // one-shot endpoint in the test docroot that calls the real helpers.
    [, $boot]=t_parse(t_curl($label,'GET','__boot.php?phone='.rawurlencode($state['phone']).'&captcha='.TEST_T_CAPTCHA));
    if (!is_array($boot) || empty($boot['csrf'])) t_fail("bootstrap session for $label failed");
    $fields=['csrf'=>$boot['csrf'],'phone'=>$state['phone'],'captcha'=>TEST_T_CAPTCHA,'password'=>(string)file_get_contents(TEST_T_ROOT.'/pw-'.$label)];
    $login=t_parse(t_curl($label,'POST','auth/login',$fields));
    [, $me]=t_parse(t_curl($label,'GET','__boot.php?me=1'));
    if ((int)($me['uid'] ?? 0)<=0) t_fail("login $label failed (last "."login $login[0]".")");
}
function t_project(string $label): int { return (int)file_get_contents(TEST_T_ROOT.'/u-'.$label); }
function t_sql(string $sql): void {
    $db=new PDO('sqlite:'.TEST_T_DB,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $db->exec('PRAGMA busy_timeout=5000');
    $db->exec($sql);
}
function t_revision(int $project): int {
    $db=new PDO('sqlite:'.TEST_T_DB,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    return (int)$db->query('SELECT revision FROM project_workspaces WHERE project_id='.$project)->fetchColumn();
}
function t_expect_error(array $reply,string $needle,string $what): void {
    [$status,$json,$raw]=$reply;
    if ($status<400) t_fail("$what: expected rejection, got $status $raw");
    if (!isset($json['error'])) t_fail("$what: no error body ($status $raw)");
    if (!str_contains((string)$json['error'],$needle)) t_fail("$what: error '{$json['error']}' lacks '$needle'");
    t_ok("$what → $status");
}
function t_open(string $label,int $project): string {
    [$status,$json,$raw]=t_post($label,'workspace/terminal-open',['id'=>$project,'revision'=>t_revision($project)]);
    if ($status!==201 || !isset($json['id'])) t_fail("open $label: $status $raw");
    return (string)$json['id'];
}
function t_uuid(): string {
    $b=random_bytes(16); $b[6]=chr((ord($b[6])&0x0f)|0x40); $b[8]=chr((ord($b[8])&0x3f)|0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s',str_split(bin2hex($b),4));
}
function t_run(string $label,int $project,string $session,string $command,?string $key=null): array {
    // The runner allows 10 jobs per owner in any 60 seconds and admits one at a
    // time. The suite issues commands back to back, so it paces itself under
    // that ceiling and waits out a busy slot, exactly as a real caller would.
    while (true) {
        [$times]=t_rate($label);
        if (count($times)<9) break;
        $wait=$times[0]+60.2-microtime(true);
        if ($wait<=0) break;
        usleep((int)($wait*1e6));
        $times=t_rate($label)[0];
    }
    $key ??= t_uuid();
    $deadline=microtime(true)+10;
    do {
        $before=microtime(true);
        [$status,$json,$raw]=t_post($label,'workspace/run',[
            'id'=>$project,'revision'=>t_revision($project),'request_key'=>$key,
            'entrypoint'=>'main.py','terminal_command'=>$command,'terminal_session'=>$session,'assess'=>'0',
        ]);
        if ($status===202 && isset($json['local_id'])) { t_rate_record($label,$before); return $json; }
        if ($status!==429) break;
        usleep(250000);
    } while (microtime(true)<$deadline);
    t_fail("run '$command' as $label: $status $raw");
}
// A local record of when this suite sent each account's commands, so it can
// stay inside the runner's per-owner window without reading runner state.
function t_rate(string $label): array {
    $file=TEST_T_ROOT.'/rate-'.$label;
    $times=is_file($file) ? json_decode((string)file_get_contents($file),true) : [];
    $since=microtime(true)-60;
    $times=array_values(array_filter($times,static fn($t)=>$t>$since));
    sort($times);
    return [$times,count($times)];
}
function t_rate_record(string $label,float $at): void {
    $file=TEST_T_ROOT.'/rate-'.$label;
    $times=is_file($file) ? json_decode((string)file_get_contents($file),true) : [];
    $times[]=$at;
    $now=microtime(true)-60;
    file_put_contents($file,json_encode(array_values(array_filter($times,static fn($t)=>$t>$now))));
}
function t_wait(string $label,int $localId,int $timeout=40): array {
    $deadline=microtime(true)+$timeout;
    do {
        [$status,$json,$raw]=t_get($label,'workspace/run-state',['id'=>$localId]);
        if ($status!==200) t_fail("run-state $localId: $status $raw");
        if (!in_array($json['state'],['queued','running','cancelling'],true)) return $json;
        usleep(300000);
    } while (microtime(true)<$deadline);
    t_fail("run $localId did not settle");
}
function t_terminal(string $label,int $project,string $session,string $command): array {
    $run=t_run($label,$project,$session,$command);
    return t_wait($label,(int)$run['local_id']);
}

// ── cases ───────────────────────────────────────────────────────────────────
function t_cases(): void {
    foreach (['free','bronze','silver','silvercfg','gold'] as $label) t_login($label);
    t_ok('all five accounts signed in through auth/login');

    echo "plan access\n";
    foreach (['free','bronze'] as $plan) {
        t_expect_error(t_post($plan,'workspace/terminal-open',['id'=>t_project($plan),'revision'=>t_revision(t_project($plan))]),'فعال نیست',"$plan cannot open a session");
    }
    // Silver is enabled only by the central limits; with no limits configured
    // the account is told the plan is not configured yet, rather than being
    // granted an invented allowance.
    t_sql("DELETE FROM settings WHERE skey LIKE 'workspace_terminal%'");
    t_expect_error(t_post('silver','workspace/terminal-open',['id'=>t_project('silver'),'revision'=>t_revision(t_project('silver'))]),'پیکربندی نشده','silver without central settings');
    t_sql("INSERT INTO settings(skey,svalue) VALUES('workspace_terminal_commands','2'),('workspace_terminal_seconds','20'),('workspace_terminal_sessions','2')");
    foreach (['gold'] as $plan) {
        $session=t_open($plan,t_project($plan));
        t_ok("$plan opens a session");
        [$status,$state]=t_post($plan,'workspace/terminal-close',['id'=>t_project($plan),'revision'=>t_revision(t_project($plan)),'session'=>$session]);
        if ($status!==200 || $state['state']!=='closed') t_fail("$plan close: $status ".json_encode($state));
        t_ok('close reports the closed state');
    }

    echo "\nterminal session on silver with central settings\n";
    $project=t_project('silvercfg');
    $session=t_open('silvercfg',$project);
    [$status,$info]=t_post('silvercfg','workspace/terminal-state',['id'=>$project,'session'=>$session]);
    if ($status!==200 || $info['remaining']!==2 || $info['state']!=='open') t_fail('silver state: '.json_encode($info));
    t_ok('session reports 2 remaining commands from central settings');

    echo "\nallowed commands, stdout, stderr, exit code\n";
    $out=t_terminal('silvercfg',$project,$session,'python -c "print(21*2)"');
    if ($out['state']!=='succeeded' || trim($out['stdout'])!=='42' || $out['exit_code']!==0) t_fail('python -c: '.json_encode($out));
    t_ok('python -c stdout=42 exit=0');
    $out=t_terminal('silvercfg',$project,$session,'cat data.txt');
    if (trim($out['stdout'])!=="alpha\nbeta" || $out['exit_code']!==0) t_fail('cat: '.json_encode($out));
    t_ok('cat data.txt in the isolated workspace');
    [$status,$json,$raw]=t_post('silvercfg','workspace/run',['id'=>$project,'revision'=>t_revision($project),'request_key'=>t_uuid(),'entrypoint'=>'main.py','terminal_command'=>'echo hi','terminal_session'=>$session]);
    t_expect_error([$status,$json,$raw],'سقف فرمان‌های این نشست',"third command rejected by the silver budget");
    [$status,$info]=t_post('silvercfg','workspace/terminal-state',['id'=>$project,'session'=>$session]);
    if ($status!==200 || $info['remaining']!==0 || $info['commands']!==2) t_fail('silver exhausted state: '.json_encode($info));
    t_ok('consumed budget is visible and cannot be exceeded');

    echo "\nerrors\n";
    $gold=t_project('gold');
    $gs=t_open('gold',$gold);
    $err=t_terminal('gold',$gold,$gs,'rm -rf /');
    if (!in_array($err['state'],['program_error','succeeded'],true)) t_fail('unsupported command state: '.json_encode($err));
    if ($err['state']!=='program_error' || !str_contains($err['stderr'],'Unsupported command') || $err['exit_code']!==2 || str_contains($err['stderr'],'Traceback')) t_fail('unsupported command: '.json_encode($err));
    t_ok('unsupported command → one-line stderr message, exit 2, no host shell');
    $err=t_terminal('gold',$gold,$gs,'cat ../../../etc/passwd');
    if ($err['state']!=='program_error' || $err['exit_code']!==2 || !str_contains($err['stderr'],'Only project-relative paths') || str_contains($err['stderr'],'Traceback')) t_fail('path traversal: '.json_encode($err));
    t_ok('path traversal refused with clean message');
    $err=t_terminal('gold',$gold,$gs,"python -c 'import sys; sys.exit(3)'");
    if ($err['exit_code']!==3) t_fail('explicit exit code lost: '.json_encode($err));
    t_ok('non-zero exit code 3 preserved');
    $err=t_terminal('gold',$gold,$gs,"python -c \"import sys; sys.stderr.write('boom\\n'); sys.exit(2)\"");
    if ($err['exit_code']!==2 || !str_contains($err['stderr'],'boom')) t_fail('stderr capture: '.json_encode($err));
    t_ok('python exit 2 with stderr captured');

    echo "\nmulti-file project, working directory and datasets\n";
    $out=t_terminal('gold',$gold,$gs,'python main.py');
    if ($out['state']!=='succeeded' || trim($out['stdout'])!=='9 10') t_fail('multi-file entry: '.json_encode($out));
    t_ok('main.py imports lib.shapes and reads datasets/course/scores.csv → 9 10');
    $out=t_terminal('gold',$gold,$gs,'python lib/show.py');
    if ($out['state']!=='succeeded' || trim($out['stdout'])!=='16') t_fail('nested script: '.json_encode($out));
    t_ok('nested script imports its sibling module → 16');
    $out=t_terminal('gold',$gold,$gs,'pwd');
    if (trim($out['stdout'])!=='.') t_fail('pwd: '.json_encode($out));
    $out=t_terminal('gold',$gold,$gs,'ls');
    if (!str_contains($out['stdout'],'datasets/') || !str_contains($out['stdout'],'lib/') || !str_contains($out['stdout'],'main.py')) t_fail('ls root: '.json_encode($out));
    t_ok('pwd and ls show the project working directory');
    $out=t_terminal('gold',$gold,$gs,'ls datasets/course');
    if (trim($out['stdout'])!=='scores.csv') t_fail('ls folder: '.json_encode($out));
    $out=t_terminal('gold',$gold,$gs,'cat datasets/course/scores.csv');
    if (trim($out['stdout'])!=="name,score\nada,10") t_fail('cat csv: '.json_encode($out));
    t_ok('ls and cat reach a nested dataset folder by relative path');
    $err=t_terminal('gold',$gold,$gs,'cd /etc');
    if ($err['exit_code']!==2 || !str_contains($err['stderr'],'Only project-relative paths')) t_fail('cd outside: '.json_encode($err));
    $err=t_terminal('gold',$gold,$gs,'cd main.py');
    if ($err['exit_code']!==2 || !str_contains($err['stderr'],'Not a directory')) t_fail('cd file: '.json_encode($err));
    t_ok('cd stays inside the workspace and rejects a file path');

    echo "\nsession lifecycle and ownership\n";
    [$status,$closed]=t_post('gold','workspace/terminal-close',['id'=>$gold,'revision'=>t_revision($gold),'session'=>$gs]);
    if ($status!==200 || $closed['state']!=='closed') t_fail('close: '.json_encode($closed));
    [$status,$json,$raw]=t_post('gold','workspace/run',['id'=>$gold,'revision'=>t_revision($gold),'request_key'=>t_uuid(),'entrypoint'=>'main.py','terminal_command'=>'pwd','terminal_session'=>$gs]);
    t_expect_error([$status,$json,$raw],'بسته شده','closed session rejects commands');
    t_expect_error(t_post('gold','workspace/terminal-state',['id'=>$gold,'session'=>'00000000-0000-4000-8000-000000000000']),'پیدا نشد','unknown session id');

    $silver2=t_project('silver2');
    $gold2=t_project('gold2');
    // bronze has no terminal, so a foreign session is taken from gold:
    $gs2=t_open('gold',$gold2);
    t_expect_error(t_post('silvercfg','workspace/terminal-state',['id'=>$gold2,'session'=>$gs2]),'پیدا نشد','another user cannot read the session');
    t_expect_error(t_post('silvercfg','workspace/terminal-close',['id'=>$gold2,'session'=>$gs2]),'پیدا نشد','another user cannot close the session');
    $goldProject=t_project('gold');
    t_expect_error(t_post('silvercfg','workspace/terminal-state',['id'=>$goldProject,'session'=>$gs2]),'پیدا نشد','another user cannot read a session by project');
    $gs3=t_open('gold',$goldProject);
    t_expect_error(t_post('gold','workspace/terminal-state',['id'=>$gold2,'session'=>$gs3]),'پیدا نشد','session is bound to its own project');
    t_expect_error(t_post('gold','workspace/run',['id'=>$gold2,'revision'=>t_revision($gold2),'request_key'=>t_uuid(),'entrypoint'=>'main.py','terminal_command'=>'pwd','terminal_session'=>$gs3]),'پیدا نشد','session cannot run in another project');
    t_ok('sessions are scoped by owner and project');
    $s2=t_open('silvercfg',$silver2);
    t_expect_error(t_post('silvercfg','workspace/run',['id'=>$silver2,'revision'=>t_revision($silver2),'request_key'=>t_uuid(),'entrypoint'=>'main.py','terminal_command'=>'pwd','terminal_session'=>$session]),'پیدا نشد','session from project A refused in project B');
    t_ok('cross-project session reuse refused');

    echo "\nstop, timeout, disconnection\n";
    $g4=t_open('gold',$gold);
    $run=t_run('gold',$gold,$g4,'python -c "while True: pass"');
    $local=(int)$run['local_id'];
    usleep(1500000);
    [$status,$cancel]=t_post('gold','workspace/cancel',['id'=>$gold,'revision'=>t_revision($gold),'run_id'=>$local]);
    if ($status!==200) t_fail('cancel: '.$status);
    $out=t_wait('gold',$local);
    if (!in_array($out['state'],['cancelled','succeeded','cancelling'],true)) t_fail('cancel state: '.json_encode($out));
    if ($out['state']!=='succeeded' && $out['exit_code']!==1) t_fail('stopped run exit code: '.json_encode($out));
    t_ok('running process stopped via workspace/cancel → '.$out['state']);

    $timeoutSeen=false;
    for ($attempt=0;$attempt<2 && !$timeoutSeen;$attempt++) {
        $run=t_run('gold',$gold,$g4,'python -c "import time; time.sleep(60)"');
        $out=t_wait('gold',(int)$run['local_id'],90);
        if (in_array($out['state'],['timeout','cancelled'],true)) $timeoutSeen=true;
    }
    if (!$timeoutSeen) t_fail('no timeout observed');
    if ($out['exit_code']!==1) t_fail('timeout exit code: '.json_encode($out));
    t_ok('long command ends at the sandbox wall clock ('.$out['state'].") with exit 1");

    // Disconnection: the command was started before the client went away and
    // the result stays readable later by id, independent of any live stream.
    $run=t_run('gold',$gold,$g4,'python -c "print(\'after\')"');
    $local=(int)$run['local_id'];
    sleep(3);
    $out=t_wait('gold',$local);
    if (trim($out['stdout'])!=='after') t_fail('resume after disconnect: '.json_encode($out));
    [$status,$again]=t_get('gold','workspace/run-state',['id'=>$local]);
    if ($status!==200 || trim($again['stdout'])!=='after') t_fail('repeated poll changed the result');
    t_ok('result survives a disconnect and repeated polls are stable');
    [$status,$json,$raw]=t_get('silvercfg','workspace/run-state',['id'=>$local]);
    t_expect_error([$status,$json,$raw],'پیدا نشد','another user cannot read the run result');

    echo "\nvalidation\n";
    [$status,$json,$raw]=t_post('gold','workspace/run',['id'=>$gold,'revision'=>t_revision($gold),'request_key'=>t_uuid(),'entrypoint'=>'main.py','terminal_command'=>'pwd','terminal_session'=>'not-a-uuid']);
    t_expect_error([$status,$json,$raw],'معتبر نیست','malformed session id');
    [$status,$json,$raw]=t_post('gold','workspace/run',['id'=>$gold,'revision'=>t_revision($gold),'request_key'=>t_uuid(),'entrypoint'=>'main.py','terminal_command'=>'pwd']);
    t_expect_error([$status,$json,$raw],'نشست بسازید','command without a session');
    [$status,$json,$raw]=t_post('gold','workspace/run',['id'=>$gold,'revision'=>t_revision($gold),'request_key'=>t_uuid(),'entrypoint'=>'main.py','terminal_command'=>'','terminal_session'=>$g4]);
    t_expect_error([$status,$json,$raw],'خالی','empty command with a session');

    echo "\nALL CASES PASSED\n";
}

$phase=$argv[1] ?? '';
if ($phase==='seed') t_seed();
elseif ($phase==='cases') t_cases();
else { fwrite(STDERR,"usage: seed|cases\n"); exit(2); }
