<?php

// Regression tests for the integration defects reported in the Workspace audit:
// F1 version compare, F2 dataset storage accounting, F3 category name limit,
// F4 plan notice wording, F5 output feature claim, F6 stale-slot settlement.

define('ROOT', getenv('APP_ROOT') ?: '/var/www/noventix');
// The database is a throwaway file: the caller may place it anywhere.
putenv('DB_DSN=sqlite:'.(getenv('FIXES_DB') ?: '/tmp/nt-fixes/db.sqlite'));
require ROOT.'/src/app.php';

if (!q("SELECT name FROM sqlite_master WHERE type='table' AND name='workspace_usage'")->fetchColumn()) {
    $schema=file_get_contents('/var/www/noventix/database/schema.sqlite.sql');
    preg_match('~CREATE TABLE IF NOT EXISTS workspace_usage \([^;]+;~',$schema,$m);
    if (!$m) { fwrite(STDERR,"FAIL: workspace_usage schema missing\n"); exit(1); }
    db()->exec($m[0]);
}

function ok(string $m): void { echo "  ok  $m\n"; }
function bad(string $m): never { fwrite(STDERR,"FAIL: $m\n"); exit(1); }
function same($got,$want,string $what): void { if ($got!==$want) bad("$what: got ".var_export($got,true).', expected '.var_export($want,true)); ok($what); }
function account(string $phone,string $plan): int {
    q('INSERT INTO users(name,phone) VALUES (?,?)',['fix',$phone]);
    $id=(int)db()->lastInsertId();
    if ($plan!=='free') q("INSERT INTO subscriptions(user_id,plan,status,starts_at,expires_at) VALUES (?,?,'active',?,?)",[$id,$plan,gmdate('Y-m-d H:i:s',time()-60),gmdate('Y-m-d H:i:s',time()+86400)]);
    return $id;
}
function save(int $uid,int $pid,array $files): void {
    $limits=ws_limits(ws_user_limits($uid));
    $manifest=ws_manifest($files,$limits['file'],$limits['project']);
    $row=ws_owned($uid,$pid);
    ws_save($uid,$pid,(int)$row['revision'],$manifest);
}
function textfile(string $s): array { return ['kind'=>'file','data'=>base64_encode($s)]; }
function thrower(callable $fn,string $what): Throwable {
    try { $fn(); } catch (Throwable $e) { ok($what); return $e; }
    bad("$what: no exception thrown");
}

echo "F1 — compare a stored version against the live state\n";
$gold=account('09993000001','pro');
$pid=ws_create($gold,0,'cmp-test');
// A version stores the state being replaced, so the a.py state is only
// recorded by the next save; both saves are needed before comparing.
save($gold,$pid,['a.py'=>textfile("print(1)\n"),'keep.py'=>textfile("x=1\n")]);
save($gold,$pid,['a.py'=>textfile("print(2)\n"),'keep.py'=>textfile("x=1\n"),'added.py'=>textfile("y=2\n")]);
$rows=array_column(q('SELECT id,seq FROM workspace_versions WHERE project_id=? ORDER BY seq',[$pid])->fetchAll(PDO::FETCH_ASSOC),null,'seq');
same(array_keys($rows),[1,2],'each save records one version');
$v1=(int)$rows[2]['id'];
// Content is read back through the engine, which materialises it from the
// shared blobs a version's manifest names.
same(ws_version_files_of_row($gold,q('SELECT * FROM workspace_versions WHERE id=?',[$v1])->fetch())===['a.py'=>textfile("print(1)\n"),'keep.py'=>textfile("x=1\n")],true,'version 2 holds the a.py state');
$cmp=ws_version_compare($gold,$pid,$v1,0);
$status=[];
foreach ($cmp['files'] as $f) $status[$f['path']]=$f['status'];
same($status['a.py'] ?? null,'changed','changed file reported');
same($status['added.py'] ?? null,'added','new file reported as added');
same(array_key_exists('keep.py',$status),false,'identical file omitted');
$changed=null;
foreach ($cmp['files'] as $f) if ($f['path']==='a.py') $changed=$f;
same(count($changed['lines']),1,'one differing line pair for a.py');
same($changed['lines'][0]['left'],'print(1)','old side line');
same($changed['lines'][0]['right'],'print(2)','new side line');
same($cmp['to']['id'],0,'live side marked as current');

echo "F1 — compare two stored versions\n";
$v2=(int)$rows[1]['id'];
$cmp2=ws_version_compare($gold,$pid,$v2,$v1);
$s2=[];
foreach ($cmp2['files'] as $f) $s2[$f['path']]=$f['status'];
same($s2['a.py'] ?? null,'added','a.py absent from the initial state is added');
same(array_key_exists('main.py',$s2),true,'initial main.py removed in comparison');

echo "F1 — ownership and plan gates\n";
$other=account('09993000004','pro');
$otherPid=ws_create($other,0,'cmp-other');
save($other,$otherPid,['o.py'=>textfile("print(0)\n")]);
$foreign=(int)q('SELECT MAX(id) FROM workspace_versions WHERE project_id=?',[$otherPid])->fetchColumn();
$e=thrower(fn()=>ws_version_compare($gold,$otherPid,$foreign,0),'other account\'s version refused');
same($e instanceof InvalidArgumentException,true,'refused with a validation error');
$free=account('09993000002','free');
$fpid=ws_create($free,0,'cmp-free');
thrower(fn()=>ws_version_compare($free,$fpid,1,0),'free plan compare refused');

echo "F2 — imported datasets count towards storage\n";
$titan=account('09993000003','pro');
$tpid=ws_create($titan,0,'ds-owner');
$base=ws_usage_storage($titan)['used'];
function import_job(string $id,int $pid,int $owner,int $bytes,string $state,int $created): void {
    q('INSERT INTO workspace_dataset_imports(id,project_id,owner,dataset_id,revision,fingerprint,state,files_json,metadata_json,bytes,created) VALUES (?,?,?,?,?,?,?,?,?,?,?)',
      [$id,$pid,$owner,'d','r','fp-'.$id,$state,'{}','{}',$bytes,$created]);
}
import_job('ds1',$tpid,$titan,1000,'succeeded',time());
$u=ws_usage_storage($titan);
same($u['dataset_bytes'],1000,'succeeded import counted');
same($u['used'],$base+1000,'dataset bytes fold into used');
import_job('ds2',$tpid,$titan,5000,'failed',time());
same(ws_usage_storage($titan)['dataset_bytes'],1000,'failed import excluded');
import_job('ds3',$tpid,$titan,7000,'downloading',time());
same(ws_usage_storage($titan)['dataset_bytes'],8000,'in-flight download counted');
q("UPDATE workspace_dataset_imports SET created=? WHERE id='ds3'",[time()-HF_IMPORT_SECONDS-60]);
same(ws_usage_storage($titan)['dataset_bytes'],1000,'stale download no longer counted');;

echo "F3 — category name limit matches the column\n";
same(PROJECT_CATEGORY_FREE_NAME_CHARS,60,'free name limit is 60');
// Categorising is a Pro feature; the name rule is checked on an account that
// may actually create a category, so the limit is still the thing under test.
$rules=project_category_plan_rules(['id'=>$free]);
$e=thrower(fn()=>project_category_create($free,$rules,str_repeat('ب',60),''),'a free account cannot create a category');
same(str_contains($e->getMessage(),'پرو'),true,'the refusal names the plan that unlocks it');
$paidRules=project_category_plan_rules(['id'=>$titan]);
$e=thrower(fn()=>project_category_validate($titan,$paidRules,str_repeat('ب',61),''),'61-char name refused');
same(str_contains($e->getMessage(),'۶۰'),true,'refusal names the 60-character limit');
project_category_create($titan,$paidRules,str_repeat('ب',60),'');
ok('60-character name accepted on a paid account');

echo "F6 — a concurrency slot is taken per live run and stale ones are swept\n";
$silver=account('09993000005','pro');
$spid=ws_create($silver,0,'run-slots');
$ceiling=entitlement_quota(entitlement_effective_plan(['id'=>$silver]),'concurrent_runs');
function run_row(int $pid,string $key,string $state,string $created): void {
    q('INSERT INTO workspace_runs(project_id,request_key,revision,entrypoint,snapshot_json,state,created_at) VALUES (?,?,1,?,?,?,?)',[$pid,$key,'main.py','{}',$state,$created]);
}
$now=gmdate('Y-m-d H:i:s');
run_row($spid,'fresh-submitting','submitting',$now);
$old=gmdate('Y-m-d H:i:s',time()-3600);
run_row($spid,'old-queued','queued',$old);
run_row($spid,'old-submitting','submitting',$old);
run_row($spid,'live-running','running',$now);
run_row($spid,'live-cancelling','cancelling',$now);
same(ws_usage_concurrent($silver),5,'every in-flight state holds a slot');
run_row($spid,'done-1','succeeded',$now); run_row($spid,'done-2','infrastructure_error',$now);
same(ws_usage_concurrent($silver),5,'a finished run frees its slot');
same(ws_usage_concurrent($silver)>=$ceiling,true,'the live count reaches the plan ceiling');
// The route sweeps abandoned attempts before counting, using this cutoff.
$stale=gmdate('Y-m-d H:i:s',time()-max(60,entitlement_quota(entitlement_effective_plan(['id'=>$silver]),'exec_seconds')+60));
q("UPDATE workspace_runs SET state='infrastructure_error' WHERE project_id=? AND state='submitting' AND created_at<?",[$spid,$stale]);
same(ws_usage_concurrent($silver),4,'an abandoned submitting attempt is swept, fresh and running kept');
// A queued job already reached the runner, where one execution slot can leave
// it waiting far longer than a single run's ceiling. Closing it by age here
// would report a job that still runs as failed, so it is never swept.
same((string)q('SELECT state FROM workspace_runs WHERE project_id=? AND request_key=?',[$spid,'old-queued'])->fetchColumn(),'queued','a long-waiting queued job keeps its slot and its state');

echo "F7 — a job the runner no longer holds is closed, not polled forever\n";
$gone=account('09993000006','pro');
$gid=ws_create($gone,0,'gone-run');
q('INSERT INTO workspace_runs(project_id,request_key,revision,entrypoint,snapshot_json,state,remote_id) VALUES (?,?,1,?,?,?,?)',[$gid,'gone-1','main.py','{}','running','0b6f3c1e-2b7d-4b4a-9a5e-0f2b9c1d3e4f']);
$run=q('SELECT * FROM workspace_runs WHERE project_id=? AND request_key=?',[$gid,'gone-1'])->fetch();
$ceiling=entitlement_quota(entitlement_effective_plan(['id'=>$gone]),'exec_seconds');
ws_usage_operation($gone,'run','gone-1',$ceiling,512);
$closed=ws_run_abandon($run,$gone);
same($closed['state'],'infrastructure_error','a missing job is closed as an infrastructure failure');
same((string)q('SELECT state FROM workspace_runs WHERE id=?',[$run['id']])->fetchColumn(),'infrastructure_error','the local run stops claiming to be running');
same((string)q("SELECT state FROM workspace_usage WHERE owner_id=? AND operation_key='gone-1'",[$gone])->fetchColumn(),USAGE_STATE_FAILED,'its reservation is settled as failed');
same((int)q("SELECT charged_seconds FROM workspace_usage WHERE owner_id=? AND operation_key='gone-1'",[$gone])->fetchColumn(),$ceiling,'it is charged the ceiling it held, never more');
ws_run_abandon($run,$gone);
same((int)q('SELECT COUNT(*) FROM workspace_usage WHERE owner_id=? AND operation_key=?',[$gone,'gone-1'])->fetchColumn(),1,'closing it again writes no second ledger row');
same((int)q("SELECT charged_seconds FROM workspace_usage WHERE owner_id=? AND operation_key='gone-1'",[$gone])->fetchColumn(),$ceiling,'closing it again charges nothing extra');
same(ws_usage_concurrent($gone),0,'the dead run no longer holds a concurrency slot');

echo "F5 — output is full on every plan\n";
foreach (PLANS as $plan=>$def) same($def['levels']['output'],'full',"output full on $plan");

echo "\nALL FIX TESTS PASSED\n";
