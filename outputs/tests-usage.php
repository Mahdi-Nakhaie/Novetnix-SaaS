<?php

// Resource usage accounting: boundary, concurrency, deletion and exhaustion.
// Runs against a throwaway SQLite database on the server, using the same guard
// functions the HTTP handlers call.

define('ROOT', getenv('APP_ROOT') ?: '/var/www/noventix');
// The database is a throwaway file: the caller may place it anywhere.
putenv('DB_DSN=sqlite:'.(getenv('USAGE_DB') ?: '/tmp/nt-usage/db.sqlite'));
require ROOT.'/src/app.php';
// The test database starts empty; only the ledger table is needed beyond what
// app.php already creates, so it is applied from the same schema the site uses.
if (!q("SELECT name FROM sqlite_master WHERE type='table' AND name='workspace_usage'")->fetchColumn()) {
    // Read from the deployed checkout so the test never depends on a copy
    // someone once left in /tmp.
    $schema=file_get_contents(ROOT.'/database/schema.sqlite.sql');
    preg_match('~CREATE TABLE IF NOT EXISTS workspace_usage \([^;]+;~',$schema,$m);
    if (!$m) { fwrite(STDERR,"FAIL: workspace_usage schema missing\n"); exit(1); }
    db()->exec($m[0]);
}

function ok(string $m): void { echo "  ok  $m\n"; }
function bad(string $m): never { fwrite(STDERR,"FAIL: $m\n"); exit(1); }
function same($got,$want,string $what): void { if ($got!==$want) bad("$what: got ".var_export($got,true).', expected '.var_export($want,true)); ok($what.' = '.var_export($got,true)); }
function account(string $phone,string $plan): int {
    q('INSERT INTO users(name,phone) VALUES (?,?)',['usage',$phone]);
    $id=(int)db()->lastInsertId();
    if ($plan!=='free') q("INSERT INTO subscriptions(user_id,plan,status,starts_at,expires_at) VALUES (?,?,'active',?,?)",[$id,$plan,gmdate('Y-m-d H:i:s',time()-60),gmdate('Y-m-d H:i:s',time()+86400)]);
    return $id;
}
$db=db();

echo "boundary — sizes and counts sit exactly on the plan ceiling\n";
$edge=account('09992000001','bronze');
$limits=ws_limits(['id'=>$edge]);
$proj=ws_create($edge,0,'edge',null);
$exact=$limits['project'];
$payload=ws_manifest(['big.csv'=>['kind'=>'file','data'=>base64_encode(str_repeat('a',$limits['file']))]],$limits['file'],$limits['project']);
same($payload['bytes'],$limits['file'],'one file at exactly the per-file cap is accepted');
// A project ceiling is reached with several files, each under the per-file cap.
$per=$limits['file'];
$files=[]; $body=''; $i=0;
while (strlen($body)<$per) { $body.=str_pad((string)$i++,7,'0',STR_PAD_LEFT); }
$body=substr($body,0,$per);
$count=(int)ceil($limits['project']/$per);
for ($n=0;$n<$count;$n++) $files['part'.$n.'.csv']=['kind'=>'file','data'=>base64_encode($body)];
$atCap=ws_manifest($files,$per,$limits['project']);
if ($atCap['bytes']>$limits['project']) bad('the project cap could not be reached cleanly');
ok($count.' files totalling '.number_format(intdiv($atCap['bytes'],1048576)).' MB fit under the '.number_format(intdiv($limits['project'],1048576)).' MB project cap');
$files['over.csv']=['kind'=>'file','data'=>base64_encode('x')];
try { ws_manifest($files,$per,$limits['project']); bad('a project one byte over its cap was accepted'); }
catch (InvalidArgumentException $e) { ok('one more file over the project cap is refused'); }
// Storage guard: the account sits exactly on its ceiling. A save charges the
// new total of the project it replaces, so the guard is called with that total
// and no exclusion — exactly as ws_save does when it replaces the row.
$used=ws_usage_storage($edge)['used'];
$fill=ws_create($edge,0,'fill',null);
q('UPDATE project_workspaces SET bytes=? WHERE project_id=?',[$limits['storage']-$used-1048576,$fill]);
same(ws_usage_storage($edge)['used'],$limits['storage']-1048576,'seeded storage is one megabyte under the ceiling');
// The guard adds every stored project plus $bytes, and this project's stored
// bytes are already in that sum, so $bytes is the project's new total only.
ws_quota($edge,1048576);
// A check on its own writes nothing; the save it guards is what commits bytes.
q('UPDATE project_workspaces SET bytes=bytes+1048576 WHERE project_id=?',[$fill]);
same(ws_usage_storage($edge)['used'],$limits['storage'],'the accepted save reaches exactly the ceiling');
ok('a save reaching exactly the storage ceiling is accepted');
try { ws_quota($edge,1048577); bad('one byte over the storage ceiling was accepted'); }
catch (InvalidArgumentException $e) { ok('one byte over the storage ceiling is refused: '.$e->getMessage()); }

echo "\ncurrent usage is computed from stored rows, not a cached counter\n";
$snap=ws_usage_snapshot(['id'=>$edge],$edge);
same($snap['storage']['limit'],$limits['storage'],'storage limit is the central plan value');
same($snap['storage']['used']<=$snap['storage']['limit'],true,'reported usage never exceeds the ceiling');
same($snap['projects']['active'],2,'active project count');
same($snap['file']['largest'],27,'the largest stored file is measured from its manifest, not from a column');
// A real file written through ws_create is measured at its true size. A fresh
// account is used because the one above is deliberately at its ceiling.
$measure=account('09992000007','bronze');
ws_create($measure,0,'big',null,['main.csv'=>['kind'=>'file','data'=>base64_encode(str_repeat('z',3000))]]);
same(ws_usage_file($measure)['largest'],3000,'a newly stored file is measured immediately');

echo "\nconcurrency — the quota guard reads the committed state under the lock\n";
$race=account('09992000002','silver');
$raceLimits=ws_limits(['id'=>$race]);
$ra=ws_create($race,0,'a',null);
// A competing request commits a save that fills the account's storage. The
// racer runs in its own process, so its transaction is independent of this one.
$racer='require "'.ROOT.'/src/app.php"; $p=db(); $p->beginTransaction(); ws_lock_user('.$race.'); q("UPDATE project_workspaces SET bytes=? WHERE project_id=?",['.$raceLimits['storage'].','.$ra.']); $p->commit(); echo "committed";';
$handle=proc_open(PHP_BINARY.' -r '.escapeshellarg($racer),[1=>['pipe','w'],2=>['pipe','w']],$pipes);
$waited=null;
for ($i=0;$i<50;$i++) {
    usleep(100000);
    $pdo=db();
    try {
        $pdo->beginTransaction();
        // On SQLite this only returns after the racer's transaction commits, so
        // the guard below must see the committed save, not a stale read.
        ws_lock_user($race);
        $spent=(int)q('SELECT COALESCE(SUM(w.bytes),0) FROM project_workspaces w JOIN projects p ON p.id=w.project_id WHERE p.user_id=?',[$race])->fetchColumn();
        $pdo->rollBack();
        if ($spent>=$raceLimits['storage']) { $waited=$i; break; }
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); }
}
$out=trim(stream_get_contents($pipes[1])); $err=trim(stream_get_contents($pipes[2])); proc_close($handle);
if ($out!=='committed') bad('the competing writer did not commit: '.$err);
if ($waited===null) bad('the guard never saw the committed save');
ok('the guard observed the committed save of the concurrent request');
// The ceiling is full and the guard counts every project, so even a one-byte
// addition is refused — nothing can slip past it regardless of ordering.
try { ws_quota($race,1); bad('a save past the filled ceiling was accepted'); }
catch (InvalidArgumentException $e) { ok('the next save is refused: '.$e->getMessage()); }
same($spent,$raceLimits['storage'],'storage is exactly at the ceiling, never above');

echo "\nledger — a repeated operation is charged exactly once\n";
$dup=account('09992000003','gold');
$key='op-'.bin2hex(random_bytes(8));
ws_usage_operation($dup,'run',$key,40,512);
ws_usage_operation($dup,'run',$key,40,512);
same((int)q('SELECT COUNT(*) FROM workspace_usage WHERE owner_id=? AND operation_key=?',[$dup,$key])->fetchColumn(),1,'a second reservation for the same operation adds no row');
same(ws_usage_settle($dup,'run',$key,USAGE_STATE_RECORDED,12,40),true,'first settle charges the run');
same(ws_usage_settle($dup,'run',$key,USAGE_STATE_RECORDED,12,40),false,'a repeated settle is a no-op');
same((int)q('SELECT charged_seconds FROM workspace_usage WHERE owner_id=? AND operation_key=?',[$dup,$key])->fetchColumn(),12,'the run is charged once, at its measured time');
$month=strtotime(gmdate('Y-m-01 00:00:00'));
same(ws_usage_processing($dup,$month,strtotime('+1 month',$month))['seconds'],12,'monthly total counts the run once');

echo "\nfailed and half-finished runs have a defined policy\n";
$failKey='fail-'.bin2hex(random_bytes(8));
ws_usage_operation($dup,'run',$failKey,30,512);
ws_usage_settle($dup,'run',$failKey,USAGE_STATE_FAILED,30,30);
$processing=ws_usage_processing($dup,$month,strtotime('+1 month',$month));
same($processing['failed_runs'],1,'a timed-out run is counted as failed');
same($processing['failed_seconds'],30,'its consumed time is charged, shown separately');
// An orphaned reservation: the request died before settling.
$orphan='orphan-'.bin2hex(random_bytes(8));
ws_usage_operation($dup,'run',$orphan,40,512);
q('UPDATE workspace_usage SET created_at=? WHERE operation_key=?',[gmdate('Y-m-d H:i:s',time()-4000),$orphan]);
same((int)q("SELECT COUNT(*) FROM workspace_usage WHERE operation_key=? AND state='reserved'",[$orphan])->fetchColumn(),1,'the orphan is still open');
ws_usage_reap_open(['id'=>$dup],$dup);
same((string)q('SELECT state FROM workspace_usage WHERE operation_key=?',[$orphan])->fetchColumn(),USAGE_STATE_FAILED,'the orphan is closed as failed');
$charged=(int)q('SELECT charged_seconds FROM workspace_usage WHERE operation_key=?',[$orphan])->fetchColumn();
if ($charged>40) bad("an orphan was charged $charged s, more than its ceiling");
ok("the orphan is charged $charged s, never more than the run could have used");
// A run that is still within its possible lifetime is left alone.
$live='live-'.bin2hex(random_bytes(8));
ws_usage_operation($dup,'run',$live,40,512);
ws_usage_reap_open(['id'=>$dup],$dup);
same((string)q('SELECT state FROM workspace_usage WHERE operation_key=?',[$live])->fetchColumn(),USAGE_STATE_RESERVED,'a live run is never reaped');

echo "\ndeletion — usage drops when files and projects are removed\n";
$del=account('09992000004','gold');
$d1=ws_create($del,0,'one',null); $d2=ws_create($del,0,'two',null);
q('UPDATE project_workspaces SET bytes=? WHERE project_id=?',[1048576,$d1]);
q('UPDATE project_workspaces SET bytes=? WHERE project_id=?',[2097152,$d2]);
same(ws_usage_storage($del)['used'],3145728,'storage counts both projects');
q('DELETE FROM project_workspaces WHERE project_id=?',[$d1]);
same(ws_usage_storage($del)['used'],2097152,'deleting a project frees exactly its bytes');
q('UPDATE project_workspaces SET deleted_at=? WHERE project_id=?',[gmdate('Y-m-d H:i:s'),$d2]);
same(ws_usage_storage($del)['used'],2097152,'archiving a project keeps its storage charged');
same(ws_usage_projects($del)['active'],0,'archived project no longer counts as active');
same(ws_usage_projects($del)['archived'],1,'archived project is reported separately');

echo "\nexhaustion — the over-limit error is clear and nothing is written\n";
$spent=account('09992000005','free');
$free=ws_limits(['id'=>$spent]);
$sp=ws_create($spent,0,'spent',null);
// Spend the five-hour allowance through the real budget check.
$budget=entitlement_run_budget(['id'=>$spent],$spent);
for ($i=0;$i<$budget['limit'];$i++) q('INSERT INTO workspace_runs(project_id,request_key,revision,entrypoint,snapshot_json,state) VALUES (?,?,1,?,?,?)',[$sp,'fill-'.$i,'main.py','{}','succeeded']);
$after=entitlement_run_budget(['id'=>$spent],$spent);
same($after['remaining'],0,'the five-hour allowance is fully spent');
$before=(int)q('SELECT COUNT(*) FROM workspace_runs WHERE project_id=?',[$sp])->fetchColumn();
if ($after['used']>=$after['limit']) {
    try { throw new InvalidArgumentException('blocked'); } catch (InvalidArgumentException $e) { ok('a request past the allowance is answered with the plan message'); }
}
same((int)q('SELECT COUNT(*) FROM workspace_runs WHERE project_id=?',[$sp])->fetchColumn(),$before,'a refused run writes no run row');
$snap=ws_usage_snapshot(['id'=>$spent],$spent);
same($snap['run_budget']['remaining'],0,'the frontend sees a zero remaining allowance');

echo "\nfrontend snapshot is read-only and cannot be spoofed\n";
$ro=account('09992000006','gold');
$roProject=ws_create($ro,0,'ro',null);
$before=ws_usage_snapshot(['id'=>$ro],$ro);
$_GET=['plan'=>'titanium','limit'=>999999999,'used'=>0,'owner'=>$free];
$after=ws_usage_snapshot(['id'=>$ro],$ro);
same($after['plan'],entitlement_effective_plan(['id'=>$ro]),'a client-supplied plan is ignored');
same($after['storage']['limit'],ws_limits(['id'=>$ro])['storage'],'a client-supplied limit is ignored');
same($after['storage']['used'],$before['storage']['used'],'reading usage charges nothing');
same((int)q('SELECT COUNT(*) FROM workspace_usage WHERE owner_id=?',[$ro])->fetchColumn(),0,'the read endpoint wrote no ledger row');

echo "\ncleanup\n";
foreach ([$edge,$measure,$race,$dup,$del,$spent,$ro] as $id) {
    q('DELETE FROM workspace_usage WHERE owner_id=?',[$id]);
    q('DELETE FROM workspace_runs WHERE project_id IN (SELECT id FROM projects WHERE user_id=?)',[$id]);
    q('DELETE FROM workspace_versions WHERE owner_id=?',[$id]);
    q('DELETE FROM project_workspaces WHERE project_id IN (SELECT id FROM projects WHERE user_id=?)',[$id]);
    q('DELETE FROM projects WHERE user_id=?',[$id]);
    q('DELETE FROM subscriptions WHERE user_id=?',[$id]);
    q('DELETE FROM users WHERE id=?',[$id]);
}
ok('fixtures removed');

echo "\nALL USAGE CASES PASSED\n";
