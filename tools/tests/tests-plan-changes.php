<?php

// Plan change behaviour: upgrade, downgrade, expiry and the data that no longer
// fits. Each case drives the same functions the HTTP handlers call.

define('ROOT', getenv('APP_ROOT') ?: '/var/www/noventix');
// The database is a throwaway file: the caller may place it anywhere.
putenv('DB_DSN=sqlite:'.(getenv('PLAN_DB') ?: '/tmp/nt-plan/db.sqlite'));
require ROOT.'/src/app.php';
if (!q("SELECT name FROM sqlite_master WHERE type='table' AND name='workspace_usage'")->fetchColumn()) {
    $schema=file_get_contents(ROOT.'/database/schema.sqlite.sql');
    preg_match('~CREATE TABLE IF NOT EXISTS workspace_usage \([^;]+;~',$schema,$m);
    db()->exec($m[0]);
}

function ok(string $m): void { echo "  ok  $m\n"; }
function bad(string $m): never { fwrite(STDERR,"FAIL: $m\n"); exit(1); }
function same($got,$want,string $what): void { if ($got!==$want) bad("$what: got ".var_export($got,true).', expected '.var_export($want,true)); ok($what.' = '.var_export($got,true)); }
function refused(callable $call,string $needle,string $what): void {
    try { $call(); bad($what.': was accepted'); }
    catch (InvalidArgumentException $e) { if (!str_contains($e->getMessage(),$needle)) bad("$what: wrong message \"".$e->getMessage().'"'); ok($what.' → refused: '.$e->getMessage()); }
}
function account(string $phone,string $plan,string $expires=null): int {
    q('INSERT INTO users(name,phone) VALUES (?,?)',['plan',$phone]);
    $id=(int)db()->lastInsertId();
    q("INSERT INTO subscriptions(user_id,plan,status,starts_at,expires_at) VALUES (?,?,'active',?,?)",[$id,$plan,gmdate('Y-m-d H:i:s',time()-60),$expires ?? gmdate('Y-m-d H:i:s',time()+86400)]);
    return $id;
}
// The same write the payment paths make: expire the old row, activate the new.
function change_plan(int $id,string $plan,string $expires=null): array {
    $from=entitlement_effective_plan(['id'=>$id]);
    q("UPDATE subscriptions SET status='expired' WHERE user_id=? AND status='active'",[$id]);
    q("INSERT INTO subscriptions(user_id,plan,status,starts_at,expires_at) VALUES (?,?,'active',?,?)",[$id,$plan,gmdate('Y-m-d H:i:s'),$expires ?? gmdate('Y-m-d H:i:s',time()+86400)]);
    $GLOBALS['entitlement_grant_generation']=($GLOBALS['entitlement_grant_generation'] ?? 0)+1;
    return ws_subscription_changed($id,$from,$plan);
}
function versions(int $owner,int $project,int $n): void {
    for ($i=1;$i<=$n;$i++) q('INSERT INTO workspace_versions(owner_id,project_id,seq,revision,snapshot_json,bytes,digest,source,created_at) VALUES (?,?,?,?,?,?,?,?,?)',[$owner,$project,$i,$i,'{}',10,str_pad((string)$i,64,'0',STR_PAD_LEFT),'save',gmdate('Y-m-d H:i:s')]);
}

$db=db();

echo "upgrade — bronze to gold\n";
$up=account('09994000001','bronze');
$upProject=ws_create($up,0,'up',null);
refused(fn()=>ws_terminal_open($up,$upProject,1),'فعال نیست','terminal before the upgrade');
same(ws_plan_status(['id'=>$up],$up)['disabled']['terminal'],true,'bronze status: terminal unavailable');
$before=ws_limits(['id'=>$up]);
$event=change_plan($up,'gold');
same($event['direction'],'upgrade','the change is reported as an upgrade');
$after=ws_limits(['id'=>$up]);
same(entitlement_effective_plan(['id'=>$up]),'gold','the new plan applies immediately');
same($after['projects']>$before['projects'],true,'the project ceiling grew');
same($after['storage']>$before['storage'],true,'the storage ceiling grew');
same(ws_terminal_open($up,$upProject,1)!==null,true,'terminal unlocks right after the upgrade');
// A plan grant without a configured runtime is not access; configuring it is
// what makes the capability available, and the status must say so.
same($event['status']['disabled']['terminal'],true,'gold without a runtime still reports terminal unavailable');
putenv('PYTHON_RUNNER_URL=https://runner.invalid');
putenv('PYTHON_RUNNER_TOKEN=test-only');
same(ws_plan_status(['id'=>$up],$up)['disabled']['terminal'],false,'terminal available once the runtime is configured');
// New projects fit under the larger ceiling with no change to existing data.
ws_create($up,0,'up2',null); ws_create($up,0,'up3',null); ws_create($up,0,'up4',null);
same(ws_usage_projects($up)['active'],4,'four projects on gold, impossible on bronze');

echo "\ndowngrade — gold to free, over every ceiling\n";
$down=account('09994000002','gold');
$projects=[];
for ($i=0;$i<4;$i++) $projects[]=ws_create($down,0,'d'.$i,null);
versions($down,$projects[0],6);
q('UPDATE project_workspaces SET bytes=? WHERE project_id=?',[40*1048576,$projects[1]]);
$free=ws_limits(['id'=>$down]);
$storedBefore=ws_usage_storage($down)['used'];
$versionsBefore=(int)q('SELECT COUNT(*) FROM workspace_versions WHERE owner_id=?',[$down])->fetchColumn();
same(count($projects),4,'four projects exist on gold');
$event=change_plan($down,'free');
same($event['direction'],'downgrade','the change is reported as a downgrade');
same(entitlement_effective_plan(['id'=>$down]),'free','the lower plan applies immediately');
same(ws_usage_storage($down)['used'],$storedBefore,'not one stored byte was removed');
same((int)q('SELECT COUNT(*) FROM workspace_versions WHERE owner_id=?',[$down])->fetchColumn(),$versionsBefore,'not one version was removed');
same((int)q('SELECT COUNT(*) FROM project_workspaces w JOIN projects p ON p.id=w.project_id WHERE p.user_id=?',[$down])->fetchColumn(),4,'all four projects still exist');
same($event['status']['read_only'],true,'the account is reported as over quota');
same(in_array('projects',$event['status']['must_reduce'],true),true,'the status names projects to reduce');
same(in_array('storage',$event['status']['must_reduce'],true),true,'the status names storage to reduce');
same(in_array('versions',$event['status']['must_reduce'],true),true,'the status names versions to reduce');
if ($event['notice']==='') bad('a downgrade over quota produced no notice');
ok('the notice explains the overage: '.mb_substr($event['notice'],0,60).'…');

echo "\nthe over-quota account keeps reading and refuses growth\n";
same(ws_owned($down,$projects[0])['project_id'],$projects[0],'existing projects still open');
refused(fn()=>ws_create($down,0,'new',null),'سقف پروژه','a fifth project on free');
refused(fn()=>ws_quota($down,1048576),'سهمیه','any save that grows storage');
same(ws_version_record($down,ws_owned($down,$projects[2]),'save'),null,'no new version is recorded on a plan without history');

echo "\nrecovery — freeing data re-enables saving\n";
// The user deletes projects explicitly; only then does the ceiling free up.
q('DELETE FROM workspace_versions WHERE owner_id=?',[$down]);
q('DELETE FROM project_workspaces WHERE project_id IN (?,?,?)',[$projects[0],$projects[1],$projects[2]]);
$status=ws_plan_status(['id'=>$down],$down);
same($status['over_quota']['projects']['over'],false,'project overage is resolved once the user deletes');
same($status['over_quota']['storage']['over'],false,'storage overage is resolved by the same deletion');
ws_quota($down,1024);
ok('a save is accepted again with no plan change and no data restored on the server');

echo "\nsubscription expiry\n";
$exp=account('09994000003','silver');
$expProject=ws_create($exp,0,'exp',null);
versions($exp,$expProject,2);
same(entitlement_effective_plan(['id'=>$exp]),'silver','silver applies before expiry');
q('UPDATE subscriptions SET expires_at=? WHERE user_id=?',[gmdate('Y-m-d H:i:s',time()-60),$exp]);
same(entitlement_effective_plan(['id'=>$exp]),'free','an expired subscription falls back to free');
same(ws_owned($exp,$expProject)['project_id'],$expProject,'the project survives expiry');
same((int)q('SELECT COUNT(*) FROM workspace_versions WHERE owner_id=?',[$exp])->fetchColumn(),2,'versions survive expiry');
refused(fn()=>ws_terminal_open($exp,$expProject,1),'فعال نیست','terminal after expiry');
refused(fn()=>ws_version_restore($exp,$expProject,(int)ws_owned($exp,$expProject)['revision'],(int)q('SELECT id FROM workspace_versions WHERE owner_id=? LIMIT 1',[$exp])->fetchColumn()),'فعال نیست','restore after expiry');
$expStatus=ws_plan_status(['id'=>$exp],$exp);
same($expStatus['disabled']['terminal'],true,'the status reports terminal as unavailable');
same($expStatus['disabled']['history'],true,'the status reports history as unavailable');
// The published table gives Free limited execution, not none, so the status
// must keep reporting it as allowed.
same($expStatus['disabled']['execution'],false,'execution stays available on free, as the plan table says');
same(entitlement_has(['id'=>$exp],'execution'),true,'the backend agrees with the status');
same(entitlement_run_quota(['id'=>$exp]),entitlement_quota('free','run_per_5h'),'execution falls to the free five-hour allowance');
$expiryEvent=ws_subscription_changed($exp,'silver','free');
same($expiryEvent['direction'],'downgrade','expiry is handled as a downgrade');

echo "\nfrontend payload cannot choose a plan\n";
$_POST=['plan'=>'titanium','subscription'=>'titanium','expires_at'=>gmdate('Y-m-d H:i:s',time()+999999)];
$payloadStatus=ws_plan_status(['id'=>$exp],$exp);
same($payloadStatus['plan'],'free','a posted plan is ignored; the subscription decides');
$_POST=[];

echo "\npayment path writes the plan and the event agrees\n";
$pr=account('09994000004','bronze');
$result=change_plan($pr,'silver');
same($result['from'],'bronze','the event records the plan it replaced');
same($result['to'],'silver','the event records the new plan');
same(entitlement_effective_plan(['id'=>$pr]),'silver','the subscription the payment wrote is the plan in force');
same($result['status']['plan'],'silver','the status describes the same plan');
// A second event for the same account reports no further change.
$again=change_plan($pr,'silver');
same($again['direction'],'renew','renewing the same plan is not reported as a change of tier');

echo "\ncleanup\n";
foreach ([$up,$down,$exp,$pr] as $id) {
    q('DELETE FROM workspace_usage WHERE owner_id=?',[$id]);
    // Child rows go before the project rows they point at: the cases above open
    // a terminal and record versions, and both carry a foreign key to projects.
    q('DELETE FROM workspace_terminal_sessions WHERE project_id IN (SELECT id FROM projects WHERE user_id=?)',[$id]);
    q('DELETE FROM workspace_versions WHERE project_id IN (SELECT id FROM projects WHERE user_id=?)',[$id]);
    q('DELETE FROM project_workspaces WHERE project_id IN (SELECT id FROM projects WHERE user_id=?)',[$id]);
    q('DELETE FROM projects WHERE user_id=?',[$id]);
    // Subscriptions belong to the user, so they go before the user row.
    q('DELETE FROM subscriptions WHERE user_id=?',[$id]);
    q('DELETE FROM users WHERE id=?',[$id]);
}
ok('fixtures removed');

echo "\nALL PLAN CHANGE CASES PASSED\n";
