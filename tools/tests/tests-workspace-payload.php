<?php
// The editor payload. Every limit the UI shows must come from the same
// entitlement functions that enforce it, so this test compares what the data
// endpoint returns against those functions for each plan — a hardcoded number
// in the front end could not satisfy it.

define('ROOT', getenv('APP_ROOT') ?: '/var/www/noventix');
// The child re-runs this very file, wherever it lives.
define('SELF', __FILE__);
$db = getenv('PAYLOAD_DB') ?: '/tmp/nt-payload/db.sqlite';
define('DB_PATH', $db);
putenv('DB_DSN=sqlite:' . DB_PATH);
// The bootstrap rewrites $argv, so the child's arguments are captured first.
$cliMode = $argv[1] ?? '';
$cliUserId = (int)($argv[2] ?? 0);
$cliProjectId = (int)($argv[3] ?? 0);
require ROOT.'/src/app.php';

function ok(string $m): void { echo "  ok  $m\n"; }
function bad(string $m): never { fwrite(STDERR,"FAIL: $m\n"); exit(1); }
function same($got,$want,string $what): void { if ($got!==$want) bad("$what: got ".var_export($got,true).', expected '.var_export($want,true)); ok($what); }
function truthy($got,string $what): void { if (!$got) bad($what); ok($what); }

// ws_get() answers and exits, so each payload is read in its own process.
function payload(int $uid,int $pid,string $plan): array {
    $cmd=sprintf('PAYLOAD_DB=%s /usr/bin/php %s child %d %d %s 2>/dev/null',escapeshellarg(DB_PATH),escapeshellarg(SELF),$uid,$pid,$plan);
    $out=[]; exec($cmd,$out);
    $json=json_decode(trim(implode("\n",$out)),true);
    if (!is_array($json)) bad('payload was not valid JSON for '.$plan.': '.implode(' ',array_slice($out,0,3)));
    return $json;
}

if ($cliMode === 'child') {
    $_SESSION['uid']=$cliUserId;
    $_GET=['id'=>(string)$cliProjectId];
    ws_get('workspace/data');
}

foreach (['free','pro'] as $index=>$plan) {
    $phone='099930001'.str_pad((string)$index,2,'0',STR_PAD_LEFT);
    q('INSERT INTO users(name,phone) VALUES (?,?)',[$plan,$phone]);
    $uid=(int)db()->lastInsertId();
    q("INSERT INTO subscriptions(user_id,plan,status,starts_at,expires_at) VALUES (?,?,'active',?,?)",[$uid,$plan,gmdate('Y-m-d H:i:s',time()-60),gmdate('Y-m-d H:i:s',time()+86400)]);
    $pid=ws_create($uid,0,$plan.' project');
    $user=q('SELECT * FROM users WHERE id=?',[$uid])->fetch();
    $data=payload($uid,$pid,$plan);
    echo "$plan\n";
    same((int)$data['id'],$pid,'the payload is for the requested project');
    truthy(isset($data['files']['main.py']),'the file manifest is included');
    foreach (['plan','capabilities','budget','versions','terminal','usage','projects','plan_status'] as $key) truthy(array_key_exists($key,$data),"the payload carries $key");
    // The settings panel reads the project's identity from the payload: its
    // type, its entry file and the two dates its rows really hold.
    foreach (['project_type','entrypoint','created_at','updated_at'] as $key) truthy(array_key_exists($key,$data),"the payload carries $key");
    same($data['project_type'],'python','a plain project is a Python project');
    same($data['entrypoint'],'main.py','the entry file is the one the project opens on');
    truthy((string)$data['created_at']!=='','the creation date is read from the project row');
    truthy((string)$data['updated_at']!=='','the last edit date is read from the workspace row');
    // Limits are the entitlement values, not invented ones.
    $caps=entitlement_workspace_capabilities($user);
    same($data['capabilities'],$caps,'capabilities match the entitlement function');
    same((int)$data['projects']['limit'],(int)ws_limits($user)['projects'],'the project ceiling is the plan value');
    same($data['versions'],entitlement_versions_detail($user),'the version policy is the entitlement policy');
    same($data['terminal'],entitlement_terminal_detail($user),'the terminal policy is the entitlement policy');
    same((int)$data['usage']['storage']['limit'],(int)ws_limits($user)['storage'],'the storage ceiling is the plan value');
    same((int)$data['usage']['projects']['limit'],(int)ws_limits($user)['projects'],'the snapshot repeats the project ceiling');
    same((int)$data['usage']['run_budget']['limit'],(int)entitlement_run_budget($user,$uid)['limit'],'the five-hour allowance is the plan value');
    truthy(array_key_exists('remaining',$data['usage']['run_budget']),'the allowance reports what is left');
    truthy(isset($data['usage']['storage']['project_bytes']),'storage is broken down by source');
    truthy(array_key_exists('seconds',$data['usage']['processing']),'processing time is reported');
}

// A plan without terminal must not advertise one, and a plan with it must.
$free=q('SELECT * FROM users WHERE phone=?',['09993000100'])->fetch();
$pro=q('SELECT * FROM users WHERE phone=?',['09993000101'])->fetch();
same(entitlement_terminal_detail($free)['enabled'],false,'the free plan has no terminal');
same(entitlement_terminal_detail($pro)['enabled'],true,'the pro plan has a terminal');
same(entitlement_versions_detail($free)['enabled'],false,'the free plan keeps no version history');
same(entitlement_versions_detail($pro)['enabled'],true,'the pro plan keeps version history');

echo "\nALL PAYLOAD CASES PASSED\n";
