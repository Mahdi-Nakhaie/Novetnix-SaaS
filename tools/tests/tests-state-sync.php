<?php

// Concurrency behaviour of the workspace state layer. A stale write is refused
// by ws_owned/ws_fail/ws_conflict, which exit, so every case that expects a
// refusal runs in its own process and is judged by the JSON it printed.

define('ROOT', getenv('APP_ROOT') ?: '/var/www/noventix');
// The child re-runs this very file, wherever it lives.
define('SELF', __FILE__);
$db = getenv('STATE_DB') ?: '/tmp/nt-state-tests/db.sqlite';
define('STATE_DB_PATH', $db);
putenv('DB_DSN=sqlite:' . STATE_DB_PATH);
require ROOT.'/src/app.php';

function ok(string $m): void { echo "  ok  $m\n"; }
function bad(string $m): never { fwrite(STDERR,"FAIL: $m\n"); exit(1); }
function same($got,$want,string $what): void { if ($got!==$want) bad("$what: got ".var_export($got,true).', expected '.var_export($want,true)); ok($what); }
function tf(string $s): array { return ['kind'=>'file','data'=>base64_encode($s)]; }
function rev(int $pid): int { return (int)q('SELECT revision FROM project_workspaces WHERE project_id=?',[$pid])->fetchColumn(); }
function liveText(int $pid,string $name): string {
    $files=json_decode((string)q('SELECT files_json FROM project_workspaces WHERE project_id=?',[$pid])->fetchColumn(),true);
    return base64_decode($files[$name]['data'],true);
}
function manifest(int $uid,array $files): array {
    $l=ws_limits(ws_user_limits($uid));
    return ws_manifest($files,$l['file'],$l['project']);
}
function child(string $mode,int $uid,int $pid,int $revision,string $body=''): array {
    // The child shares the parent's database and the same file it is running.
    $cmd=sprintf('STATE_DB=%s /usr/bin/php %s %s %d %d %d %s 2>/dev/null',escapeshellarg(STATE_DB_PATH),escapeshellarg(SELF),$mode,$uid,$pid,$revision,escapeshellarg($body));
    $out=[]; exec($cmd,$out);
    return json_decode(trim(implode("\n",$out)),true) ?? [];
}

// Child mode: one write attempt with the revision the caller holds.
if (($argv[1] ?? '') !== '') {
    $mode=$argv[1]; $uid=(int)$argv[2]; $pid=(int)$argv[3]; $revision=(int)$argv[4]; $body=$argv[5] ?? '';
    if ($mode==='save') ws_save($uid,$pid,$revision,manifest($uid,['main.py'=>tf($body)]));
    elseif ($mode==='op') ws_op($uid,$pid,$revision,'file','','extra.py','','');
    echo json_encode(['ok'=>true,'revision'=>rev($pid)]);
    exit(0);
}

q('INSERT INTO users(name,phone) VALUES (?,?)',['state','09992000001']);
$uid=(int)db()->lastInsertId();
q("INSERT INTO subscriptions(user_id,plan,status,starts_at,expires_at) VALUES (?,?,'active',?,?)",[$uid,'gold',gmdate('Y-m-d H:i:s',time()-60),gmdate('Y-m-d H:i:s',time()+86400)]);
$pid=ws_create($uid,0,'state');

echo "two tabs open at the same revision\n";
$tabA=rev($pid); $tabB=$tabA;

echo "tab A saves first\n";
ws_save($uid,$pid,$tabA,manifest($uid,['main.py'=>tf("print('A')\n")]));
$afterA=rev($pid);
same($afterA,$tabA+1,'the save advanced exactly one revision');
same(liveText($pid,'main.py'),"print('A')\n",'tab A content is what the server holds');

echo "tab B writes with its stale revision\n";
$reply=child('save',$uid,$pid,$tabB,"print('B')\n");
same($reply['conflict'] ?? null,true,'the refusal is marked as a version conflict');
same($reply['revision'] ?? null,$afterA,'the refusal names the revision the server holds');
same(isset($reply['error']),true,'the refusal carries the backend message');

echo "the refusal left tab A's content untouched\n";
same(liveText($pid,'main.py'),"print('A')\n",'older data never overwrote the newer write');
same(rev($pid),$afterA,'a refused write does not advance the revision');

echo "tab B reloads, then saves successfully\n";
$reload=rev($pid);
ws_save($uid,$pid,$reload,manifest($uid,['main.py'=>tf("print('B2')\n")]));
same(rev($pid),$reload+1,'after reload the save is accepted');
same(liveText($pid,'main.py'),"print('B2')\n",'tab B content is now live');

echo "a replayed stale write cannot double-apply\n";
$replay=child('save',$uid,$pid,$reload,"print('B2')\n");
same($replay['conflict'] ?? null,true,'the replayed stale write is refused');
same(liveText($pid,'main.py'),"print('B2')\n",'the replay changed nothing');
same(rev($pid),$reload+1,'the replay did not advance the revision');

echo "a structure change with a stale revision is refused too\n";
$before=rev($pid);
$op=child('op',$uid,$pid,$before-1);
same($op['conflict'] ?? null,true,'the stale file operation is refused as a conflict');
same(rev($pid),$before,'the refused operation left the revision as it was');
same(isset(json_decode((string)q('SELECT files_json FROM project_workspaces WHERE project_id=?',[$pid])->fetchColumn(),true)['extra.py']),false,'the refused operation created nothing');

echo "\nALL STATE CASES PASSED\n";
