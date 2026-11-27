<?php
declare(strict_types=1);

/* T06.2 — commit creation and registration.
 *
 * The suite drives the real service and the real request dispatcher against a
 * throwaway database and checks the promises a commit makes:
 *
 *   · it is created only by an explicit action, never by a save or autosave;
 *   · it carries a complete message, owner and snapshot reference, and the
 *     snapshot it names is immutable;
 *   · the message is trimmed, non-empty and bounded;
 *   · a retry of the same attempt returns the row it already wrote, and two
 *     simultaneous retries still leave one row;
 *   · ownership, the plan gate, the lifecycle and CSRF are enforced server-side;
 *   · a failure leaves no row behind.
 *
 * Run through tools/tests/run.sh, which supplies a fresh SQLite database.
 * Child modes exist because a refusal answered through ws_fail()/ws_reply()
 * ends the process, exactly as it does in a request.
 */

define('ROOT', getenv('APP_ROOT') ?: '/var/www/noventix');
putenv('DB_DSN=sqlite:'.(getenv('COMMITS_DB') ?: '/tmp/nv-commits/db.sqlite'));
require ROOT.'/src/app.php';

$mode=$argv[1] ?? 'main';
// A refusal sets the HTTP status and exits. A child process has no HTTP status
// to inspect, so the status it replied with is printed as a marker line. The
// main run must reach its own end: a service call that exits early would
// otherwise look like a pass.
if ($mode!=='main') {
    register_shutdown_function(static function (): void {
        $code=(int)http_response_code();
        if ($code) { fwrite(STDERR,"\nSTATUS=".$code."\n"); exit($code % 256); }
    });
} else {
    $finished=false;
    register_shutdown_function(static function () use (&$finished): void {
        if (!$finished) { fwrite(STDERR,"\nthe suite stopped before the end\n"); exit(1); }
    });
}

$pass=0; $fail=0;
function ok(bool $condition,string $label): void {
    global $pass,$fail;
    if ($condition) { $pass++; echo "  ok  $label\n"; }
    else { $fail++; echo "  FAIL $label\n"; }
}
function same($got,$want,string $label): void {
    global $pass,$fail;
    if ($got===$want) { $pass++; echo "  ok  $label\n"; }
    else { $fail++; echo "  FAIL $label (got ".var_export($got,true).', expected '.var_export($want,true).")\n"; }
}
function refused(callable $fn,string $label): void {
    global $pass,$fail;
    try { $fn(); }
    catch (InvalidArgumentException $e) { $pass++; echo "  ok  $label\n"; return; }
    catch (Throwable $e) { $fail++; echo "  FAIL $label (wrong failure: ".get_class($e).": ".$e->getMessage().")\n"; return; }
    $fail++; echo "  FAIL $label (accepted)\n";
}
// A refusal that ends the process is checked through a child.
function child(...$args): array {
    $cmd=escapeshellarg(PHP_BINARY).' '.escapeshellarg(__FILE__);
    foreach ($args as $arg) $cmd.=' '.escapeshellarg((string)$arg);
    $out=[]; $status=0;
    exec($cmd.' 2>&1',$out,$status);
    $text=implode("\n",$out);
    $code=0;
    if (preg_match('/^STATUS=([0-9]{3})$/m',$text,$m)) $code=(int)$m[1];
    return ['code'=>$code,'status'=>$status,'text'=>$text];
}

// ---- Fixtures -------------------------------------------------------------
function uuid(): string {
    $b=random_bytes(16);
    $b[6]=chr((ord($b[6])&0x0f)|0x40);
    $b[8]=chr((ord($b[8])&0x3f)|0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s',str_split(bin2hex($b),4));
}
function blob(string $content): array { return ['kind'=>'file','data'=>base64_encode($content)]; }
function sha(string $content): string { return hash('sha256',$content); }
function account(string $phone,string $plan='pro'): int {
    // A verified number, because the dispatcher resolves the session account
    // through the same user() the site uses and refuses an unverified one.
    q('INSERT INTO users(name,phone,phone_verified_at) VALUES (?,?,?)',['کامیت',$phone,gmdate('Y-m-d H:i:s')]);
    $id=(int)db()->lastInsertId();
    if ($plan!=='free') q("INSERT INTO subscriptions(user_id,plan,status,starts_at,expires_at) VALUES (?,?,'active',?,?)",[$id,$plan,gmdate('Y-m-d H:i:s',time()-60),gmdate('Y-m-d H:i:s',time()+86400)]);
    return $id;
}
function set_files(int $uid,int $pid,array $files): void {
    foreach ($files as $path=>$value) if (is_string($value)) $files[$path]=blob($value);
    $manifest=ws_manifest($files);
    q('UPDATE project_workspaces SET files_json=?,bytes=?,revision=revision+1 WHERE project_id=?',[$manifest['json'],$manifest['bytes'],$pid]);
}
function project(int $uid,array $files=['main.py'=>"print('v1')\n"]): int {
    $pid=ws_create($uid,0,'commit-project');
    set_files($uid,$pid,$files);
    return $pid;
}
function revision(int $pid): int {
    return (int)q('SELECT revision FROM project_workspaces WHERE project_id=?',[$pid])->fetchColumn();
}
function rows(int $pid): array {
    return q('SELECT * FROM workspace_versions WHERE project_id=? ORDER BY seq',[$pid])->fetchAll();
}
function commits(int $pid): array {
    return q("SELECT * FROM workspace_versions WHERE project_id=? AND source='commit' ORDER BY seq",[$pid])->fetchAll();
}
function blobs(int $uid): array {
    $out=[];
    foreach (q('SELECT sha256,refs FROM workspace_version_blobs WHERE owner_id=?',[$uid])->fetchAll() as $row) $out[(string)$row['sha256']]=(int)$row['refs'];
    return $out;
}
function live_digest(int $pid): string {
    return ws_version_digest(json_decode((string)q('SELECT files_json FROM project_workspaces WHERE project_id=?',[$pid])->fetchColumn(),true,512,JSON_THROW_ON_ERROR));
}

// ---- Child modes ----------------------------------------------------------
if ($mode==='commit') {
    // argv: script, mode, owner, project, revision, message, key.
    $uid=(int)($argv[2] ?? 0); $pid=(int)($argv[3] ?? 0); $rev=(int)($argv[4] ?? 0);
    $message=(string)($argv[5] ?? ''); $key=(string)($argv[6] ?? '');
    // The test lets a second writer wait for the first instead of failing on
    // the database's write lock, so the account lock and the unique key are
    // what the concurrent case actually exercises.
    db()->exec('PRAGMA busy_timeout=8000');
    try {
        $result=ws_version_commit((int)$uid,(int)$pid,(int)$rev,(string)$message,(string)$key);
        echo json_encode($result,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
        exit(0);
    } catch (InvalidArgumentException $e) {
        echo 'INVALID:'.$e->getMessage();
        exit(0);
    } catch (Throwable $e) {
        echo 'FAILED:'.get_class($e).':'.$e->getMessage();
        exit(0);
    }
}
if ($mode==='dispatch') {
    // The real dispatcher, with the session a logged-in browser would hold.
    // argv: script, mode, owner, project, scenario.
    $uid=(int)($argv[2] ?? 0); $pid=(int)($argv[3] ?? 0); $scenario=(string)($argv[4] ?? '');
    $_SESSION=['uid'=>(int)$uid,'csrf'=>'test-token','last_seen'=>time(),'authenticated_at'=>time()];
    $_SERVER['REQUEST_METHOD']='POST';
    $_SERVER['REQUEST_URI']='/workspace/commit';
    $_SERVER['CONTENT_LENGTH']='0';
    $fields=['csrf'=>'test-token','id'=>(string)$pid,'revision'=>(string)revision((int)$pid),'message'=>'از طریق endpoint','commit_key'=>uuid()];
    if ($scenario==='no-csrf') unset($fields['csrf']);
    if ($scenario==='unknown-field') $fields['extra']='1';
    if ($scenario==='empty-message') $fields['message']='   ';
    if ($scenario==='bad-key') $fields['commit_key']='not-a-uuid';
    $_POST=$fields;
    handle_post('workspace/commit');
    exit(0);
}
if ($mode==='archive') {
    // argv: script, mode, owner, project.
    $uid=(int)($argv[2] ?? 0); $pid=(int)($argv[3] ?? 0);
    ws_archive($uid,$pid,revision($pid));
    echo 'archived';
    exit(0);
}

// ---- Main ---------------------------------------------------------------
$owner=account('09997000001');
$stranger=account('09997000002');
$free=account('09997000003','free');

// ---- 1. A valid commit ----------------------------------------------------
echo "a commit records the current state with its message\n";
$pid=project($owner,['main.py'=>"print('one')\n",'lib'=>['kind'=>'directory','data'=>'']]);
$rev=revision($pid);
$key=uuid();
$commit=ws_version_commit($owner,$pid,$rev,'  پیاده‌سازی ورودی اولیه  ',$key);
ok((int)$commit['id']>0,'it answers with the commit id');
same($commit['message'],'پیاده‌سازی ورودی اولیه','the message is trimmed');
same($commit['revision'],$rev,'it names the revision it was taken from');
same($commit['digest'],live_digest($pid),'its snapshot digest is the live state');
same($commit['duplicate'],false,'a first attempt is not a duplicate');
same(revision($pid),$rev,'a commit does not change the project revision');
$row=q('SELECT * FROM workspace_versions WHERE id=?',[(int)$commit['id']])->fetch();
same((int)$row['owner_id'],$owner,'the creator is stored on the row');
same((int)$row['project_id'],$pid,'and so is the project');
same((string)$row['source'],'commit','the source marks it as a commit');
same((string)$row['message'],'پیاده‌سازی ورودی اولیه','the message is stored on the row');
same((string)$row['commit_key'],$key,'the request key is stored with it');
ok((string)$row['created_at']!=='','it carries a creation timestamp');
ok((string)$row['manifest_json']!=='','it carries a snapshot manifest');
same((string)$row['snapshot_json'],'','its content is not copied into the row');
same(ws_version_verify($owner,$pid,(int)$row['id'])['ok'],true,'the snapshot it names verifies');
same(ws_version_show($owner,$pid,(int)$row['id'])['current'],true,'the commit is the live state');
same(ws_version_file($owner,$pid,(int)$row['id'],'main.py')['data'],"print('one')\n",'its content reads back exactly');
$shown=ws_version_show($owner,$pid,(int)$row['id']);
same(array_column($shown['files'],'path'),['lib','main.py'],'folders and files are both in the snapshot');

// ---- 2. The snapshot it names is immutable --------------------------------
echo "\nlater work does not change what the commit recorded\n";
$commitId=(int)$commit['id'];
set_files($owner,$pid,['main.py'=>"print('two')\n",'lib'=>['kind'=>'directory','data'=>'']]);
ws_save($owner,$pid,revision($pid),ws_manifest(json_decode((string)q('SELECT files_json FROM project_workspaces WHERE project_id=?',[$pid])->fetchColumn(),true,512,JSON_THROW_ON_ERROR)));
$after=q('SELECT * FROM workspace_versions WHERE id=?',[$commitId])->fetch();
same((string)$after['digest'],(string)$row['digest'],'the commit keeps its digest');
same((string)$after['manifest_json'],(string)$row['manifest_json'],'and its manifest');
same((string)$after['message'],'پیاده‌سازی ورودی اولیه','and its message');
same(ws_version_file($owner,$pid,$commitId,'main.py')['data'],"print('one')\n",'and its content');
same(ws_version_verify($owner,$pid,$commitId)['ok'],true,'it still verifies');
same(ws_version_show($owner,$pid,$commitId)['current'],false,'and it is no longer the live state');

// ---- 3. Message validation ------------------------------------------------
echo "\nthe message is required, trimmed and bounded\n";
$vpid=project($owner,['main.py'=>"print('v')\n"]);
$vrev=revision($vpid);
$before=count(rows($vpid));
refused(fn()=>ws_version_commit($owner,$vpid,$vrev,'',uuid()),'an empty message is refused');
refused(fn()=>ws_version_commit($owner,$vpid,$vrev,"   \n\t ",'  '.uuid()),'a whitespace-only message is refused');
refused(fn()=>ws_version_commit($owner,$vpid,$vrev,str_repeat('a',WS_COMMIT_MESSAGE_CHARS+1),uuid()),'a message past the cap is refused');
refused(fn()=>ws_version_commit($owner,$vpid,$vrev,'ok','not-a-uuid'),'a malformed request key is refused');
refused(fn()=>ws_version_commit($owner,$vpid,$vrev,'ok',''),'a missing request key is refused');
same(count(rows($vpid)),$before,'none of the refusals wrote a row');
$long=ws_version_commit($owner,$vpid,$vrev,str_repeat('ب',WS_COMMIT_MESSAGE_CHARS),uuid());
same(mb_strlen($long['message']),WS_COMMIT_MESSAGE_CHARS,'a message exactly at the cap is accepted');
same($long['duplicate'],false,'and it is a real commit');

// ---- 4. Save and autosave never commit ------------------------------------
echo "\na save records a version but never a commit\n";
$spid=project($owner,['main.py'=>"print('s')\n"]);
$srev=revision($spid);
$commitCount=count(commits($spid));
ws_save($owner,$spid,$srev,ws_manifest(['main.py'=>blob("print('s2')\n")]));
$saved=rows($spid);
same(count(commits($spid)),$commitCount,'the save created no commit');
same((string)$saved[0]['source'],'save','its version keeps the save source');
same($saved[0]['message'],null,'and carries no message');
same($saved[0]['commit_key'],null,'and no request key');
ws_op($owner,$spid,revision($spid),'folder','','notes','',false);
$ops=rows($spid);
same(count(commits($spid)),$commitCount,'a structural operation created no commit either');
same((string)$ops[count($ops)-1]['source'],'files','its version keeps the operation source');

// ---- 5. A snapshot that cannot be produced writes nothing ------------------
echo "\nno valid snapshot means no commit\n";
$bpid=project($owner,['main.py'=>"print('b')\n"]);
$brev=revision($bpid);
$before=count(rows($bpid));
q('UPDATE project_workspaces SET files_json=? WHERE project_id=?',['{not json',$bpid]);
$broken=false;
try { ws_version_commit($owner,$bpid,$brev,'broken state',uuid()); }
catch (Throwable $e) { $broken=true; }
ok($broken,'a project whose stored state cannot be read is refused');
same(count(rows($bpid)),$before,'and no commit row was written');
set_files($owner,$bpid,['main.py'=>"print('b')\n"]);

// ---- 6. A stale revision is refused ---------------------------------------
echo "\na commit cannot record a state the panel never showed\n";
$rpid=project($owner,['main.py'=>"print('r')\n"]);
$rrev=revision($rpid);
$stale=child('commit',$owner,$rpid,$rrev-1,'stale',uuid());
same($stale['code'],409,'a stale revision is answered with a conflict');
same(count(rows($rpid)),0,'and nothing is recorded');
same(revision($rpid),$rrev,'the project is untouched');

// ---- 7. Retries -----------------------------------------------------------
echo "\na retry of the same attempt returns the commit it already wrote\n";
$tpid=project($owner,['main.py'=>"print('t')\n"]);
$trev=revision($tpid);
$tkey=uuid();
$first=ws_version_commit($owner,$tpid,$trev,'تلاش اول',$tkey);
$second=ws_version_commit($owner,$tpid,$trev,'تلاش اول',$tkey);
same($second['id'],$first['id'],'the retry answers with the same commit id');
same($second['duplicate'],true,'and says it is a duplicate');
same(count(commits($tpid)),1,'exactly one row exists');
same((string)commits($tpid)[0]['message'],'تلاش اول','the message was not rewritten');
$third=ws_version_commit($owner,$tpid,$trev,'تلاش دوم',uuid());
ok($third['id']!==$first['id'],'a new attempt with a new key is a new commit');
same(count(commits($tpid)),2,'and adds one row');
same($third['seq'],$second['seq']+1,'sequences stay linear');

// ---- 8. Concurrent attempts ----------------------------------------------
echo "\ntwo simultaneous retries still leave one commit\n";
$cpid=project($owner,['main.py'=>"print('c')\n"]);
$crev=revision($cpid);
$ckey=uuid();
$cmd=escapeshellarg(PHP_BINARY).' '.escapeshellarg(__FILE__).' commit '.$owner.' '.$cpid.' '.$crev.' '.escapeshellarg('هم‌زمان').' '.$ckey;
$procs=[]; $pipes=[];
for ($i=0;$i<2;$i++) $procs[$i]=proc_open($cmd,[1=>['pipe','w'],2=>['pipe','w']],$pipes[$i]);
$outputs=[];
foreach ($procs as $i=>$proc) {
    $outputs[$i]=stream_get_contents($pipes[$i][1]).stream_get_contents($pipes[$i][2]);
    fclose($pipes[$i][1]); fclose($pipes[$i][2]);
    proc_close($proc);
}
$ids=[];
foreach ($outputs as $output) if (preg_match('/\{"id":([0-9]+)/',$output,$m)) $ids[]=(int)$m[1];
ok(count($ids)>=1,'at least one simultaneous attempt answered');
// Whatever a child lost to the database's write lock is retried the way the
// panel retries it: the same key against the same revision.
$retry=(int)ws_version_commit($owner,$cpid,$crev,'هم‌زمان',$ckey)['id'];
$ids[]=$retry;
same(count(commits($cpid)),1,'the database holds exactly one commit for that key');
same(array_values(array_unique($ids)),[$retry],'every attempt answered with that one commit');

// ---- 9. Ownership ---------------------------------------------------------
echo "\nanother account cannot commit to this project\n";
$opid=project($owner,['main.py'=>"print('o')\n"]);
$foreign=child('commit',$stranger,$opid,revision($opid),'نفوذ',uuid());
same($foreign['code'],404,'a commit against a foreign project is refused');
same(count(rows($opid)),0,'and nothing is recorded on the owner\'s project');
$missing=child('commit',$owner,999999,1,'x',uuid());
same($missing['code'],404,'a project that does not exist is refused the same way');

// ---- 10. Entitlements -----------------------------------------------------
echo "\nthe plan service decides whether commits exist\n";
$fpid=project($free,['main.py'=>"print('f')\n"]);
refused(fn()=>ws_version_commit($free,$fpid,revision($fpid),'رایگان',uuid()),'a free account cannot commit');
same(count(rows($fpid)),0,'and nothing is recorded for it');
same(entitlement_versions_enabled(['id'=>$owner]),true,'the pro fixture really has history enabled');
same(entitlement_versions_enabled(['id'=>$free]),false,'the free fixture really has none');

// ---- 11. Lifecycle --------------------------------------------------------
echo "\nthe project lifecycle still governs commits\n";
$lpid=project($owner,['main.py'=>"print('l')\n"]);
ws_version_commit($owner,$lpid,revision($lpid),'پیش از آرشیو',uuid());
same(count(commits($lpid)),1,'the commit exists while the project is live');
$archived=child('archive',$owner,$lpid);
same($archived['status'],0,'the project was archived');
$blocked=child('commit',$owner,$lpid,revision($lpid),'پس از آرشیو',uuid());
same($blocked['code'],404,'an archived project refuses a commit');
same(count(commits($lpid)),1,'and the existing commit is untouched');
// Purging the project takes its commits and gives their content back.
$shared=sha("print('l')\n");
$refsBefore=blobs($owner)[$shared] ?? 0;
ws_version_purge($owner,$lpid);
same(count(rows($lpid)),0,'purging removes the commits');
same(blobs($owner)[$shared] ?? 0,$refsBefore-1,'and releases content no other version names');

// ---- 12. The request dispatcher -------------------------------------------
echo "\nthe endpoint enforces CSRF, fields and ownership\n";
$dpid=project($owner,['main.py'=>"print('d')\n"]);
$before=count(rows($dpid));
$noCsrf=child('dispatch',$owner,$dpid,'no-csrf');
same($noCsrf['code'],419,'a request without a CSRF token is refused');
same(count(rows($dpid)),$before,'and writes nothing');
$unknown=child('dispatch',$owner,$dpid,'unknown-field');
same($unknown['code'],422,'an unknown field is refused');
same(count(rows($dpid)),$before,'and writes nothing');
$empty=child('dispatch',$owner,$dpid,'empty-message');
same($empty['code'],422,'a blank message is refused by the endpoint');
same(count(rows($dpid)),$before,'and writes nothing');
$badKey=child('dispatch',$owner,$dpid,'bad-key');
same($badKey['code'],422,'a malformed request key is refused by the endpoint');
same(count(rows($dpid)),$before,'and writes nothing');
$okResponse=child('dispatch',$owner,$dpid,'valid');
same($okResponse['code'],200,'a valid request is answered with 200');
ok(str_contains($okResponse['text'],'"message"'),'the answer carries the commit');
ok(!str_contains($okResponse['text'],'/storage/') && !str_contains($okResponse['text'],'http'),'the answer names no storage path or URL');
same(count(commits($dpid)),1,'and exactly one commit was written');

// ---- 13. Schema -----------------------------------------------------------
echo "\nthe commit key is guarded in both databases\n";
ok(is_file(ROOT.'/database/migrations/017_workspace_commits.sqlite.sql'),'the SQLite migration is present');
ok(is_file(ROOT.'/database/migrations/017_workspace_commits.mysql.sql'),'the MySQL migration is present');
$mysql=(string)file_get_contents(ROOT.'/database/migrations/017_workspace_commits.mysql.sql');
ok(str_contains($mysql,'commit_key VARCHAR(64) NULL'),'the MySQL migration declares the column');
ok(str_contains($mysql,'UNIQUE KEY uniq_workspace_version_commit'),'and the unique key');
$definition=(string)q("SELECT sql FROM sqlite_master WHERE type='table' AND name='workspace_versions'")->fetchColumn();
ok(str_contains($definition,"'commit'"),'the source list accepts a commit on SQLite');
$index=q("SELECT sql FROM sqlite_master WHERE type='index' AND name='uniq_workspace_version_commit'")->fetchColumn();
ok($index!==false && $index!==null,'the SQLite unique index exists');
$duplicate=false;
try {
    q('INSERT INTO workspace_versions(project_id,owner_id,seq,revision,snapshot_json,bytes,digest,source,commit_key) VALUES (?,?,?,?,?,?,?,?,?)',[$dpid,$owner,900,1,'',0,str_repeat('a',64),'commit',(string)commits($dpid)[0]['commit_key']]);
} catch (Throwable $e) { $duplicate=true; }
ok($duplicate,'a second row with the same key is refused by the database');
// Re-applying the migration reports only the column that already exists.
$sqlite=(string)file_get_contents(ROOT.'/database/migrations/017_workspace_commits.sqlite.sql');
$reapply='';
try { db()->exec($sqlite); } catch (Throwable $e) { $reapply=$e->getMessage(); }
ok(str_contains($reapply,'duplicate column name'),'a second application only reports the existing column');
ok((int)q('SELECT COUNT(*) FROM workspace_versions WHERE project_id=?',[$dpid])->fetchColumn()>0,'and leaves the rows in place');
// The widening step is a no-op once the definition already carries it.
db_widen_version_sources(db(),'sqlite');
same((string)q("SELECT sql FROM sqlite_master WHERE type='table' AND name='workspace_versions'")->fetchColumn(),$definition,'a second widening leaves the table exactly as it was');

// ---- 14. Reference counts stay honest -------------------------------------
echo "\ncommit content is counted like any other version's\n";
$expected=[];
foreach (q('SELECT * FROM workspace_versions WHERE owner_id=?',[$owner])->fetchAll() as $version) {
    if ((string)($version['manifest_json'] ?? '')==='') continue;
    foreach (ws_version_manifest_of_row($version) as $entry) {
        if (($entry['kind'] ?? '')==='directory') continue;
        $expected[(string)$entry['sha256']]=($expected[(string)$entry['sha256']] ?? 0)+1;
    }
}
$actual=blobs($owner);
ksort($expected); ksort($actual);
same($actual,$expected,'every blob is counted exactly as often as it is named');
ok(!array_filter($actual,static fn(int $refs): bool => $refs<=0),'no blob is left with no reference');

echo "\n";
$finished=true;
if ($fail>0) { echo "$pass passed, $fail failed\n"; exit(1); }
echo "$pass passed, 0 failed\n";
exit(0);
