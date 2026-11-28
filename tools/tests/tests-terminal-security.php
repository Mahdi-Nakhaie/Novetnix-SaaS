<?php
declare(strict_types=1);

// Security and failure-mode suite for the Secure Python Terminal.
//   php tests-terminal-security.php seed   — root: throwaway DB, docroot, accounts
//   php tests-terminal-security.php cases  — www-data: real endpoints through php-fpm
//
// Every sandbox case runs inside the isolated runtime the terminal already
// uses; nothing here touches production data or another account's rows. The
// suite proves the four things a review cannot: that the sandbox refuses to
// leave its own tree, that the host's secrets never reach it, that a session
// stops accepting commands when it should, and that a request which never
// reached the runner leaves no trace behind.

define('ROOT', getenv('APP_ROOT') ?: '/var/www/noventix');
const TEST_T_ROOT='/tmp/noventix-terminal-security';
const TEST_T_DB=TEST_T_ROOT.'/db.sqlite';
const TEST_T_PUBLIC=TEST_T_ROOT.'/public';
const TEST_T_SESSIONS='/var/lib/php/sessions';
const TEST_T_CAPTCHA='K7M2Q';
const TEST_T_CSRF_FILE='/tmp/noventix-terminal-security/csrf-';

function s_fail(string $message): never { fwrite(STDERR,"FAIL: $message\n"); exit(1); }
function s_ok(string $message): void { echo "  ok  $message\n"; }

// ── seed ────────────────────────────────────────────────────────────────────
function s_seed(): void {
    require_once ROOT.'/database/connection.php';
    require_once ROOT.'/src/app.php';
    require_once ROOT.'/src/workspace.php';
    if (is_dir(TEST_T_ROOT)) shell_exec('rm -rf '.escapeshellarg(TEST_T_ROOT));
    mkdir(TEST_T_PUBLIC,0755,true);
    putenv('DB_DSN=sqlite:'.TEST_T_DB);
    $db=db();
    // A generous session budget: this suite is about isolation and lifecycle,
    // not about the plan ceiling the terminal suite already covers.
    q("INSERT INTO settings(skey,svalue) VALUES('workspace_terminal_commands','40'),('workspace_terminal_seconds','20'),('workspace_terminal_sessions','5')");

    foreach (['free','pro','pro2'] as $i=>$label) {
        $phone='0912'.str_pad((string)(7600000+$i),7,'0',STR_PAD_LEFT);
        q('INSERT INTO users(phone,name,password_hash) VALUES(?,?,?)',[$phone,'s'.$label,'x']);
        $id=(int)$db->lastInsertId();
        if (in_array($label,['pro','pro2'],true)) {
            q("INSERT INTO subscriptions(user_id,plan,status,starts_at,expires_at) VALUES(?,?,'active',?,?)",[$id,'pro',gmdate('Y-m-d H:i:s',time()-3600),gmdate('Y-m-d H:i:s',time()+86400)]);
        }
        $project=ws_create($id,0,'s-'.$label,null,[
            'main.py'=>['kind'=>'file','data'=>base64_encode("print('ok')\n")],
            'data.txt'=>['kind'=>'file','data'=>base64_encode("alpha\nbeta\n")],
        ]);
        $password='Test'.str_pad((string)($i+1),6,'0',STR_PAD_LEFT).'x';
        q('UPDATE users SET password_hash=? WHERE id=?',[password_hash($password,PASSWORD_DEFAULT),$id]);
        file_put_contents(TEST_T_ROOT.'/pw-'.$label,$password);
        file_put_contents(TEST_T_ROOT.'/login-'.$label,json_encode(['phone'=>$phone],JSON_THROW_ON_ERROR));
        file_put_contents(TEST_T_ROOT.'/u-'.$label,$project);
    }
    chmod(TEST_T_DB,0666);
    chmod(TEST_T_ROOT,0755);
    foreach (glob(TEST_T_ROOT.'/u-*') as $file) chmod($file,0644);

    // The temporary document root only adds a DB override, plus a switch that
    // points the terminal at a runner that is not there. Runner URL and token
    // still come from the FPM pool; neither is read or copied here.
    $index="<?php\ndeclare(strict_types=1);\nputenv('DB_DSN=sqlite:".TEST_T_DB."');\nputenv('NT_DEBUG=1');\n"
        ."if (isset(\$_GET['__no_runner'])) { putenv('PYTHON_RUNNER_URL=https://127.0.0.1:1'); }\n"
        ."require '/var/www/noventix/public/index.php';\n";
    file_put_contents(TEST_T_PUBLIC.'/index.php',$index);
    $boot=<<<'BOOT'
<?php
declare(strict_types=1);
putenv('DB_DSN=__DSN__');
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

// ── shared http helpers ─────────────────────────────────────────────────────
// The login, cookie-jar, CSRF and pacing helpers are the ones the terminal
// suite already uses, taken from that file rather than copied, so a fix there
// reaches this suite too. Only the two exit helpers are defined here because
// they sit outside the extracted block.
function t_fail(string $message): never { fwrite(STDERR,"FAIL: $message\n"); exit(1); }
function t_ok(string $message): void { echo "  ok  $message\n"; }
$source=file_get_contents(__DIR__.'/tests-terminal.php');
$start=strpos($source,'function t_jar');
$end=strpos($source,'// ── cases');
if ($start===false || $end===false || $end<=$start) s_fail('the terminal suite no longer exposes its helpers');
eval('?><?php '.substr($source,$start,$end-$start));

// ── cases ───────────────────────────────────────────────────────────────────
function s_sql(string $sql,array $params=[]): array {
    $db=new PDO('sqlite:'.TEST_T_DB,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
    $db->exec('PRAGMA busy_timeout=5000');
    // SQLite enforces foreign keys per connection, so this probe has to turn
    // them on exactly as the application does or it would prove nothing.
    $db->exec('PRAGMA foreign_keys=ON');
    $statement=$db->prepare($sql); $statement->execute($params);
    return $statement->fetchAll();
}
function s_session(string $label,int $project): string { return t_open($label,$project); }
// A form post whose body is too large for a shell argument: curl reads it from
// a file, so the size ceiling is tested through the same endpoint the page uses.
function s_post_raw(string $label,string $path,string $body): array {
    $file=TEST_T_ROOT.'/body-'.bin2hex(random_bytes(4));
    file_put_contents($file,$body);
    $cmd='curl -s -k --max-time 60 -b '.escapeshellarg(t_jar($label)).' -c '.escapeshellarg(t_jar($label))
        .' -X POST --data-binary @'.escapeshellarg($file)
        .' -H '.escapeshellarg('Content-Type: application/x-www-form-urlencoded')
        .' -w "\n%{http_code}" '
        .escapeshellarg('http://127.0.0.1:'.(getenv('TEST_PORT') ?: '8088').'/'.ltrim($path,'/'))
        .' -H '.escapeshellarg('Host: noventix.local');
    $raw=(string)shell_exec($cmd);
    @unlink($file);
    return t_parse($raw);
}
// A refusal is proven by the state the sandbox reported, not by the wording of
// a message, so a policy change cannot make a green test lie.
function s_state(array $out): string { return (string)($out['state'] ?? 'missing'); }
function s_stdout(array $out): string { return (string)($out['stdout'] ?? ''); }
function s_stderr(array $out): string { return (string)($out['stderr'] ?? ''); }

function s_cases(): void {
    foreach (['free','pro','pro2'] as $label) t_login($label);
    s_ok('all three accounts signed in through auth/login');
    $pro=t_project('pro'); $pro2=t_project('pro2');

    echo "\nsandbox isolation\n";
    $session=s_session('pro',$pro);

    // 1. The child process sees the environment bootstrap.py builds for it,
    //    and nothing the runner or the host holds. The allowlist is asserted as
    //    an equality, so a newly added variable is caught here rather than
    //    discovered by an attacker.
    $out=t_terminal('pro',$pro,$session,'python -c "import os;print(\'|\'.join(sorted(os.environ)))"');
    if (s_state($out)!=='succeeded') s_fail('environment listing: '.json_encode($out));
    $names=explode('|',trim(s_stdout($out)));
    $allowed=['HOME','LANG','LC_CTYPE','MPLBACKEND','MPLCONFIGDIR','OMP_NUM_THREADS','OPENBLAS_NUM_THREADS','PATH','PYTHONHOME','PYTHONIOENCODING','PYTHONPATH','TZ'];
    $extra=array_values(array_diff($names,$allowed));
    if ($extra!==[]) s_fail('the sandbox carries variables outside its allowlist: '.implode(', ',$extra));
    if (!in_array('PATH',$names,true)) s_fail('the sandbox has no PATH: '.implode(', ',$names));
    s_ok('the sandbox sees only '.count($names).' allowlisted variables, no host secret');

    // 2. The container root is read-only: a program cannot write beside the
    //    system it runs on, only inside the workspace it was given.
    foreach (['/etc/noventix-probe','/opt/runner/noventix-probe'] as $target) {
        $command=sprintf('python -c "open(\'%s\',\'w\').write(\'x\')"',$target);
        $out=t_terminal('pro',$pro,$session,$command);
        $err=s_stderr($out);
        if (s_state($out)==='succeeded' || (!str_contains($err,'Read-only file system') && !str_contains($err,'Permission denied'))) {
            s_fail("writing $target was not refused by the sandbox: ".json_encode($out));
        }
    }
    s_ok('writing to /etc and /opt is refused by the read-only root filesystem');

    // 3. No network: the sandbox has no interface, so an outbound connection
    //    fails inside the program instead of leaving the host.
    $out=t_terminal('pro',$pro,$session,'python -c "import socket;socket.setdefaulttimeout(3);socket.create_connection((\'1.1.1.1\',80))"');
    $err=s_stderr($out);
    if (s_state($out)==='succeeded' || (!str_contains($err,'OSError') && !str_contains($err,'Connection'))) s_fail('network egress was not refused: '.json_encode($out));
    s_ok('an outbound connection fails inside the sandbox (no network)');

    // 4. The process ceiling: a fork loop is stopped by the pids limit rather
    //    than by the host running out of processes.
    $out=t_terminal('pro',$pro,$session,'python -c "import os;[os.fork() for _ in range(200)]"');
    $err=s_stderr($out);
    if (s_state($out)!=='program_error') s_fail('a fork loop did not end as a stopped program: '.json_encode($out));
    // Either the interpreter's own resource error reaches the user, or the
    // sandbox is killed before it can report and the runner names the limit.
    // Both are the process ceiling doing its job; a clean exit is not.
    if (!str_contains($err,'OSError') && !str_contains($err,'BlockingIOError')
        && !str_contains($err,'Resource temporarily unavailable')
        && !str_contains($err,'process, memory or output limit')) {
        s_fail('fork refusal did not name a resource limit: '.json_encode($out));
    }
    s_ok('a 200-process fork loop is stopped by the sandbox limits');

    // 5. Output ceiling: the sandbox stops a program that floods its streams and
    //    reports the reason, instead of buffering it without a bound.
    $out=t_terminal('pro',$pro,$session,'python -c "print(\'x\'*400000)"');
    if (s_state($out)!=='output_limit') s_fail('oversized output was not reported as output_limit: '.json_encode(['state'=>s_state($out),'stderr'=>substr(s_stderr($out),0,200)]));
    s_ok('400 KB of stdout is stopped as output_limit');

    // 6. File ceiling: a program cannot persist an artifact larger than the
    //    per-file limit, and nothing oversized comes back to the project.
    $out=t_terminal('pro',$pro,$session,'python -c "open(\'big.txt\',\'w\').write(\'x\'*2000000)"');
    if (s_state($out)==='succeeded') s_fail('a 2 MB artifact was written without refusal: '.json_encode($out));
    foreach (($out['files'] ?? []) as $name=>$file) {
        $size=isset($file['data']) ? strlen((string)base64_decode((string)$file['data'],true)) : 0;
        if ($size>1048576) s_fail("an oversized artifact was delivered: $name ($size bytes)");
    }
    s_ok('a 2 MB artifact is refused and never delivered ('.s_state($out).')');

    echo "\nrequest integrity\n";
    // CSRF is enforced once, globally, before any workspace handler runs.
    $raw=t_curl('pro','POST','workspace/run',['id'=>$pro,'revision'=>t_revision($pro),'request_key'=>t_uuid(),'entrypoint'=>'main.py','terminal_command'=>'pwd','terminal_session'=>$session]);
    [$status]=t_parse($raw);
    if ($status<400) s_fail("a POST without a CSRF token was accepted ($status)");
    s_ok("a POST without a CSRF token is refused ($status)");

    // Command length and control characters are refused before a run row exists.
    $long=str_repeat('a',2001);
    [$status,$json,$raw]=t_post('pro','workspace/run',['id'=>$pro,'revision'=>t_revision($pro),'request_key'=>t_uuid(),'entrypoint'=>'main.py','terminal_command'=>$long,'terminal_session'=>$session]);
    if ($status!==422 || !str_contains((string)($json['error'] ?? ''),'۲۰۰۰')) s_fail("a 2001-character command was not refused with its limit: $status $raw");
    s_ok('a 2001-character command is refused with the 2000-character limit');

    [$status,$json,$raw]=t_post('pro','workspace/run',['id'=>$pro,'revision'=>t_revision($pro),'request_key'=>t_uuid(),'entrypoint'=>'main.py','terminal_command'=>'print(1)','terminal_session'=>'not-a-session']);
    if ($status!==422) s_fail("a malformed session id was not refused: $status $raw");
    s_ok('a malformed session id is refused before any run is created');

    // The request body ceiling is checked before parsing. The body is sent from
    // a file because a value this large cannot pass through a shell argument.
    $body=http_build_query(['csrf'=>t_csrf('pro'),'id'=>$pro,'revision'=>t_revision($pro),'request_key'=>t_uuid(),'entrypoint'=>'main.py','terminal_command'=>'pwd','terminal_session'=>$session]).'&files='.str_repeat('a',7600000);
    [$status,$json,$raw]=s_post_raw('pro','workspace/run',$body);
    if ($status!==413) s_fail("an oversized body was not refused as 413: $status");
    s_ok('a 7.6 MB request body is refused as 413');

    // A repeated request key is the same command, not a second one: one run
    // row, one answer, and exactly one session command spent.
    $key=t_uuid();
    $before=(int)s_sql('SELECT commands FROM workspace_terminal_sessions WHERE id=?',[$session])[0]['commands'];
    [$s1,$j1,$r1]=t_post('pro','workspace/run',['id'=>$pro,'revision'=>t_revision($pro),'request_key'=>$key,'entrypoint'=>'main.py','terminal_command'=>'print("once")','terminal_session'=>$session]);
    [$s2,$j2,$r2]=t_post('pro','workspace/run',['id'=>$pro,'revision'=>t_revision($pro),'request_key'=>$key,'entrypoint'=>'main.py','terminal_command'=>'print("once")','terminal_session'=>$session]);
    if ($s1!==202 || $s2!==202 || ($j1['local_id'] ?? 0)!==($j2['local_id'] ?? -1)) s_fail("a repeated request key did not answer with the same run: $s1/$s2 $r1 $r2");
    $rows=s_sql('SELECT COUNT(*) AS n FROM workspace_runs WHERE request_key=?',[$key])[0]['n'];
    $after=(int)s_sql('SELECT commands FROM workspace_terminal_sessions WHERE id=?',[$session])[0]['commands'];
    if ((int)$rows!==1) s_fail("a repeated request key wrote $rows run rows");
    if ($after!==$before+1) s_fail('a repeated request key spent '.($after-$before).' session commands instead of 1');
    t_wait('pro',(int)$j1['local_id']);
    s_ok('a repeated request key answers with the same run and spends one command slot');

    echo "\nsession lifecycle\n";
    // A session id is scoped by owner and project, so another account's id is
    // not a key to anything.
    [$status,$json,$raw]=t_post('pro2','workspace/run',['id'=>$pro2,'revision'=>t_revision($pro2),'request_key'=>t_uuid(),'entrypoint'=>'main.py','terminal_command'=>'pwd','terminal_session'=>$session]);
    if ($status<400 || !str_contains((string)($json['error'] ?? ''),'پیدا نشد')) s_fail("another account used a foreign session: $status $raw");
    s_ok('a session id from another account resolves to nothing');

    [$status,$json,$raw]=t_post('pro2','workspace/run',['id'=>$pro,'revision'=>t_revision($pro),'request_key'=>t_uuid(),'entrypoint'=>'main.py','terminal_command'=>'pwd','terminal_session'=>$session]);
    if ($status<400) s_fail("another account addressed a project it does not own: $status $raw");
    s_ok('another account cannot address this project at all ('.$status.')');

    // Idle expiry: a session past its window stops accepting commands even
    // though nothing else about it changed.
    $idle=s_session('pro',$pro);
    s_sql("UPDATE workspace_terminal_sessions SET last_command_at=datetime('now','-31 minutes') WHERE id=?",[$idle]);
    [$status,$state]=t_post('pro','workspace/terminal-state',['id'=>$pro,'session'=>$idle]);
    if ($status!==200 || ($state['state'] ?? '')!=='expired') s_fail('a 31-minute-idle session is not reported expired: '.json_encode($state));
    [$status,$json,$raw]=t_post('pro','workspace/run',['id'=>$pro,'revision'=>t_revision($pro),'request_key'=>t_uuid(),'entrypoint'=>'main.py','terminal_command'=>'pwd','terminal_session'=>$idle]);
    if ($status!==422 || !str_contains((string)($json['error'] ?? ''),'بسته')) s_fail("an expired session accepted a command: $status $raw");
    s_ok('a session idle for 31 minutes expires and refuses further commands');

    // Retention: a closed session older than seven days is removed on the next
    // touch of the account's terminal, not kept forever.
    $old='11111111-2222-4333-8444-555555555555';
    s_sql("INSERT INTO workspace_terminal_sessions(id,project_id,owner_id,revision,commands,state,created_at,closed_at)
        VALUES(?,?,(SELECT user_id FROM projects WHERE id=?),1,0,'closed',datetime('now','-9 days'),datetime('now','-8 days'))",[$old,$pro,$pro]);
    t_post('pro','workspace/terminal-state',['id'=>$pro,'session'=>$session]);
    $gone=(int)s_sql('SELECT COUNT(*) AS n FROM workspace_terminal_sessions WHERE id=?',[$old])[0]['n'];
    if ($gone!==0) s_fail('a closed session older than seven days was not removed');
    s_ok('a closed session past the seven-day retention is removed');

    // Project deletion takes its sessions with it, and the session stops
    // resolving immediately afterwards.
    [$status,$created,$raw]=t_post('pro','workspace/create',['title'=>'s-doomed']);
    if ($status!==201) s_fail("could not create the doomed project: $status $raw");
    $doomed=(int)$created['id'];
    $doomedSession=s_session('pro',$doomed);
    t_post('pro','workspace/delete',['id'=>$doomed,'revision'=>t_revision($doomed)]);
    [$status,$json,$raw]=t_post('pro','workspace/purge',['id'=>$doomed,'revision'=>t_revision($doomed),'confirm'=>'delete']);
    // A plain form post is answered with a redirect; the proof is the state it
    // left behind, not the status code.
    if (!in_array($status,[200,303],true)) s_fail("purging the project failed: $status $raw");
    $left=(int)s_sql('SELECT COUNT(*) AS n FROM workspace_terminal_sessions WHERE project_id=?',[$doomed])[0]['n'];
    if ($left!==0) s_fail("$left terminal sessions survived the project deletion");
    [$status,$json,$raw]=t_post('pro','workspace/terminal-state',['id'=>$doomed,'session'=>$doomedSession]);
    if ($status<400) s_fail("a session of a deleted project still answers: $status $raw");
    s_ok('deleting a project removes its sessions and the id stops resolving');

    echo "\nrunner failure\n";
    // A request that never reached the runner leaves nothing behind: no run
    // row, no held command slot, and no infrastructure detail in the answer.
    $runsBefore=(int)s_sql('SELECT COUNT(*) AS n FROM workspace_runs WHERE project_id=?',[$pro])[0]['n'];
    $commandsBefore=(int)s_sql('SELECT commands FROM workspace_terminal_sessions WHERE id=?',[$session])[0]['commands'];
    [$status,$json,$raw]=t_post('pro','workspace/run?__no_runner=1',['id'=>$pro,'revision'=>t_revision($pro),'request_key'=>t_uuid(),'entrypoint'=>'main.py','terminal_command'=>'print("unreachable")','terminal_session'=>$session]);
    if ($status!==503) s_fail("an unreachable runner did not answer 503: $status $raw");
    foreach (['127.0.0.1','/var/www','Traceback','curl','noventix-runner'] as $leak) if (str_contains($raw,$leak)) s_fail("the 503 body leaks '$leak': $raw");
    $runsAfter=(int)s_sql('SELECT COUNT(*) AS n FROM workspace_runs WHERE project_id=?',[$pro])[0]['n'];
    $commandsAfter=(int)s_sql('SELECT commands FROM workspace_terminal_sessions WHERE id=?',[$session])[0]['commands'];
    if ($runsAfter!==$runsBefore) s_fail('a run row survived a runner that never accepted the job');
    if ($commandsAfter!==$commandsBefore) s_fail('a refused run still spent a session command');
    s_ok('an unreachable runner answers 503, leaves no run row and refunds the command');

    echo "\ndatabase integrity\n";
    $keys=s_sql("PRAGMA foreign_key_list('workspace_terminal_sessions')");
    $targets=array_column($keys,'table');
    sort($targets);
    if ($targets!==['projects','users']) s_fail('terminal sessions are not keyed to both owners: '.implode(',',$targets));
    s_ok('terminal sessions carry foreign keys to projects and users');

    $orphan=false;
    try { s_sql("INSERT INTO workspace_terminal_sessions(id,project_id,owner_id,revision,created_at) VALUES('22222222-3333-4444-8555-666666666666',999999,1,1,datetime('now'))"); }
    catch (PDOException $e) { $orphan=true; }
    if (!$orphan) s_fail('a session was stored against a project that does not exist');
    s_ok('a session for a project that does not exist is refused by the database');

    $broken=s_sql('PRAGMA foreign_key_check');
    if ($broken!==[]) s_fail('the terminal tables hold '.count($broken).' orphan rows');
    s_ok('no orphan rows in the terminal tables (foreign_key_check is clean)');

    echo "\nALL SECURITY CASES PASSED\n";
}

$phase=$argv[1] ?? '';
if ($phase==='seed') s_seed();
elseif ($phase==='cases') s_cases();
else { fwrite(STDERR,"usage: seed|cases\n"); exit(2); }
