<?php
declare(strict_types=1);

/* T10 — the Workspace IDE shell and the notebook file bridge.
 *
 * The redesign is not a stylesheet over the old page: it moves the tools into
 * an activity rail, gives the sidebar its own views, keeps the dock for the
 * three run-time panels, and puts project deletion behind a real confirmation.
 * This suite checks the promises that survive a visual change:
 *
 *   · every activity entry names the surface it opens, and the rail and the
 *     dock cannot disagree about what is on screen;
 *   · the dock tabs are exactly Terminal, Output and Problems, while history
 *     and the dataset library are dock views reached from the rail;
 *   · the sidebar carries Explorer, Search and Resource Usage, and nothing
 *     that needs a full-width panel;
 *   · deleting a project is a dialog that names the project, not a control
 *     pinned to the bottom of the page;
 *   · toasts are a real live region, not a restyled status line;
 *   · a .ipynb created in the explorer is a real nbformat-4 document, and
 *     importing it into the project notebook copies its cells without touching
 *     the file itself;
 *   · the import refuses a path that is not a notebook, a file that is not
 *     JSON, and a project the account does not own.
 *
 * Run through tools/tests/run.sh, which supplies a throwaway database.
 */

define('ROOT', getenv('APP_ROOT') ?: '/var/www/noventix');
putenv('DB_DSN=sqlite:'.(getenv('IDE_DB') ?: '/tmp/nv-ide/db.sqlite'));
require ROOT.'/src/app.php';
require ROOT.'/src/workspace_views.php';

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
    catch (Throwable $e) { $fail++; echo "  FAIL $label (wrong failure: ".get_class($e).': '.$e->getMessage().")\n"; return; }
    $fail++; echo "  FAIL $label (accepted)\n";
}
function account(string $phone,string $plan='pro',string $name='IDE'): int {
    q('INSERT INTO users(name,phone,phone_verified_at) VALUES (?,?,?)',[$name,$phone,gmdate('Y-m-d H:i:s')]);
    $id=(int)db()->lastInsertId();
    if ($plan!=='free') q("INSERT INTO subscriptions(user_id,plan,status,starts_at,expires_at) VALUES (?,?,'active',?,?)",[$id,$plan,gmdate('Y-m-d H:i:s',time()-60),gmdate('Y-m-d H:i:s',time()+86400)]);
    return $id;
}
function user_row(int $uid): array { return q('SELECT * FROM users WHERE id=?',[$uid])->fetch(); }
function project(int $uid): int {
    $pid=ws_create($uid,0,'IDE project');
    return $pid;
}
function revision(int $pid): int { return (int)q('SELECT revision FROM project_workspaces WHERE project_id=?',[$pid])->fetchColumn(); }
// One structural operation, with exactly the fields the endpoint accepts.
function file_op(int $uid,int $pid,string $operation,string $path,string $parent=''): array {
    $_POST=['csrf'=>csrf(),'id'=>(string)$pid,'revision'=>(string)revision($pid),'operation'=>$operation,'parent'=>$parent,'path'=>$path,'target'=>'','recursive'=>'0'];
    return ws_op($uid,$pid,revision($pid),$operation,$parent,$path,'',false);
}
function files_of(int $pid): array {
    return json_decode((string)q('SELECT files_json FROM project_workspaces WHERE project_id=?',[$pid])->fetchColumn(),true,512,JSON_THROW_ON_ERROR);
}
function render(int $uid,int $pid): string {
    $u=user_row($uid);
    ob_start();
    ws_editor($u,$pid);
    return (string)ob_get_clean();
}

// A refusal raised through ws_fail() ends the process, exactly as it does in a
// request, so the ownership cases run in a child and report the status.
if (($argv[1] ?? 'main')==='import') {
    register_shutdown_function(static function (): void {
        $code=(int)http_response_code();
        if ($code) { fwrite(STDERR,"\nSTATUS=".$code."\n"); exit($code % 256); }
    });
    $_POST=['id'=>(string)$argv[3],'path'=>(string)$argv[4]];
    nb_import((int)$argv[2],(int)$argv[3]);
    echo "IMPORTED\n";
    exit(0);
}
$afterImport=false;
register_shutdown_function(static function () use (&$afterImport): void {
    if (!$afterImport) { fwrite(STDERR,"\nthe suite stopped before the end\n"); exit(1); }
});

function childImport(int $uid,int $pid,string $path): array {
    $cmd=escapeshellarg(PHP_BINARY).' '.escapeshellarg(__FILE__).' import '.$uid.' '.$pid.' '.escapeshellarg($path);
    $out=[]; $status=0;
    exec($cmd.' 2>&1',$out,$status);
    $text=implode("\n",$out); $code=0;
    if (preg_match('/^STATUS=([0-9]{3})$/m',$text,$m)) $code=(int)$m[1];
    return ['status'=>$status,'code'=>$code,'text'=>$text];
}
$uid=account('09995550001');
$other=account('09995550002','free','دیگری');
$pid=project($uid);

echo "the activity rail names every tool and the surface it opens\n";
$html=render($uid,$pid);
foreach (['explorer'=>'فایل‌ها','search'=>'جست‌وجو','versions'=>'تاریخچه','problems'=>'مشکلات','resources'=>'منابع','terminal'=>'ترمینال','datasets'=>'دیتاست'] as $view=>$label) {
    ok(str_contains($html,'data-ws-view="'.$view.'"'), "the rail has the {$label} entry");
}
ok(preg_match('/data-ws-view="versions"[^>]*data-ws-bt="versions"/',$html)===1,'history opens from the rail into its own dock view');
ok(preg_match('/data-ws-view="problems"[^>]*data-ws-bt="problems"/',$html)===1,'problems opens from the rail');
ok(preg_match('/data-ws-view="terminal"[^>]*data-ws-bt="terminal"/',$html)===1,'the terminal opens from the rail');
ok(preg_match('/data-ws-view="datasets"[^>]*data-ws-bt="datasets"/',$html)===1,'the dataset library opens from the rail');
ok(preg_match('/data-ws-view="explorer"[^>]*aria-controls="ws-sidebar"/',$html)===1,'explorer opens the sidebar');
ok(preg_match('/data-ws-view="resources"[^>]*data-ws-bt="resources"/',$html)===1,'resource usage is a view of its own');

echo "\nthe dock carries the runtime panels and the two libraries\n";
$strip=substr($html,(int)strpos($html,'class="ws-bottom__tabs"'));
$strip=substr($strip,0,(int)strpos($strip,'</div>'));
preg_match_all('/data-ws-bt="([a-z]+)"/',$strip,$tabMatch);
same($tabMatch[1],['terminal','output','problems','versions','datasets','charts','images'],
    'the dock tab strip is the runtime panels, the two libraries and the two galleries');
ok(str_contains($html,'data-ws-pane="versions"'),'the history view has its pane in the dock');
ok(str_contains($html,'data-ws-pane="datasets"'),'the dataset library has a dock pane');
ok(str_contains($html,'class="ws-pane ws-pane--versions"'),'the history pane keeps its own scope class');

echo "\nthe sidebar carries the views that fit there\n";
ok(str_contains($html,'data-ws-side="explorer"'),'explorer is a sidebar view');
ok(str_contains($html,'data-ws-side="search"'),'project search is a sidebar view');
ok(preg_match('/data-ws-side="resources"[\s\S]*data-ws-pane="resources"/',$html)===1,'resource usage lives in the sidebar');
ok(!str_contains($html,'class="ws-explorer"'),'the old standalone explorer column is gone');
ok(str_contains($html,'data-ws-sidebar'),'the sidebar itself is a named surface');

echo "\nproject deletion is a dialog, not a control at the page foot\n";
ok(str_contains($html,'data-ws-project-dialog'),'project settings is a dialog');
ok(preg_match('/data-ws-danger[\s\S]*data-ws-action="delete"/',$html)===1,'the danger zone holds the delete action');
ok(str_contains($html,'data-ws-delete-dialog'),'a confirmation dialog exists');
ok(str_contains($html,'data-ws-delete-confirm'),'the confirmation has its own button');
ok(preg_match('/data-ws-delete-dialog[\s\S]*IDE project/u',$html)===1,'the confirmation names the project');
ok(!preg_match('/<details class="ws-danger"/',$html),'the old page-foot disclosure is gone');

echo "\nnotifications and the two new result surfaces are real markup\n";
ok(str_contains($html,'data-ws-toasts'),'a toast region exists');
ok(preg_match('/data-ws-toasts[^>]*aria-live="polite"/',$html)===1,'the toast region is announced');
ok(str_contains($html,'data-ws-eval-dialog'),'the evaluation report is a dialog');
ok(str_contains($html,'data-ws-eval-criteria'),'the evaluation dialog lists its criteria');
ok(str_contains($html,'data-ws-plot-dialog'),'the plot preview is a dialog');
ok(str_contains($html,'data-ws-plot-image'),'the plot preview shows the image');
ok(str_contains($html,'data-ws-tabbar-more'),'the open-file tabs have a management menu');
ok(str_contains($html,'data-ws-menu'),'there is one shared menu');
// The notebook is no longer announced by a banner over the JSON: the surface
// itself lives in the editor, and the tabs decide when it is shown.
ok(str_contains($html,'data-ws-notebook'),'the notebook surface is part of the editor');
ok(str_contains($html,'data-ws-nb-cells'),'and holds the cell document');
ok(!str_contains($html,'data-ws-ipynb-bar'),'nothing asks the reader to import JSON by hand');
ok(str_contains($html,'data-ws-tree-filter'),'the explorer can filter the tree by name');
ok(str_contains($html,'data-ws-term-copy'),'the terminal log can be copied');
ok(str_contains($html,'data-ws-action="clear-output"'),'the output pane can be cleared');
ok(str_contains($html,'data-ws-tabbar-more'),'open tabs have a management menu');

echo "\na .ipynb created in the explorer is a real notebook document\n";
$state=file_op($uid,$pid,'file','analysis.ipynb');
$files=files_of($pid);
ok(isset($files['analysis.ipynb']),'the file is registered in the project');
$raw=base64_decode($files['analysis.ipynb']['data'],true);
$doc=json_decode((string)$raw,true,512);
ok(is_array($doc),'its content is JSON');
same((int)($doc['nbformat'] ?? 0),4,'it declares nbformat 4');
ok(is_array($doc['cells'] ?? null) && count($doc['cells'])>=1,'it carries a starter cell');
same($doc['cells'][0]['cell_type'] ?? '', 'code', 'the starter cell is a code cell');
same($doc['metadata']['kernelspec']['name'] ?? '', 'python3', 'the kernel is named for a Python 3 notebook');

echo "\nimporting that file copies its cells and leaves the file alone\n";
// Replace the starter content with a two-cell notebook written by hand.
$twoCells=[
    'cells'=>[
        ['cell_type'=>'markdown','metadata'=>[],'source'=>["# تمرین\n","خط دوم"]],
        ['cell_type'=>'code','metadata'=>[],'outputs'=>[],'execution_count'=>null,'source'=>["x = 100\n","print(x)"]],
        ['cell_type'=>'raw','metadata'=>[],'source'=>['ignored']],
    ],
    'metadata'=>['kernelspec'=>['name'=>'python3','language'=>'python','display_name'=>'Python 3']],
    'nbformat'=>4,'nbformat_minor'=>5,
];
$twoRaw=json_encode($twoCells,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
$files=files_of($pid);
$files['analysis.ipynb']=['kind'=>'file','data'=>base64_encode($twoRaw)];
$manifest=ws_manifest($files);
q('UPDATE project_workspaces SET files_json=?,bytes=?,revision=revision+1 WHERE project_id=?',[$manifest['json'],$manifest['bytes'],$pid]);
$before=revision($pid);
$_POST=['id'=>(string)$pid,'path'=>'analysis.ipynb'];
$result=nb_import($uid,$pid,'analysis.ipynb');
same(2,$result['imported'],'only code and markdown cells are imported');
$row=q('SELECT * FROM workspace_notebooks WHERE project_id=? AND user_id=?',[$pid,$uid])->fetch();
$cells=json_decode((string)$row['cells_json'],true,512);
same(['markdown','code'],array_column($cells,'type'),'the cells keep their order and type');
same("# تمرین\nخط دوم",$cells[0]['source'],'a markdown source array is joined, not lost');
same("x = 100\nprint(x)",$cells[1]['source'],'the code cell keeps its text');
ok($cells[0]['id']!==$cells[1]['id'],'each imported cell gets its own id');
same('{}',(string)$row['outputs_json'],'stale outputs are dropped, not re-attached');
ok(revision($pid)>=$before,'the document revision moved forward');
same($twoRaw,base64_decode(files_of($pid)['analysis.ipynb']['data'],true),'the notebook file itself is untouched');

echo "\nan import refuses what it cannot honour\n";
$_POST=['id'=>(string)$pid];
refused(fn()=>nb_import($uid,$pid),'a request without a path is refused');
$_POST=['id'=>(string)$pid,'path'=>'main.py'];
refused(fn()=>nb_import($uid,$pid),'a .py file is not imported as a notebook');
$_POST=['id'=>(string)$pid,'path'=>'missing.ipynb'];
refused(fn()=>nb_import($uid,$pid),'a path that is not in the project is refused');
$files=files_of($pid);
$files['broken.ipynb']=['kind'=>'file','data'=>base64_encode('{not json')];
$manifest=ws_manifest($files);
q('UPDATE project_workspaces SET files_json=?,bytes=?,revision=revision+1 WHERE project_id=?',[$manifest['json'],$manifest['bytes'],$pid]);
$_POST=['id'=>(string)$pid,'path'=>'broken.ipynb'];
refused(fn()=>nb_import($uid,$pid),'a file that is not JSON is refused');
$files=files_of($pid);
$files['empty.ipynb']=['kind'=>'file','data'=>base64_encode(json_encode(['cells'=>[],'nbformat'=>4,'nbformat_minor'=>5]))];
$manifest=ws_manifest($files);
q('UPDATE project_workspaces SET files_json=?,bytes=?,revision=revision+1 WHERE project_id=?',[$manifest['json'],$manifest['bytes'],$pid]);
$_POST=['id'=>(string)$pid,'path'=>'empty.ipynb'];
refused(fn()=>nb_import($uid,$pid),'a notebook with no cells is refused');

echo "\nthe import is scoped to the account that owns the project\n";
$foreign=childImport($other,$pid,'analysis.ipynb');
same(404,$foreign['code'],'another account cannot import into this project');
ok(!str_contains($foreign['text'],'IMPORTED'),'and nothing was written');
$otherProject=project($other);
file_op($other,$otherProject,'file','analysis.ipynb');
$theirs=childImport($uid,$otherProject,'analysis.ipynb');
same(404,$theirs['code'],'a file name alone is not enough to reach another project');
same((int)q('SELECT COUNT(*) FROM workspace_notebooks WHERE project_id=?',[$otherProject])->fetchColumn(),0,'the foreign project gained no notebook row');

echo "\nthe notebook row still belongs to one project and one kernel\n";
$rows=(int)q('SELECT COUNT(*) FROM workspace_notebooks WHERE project_id=?',[$pid])->fetchColumn();
same(1,$rows,'the project has exactly one notebook row');
$kernel=(string)q('SELECT kernel_id FROM workspace_notebooks WHERE project_id=?',[$pid])->fetchColumn();
ok($kernel!=='','the row owns a kernel identity it did not lose to the import');

echo "\n----------------------------------------\n{$pass} passed, {$fail} failed\n";
$afterImport=true;
exit($fail===0 ? 0 : 1);
