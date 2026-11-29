<?php
declare(strict_types=1);

/* T06.4 — comparing two commit snapshots.
 *
 * The suite checks the comparison the way the panel uses it:
 *
 *   · the line diff itself: added, removed and context rows with their line
 *     numbers on both sides, whitespace and line endings, the row and line
 *     caps, and the coarse-but-correct fallback when the edit distance is too
 *     large to walk;
 *   · classification from manifests only: added, modified, deleted, unchanged,
 *     a rename only when one deleted and one added file share exact content,
 *     and an ambiguous case reported as a deletion plus an addition;
 *   · empty, nested, binary, oversized, missing and corrupt files each get the
 *     answer the brief asks for, and a binary file is never read as text;
 *   · the services and the endpoints enforce ownership, the project, the plan
 *     and the commit kind before any content is read, and answer a foreign or
 *     unknown commit identically;
 *   · nothing internal — a hash, a blob id, a path, a URL — leaves the server;
 *   · T06.1–T06.3 keep behaving as they were left.
 *
 * Run through tools/tests/run.sh, which supplies a fresh SQLite database.
 */

define('ROOT', getenv('APP_ROOT') ?: '/var/www/noventix');
putenv('DB_DSN=sqlite:'.(getenv('COMPARE_DB') ?: '/tmp/nv-compare/db.sqlite'));
require ROOT.'/src/app.php';

$mode=$argv[1] ?? 'main';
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
function account(string $phone,string $plan='pro',string $name='مقایسه'): int {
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
function project(int $uid,array $files=['main.py'=>"print('v1')\n"],string $name='compare-project'): int {
    $pid=ws_create($uid,0,$name);
    set_files($uid,$pid,$files);
    return $pid;
}
function revision(int $pid): int {
    return (int)q('SELECT revision FROM project_workspaces WHERE project_id=?',[$pid])->fetchColumn();
}
function commit(int $uid,int $pid,string $message): array {
    return ws_version_commit($uid,$pid,revision($pid),$message,uuid());
}
// A project with two commits: the state before and the state after a change.
function pair(int $uid,array $before,array $after,string $name='pair'): array {
    $pid=project($uid,$before,$name);
    $from=commit($uid,$pid,'پایه');
    set_files($uid,$pid,$after);
    $to=commit($uid,$pid,'مقابل');
    return [$pid,(int)$from['id'],(int)$to['id']];
}
function statuses(array $files): array {
    $out=[];
    foreach ($files as $file) $out[$file['path']]=$file['status'];
    return $out;
}

// ---- Child modes ----------------------------------------------------------
if ($mode==='get') {
    $uid=(int)($argv[2] ?? 0); $path=(string)($argv[3] ?? '');
    $query=json_decode((string)($argv[4] ?? '{}'),true);
    $_GET=is_array($query) ? array_map(static fn($value): string => (string)$value,$query) : [];
    $_SERVER['REQUEST_METHOD']='GET';
    $_SERVER['REQUEST_URI']='/'.$path;
    $_SESSION=['uid'=>$uid,'csrf'=>'test-token','last_seen'=>time(),'authenticated_at'=>time()];
    ws_get($path);
    exit(0);
}
if ($mode==='render') {
    $uid=(int)($argv[2] ?? 0); $pid=(int)($argv[3] ?? 0);
    require_once ROOT.'/src/workspace_views.php';
    $u=q('SELECT * FROM users WHERE id=?',[$uid])->fetch();
    ws_editor($u,$pid);
    exit(0);
}
if ($mode==='archive') {
    $uid=(int)($argv[2] ?? 0); $pid=(int)($argv[3] ?? 0);
    ws_archive($uid,$pid,revision($pid));
    echo 'archived';
    exit(0);
}

// ---- Main ---------------------------------------------------------------
$owner=account('09997000001','pro','مهدی');
$stranger=account('09997000002','pro','غریبه');
$free=account('09997000003','free','رایگان');

// ---- 1. The line diff -----------------------------------------------------
echo "the line diff names added, removed and context rows on both sides\n";
same(ws_diff_split(''),[],'an empty text has no lines');
same(ws_diff_split("a\nb"),["a\n","b"],'a missing final newline still yields the last line');
same(ws_diff_split("a\r\nb\r\n"),["a\r\n","b\r\n"],'CRLF lines keep their terminator');
same(ws_diff_split("a\rb"),["a\r","b"],'a bare CR is a line ending too');
same(ws_diff_split("\n"),["\n"],'an empty line is a line');

$change=ws_diff_compute("a\nb\nc\n","a\nB\nc\n");
same(array_column($change['lines'],'type'),['context','remove','add','context'],'a changed line is one removal and one addition');
same(array_column($change['lines'],'a'),[1,2,null,3],'removals and context carry the old line number');
same(array_column($change['lines'],'b'),[1,null,2,3],'additions and context carry the new line number');
same(array_column($change['lines'],'text'),['a','b','B','c'],'the text is returned without its line ending');
same($change['whitespace_only'],false,'a changed word is not a whitespace-only change');
same($change['truncated'],false,'a small diff is complete');
same($change['approximate'],false,'and exact');

$insert=ws_diff_compute("x\ny\nz\n","x\nq\ny\nz\n");
same(array_column($insert['lines'],'type'),['context','add','context','context'],'an inserted line is aligned, not reported as a rewrite');
same(array_column($insert['lines'],'a'),[1,null,2,3],'the old numbering is unchanged after an insertion');
same(array_column($insert['lines'],'b'),[1,2,3,4],'the new numbering accounts for it');

$remove=ws_diff_compute("x\ny\nz\n","x\nz\n");
same(array_column($remove['lines'],'type'),['context','remove','context'],'a deleted line is one removal');
same(array_column($remove['lines'],'a'),[1,2,3],'with its old line number');

same(array_column(ws_diff_compute('',"a\n")['lines'],'type'),['add'],'an empty file to one line is an addition');
same(array_column(ws_diff_compute("a\n",'')['lines'],'type'),['remove'],'and one line to empty is a removal');
same(ws_diff_compute('','')['lines'],[],'two empty files have nothing to show');

$space=ws_diff_compute("a\n","a \n");
same(array_column($space['lines'],'type'),['remove','add'],'trailing whitespace is a real change');
same($space['whitespace_only'],true,'and is reported as whitespace-only');
$crlf=ws_diff_compute("a\nb\n","a\r\nb\r\n");
same(count($crlf['lines']),4,'a line-ending change is visible, not silently ignored');
same(array_values(array_unique(array_column($crlf['lines'],'type'))),['remove','add'],'every line of it is a removal and an addition');
same($crlf['whitespace_only'],true,'and is reported as whitespace-only');
$finalNewline=ws_diff_compute("a\nb","a\nb\n");
same(array_column($finalNewline['lines'],'type'),['context','remove','add'],'a missing final newline is a change to the last line');
same($finalNewline['whitespace_only'],true,'reported as a whitespace-only difference');

$old=''; $new='';
for ($i=1;$i<=10;$i++) { $old.="line $i\n"; $new.=($i===5?"LINE 5\n":"line $i\n"); }
$context=ws_diff_compute($old,$new);
same(count($context['lines']),8,'three lines of context are kept on each side');
same($context['lines'][0]['a'],2,'the first line is outside the context window');
same($context['lines'][7]['a'],8,'and so is the last one');
same(array_column($context['lines'],'type'),['context','context','context','remove','add','context','context','context'],'the change sits between its context');

$wide=''; $wideNext='';
for ($i=1;$i<=400;$i++) { $wide.="old $i\n"; $wideNext.="new $i\n"; }
$wideDiff=ws_diff_compute($wide,$wideNext);
same(count($wideDiff['lines']),WS_DIFF_MAX_ROWS,'the row cap bounds what a file emits');
same($wideDiff['truncated'],true,'and the answer says it was cut');
same($wideDiff['approximate'],true,'an edit distance past the cap is reported as approximate');
same($wideDiff['available'],true,'but the diff is still returned');

$huge='';
for ($i=1;$i<=WS_DIFF_MAX_LINES+1;$i++) $huge.="line $i\n";
$hugeDiff=ws_diff_compute($huge,'x');
same($hugeDiff['available'],false,'a file past the line cap is not diffed');
same($hugeDiff['reason'],'too_large','and names the reason');
same($hugeDiff['lines'],[],'without partial output');

ok(ws_diff_is_text("print('سلام')\n"),'Persian source is text');
ok(!ws_diff_is_text("a\x00b"),'a NUL byte makes a file binary');
ok(!ws_diff_is_text("\xFF\xFE"),'invalid UTF-8 makes a file binary');
ok(!ws_diff_is_text("a\x1Bb"),'a control character makes a file binary');

// ---- 2. Classification ----------------------------------------------------
echo "\nclassification reads manifests, not content\n";
$before=[
    'main.py'=>"a\nb\nc\n",
    'keep.md'=>"same\n",
    'old.txt'=>"gone\n",
    'move/one.py'=>"moved\n",
    'empty.txt'=>'',
    'bin.png'=>"\x89PNG\x00\x01binary",
];
$after=[
    'main.py'=>"a\nB\nc\n",
    'keep.md'=>"same\n",
    'new.txt'=>"fresh\n",
    'moved/one.py'=>"moved\n",
    'empty.txt'=>'',
    'bin.png'=>"\x89PNG\x00\x01binary2",
];
[$pid,$from,$to]=pair($owner,$before,$after,'classify-project');
$cmp=ws_compare_commits($owner,$pid,$from,$to);
same($cmp['from']['id'],$from,'the base side is the commit that was asked for');
same($cmp['to']['id'],$to,'and so is the other side');
same($cmp['summary'],['added'=>1,'modified'=>2,'deleted'=>1,'renamed'=>1,'unchanged'=>2,'total'=>7],'the summary counts every change type');
same(statuses($cmp['files']),[
    'bin.png'=>'modified',
    'main.py'=>'modified',
    'moved/one.py'=>'renamed',
    'new.txt'=>'added',
    'old.txt'=>'deleted',
    'empty.txt'=>'unchanged',
    'keep.md'=>'unchanged',
],'every file is classified, changed files first, then by path');
$renamed=null;
foreach ($cmp['files'] as $file) if ($file['path']==='moved/one.py') $renamed=$file;
same($renamed['from_path'],'move/one.py','a rename names the path it came from');
same($renamed['diff'],'none','a renamed file has no content change to diff');
$modified=null;
foreach ($cmp['files'] as $file) if ($file['path']==='main.py') $modified=$file;
same($modified['from_bytes'],6,'a modified file carries its previous size');
same($modified['to_bytes'],6,'and its current size');
same($modified['diff'],'pending','a text-sized change is left for the content step to decide');
same($modified['kind'],'file','every listed entry is a file');
same(array_keys($modified),['path','status','kind','from_path','from_bytes','to_bytes','diff'],'an entry carries only the documented fields');
same($cmp['identical'],false,'two different states are not identical');
same($cmp['total'],7,'the total counts the entries');
same($cmp['truncated'],false,'and nothing was cut');
same($cmp['policy'],entitlement_versions_detail(['id'=>$owner]),'the answer reports the same plan policy as history');
ok(!array_key_exists('refs',ws_compare_public($cmp)),'the public answer drops the internal content references');
ok(array_key_exists('refs',$cmp),'while the service keeps them for its own use');

// ---- 3. Rename detection --------------------------------------------------
echo "\na rename is only claimed when content proves it\n";
[$rpid,$rfrom,$rto]=pair($owner,['a.txt'=>"one\n",'b.txt'=>"two\n"],['c.txt'=>"one\n",'d.txt'=>"two\n"],'rename-project');
$rcmp=ws_compare_commits($owner,$rpid,$rfrom,$rto);
same($rcmp['summary']['renamed'],2,'two unambiguous content matches are two renames');
same(statuses($rcmp['files']),['c.txt'=>'renamed','d.txt'=>'renamed'],'and no deletion or addition is invented');
$map=[];
foreach ($rcmp['files'] as $file) $map[$file['path']]=$file['from_path'];
same($map,['c.txt'=>'a.txt','d.txt'=>'b.txt'],'each rename names its own source');

[$apid,$afrom,$ato]=pair($owner,['one.txt'=>"same\n",'two.txt'=>"same\n"],['three.txt'=>"same\n"],'ambiguous-project');
$acmp=ws_compare_commits($owner,$apid,$afrom,$ato);
same($acmp['summary']['renamed'],0,'two candidates for one added file are not a rename');
same($acmp['summary']['deleted'],2,'the deletions stay deletions');
same($acmp['summary']['added'],1,'and the addition stays an addition');

[$ep,$ef,$et]=pair($owner,['blank-a.txt'=>''],['blank-b.txt'=>''],'empty-rename');
$ecmp=ws_compare_commits($owner,$ep,$ef,$et);
same($ecmp['summary']['renamed'],0,'two empty files are never guessed to be one renamed file');
same($ecmp['summary']['deleted'],1,'the old empty file is a deletion');
same($ecmp['summary']['added'],1,'and the new one an addition');

[$sp,$sf,$st]=pair($owner,['near.txt'=>"hello world\n"],['near.txt'=>"hello worlds\n"],'similar-project');
$scmp=ws_compare_commits($owner,$sp,$sf,$st);
same($scmp['summary']['modified'],1,'a similar but different file at the same path is a modification');
same($scmp['summary']['renamed'],0,'not a rename');

// ---- 4. File diffs --------------------------------------------------------
echo "\nthe diff of one file is bounded and never reads a binary file as text\n";
$main=ws_compare_file_diff($owner,$pid,$from,$to,'main.py');
same($main['available'],true,'a supported text file has a diff');
same($main['path'],'main.py','the answer names the file');
same($main['status'],'modified','and its change type');
same(array_column($main['lines'],'type'),['context','remove','add','context'],'with added, removed and context rows');
same(array_column($main['lines'],'a'),[1,2,null,3],'and line numbers on the old side');
same(array_column($main['lines'],'b'),[1,null,2,3],'and on the new side');
same($main['truncated'],false,'a small file is not cut');
same($main['whitespace_only'],false,'and the change is not whitespace-only');

$added=ws_compare_file_diff($owner,$pid,$from,$to,'new.txt');
same($added['status'],'added','an added file diffs against nothing');
same(array_column($added['lines'],'type'),['add'],'so every line is an addition');
same($added['lines'][0]['a'],null,'with no old line number');
same($added['lines'][0]['b'],1,'and a new one');
$deleted=ws_compare_file_diff($owner,$pid,$from,$to,'old.txt');
same(array_column($deleted['lines'],'type'),['remove'],'a deleted file diffs to nothing');
same($deleted['lines'][0]['a'],1,'keeping its old line number');

$sameFile=ws_compare_file_diff($owner,$pid,$from,$to,'keep.md');
same($sameFile['available'],true,'an unchanged file still answers');
same($sameFile['reason'],'unchanged','and says so');
same($sameFile['lines'],[],'without inventing a diff');
$renamedDiff=ws_compare_file_diff($owner,$pid,$from,$to,'moved/one.py');
same($renamedDiff['reason'],'unchanged','a rename is not a content change');
same($renamedDiff['from_path'],'move/one.py','and the diff names the old path');

$binary=ws_compare_file_diff($owner,$pid,$from,$to,'bin.png');
same($binary['available'],false,'a binary file has no line diff');
same($binary['reason'],'binary','and is named as binary');
same($binary['lines'],[],'with no text extracted from it');

$empty=ws_compare_file_diff($owner,$pid,$from,$to,'empty.txt');
same($empty['reason'],'unchanged','an unchanged empty file has no diff');

[$ip,$if,$it]=pair($owner,['main.py'=>"x\n"],['main.py'=>"x\n",'blank.txt'=>''],'blank-project');
$blank=ws_compare_file_diff($owner,$ip,$if,$it,'blank.txt');
same($blank['status'],'added','an added empty file is an addition');
same($blank['available'],true,'and answers without an error');
same($blank['lines'],[],'with no lines to show');
same($blank['from_bytes'],null,'and no previous size');
same($blank['to_bytes'],0,'while its current size is zero');

[$np,$nf,$nt]=pair($owner,['deep/a/b/one.py'=>"v1\n"],['deep/a/b/one.py'=>"v2\n",'deep/a/b/two.py'=>"t\n"],'nested-project');
$nested=ws_compare_file_diff($owner,$np,$nf,$nt,'deep/a/b/one.py');
same($nested['status'],'modified','a nested path is diffed like any other');
same($nested['lines'][0]['text'],'v1','with the old content on the removal row');
same($nested['lines'][1]['text'],'v2','and the new content on the addition row');
$nestedAdd=ws_compare_file_diff($owner,$np,$nf,$nt,'deep/a/b/two.py');
same($nestedAdd['status'],'added','and a nested addition is found');

// ---- 5. Oversized files ---------------------------------------------------
echo "\na file past the byte cap is described, not diffed\n";
$big=str_repeat("0123456789\n",30000);           // 330 000 bytes
$bigNext=$big."tail\n";
[$bp,$bf,$bt]=pair($owner,['big.txt'=>$big],['big.txt'=>$bigNext],'big-project');
$bcmp=ws_compare_commits($owner,$bp,$bf,$bt);
same($bcmp['files'][0]['status'],'modified','an oversized file is still classified');
same($bcmp['files'][0]['diff'],'too_large','and marked as too large from the manifest alone');
same($bcmp['files'][0]['from_bytes'],strlen($big),'with its previous size');
$bigDiff=ws_compare_file_diff($owner,$bp,$bf,$bt,'big.txt');
same($bigDiff['available'],false,'its detailed diff is not produced');
same($bigDiff['reason'],'too_large','and the reason is explicit');
same($bigDiff['status'],'modified','while its change metadata is kept');

// ---- 6. Invalid encodings -------------------------------------------------
echo "\nunsupported encodings are binary, never text\n";
[$lp,$lf,$lt]=pair($owner,['latin.txt'=>"\xE9\xE8\n"],['latin.txt'=>"\xE9\xEA\n"],'latin-project');
$latin=ws_compare_file_diff($owner,$lp,$lf,$lt,'latin.txt');
same($latin['available'],false,'a file that is not UTF-8 has no line diff');
same($latin['reason'],'binary','and is treated as binary');

// ---- 7. Identical snapshots -----------------------------------------------
echo "\ntwo commits of the same state are identical\n";
[$spid,$sf1,$st1]=pair($owner,['main.py'=>"same\n",'a.txt'=>"a\n"],['main.py'=>"same\n",'a.txt'=>"a\n"],'identical-project');
$sameCmp=ws_compare_commits($owner,$spid,$sf1,$st1);
same($sameCmp['identical'],true,'the comparison says the snapshots are identical');
same($sameCmp['summary']['total'],2,'every file is still listed');
same($sameCmp['summary']['unchanged'],2,'all of them unchanged');
same($sameCmp['summary']['added']+$sameCmp['summary']['modified']+$sameCmp['summary']['deleted']+$sameCmp['summary']['renamed'],0,'and no change is invented');

// ---- 8. Corrupt and missing snapshots -------------------------------------
echo "\na damaged snapshot is refused or reported, never guessed at\n";
$brokenOwner=account('09997000004','pro','خراب');
[$xp,$xf,$xt]=pair($brokenOwner,['main.py'=>"a\n"],['main.py'=>"b\n"],'broken-project');
same(ws_compare_commits($brokenOwner,$xp,$xf,$xt)['summary']['modified'],1,'the comparison works before any damage');
q('DELETE FROM workspace_version_blobs WHERE owner_id=?',[$brokenOwner]);
$manifestOnly=ws_compare_commits($brokenOwner,$xp,$xf,$xt);
same($manifestOnly['summary']['modified'],1,'classification still works without content');
$missing=ws_compare_file_diff($brokenOwner,$xp,$xf,$xt,'main.py');
same($missing['available'],false,'a missing blob makes the diff unavailable');
same($missing['reason'],'unavailable','and says so instead of failing the whole comparison');
same($missing['status'],'modified','while the change metadata still stands');
$brokenSame=ws_compare_file_diff($brokenOwner,$xp,$xf,$xt,'main.py');
same($brokenSame['available'],false,'a second read of the same damage is reported the same way');

$corruptOwner=account('09997000005','pro','ناقص');
[$cp,$cf,$ct]=pair($corruptOwner,['main.py'=>"a\n"],['main.py'=>"b\n"],'corrupt-project');
$realDigest=(string)q('SELECT digest FROM workspace_versions WHERE id=?',[$ct])->fetchColumn();
q('UPDATE workspace_versions SET digest=? WHERE id=?',[str_repeat('0',64),$ct]);
refused(fn()=>ws_compare_commits($corruptOwner,$cp,$ct,$cf),'a snapshot that no longer matches its digest is refused');
refused(fn()=>ws_compare_commits($corruptOwner,$cp,$cf,$ct),'whichever side it is on');
same(api($corruptOwner,'workspace/compare',['id'=>$cp,'from'=>$ct,'to'=>$cf])['code'],422,'and the endpoint answers with a refusal, not a comparison');
q('UPDATE workspace_versions SET digest=? WHERE id=?',[$realDigest,$ct]);
q("UPDATE workspace_versions SET manifest_json='{not json' WHERE id=?",[$cf]);
refused(fn()=>ws_compare_commits($corruptOwner,$cp,$cf,$ct),'an unreadable manifest refuses the comparison');
refused(fn()=>ws_compare_commits($corruptOwner,$cp,$ct,$cf),'from either side');

// ---- 9. Authorization -----------------------------------------------------
echo "\nownership, project and commit kind are decided before content\n";
$otherProject=project($owner,['main.py'=>"other\n"],'other-project');
$foreignCommit=(int)commit($owner,$otherProject,'کامیت پروژهٔ دیگر')['id'];
refusedStatus(fn()=>ws_compare_commits($owner,$pid,$from,$foreignCommit),404,'a commit of another project is not found through this one');
refusedStatus(fn()=>ws_compare_commits($owner,$otherProject,$from,$to),404,'nor this project\'s commit through another project');
refusedStatus(fn()=>ws_compare_commits($stranger,$pid,$from,$to),404,'another account cannot compare, and is not told the commits exist');
refusedStatus(fn()=>ws_compare_file_diff($stranger,$pid,$from,$to,'main.py'),404,'nor read a file diff');
refusedStatus(fn()=>ws_compare_commits($owner,$pid,$from,999999),404,'an unknown commit id is not found');
refusedStatus(fn()=>ws_compare_commits($owner,999999,$from,$to),404,'an unknown project answers the same way');
$kindPid=project($owner,['main.py'=>"k\n"],'kind-project');
$kindCommit=(int)commit($owner,$kindPid,'کامیت')['id'];
// A save records the state it replaces, so that state has to differ from the
// last version the project already holds.
set_files($owner,$kindPid,['main.py'=>"k1\n"]);
ws_save($owner,$kindPid,revision($kindPid),ws_manifest(['main.py'=>blob("k2\n")]));
$saveRow=(int)q("SELECT id FROM workspace_versions WHERE project_id=? AND source='save' ORDER BY seq DESC LIMIT 1",[$kindPid])->fetchColumn();
same($saveRow>0,true,'the fixture really has a stored save');
refusedStatus(fn()=>ws_compare_commits($owner,$kindPid,$kindCommit,$saveRow),404,'a save is not a commit, even by id');
$versionRow=(int)q("SELECT id FROM workspace_versions WHERE project_id=? AND source='create' ORDER BY seq LIMIT 1",[$kindPid])->fetchColumn();
if ($versionRow) refusedStatus(fn()=>ws_compare_commits($owner,$kindPid,$kindCommit,$versionRow),404,'no stored version is comparable unless it is a commit');

echo "\nthe same commit on both sides is not a comparison\n";
refused(fn()=>ws_compare_commits($owner,$pid,$from,$from),'comparing a commit with itself is refused');
refused(fn()=>ws_compare_commits($owner,$pid,0,$to),'a zero commit id is refused');
refused(fn()=>ws_compare_commits($owner,$pid,$from,-1),'a negative commit id is refused');

echo "\na file outside the comparison cannot be asked for\n";
refused(fn()=>ws_compare_file_diff($owner,$pid,$from,$to,'not-there.py'),'a path in neither snapshot is refused');
refused(fn()=>ws_compare_file_diff($owner,$pid,$from,$to,'../secret.txt'),'a traversal path is refused');
refused(fn()=>ws_compare_file_diff($owner,$pid,$from,$to,'/etc/passwd'),'an absolute path is refused');
refused(fn()=>ws_compare_file_diff($owner,$pid,$from,$to,'.hidden'),'a hidden path is refused');
refused(fn()=>ws_compare_file_diff($owner,$pid,$from,$to,'move'),'a directory is refused');
$dirPair=pair($owner,['main.py'=>"a\n"],['main.py'=>"a\n",'notes'=>['kind'=>'directory']],'dir-project');
refused(fn()=>ws_compare_file_diff($owner,$dirPair[0],$dirPair[1],$dirPair[2],'notes'),'a directory that is in the comparison is refused too');
same(ws_compare_commits($owner,$dirPair[0],$dirPair[1],$dirPair[2])['directories']['added'],1,'while the directory is counted separately');

// ---- 10. The endpoints ----------------------------------------------------
echo "\nthe endpoints answer the same rules\n";
$list=api($owner,'workspace/compare',['id'=>$pid,'from'=>$from,'to'=>$to]);
same($list['code'],200,'the owner compares two commits');
same($list['body']['summary']['total'],7,'with the same summary the service built');
same($list['body']['from']['id'],$from,'and the base side it was asked for');
same($list['body']['to']['id'],$to,'and the other side');
ok(!array_key_exists('refs',$list['body']),'the endpoint never sends the internal references');
$diffApi=api($owner,'workspace/compare-diff',['id'=>$pid,'from'=>$from,'to'=>$to,'path'=>'main.py']);
same($diffApi['code'],200,'a file diff is served');
same(array_column($diffApi['body']['lines'],'type'),['context','remove','add','context'],'with the rows the service built');
same(api($stranger,'workspace/compare',['id'=>$pid,'from'=>$from,'to'=>$to])['code'],404,'a foreign project is refused as not found');
same(api($stranger,'workspace/compare-diff',['id'=>$pid,'from'=>$from,'to'=>$to,'path'=>'main.py'])['code'],404,'and so is its file diff');
same(api($owner,'workspace/compare',['id'=>$pid,'from'=>$from,'to'=>$foreignCommit])['code'],404,'a commit of another project is not found');
same(api($owner,'workspace/compare',['id'=>$pid,'from'=>$from,'to'=>$to,'path'=>'main.py'])['code'],200,'an extra parameter is ignored, not trusted');
same(api($owner,'workspace/compare',['id'=>$otherProject,'from'=>$from,'to'=>$to])['code'],404,'a project mismatch is not found');

echo "\nmalformed requests are refused before any query\n";
same(api($owner,'workspace/compare',['id'=>$pid])['code'],422,'missing ids are refused');
same(api($owner,'workspace/compare',['id'=>$pid,'from'=>'abc','to'=>$to])['code'],422,'a non-numeric id is refused');
same(api($owner,'workspace/compare',['id'=>$pid,'from'=>'0','to'=>$to])['code'],422,'a zero id is refused');
same(api($owner,'workspace/compare',['id'=>$pid,'from'=>'-2','to'=>$to])['code'],422,'a negative id is refused');
same(api($owner,'workspace/compare',['id'=>$pid,'from'=>$from,'to'=>$from])['code'],422,'the same commit twice is refused');
same(api($owner,'workspace/compare-diff',['id'=>$pid,'from'=>$from,'to'=>$to])['code'],422,'a diff without a path is refused');
same(api($owner,'workspace/compare-diff',['id'=>$pid,'from'=>$from,'to'=>$to,'path'=>'../x'])['code'],422,'a traversal path is refused at the route');
same(api($owner,'workspace/compare-diff',['id'=>$pid,'from'=>$from,'to'=>$to,'path'=>'nope.py'])['code'],422,'a path outside the comparison is refused');

// ---- 11. Entitlements -----------------------------------------------------
echo "\nthe plan is enforced on the server, not in the panel\n";
$freePid=project($free,['main.py'=>"a\n"],'free-project');
same(entitlement_versions_enabled(['id'=>$free]),false,'the free fixture really has no history');
// The ids are deliberately ones that do not exist for this project: the plan is
// decided before the commits are looked up, so a free account learns nothing.
same(api($free,'workspace/compare',['id'=>$freePid,'from'=>'1','to'=>'2'])['code'],403,'a free account is refused the comparison');
same(api($free,'workspace/compare-diff',['id'=>$freePid,'from'=>'1','to'=>'2','path'=>'main.py'])['code'],403,'and the file diff');
refusedStatus(fn()=>ws_compare_commits($free,$freePid,1,2),403,'the service refuses a free account directly');
refusedStatus(fn()=>ws_compare_file_diff($free,$freePid,1,2,'main.py'),403,'and the diff service too');
same(api($free,'workspace/compare',['id'=>$pid,'from'=>$from,'to'=>$to])['code'],404,'a free account learns nothing about a project it does not own');

// ---- 12. Nothing private leaves the server --------------------------------
echo "\nthe answers name no hash, blob, path or URL\n";
$text=json_encode($list['body'],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
ok(!str_contains($text,'sha256'),'the comparison carries no content hash');
ok(!str_contains($text,'/storage/') && !str_contains($text,'/var/') && !str_contains($text,'/tmp/'),'and no storage or filesystem path');
ok(!str_contains($text,'blob'),'and no blob reference');
ok(!str_contains($text,'http'),'and no URL');
ok(!str_contains($text,'snapshot_json') && !str_contains($text,'files_json'),'and no raw snapshot column');
$diffText=json_encode($diffApi['body'],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
ok(!str_contains($diffText,'sha256') && !str_contains($diffText,'/var/'),'the file diff carries none of them either');
ok(!str_contains($diffText,'data:'),'and no inline data URL');

// ---- 13. XSS-shaped input -------------------------------------------------
echo "\ncontent and names are never treated as markup\n";
$xssPair=pair($owner,['main.py'=>"x\n"],['main.py'=>"<script>alert(1)</script>\n<img src=x onerror=alert(2)>\n"],'xss-project');
$xss=ws_compare_file_diff($owner,$xssPair[0],$xssPair[1],$xssPair[2],'main.py');
$texts=array_column($xss['lines'],'text');
ok(in_array('<script>alert(1)</script>',$texts,true),'the payload is returned as text, not escaped into something else');
ok(in_array('<img src=x onerror=alert(2)>',$texts,true),'and neither is the second one');
$js=(string)file_get_contents(ROOT.'/public/assets/workspace.js');
ok(str_contains($js,'text.textContent = line.text'),'the panel paints diff text with textContent');
ok(str_contains($js,"encodeURIComponent(file.path)"),'and sends a path as a query value, not a fragment');
$badName=['<script>.py'=>"x\n"];
$threw=false;
try { ws_manifest($badName); } catch (InvalidArgumentException $e) { $threw=true; }
ok($threw,'a file name that is markup is not a valid workspace path');

// ---- 14. Bounds and repeatability -----------------------------------------
echo "\na large comparison stays bounded and answers the same twice\n";
$many=[];
for ($i=1;$i<=60;$i++) $many[sprintf('pkg/file%02d.py',$i)]="value = $i\n";
$manyNext=$many;
for ($i=1;$i<=30;$i++) $manyNext[sprintf('pkg/file%02d.py',$i)]="value = ".($i*2)."\n";
[$mp,$mf,$mt]=pair($owner,$many,$manyNext,'many-project');
$manyCmp=ws_compare_commits($owner,$mp,$mf,$mt);
same($manyCmp['summary']['total'],60,'every file of a larger project is classified');
same($manyCmp['summary']['modified'],30,'with the right number of changes');
same($manyCmp['summary']['unchanged'],30,'and the right number of unchanged files');
same($manyCmp['truncated'],false,'a project this size fits the list');
same($manyCmp['files'][0]['status'],'modified','changed files come first');
same($manyCmp['files'][59]['status'],'unchanged','and unchanged files last');
$again=ws_compare_commits($owner,$mp,$mf,$mt);
same(json_encode($again,JSON_THROW_ON_ERROR),json_encode($manyCmp,JSON_THROW_ON_ERROR),'the same pair answers identically twice');
$one=ws_compare_file_diff($owner,$mp,$mf,$mt,'pkg/file01.py');
same($one['available'],true,'one file of the larger project is diffed on request');
same(count($one['lines']),2,'and only its own change is read');
$manyAgain=ws_compare_commits($owner,$mp,$mf,$mt);
same(json_encode($manyAgain,JSON_THROW_ON_ERROR),json_encode($manyCmp,JSON_THROW_ON_ERROR),'reading a diff changes nothing about the comparison');

// ---- 15. T06.1–T06.3 are untouched ---------------------------------------
echo "\ncommit, save, history and the live comparison keep working\n";
$regPid=project($owner,['main.py'=>"r1\n"],'regression-project');
$regFrom=commit($owner,$regPid,'پیش از تغییر');
ws_save($owner,$regPid,revision($regPid),ws_manifest(['main.py'=>blob("r2\n")]));
$regTo=commit($owner,$regPid,'پس از تغییر');
$reg=ws_compare_commits($owner,$regPid,(int)$regFrom['id'],(int)$regTo['id']);
same($reg['summary']['modified'],1,'a save between two commits is what the comparison reports');
same($reg['from']['reference'],ws_version_reference($regFrom),'the base reference is the same one history shows');
same($reg['to']['reference'],ws_version_reference($regTo),'and so is the other side');
$history=ws_version_commits($owner,$regPid,null,20);
same(array_column($history['commits'],'id'),[(int)$regTo['id'],(int)$regFrom['id']],'the history list is unchanged by comparing');
$detail=ws_version_commit_detail($owner,$regPid,(int)$regTo['id']);
same($detail['snapshot']['ok'],true,'a commit detail still verifies its snapshot');
same($detail['message'],'پس از تغییر','and still names the commit');
$live=ws_version_compare($owner,$regPid,(int)$regFrom['id'],0);
ok(is_array($live) && array_key_exists('files',$live),'the existing compare-with-live contract still answers');
same($regFrom['duplicate'],false,'a commit still registers once');
$retry=ws_version_commit($owner,$regPid,revision($regPid),'پس از تغییر',(string)q('SELECT commit_key FROM workspace_versions WHERE id=?',[(int)$regTo['id']])->fetchColumn());
same($retry['duplicate'],true,'and a retry still answers with the commit it wrote');
same(count(ws_version_commits($owner,$regPid,null,20)['commits']),2,'without adding a row');

// ---- 16. Lifecycle --------------------------------------------------------
echo "\nan archived project cannot be compared\n";
$archPid=project($owner,['main.py'=>"a\n"],'archived-project');
$archFrom=commit($owner,$archPid,'اول');
set_files($owner,$archPid,['main.py'=>"b\n"]);
$archTo=commit($owner,$archPid,'دوم');
same(ws_compare_commits($owner,$archPid,(int)$archFrom['id'],(int)$archTo['id'])['summary']['modified'],1,'the comparison works while the project is live');
same(child('archive',$owner,$archPid)['status'],0,'the project was archived');
same(api($owner,'workspace/compare',['id'=>$archPid,'from'=>(string)$archFrom['id'],'to'=>(string)$archTo['id']])['code'],404,'an archived project hides its comparison');

// ---- 17. The panel's contract --------------------------------------------
echo "\nthe rendered panel carries the comparison views\n";
$html=child('render',$owner,$pid)['text'];
if (!str_contains($html,'data-ws-project')) echo '  note  the render child printed: '.substr(preg_replace('/\s+/',' ',$html),0,600)."\n";
ok(str_contains($html,'data-ws-project="'.$pid.'"'),'the editor renders for the project');
ok(str_contains($html,'data-ws-compare'),'the commits panel has a comparison region');
ok(str_contains($html,'data-ws-compare-from aria-label="نسخهٔ پایه"'),'the base version is a labelled select');
ok(str_contains($html,'data-ws-compare-to aria-label="نسخهٔ مقابل"'),'and so is the other side');
ok(str_contains($html,'data-ws-compare-swap aria-label="جابه‌جایی دو نسخه"'),'the two versions can be swapped, with a name');
ok(str_contains($html,'data-ws-compare-go disabled'),'comparing needs an explicit start');
ok(str_contains($html,'data-ws-compare-hint role="status" aria-live="polite"'),'the hint is announced when it changes');
ok(str_contains($html,'role="group" aria-label="فیلتر نوع تغییر"'),'the change filters are a named group');
ok(str_contains($html,'data-ws-compare-diff hidden dir="ltr" role="region"'),'the diff region starts hidden and stays left-to-right');
ok(str_contains($html,'aria-label="تفاوت خط‌به‌خط"'),'and has an accessible name');
// The pins are read from the view, so bumping an asset version cannot leave
// this contract silently checking the old files.
$view=(string)file_get_contents(ROOT.'/src/workspace_views.php');
$cssPin=(bool)preg_match('~workspace\.css\?v=(\d+)~',$view,$cssVersion);
$jsPin=(bool)preg_match('~workspace\.js\?v=(\d+)~',$view,$jsVersion);
ok($cssPin && $jsPin && str_contains($html,'workspace.css?v='.$cssVersion[1]) && str_contains($html,'workspace.js?v='.$jsVersion[1]),'the page loads the current assets');
// T06.5: the panel a reader actually sees. The dock keeps its own density, and
// the two detail actions are real buttons in the markup, not styles on a link.
ok(str_contains($html,'class="ws-pane ws-pane--versions"'),'the history pane carries its own scope class');
ok(str_contains($html,'data-ws-commit-back'),'the commit detail can return to the list');
ok(str_contains($html,'data-ws-commit-compare'),'and start a comparison from the commit it shows');
ok(str_contains($html,'role="region" tabindex="0" aria-label="تفاوت خط‌به‌خط"'),'the diff box takes keyboard focus so it can be scrolled');
$view=(string)file_get_contents(ROOT.'/src/workspace_views.php');
ok(str_contains($view,'data-ws-compare-summary'),'the summary region is rendered');
ok(str_contains($view,'data-ws-compare-files'),'and the changed-file list');
$css=(string)file_get_contents(ROOT.'/public/assets/workspace.css');
// One class, one meaning: the line-by-line viewer and the older side-by-side
// restore preview used to share `.ws-diff-lines`, and the later rule won.
ok(substr_count($css,'.ws-diff-lines{') === 1,'the diff viewer owns its own class');
ok(str_contains($css,'.ws-diff-pairs{'),'and the restore preview has a separate one');
ok(str_contains($css,'.ws-compare__layout{display:grid'),'the comparison lays out in two columns');
ok(str_contains($css,'.ws-compare__layout{grid-template-columns:minmax(0,1fr)}'),'and collapses to one on narrow screens');
ok(str_contains($css,'.ws-diff-view{overflow:auto'),'the diff scrolls inside its own box');
ok(str_contains($css,'.ws-diff-line[data-type=add]'),'added lines are marked by more than colour');
ok(str_contains($css,'.ws-diff-line[data-type=remove]'),'and so are removed ones');
ok(str_contains($css,'.ws-compare__filter:focus-visible'),'the filters show keyboard focus');
ok(str_contains($css,'.ws-diff-line{grid-template-columns:2.4rem 2.4rem 1rem minmax(0,1fr)}'),'the diff gutters narrow on small screens');
ok(str_contains($css,'prefers-reduced-motion'),'and the panel still respects reduced motion');
$cmpJs=(string)file_get_contents(ROOT.'/public/assets/workspace.js');
ok(str_contains($cmpJs,"'/workspace/compare?id='"),'the panel asks for a comparison');
ok(str_contains($cmpJs,"'/workspace/compare-diff?id='"),'and for one file\'s diff');
ok(str_contains($cmpJs,'data-ws-compare-swap'),'and offers the swap control');
ok(str_contains($cmpJs,"changeFilters = [['all','همه']"),'and the change-type filters');
ok(str_contains($cmpJs,'cmpToken'),'and guards against an out-of-order answer');
// The markup is also parsed, not only searched: a region that ended up outside
// the panel, or a select without its hook, would still pass a string test.
$dom=new DOMDocument();
libxml_use_internal_errors(true);
$dom->loadHTML('<?xml encoding="utf-8" ?>'.$html);
libxml_clear_errors();
$xp=new DOMXPath($dom);
ok($xp->query('//*[@data-ws-history-commits]//*[@data-ws-compare]')->length===1,'the comparison lives inside the commits tabpanel');
ok($xp->query('//*[@data-ws-compare]//select[@data-ws-compare-from]')->length===1,'the base select is in the comparison region');
ok($xp->query('//*[@data-ws-compare]//select[@data-ws-compare-to]')->length===1,'and so is the other select');
ok($xp->query('//*[@data-ws-compare]//button[@data-ws-compare-go]')->length===1,'the compare button is a real button');
ok($xp->query('//*[@data-ws-compare]//*[@data-ws-compare-result]')->length===1,'the result region is rendered once');
ok($xp->query('//*[@data-ws-compare]//*[@data-ws-compare-diff]')->length===1,'and the diff region once');
same($xp->query('//*[@data-ws-compare]//label[.//select]')->length,2,'each select has a real label');
// A controller that queries markup the page no longer renders fails silently:
// the panel opens and simply never answers. Every hook it reaches for in this
// region has to exist in the page the script is loaded on.
$ctrlStart=strpos($cmpJs,"root.querySelector('[data-ws-versions-body]')");
$ctrlEnd=strpos($cmpJs,'/* Commit dialog',$ctrlStart);
$ctrl=(string)substr($cmpJs,(int)$ctrlStart,(int)$ctrlEnd-(int)$ctrlStart);
preg_match_all("~querySelector(?:All)?\\(\\s*'\\[([a-z0-9-]+)\\]'~",$ctrl,$hookMatch);
$missing=[];
foreach (array_unique($hookMatch[1]) as $hook) {
    if (preg_match('~\\s'.preg_quote($hook,'~').'(?=[\\s=>])~',$html)!==1) $missing[]=$hook;
}
same($missing,[],'every hook the history controller queries is in the rendered page');

echo "\n";
$finished=true;
if ($fail>0) { echo "$pass passed, $fail failed\n"; exit(1); }
echo "$pass passed, 0 failed\n";
exit(0);
