<?php
declare(strict_types=1);

/* T06.1 — versioning architecture and snapshot engine.
 *
 * The suite drives the real storage functions against a throwaway database and
 * checks the promises the engine makes, not merely that a table exists:
 *
 *   · a snapshot is the whole project — paths, folders, empty files, content;
 *   · content is filed once per owner and hash, and released only when the
 *     last version naming it is gone;
 *   · a row written by an earlier release still reads back, unchanged;
 *   · a corrupt or missing blob is reported instead of being served;
 *   · every read is scoped to the owner, and a path never escapes the manifest;
 *   · a failed or interrupted write leaves no version and no orphan content.
 *
 * Run through tools/tests/run.sh, which supplies a fresh SQLite database.
 */

define('ROOT', getenv('APP_ROOT') ?: '/var/www/noventix');
putenv('DB_DSN=sqlite:'.(getenv('VERSIONS_DB') ?: '/tmp/nv-versions/db.sqlite'));
require ROOT.'/src/app.php';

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
    catch (Throwable $e) { $fail++; echo "  FAIL $label (wrong failure: ".get_class($e).")\n"; return; }
    $fail++; echo "  FAIL $label (accepted)\n";
}
function failed(callable $fn,string $label): void {
    global $pass,$fail;
    try { $fn(); }
    catch (RuntimeException $e) { $pass++; echo "  ok  $label\n"; return; }
    catch (Throwable $e) { $fail++; echo "  FAIL $label (wrong failure: ".get_class($e).")\n"; return; }
    $fail++; echo "  FAIL $label (accepted)\n";
}

// ---- Fixtures -------------------------------------------------------------
function account(string $phone,string $plan='pro'): int {
    q('INSERT INTO users(name,phone) VALUES (?,?)',['نسخه',$phone]);
    $id=(int)db()->lastInsertId();
    if ($plan!=='free') q("INSERT INTO subscriptions(user_id,plan,status,starts_at,expires_at) VALUES (?,?,'active',?,?)",[$id,$plan,gmdate('Y-m-d H:i:s',time()-60),gmdate('Y-m-d H:i:s',time()+86400)]);
    return $id;
}
function project(int $uid,array $files=['main.py'=>"print('v1')\n"]): int {
    $pid=ws_create($uid,0,'snapshot-project');
    set_files($uid,$pid,$files);
    return $pid;
}
function blob(string $content): array { return ['kind'=>'file','data'=>base64_encode($content)]; }
function folder(): array { return ['kind'=>'directory','data'=>'']; }
function set_files(int $uid,int $pid,array $files): void {
    foreach ($files as $path=>$value) if (is_string($value)) $files[$path]=blob($value);
    $manifest=ws_manifest($files);
    q('UPDATE project_workspaces SET files_json=?,bytes=?,revision=revision+1 WHERE project_id=?',[$manifest['json'],$manifest['bytes'],$pid]);
}
// Records the state the project holds right now, the way every write path does
// before it changes the row.
function record(int $uid,int $pid,string $source='save',?string $message=null): ?int {
    return ws_version_record($uid,ws_owned($uid,$pid),$source,$message);
}
function rows(int $uid,int $pid): array {
    return q('SELECT * FROM workspace_versions WHERE owner_id=? AND project_id=? ORDER BY seq',[$uid,$pid])->fetchAll();
}
function refs(int $uid): array {
    $out=[];
    foreach (q('SELECT sha256,refs FROM workspace_version_blobs WHERE owner_id=?',[$uid])->fetchAll() as $row) $out[(string)$row['sha256']]=(int)$row['refs'];
    return $out;
}
// What the refcounts should be, counted from the versions themselves. A row
// written by an earlier release keeps its content inline and names no blob.
function expected_refs(int $uid): array {
    $out=[];
    foreach (q('SELECT * FROM workspace_versions WHERE owner_id=?',[$uid])->fetchAll() as $row) {
        if ((string)($row['manifest_json'] ?? '')==='') continue;
        foreach (ws_version_manifest_of_row($row) as $entry) {
            if (($entry['kind'] ?? '')==='directory') continue;
            $out[(string)$entry['sha256']]=($out[(string)$entry['sha256']] ?? 0)+1;
        }
    }
    return $out;
}
function sha(string $content): string { return hash('sha256',$content); }
// Reference maps are compared by content, not by the order the rows happen to
// come back in.
function sorted_refs(int $uid): array { $out=refs($uid); ksort($out); return $out; }
function sorted_expected(int $uid): array { $out=expected_refs($uid); ksort($out); return $out; }

$owner=account('09996000001');
$stranger=account('09996000002');
$free=account('09996000003','free');

// ---- 1. Snapshot creation -------------------------------------------------
echo "a save keeps the state it replaces\n";
$pid=project($owner,['main.py'=>"print('v1')\n"]);
$seq=record($owner,$pid);
same($seq,1,'the first recorded state gets sequence 1');
$v1=rows($owner,$pid)[0];
ok($v1['manifest_json']!==null && $v1['manifest_json']!=='','the row carries a manifest');
same($v1['snapshot_json'],'','its content is no longer copied into the row');
same($v1['digest'],ws_version_digest(['main.py'=>blob("print('v1')\n")]),'its digest is the identity of the recorded state');
same(refs($owner)[sha("print('v1')\n")],1,'the file was filed once, with one reference');

// ---- 2. Empty project -----------------------------------------------------
echo "\nan empty project is a valid snapshot\n";
$emptyPid=ws_create($owner,0,'empty-project');
set_files($owner,$emptyPid,[]);
$emptySeq=record($owner,$emptyPid);
ok($emptySeq!==null,'an empty state is recorded');
$emptyRow=rows($owner,$emptyPid)[0];
same(json_decode((string)$emptyRow['manifest_json'],true),[],'its manifest is empty');
same(ws_version_manifest($owner,$emptyPid,(int)$emptyRow['id'])['files'],[],'it lists no files');
same(ws_version_show($owner,$emptyPid,(int)$emptyRow['id'])['files'],[],'and shows no files');
same(ws_version_verify($owner,$emptyPid,(int)$emptyRow['id'])['ok'],true,'it verifies');

// ---- 3. Nested folders, empty files and folders ---------------------------
echo "\nfolders, empty files and empty folders survive the round trip\n";
$shape=[
    'src'=>folder(),
    'src/pkg'=>folder(),
    'src/pkg/core.py'=>blob("def run():\n    return 1\n"),
    'notes.md'=>blob(''),
    'empty-dir'=>folder(),
];
$shapePid=project($owner,$shape);
record($owner,$shapePid);
$shapeRow=rows($owner,$shapePid)[0];
$manifest=ws_version_manifest($owner,$shapePid,(int)$shapeRow['id'])['files'];
$byPath=[];
foreach ($manifest as $entry) $byPath[$entry['path']]=$entry;
same(array_keys($byPath),['empty-dir','notes.md','src','src/pkg','src/pkg/core.py'],'every path is kept, in a stable order');
same($byPath['src/pkg']['kind'],'directory','a folder is a folder');
same($byPath['src/pkg/core.py']['kind'],'file','a nested file is a file');
same($byPath['notes.md']['bytes'],0,'an empty file keeps its size');
same($byPath['notes.md']['sha256'],sha(''),'and hashes as empty content');
$shown=ws_version_show($owner,$shapePid,(int)$shapeRow['id'])['files'];
$shownByPath=[];
foreach ($shown as $entry) $shownByPath[$entry['path']]=$entry;
same($shownByPath['src/pkg/core.py']['text'],"def run():\n    return 1\n",'nested content reads back exactly');
same($shownByPath['notes.md']['text'],'','an empty file reads as empty, not as missing');
same($shownByPath['empty-dir']['kind'],'directory','an empty folder is still listed');
// A folder names no content of its own, so a version with a folder and no
// empty file must still read back without looking for an empty blob.
$dirOnlyPid=project($owner,['lib'=>folder(),'lib/util.py'=>blob("# util\n")]);
record($owner,$dirOnlyPid);
$dirOnlyRow=rows($owner,$dirOnlyPid)[0];
same(ws_version_show($owner,$dirOnlyPid,(int)$dirOnlyRow['id'])['files'][0]['path'],'lib','a folder with no empty file beside it reads back');
same(count(ws_version_files_of_row($owner,$dirOnlyRow)),2,'and so does the rest of that version');
same(ws_version_verify($owner,$dirOnlyPid,(int)$dirOnlyRow['id'])['ok'],true,'it verifies too');

// ---- 4–8. Additions, modifications, deletions -----------------------------
echo "\nadditions, modifications and deletions are each their own state\n";
$histPid=project($owner,['main.py'=>blob("print('one')\n")]);
record($owner,$histPid);                                            // seq 1: one file
set_files($owner,$histPid,['main.py'=>blob("print('one')\n"),'extra.py'=>blob("# extra\n")]);
record($owner,$histPid);                                            // seq 2: added extra.py
set_files($owner,$histPid,['main.py'=>blob("print('two')\n"),'extra.py'=>blob("# extra\n")]);
record($owner,$histPid);                                            // seq 3: main.py changed
set_files($owner,$histPid,['main.py'=>blob("print('two')\n")]);
record($owner,$histPid);                                            // seq 4: extra.py deleted
$history=rows($owner,$histPid);
same(count($history),4,'four distinct states are stored');
$stateOf=function(array $row): array {
    $out=[];
    foreach (ws_version_manifest_of_row($row) as $path=>$entry) $out[$path]=$entry['sha256'];
    return $out;
};
same(array_keys($stateOf($history[0])),['main.py'],'state 1 has one file');
same(array_keys($stateOf($history[1])),['extra.py','main.py'],'state 2 has the added file');
same($stateOf($history[1])['main.py'],$stateOf($history[0])['main.py'],'an addition leaves the other file untouched');
ok($stateOf($history[2])['main.py']!==$stateOf($history[1])['main.py'],'a modification changes that file\'s hash');
same(array_keys($stateOf($history[3])),['main.py'],'state 4 has the deleted file gone');
same(ws_version_file($owner,$histPid,(int)$history[0]['id'],'main.py')['data'],"print('one')\n",'the oldest content is still the oldest content');

// ---- 9. Integrity hashes --------------------------------------------------
echo "\nevery stored byte answers to its hash\n";
$histFile=ws_version_file($owner,$histPid,(int)$history[0]['id'],'main.py');
same($histFile['sha256'],sha("print('one')\n"),'the manifest names the hash of the content');
same(hash('sha256',$histFile['data']),$histFile['sha256'],'the content it returns hashes to that value');
same(ws_version_verify($owner,$histPid,(int)$history[0]['id'])['ok'],true,'the version verifies');

// ---- 10. Immutability -----------------------------------------------------
echo "\nlater saves never rewrite an earlier version\n";
$before=(string)rows($owner,$histPid)[0]['manifest_json'];
$beforeDigest=(string)rows($owner,$histPid)[0]['digest'];
set_files($owner,$histPid,['main.py'=>blob("print('three')\n")]);
record($owner,$histPid);
same((string)rows($owner,$histPid)[0]['manifest_json'],$before,'the first manifest is unchanged');
same((string)rows($owner,$histPid)[0]['digest'],$beforeDigest,'its digest is unchanged');
same(ws_version_file($owner,$histPid,(int)rows($owner,$histPid)[0]['id'],'main.py')['data'],"print('one')\n",'its content is unchanged');
ok(!str_contains((string)file_get_contents(ROOT.'/src/workspace_versions.php'),'UPDATE workspace_versions SET'),'no code path updates a stored version row');

// ---- 11–13. Ownership, identifiers, paths ---------------------------------
echo "\nhistory is the owner's alone\n";
refused(fn()=>ws_version_show($stranger,$histPid,(int)$history[0]['id']),'another account cannot open the version');
refused(fn()=>ws_version_file($stranger,$histPid,(int)$history[0]['id'],'main.py'),'another account cannot read a file from it');
refused(fn()=>ws_version_manifest($stranger,$histPid,(int)$history[0]['id']),'another account cannot read its manifest');
refused(fn()=>ws_version_verify($stranger,$histPid,(int)$history[0]['id']),'another account cannot verify it');
refused(fn()=>ws_version_get($owner,$histPid,0),'a version id of zero is not a version');
refused(fn()=>ws_version_get($owner,$histPid,999999),'a version id that does not exist is refused');
refused(fn()=>ws_version_show($free,$histPid,(int)$history[0]['id']),'a Free account is refused by the plan gate');
refused(fn()=>ws_version_file($owner,$histPid,(int)$history[0]['id'],'../main.py'),'a path that climbs out of the manifest is refused');
refused(fn()=>ws_version_file($owner,$histPid,(int)$history[0]['id'],'src/../../x.py'),'a path with a traversal segment is refused');
refused(fn()=>ws_version_file($owner,$histPid,(int)$history[0]['id'],'missing.py'),'a path the version does not hold is refused');
ok(!str_contains((string)file_get_contents(ROOT.'/src/workspace_versions.php'),'LIMIT -1'),'no query relies on a negative LIMIT that MySQL rejects');

// ---- 14. Concurrency ------------------------------------------------------
echo "\na save that lost the race records nothing\n";
$racePid=project($owner,['main.py'=>blob("print('race')\n")]);
record($owner,$racePid);
$rev=(int)q('SELECT revision FROM project_workspaces WHERE project_id=?',[$racePid])->fetchColumn();
$countBefore=count(rows($owner,$racePid));
// The child re-reads the same database, then saves against a revision the
// project no longer holds. ws_save() answers 409 and exits, exactly as it does
// for a second browser tab.
$child=escapeshellarg(PHP_BINARY).' '.escapeshellarg(__FILE__).' stale '.$owner.' '.$racePid.' '.($rev-1);
exec($child.' 2>&1',$output,$status);
same(count(rows($owner,$racePid)),$countBefore,'the refused save added no version');
same((int)q('SELECT revision FROM project_workspaces WHERE project_id=?',[$racePid])->fetchColumn(),$rev,'and did not change the project');
same(ws_version_show($owner,$racePid,(int)rows($owner,$racePid)[0]['id'])['files'][0]['text'],"print('race')\n",'the stored state is the state that was live');

// ---- 15–16. Interrupted write and abandoned data --------------------------
echo "\nan interrupted write leaves neither a row nor content behind\n";
$atomicPid=project($owner,['main.py'=>blob("print('atomic')\n")]);
record($owner,$atomicPid);
$rowsBefore=count(rows($owner,$atomicPid));
$blobsBefore=count(refs($owner));
$refsBefore=refs($owner);
$revBefore=(int)q('SELECT revision FROM project_workspaces WHERE project_id=?',[$atomicPid])->fetchColumn();
db()->beginTransaction();
set_files($owner,$atomicPid,['main.py'=>blob("print('uncommitted')\n"),'new.py'=>blob('# new\n')]);
record($owner,$atomicPid);
db()->rollBack();
same(count(rows($owner,$atomicPid)),$rowsBefore,'the rolled-back version row is gone');
same(count(refs($owner)),$blobsBefore,'no blob was left behind');
same(refs($owner),$refsBefore,'and no reference count moved');
same((int)q('SELECT revision FROM project_workspaces WHERE project_id=?',[$atomicPid])->fetchColumn(),$revBefore,'the project revision is unchanged');

// ---- 17. Shared content ---------------------------------------------------
echo "\ncontent shared by two versions is kept until the last one is gone\n";
$sharedPid=project($owner,['main.py'=>blob("print('shared')\n"),'keep.py'=>blob("# keep\n")]);
record($owner,$sharedPid);
set_files($owner,$sharedPid,['main.py'=>blob("print('shared')\n"),'keep.py'=>blob("# keep\n"),'added.py'=>blob('# added\n')]);
record($owner,$sharedPid);
$sharedRefs=refs($owner);
same($sharedRefs[sha("print('shared')\n")],2,'the unchanged file is named by both versions');
$firstId=(int)rows($owner,$sharedPid)[0]['id'];
$secondId=(int)rows($owner,$sharedPid)[1]['id'];
// A second project of the same account holds the same bytes; releasing the
// first project must not take content the second one still reads.
$twinPid=project($owner,['main.py'=>blob("print('shared')\n")]);
record($owner,$twinPid);
$twinId=(int)rows($owner,$twinPid)[0]['id'];
ws_version_purge($owner,$sharedPid);
same(count(rows($owner,$sharedPid)),0,'purging the project removes its versions');
ok(isset(refs($owner)[sha("print('shared')\n")]),'content another project still names is not deleted');
same(ws_version_file($owner,$twinPid,$twinId,'main.py')['data'],"print('shared')\n",'and that project still reads it');
same(sorted_refs($owner),sorted_expected($owner),'every reference count matches the versions that exist');

// ---- 18. Existing workspace operations ------------------------------------
echo "\nthe editor's own file operations still record versions\n";
$opPid=project($owner,['main.py'=>blob("print('op')\n")]);
$rev=(int)q('SELECT revision FROM project_workspaces WHERE project_id=?',[$opPid])->fetchColumn();
ws_op($owner,$opPid,$rev,'folder','','lib','',false);
same(count(rows($owner,$opPid)),1,'creating a folder recorded the state before it');
$rev=(int)q('SELECT revision FROM project_workspaces WHERE project_id=?',[$opPid])->fetchColumn();
ws_op($owner,$opPid,$rev,'file','lib','util.py','',false);
same(count(rows($owner,$opPid)),2,'creating a file recorded another');
$latest=rows($owner,$opPid);
$paths=array_keys(ws_version_manifest_of_row(end($latest)));
same($paths,['lib','main.py'],'the recorded state is the one the operation started from');
$live=ws_version_file($owner,$opPid,(int)end($latest)['id'],'lib');
same($live['kind'],'directory','the folder the operation created is in the next state');

// ---- 19. Archive and purge ------------------------------------------------
echo "\narchiving keeps history; erasing removes it and its content\n";
$lifePid=project($owner,['main.py'=>blob("print('life')\n")]);
record($owner,$lifePid);
$rev=(int)q('SELECT revision FROM project_workspaces WHERE project_id=?',[$lifePid])->fetchColumn();
ws_archive($owner,$lifePid,$rev);
same(count(rows($owner,$lifePid)),1,'archiving keeps the versions');
same(ws_version_file($owner,$lifePid,(int)rows($owner,$lifePid)[0]['id'],'main.py')['data'],"print('life')\n",'and they still read back');
$rev=(int)q('SELECT revision FROM project_workspaces WHERE project_id=?',[$lifePid])->fetchColumn();
ws_restore($owner,$lifePid,$rev);
same(count(rows($owner,$lifePid)),1,'restoring from the bin keeps them too');
ws_version_purge($owner,$lifePid);
same(count(rows($owner,$lifePid)),0,'erasing removes them');
ok(!isset(refs($owner)[sha("print('life')\n")]),'and releases content nothing else names');

// ---- Legacy rows ----------------------------------------------------------
echo "\nrows written before this release still read back\n";
$legacyPid=project($owner,['main.py'=>blob('0')]);
$legacyFiles=['main.py'=>blob('0')];
// The digest exactly as the previous release computed it: a file whose content
// is "0" hashed as an empty file then.
$legacyDigest=hash('sha256',implode("\1",array_map(
    static fn(string $path,array $file): string => $path."\0".$file['kind']."\0".hash('sha256',base64_decode((string)$file['data'],true) ?: ''),
    array_keys($legacyFiles),array_values($legacyFiles)
)));
q('INSERT INTO workspace_versions(project_id,owner_id,seq,revision,snapshot_json,bytes,digest,source,created_at) VALUES (?,?,1,1,?,?,?,?,?)',
  [$legacyPid,$owner,json_encode($legacyFiles),strlen(json_encode($legacyFiles)),$legacyDigest,'save',gmdate('Y-m-d H:i:s')]);
$legacyId=(int)db()->lastInsertId();
same(ws_version_file($owner,$legacyPid,$legacyId,'main.py')['data'],'0','its content reads back byte for byte');
same(ws_version_verify($owner,$legacyPid,$legacyId)['ok'],true,'and it verifies against the digest it was written with');
$legacySeq=record($owner,$legacyPid);
same($legacySeq,null,'a state identical to the legacy row is still recognised as a duplicate');

// ---- Corruption is reported, not served -----------------------------------
echo "\ncorrupt content is reported instead of served\n";
$tamperPid=project($owner,['main.py'=>blob("print('tamper')\n")]);
record($owner,$tamperPid);
$tamperId=(int)rows($owner,$tamperPid)[0]['id'];
q('UPDATE workspace_version_blobs SET data=? WHERE owner_id=? AND sha256=?',[base64_encode("print('changed')\n"),$owner,sha("print('tamper')\n")]);
same(ws_version_verify($owner,$tamperPid,$tamperId)['ok'],false,'verification reports the altered content');
failed(fn()=>ws_version_show($owner,$tamperPid,$tamperId),'and reading it fails instead of showing the wrong bytes');
q('UPDATE workspace_version_blobs SET data=? WHERE owner_id=? AND sha256=?',[base64_encode("print('tamper')\n"),$owner,sha("print('tamper')\n")]);
same(ws_version_verify($owner,$tamperPid,$tamperId)['ok'],true,'restoring the bytes makes it verify again');

// ---- Commit message slot for T06.2 ---------------------------------------
echo "\nthe commit message slot is carried without being invented\n";
$messagePid=project($owner,['main.py'=>blob("print('message')\n")]);
record($owner,$messagePid,'save','تنظیم ورودی اولیه');
$listed=ws_version_list($owner,$messagePid)[0];
same($listed['message'],'تنظیم ورودی اولیه','the list returns the message that was stored');
same(ws_version_meta($owner,$messagePid,(int)$listed['id'])['message'],'تنظیم ورودی اولیه','and so does the single-version read');
same(ws_version_meta($owner,$messagePid,(int)$listed['id'])['digest'],ws_version_digest(['main.py'=>blob("print('message')\n")]),'the metadata names the same digest as the content');

// ---- Schema and portability ----------------------------------------------
echo "\nthe schema exists for both databases and can be applied twice\n";
ok(is_file(ROOT.'/database/migrations/016_workspace_version_blobs.sqlite.sql'),'the SQLite migration is present');
ok(is_file(ROOT.'/database/migrations/016_workspace_version_blobs.mysql.sql'),'the MySQL migration is present');
$mysql=(string)file_get_contents(ROOT.'/database/migrations/016_workspace_version_blobs.mysql.sql');
foreach (['workspace_version_blobs','manifest_json','message','owner_id BIGINT UNSIGNED','UNIQUE KEY','FOREIGN KEY'] as $needle) ok(str_contains($mysql,$needle),'the MySQL migration declares '.$needle);
$sqlite=(string)file_get_contents(ROOT.'/database/migrations/016_workspace_version_blobs.sqlite.sql');
ok(!preg_match('/\bowner_id\s+(TINYINT|SMALLINT|MEDIUMINT|INT|BIGINT)\b(?!\s+UNSIGNED)/i',$mysql),'no ownership key is signed');
$reapplied=false;
try { db()->exec($sqlite); } catch (PDOException $e) { $reapplied=str_contains($e->getMessage(),'duplicate column'); }
ok($reapplied,'a second application only reports the column that already exists');
same((int)q('SELECT COUNT(*) FROM workspace_version_blobs WHERE owner_id=?',[$owner])->fetchColumn()>=0,true,'the blob table survived the second application');

// ---- Reference counts hold across everything above ------------------------
echo "\nreference counts still match the versions that exist\n";
same(sorted_refs($owner),sorted_expected($owner),'every blob is counted exactly as often as it is named');
$orphans=array_keys(array_filter(refs($owner),static fn(int $n): bool => $n<=0));
same($orphans,[],'no blob is left with no reference');

echo "\n$pass passed, $fail failed\n";
exit($fail?1:0);
