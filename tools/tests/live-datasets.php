<?php
// A live check of the dataset library against the real Hub. It is not part of
// the default suite because it needs the internet and an anonymous Hub quota;
// run it with NV_LIVE_HUB=1 (tools/tests/run.sh does this when the variable is
// set). The database and the private dataset store are throwaway, so the site's
// own data is never touched.
//
// What it proves, in order: search offers only datasets with a real importable
// file; the chosen dataset is downloaded, checksummed and attached to the
// project; the editor can save the project without losing it; the imported
// files are read-only; and a repeated request does not import them twice.

define('ROOT', getenv('APP_ROOT') ?: '/var/www/noventix');
$dbPath=getenv('LIVE_DATASETS_DB') ?: '/tmp/nt-live-datasets/db.sqlite';
@mkdir(dirname($dbPath),0770,true);
@unlink($dbPath);
$pdo=new PDO('sqlite:'.$dbPath);
$pdo->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
$pdo->exec((string)file_get_contents(ROOT.'/database/schema.sqlite.sql'));
foreach (glob(ROOT.'/database/migrations/*.sqlite.sql') ?: [] as $migration) {
    try { $pdo->exec((string)file_get_contents($migration)); } catch (Throwable $e) { }
}
$pdo=null;
putenv('DB_DSN=sqlite:'.$dbPath);
require ROOT.'/src/app.php';

function ok(string $m): void { echo "  ok  $m\n"; }
function bad(string $m): never { fwrite(STDERR,"FAIL: $m\n"); exit(1); }
function same($got,$want,string $what): void { if ($got!==$want) bad("$what: got ".var_export($got,true).', expected '.var_export($want,true)); ok($what); }
function truthy($got,string $what): void { if (!$got) bad($what); ok($what); }

q('INSERT INTO users(name,phone) VALUES (?,?)',['live-probe','09991000001']);
$uid=(int)db()->lastInsertId();
q("INSERT INTO subscriptions(user_id,plan,status,starts_at,expires_at) VALUES (?,?,'active',?,?)",[$uid,'pro',gmdate('Y-m-d H:i:s',time()-60),gmdate('Y-m-d H:i:s',time()+86400)]);
$pid=ws_create($uid,0,'dataset-live-probe');
$created=[];

try {
    echo "search — only datasets with a file this runtime can store\n";
    $search=hf_search('iris',0);
    truthy(count($search['datasets'])>0,'the Hub returns at least one compatible dataset');
    foreach ($search['datasets'] as $dataset) {
        truthy(($dataset['importable_files'] ?? 0)>=1,$dataset['id'].' has an importable file');
        truthy(($dataset['importable_bytes'] ?? 0)>0 && $dataset['importable_bytes']<=HF_IMPORT_BYTES,$dataset['id'].' fits the per-import ceiling');
        same($dataset['compatible'] ?? null,true,$dataset['id'].' is marked compatible');
    }
    $incompatible='hflqf88888/IRIS-OPD-data';
    try {
        $refused=hf_detail($incompatible);
        same(count($refused['files']),0,'a 224 GB dataset with no small text file has nothing to import');
        truthy(!in_array($incompatible,array_column($search['datasets'],'id'),true),'and it is absent from the search results');
    } catch (HfError|InvalidArgumentException $e) {
        echo "  skip  the known oversized dataset is no longer reachable\n";
    }

    echo "\ndetail — the file list the reader chooses from\n";
    $dataset=$search['datasets'][0];
    $detail=hf_detail($dataset['id']);
    same($detail['id'],$dataset['id'],'detail answers for the chosen dataset');
    same(count($detail['files']),$dataset['importable_files'],'detail lists exactly the files search promised');
    foreach ($detail['files'] as $file) truthy($file['size']<=WS_FILE_BYTES,$file['path'].' is inside the workspace file ceiling');
    $chosen=array_slice(array_column($detail['files'],'path'),0,2);
    truthy(count($chosen)>=1,'there is something to import');

    echo "\nimport — the file really lands in the project\n";
    $job=hf_begin($uid,$pid,$detail['id'],$detail['revision'],$chosen);
    $steps=0;
    while ($job['state']==='downloading' && $steps++<20) $job=hf_step($uid,$job['id']);
    same($job['state'],'succeeded','the import finishes with a verified checksum: '.($job['error'] ?? ''));
    same($job['completed_files'],count($chosen),'every chosen file was written');
    $created[]=$job['id'];
    $refs=hf_refs($pid);
    same(count($refs),count($chosen),'the project references the imported files');
    $manifest=json_decode(q('SELECT files_json FROM project_workspaces WHERE project_id=?',[$pid])->fetchColumn(),true);
    $material=hf_materialize($pid,$manifest+$refs);
    foreach ($detail['files'] as $file) if (in_array($file['path'],$chosen,true)) {
        $path='datasets/'.$job['id'].'/'.$file['path'];
        truthy(isset($material[$path]),$path.' opens from the project');
        same(strlen((string)base64_decode($material[$path]['data'],true)),$file['size'],$path.' holds exactly the source bytes');
    }

    echo "\nsave — the editor keeps the dataset when it writes the project\n";
    $row=ws_owned($uid,$pid);
    $limits=ws_limits(ws_user_limits($uid));
    ws_save($uid,$pid,(int)$row['revision'],ws_manifest($material,$limits['file'],$limits['project']));
    same(count(hf_refs($pid)),count($chosen),'the dataset survives a normal project save');
    $_POST=[];
    try { ws_op($uid,$pid,(int)ws_owned($uid,$pid)['revision'],'delete','','datasets/'.$job['id'].'/'.$chosen[0],'',false); bad('a dataset file was deleted'); }
    catch (InvalidArgumentException $e) { ok('a dataset file is read-only in the explorer'); }

    echo "\nrepeat — a second request does not import the same files again\n";
    $again=hf_begin($uid,$pid,$detail['id'],$detail['revision'],$chosen);
    same($again['id'],$job['id'],'the same selection answers with the same import');
    same((int)q('SELECT COUNT(*) FROM workspace_dataset_imports WHERE project_id=?',[$pid])->fetchColumn(),1,'no second import row was written');
    if (count($detail['files'])>count($chosen)) {
        try {
            hf_begin($uid,$pid,$detail['id'],$detail['revision'],[$detail['files'][count($chosen)]['path'],$chosen[0]]);
            bad('a file already imported was accepted again');
        } catch (InvalidArgumentException $e) { ok('a file already in the project is refused, not duplicated'); }
    }
    echo "\nlive dataset check passed\n";
} finally {
    foreach (hf_imports($pid) as $import) {
        try { hf_erase($import); } catch (Throwable $e) { }
    }
    q('DELETE FROM workspace_dataset_imports WHERE project_id=?',[$pid]);
    q('DELETE FROM workspace_versions WHERE project_id=?',[$pid]);
    q('DELETE FROM project_workspaces WHERE project_id=?',[$pid]);
    q('DELETE FROM projects WHERE id=?',[$pid]);
    q('DELETE FROM subscriptions WHERE user_id=?',[$uid]);
    q('DELETE FROM users WHERE id=?',[$uid]);
    @unlink($dbPath);
}
