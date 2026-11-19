<?php

// Focused checks for the central workspace entitlement layer. Each case reads
// the same functions the server guards call, against the live database.

define('ROOT', getenv('APP_ROOT') ?: '/var/www/noventix');
// The database is a throwaway file: the caller may place it anywhere.
putenv('DB_DSN=sqlite:'.(getenv('ENT_DB') ?: '/tmp/nt-ent/db.sqlite'));
require ROOT.'/src/app.php';

function t_ok(string $message): void { echo "  ok  $message\n"; }
function t_bad(string $message): never { fwrite(STDERR,"FAIL: $message\n"); exit(1); }
function t_eq(mixed $got,mixed $want,string $what): void {
    if ($got!==$want) t_bad($what.': expected '.json_encode($want).', got '.json_encode($got));
    t_ok($what);
}

$db=db();

// A dedicated account so the checks never touch a real learner.
$phone='0999'.str_pad((string)random_int(0,9999999),7,'0',STR_PAD_LEFT);
q('INSERT INTO users(name,phone,created_at) VALUES (?,?,?)',['ent-test',$phone,gmdate('Y-m-d H:i:s')]);
$uid=(int)$db->lastInsertId();
$user=['id'=>$uid];

function t_set_plan(int $uid,string $plan): void {
    q('DELETE FROM subscriptions WHERE user_id=?',[$uid]);
    if ($plan!=='free') q("INSERT INTO subscriptions(user_id,plan,status,starts_at,expires_at) VALUES (?,?,'active',?,?)",[$uid,$plan,gmdate('Y-m-d H:i:s',time()-60),gmdate('Y-m-d H:i:s',time()+86400)]);
}

echo "plan table and levels\n";
foreach (['free','bronze','silver','gold','titanium'] as $plan) {
    $m=entitlement_workspace_matrix($plan);
    if (count($m)<20) t_bad("$plan matrix is incomplete");
}
t_ok('all five plans carry the full capability matrix');
t_eq(entitlement_level('none'),0,'none is the lowest level');
t_eq(entitlement_level('full'),3,'full is the highest level');
t_eq(PLANS['free']['price'],0,'free price untouched');
t_eq(PLANS['bronze']['price'],2500000,'bronze price untouched');
t_eq(PLANS['silver']['price'],4500000,'silver price untouched');
t_eq(PLANS['gold']['price'],7500000,'gold price untouched');
t_eq(PLANS['titanium']['price'],12500000,'titanium price untouched');

echo "\ncapabilities match the published table\n";
t_set_plan($uid,'free');
t_eq(entitlement_feature($user,'execution'),'limited','free executes on a small allowance, per the plan table');
t_eq(entitlement_has($user,'multi_file','limited'),false,'free cannot run multi-file projects');
t_eq(entitlement_has($user,'terminal','limited'),false,'free has no terminal');
t_eq(entitlement_has($user,'project_priority'),false,'free has no priority');
t_eq(entitlement_has($user,'project_history'),false,'free has no version history');
t_set_plan($uid,'bronze');
t_eq(entitlement_feature($user,'execution'),'full','bronze executes in full');
t_eq(entitlement_has($user,'multi_file','limited'),true,'bronze has limited multi-file');
t_eq(entitlement_has($user,'terminal','limited'),false,'bronze has no terminal');
t_set_plan($uid,'silver');
t_eq(entitlement_has($user,'terminal','limited'),true,'silver has a limited terminal');
t_eq(entitlement_has($user,'terminal','full'),false,'silver terminal is not full');
t_eq(entitlement_has($user,'project_priority'),true,'silver has project priority');
t_eq(entitlement_has($user,'concurrency','limited'),true,'silver runs concurrently');
t_set_plan($uid,'gold');
t_eq(entitlement_has($user,'terminal','full'),true,'gold has a full terminal');
t_eq(entitlement_has($user,'project_restore'),true,'gold restores versions');
t_set_plan($uid,'titanium');
t_eq(entitlement_has($user,'concurrency','full'),true,'titanium has full concurrency');

echo "\nquotas come from the plan only\n";
foreach (['free'=>1,'bronze'=>3,'silver'=>10,'gold'=>25,'titanium'=>50] as $plan=>$projects) {
    t_set_plan($uid,$plan);
    t_eq(entitlement_quota($plan,'projects'),$projects,"$plan project ceiling");
}
t_set_plan($uid,'free');
$free=ws_limits($user);
t_eq($free['file'],2*1048576,'free file ceiling is 2 MB');
t_eq($free['run_history'],20,'free history ceiling from the plan');

echo "\nfive-hour run allowance\n";
t_set_plan($uid,'gold');
$project=ws_create($uid,0,'allowance-'.uniqid(),null);
$before=entitlement_run_budget($user,$uid);
t_eq($before['limit'],600,'gold allows 600 runs per five hours');
t_eq($before['used'],0,'no run yet');
for ($i=0;$i<3;$i++) {
    q('INSERT INTO workspace_runs(project_id,request_key,revision,entrypoint,snapshot_json,state) VALUES (?,?,?,?,?,?)',[$project,bin2hex(random_bytes(16)),1,'main.py','{}','program_error']);
}
$after=entitlement_run_budget($user,$uid);
t_eq($after['used'],3,'three runs counted');
t_eq($after['remaining'],597,'remaining allowance follows the count');
// Age one run outside the window: it must stop counting.
q('UPDATE workspace_runs SET created_at=? WHERE project_id=? AND id=(SELECT id FROM (SELECT id FROM workspace_runs WHERE project_id=? ORDER BY id LIMIT 1) x)',[gmdate('Y-m-d H:i:s',time()-WORKSPACE_WINDOW_SECONDS-60),$project,$project]);
t_eq(entitlement_run_budget($user,$uid)['used'],2,'runs older than five hours drop out of the window');

echo "\ntemporary grants raise, never lower, the plan\n";
t_set_plan($uid,'bronze');
entitlement_grant_set($uid,'gold',gmdate('Y-m-d H:i:s',time()+3600));
$current=entitlement_current($user);
t_eq($current['plan'],'gold','grant raises bronze to gold');
t_eq($current['subscription'],'bronze','subscription is still bronze');
entitlement_grant_set($uid,'silver',gmdate('Y-m-d H:i:s',time()+3600));
t_eq(entitlement_current($user)['plan'],'silver','a lower grant does not lower the plan');
q('UPDATE entitlement_settings SET svalue=? WHERE skey=?',['gold|'.gmdate('Y-m-d H:i:s',time()-60),entitlement_grant_key($uid)]);
// A new HTTP request starts a fresh process, so the per-request cache is reset
// the same way here rather than the test relying on a stale value.
$GLOBALS['entitlement_grant_generation']=($GLOBALS['entitlement_grant_generation'] ?? 0)+1;
t_eq(entitlement_current($user)['plan'],'bronze','an expired grant no longer applies');
entitlement_grant_clear($uid);
t_eq(entitlement_grant($user),null,'clearing the grant removes it');

echo "\nproject ceiling is enforced, not cosmetic\n";
// Start with no project so the ceiling is measured from zero.
q('DELETE FROM workspace_runs WHERE project_id IN (SELECT id FROM projects WHERE user_id=?)',[$uid]);
q('DELETE FROM project_workspaces WHERE project_id IN (SELECT id FROM projects WHERE user_id=?)',[$uid]);
q('DELETE FROM projects WHERE user_id=?',[$uid]);
t_set_plan($uid,'free');
ws_create($uid,0,'first-'.uniqid(),null);
try { ws_create($uid,0,'second-'.uniqid(),null); t_bad('free created a second project'); }
catch (InvalidArgumentException $e) { if (!str_contains($e->getMessage(),'سقف پروژه')) t_bad($e->getMessage()); t_ok('free is refused a second project with the plan message'); }
entitlement_grant_set($uid,'silver',gmdate('Y-m-d H:i:s',time()+3600));
try { ws_create($uid,0,'second-'.uniqid(),null); t_ok('a temporary silver grant lets the same account create it'); }
catch (InvalidArgumentException $e) { t_bad('grant did not reach ws_create: '.$e->getMessage()); }

// The fixture account and everything it created is removed so the check can
// run against any database without leaving data behind.
q('DELETE FROM workspace_runs WHERE project_id IN (SELECT id FROM projects WHERE user_id=?)',[$uid]);
q('DELETE FROM workspace_runs WHERE project_id IN (SELECT project_id FROM project_workspaces WHERE project_id IN (SELECT id FROM projects WHERE user_id=?))',[$uid]);
q('DELETE FROM project_workspaces WHERE project_id IN (SELECT id FROM projects WHERE user_id=?)',[$uid]);
q('DELETE FROM projects WHERE user_id=?',[$uid]);
q('DELETE FROM entitlement_settings WHERE skey=?',[entitlement_grant_key($uid)]);
q('DELETE FROM subscriptions WHERE user_id=?',[$uid]);
q('DELETE FROM users WHERE id=?',[$uid]);
echo "\nALL ENTITLEMENT CASES PASSED\n";
