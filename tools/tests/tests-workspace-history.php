<?php
declare(strict_types=1);

/* T06.3 — version history and commit details.
 *
 * The suite drives the real services and the real request dispatcher against a
 * throwaway database and checks what the history view promises:
 *
 *   · the list holds commits of one project only, newest first, and never a
 *     save or a structural operation;
 *   · paging is a keyset walk: a page is bounded, a cursor names the last row it
 *     showed, the last page has no cursor, and a hand-made cursor is refused
 *     before any query runs;
 *   · a commit detail answers with what the server verified — metadata, a
 *     snapshot status, and a manifest summary — and never with stored content,
 *     a private path or a URL;
 *   · a missing or unreadable snapshot is reported, not thrown;
 *   · ownership, the project lifecycle and the plan are enforced server-side,
 *     and a foreign project answers exactly like one that does not exist;
 *   · the existing save and commit workflows keep behaving as T06.1/T06.2 left
 *     them.
 *
 * Run through tools/tests/run.sh, which supplies a fresh SQLite database.
 * Child modes exist because a refusal answered through ws_fail()/ws_reply()
 * ends the process, exactly as it does in a request.
 */

define('ROOT', getenv('APP_ROOT') ?: '/var/www/noventix');
putenv('DB_DSN=sqlite:'.(getenv('HISTORY_DB') ?: '/tmp/nv-history/db.sqlite'));
require ROOT.'/src/app.php';

$mode=$argv[1] ?? 'main';
// A refusal sets the HTTP status and exits. A child process has no HTTP status
// to inspect, so the status it replied with is printed as a marker line. The
// main run must reach its own end: a service call that exits early would
// otherwise look like a pass.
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
function refused(callable $fn,string $label): void {
    global $pass,$fail;
    try { $fn(); }
    catch (InvalidArgumentException $e) { $pass++; echo "  ok  $label\n"; return; }
    catch (Throwable $e) { $fail++; echo "  FAIL $label (wrong failure: ".get_class($e).": ".$e->getMessage().")\n"; return; }
    $fail++; echo "  FAIL $label (accepted)\n";
}
// A history refusal carries the status the request should answer with; the
// exact status is part of the promise (404 hides existence, 403 names the plan).
function refusedStatus(callable $fn,int $status,string $label): void {
    global $pass,$fail;
    try { $fn(); }
    catch (WsHistoryRefused $e) {
        if ($e->status===$status) { $pass++; echo "  ok  $label\n"; }
        else { $fail++; echo "  FAIL $label (status ".$e->status.", expected $status)\n"; }
        return;
    }
    catch (Throwable $e) { $fail++; echo "  FAIL $label (wrong failure: ".get_class($e).": ".$e->getMessage().")\n"; return; }
    $fail++; echo "  FAIL $label (accepted)\n";
}
// A refusal that ends the process is checked through a child.
function child(...$args): array {
    $cmd=escapeshellarg(PHP_BINARY).' '.escapeshellarg(__FILE__);
    foreach ($args as $arg) $cmd.=' '.escapeshellarg((string)$arg);
    $out=[]; $status=0;
    exec($cmd.' 2>&1',$out,$status);
    $text=implode("\n",$out);
    $code=0;
    if (preg_match('/^STATUS=([0-9]{3})$/m',$text,$m)) $code=(int)$m[1];
    return ['code'=>$code,'status'=>$status,'text'=>$text];
}
// The dispatcher's answer, as the panel would read it.
function api(int $uid,string $path,array $query=[]): array {
    $r=child('get',$uid,$path,json_encode($query,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
    $body=null;
    if (preg_match('/^\{.*\}$/m',$r['text'],$m)) {
        try { $body=json_decode($m[0],true,512,JSON_THROW_ON_ERROR); } catch (Throwable $e) { $body=null; }
    }
    return ['code'=>$r['code'],'body'=>$body,'text'=>$r['text']];
}

// ---- Fixtures -------------------------------------------------------------
function uuid(): string {
    $b=random_bytes(16);
    $b[6]=chr((ord($b[6])&0x0f)|0x40);
    $b[8]=chr((ord($b[8])&0x3f)|0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s',str_split(bin2hex($b),4));
}
function blob(string $content): array { return ['kind'=>'file','data'=>base64_encode($content)]; }
function account(string $phone,string $plan='pro',string $name='تاریخچه'): int {
    // A verified number, because the dispatcher resolves the session account
    // through the same user() the site uses and refuses an unverified one.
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
function project(int $uid,array $files=['main.py'=>"print('v1')\n"],string $name='history-project'): int {
    $pid=ws_create($uid,0,$name);
    set_files($uid,$pid,$files);
    return $pid;
}
function revision(int $pid): int {
    return (int)q('SELECT revision FROM project_workspaces WHERE project_id=?',[$pid])->fetchColumn();
}
function rows(int $pid): array {
    return q('SELECT * FROM workspace_versions WHERE project_id=? ORDER BY seq',[$pid])->fetchAll();
}
function commits(int $pid): array {
    return q("SELECT * FROM workspace_versions WHERE project_id=? AND source='commit' ORDER BY seq",[$pid])->fetchAll();
}

// ---- Child modes ----------------------------------------------------------
if ($mode==='get') {
    // The real dispatcher, with the session a logged-in browser would hold.
    // argv: script, mode, owner, path, query-json.
    $uid=(int)($argv[2] ?? 0); $path=(string)($argv[3] ?? '');
    $query=json_decode((string)($argv[4] ?? '{}'),true);
    $_GET=is_array($query) ? array_map(static fn($value): string => (string)$value,$query) : [];
    $_SERVER['REQUEST_METHOD']='GET';
    $_SERVER['REQUEST_URI']='/'.$path;
    $_SESSION=['uid'=>$uid,'csrf'=>'test-token','last_seen'=>time(),'authenticated_at'=>time()];
    ws_get($path);
    exit(0);
}
if ($mode==='archive') {
    // argv: script, mode, owner, project.
    $uid=(int)($argv[2] ?? 0); $pid=(int)($argv[3] ?? 0);
    ws_archive($uid,$pid,revision($pid));
    echo 'archived';
    exit(0);
}
if ($mode==='render') {
    // The real editor page, rendered by the shipped view code. No browser is
    // involved: this is the markup a request would send.
    // argv: script, mode, owner, project.
    $uid=(int)($argv[2] ?? 0); $pid=(int)($argv[3] ?? 0);
    require_once ROOT.'/src/workspace_views.php';
    $u=q('SELECT * FROM users WHERE id=?',[$uid])->fetch();
    ws_editor($u,$pid);
    exit(0);
}

// ---- Main ---------------------------------------------------------------
$owner=account('09998000001','pro','مهدی');
$stranger=account('09998000002','pro','غریبه');
$free=account('09998000003','free','رایگان');

// ---- 1. The list is one project's commits, newest first -------------------
echo "the history lists this project's commits, newest first\n";
$pid=project($owner,['main.py'=>"print('a')\n"]);
$rev=revision($pid);
$c1=ws_version_commit($owner,$pid,$rev,'اولین کامیت',uuid());
$c2=ws_version_commit($owner,$pid,$rev,'دومین کامیت',uuid());
$c3=ws_version_commit($owner,$pid,$rev,'سومین کامیت',uuid());
$other=project($owner,['main.py'=>"print('o')\n"],'another-project');
ws_version_commit($owner,$other,revision($other),'کامیت پروژهٔ دیگر',uuid());
$page=ws_version_commits($owner,$pid,null,WS_COMMITS_PAGE_DEFAULT);
same(array_column($page['commits'],'message'),['سومین کامیت','دومین کامیت','اولین کامیت'],'newest commits come first');
same($page['total'],3,'the total counts only this project');
same($page['next'],null,'one page holds the whole history');
ok(!in_array('کامیت پروژهٔ دیگر',array_column($page['commits'],'message'),true),'another project\'s commit is not listed');
same(array_column($page['commits'],'id'),[$c3['id'],$c2['id'],$c1['id']],'the rows are the commits that were registered');
same(array_keys($page['commits'][0]),['id','seq','revision','message','created_at','reference','author'],'a row carries only what the card shows');
ok(preg_match('/^c[0-9]+-[a-f0-9]{7}$/',(string)$page['commits'][0]['reference'])===1,'the reference is a short, stable commit id');
same($page['commits'][0]['author'],'مهدی','the creator is the account that registered it');
same($page['commits'][0]['revision'],$rev,'the row names the revision it recorded');
ok((string)$page['commits'][0]['created_at']!=='','and it carries a timestamp');
same($page['policy'],entitlement_versions_detail(['id'=>$owner]),'the page reports the same plan policy the panel uses');

// ---- 2. Saves and structural operations are not history -------------------
echo "\na save or a file operation never appears as a commit\n";
$spid=project($owner,['main.py'=>"print('s')\n"],'saved-project');
ws_save($owner,$spid,revision($spid),ws_manifest(['main.py'=>blob("print('s2')\n")]));
ws_op($owner,$spid,revision($spid),'folder','','notes','',false);
$after=ws_version_commits($owner,$spid,null,WS_COMMITS_PAGE_DEFAULT);
same($after['commits'],[],'a save and a file operation create no commit');
same($after['total'],0,'and the history stays empty');
same(array_column(rows($spid),'source'),['save','files'],'the version list still records both, so only history is filtered');
ok(!in_array('save',array_column(commits($spid),'source'),true),'a save is a version but never a commit');
same(count(rows($pid)),3,'the project with commits gained no version from the other one');

// ---- 3. Paging ------------------------------------------------------------
echo "\nthe list pages through a keyset cursor\n";
$ppid=project($owner,['main.py'=>"print('p')\n"],'paged-project');
$prev=revision($ppid);
for ($i=1;$i<=25;$i++) ws_version_commit($owner,$ppid,$prev,'کامیت '.$i,uuid());
$first=ws_version_commits($owner,$ppid,null,10);
same(count($first['commits']),10,'a page holds exactly its limit');
same($first['commits'][0]['message'],'کامیت 25','the first page starts at the newest');
same($first['total'],25,'the total is the whole history, not the page');
ok($first['next']!==null,'a fuller list names the next cursor');
same($first['next'],$first['commits'][9]['seq'],'the cursor is the last row the page showed');
$second=ws_version_commits($owner,$ppid,$first['next'],10);
same(count($second['commits']),10,'the second page is full too');
same($second['commits'][0]['message'],'کامیت 15','and continues right after the first');
$third=ws_version_commits($owner,$ppid,$second['next'],10);
same(count($third['commits']),5,'the last page holds the remainder');
same($third['commits'][4]['message'],'کامیت 1','down to the oldest commit');
same($third['next'],null,'the last page has no cursor');
$all=array_merge(array_column($first['commits'],'seq'),array_column($second['commits'],'seq'),array_column($third['commits'],'seq'));
same(count($all),25,'every commit was shown exactly once');
same($all,array_values(array_unique($all)),'and no row repeated across pages');
same(count(ws_version_commits($owner,$ppid,null,1)['commits']),1,'a page of one is allowed');
same(count(ws_version_commits($owner,$ppid,null,WS_COMMITS_PAGE_MAX)['commits']),25,'the largest allowed page is accepted');
refused(fn()=>ws_version_commits($owner,$ppid,null,0),'a page size of zero is refused');
refused(fn()=>ws_version_commits($owner,$ppid,null,WS_COMMITS_PAGE_MAX+1),'a page size past the cap is refused');
refused(fn()=>ws_version_commits($owner,$ppid,null,-1),'a negative page size is refused');
refused(fn()=>ws_version_commits($owner,$ppid,0,10),'a cursor of zero is refused');
refused(fn()=>ws_version_commits($owner,$ppid,-5,10),'a negative cursor is refused');
$beyond=ws_version_commits($owner,$ppid,999999,10);
same(count($beyond['commits']),10,'a cursor past the newest row is treated as the top of the list');
same($beyond['commits'][0]['message'],'کامیت 25','and starts from the newest commit');
same($beyond['next'],$beyond['commits'][9]['seq'],'with a cursor like the first page');
same($beyond['total'],25,'while the total is still the whole history');

// ---- 4. Commit details ----------------------------------------------------
echo "\na commit detail describes the snapshot the server verified\n";
$detail=ws_version_commit_detail($owner,$pid,(int)$c2['id']);
same(array_keys($detail),['id','seq','revision','message','created_at','author','reference','digest','snapshot','summary','entries','current','restored','policy'],'the detail carries exactly the documented fields');
same($detail['message'],'دومین کامیت','the message is the stored one');
same($detail['author'],'مهدی','the creator is named');
same($detail['revision'],$rev,'the revision is the recorded one');
same($detail['digest'],(string)q('SELECT digest FROM workspace_versions WHERE id=?',[(int)$c2['id']])->fetchColumn(),'the digest is the snapshot that was verified');
same($detail['snapshot']['ok'],true,'a stored snapshot verifies');
same($detail['snapshot']['problems'],[],'and reports no problem');
same($detail['summary']['files'],1,'the summary counts the file');
same($detail['summary']['folders'],0,'and the folders');
same($detail['summary']['total'],1,'and the manifest size');
same(array_column($detail['entries'],'path'),['main.py'],'the entries name the snapshot\'s paths');
same(array_keys($detail['entries'][0]),['path','kind','bytes'],'an entry names only its path, kind and size');
same($detail['current'],true,'nothing changed since, so it is the live state');
same($detail['policy'],array_replace(entitlement_versions_detail(['id'=>$owner]),['restore'=>entitlement_restore_enabled(['id'=>$owner])]),'the detail reports the plan policy');
same($detail['restored'],null,'a state that was never restored from this commit says so');
refusedStatus(fn()=>ws_version_commit_detail($owner,$pid,999999),404,'a commit that does not exist is not found');
$saveRow=(int)q("SELECT id FROM workspace_versions WHERE project_id=? AND source='save'",[$spid])->fetchColumn();
refusedStatus(fn()=>ws_version_commit_detail($owner,$spid,$saveRow),404,'a save is not a commit, even by id');
refusedStatus(fn()=>ws_version_commit_detail($owner,$other,(int)$c2['id']),404,'a commit of another project is not found through this one');
refusedStatus(fn()=>ws_version_commit_detail($stranger,$pid,(int)$c2['id']),404,'another account cannot read it, and is not told it exists');
refusedStatus(fn()=>ws_version_commit_detail($owner,999999,(int)$c2['id']),404,'a project that does not exist answers the same way');

// ---- 5. The endpoints -----------------------------------------------------
echo "\nthe endpoints enforce ownership before anything else\n";
$list=api($owner,'workspace/commits',['id'=>$pid]);
same($list['code'],200,'the owner reads the history');
same(array_column($list['body']['commits'],'message'),['سومین کامیت','دومین کامیت','اولین کامیت'],'the answer is the same list the service built');
$detailApi=api($owner,'workspace/commit-detail',['id'=>$pid,'commit'=>(string)$c2['id']]);
same($detailApi['code'],200,'the owner reads a commit detail');
same($detailApi['body']['message'],'دومین کامیت','with the stored message');
same($detailApi['body']['snapshot']['ok'],true,'and the verified snapshot status');
same(api($stranger,'workspace/commits',['id'=>$pid])['code'],404,'a foreign project is refused as not found');
same(api($stranger,'workspace/commit-detail',['id'=>$pid,'commit'=>(string)$c2['id']])['code'],404,'a foreign commit is refused the same way');
same(api($owner,'workspace/commits',['id'=>999999])['code'],404,'a project that does not exist answers identically');
same(api($owner,'workspace/commit-detail',['id'=>$other,'commit'=>(string)$c2['id']])['code'],404,'a commit is only reachable through its own project');
same(api($owner,'workspace/commits',['id'=>$ppid,'limit'=>'10','before'=>(string)$first['next']])['code'],200,'a cursor from the panel is accepted');
same(count(api($owner,'workspace/commits',['id'=>$ppid,'limit'=>'10','before'=>(string)$first['next']])['body']['commits']),10,'and returns the next page');

// ---- 6. Bad requests ------------------------------------------------------
echo "\ninvalid paging and commit parameters are refused before any query\n";
same(api($owner,'workspace/commits',['id'=>$pid,'before'=>'abc'])['code'],422,'a non-numeric cursor is refused');
same(api($owner,'workspace/commits',['id'=>$pid,'before'=>'0'])['code'],422,'a zero cursor is refused');
same(api($owner,'workspace/commits',['id'=>$pid,'before'=>'-3'])['code'],422,'a negative cursor is refused');
same(api($owner,'workspace/commits',['id'=>$pid,'limit'=>'0'])['code'],422,'a zero page size is refused');
same(api($owner,'workspace/commits',['id'=>$pid,'limit'=>'abc'])['code'],422,'a non-numeric page size is refused');
same(api($owner,'workspace/commits',['id'=>$pid,'limit'=>(string)(WS_COMMITS_PAGE_MAX+1)])['code'],422,'a page size past the cap is refused');
same(api($owner,'workspace/commit-detail',['id'=>$pid])['code'],422,'a missing commit id is refused');
same(api($owner,'workspace/commit-detail',['id'=>$pid,'commit'=>'abc'])['code'],422,'a non-numeric commit id is refused');
same(api($owner,'workspace/commit-detail',['id'=>$pid,'commit'=>'0'])['code'],422,'a zero commit id is refused');
same(api($owner,'workspace/commit-detail',['id'=>$pid,'commit'=>'999999'])['code'],404,'a well-formed but unknown id is not found');

// ---- 7. Entitlements ------------------------------------------------------
echo "\nthe plan is enforced on the server, not in the panel\n";
$fpid=project($free,['main.py'=>"print('f')\n"],'free-project');
same(entitlement_versions_enabled(['id'=>$free]),false,'the free fixture really has no history');
same(entitlement_versions_enabled(['id'=>$owner]),true,'and the pro fixture does');
same(api($free,'workspace/commits',['id'=>$fpid])['code'],403,'a free account is refused the list');
same(api($free,'workspace/commit-detail',['id'=>$fpid,'commit'=>'1'])['code'],403,'and the detail');
same(api($free,'workspace/commits',['id'=>$pid])['code'],404,'a free account learns nothing about a project it does not own');
refusedStatus(fn()=>ws_version_commits($free,$fpid,null,20),403,'the service refuses a free account directly');
refusedStatus(fn()=>ws_version_commit_detail($free,$fpid,1),403,'and the detail service too');
ok(str_contains($list['text'],'"policy"'),'the allowed answer reports the plan policy');

// ---- 8. Lifecycle ---------------------------------------------------------
echo "\nan archived project is not history either\n";
$lpid=project($owner,['main.py'=>"print('l')\n"],'archived-project');
ws_version_commit($owner,$lpid,revision($lpid),'پیش از آرشیو',uuid());
same(count(ws_version_commits($owner,$lpid,null,20)['commits']),1,'the commit exists while the project is live');
same(child('archive',$owner,$lpid)['status'],0,'the project was archived');
same(api($owner,'workspace/commits',['id'=>$lpid])['code'],404,'an archived project hides its history');

// ---- 9. Missing and invalid snapshots -------------------------------------
echo "\na snapshot that cannot be verified is reported, not thrown\n";
$bpid=project($owner,['main.py'=>"print('b')\n"],'broken-project');
$bc=ws_version_commit($owner,$bpid,revision($bpid),'قبل از خرابی محتوا',uuid());
q('DELETE FROM workspace_version_blobs WHERE owner_id=?',[$owner]);
$missing=ws_version_commit_detail($owner,$bpid,(int)$bc['id']);
same($missing['snapshot']['ok'],false,'a missing snapshot reports itself as invalid');
ok(in_array('content',$missing['snapshot']['problems'],true),'and names the missing content');
same($missing['message'],'قبل از خرابی محتوا','the commit metadata is still readable');
same(array_column($missing['entries'],'path'),['main.py'],'the declared manifest is still summarised');
same(api($owner,'workspace/commit-detail',['id'=>$bpid,'commit'=>(string)$bc['id']])['code'],200,'the endpoint answers normally');
same(api($owner,'workspace/commit-detail',['id'=>$bpid,'commit'=>(string)$bc['id']])['body']['snapshot']['ok'],false,'with the failed verification');
q("UPDATE workspace_versions SET manifest_json='{not json' WHERE id=?",[(int)$bc['id']]);
$corrupt=ws_version_commit_detail($owner,$bpid,(int)$bc['id']);
same($corrupt['entries'],[],'an unreadable manifest yields no entries');
same($corrupt['snapshot']['ok'],false,'and is still reported as invalid');
same($corrupt['message'],'قبل از خرابی محتوا','without losing the commit metadata');

// ---- 10. Nothing private leaves the service -------------------------------
echo "\nthe answers name no storage path, content or URL\n";
$listText=json_encode($list['body'],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
ok(!str_contains($listText,'/storage/') && !str_contains($listText,'snapshot_json') && !str_contains($listText,'files_json'),'the list carries no stored content or private path');
ok(!str_contains($listText,'http') && !str_contains($listText,'sha256'),'and no URL or content hash');
$detailText=json_encode($detailApi['body'],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
ok(!str_contains($detailText,'/storage/') && !str_contains($detailText,'snapshot_json') && !str_contains($detailText,'files_json'),'the detail carries no stored content or private path');
ok(!str_contains($detailText,'http') && !str_contains($detailText,'"text"'),'and no URL or file content');
ok(!str_contains($detailText,'/var/') && !str_contains($detailText,'/tmp/'),'and no server filesystem path');

// ---- 11. Empty history ----------------------------------------------------
echo "\na project without commits says so\n";
$emptyPid=project($owner,['main.py'=>"print('e')\n"],'empty-project');
$empty=ws_version_commits($owner,$emptyPid,null,20);
same($empty['commits'],[],'the list is empty');
same($empty['total'],0,'the total is zero');
same($empty['next'],null,'and there is no cursor');
$emptyApi=api($owner,'workspace/commits',['id'=>$emptyPid]);
same($emptyApi['code'],200,'the endpoint still answers normally');
same($emptyApi['body']['commits'],[],'with an empty list');

// ---- 12. The panel's contract ---------------------------------------------
echo "\nthe rendered editor carries the history views\n";
$html=child('render',$owner,$pid)['text'];
if (!str_contains($html,'data-ws-project')) echo '  note  the render child printed: '.substr(preg_replace('/\s+/',' ',$html),0,600)."\n";
ok(str_contains($html,'data-ws-project="'.$pid.'"'),'the editor renders for the project');
ok(str_contains($html,'role="tablist" aria-label="نمای تاریخچه"'),'the history view has a tab list');
ok(str_contains($html,'data-ws-history-tab="commits" aria-selected="true"'),'commits is the view that opens first');
ok(str_contains($html,'aria-controls="ws-history-commits"'),'the tab names the panel it controls');
ok(str_contains($html,'id="ws-history-commits" role="tabpanel"'),'that panel is a real tabpanel');
ok(str_contains($html,'id="ws-history-versions" role="tabpanel"'),'and so is the all-versions view');
ok(str_contains($html,'data-ws-commit-list'),'the commit list region is rendered');
ok(str_contains($html,'data-ws-commits-more hidden'),'the older-commits control starts hidden');
ok(str_contains($html,'data-ws-commit-detail hidden'),'the detail region starts hidden');
ok(str_contains($html,'data-ws-commit-snapshot role="status"'),'the snapshot status is announced to screen readers');
ok(str_contains($html,'data-ws-commit-entries-title hidden'),'the file summary starts hidden until a commit is opened');
ok(str_contains($html,'data-ws-pane="versions" dir="rtl"'),'the panel is rendered right-to-left');
// The pins are read from the view, so bumping an asset version cannot leave
// this contract silently checking the old files.
$view=(string)file_get_contents(ROOT.'/src/workspace_views.php');
$jsVersion=null;$cssVersion=null;
ok(preg_match('~workspace\.css\?v=(\d+)~',$view,$cssVersion) && preg_match('~workspace\.js\?v=(\d+)~',$view,$jsVersion)
    && str_contains($html,'workspace.css?v='.$cssVersion[1]) && str_contains($html,'workspace.js?v='.$jsVersion[1]),'the page loads the current assets');
ok(str_contains($view,'data-ws-commit-detail'),'and has a detail region');
$css=(string)file_get_contents(ROOT.'/public/assets/workspace.css');
ok(str_contains($css,'.ws-commits__body{grid-template-columns:minmax(0,1fr)}'),'the history collapses to one column on narrow screens');
ok(str_contains($css,'border-inline-start'),'its timeline uses logical edges, so RTL mirrors it');
ok(str_contains($css,'.ws-commit-button:focus-visible'),'commit rows show keyboard focus');
ok(str_contains($css,'prefers-reduced-motion'),'and the panel respects reduced motion');
$js=(string)file_get_contents(ROOT.'/public/assets/workspace.js');
ok(str_contains($js,"'/workspace/commits?id='"),'the panel asks for the commit list');
ok(str_contains($js,"'/workspace/commit-detail?id='"),'and for a commit detail');
ok(str_contains($js,"data-ws-commits-more"),'and offers the older-commits control');
// T06.5: the states a reader meets before any commit exists.
ok(str_contains($js,'historyTabsRow.hidden = true'),'a locked plan loses the tab row it cannot use');
ok(str_contains($js,'ws-versions-lock__cta'),'and reads one honest upgrade card instead');
ok(str_contains($js,'commitsReload'),'the panel refresh reloads whichever view is on screen');
// A GET that the dispatcher handles but the router does not list never reaches
// ws_get(): it falls through to the HTML 404, and the page can only report that
// as an unreadable answer. Both lists have to name the same paths.
$dispatcher=(string)file_get_contents(ROOT.'/src/workspace.php');
$getStart=strpos($dispatcher,'function ws_get(');
$getBody=substr($dispatcher,(int)$getStart,strpos($dispatcher,'function ws_post(')-(int)$getStart);
preg_match_all("~path==='(workspace/[a-z-]+)'~",$getBody,$handled);
$handled=array_values(array_unique($handled[1]));
preg_match("~in_array\(\\\$path,\[([^\]]+)\],true\)\) ws_get~",(string)file_get_contents(ROOT.'/src/router.php'),$list);
preg_match_all("~'(workspace/[a-z-]+)'~",$list[1] ?? '',$names);
$registered=array_values(array_unique($names[1]));
same(array_values(array_diff($handled,$registered)),[],'every GET the dispatcher handles is routed to it');
ok(in_array('workspace/commits',$registered,true) && in_array('workspace/commit-detail',$registered,true),'the history and detail requests are both routed');

// ---- 13. The existing workflows are untouched -----------------------------
echo "\nsave and commit keep the behaviour T06.1 and T06.2 left them\n";
$before=count(commits($pid));
ws_save($owner,$pid,revision($pid),ws_manifest(['main.py'=>blob("print('a3')\n")]));
same(count(commits($pid)),$before,'a save still writes no commit');
same(count(ws_version_commits($owner,$pid,null,20)['commits']),3,'and the history is unchanged by it');
$fkey=uuid();
$fresh=ws_version_commit($owner,$pid,revision($pid),'پس از ذخیره',$fkey);
same(count(ws_version_commits($owner,$pid,null,20)['commits']),4,'a new commit appears at the top of the history');
same(ws_version_commits($owner,$pid,null,20)['commits'][0]['id'],$fresh['id'],'as the newest row');
same(ws_version_commit_detail($owner,$pid,(int)$c3['id'])['current'],false,'an older commit is no longer the live state');
same(ws_version_commit_detail($owner,$pid,(int)$fresh['id'])['current'],true,'the newest one is');
same(ws_version_commit($owner,$pid,revision($pid),'پس از ذخیره',$fkey)['duplicate'],true,'a retry still answers with the commit it wrote');
same(count(ws_version_commits($owner,$pid,null,20)['commits']),4,'and adds no row');

echo "\n";
$finished=true;
if ($fail>0) { echo "$pass passed, $fail failed\n"; exit(1); }
echo "$pass passed, 0 failed\n";
exit(0);
