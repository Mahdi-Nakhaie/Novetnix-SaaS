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

    $labels=['free','pro','pro2'];
    $users=[];
    $main='print("hi")\n';
    foreach ($labels as $i=>$label) {
        $phone='0912'.str_pad((string)(7000000+$i),7,'0',STR_PAD_LEFT);
        q('INSERT INTO users(phone,name,password_hash) VALUES(?,?,?)',[$phone,'u'.$label,'x']);
        $id=(int)$db->lastInsertId();
        if (in_array($label,['pro','pro2'],true)) {
            q("INSERT INTO subscriptions(user_id,plan,status,starts_at,expires_at) VALUES(?,?,'active',?,?)",[$id,'pro',gmdate('Y-m-d H:i:s',time()-3600),gmdate('Y-m-d H:i:s',time()+86400)]);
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
        $project=ws_create($id,0,'p-'.$label,null,$label==='pro'?$bundle:[
            'main.py'=>['kind'=>'file','data'=>base64_encode($main)],
            'data.txt'=>['kind'=>'file','data'=>base64_encode("alpha\nbeta\n")],
        ]);
        $password='Test'.str_pad((string)($i+1),6,'0',STR_PAD_LEFT).'x';
        q('UPDATE users SET password_hash=? WHERE id=?',[password_hash($password,PASSWORD_DEFAULT),$id]);
        file_put_contents(TEST_T_ROOT.'/pw-'.$label,$password);
        file_put_contents(TEST_T_ROOT.'/login-'.$label,json_encode(['phone'=>$phone],JSON_THROW_ON_ERROR));
        file_put_contents(TEST_T_ROOT.'/u-'.$label,$project);
    }
    $pro=$users['pro'];
    file_put_contents(TEST_T_ROOT.'/u-pro-extra',ws_create($pro,0,'p-pro-extra',null,['main.py'=>['kind'=>'file','data'=>base64_encode("print('2')\n")]]));
    // A catalogue notebook challenge, seeded the way the library saves one, for
    // the end-to-end assessment case: the learner's code lives in the notebook
    // document, and the run has to grade that document and pay its XP.
    file_put_contents(TEST_T_ROOT.'/u-pro-challenge',ws_create($pro,0,PROJECTS[0]['title'],100,lp_starter(PROJECTS[0])));
    // A project made the way the library made data projects before they moved to
    // a notebook: the learner's code in main.py, the practice request beside it
    // and no notebook at all. Opening it has to hand it a notebook and move the
    // code there, and the assessment has to grade that notebook.
    $legacySolution=(string)preg_split('/\nif __name__ == .__main__.:/',(string)file_get_contents(ROOT.'/curriculum/solutions/'.PROJECTS[1]['key'].'.py'))[0];
    $legacyRequest='{"students":[]}';
    file_put_contents(TEST_T_ROOT.'/u-pro-legacy',ws_create($pro,0,PROJECTS[1]['title'],101,[
        'main.py'=>['kind'=>'file','data'=>base64_encode($legacySolution)],
        'request.json'=>['kind'=>'file','data'=>base64_encode($legacyRequest)],
    ]));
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
// Several POSTs genuinely in flight at once: one curl process per request in the
// same shell, then a single wait. The test server runs more than one worker, so
// two reconnects hitting the endpoint together really are two PHP processes and
// a race in the session service would show up here instead of being hidden by a
// serialized queue. Each curl only reads the cookie jar, never writes it.
function t_post_parallel(string $label,string $path,array $bodies): array {
    $jobs=[];
    foreach ($bodies as $index=>$fields) {
        $file=TEST_T_ROOT.'/parallel-'.$label.'-'.$index;
        @unlink($file);
        $cmd='curl -s -k --max-time 60 -b '.escapeshellarg(t_jar($label)).' -X POST';
        foreach (['csrf'=>t_csrf($label)]+$fields as $key=>$value) $cmd.=' --data-urlencode '.escapeshellarg($key.'='.(string)$value);
        $cmd.=' -w '.escapeshellarg("\n%{http_code}").' '.escapeshellarg('http://127.0.0.1:'.(getenv('TEST_PORT') ?: '8088').'/'.ltrim($path,'/')).' -H '.escapeshellarg('Host: noventix.local').' > '.escapeshellarg($file);
        $jobs[]=['file'=>$file,'command'=>$cmd];
    }
    $shell='';
    foreach ($jobs as $job) $shell.=$job['command'].' & ';
    shell_exec($shell.'wait');
    $replies=[];
    foreach ($jobs as $job) $replies[]=t_parse((string)file_get_contents($job['file']));
    return $replies;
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
function t_count(string $sql,array $params=[]): int {
    $db=new PDO('sqlite:'.TEST_T_DB,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $db->exec('PRAGMA busy_timeout=5000');
    $statement=$db->prepare($sql); $statement->execute($params);
    return (int)$statement->fetchColumn();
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
// A stop is only meaningful once the sandbox is really running the command, not
// while it waits in the queue: waiting for that state makes the case assert the
// thing it claims instead of racing the container's start.
function t_running(string $label,int $localId,int $timeout=45): array {
    $deadline=microtime(true)+$timeout;
    do {
        [$status,$json,$raw]=t_get($label,'workspace/run-state',['id'=>$localId]);
        if ($status!==200) t_fail("run-state $localId: $status $raw");
        if ($json['state']==='running' || !in_array($json['state'],['queued','cancelling'],true)) return $json;
        usleep(200000);
    } while (microtime(true)<$deadline);
    t_fail("run $localId never started");
}

// ── cases ───────────────────────────────────────────────────────────────────
function t_cases(): void {
    foreach (['free','pro','pro2'] as $label) t_login($label);
    t_ok('all three accounts signed in through auth/login');

    echo "plan access\n";
    t_expect_error(t_post('free','workspace/terminal-open',['id'=>t_project('free'),'revision'=>t_revision(t_project('free'))]),'فعال نیست','free cannot open a session');
    // Pro has the terminal in full; no central ceiling is needed to open it.
    $session=t_open('pro',t_project('pro'));
    t_ok('pro opens a session');
    [$status,$state]=t_post('pro','workspace/terminal-close',['id'=>t_project('pro'),'revision'=>t_revision(t_project('pro')),'session'=>$session]);
    if ($status!==200 || $state['state']!=='closed') t_fail("pro close: $status ".json_encode($state));
    t_ok('close reports the closed state');

    echo "\nterminal session on pro\n";
    $project=t_project('pro');
    $session=t_open('pro',$project);
    [$status,$info]=t_post('pro','workspace/terminal-state',['id'=>$project,'session'=>$session]);
    if ($status!==200 || $info['state']!=='open') t_fail('pro state: '.json_encode($info));
    t_ok('session reports an open state');

    echo "\nallowed commands, stdout, stderr, exit code\n";
    $out=t_terminal('pro',$project,$session,'python -c "print(21*2)"');
    if ($out['state']!=='succeeded' || trim($out['stdout'])!=='42' || $out['exit_code']!==0) t_fail('python -c: '.json_encode($out));
    t_ok('python -c stdout=42 exit=0');
    $out=t_terminal('pro',$project,$session,'cat data.txt');
    if (trim($out['stdout'])!=="alpha\nbeta" || $out['exit_code']!==0) t_fail('cat: '.json_encode($out));
    t_ok('cat data.txt in the isolated workspace');

    echo "\npython command contract\n";
    // A line that is not a helper verb is Python. These are the cases the panel
    // promises, so they are checked through the same HTTP pipeline the browser
    // uses rather than against the module directly.
    $hello=t_terminal('pro',$project,$session,'print("Hello NOVENTIX")');
    if ($hello['state']!=='succeeded' || trim($hello['stdout'])!=='Hello NOVENTIX' || $hello['exit_code']!==0) t_fail('bare print: '.json_encode($hello));
    t_ok('print("Hello NOVENTIX") → Hello NOVENTIX, exit 0');
    $sum=t_terminal('pro',$project,$session,'2 + 2');
    if ($sum['state']!=='succeeded' || trim($sum['stdout'])!=='4' || $sum['exit_code']!==0) t_fail('expression: '.json_encode($sum));
    t_ok('2 + 2 → 4 (an expression prints its value)');
    $set=t_terminal('pro',$project,$session,'x = 10');
    if ($set['state']!=='succeeded' || trim($set['stdout'])!=='' || $set['exit_code']!==0) t_fail('assignment: '.json_encode($set));
    $gone=t_terminal('pro',$project,$session,'print(x)');
    if ($gone['state']!=='program_error' || $gone['exit_code']!==1 || !str_contains($gone['stderr'],"NameError: name 'x' is not defined")) t_fail('reset model: '.json_encode($gone));
    if (str_contains($gone['stderr'],'RUNNER') || substr_count($gone['stderr'],'File "')!==1) t_fail('traceback frames: '.json_encode($gone));
    t_ok('x = 10 is silent and print(x) is a clean NameError: state resets per command');
    $syntax=t_terminal('pro',$project,$session,'print(');
    if ($syntax['state']!=='program_error' || $syntax['exit_code']!==1 || !str_contains($syntax['stderr'],'SyntaxError') || str_contains($syntax['stderr'],'Traceback')) t_fail('syntax: '.json_encode($syntax));
    t_ok('a syntax error is one clean SyntaxError block, exit 1');
    $raise=t_terminal('pro',$project,$session,'1/0');
    if ($raise['state']!=='program_error' || $raise['exit_code']!==1 || !str_contains($raise['stderr'],'ZeroDivisionError')) t_fail('runtime: '.json_encode($raise));
    t_ok('a runtime exception keeps its own traceback and exit 1');
    $help=t_terminal('pro',$project,$session,'help');
    if ($help['state']!=='succeeded' || !str_contains($help['stdout'],'print("Hello NOVENTIX")') || !str_contains($help['stdout'],'python main.py')) t_fail('help: '.json_encode($help));
    t_ok('help lists the commands that actually exist');
    $shell=t_terminal('pro',$project,$session,'echo hello');
    if ($shell['state']!=='program_error' || $shell['exit_code']!==2 || !str_contains($shell['stderr'],'not a shell')) t_fail('shell verb: '.json_encode($shell));
    t_ok('a shell verb says it is not a shell instead of raising a NameError');
    // The file commands the terminal supports now run for real. A command's
    // files are committed to the project by the same explicit apply the output
    // pane uses, which is what makes the next command see them.
    $made=t_terminal('pro',$project,$session,'mkdir -p demo/inner');
    if ($made['state']!=='succeeded' || !isset($made['files']['demo/inner'])) t_fail('mkdir: '.json_encode($made));
    t_ok('mkdir -p creates the folder inside the project');
    [$status,$applied]=t_post('pro','workspace/apply-output',['id'=>$project,'revision'=>t_revision($project),'run_id'=>$made['local_id']]);
    if ($status!==200 || (int)($applied['revision'] ?? 0)!==t_revision($project)) t_fail("apply mkdir: $status ".json_encode($applied));
    t_ok('applying the command saves the folder into the project');
    $touched=t_terminal('pro',$project,$session,'touch demo/notes.txt');
    if ($touched['state']!=='succeeded' || !isset($touched['files']['demo/notes.txt'])) t_fail('touch: '.json_encode($touched));
    t_ok('touch creates a real project file in the folder the previous command made');
    t_post('pro','workspace/apply-output',['id'=>$project,'revision'=>t_revision($project),'run_id'=>$touched['local_id']]);
    $read=t_terminal('pro',$project,$session,'cat demo/notes.txt');
    if ($read['state']!=='succeeded' || trim($read['stdout'])!=='') t_fail('cat: '.json_encode($read));
    t_ok('the file the terminal created is readable from the same project');
    $listing=t_terminal('pro',$project,$session,'ls');
    if ($listing['state']!=='succeeded' || str_contains($listing['stdout'],'noventix_terminal.py')) t_fail('internal entrypoint leaked into ls: '.json_encode($listing));
    t_ok('ls never shows the entrypoint PHP injects');

    echo "\nerrors\n";
    $pro=t_project('pro');
    $gs=t_open('pro',$pro);
    $err=t_terminal('pro',$pro,$gs,'rm -rf /');
    if (!in_array($err['state'],['program_error','succeeded'],true)) t_fail('unsupported command state: '.json_encode($err));
    if ($err['state']!=='program_error' || !str_contains($err['stderr'],'not a shell') || $err['exit_code']!==2 || str_contains($err['stderr'],'Traceback')) t_fail('unsupported command: '.json_encode($err));
    t_ok('shell command → one-line "not a shell" message, exit 2, no host shell');
    $err=t_terminal('pro',$pro,$gs,'cat ../../../etc/passwd');
    if ($err['state']!=='program_error' || $err['exit_code']!==2 || !str_contains($err['stderr'],'Only project-relative paths') || str_contains($err['stderr'],'Traceback')) t_fail('path traversal: '.json_encode($err));
    t_ok('path traversal refused with clean message');
    $err=t_terminal('pro',$pro,$gs,"python -c 'import sys; sys.exit(3)'");
    if ($err['exit_code']!==3) t_fail('explicit exit code lost: '.json_encode($err));
    t_ok('non-zero exit code 3 preserved');
    $err=t_terminal('pro',$pro,$gs,"python -c \"import sys; sys.stderr.write('boom\\n'); sys.exit(2)\"");
    if ($err['exit_code']!==2 || !str_contains($err['stderr'],'boom')) t_fail('stderr capture: '.json_encode($err));
    t_ok('python exit 2 with stderr captured');

    echo "\nmulti-file project, working directory and datasets\n";
    $out=t_terminal('pro',$pro,$gs,'python main.py');
    if ($out['state']!=='succeeded' || trim($out['stdout'])!=='9 10') t_fail('multi-file entry: '.json_encode($out));
    t_ok('main.py imports lib.shapes and reads datasets/course/scores.csv → 9 10');
    $out=t_terminal('pro',$pro,$gs,'python lib/show.py');
    if ($out['state']!=='succeeded' || trim($out['stdout'])!=='16') t_fail('nested script: '.json_encode($out));
    t_ok('nested script imports its sibling module → 16');
    $out=t_terminal('pro',$pro,$gs,'pwd');
    if (trim($out['stdout'])!=='/workspace') t_fail('pwd: '.json_encode($out));
    $out=t_terminal('pro',$pro,$gs,'ls');
    if (!str_contains($out['stdout'],'datasets/') || !str_contains($out['stdout'],'lib/') || !str_contains($out['stdout'],'main.py')) t_fail('ls root: '.json_encode($out));
    t_ok('pwd and ls show the project working directory');
    $out=t_terminal('pro',$pro,$gs,'ls datasets/course');
    if (trim($out['stdout'])!=='scores.csv') t_fail('ls folder: '.json_encode($out));
    $out=t_terminal('pro',$pro,$gs,'cat datasets/course/scores.csv');
    if (trim($out['stdout'])!=="name,score\nada,10") t_fail('cat csv: '.json_encode($out));
    t_ok('ls and cat reach a nested dataset folder by relative path');
    $err=t_terminal('pro',$pro,$gs,'cd /etc');
    if ($err['exit_code']!==2 || !str_contains($err['stderr'],'Only project-relative paths')) t_fail('cd outside: '.json_encode($err));
    $err=t_terminal('pro',$pro,$gs,'cd main.py');
    if ($err['exit_code']!==2 || !str_contains($err['stderr'],'Not a directory')) t_fail('cd file: '.json_encode($err));
    t_ok('cd stays inside the workspace and rejects a file path');
    // A `cd` is only truthful if the next command really starts there, so the
    // directory is checked through a separate run and through the session row.
    $out=t_terminal('pro',$pro,$gs,'cd datasets/course');
    if ($out['state']!=='succeeded' || trim($out['stdout'])!=='/workspace/datasets/course') t_fail('cd into a folder: '.json_encode($out));
    $out=t_terminal('pro',$pro,$gs,'pwd');
    if (trim($out['stdout'])!=='/workspace/datasets/course') t_fail('cwd did not persist into the next command: '.json_encode($out));
    [$status,$state]=t_post('pro','workspace/terminal-state',['id'=>$pro,'session'=>$gs]);
    if ($status!==200 || ($state['cwd'] ?? null)!=='datasets/course') t_fail('session cwd: '.json_encode($state));
    t_ok('cd persists in the session and is reported as the project-relative directory');
    $out=t_terminal('pro',$pro,$gs,'cd ..');
    if (trim($out['stdout'])!=='/workspace/datasets') t_fail('cd ..: '.json_encode($out));
    $out=t_terminal('pro',$pro,$gs,'pwd');
    if (trim($out['stdout'])!=='/workspace/datasets') t_fail('cd .. did not move: '.json_encode($out));
    $out=t_terminal('pro',$pro,$gs,'cd /workspace');
    $out=t_terminal('pro',$pro,$gs,'pwd');
    if (trim($out['stdout'])!=='/workspace') t_fail('back to root: '.json_encode($out));
    $other=t_open('pro',$pro);
    $out=t_terminal('pro',$pro,$other,'pwd');
    if (trim($out['stdout'])!=='/workspace') t_fail('cwd leaked into another session: '.json_encode($out));
    t_ok('the directory never leaves the project and never leaks into another session');

    echo "\nsession lifecycle and ownership\n";
    [$status,$closed]=t_post('pro','workspace/terminal-close',['id'=>$pro,'revision'=>t_revision($pro),'session'=>$gs]);
    if ($status!==200 || $closed['state']!=='closed') t_fail('close: '.json_encode($closed));
    [$status,$json,$raw]=t_post('pro','workspace/run',['id'=>$pro,'revision'=>t_revision($pro),'request_key'=>t_uuid(),'entrypoint'=>'main.py','terminal_command'=>'pwd','terminal_session'=>$gs]);
    t_expect_error([$status,$json,$raw],'بسته شده','closed session rejects commands');
    t_expect_error(t_post('pro','workspace/terminal-state',['id'=>$pro,'session'=>'00000000-0000-4000-8000-000000000000']),'پیدا نشد','unknown session id');

    // pro2 is a different account on the same plan: ownership, not the plan,
    // must decide whether a session can be read or reused.
    $pro2=t_project('pro2');
    $gs2=t_open('pro2',$pro2);
    t_expect_error(t_post('pro','workspace/terminal-state',['id'=>$pro2,'session'=>$gs2]),'پیدا نشد','another user cannot read the session');
    t_expect_error(t_post('pro','workspace/terminal-close',['id'=>$pro2,'session'=>$gs2]),'پیدا نشد','another user cannot close the session');
    $proProject=t_project('pro');
    t_expect_error(t_post('pro','workspace/terminal-state',['id'=>$proProject,'session'=>$gs2]),'پیدا نشد','another user cannot read a session by project');
    $gs3=t_open('pro',$proProject);
    t_expect_error(t_post('pro','workspace/terminal-state',['id'=>$pro2,'session'=>$gs3]),'پیدا نشد','session is bound to its own project');
    t_expect_error(t_post('pro','workspace/run',['id'=>$pro2,'revision'=>t_revision($pro2),'request_key'=>t_uuid(),'entrypoint'=>'main.py','terminal_command'=>'pwd','terminal_session'=>$gs3]),'پیدا نشد','session cannot run in another project');
    t_ok('sessions are scoped by owner and project');
    $s2=t_open('pro2',$pro2);
    t_expect_error(t_post('pro','workspace/run',['id'=>$pro2,'revision'=>t_revision($pro2),'request_key'=>t_uuid(),'entrypoint'=>'main.py','terminal_command'=>'pwd','terminal_session'=>$session]),'پیدا نشد','session from project A refused in project B');
    t_ok('cross-project session reuse refused');

    echo "\nstop, timeout, disconnection\n";
    $g4=t_open('pro',$pro);
    $run=t_run('pro',$pro,$g4,'python -c "while True: pass"');
    $local=(int)$run['local_id'];
    usleep(1500000);
    [$status,$cancel]=t_post('pro','workspace/cancel',['id'=>$pro,'revision'=>t_revision($pro),'run_id'=>$local]);
    if ($status!==200) t_fail('cancel: '.$status);
    $out=t_wait('pro',$local);
    if (!in_array($out['state'],['cancelled','succeeded','cancelling'],true)) t_fail('cancel state: '.json_encode($out));
    if ($out['state']!=='succeeded' && $out['exit_code']!==1) t_fail('stopped run exit code: '.json_encode($out));
    t_ok('running process stopped via workspace/cancel → '.$out['state']);

    $timeoutSeen=false;
    for ($attempt=0;$attempt<2 && !$timeoutSeen;$attempt++) {
        $started=microtime(true);
        $run=t_run('pro',$pro,$g4,'python -c "import time; time.sleep(60)"');
        $out=t_wait('pro',(int)$run['local_id'],90);
        $ran=microtime(true)-$started;
        if (in_array($out['state'],['timeout','cancelled'],true)) $timeoutSeen=true;
    }
    if (!$timeoutSeen) t_fail('no timeout observed');
    if ($out['exit_code']!==1) t_fail('timeout exit code: '.json_encode($out));
    // The plan bought 60 seconds. A run cut short near 25 would mean the
    // sandbox is still applying a fixed limit instead of the accepted policy.
    if ($out['state']==='timeout' && $ran<55) t_fail('sandbox stopped early at '.round($ran,1).'s: '.json_encode($out));
    t_ok('long command ends at the sandbox wall clock ('.$out['state'].', '.round($ran,1).'s) with exit 1');

    // Disconnection: the command was started before the client went away and
    // the result stays readable later by id, independent of any live stream.
    $run=t_run('pro',$pro,$g4,'python -c "print(\'after\')"');
    $local=(int)$run['local_id'];
    sleep(3);
    $out=t_wait('pro',$local);
    if (trim($out['stdout'])!=='after') t_fail('resume after disconnect: '.json_encode($out));
    [$status,$again]=t_get('pro','workspace/run-state',['id'=>$local]);
    if ($status!==200 || trim($again['stdout'])!=='after') t_fail('repeated poll changed the result');
    t_ok('result survives a disconnect and repeated polls are stable');
    [$status,$json,$raw]=t_get('pro2','workspace/run-state',['id'=>$local]);
    t_expect_error([$status,$json,$raw],'پیدا نشد','another user cannot read the run result');

    echo "\nstop — the process dies, the output already printed is kept, the session survives\n";
    // The new contract of the Stop button: the run is cancelled for real, the
    // lines it had already written come back, and the session is still usable
    // afterwards. A stop prints nothing on its own.
    //
    // The command prints one line a second, so waiting a few seconds is proof
    // that output really existed before the stop: the run is then cancelled
    // while it is still sleeping, and whatever comes back can only have been
    // read out of the running sandbox. Stopping a process that had not printed
    // yet would prove nothing either way.
    $life=t_open('pro',$pro);
    $run=t_run('pro',$pro,$life,'python -c "import time; [print(\'tick\',i,flush=True) or time.sleep(1) for i in range(1,60)]"');
    $local=(int)$run['local_id'];
    t_running('pro',$local);
    usleep(6000000);
    [$status,$first]=t_post('pro','workspace/cancel',['id'=>$pro,'revision'=>t_revision($pro),'run_id'=>$local,'session'=>$life]);
    if ($status!==200) t_fail('stop: '.json_encode($first));
    // A second press must not break anything: it asks for the same stop again
    // and the server answers with the state it holds, not with an error.
    [$status,$second]=t_post('pro','workspace/cancel',['id'=>$pro,'revision'=>t_revision($pro),'run_id'=>$local,'session'=>$life]);
    if ($status!==200) t_fail('a repeated stop must stay harmless: '.json_encode($second));
    $out=t_wait('pro',$local);
    $ticks=preg_match_all('/^tick \d+$/m',(string)$out['stdout']);
    if ($ticks<2) t_fail('a stopped command lost the output it had printed: '.json_encode($out));
    if (str_contains((string)$out['stdout'],'tick 1')===false) t_fail('the first line printed before the stop is missing: '.json_encode($out));
    if ($out['exit_code']!==1) t_fail('a stopped command must report a failure exit code: '.json_encode($out));
    t_ok('stop → '.$out['state'].', exit '.$out['exit_code'].', and the '.$ticks.' lines printed before the stop are kept');
    [$status,$reported]=t_post('pro','workspace/terminal-state',['id'=>$pro,'session'=>$life]);
    if ($status!==200 || ($reported['state'] ?? '')!=='open') t_fail('the stop closed the session: '.json_encode($reported));
    $out=t_terminal('pro',$pro,$life,'pwd');
    if ($out['state']!=='succeeded' || trim($out['stdout'])!=='/workspace' || $out['exit_code']!==0) t_fail('a command after a stop: '.json_encode($out));
    t_ok('after a stop the same session still runs the next command (pwd, exit 0)');
    t_post('pro','workspace/terminal-close',['id'=>$pro,'revision'=>t_revision($pro),'session'=>$life]);

    echo "\nstop — it kills its own run and no other session's\n";
    $ownA=t_open('pro',$pro);
    $ownB=t_open('pro',$pro);
    $runA=t_run('pro',$pro,$ownA,'python -c "import time; time.sleep(45)"');
    $runB=t_run('pro',$pro,$ownB,'python -c "import time; time.sleep(4); print(\'alive\')"');
    t_running('pro',(int)$runA['local_id']);
    usleep(1000000);
    [$status,$cancelA]=t_post('pro','workspace/cancel',['id'=>$pro,'revision'=>t_revision($pro),'run_id'=>(int)$runA['local_id'],'session'=>$ownA]);
    if ($status!==200) t_fail('stop A: '.json_encode($cancelA));
    $outA=t_wait('pro',(int)$runA['local_id']);
    $outB=t_wait('pro',(int)$runB['local_id'],90);
    if ($outA['state']!=='cancelled') t_fail('the stopped run: '.json_encode($outA));
    if ($outB['state']!=='succeeded' || trim($outB['stdout'])!=='alive') t_fail('stopping one session killed the other session\'s run: '.json_encode($outB));
    t_ok('stopping session A cancelled its run while session B\'s run completed (alive)');
    t_post('pro','workspace/terminal-close',['id'=>$pro,'revision'=>t_revision($pro),'session'=>$ownA]);
    t_post('pro','workspace/terminal-close',['id'=>$pro,'revision'=>t_revision($pro),'session'=>$ownB]);

    echo "\nreconnect — the same session comes back, never a duplicate\n";
    $resume=t_open('pro',$pro);
    // A reconnect is just an open with the id this tab remembers.
    [$status,$again]=t_post('pro','workspace/terminal-open',['id'=>$pro,'revision'=>t_revision($pro),'session'=>$resume]);
    if ($status!==201 || ($again['id'] ?? '')!==$resume || ($again['resumed'] ?? false)!==true) t_fail('resume: '.json_encode($again));
    t_ok('opening with the remembered id returns the same session (resumed: true)');
    // Six reconnects in a row must not insert six rows or spend a plan slot
    // each: the row is reused while it is open.
    $before=t_count("SELECT COUNT(*) FROM workspace_terminal_sessions WHERE state='open' AND owner_id=(SELECT user_id FROM projects WHERE id=?)",[$pro]);
    for ($i=0;$i<6;$i++) {
        [$status,$again]=t_post('pro','workspace/terminal-open',['id'=>$pro,'revision'=>t_revision($pro),'session'=>$resume]);
        if ($status!==201 || ($again['id'] ?? '')!==$resume) t_fail('repeated reconnect: '.json_encode($again));
    }
    $after=t_count("SELECT COUNT(*) FROM workspace_terminal_sessions WHERE state='open' AND owner_id=(SELECT user_id FROM projects WHERE id=?)",[$pro]);
    if ($after!==$before) t_fail("six reconnects wrote $after open sessions instead of $before");
    t_ok('six reconnects in a row reuse the row (open sessions: '.$before.' → '.$after.')');
    // Two reconnects racing each other, as two real processes at once.
    $raced=t_post_parallel('pro','workspace/terminal-open',[
        ['id'=>$pro,'revision'=>t_revision($pro),'session'=>$resume],
        ['id'=>$pro,'revision'=>t_revision($pro),'session'=>$resume],
    ]);
    foreach ($raced as [$status,$json]) {
        if ($status!==201 || ($json['id'] ?? '')!==$resume) t_fail('a reconnect raced the other: '.$status.' '.json_encode($json));
    }
    t_ok('two simultaneous reconnects both answer with the same session');
    [$status,$listing]=t_post('pro','workspace/terminal-sessions',['id'=>$pro,'revision'=>t_revision($pro)]);
    if ($status!==200) t_fail('sessions listing: '.$status);
    $mine=array_values(array_filter($listing['sessions'],static fn(array $row): bool=>$row['id']===$resume));
    if (count($mine)!==1 || ($mine[0]['state'] ?? '')!=='open') t_fail('the listing: '.json_encode($listing));
    t_ok('the project\'s session listing shows that session once');
    // A closed id is not silently reused: the user gets a controlled new
    // session instead of a page that says connected to nothing.
    t_post('pro','workspace/terminal-close',['id'=>$pro,'revision'=>t_revision($pro),'session'=>$resume]);
    [$status,$fresh]=t_post('pro','workspace/terminal-open',['id'=>$pro,'revision'=>t_revision($pro),'session'=>$resume]);
    if ($status!==201 || ($fresh['id'] ?? '')===$resume || ($fresh['resumed'] ?? true)!==false) t_fail('a closed id must give a new session: '.json_encode($fresh));
    t_ok('a closed session id is replaced by a new session, never reused silently');
    t_post('pro','workspace/terminal-close',['id'=>$pro,'revision'=>t_revision($pro),'session'=>$fresh['id']]);

    echo "\nreconnect during a running command — the run survives and the page can resume it\n";
    $live=t_open('pro',$pro);
    $run=t_run('pro',$pro,$live,'python -c "import time; time.sleep(5); print(\'kept\')"');
    $local=(int)$run['local_id'];
    usleep(1200000);
    // This is what a page reload reads: the run left in flight by the previous
    // session, never re-sent and never replayed.
    [$status,$data]=t_get('pro','workspace/data',['id'=>$pro]);
    if ($status!==200 || !is_array($data['pending_run'] ?? null)) t_fail('no pending run after a reload: '.json_encode($data['pending_run'] ?? null));
    if ((int)$data['pending_run']['id']!==$local || $data['pending_run']['entrypoint']!=='noventix_terminal.py') t_fail('pending run: '.json_encode($data['pending_run']));
    t_ok('a reload during the command still finds it as pending (id '.$local.', noventix_terminal.py)');
    [$status,$again]=t_post('pro','workspace/terminal-open',['id'=>$pro,'revision'=>t_revision($pro),'session'=>$live]);
    if ($status!==201 || ($again['id'] ?? '')!==$live || ($again['resumed'] ?? false)!==true) t_fail('reconnect during a run: '.json_encode($again));
    $out=t_wait('pro',$local);
    if ($out['state']!=='succeeded' || trim($out['stdout'])!=='kept') t_fail('the run did not survive the reconnect: '.json_encode($out));
    t_ok('the reconnect returned the same session and the run still settled (kept)');
    t_post('pro','workspace/terminal-close',['id'=>$pro,'revision'=>t_revision($pro),'session'=>$live]);

    echo "\nfilesystem — the Explorer and the terminal are the same project\n";
    // Explorer → Terminal: a file saved through the endpoint the editor's Save
    // button calls is what `cat` reads.
    [$status,$data]=t_get('pro','workspace/data',['id'=>$pro]);
    if ($status!==200) t_fail('workspace data: '.$status);
    $map=$data['files'];
    $map['explorer.txt']=['kind'=>'file','data'=>base64_encode("from the explorer\n")];
    [$status,$saved]=t_post('pro','workspace/save',['id'=>$pro,'revision'=>t_revision($pro),'files'=>json_encode($map)]);
    if ($status!==200) t_fail('a save from the Explorer: '.$status);
    $sync=t_open('pro',$pro);
    $out=t_terminal('pro',$pro,$sync,'cat explorer.txt');
    if (trim($out['stdout'])!=='from the explorer') t_fail('the sandbox did not receive the saved file: '.json_encode($out));
    t_ok('a file saved in the Explorer is what the terminal reads (Explorer → Terminal)');

    // The epic's own scenario: mkdir, cd, touch in the terminal, write the
    // Python from the Explorer, run it from the terminal, rename it from the
    // Explorer and see the new name in the terminal.
    $out=t_terminal('pro',$pro,$sync,'mkdir final_test');
    if (trim($out['stdout'])!=='' || $out['exit_code']!==0) t_fail('mkdir final_test: '.json_encode($out));
    if (!isset($out['files']['final_test'])) t_fail('mkdir did not report the new folder: '.json_encode($out['files'] ?? null));
    // The panel writes a command's file changes back into the project as soon
    // as the run settles; the suite does the same before the next command, so
    // each run works against the tree the browser would really show.
    [$status,$applied]=t_post('pro','workspace/apply-output',['id'=>$pro,'revision'=>t_revision($pro),'run_id'=>$out['local_id']]);
    if ($status!==200) t_fail('apply after mkdir: '.json_encode($applied));
    $out=t_terminal('pro',$pro,$sync,'cd final_test');
    if (trim($out['stdout'])!=='/workspace/final_test') t_fail('cd final_test: '.json_encode($out));
    [$status,$state]=t_post('pro','workspace/terminal-state',['id'=>$pro,'session'=>$sync]);
    if (($state['cwd'] ?? null)!=='final_test') t_fail('the session cwd: '.json_encode($state));
    [$status,$reopened]=t_post('pro','workspace/terminal-open',['id'=>$pro,'revision'=>t_revision($pro),'session'=>$sync]);
    if ($status!==201 || ($reopened['cwd'] ?? null)!=='final_test') t_fail('a reconnect lost the working directory: '.json_encode($reopened));
    t_ok('cd is saved in the session and a reconnect restores it (final_test)');
    $out=t_terminal('pro',$pro,$sync,'touch main.py');
    if (!isset($out['files']['final_test/main.py'])) t_fail('touch main.py in final_test: '.json_encode($out['files'] ?? null));
    [$status,$applied]=t_post('pro','workspace/apply-output',['id'=>$pro,'revision'=>t_revision($pro),'run_id'=>$out['local_id']]);
    if ($status!==200) t_fail('apply after touch: '.json_encode($applied));
    [$status,$data]=t_get('pro','workspace/data',['id'=>$pro]);
    if (!isset($data['files']['final_test/main.py'])) t_fail('the file touch made is not in the Explorer manifest');
    t_ok('mkdir / cd / touch in the terminal created real project files (Terminal → Explorer)');

    $program="print(\"NOVENTIX_TERMINAL_FILESYSTEM_OK\")\n";
    $data['files']['final_test/main.py']=['kind'=>'file','data'=>base64_encode($program)];
    [$status,$saved]=t_post('pro','workspace/save',['id'=>$pro,'revision'=>$data['revision'],'files'=>json_encode($data['files'])]);
    if ($status!==200) t_fail('saving main.py from the Explorer: '.json_encode($saved));
    $out=t_terminal('pro',$pro,$sync,'cat main.py');
    if (trim($out['stdout'])!==trim($program)) t_fail('cat main.py after the Explorer save: '.json_encode($out));
    $out=t_terminal('pro',$pro,$sync,'python main.py');
    if ($out['state']!=='succeeded' || trim($out['stdout'])!=='NOVENTIX_TERMINAL_FILESYSTEM_OK' || $out['exit_code']!==0) t_fail('python main.py after the Explorer save: '.json_encode($out));
    t_ok('the Python saved from the Explorer runs from the terminal → NOVENTIX_TERMINAL_FILESYSTEM_OK');

    // Explorer rename: the same server-side operation the file tree calls.
    [$status,$renamed]=t_post('pro','workspace/files',['id'=>$pro,'revision'=>t_revision($pro),'operation'=>'rename','parent'=>'','path'=>'final_test/main.py','target'=>'final_test/renamed.py','recursive'=>'0']);
    if ($status!==200) t_fail('rename from the Explorer: '.json_encode($renamed));
    $out=t_terminal('pro',$pro,$sync,'ls');
    if (trim($out['stdout'])!=='renamed.py') t_fail('the terminal does not see the Explorer rename: '.json_encode($out));
    $out=t_terminal('pro',$pro,$sync,'cat renamed.py');
    if (trim($out['stdout'])!==trim($program)) t_fail('the renamed file lost its content: '.json_encode($out));
    t_ok('a rename in the Explorer is the name the terminal lists (Explorer → Terminal)');
    // And a file the terminal makes shows up in the manifest the tree draws.
    $out=t_terminal('pro',$pro,$sync,'touch from_terminal.txt');
    if (!isset($out['files']['final_test/from_terminal.txt'])) t_fail('touch from_terminal.txt: '.json_encode($out['files'] ?? null));
    [$status,$applied]=t_post('pro','workspace/apply-output',['id'=>$pro,'revision'=>t_revision($pro),'run_id'=>$out['local_id']]);
    if ($status!==200) t_fail('apply after touch: '.json_encode($applied));
    [$status,$after]=t_get('pro','workspace/data',['id'=>$pro]);
    if (!isset($after['files']['final_test/from_terminal.txt'])) t_fail('the file the terminal made is not in the Explorer manifest');
    t_ok('a file the terminal created appears in the Explorer manifest');
    t_post('pro','workspace/terminal-close',['id'=>$pro,'revision'=>t_revision($pro),'session'=>$sync]);

    echo "\ncommand coverage — every supported verb through the panel pipeline\n";
    // Each row is a real run in a real sandbox; a row passes only when its own
    // output was checked against what the command promises. The pro plan is
    // full, so one session holds them all.
    $plans=[
        ['pwd','pwd',static fn(array $o): bool=>trim($o['stdout'])==='/workspace','the project root',false],
        ['ls','ls',static fn(array $o): bool=>str_contains($o['stdout'],'main.py')&&str_contains($o['stdout'],'datasets/'),'folders first, then files',false],
        ['dir','dir',static fn(array $o): bool=>str_contains($o['stdout'],'main.py'),'same as ls',false],
        ['ls -a','ls -a',static fn(array $o): bool=>!str_contains($o['stdout'],'noventix_terminal.py'),'-a includes dotfiles, never the internal entrypoint',false],
        ['ls -la','ls -la',static fn(array $o): bool=>str_contains($o['stdout'],'main.py')&&str_contains($o['stdout'],'data.txt'),'-l adds the size of each entry',false],
        ['tree','tree',static fn(array $o): bool=>str_contains($o['stdout'],'main.py')&&str_contains($o['stdout'],'datasets/'),'the whole project as a tree',false],
        ['find .','find .',static fn(array $o): bool=>str_contains($o['stdout'],'datasets/course/scores.csv')&&str_contains($o['stdout'],'main.py'),'every path under the project',false],
        ['find . -name "*.csv"','find . -name "*.csv"',static fn(array $o): bool=>trim($o['stdout'])==='datasets/course/scores.csv','a quoted name pattern',false],
        ['grep -n <text> <file>','grep -n alpha data.txt',static fn(array $o): bool=>trim($o['stdout'])==='data.txt:1:alpha','the line number and the matching line',false],
        ['grep <text> <file>','grep beta data.txt',static fn(array $o): bool=>trim($o['stdout'])==='data.txt:beta','without -n no line number',false],
        ['head -n 1 <file>','head -n 1 data.txt',static fn(array $o): bool=>trim($o['stdout'])==='alpha','the first line',false],
        ['tail -n 1 <file>','tail -n 1 data.txt',static fn(array $o): bool=>trim($o['stdout'])==='beta','the last line',false],
        ['wc <file>','wc data.txt',static fn(array $o): bool=>preg_match('/^2 2 11 data\.txt$/',trim($o['stdout']))===1,'lines, words and bytes',false],
        ['mkdir -p <path>','mkdir -p nested/a/b',static fn(array $o): bool=>isset($o['files']['nested/a/b']),'a nested folder in one command',true],
        ['ls <dir>','ls nested/a',static fn(array $o): bool=>preg_match('~^b/?$~',trim($o['stdout']))===1,'the folder listing (a folder is marked with /)',false],
        ['touch <file>','touch nested/a/b/example.txt',static fn(array $o): bool=>isset($o['files']['nested/a/b/example.txt']),'an empty file inside it',true],
        ['cat <file>','cat nested/a/b/example.txt',static fn(array $o): bool=>trim($o['stdout'])===''&&$o['exit_code']===0,'an empty file reads empty, exit 0',false],
        ['cp <source> <target>','cp data.txt copy.txt',static fn(array $o): bool=>($o['state']??'')==='succeeded','a real copy',true],
        ['cat <file> (the copy)','cat copy.txt',static fn(array $o): bool=>trim($o['stdout'])==="alpha\nbeta",'the copy has the source content',false],
        ['mv <source> <target>','mv copy.txt renamed.txt',static fn(array $o): bool=>($o['state']??'')==='succeeded','a real rename inside the project',true],
        ['cat <file> (after mv)','cat renamed.txt',static fn(array $o): bool=>trim($o['stdout'])==="alpha\nbeta",'the renamed file keeps its content',false],
        ['cp "<path with spaces>"','cp data.txt "copy of data.txt"',static fn(array $o): bool=>($o['state']??'')==='succeeded','a quoted target path with a space',true],
        ['cat "<path with spaces>"','cat "copy of data.txt"',static fn(array $o): bool=>trim($o['stdout'])==="alpha\nbeta",'the quoted path is read back',false],
        ['cd <dir>','cd nested/a',static fn(array $o): bool=>trim($o['stdout'])==='/workspace/nested/a','the directory is carried to the next command',false],
        ['pwd (after cd)','pwd',static fn(array $o): bool=>trim($o['stdout'])==='/workspace/nested/a','the session stayed there',false],
        ['cd ..','cd ..',static fn(array $o): bool=>trim($o['stdout'])==='/workspace/nested','one level up',false],
        ['cd /workspace','cd /workspace',static fn(array $o): bool=>trim($o['stdout'])==='/workspace','back to the project root',false],
        ['python --version','python --version',static fn(array $o): bool=>preg_match('/^3\.[0-9]+/',trim($o['stdout']))===1,'the interpreter version',false],
        ['python3 --version','python3 --version',static fn(array $o): bool=>preg_match('/^3\.[0-9]+/',trim($o['stdout']))===1,'the same interpreter under its other name',false],
        ['pip list','pip list',static fn(array $o): bool=>str_contains($o['stdout'],'numpy=='),'the preinstalled packages',false],
        ['python -m pip list','python -m pip list',static fn(array $o): bool=>str_contains($o['stdout'],'numpy=='),'the same list through the interpreter',false],
        ['pip show <package>','pip show numpy',static fn(array $o): bool=>str_contains($o['stdout'],'Name: numpy')&&str_contains($o['stdout'],'Version:'),'one package\'s metadata',false],
        ['pip show <missing>','pip show not-a-real-package',static fn(array $o): bool=>$o['exit_code']===2&&str_contains($o['stderr'],'Package not installed'),'an honest failure for a package that is not there',false],
        ['pip install <package>','pip install numpy',static fn(array $o): bool=>$o['exit_code']===2&&str_contains($o['stderr'],'preinstalled'),'refused: no network, packages are preinstalled',false],
        ['python -m pip show <package>','python -m pip show numpy',static fn(array $o): bool=>str_contains($o['stdout'],'Name: numpy'),'the same through the interpreter',false],
        ['python main.py','python main.py',static fn(array $o): bool=>trim($o['stdout'])==='9 10','a project script imports its own modules and datasets',false],
        ['python -m pytest','python -m pytest',static fn(array $o): bool=>$o['exit_code']===2&&str_contains($o['stderr'],'pytest is not installed'),'an honest refusal, exit 2, not a fake pass',false],
        ['help','help',static fn(array $o): bool=>str_contains($o['stdout'],'python main.py')&&str_contains($o['stdout'],'pip show'),'the command reference lists what really exists',false],
        ['type <file>','type data.txt',static fn(array $o): bool=>trim($o['stdout'])==="alpha\nbeta",'the Windows name for cat',false],
        ['unsupported command','echo hello',static fn(array $o): bool=>$o['exit_code']===2&&str_contains($o['stderr'],'not a shell'),'a shell verb says it is not a shell, exit 2',false],
        ['stdout and stderr apart','python -c "import sys; print(\'out\'); print(\'err\', file=sys.stderr)"',static fn(array $o): bool=>trim($o['stdout'])==='out'&&trim($o['stderr'])==='err','two separate streams, never merged',false],
    ];
    $cover=t_open('pro',$pro);
    foreach ($plans as [$syntax,$command,$check,$note,$apply]) {
        $out=t_terminal('pro',$pro,$cover,$command);
        if ($check($out)!==true) t_fail($syntax.' ('.$command.'): '.json_encode($out));
        if ($apply) {
            [$status,$applied]=t_post('pro','workspace/apply-output',['id'=>$pro,'revision'=>t_revision($pro),'run_id'=>$out['local_id']]);
            if ($status!==200) t_fail('apply after '.$command.': '.json_encode($applied));
        }
        t_ok($syntax.' | '.$out['state'].' | exit '.$out['exit_code'].' | '.$note);
    }
    t_post('pro','workspace/terminal-close',['id'=>$pro,'revision'=>t_revision($pro),'session'=>$cover]);

    echo "\nnotebook challenge — the assessment grades the notebook and pays XP\n";
    $challenge=(int)file_get_contents(TEST_T_ROOT.'/u-pro-challenge');
    // The cases phase speaks HTTP only; the catalogue is read from its file
    // rather than from the app's constants, which this process never loads.
    $catalog=json_decode((string)file_get_contents(ROOT.'/curriculum/catalog.json'),true,512,JSON_THROW_ON_ERROR);
    $definition=$catalog[0];
    [$status,$document,$raw]=t_get('pro','workspace/notebook',['id'=>$challenge,'document'=>'main.ipynb']);
    if ($status!==200 || !isset($document['revision'])) t_fail("open challenge notebook: $status $raw");
    // The reference solution minus its script entry block: the notebook is the
    // file the learner works in, and the grader adds its own call.
    $solution=(string)file_get_contents(ROOT.'/curriculum/solutions/'.$definition['key'].'.py');
    $solution=(string)preg_split('/\nif __name__ == .__main__.:/',$solution)[0];
    $cells=json_encode([
        ['id'=>t_uuid(),'type'=>'code','source'=>$solution],
        ['id'=>t_uuid(),'type'=>'code','source'=>"# noventix:runner\nif __name__ == '__main__':\n    result = solve(json.loads(Path('request.json').read_text()))\n    Path('result.json').write_text(json.dumps(result, allow_nan=False))\n"],
    ],JSON_THROW_ON_ERROR);
    [$status,$saved,$raw]=t_post('pro','workspace/notebook-save',['id'=>$challenge,'document'=>'main.ipynb','revision'=>(int)$document['revision'],'cells'=>$cells]);
    if ($status!==200 || ($saved['saved'] ?? false)!==true) t_fail("save challenge notebook: $status $raw");
    t_ok('the notebook document holds the learner cells');
    // The browser writes the .ipynb before an assessment, so the graded
    // snapshot is exactly the project file; this mirrors that save.
    [$status,$savedFile,$raw]=t_post('pro','workspace/notebook-file-save',['id'=>$challenge,'document'=>'main.ipynb']);
    if ($status!==200 || ($savedFile['saved'] ?? false)!==true) t_fail("save challenge notebook file: $status $raw");
    t_ok('the notebook file is written into the project');

    $key=t_uuid();
    [$status,$submitted,$raw]=t_post('pro','workspace/run',['id'=>$challenge,'revision'=>t_revision($challenge),'request_key'=>$key,'entrypoint'=>'main.ipynb','terminal_command'=>'','assess'=>'1']);
    if (!in_array($status,[200,202],true) || empty($submitted['local_id'])) t_fail("submit notebook assessment: $status $raw");
    $local=(int)$submitted['local_id'];
    $state=null;
    $terminal=['succeeded','program_error','timeout','dependency_error','memory_limit','cpu_limit','artifact_limit','output_limit','infrastructure_error','cancelled'];
    for ($i=0;$i<120;$i++) {
        [$status,$state]=t_get('pro','workspace/run-state',['id'=>$local]);
        if ($status===200 && in_array($state['state'] ?? '',$terminal,true)) break;
        usleep(500000);
    }
    if (!is_array($state) || ($state['state'] ?? '')!=='succeeded') t_fail('notebook assessment run: '.json_encode($state));
    if (($state['assessment']['passed'] ?? false)!==true) t_fail('notebook assessment did not pass: '.json_encode($state['assessment'] ?? null));
    $checks=$state['assessment']['checks'] ?? [];
    if (!$checks || count(array_filter($checks,static fn($c)=>($c['passed'] ?? null)===true))!==count($checks)) t_fail('a notebook criterion did not pass: '.json_encode($checks));
    t_ok('the notebook assessment ran all '.count($checks).' criteria and passed');

    [$status,$claim,$raw]=t_post('pro','workspace/claim-xp',['id'=>$challenge,'revision'=>t_revision($challenge),'run_id'=>$local]);
    if ($status!==200 || ($claim['awarded'] ?? false)!==true || (int)($claim['xp'] ?? 0)!==(int)$definition['xp']) t_fail("claim notebook XP: $status $raw");
    t_ok('the challenge paid its catalogue XP once: '.$claim['xp']);
    [$status,$again,$raw]=t_post('pro','workspace/claim-xp',['id'=>$challenge,'revision'=>t_revision($challenge),'run_id'=>$local]);
    if ($status!==200 || ($again['already'] ?? false)!==true) t_fail("second claim was not recognised: $status $raw");
    t_ok('a second claim is answered as already collected');

    echo "\nlegacy project — opening it hands it a notebook and the assessment grades it\n";
    $legacy=(int)file_get_contents(TEST_T_ROOT.'/u-pro-legacy');
    $before=t_revision($legacy);
    // This is the request the editor makes when the project is opened.
    [$status,$opened,$raw]=t_get('pro','workspace/data',['id'=>$legacy]);
    if ($status!==200) t_fail("open the legacy project: $status $raw");
    if (($opened['entrypoint'] ?? '')!=='main.ipynb') t_fail('the upgraded project does not open on its notebook: '.json_encode($opened['entrypoint'] ?? null));
    if (($opened['files']['main.ipynb']['kind'] ?? '')!=='file') t_fail('the notebook was not written into the project');
    if (($opened['files']['main.py']['kind'] ?? '')!=='file') t_fail('the learner script was removed instead of kept');
    if ((int)$opened['revision']<=$before) t_fail('the upgrade was not saved as a revision');
    t_ok('opening the old project adds its notebook, keeps main.py and opens on the notebook');
    $migrated=json_decode((string)base64_decode((string)$opened['files']['main.ipynb']['data'],true),true,512,JSON_THROW_ON_ERROR);
    $migratedCode=implode('',array_map(static fn(array $cell):string => implode('',(array)($cell['source'] ?? [])),$migrated['cells'] ?? []));
    if (!str_contains($migratedCode,'def solve(data)')) t_fail('the code that was in main.py did not move into the notebook');
    t_ok('the learner code that was in main.py is in the notebook now');
    // The same HTTP path the panel uses: no notebook save is needed, the file
    // the project opened on is the one the assessment reads.
    $key=t_uuid();
    [$status,$submitted,$raw]=t_post('pro','workspace/run',['id'=>$legacy,'revision'=>t_revision($legacy),'request_key'=>$key,'entrypoint'=>'main.ipynb','terminal_command'=>'','assess'=>'1']);
    if (!in_array($status,[200,202],true) || empty($submitted['local_id'])) t_fail("submit the legacy assessment: $status $raw");
    $local=(int)$submitted['local_id'];
    $state=null;
    for ($i=0;$i<120;$i++) {
        [$status,$state]=t_get('pro','workspace/run-state',['id'=>$local]);
        if ($status===200 && in_array($state['state'] ?? '',$terminal,true)) break;
        usleep(500000);
    }
    if (!is_array($state) || ($state['state'] ?? '')!=='succeeded' || ($state['assessment']['passed'] ?? false)!==true) t_fail('legacy notebook assessment: '.json_encode($state));
    t_ok('the assessment grades the notebook the old project was upgraded to');
    [$status,$claim,$raw]=t_post('pro','workspace/claim-xp',['id'=>$legacy,'revision'=>t_revision($legacy),'run_id'=>$local]);
    if ($status!==200 || ($claim['awarded'] ?? false)!==true || (int)($claim['xp'] ?? 0)!==(int)$catalog[1]['xp']) t_fail("claim legacy XP: $status $raw");
    t_ok('the upgraded project pays its catalogue XP: '.$claim['xp']);

    echo "\nchallenge surface — the assessment button sits in the runbar above the guide\n";
    // The control belongs beside «بازخوانی از سرور» in the bar that sits directly
    // above the challenge guide, on every project surface. The notebook's own
    // toolbar carries notebook tools only.
    $page=t_curl('pro','GET','dashboard/workspace/'.$challenge);
    if (!preg_match('/<section class="ws-notebook".*?<\/section>/s',$page,$notebookSection)) t_fail('the notebook surface was not rendered on the project page');
    if (str_contains($notebookSection[0],'data-ws-action="assess"')) t_fail('the notebook toolbar carries the assessment button instead of the runbar');
    if (!preg_match('/<div class="ws-runbar">.*?<\/div>/s',$page,$runbar)) t_fail('the runbar was not rendered on the challenge page');
    if (!str_contains($runbar[0],'data-ws-action="assess"')) t_fail('the runbar above the guide carries no assessment button');
    if (!str_contains($runbar[0],'ارزیابی چالش')) t_fail('the assessment button has no label');
    if (!str_contains($runbar[0],'data-ws-action="reload"')) t_fail('the assessment button is not beside the reload control');
    if (strpos($page,$runbar[0])>strpos($page,'class="ws-guide"')) t_fail('the assessment bar is not above the challenge guide');
    t_ok('«ارزیابی چالش» sits beside «بازخوانی از سرور» directly above the challenge guide');
    $page=t_curl('pro','GET','dashboard/workspace/'.$project);
    if (!preg_match('/<div class="ws-runbar">.*?<\/div>/s',$page,$runbar)) t_fail('the runbar was not rendered on the Python project page');
    if (str_contains($runbar[0],'data-ws-action="assess"')) t_fail('a Python project offers an assessment button');
    if (!str_contains($runbar[0],'data-ws-action="reload"')) t_fail('the plain project lost its reload control');
    t_ok('a Python project, graded on main.py, offers no assessment button but keeps reload');

    echo "\nvalidation\n";
    // The catalogue decides the graded file: a notebook may not be handed to
    // the runner as a plain run, and a project that does not declare that
    // notebook may not be assessed through it.
    [$status,$json,$raw]=t_post('pro','workspace/run',['id'=>$challenge,'revision'=>t_revision($challenge),'request_key'=>t_uuid(),'entrypoint'=>'main.ipynb','terminal_command'=>'','assess'=>'0']);
    t_expect_error([$status,$json,$raw],'ارزیابی چالش','a notebook is not a plain run');
    [$status,$json,$raw]=t_post('pro','workspace/run',['id'=>$project,'revision'=>t_revision($project),'request_key'=>t_uuid(),'entrypoint'=>'main.ipynb','terminal_command'=>'','assess'=>'1']);
    t_expect_error([$status,$json,$raw],'معتبر نیست','an undeclared notebook entry is refused');
    [$status,$json,$raw]=t_post('pro','workspace/run',['id'=>$pro,'revision'=>t_revision($pro),'request_key'=>t_uuid(),'entrypoint'=>'main.py','terminal_command'=>'pwd','terminal_session'=>'not-a-uuid']);
    t_expect_error([$status,$json,$raw],'معتبر نیست','malformed session id');
    [$status,$json,$raw]=t_post('pro','workspace/run',['id'=>$pro,'revision'=>t_revision($pro),'request_key'=>t_uuid(),'entrypoint'=>'main.py','terminal_command'=>'pwd']);
    t_expect_error([$status,$json,$raw],'نشست بسازید','command without a session');
    [$status,$json,$raw]=t_post('pro','workspace/run',['id'=>$pro,'revision'=>t_revision($pro),'request_key'=>t_uuid(),'entrypoint'=>'main.py','terminal_command'=>'','terminal_session'=>$g4]);
    t_expect_error([$status,$json,$raw],'خالی','empty command with a session');

    echo "\nALL CASES PASSED\n";
}

$phase=$argv[1] ?? '';
if ($phase==='seed') t_seed();
elseif ($phase==='cases') t_cases();
else { fwrite(STDERR,"usage: seed|cases\n"); exit(2); }
