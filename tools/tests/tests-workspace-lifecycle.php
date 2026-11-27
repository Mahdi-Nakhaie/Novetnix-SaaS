<?php
declare(strict_types=1);

/* T04.1 acceptance: a personal project moves through one explicit lifecycle —
 * active, recycle bin, active again, or erased for good — and every step is
 * owned by its account, counted against the plan and refused when the state it
 * starts from does not hold. The suite drives the same handlers the HTTP layer
 * calls, so the checks sit on the server's own rules rather than on a page.
 */

define('ROOT', getenv('APP_ROOT') ?: '/var/www/noventix');
$lifecycleDb=getenv('LIFECYCLE_DB') ?: '/tmp/nv-lifecycle/db.sqlite';
// The suite seeds its own accounts and projects, so a leftover database from a
// previous run would collide on the fixed phone numbers. Starting clean keeps a
// second run identical to the first.
if (is_file($lifecycleDb)) unlink($lifecycleDb);
@mkdir(dirname($lifecycleDb),0755,true);
putenv('DB_DSN=sqlite:'.$lifecycleDb);
require ROOT.'/src/app.php';
require ROOT.'/src/views.php';
require ROOT.'/src/workspace_views.php';

$pass=0; $fail=0;
function ok(bool $condition,string $label): void {
    global $pass,$fail;
    if ($condition) { $pass++; echo "  ok  $label\n"; }
    else { $fail++; echo "  FAIL $label\n"; }
}
function account(string $phone,string $plan='pro'): int {
    q('INSERT INTO users(name,phone) VALUES (?,?)',['lifecycle',$phone]);
    $id=(int)db()->lastInsertId();
    if ($plan!=='free') q("INSERT INTO subscriptions(user_id,plan,status,starts_at,expires_at) VALUES (?,?,'active',?,?)",[$id,$plan,gmdate('Y-m-d H:i:s',time()-60),gmdate('Y-m-d H:i:s',time()+86400)]);
    return $id;
}
function starter(): array { return ['main.py'=>['kind'=>'file','data'=>base64_encode("print('hi')\n")]]; }
function ws_row(int $projectId): array|false { return q('SELECT * FROM project_workspaces WHERE project_id=?',[$projectId])->fetch(); }
function activeCount(int $userId): int {
    return (int)q('SELECT COUNT(*) FROM project_workspaces w JOIN projects p ON p.id=w.project_id WHERE p.user_id=? AND w.deleted_at IS NULL',[$userId])->fetchColumn();
}
function count_rows(string $table,string $column,int|string $value): int {
    return (int)q('SELECT COUNT(*) FROM '.$table.' WHERE '.$column.'=?',[$value])->fetchColumn();
}
// Timestamps have second granularity, so a row is backdated first: a bump the
// transition is supposed to make then shows even inside the same second.
function backdate(int $projectId): void {
    q("UPDATE project_workspaces SET updated_at='2020-01-01 00:00:00' WHERE project_id=?",[$projectId]);
}
function bumped(int $projectId): bool {
    return (string)q('SELECT updated_at FROM project_workspaces WHERE project_id=?',[$projectId])->fetchColumn()!=='2020-01-01 00:00:00';
}
function revision(int $projectId): int {
    return (int)q('SELECT revision FROM project_workspaces WHERE project_id=?',[$projectId])->fetchColumn();
}
// Every probe is its own process: a refusal ends the request with exit, the way
// it does under the web server, so one refusal cannot leak into the next check.
function probe_script(int $userId,string $path,array $post,bool $csrf=true): string {
    // The child must open the same database as the parent; without an explicit
    // LIFECYCLE_DB that is the suite's default path, not an empty DSN.
    $db=(string)(getenv('LIFECYCLE_DB') ?: '/tmp/nv-lifecycle/db.sqlite');
    return "<?php\nputenv(".var_export('DB_DSN=sqlite:'.$db,true).");\n"
        ."\$_SERVER['REQUEST_METHOD']='POST';\n\$_SERVER['REQUEST_URI']='/".$path."';\n"
        ."require ".var_export(ROOT.'/src/app.php',true).";\n"
        ."\$_SESSION['uid']=".$userId.";\n"
        // A browser POST is text only, and the handlers reject anything else.
        ."\$_POST=array_map('strval',".var_export($post,true).");\n"
        .($csrf ? "\$_POST['csrf']=csrf();\n" : '')
        ."handle_post(".var_export($path,true).");\n";
}
function probe(int $userId,string $path,array $post,bool $csrf=true): array {
    $file=tempnam(sys_get_temp_dir(),'nvlife'); $err=$file.'.err';
    file_put_contents($file,probe_script($userId,$path,$post,$csrf));
    exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg($file).' 2>'.escapeshellarg($err),$out);
    $raw=implode("\n",$out); $stderr=trim((string)@file_get_contents($err));
    unlink($file); @unlink($err);
    $json=json_decode($raw,true);
    return ['raw'=>$raw,'json'=>is_array($json)?$json:null,'err'=>$stderr];
}
// Two requests started before either is waited on: the closest a single host
// can get to a genuine race. A child that cannot reach the database answers
// nothing, so the strict "exactly one won" check runs only when both answered;
// the hard invariant is checked either way.
function race(array $requests): array {
    $procs=[]; $files=[];
    foreach ($requests as [$userId,$path,$post]) {
        $file=tempnam(sys_get_temp_dir(),'nvrace'); $out=$file.'.out';
        file_put_contents($file,probe_script($userId,$path,$post));
        $procs[]=proc_open([PHP_BINARY,$file],['1'=>['file',$out,'w'],'2'=>['file',$out.'.err','w']],$pipes);
        $files[]=[$file,$out,$out.'.err'];
    }
    foreach ($procs as $proc) if (is_resource($proc)) proc_close($proc);
    $answers=[];
    foreach ($files as [$file,$out,$err]) {
        $raw=trim((string)@file_get_contents($out));
        @unlink($file); @unlink($out); @unlink($err);
        $json=json_decode($raw,true);
        $answers[]=is_array($json)?$json:null;
    }
    return $answers;
}

echo "creation — one project row and one workspace, or nothing\n";
$owner=account('09997000001');
$first=ws_create($owner,0,'  پروژهٔ   من  ',100,starter());
$created=ws_row($first);
ok($first>0 && $created!==false,'a personal project is created with its workspace');
ok($created && $created['title']==='پروژهٔ من','the stored name is trimmed and collapsed like a rename');
$again=ws_create($owner,0,'نام دیگر',100,starter());
ok($again===$first && count_rows('projects','user_id',$owner)===1,'saving the same catalogue project twice returns one project');
$free=account('09997000002','free');
foreach ([100,101,102] as $index) ws_create($free,0,'پروژه '.$index,$index,starter());
$refused=false;
try { ws_create($free,0,'پروژه چهارم',103,starter()); } catch (WsProjectLimit $e) { $refused=true; }
ok($refused && activeCount($free)===3 && count_rows('projects','user_id',$free)===3,'a refused fourth project leaves no row behind');

echo "rename — the title changes, nothing else does\n";
$rename=account('09997000003');
$renamed=ws_create($rename,0,'نام اولیه',110,starter());
$before=ws_row($renamed); backdate($renamed);
$r=probe($rename,'workspace/rename',['id'=>$renamed,'revision'=>$before['revision'],'title'=>'  نامِ    تازه  ']);
$after=ws_row($renamed);
ok($r['json']===null && $r['err']==='','a rename answers with a redirect, not a JSON body');
ok($after['title']==='نامِ تازه','the name is trimmed and its whitespace collapsed');
ok((int)$after['revision']===(int)$before['revision']+1 && bumped($renamed),'the revision and the timestamp move with the name');
ok($after['files_json']===$before['files_json'] && (int)$after['bytes']===(int)$before['bytes'],'files and size are untouched by a rename');
foreach (['' => 'an empty name is refused',str_repeat('ب',181) => 'a name longer than 180 characters is refused'] as $title=>$label) {
    $bad=probe($rename,'workspace/rename',['id'=>$renamed,'revision'=>revision($renamed),'title'=>$title]);
    ok($bad['json']===null && ws_row($renamed)['title']==='نامِ تازه',$label);
}
$stale=probe($rename,'workspace/rename',['id'=>$renamed,'revision'=>1,'title'=>'نام رقابتی']);
ok($stale['json']===null && ws_row($renamed)['title']==='نامِ تازه','a stale revision cannot overwrite a newer name');
$stranger=account('09997000004');
$foreign=ws_create($stranger,0,'پروژهٔ دیگری',111,starter());
$intruder=probe($rename,'workspace/rename',['id'=>$foreign,'revision'=>revision($foreign),'title'=>'دزدیده']);
ok($intruder['json']===null && ws_row($foreign)['title']==='پروژهٔ دیگری',"another account cannot rename someone else's project");
$unknown=probe($rename,'workspace/rename',['id'=>$renamed,'revision'=>revision($renamed),'title'=>'نام','owner'=>1]);
ok($unknown['json']===null && ws_row($renamed)['title']==='نامِ تازه','an unexpected field refuses the whole request');
$noToken=probe($rename,'workspace/rename',['id'=>$renamed,'revision'=>revision($renamed),'title'=>'بدون توکن'],false);
ok($noToken['json']===null && ws_row($renamed)['title']==='نامِ تازه','a request without a CSRF token never reaches the rename');

echo "archive — the project leaves the active set and keeps everything\n";
$arch=account('09997000005');
$archived=ws_create($arch,0,'پروژهٔ بایگانی',120,starter());
$originalFiles=ws_row($archived)['files_json'];
q("INSERT INTO workspace_runs(project_id,request_key,revision,entrypoint,snapshot_json,state) VALUES (?,?,?,?,?,'succeeded')",[$archived,'k1',1,'main.py','{}']);
q("INSERT INTO workspace_versions(project_id,owner_id,seq,revision,snapshot_json,bytes,digest,source) VALUES (?,?,?,?,?,?,?, 'save')",[$archived,$arch,1,1,'{}',2,str_repeat('a',64)]);
backdate($archived);
$live=probe($arch,'workspace/delete',['id'=>$archived,'revision'=>revision($archived)]);
$row=ws_row($archived);
ok(($live['json']['saved'] ?? null)===true && $row['deleted_at']!==null,'archiving moves the project to the recycle bin');
ok(bumped($archived) && count_rows('workspace_runs','project_id',$archived)===1,'archiving keeps the runs and touches the timestamp');
ok(count_rows('workspace_versions','project_id',$archived)===1,'archiving keeps the version history');
ok(activeCount($arch)===0,'an archived project no longer counts as active');
$twice=probe($arch,'workspace/delete',['id'=>$archived,'revision'=>revision($archived)]);
ok(($twice['json']['saved'] ?? null)===true && ws_row($archived)['deleted_at']===$row['deleted_at'],'a repeated archive request is a no-op');

echo "restore — the same project comes back, within the plan's ceiling\n";
backdate($archived);
$t=probe($arch,'workspace/restore',['id'=>$archived,'revision'=>revision($archived)]);
$back=ws_row($archived);
ok(($t['json']['saved'] ?? null)===true && $back['deleted_at']===null,'an archived project can be restored by its owner');
ok($back['files_json']===$originalFiles && bumped($archived),'a restored project keeps its files and gets its timestamp');
ok(count_rows('workspace_runs','project_id',$archived)===1,'a restored project keeps its execution history');
$t2=probe($arch,'workspace/restore',['id'=>$archived,'revision'=>revision($archived)]);
$beforeSecondRestore=revision($archived);
$t3=probe($arch,'workspace/restore',['id'=>$archived,'revision'=>$beforeSecondRestore]);
ok(($t3['json']['saved'] ?? null)===true && revision($archived)===$beforeSecondRestore,'restoring an active project changes nothing');
$full=account('09997000006','free');
$fullIds=[];
foreach ([130,131,132] as $index) $fullIds[]=ws_create($full,0,'پروژه '.$index,$index,starter());
probe($full,'workspace/delete',['id'=>$fullIds[2],'revision'=>revision($fullIds[2])]);
ws_create($full,0,'پروژه 133',133,starter());
$quota=probe($full,'workspace/restore',['id'=>$fullIds[2],'revision'=>revision($fullIds[2])]);
ok(activeCount($full)===3 && ($quota['json']['code'] ?? null)==='project_limit','restoring into a full plan is refused with the plan-limit code');
ok(($quota['json']['limit'] ?? null)===3 && ($quota['json']['active'] ?? null)===3,'the refusal reports the limit and the active count');
ok(($quota['json']['upgrade'] ?? null)==='پرو','the refusal names the plan that lifts the ceiling');
ok(ws_row($fullIds[2])['deleted_at']!==null && activeCount($full)===3,'the refused restore leaves the project in the recycle bin');
probe($full,'workspace/delete',['id'=>$fullIds[0],'revision'=>revision($fullIds[0])]);
$freed=probe($full,'workspace/restore',['id'=>$fullIds[2],'revision'=>revision($fullIds[2])]);
ok(($freed['json']['saved'] ?? null)===true && activeCount($full)===3,'a freed slot lets the same project return');

echo "race — two restores cannot share one slot\n";
$racers=account('09997000007','free');
$raceIds=[];
foreach ([140,141,142] as $index) $raceIds[]=ws_create($racers,0,'پروژه '.$index,$index,starter());
probe($racers,'workspace/delete',['id'=>$raceIds[2],'revision'=>revision($raceIds[2])]);
$raceIds[]=ws_create($racers,0,'پروژه 143',143,starter());
probe($racers,'workspace/delete',['id'=>$raceIds[0],'revision'=>revision($raceIds[0])]);
ok(activeCount($racers)===2,'the racers start with two active projects and two slots in use');
$answers=race([[$racers,'workspace/restore',['id'=>$raceIds[2],'revision'=>revision($raceIds[2])]],
               [$racers,'workspace/restore',['id'=>$raceIds[0],'revision'=>revision($raceIds[0])]]]);
$answered=count(array_filter($answers,'is_array'));
$saved=count(array_filter($answers,static fn($answer): bool=>is_array($answer) && ($answer['saved'] ?? false)===true));
ok(activeCount($racers)<=3,'two simultaneous restores never exceed the plan ceiling');
ok($answered<2 || $saved===1,'only one of the two simultaneous restores takes the last slot');

echo "erase — only from the recycle bin, and every dependent row goes with it\n";
$templatesBefore=count_rows('workspace_templates','status','published');
$erase=account('09997000008');
$doomed=ws_create($erase,0,'پروژهٔ حذفی',150,starter());
$keep=ws_create($erase,0,'پروژهٔ ماندنی',151,starter());
q("INSERT INTO workspace_runs(project_id,request_key,revision,entrypoint,snapshot_json,state) VALUES (?,?,?,?,?,'succeeded')",[$doomed,'e1',1,'main.py','{}']);
$doomRun=(int)db()->lastInsertId();
q('INSERT INTO project_completions(user_id,learning_key,project_id,run_id,revision,snapshot_hash,assessment_version,xp) VALUES (?,?,?,?,?,?,?,?)',[$erase,'doomed-key',$doomed,$doomRun,1,str_repeat('b',64),'v1',40]);
q("INSERT INTO workspace_runs(project_id,request_key,revision,entrypoint,snapshot_json,state) VALUES (?,?,?,?,?,'succeeded')",[$foreign,'f1',1,'main.py','{}']);
$foreignRun=(int)db()->lastInsertId();
q('INSERT INTO project_completions(user_id,learning_key,project_id,run_id,revision,snapshot_hash,assessment_version,xp) VALUES (?,?,?,?,?,?,?,?)',[$stranger,'kept-key',$foreign,$foreignRun,1,str_repeat('d',64),'v1',30]);
q("INSERT INTO workspace_versions(project_id,owner_id,seq,revision,snapshot_json,bytes,digest,source) VALUES (?,?,?,?,?,?,?, 'save')",[$doomed,$erase,1,1,'{}',2,str_repeat('c',64)]);
q("INSERT INTO workspace_terminal_sessions(id,project_id,owner_id,revision,created_at) VALUES (?,?,?,?,?)",[bin2hex(random_bytes(16)),$doomed,$erase,1,gmdate('Y-m-d H:i:s')]);
q("INSERT INTO workspace_dataset_imports(id,project_id,owner,dataset_id,revision,fingerprint,state,files_json,metadata_json,bytes,completed_files,created,error) VALUES (?,?,?,?,?,?,'succeeded',?,?,?,1,?,NULL)",[bin2hex(random_bytes(16)),$doomed,$erase,'ds','rev','fp','[]','{}',10,time()]);
probe($erase,'workspace/purge',['id'=>$doomed,'revision'=>revision($doomed),'confirm'=>'delete']);
ok(ws_row($doomed)!==false,'an active project cannot be erased straight from the list');
probe($erase,'workspace/purge',['id'=>$doomed,'revision'=>revision($doomed)]);
ok(ws_row($doomed)!==false,'erasing without an explicit confirmation is refused');
probe($stranger,'workspace/purge',['id'=>$doomed,'revision'=>revision($doomed),'confirm'=>'delete']);
ok(ws_row($doomed)!==false,"another account cannot erase someone else's project");
probe($erase,'workspace/delete',['id'=>$doomed,'revision'=>revision($doomed)]);
q("INSERT INTO workspace_runs(project_id,request_key,revision,entrypoint,snapshot_json,state) VALUES (?,?,?,?,?,'running')",[$doomed,'e2',1,'main.py','{}']);
probe($erase,'workspace/purge',['id'=>$doomed,'revision'=>revision($doomed),'confirm'=>'delete']);
ok(ws_row($doomed)!==false,'a project with a running execution is not erased');
q("DELETE FROM workspace_runs WHERE project_id=? AND state='running'",[$doomed]);
$purged=probe($erase,'workspace/purge',['id'=>$doomed,'revision'=>revision($doomed),'confirm'=>'delete']);
ok($purged['json']===null && $purged['err']==='' && ws_row($doomed)===false,'the owner erases a recycled project for good');
foreach (['workspace_runs','workspace_versions','workspace_terminal_sessions','workspace_dataset_imports','project_completions'] as $table) {
    ok(count_rows($table,'project_id',$doomed)===0,'no '.$table.' row is left behind');
}
ok(count_rows('projects','id',$doomed)===0,'the project row itself is gone');
ok(ws_row($keep)!==false,'the account holds its other project unchanged');
ok(ws_row($foreign)!==false && count_rows('project_completions','user_id',$stranger)===1,"another account's project and its completion survive");
ok(count_rows('workspace_templates','status','published')===$templatesBefore,'shared templates are never part of a project deletion');
$purgeTwice=probe($erase,'workspace/purge',['id'=>$doomed,'revision'=>1,'confirm'=>'delete']);
ok($purgeTwice['json']===null && $purgeTwice['err']==='' && ws_row($doomed)===false,'erasing an already-erased project is answered predictably');

echo "page — the lifecycle controls are rendered for the owner\n";
$viewerRow=q('SELECT * FROM users WHERE id=?',[$erase])->fetch();
ob_start(); ws_index($viewerRow); $html=(string)ob_get_clean();
ok(str_contains($html,'action="/workspace/rename"') && str_contains($html,'name="title"'),'each active project offers a rename form');
// Renaming moved into a dialog (commit 2e9c06e), but it is still a native form
// that posts to the server, so the card needs no script to stay usable.
ok(str_contains($html,'<form class="pp-modal__body" action="/workspace/rename" method="post"'),'the rename form posts natively, so it needs no script and no stuck state');
probe($erase,'workspace/delete',['id'=>$keep,'revision'=>revision($keep)]);
ob_start(); ws_index($viewerRow); $html=(string)ob_get_clean();
ok(str_contains($html,'action="/workspace/purge"') && str_contains($html,'name="confirm" value="delete"'),'a recycled project offers a confirmed permanent delete');
ok(str_contains($html,'data-confirm=') && str_contains($html,'حذف دائمی'),'erasing asks for confirmation before it posts');
ok(str_contains($html,'name="csrf"'),'every lifecycle form carries the CSRF token');

echo "\n".($fail===0?'ALL WORKSPACE LIFECYCLE TESTS PASSED':"SOME SUITES FAILED ($fail failed)")."\n";
exit($fail===0?0:1);
