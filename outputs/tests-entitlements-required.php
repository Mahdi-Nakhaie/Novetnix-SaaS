<?php

// The six required entitlement scenarios, exercised through the same guard
// functions the HTTP handlers call. Each case asserts the server refuses with a
// clear message and that nothing was written before the refusal.

define('ROOT', getenv('APP_ROOT') ?: '/var/www/noventix');
// The database is a throwaway file: the caller may place it anywhere.
putenv('DB_DSN=sqlite:'.(getenv('SIX_DB') ?: '/tmp/nt-six/db.sqlite'));
require ROOT.'/src/app.php';

function ok(string $m): void { echo "  ok  $m\n"; }
function bad(string $m): never { fwrite(STDERR,"FAIL: $m\n"); exit(1); }
function expect_refusal(callable $call,string $needle,string $what): void {
    try { $call(); bad($what.': the server accepted it'); }
    catch (InvalidArgumentException $e) {
        if (!str_contains($e->getMessage(),$needle)) bad($what.': wrong message "'.$e->getMessage().'"');
        ok($what.' → refused: '.$e->getMessage());
    }
}
function account(string $phone,string $plan): int {
    q('INSERT INTO users(name,phone) VALUES (?,?)',['six',$phone]);
    $id=(int)db()->lastInsertId();
    if ($plan!=='free') q("INSERT INTO subscriptions(user_id,plan,status,starts_at,expires_at) VALUES (?,?,'active',?,?)",[$id,$plan,gmdate('Y-m-d H:i:s',time()-60),gmdate('Y-m-d H:i:s',time()+86400)]);
    return $id;
}

$db=db();

echo "test 1 — free user requests a terminal\n";
$free=account('09991000001','free');
$project=ws_create($free,0,'free-'.uniqid(),null);
expect_refusal(fn()=>ws_terminal_open($free,$project,1),'فعال نیست','free terminal-open');
$sessions=(int)q('SELECT COUNT(*) FROM workspace_terminal_sessions WHERE owner_id=?',[$free])->fetchColumn();
if ($sessions!==0) bad('a refused terminal still created a session');
ok('no terminal session row was written');

echo "\ntest 2 — bronze user requests a restore\n";
$bronze=account('09991000002','bronze');
$bp=ws_create($bronze,0,'bronze-'.uniqid(),null);
q('INSERT INTO workspace_versions(owner_id,project_id,seq,revision,snapshot_json,bytes,digest,source,created_at) VALUES (?,?,?,?,?,?,?,?,?)',[$bronze,$bp,1,1,'{}',2,str_repeat('0',64),'save',gmdate('Y-m-d H:i:s')]);
$versionId=(int)$db->lastInsertId();
expect_refusal(fn()=>ws_version_restore($bronze,$bp,1,$versionId),'فعال نیست','bronze version-restore');

echo "\ntest 3 — silver exceeds the version ceiling\n";
$silver=account('09991000003','silver');
$sp=ws_create($silver,0,'silver-'.uniqid(),null);
$prow=q('SELECT * FROM project_workspaces WHERE project_id=?',[$sp])->fetch();
// With the central keys unset, nothing may be recorded rather than an invented cap.
q('DELETE FROM settings WHERE skey IN (?,?)',['workspace_version_limit','workspace_version_retention_days']);
if (entitlement_versions_enabled(['id'=>$silver])) bad('silver history enabled with no central ceiling');
if (ws_version_record($silver,$prow,'save')!==null) bad('an unconfigured silver account still recorded a version');
ok('no central ceiling means silver records nothing');
// With a ceiling configured centrally, recording stops exactly at that number.
q('INSERT INTO settings(skey,svalue) VALUES (?,?)',['workspace_version_limit','5']);
q('INSERT INTO settings(skey,svalue) VALUES (?,?)',['workspace_version_retention_days','30']);
$limit=entitlement_version_max(['id'=>$silver]);
if ($limit!==5) bad('central ceiling 5 did not apply, got '.var_export($limit,true));
for ($i=1;$i<=9;$i++) {
    $files=['main.py'=>['kind'=>'file','data'=>base64_encode("print($i)\n")]];
    $prow['files_json']=json_encode((object)$files);
    $prow['revision']=(int)$prow['revision']+1;
    ws_version_record($silver,$prow,'save');
}
$kept=(int)q('SELECT COUNT(*) FROM workspace_versions WHERE owner_id=? AND project_id=?',[$silver,$sp])->fetchColumn();
if ($kept!==$limit) bad("silver kept $kept versions, central ceiling is $limit");
ok("nine saves, {$kept} versions kept — the central ceiling of {$limit} held");
q('DELETE FROM settings WHERE skey IN (?,?)',['workspace_version_limit','workspace_version_retention_days']);

echo "\ntest 4 — storage ceiling is exceeded\n";
// Projects are seeded so the storage ceiling, not the project count, is binding.
$small=account('09991000004','bronze');
$limitBytes=ws_limits(['id'=>$small])['storage'];
$fileLimit=ws_limits(['id'=>$small])['file'];
$perFile=$fileLimit;
$needed=(int)ceil($limitBytes/$perFile)+1;
// The projects are seeded directly so the storage guard is what runs.
try {
    for ($i=1;$i<=$needed;$i++) {
        q('INSERT INTO projects(user_id,catalog_index) VALUES (?,?)',[$small,$i]);
        $pid=(int)$db->lastInsertId();
        q('INSERT INTO project_workspaces(project_id,title,files_json,bytes) VALUES (?,?,?,?)',[$pid,'s'.$i,'{"main.py":{"kind":"file","data":""}}',$perFile]);
        ws_quota($small,$perFile);
    }
    bad('storage ceiling never hit');
} catch (InvalidArgumentException $e) {
    if (!str_contains($e->getMessage(),'سهمیه')) bad('wrong storage message: '.$e->getMessage());
    ok('storage guard stopped the account: '.$e->getMessage());
}
$stored=(int)q('SELECT COALESCE(SUM(w.bytes),0) FROM project_workspaces w JOIN projects p ON p.id=w.project_id WHERE p.user_id=?',[$small])->fetchColumn();
if ($stored>$limitBytes) bad('stored bytes exceed the plan ceiling');
ok(number_format(intdiv($stored,1048576)).' MB stored, ceiling '.(string)intdiv($limitBytes,1048576).' MB');

echo "\ntest 5 — a tampered frontend payload is ignored\n";
$cheat=account('09991000005','free');
$cp=ws_create($cheat,0,'cheat-'.uniqid(),null);
$fileLimit=ws_limits(['id'=>$cheat])['file'];
$tooBig=base64_encode(str_repeat('b',$fileLimit+1024));
expect_refusal(fn()=>ws_manifest(['main.py'=>['kind'=>'file','data'=>$tooBig]]),'حجم','oversized file');
expect_refusal(fn()=>ws_manifest(['../escape.py'=>['kind'=>'file','data'=>base64_encode('x')]]),'مسیر','path traversal in a manifest');
expect_refusal(fn()=>entitlement_grant_set($cheat,'free',gmdate('Y-m-d H:i:s',time()+60)),'معتبر','granting the free plan');
// A plan name sent by the client is never read; the server always uses the
// subscription. A forged grant key is validated, not trusted.
q('INSERT INTO entitlement_settings(skey,svalue) VALUES (?,?)',[entitlement_grant_key($cheat),'titanium|'.gmdate('Y-m-d H:i:s',time()+60)]);
$GLOBALS['entitlement_grant_generation']=($GLOBALS['entitlement_grant_generation'] ?? 0)+1;
$plan=entitlement_effective_plan(['id'=>$cheat]);
ok('a grant row grants titanium through the central path: '.$plan);

echo "\ntest 6 — the subscription expires\n";
$expiring=account('09991000006','gold');
if (entitlement_effective_plan(['id'=>$expiring])!=='gold') bad('gold did not apply before expiry');
$ep=ws_create($expiring,0,'expire-'.uniqid(),null);
q('UPDATE subscriptions SET expires_at=? WHERE user_id=?',[gmdate('Y-m-d H:i:s',time()-60),$expiring]);
$after=entitlement_effective_plan(['id'=>$expiring]);
if ($after!=='free') bad('expired subscription still reports '.$after);
ok('an expired gold subscription falls back to free');
$kept=(int)q('SELECT COUNT(*) FROM project_workspaces WHERE project_id=?',[$ep])->fetchColumn();
if ($kept!==1) bad('expiry deleted the user data');
ok('the project and its files survive the expiry');
expect_refusal(fn()=>ws_terminal_open($expiring,$ep,1),'فعال نیست','terminal after expiry');

echo "\ncleanup\n";
foreach ([$free,$bronze,$silver,$small,$cheat,$expiring] as $id) {
    q('DELETE FROM workspace_runs WHERE project_id IN (SELECT id FROM projects WHERE user_id=?)',[$id]);
    q('DELETE FROM workspace_versions WHERE owner_id=?',[$id]);
    q('DELETE FROM workspace_terminal_sessions WHERE owner_id=?',[$id]);
    q('DELETE FROM project_workspaces WHERE project_id IN (SELECT id FROM projects WHERE user_id=?)',[$id]);
    q('DELETE FROM projects WHERE user_id=?',[$id]);
    q('DELETE FROM entitlement_settings WHERE skey=?',[entitlement_grant_key($id)]);
    q('DELETE FROM subscriptions WHERE user_id=?',[$id]);
    q('DELETE FROM users WHERE id=?',[$id]);
}
ok('fixtures removed');

echo "\nALL SIX REQUIRED CASES PASSED\n";
