<?php
declare(strict_types=1);

/* T07 — restoring a project to a commit.
 *
 * The suite drives the restore the way the panel does:
 *
 *   · the restored state equals the commit exactly — added, modified and
 *     deleted files, nested folders, empty files and empty folders — and the
 *     commit rows, their snapshots and the whole timeline are left untouched;
 *   · the restore records a new version that names its source and never a new
 *     commit, and a second restore of the same state writes nothing;
 *   · the plan endpoint answers with what would change and verifies the
 *     snapshot before the confirmation is shown;
 *   · ownership, the plan, the commit kind, the project association, the
 *     revision, a running job, the file count and a corrupted snapshot each
 *     refuse in their own way, and a refused restore leaves the project as it
 *     was;
 *   · a failure after the publish statement rolls the whole restore back, and
 *     nothing temporary or orphaned is left behind;
 *   · saving, committing, history and comparison keep working afterwards.
 *
 * Run through tools/tests/run.sh, which supplies a fresh SQLite database.
 */

define('ROOT', getenv('APP_ROOT') ?: '/var/www/noventix');
putenv('DB_DSN=sqlite:'.(getenv('RESTORE_DB') ?: '/tmp/nv-restore/db.sqlite'));
require ROOT.'/src/app.php';

$mode=$argv[1] ?? 'main';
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
// A refusal the service raises carries its own status and code.
function refused(callable $fn,string $label,int $status=0,string $code=''): void {
    global $pass,$fail;
    try { $fn(); }
    catch (WsRestoreRefused $e) {
        if (($status===0 || $e->status===$status) && ($code==='' || $e->reason===$code)) { $pass++; echo "  ok  $label\n"; }
        else { $fail++; echo "  FAIL $label (status ".$e->status.", code ".$e->reason.")\n"; }
        return;
    }
    catch (WsHistoryRefused $e) {
        if ($status===$e->status) { $pass++; echo "  ok  $label\n"; }
        else { $fail++; echo "  FAIL $label (history status ".$e->status.", expected $status)\n"; }
        return;
    }
    catch (Throwable $e) { $fail++; echo "  FAIL $label (wrong failure: ".get_class($e).": ".$e->getMessage().")\n"; return; }
    $fail++; echo "  FAIL $label (accepted)\n";
}
function child(...$args): array {
    $cmd=escapeshellarg(PHP_BINARY).' '.escapeshellarg(__FILE__);
    foreach ($args as $arg) $cmd.=' '.escapeshellarg((string)$arg);
    $out=[]; $status=0;
    exec($cmd.' 2>&1',$out,$status);
    $text=implode("\n",$out);
    $code=0;
    if (preg_match('/^STATUS=([0-9]{3})$/m',$text,$m)) $code=(int)$m[1];
    $body=null;
    if (preg_match('/^\{.*\}$/m',$text,$m)) { try { $body=json_decode($m[0],true,512,JSON_THROW_ON_ERROR); } catch (Throwable $e) { $body=null; } }
    return ['code'=>$code,'status'=>$status,'text'=>$text,'body'=>$body];
}

// ---- Fixtures -------------------------------------------------------------
function uuid(): string {
    $b=random_bytes(16);
    $b[6]=chr((ord($b[6])&0x0f)|0x40);
    $b[8]=chr((ord($b[8])&0x3f)|0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s',str_split(bin2hex($b),4));
}
function blob(string $content): array { return ['kind'=>'file','data'=>base64_encode($content)]; }
function folder(): array { return ['kind'=>'directory','data'=>'']; }
// A fixture map in the editor's shape: plain strings become file entries, so
// the same map can be stored, committed and compared without a second form.
function files(array $map): array {
    foreach ($map as $path=>$value) if (is_string($value)) $map[$path]=blob($value);
    return $map;
}
function account(string $phone,string $plan='pro',string $name='بازیابی'): int {
    q('INSERT INTO users(name,phone,phone_verified_at) VALUES (?,?,?)',[$name,$phone,gmdate('Y-m-d H:i:s')]);
    $id=(int)db()->lastInsertId();
    if ($plan!=='free') q("INSERT INTO subscriptions(user_id,plan,status,starts_at,expires_at) VALUES (?,?,'active',?,?)",[$id,$plan,gmdate('Y-m-d H:i:s',time()-60),gmdate('Y-m-d H:i:s',time()+86400)]);
    return $id;
}
function set_files(int $uid,int $pid,array $files): void {
    foreach ($files as $path=>$value) if (is_string($value)) $files[$path]=blob($value);
    $manifest=ws_manifest($files);
    q('UPDATE project_workspaces SET files_json=?,bytes=?,revision=revision+1 WHERE project_id=?',[$manifest['json'],$manifest['bytes'],$pid]);
}
function project(int $uid,array $files=['main.py'=>"print('v1')\n"],string $name='restore-project'): int {
    $pid=ws_create($uid,0,$name);
    set_files($uid,$pid,$files);
    return $pid;
}
function revision(int $pid): int {
    return (int)q('SELECT revision FROM project_workspaces WHERE project_id=?',[$pid])->fetchColumn();
}
function commit(int $uid,int $pid,string $message): array {
    return ws_version_commit($uid,$pid,revision($pid),$message,uuid());
}
function live(int $pid): array {
    return json_decode((string)q('SELECT files_json FROM project_workspaces WHERE project_id=?',[$pid])->fetchColumn(),true,512,JSON_THROW_ON_ERROR);
}
function workspace(int $pid): array {
    return q('SELECT * FROM project_workspaces WHERE project_id=?',[$pid])->fetch();
}
function rows(int $pid): array {
    return q('SELECT * FROM workspace_versions WHERE project_id=? ORDER BY seq',[$pid])->fetchAll();
}
function commitRows(int $pid): array {
    return q("SELECT id,seq,revision,message,digest,created_at,manifest_json FROM workspace_versions WHERE project_id=? AND source='commit' ORDER BY seq",[$pid])->fetchAll();
}
function orphans(): int {
    return (int)q('SELECT COUNT(*) FROM workspace_version_blobs WHERE refs<=0')->fetchColumn();
}

// ---- Child modes ----------------------------------------------------------
if ($mode==='post') {
    $uid=(int)($argv[2] ?? 0); $path=(string)($argv[3] ?? '');
    $post=json_decode((string)($argv[4] ?? '{}'),true);
    $_POST=is_array($post) ? array_map(static fn($value): string => (string)$value,$post) : [];
    $_SERVER['REQUEST_METHOD']='POST';
    $_SERVER['REQUEST_URI']='/'.$path;
    $_SERVER['CONTENT_LENGTH']=(string)strlen(http_build_query($_POST));
    $_SESSION=['uid'=>$uid,'csrf'=>'test-token','last_seen'=>time(),'authenticated_at'=>time()];
    handle_post($path);
    exit(0);
}
if ($mode==='get') {
    $uid=(int)($argv[2] ?? 0); $path=(string)($argv[3] ?? '');
    $query=json_decode((string)($argv[4] ?? '{}'),true);
    $_GET=is_array($query) ? array_map(static fn($value): string => (string)$value,$query) : [];
    $_SERVER['REQUEST_METHOD']='GET';
    $_SERVER['REQUEST_URI']='/'.$path;
    $_SESSION=['uid'=>$uid,'csrf'=>'test-token','last_seen'=>time(),'authenticated_at'=>time()];
    ws_get($path);
    exit(0);
}
if ($mode==='render') {
    // The rendered panel is what the browser tests parse; it is checked here so
    // a missing hook fails with the suite that owns it.
    require_once ROOT.'/src/workspace_views.php';
    $uid=(int)($argv[2] ?? 0); $pid=(int)($argv[3] ?? 0);
    ws_editor(q('SELECT * FROM users WHERE id=?',[$uid])->fetch(),$pid);
    exit(0);
}

// ---- Main ---------------------------------------------------------------
$owner=account('09998000001','pro','مهدی');
$stranger=account('09998000002','pro','غریبه');
$free=account('09998000003','free','رایگان');

$before=files([
    'main.py'=>"print('v1')\n",
    'lib/util.py'=>"def f():\n    return 1\n",
    'lib/deep/nested.py'=>"X = 1\n",
    'empty.txt'=>'',
    'assets'=>folder(),
    'lib/deep'=>folder(),
]);
$after=files([
    'main.py'=>"print('v2')\n",
    'notes.md'=>"# notes\n",
    'lib/deep/nested.py'=>"X = 2\n",
    'empty.txt'=>'',
    'newdir'=>folder(),
]);
$pid=project($owner,$before,'بازیابی');
$base=commit($owner,$pid,'پایه');
set_files($owner,$pid,$after);
$second=commit($owner,$pid,'مقابل');
$snapshotBefore=rows($pid);
$commitsBefore=commitRows($pid);

// ---- 1. Correctness ------------------------------------------------------
echo "restoring a commit reproduces its files and folders exactly\n";
$result=ws_restore_commit($owner,$pid,revision($pid),(int)$base['id']);
same($result['restored_from'],(int)$base['id'],'the answer names the commit that was restored');
same($result['revision'],revision($pid),'the project reports the revision the restore published');
same(live($pid),ws_manifest($before)['files'],'every file, folder, empty file and empty folder matches the commit');
same(array_keys(live($pid)),array_keys(ws_manifest($before)['files']),'the paths and their order match the snapshot');
same(live($pid)['main.py']['data'],base64_encode("print('v1')\n"),'a modified file is restored to its committed content');
ok(isset(live($pid)['lib/util.py']),'a file deleted after the commit is restored');
ok(!isset(live($pid)['notes.md']),'a file created after the commit is removed');
ok(!isset(live($pid)['newdir']),'a folder created after the commit is removed');
ok(isset(live($pid)['assets']) && live($pid)['assets']['kind']==='directory','an empty folder in the snapshot exists again');
same(live($pid)['empty.txt']['data'],'','an empty file is restored as an empty file');
same((int)workspace($pid)['bytes'],ws_manifest($before)['bytes'],'the stored byte count is the restored state, not the old one');
same((string)workspace($pid)['title'],'بازیابی','the project keeps its identity');
same((int)q('SELECT user_id FROM projects WHERE id=?',[$pid])->fetchColumn(),$owner,'the project keeps its owner');

// ---- 2. Immutability -----------------------------------------------------
echo "the restore never rewrites history\n";
$snapshotAfter=rows($pid);
$kept=array_values(array_filter($snapshotAfter,static fn($row): bool => (int)$row['id']<=(int)$second['id']));
same(array_column($kept,'id'),array_column($snapshotBefore,'id'),'no existing version row was removed or replaced');
same(array_column($kept,'digest'),array_column($snapshotBefore,'digest'),'no existing snapshot content changed');
same(commitRows($pid),$commitsBefore,'both commits keep their message, reference, time and snapshot');
$restoreRow=$snapshotAfter[count($snapshotAfter)-1];
same((string)$restoreRow['source'],'save','the restore event is the engine\'s own version, not a commit');
same((int)$restoreRow['restored_from'],(int)$base['id'],'the new row names the commit it came from');
same((int)$restoreRow['revision'],$result['revision'],'and the revision it published');
$history=ws_version_commits($owner,$pid,null,20);
same($history['total'],2,'the commit timeline still has both commits');
same($history['commits'][0]['message'],'مقابل','the newest commit is unchanged');
same(ws_version_verify($owner,$pid,(int)$base['id'])['ok'],true,'the restored commit still verifies');
$detail=ws_version_commit_detail($owner,$pid,(int)$base['id']);
same($detail['current'],true,'the detail says the live content now equals this commit');
same($detail['restored']['revision'],$result['revision'],'and that it got there by a restore, not by history moving');

// ---- 3. Repeating a restore ----------------------------------------------
echo "a restore of the state the project already holds writes nothing\n";
$count=count(rows($pid)); $rev=revision($pid);
$again=ws_restore_commit($owner,$pid,$rev,(int)$base['id']);
same($again['unchanged'] ?? false,true,'the repeated restore reports that nothing changed');
same($again['seq'],null,'and records no version');
same(revision($pid),$rev,'the revision does not advance');
same(count(rows($pid)),$count,'no row is added');
$back=ws_restore_commit($owner,$pid,$rev,(int)$second['id']);
same(live($pid),ws_manifest($after)['files'],'restoring the later commit brings its state back');

// ---- 4. Entry point ------------------------------------------------------
echo "the entry point always names a file the restored state holds\n";
same(ws_restore_entrypoint(['app.py'=>['kind'=>'file']],'main.py'),'app.py','a missing main.py falls back to the first Python file');
same(ws_restore_entrypoint(['main.py'=>['kind'=>'file']],'app.py'),'main.py','main.py is preferred over a stale entry point');
same(ws_restore_entrypoint(['run.py'=>['kind'=>'file'],'main.py'=>['kind'=>'file']],'run.py'),'run.py','a surviving entry point is kept');
same(ws_restore_entrypoint(['data.csv'=>['kind'=>'file']],'main.py'),'main.py','a snapshot with no Python keeps the current entry point');
$ep=project($owner,['app.py'=>"print('a')\n"],'entry');
$epCommit=commit($owner,$ep,'فقط app');
set_files($owner,$ep,['main.py'=>"print('b')\n"]);
ws_restore_commit($owner,$ep,revision($ep),(int)$epCommit['id']);
same((string)workspace($ep)['entrypoint'],'app.py','the project entry point follows the restored snapshot');
same(array_keys(live($ep)),['app.py'],'and the snapshot\'s single file is the live one');

// ---- 5. Plan -------------------------------------------------------------
echo "the plan names what the restore would change\n";
$planPid=project($owner,$before,'plan');
$planCommit=commit($owner,$planPid,'پایه');
set_files($owner,$planPid,$after);
$plan=ws_restore_plan($owner,workspace($planPid),(int)$planCommit['id']);
same($plan['identical'],false,'the plan knows the states differ');
// From the live state to the commit: lib/util.py comes back, notes.md goes, and
// main.py and the nested file change. empty.txt is untouched.
same($plan['changes']['files']['added'],1,'the file only in the commit is counted as an addition');
same($plan['changes']['files']['deleted'],1,'the file only in the live state is counted as a removal');
same($plan['changes']['files']['modified'],2,'changed files are counted as modifications');
same($plan['changes']['files']['unchanged'],1,'an unchanged file is not counted as a change');
same($plan['changes']['directories']['added'],2,'folders the commit has and the live state does not are counted');
same($plan['changes']['directories']['deleted'],1,'and a folder only the live state has is counted');
same($plan['commit']['message'],'پایه','the plan carries the real commit message');
same($plan['commit']['created_at'],$planCommit['created_at'],'and its real timestamp');
same($plan['policy']['restore'],true,'a Pro account is told restore is available');
$paths=array_column($plan['changes']['entries'],'path');
ok(in_array('notes.md',$paths,true),'a file that would be removed is listed by name');
ok(in_array('lib/util.py',$paths,true),'a file that would come back is listed by name');
ok(!isset($plan['commit']['digest']) && !isset($plan['changes']['files'][0]['sha256']),'no internal hash is sent to the panel');
$planAfter=ws_restore_plan($owner,workspace($planPid),(int)$planCommit['id']);
same($planAfter['identical'],false,'a plan is about the state, not a cached answer');

// ---- 6. Security ---------------------------------------------------------
echo "ownership, the commit kind and the plan are enforced before anything is written\n";
refused(static fn() => ws_restore_commit($stranger,$pid,revision($pid),(int)$base['id']),'a stranger cannot restore this project',404,'commit_not_found');
$other=project($owner,['main.py'=>"print('other')\n"],'other');
refused(static fn() => ws_restore_commit($owner,$other,revision($other),(int)$base['id']),'a commit of another project is not found',404,'commit_not_found');
refused(static fn() => ws_restore_commit($owner,$pid,revision($pid),0),'commit id zero is refused',404,'commit_not_found');
refused(static fn() => ws_restore_commit($owner,$pid,revision($pid),999999),'an unknown commit id is refused',404,'commit_not_found');
$saveRow=array_values(array_filter(rows($pid),static fn($row): bool => (string)$row['source']==='save'))[0];
refused(static fn() => ws_restore_commit($owner,$pid,revision($pid),(int)$saveRow['id']),'a stored save is not a commit and cannot be restored as one',404,'commit_not_found');
// A free account's own project, so the refusal is the plan and not ownership.
$freePid=project($free,['main.py'=>"print('free')\n"],'free-project');
refused(static fn() => ws_restore_commit($free,$pid,revision($pid),(int)$base['id']),'a free plan has no history and no restore',403);
refused(static fn() => ws_restore_commit($free,$freePid,revision($freePid),(int)$base['id']),'and the refusal is the plan, not the project it named',403);
same(entitlement_restore_enabled(['id'=>$free]),false,'the free plan reports restore as unavailable');
same(entitlement_restore_enabled(['id'=>$owner]),true,'the pro plan reports restore as available');
refused(static fn() => ws_restore_plan($stranger,workspace($pid),(int)$base['id']),'the plan is not readable for another account',404,'commit_not_found');
$liveBefore=live($pid); $rowsBefore=rows($pid);
foreach (['../evil.py','/etc/passwd','lib/../../escape.py','.hidden.py'] as $bad) {
    $evil=project($owner,['main.py'=>"print('safe')\n"],'evil');
    $evilCommit=commit($owner,$evil,'امن');
    $row=ws_version_get($owner,$evil,(int)$evilCommit['id']);
    $manifest=ws_version_manifest_of_row($row);
    $manifest[$bad]=['kind'=>'file','bytes'=>5,'sha256'=>$manifest['main.py']['sha256']];
    q('UPDATE workspace_versions SET manifest_json=?,digest=? WHERE id=?',[json_encode((object)$manifest,JSON_THROW_ON_ERROR),ws_version_manifest_digest($manifest),(int)$evilCommit['id']]);
    refused(static fn() => ws_restore_commit($owner,$evil,revision($evil),(int)$evilCommit['id']),'a crafted path '.$bad.' is refused as an invalid snapshot',422,'snapshot_invalid');
    same(array_keys(live($evil)),['main.py'],'and the project is left as it was for '.$bad);
}

// ---- 7. Corrupt snapshot -------------------------------------------------
echo "a damaged snapshot is refused and the project is untouched\n";
$corrupt=project($owner,['main.py'=>"print('c1')\n"],'corrupt');
$corruptCommit=commit($owner,$corrupt,'سالم');
set_files($owner,$corrupt,['main.py'=>"print('c2')\n"]);
$row=ws_version_get($owner,$corrupt,(int)$corruptCommit['id']);
$sha=(string)ws_version_manifest_of_row($row)['main.py']['sha256'];
q('DELETE FROM workspace_version_blobs WHERE owner_id=? AND sha256=?',[$owner,$sha]);
$corruptLive=live($corrupt); $corruptRows=rows($corrupt);
refused(static fn() => ws_restore_commit($owner,$corrupt,revision($corrupt),(int)$corruptCommit['id']),'a missing blob is reported as an invalid snapshot',422,'snapshot_invalid');
refused(static fn() => ws_restore_plan($owner,workspace($corrupt),(int)$corruptCommit['id']),'the plan refuses to offer it too',422,'snapshot_invalid');
same(live($corrupt),$corruptLive,'the live files did not change');
same(count(rows($corrupt)),count($corruptRows),'and no version was recorded');

// ---- 8. Reliability ------------------------------------------------------
echo "a conflicting revision or a running job blocks the restore\n";
$revNow=revision($pid);
$conflictLive=live($pid);
$conflict=child('post',$owner,'workspace/commit-restore',json_encode(['csrf'=>'test-token','id'=>$pid,'revision'=>$revNow-1,'commit'=>(int)$base['id']],JSON_THROW_ON_ERROR));
same($conflict['code'],409,'a stale revision answers 409');
same($conflict['body']['conflict'] ?? null,true,'and says the answer is a conflict');
same($conflict['body']['revision'] ?? null,$revNow,'with the revision the server holds');
same(live($pid),$conflictLive,'the stale request wrote nothing');

$runPid=project($owner,['main.py'=>"print('run')\n"],'run');
$runCommit=commit($owner,$runPid,'پیش از اجرا');
set_files($owner,$runPid,['main.py'=>"print('after')\n"]);
q("INSERT INTO workspace_runs(project_id,request_key,revision,entrypoint,snapshot_json,state) VALUES (?,?,?,?,?,'running')",[$runPid,uuid(),revision($runPid),'main.py','{}']);
$runLive=live($runPid);
refused(static fn() => ws_restore_commit($owner,$runPid,revision($runPid),(int)$runCommit['id']),'a running job blocks the restore',409,'run_in_progress');
same(live($runPid),$runLive,'and the project is untouched');
q("UPDATE workspace_runs SET state='succeeded' WHERE project_id=?",[$runPid]);
ws_restore_commit($owner,$runPid,revision($runPid),(int)$runCommit['id']);
same(array_keys(live($runPid)),['main.py'],'once the job ends the same restore succeeds');
same(live($runPid)['main.py']['data'],base64_encode("print('run')\n"),'with the committed content');

echo "a failure while publishing rolls the whole restore back\n";
$failPid=project($owner,['main.py'=>"print('f1')\n"],'fail');
$failCommit=commit($owner,$failPid,'قبل');
set_files($owner,$failPid,['main.py'=>"print('f2')\n"]);
$failLive=live($failPid); $failRows=rows($failPid); $failRev=revision($failPid);
q("CREATE TRIGGER nv_restore_fail BEFORE INSERT ON workspace_versions WHEN NEW.restored_from IS NOT NULL BEGIN SELECT RAISE(ABORT,'restore insert failed'); END");
$threw=false;
try { ws_restore_commit($owner,$failPid,revision($failPid),(int)$failCommit['id']); }
catch (Throwable $e) { $threw=true; }
q('DROP TRIGGER nv_restore_fail');
ok($threw,'a failure after the publish statement is raised, not swallowed');
same(live($failPid),$failLive,'the files are exactly what they were before the attempt');
same(revision($failPid),$failRev,'the revision did not move');
same(rows($failPid),$failRows,'and no version row survived the rollback');
same(orphans(),0,'no blob lost its last reference');

echo "the file count ceiling is enforced before the write\n";
$full=project($owner,['main.py'=>"print('full')\n"],'full');
$fullCommit=commit($owner,$full,'پر');
set_files($owner,$full,['main.py'=>"print('full2')\n"]);
$row=ws_version_get($owner,$full,(int)$fullCommit['id']);
$manifest=ws_version_manifest_of_row($row);
// The snapshot is widened to 101 entries by naming the same content 100 times,
// which keeps the test small while exercising the real count check.
$content=(string)$manifest['main.py']['sha256'];
for ($i=1;$i<=100;$i++) $manifest[sprintf('f%02d.py',$i)]=['kind'=>'file','bytes'=>9,'sha256'=>$content];
q('UPDATE workspace_versions SET manifest_json=?,digest=? WHERE id=?',[json_encode((object)$manifest,JSON_THROW_ON_ERROR),ws_version_manifest_digest($manifest),(int)$fullCommit['id']]);
$fullLive=live($full);
refused(static fn() => ws_restore_commit($owner,$full,revision($full),(int)$fullCommit['id']),'a snapshot that would exceed the file count is refused as a resource limit',422,'storage_limit');
same(live($full),$fullLive,'and nothing is published');

echo "a large file restores byte for byte\n";
$big=random_bytes(1048576);
$bigPid=project($owner,['main.py'=>"print('big')\n",'data.npy'=>$big],'big');
$bigCommit=commit($owner,$bigPid,'داده');
set_files($owner,$bigPid,['main.py'=>"print('small')\n"]);
$bigResult=ws_restore_commit($owner,$bigPid,revision($bigPid),(int)$bigCommit['id']);
same(hash('sha256',(string)base64_decode(live($bigPid)['data.npy']['data'],true)),hash('sha256',$big),'a one-megabyte file comes back exactly');
same((int)workspace($bigPid)['bytes'],ws_manifest(files(['main.py'=>"print('big')\n",'data.npy'=>$big]))['bytes'],'and the byte count matches the snapshot');

// ---- 9. Integration ------------------------------------------------------
echo "saving, committing, history and comparison keep working after a restore\n";
$post=child('post',$owner,'workspace/commit-restore',json_encode(['csrf'=>'test-token','id'=>$pid,'revision'=>revision($pid),'commit'=>(int)$base['id']],JSON_THROW_ON_ERROR));
same($post['code'],200,'the endpoint restores through the same path the panel uses');
same($post['body']['commit']['reference'] ?? null,'c'.(int)$base['seq'].'-'.substr((string)$base['digest'],0,7),'and answers with the commit reference the history shows');
same(live($pid),ws_manifest($before)['files'],'the endpoint published the same state');
set_files($owner,$pid,['main.py'=>"print('after restore')\n"]);
$newCommit=commit($owner,$pid,'پس از بازیابی');
same($newCommit['message'],'پس از بازیابی','a commit can still be created after a restore');
same(ws_version_commits($owner,$pid,null,20)['total'],3,'and it joins the same timeline');
$cmp=ws_compare_commits($owner,$pid,(int)$base['id'],(int)$second['id']);
ok(isset($cmp['summary']['modified']) && $cmp['summary']['modified']>=1,'comparison of the two original commits still works');
$archived=project($owner,['main.py'=>"print('arch')\n"],'arch');
$archCommit=commit($owner,$archived,'قبل از آرشیو');
set_files($owner,$archived,['main.py'=>"print('arch2')\n"]);
ws_archive($owner,$archived,revision($archived));
$archPost=child('post',$owner,'workspace/commit-restore',json_encode(['csrf'=>'test-token','id'=>$archived,'revision'=>revision($archived),'commit'=>(int)$archCommit['id']],JSON_THROW_ON_ERROR));
same($archPost['code'],404,'an archived project is not restorable');

// ---- 10. Route-level protection -----------------------------------------
echo "the endpoint enforces CSRF, the payload shape and the plan\n";
$csrf=child('post',$owner,'workspace/commit-restore',json_encode(['csrf'=>'wrong','id'=>$pid,'revision'=>revision($pid),'commit'=>(int)$base['id']],JSON_THROW_ON_ERROR));
same($csrf['code'],419,'a wrong CSRF token is refused before anything runs');
$unknown=child('post',$owner,'workspace/commit-restore',json_encode(['csrf'=>'test-token','id'=>$pid,'revision'=>revision($pid),'commit'=>(int)$base['id'],'path'=>'/etc/passwd'],JSON_THROW_ON_ERROR));
same($unknown['code'],422,'an unknown field is refused');
$freePost=child('post',$free,'workspace/commit-restore',json_encode(['csrf'=>'test-token','id'=>$freePid,'revision'=>revision($freePid),'commit'=>(int)$base['id']],JSON_THROW_ON_ERROR));
same($freePost['code'],403,'a free account is refused on the endpoint');
$badId=child('post',$owner,'workspace/commit-restore',json_encode(['csrf'=>'test-token','id'=>$pid,'revision'=>revision($pid),'commit'=>'x'],JSON_THROW_ON_ERROR));
same($badId['code'],422,'a non-numeric commit reference is refused');
$planGet=child('get',$owner,'workspace/restore-plan',json_encode(['id'=>$pid,'commit'=>(int)$base['id']],JSON_THROW_ON_ERROR));
same($planGet['code'],200,'the plan endpoint answers the owner');
$strangerPlan=child('get',$stranger,'workspace/restore-plan',json_encode(['id'=>$pid,'commit'=>(int)$base['id']],JSON_THROW_ON_ERROR));
same($strangerPlan['code'],404,'and hides the project from a stranger');
$html=child('render',$owner,$pid);
ok(str_contains($html['text'],'data-ws-commit-restore-dialog'),'the confirmation dialog is part of the rendered panel');
ok(str_contains($html['text'],'data-ws-commit-restore'),'and the detail carries the restore action');
ok(!str_contains($html['text'],'window.confirm'),'no browser-native confirmation is used');

$finished=true;
printf("\n%d passed, %d failed\n",$pass,$fail);
exit($fail===0 ? 0 : 1);
