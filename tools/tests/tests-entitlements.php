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
foreach (['free','pro'] as $plan) {
    $m=entitlement_workspace_matrix($plan);
    if (count($m)<20) t_bad("$plan matrix is incomplete");
}
t_ok('both plans carry the full capability matrix');
t_eq(array_keys(PLANS),['free','pro'],'only free and pro are sold');
t_eq(entitlement_level('none'),0,'none is the lowest level');
t_eq(entitlement_level('full'),3,'full is the highest level');
t_eq(PLANS['free']['price'],0,'free price is zero');
t_eq(PLANS['pro']['price'],8990000,'pro price is 8,990,000 toman');
t_eq(array_is_list(PLANS['free']['features']),true,'free feature card list is a plain list, not the levels map');
t_eq(array_is_list(PLANS['pro']['features']),true,'pro feature card list is a plain list, not the levels map');

echo "\ncapabilities match the published table\n";
t_set_plan($uid,'free');
t_eq(entitlement_feature($user,'execution'),'full','free executes in full, per the plan table');
t_eq(entitlement_has($user,'multi_file','limited'),true,'free has limited multi-file');
t_eq(entitlement_has($user,'terminal','limited'),false,'free has no terminal');
t_eq(entitlement_has($user,'project_priority','full'),false,'free has no full priority');
t_eq(entitlement_has($user,'project_priority','limited'),true,'free has limited priority');
t_eq(entitlement_has($user,'project_history'),false,'free has no version history');
t_eq(entitlement_has($user,'project_restore'),false,'free cannot restore versions');
t_set_plan($uid,'pro');
t_eq(entitlement_feature($user,'execution'),'full','pro executes in full');
t_eq(entitlement_has($user,'terminal','full'),true,'pro has a full terminal');
t_eq(entitlement_has($user,'project_priority'),true,'pro has project priority');
t_eq(entitlement_has($user,'project_restore'),true,'pro restores versions');
t_eq(entitlement_has($user,'concurrency','full'),true,'pro has full concurrency');

echo "\nquotas come from the plan only\n";
foreach (['free'=>3,'pro'=>50] as $plan=>$projects) {
    t_set_plan($uid,$plan);
    t_eq(entitlement_quota($plan,'projects'),$projects,"$plan project ceiling");
}
t_set_plan($uid,'free');
$free=ws_limits($user);
t_eq($free['file'],10*1048576,'free file ceiling is 10 MB');
t_eq($free['run_history'],60,'free history ceiling from the plan');

echo "\nfive-hour run allowance\n";
t_set_plan($uid,'pro');
$project=ws_create($uid,0,'allowance-'.uniqid(),null);
$before=entitlement_run_budget($user,$uid);
t_eq($before['limit'],2000,'pro allows 2000 runs per five hours');
t_eq($before['used'],0,'no run yet');
for ($i=0;$i<3;$i++) {
    q('INSERT INTO workspace_runs(project_id,request_key,revision,entrypoint,snapshot_json,state) VALUES (?,?,?,?,?,?)',[$project,bin2hex(random_bytes(16)),1,'main.py','{}','program_error']);
}
$after=entitlement_run_budget($user,$uid);
t_eq($after['used'],3,'three runs counted');
t_eq($after['remaining'],1997,'remaining allowance follows the count');
// Age one run outside the window: it must stop counting.
q('UPDATE workspace_runs SET created_at=? WHERE project_id=? AND id=(SELECT id FROM (SELECT id FROM workspace_runs WHERE project_id=? ORDER BY id LIMIT 1) x)',[gmdate('Y-m-d H:i:s',time()-WORKSPACE_WINDOW_SECONDS-60),$project,$project]);
t_eq(entitlement_run_budget($user,$uid)['used'],2,'runs older than five hours drop out of the window');

echo "\ntemporary grants raise, never lower, the plan\n";
// With only two plans, a grant can raise free to pro but never lower it, and
// the subscription row still reads as free.
t_set_plan($uid,'free');
entitlement_grant_set($uid,'pro',gmdate('Y-m-d H:i:s',time()+3600));
$current=entitlement_current($user);
t_eq($current['plan'],'pro','grant raises free to pro');
t_eq($current['subscription'],'free','subscription is still free');
q('UPDATE entitlement_settings SET svalue=? WHERE skey=?',['pro|'.gmdate('Y-m-d H:i:s',time()-60),entitlement_grant_key($uid)]);
// A new HTTP request starts a fresh process, so the per-request cache is reset
// the same way here rather than the test relying on a stale value.
$GLOBALS['entitlement_grant_generation']=($GLOBALS['entitlement_grant_generation'] ?? 0)+1;
t_eq(entitlement_current($user)['plan'],'free','an expired grant no longer applies');
entitlement_grant_clear($uid);
t_eq(entitlement_grant($user),null,'clearing the grant removes it');

echo "\nproject ceiling is enforced, not cosmetic\n";
// Start with no project so the ceiling is measured from zero.
q('DELETE FROM workspace_runs WHERE project_id IN (SELECT id FROM projects WHERE user_id=?)',[$uid]);
q('DELETE FROM project_workspaces WHERE project_id IN (SELECT id FROM projects WHERE user_id=?)',[$uid]);
q('DELETE FROM projects WHERE user_id=?',[$uid]);
t_set_plan($uid,'free');
// Free carries three active projects; the fourth is the one the ceiling refuses.
for ($i=1;$i<=3;$i++) ws_create($uid,0,'free-'.$i.'-'.uniqid(),null);
try { ws_create($uid,0,'fourth-'.uniqid(),null); t_bad('free created a fourth project'); }
catch (InvalidArgumentException $e) { if (!str_contains($e->getMessage(),'سقف پروژه')) t_bad($e->getMessage()); t_ok('free is refused a fourth project with the plan message'); }
entitlement_grant_set($uid,'pro',gmdate('Y-m-d H:i:s',time()+3600));
try { ws_create($uid,0,'fourth-'.uniqid(),null); t_ok('a temporary pro grant lets the same account create it'); }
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
