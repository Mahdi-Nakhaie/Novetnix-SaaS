<?php
declare(strict_types=1);

/* T03 acceptance: the educational Project Library launches every catalogue
 * project into the workspace, saving and removing a library project keeps one
 * personal copy per account, and the Free plan's three active projects are
 * refused on the server — not only in the page.
 */

define('ROOT', getenv('APP_ROOT') ?: '/var/www/noventix');
putenv('DB_DSN=sqlite:'.(getenv('LIBRARY_DB') ?: '/tmp/nv-library/db.sqlite'));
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
    q('INSERT INTO users(name,phone) VALUES (?,?)',['library',$phone]);
    $id=(int)db()->lastInsertId();
    if ($plan!=='free') q("INSERT INTO subscriptions(user_id,plan,status,starts_at,expires_at) VALUES (?,?,'active',?,?)",[$id,$plan,gmdate('Y-m-d H:i:s',time()-60),gmdate('Y-m-d H:i:s',time()+86400)]);
    return $id;
}
function archive(int $userId,int $projectId): void {
    q('UPDATE project_workspaces SET deleted_at=? WHERE project_id=?',[gmdate('Y-m-d H:i:s'),$projectId]);
}
function activeCount(int $userId): int {
    return (int)q('SELECT COUNT(*) FROM project_workspaces w JOIN projects p ON p.id=w.project_id WHERE p.user_id=? AND w.deleted_at IS NULL',[$userId])->fetchColumn();
}
function copies(int $userId,int $catalogIndex): int {
    return (int)q('SELECT COUNT(*) FROM projects p JOIN project_workspaces w ON w.project_id=p.id WHERE p.user_id=? AND p.catalog_index=?',[$userId,$catalogIndex])->fetchColumn();
}

db()->exec(file_get_contents(ROOT.'/database/schema.sqlite.sql'));

echo "launch — every catalogue project opens in the workspace\n";
$launcher=account('09993000001');
$failures=[];
foreach (PROJECTS as $index=>$definition) {
    try {
        $id=ws_create($launcher,0,$definition['title'],100+(int)$index,lp_starter($definition));
        $row=ws_owned($launcher,$id);
        $files=json_decode((string)$row['files_json'],true,512,JSON_THROW_ON_ERROR);
        // The subject decides the solution file: a Python project ships
        // main.py, the three data subjects ship their work notebook and never a
        // second script that the assessment would grade instead.
        $notebook=lp_notebook_path($definition);
        $solution=$notebook!=='' ? $notebook : 'main.py';
        if (!isset($files[$solution])) $failures[]=$index.':'.$solution.' missing';
        if ($notebook!=='' && isset($files['main.py'])) $failures[]=$index.':unexpected main.py';
        if (!isset($files['request.json'])) $failures[]=$index.':request.json missing';
        // The plan's active-project ceiling is a product rule, not a catalogue
        // rule: archiving each workspace after checking it lets the suite prove
        // every starter is valid without asking one account to hold all of them.
        archive($launcher,$id);
    } catch (Throwable $e) { $failures[]=$index.': '.$e->getMessage(); }
}
ok($failures===[],'all '.count(PROJECTS).' catalogue projects create a workspace with their starter files'.($failures?': '.implode(' | ',array_slice($failures,0,3)):''));
$total=0; foreach (PROJECTS as $index=>$definition) $total+=copies($launcher,100+(int)$index);
ok($total===count(PROJECTS),'one personal project exists per catalogue index');

// The image-processing block was retired from the catalogue: its projects are
// kept in the repository, but a library project is something the app offers and
// none of these six is offered any more. The data subjects below are what the
// workspace opens a notebook for now.
ok(count(PROJECTS)===100,'the catalogue holds 100 projects');
// The two data subjects follow the same routing: the notebook is the entry and
// main.py is not shipped beside it.
$dataFailures=[];
foreach (PROJECTS as $index=>$definition) {
    $topic=$definition['topic'] ?? '';
    if (!in_array($topic,['Machine Learning','Data Analysis'],true)) continue;
    $expected=$topic==='Machine Learning' ? 'main.ipynb' : 'analysis.ipynb';
    $id=ws_create($launcher,0,$definition['title'],100+(int)$index,lp_starter($definition));
    $row=ws_owned($launcher,$id);
    $files=json_decode((string)$row['files_json'],true,512,JSON_THROW_ON_ERROR);
    if (($row['entrypoint'] ?? '')!==$expected) $dataFailures[]=$definition['key'].': entrypoint is '.($row['entrypoint'] ?? 'none');
    if (!isset($files[$expected])) $dataFailures[]=$definition['key'].': notebook missing';
    if (isset($files['main.py'])) $dataFailures[]=$definition['key'].': main.py is still shipped';
    if (!isset($files['request.json'])) $dataFailures[]=$definition['key'].': practice request missing';
    archive($launcher,$id);
}
ok($dataFailures===[],'every machine-learning and data-analysis project opens on its notebook'.($dataFailures?': '.implode(' | ',array_slice($dataFailures,0,3)):''));
// Every starter notebook must be a document the notebook surface can open, and
// the runner marker must survive that parse: it is a comment in the cell text
// because the saved document keeps the text and not the cell metadata.
$notebookCount=0; $notebookFailures=[];
// The notebook is handed over empty on purpose: the task is described on the
// project's own page, and the notebook is where the learner writes, not a
// second copy of the description.
foreach (PROJECTS as $definition) {
    $path=lp_notebook_path($definition);
    if ($path==='') continue;
    $notebookCount++;
    try {
        $raw=(string)@file_get_contents(ROOT.'/curriculum/'.$definition['starter_notebook']['file']);
        $cells=nb_ipynb_cells(nb_ipynb_parse($raw));
        if (count($cells)!==1) $notebookFailures[]=$definition['key'].': '.count($cells).' cells';
        foreach ($cells as $cell) {
            if ($cell['type']!=='code') { $notebookFailures[]=$definition['key'].': a guide cell was shipped'; continue; }
            if (trim($cell['source'])!=='') $notebookFailures[]=$definition['key'].': the cell is not empty';
        }
    } catch (Throwable $e) { $notebookFailures[]=$definition['key'].': '.$e->getMessage(); }
}
ok($notebookCount===52,'52 catalogue projects ship a work notebook');
ok($notebookFailures===[],'every starter notebook is one empty code cell — no guide, no step-by-step, no skeleton'.($notebookFailures?': '.implode(' | ',array_slice($notebookFailures,0,3)):''));
// A Python project keeps main.py as its entry, so the routing did not change
// the projects that already existed.
$pythonIndex=(int)array_search('Python',array_column(PROJECTS,'topic'),true);
$python=ws_create($launcher,0,PROJECTS[$pythonIndex]['title'],100+$pythonIndex,lp_starter(PROJECTS[$pythonIndex]));
ok((ws_owned($launcher,$python)['entrypoint'] ?? '')==='main.py','a Python project still opens on main.py');
archive($launcher,$python);

echo "upgrade — a project made before the notebook is handed one when it is opened\n";
$veteran=account('09993000010');
// The shape every data project had before this change: the script and the
// practice request, no notebook. It is created through the normal path, which
// accepts these files exactly as the old library saved them.
$legacyIndex=0;
$legacyCode="def solve(data):\n    return {'total': 1}\n";
$legacy=ws_create($veteran,0,PROJECTS[$legacyIndex]['title'],100+$legacyIndex,[
    'main.py'=>['kind'=>'file','data'=>base64_encode($legacyCode)],
    'request.json'=>['kind'=>'file','data'=>base64_encode('{}')],
]);
$row=ws_owned($veteran,$legacy);
$files=json_decode((string)$row['files_json'],true,512,JSON_THROW_ON_ERROR);
ok(!isset($files['main.ipynb']) && ($row['entrypoint'] ?? '')==='main.py','until it is opened the old project keeps its old shape');
$before=(int)$row['revision'];
$row=lp_upgrade_workspace($veteran,$row);
$files=json_decode((string)$row['files_json'],true,512,JSON_THROW_ON_ERROR);
ok(isset($files['main.ipynb']),'opening the project writes its notebook into it');
ok(($row['entrypoint'] ?? '')==='main.ipynb','the notebook is what the project opens on from then on');
ok($row['revision']>$before && isset($files['main.py']),'the migration is a saved revision and the old script is not deleted');
$document=json_decode((string)base64_decode($files['main.ipynb']['data'],true),true,512,JSON_THROW_ON_ERROR);
$cells=$document['cells'] ?? [];
$migrated=implode('',array_map(static fn(array $cell):string => implode('',(array)($cell['source'] ?? [])),$cells));
ok(count($cells)===2 && trim((string)implode('',(array)($cells[0]['source'] ?? [])))==='','the notebook opens empty and then carries what the learner had written in main.py');
ok(str_contains($migrated,'def solve(data)') && str_contains($migrated,"return {'total': 1}"),'the learner code moves into the notebook instead of being hidden');
$row=lp_upgrade_workspace($veteran,$row);
$files=json_decode((string)$row['files_json'],true,512,JSON_THROW_ON_ERROR);
$document=json_decode((string)base64_decode($files['main.ipynb']['data'],true),true,512,JSON_THROW_ON_ERROR);
ok(count($document['cells'])===2,'opening it a second time does not migrate twice');
// A Python project is never handed a notebook: its subject is not a notebook.
$pythonRow=ws_owned($launcher,ws_create($launcher,0,PROJECTS[$pythonIndex]['title'],100+$pythonIndex,lp_starter(PROJECTS[$pythonIndex])));
$pythonRow=lp_upgrade_workspace($launcher,$pythonRow);
ok(!isset(json_decode((string)$pythonRow['files_json'],true,512,JSON_THROW_ON_ERROR)['main.ipynb']),'a Python project is left on main.py');
archive($veteran,$legacy);

echo "guide notebook — the tutorial ships with the notebook is removed when the project is opened\n";
// The notebook every data project used to carry: the task text, a demo cell, a
// solve() skeleton and a runner cell, plus one cell the learner wrote.
$guideCells=[
    ['cell_type'=>'markdown','metadata'=>[],'source'=>["# Title\n","\n","**دادهٔ ورودی:** x\n","\n","**خروجی:** y\n"]],
    ['cell_type'=>'markdown','metadata'=>[],'source'=>["## دادهٔ تمرینی\n","\n","`request.json` را ببین.\n"]],
    ['cell_type'=>'code','execution_count'=>null,'metadata'=>[],'outputs'=>[],'source'=>["import json\n","from pathlib import Path\n","\n","data = json.loads(Path('request.json').read_text())\n","print('کلیدهای ورودی:', list(data))\n"]],
    ['cell_type'=>'markdown','metadata'=>[],'source'=>["## تابع حل\n"]],
    ['cell_type'=>'code','execution_count'=>null,'metadata'=>[],'outputs'=>[],'source'=>["def solve(data):\n","    \"\"\"x\"\"\"\n","    raise NotImplementedError('این تابع را طبق مراحل کامل کن')\n"]],
    ['cell_type'=>'markdown','metadata'=>[],'source'=>["## اجرا و بررسی\n"]],
    ['cell_type'=>'code','execution_count'=>null,'metadata'=>[],'outputs'=>[],'source'=>["# noventix:runner — این سلول را نگه دار؛ ارزیاب آن را از کد جدا می‌کند.\n","print(1)\n"]],
    ['cell_type'=>'code','execution_count'=>null,'metadata'=>[],'outputs'=>[],'source'=>["answer = 42\n"]],
];
$guideDoc=json_encode(['cells'=>$guideCells,'metadata'=>[],'nbformat'=>4,'nbformat_minor'=>5],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)."\n";
// One copy per account and catalogue entry, so this reader starts from nothing.
$guideUser=account('09993000011');
$guideId=ws_create($guideUser,0,PROJECTS[1]['title'],101,[
    'main.ipynb'=>['kind'=>'file','data'=>base64_encode($guideDoc)],
    'request.json'=>['kind'=>'file','data'=>base64_encode('{}')],
]);
$opened=lp_upgrade_workspace($guideUser,ws_owned($guideUser,$guideId));
$files=json_decode((string)$opened['files_json'],true,512,JSON_THROW_ON_ERROR);
$document=json_decode((string)base64_decode($files['main.ipynb']['data'],true),true,512,JSON_THROW_ON_ERROR);
$texts=array_map(static fn(array $cell):string => trim(implode('',(array)($cell['source'] ?? []))),$document['cells']);
ok($texts===['answer = 42'],'the guide cells go and the code the learner wrote stays — kept: '.json_encode($texts,JSON_UNESCAPED_UNICODE));
ok(($opened['entrypoint'] ?? '')==='main.ipynb','the project still opens on its notebook');
$again=lp_upgrade_workspace($guideUser,$opened);
ok((int)$again['revision']===(int)$opened['revision'],'opening it again writes nothing new');
archive($guideUser,$guideId);
// A project created today ships an empty notebook and has nothing to remove.
$freshUser=account('09993000012');
$freshId=ws_create($freshUser,0,PROJECTS[2]['title'],102,lp_starter(PROJECTS[2]));
$fresh=ws_owned($freshUser,$freshId);
$freshBefore=(int)$fresh['revision'];
$fresh=lp_upgrade_workspace($freshUser,$fresh);
$freshDoc=json_decode((string)base64_decode(json_decode((string)$fresh['files_json'],true,512,JSON_THROW_ON_ERROR)['main.ipynb']['data'],true),true,512,JSON_THROW_ON_ERROR);
ok((int)$fresh['revision']===$freshBefore && count($freshDoc['cells'])===1 && trim((string)implode('',(array)($freshDoc['cells'][0]['source'] ?? [])))==='','a project created today keeps its one empty cell untouched');
archive($freshUser,$freshId);

echo "saving — a library project is saved once and never duplicated\n";
$saver=account('09993000002');
$first=ws_create($saver,0,PROJECTS[3]['title'],103,lp_starter(PROJECTS[3]));
$again=ws_create($saver,0,PROJECTS[3]['title'],103,lp_starter(PROJECTS[3]));
ok($first===$again,'saving the same project twice returns the same workspace');
ok(copies($saver,103)===1,'the account holds exactly one copy of the project');
$state=library_state($saver);
ok(($state[3]['active'] ?? false)===true,'the saved project is reported as saved for its owner');
archive($saver,$first);
$state=library_state($saver);
ok(($state[3]['active'] ?? true)===false,'a trashed project is reported as archived, not saved');
$restored=ws_create($saver,0,PROJECTS[3]['title'],103,lp_starter(PROJECTS[3]));
ok($restored===$first && ws_owned($saver,$first)['deleted_at']===null,'saving an archived project restores the same workspace with its files');
ok(copies($saver,103)===1,'restoring does not create a second copy');
$files=json_decode((string)ws_owned($saver,$first)['files_json'],true,512,JSON_THROW_ON_ERROR);
ok(isset($files['main.ipynb']) && !isset($files['main.py']),'the restored project keeps its starter notebook');

echo "ownership — one account never sees or reaches another's projects\n";
$other=account('09993000003');
$state=library_state($other);
ok($state===[],'another account sees none of these saved projects');
// ws_owned() answers with a 404 and exits, so ownership is read from the rows
// here; the refusal itself is covered by the workspace suites that issue HTTP.
ok((int)q('SELECT COUNT(*) FROM projects WHERE id=? AND user_id=?',[$first,$other])->fetchColumn()===0,'the workspace is recorded under its creator only');
ok($other!==(int)q('SELECT user_id FROM projects WHERE id=?',[$first])->fetchColumn(),'another account cannot claim the workspace');
ws_create($other,0,PROJECTS[3]['title'],103,lp_starter(PROJECTS[3]));
ok(copies($other,103)===1,'a second account saving the same catalogue project gets its own copy');

echo "free plan — three active projects, refused on the server\n";
$free=account('09993000004','free');
$ids=[];
foreach (array_slice(array_keys(PROJECTS),0,3) as $index) $ids[]=ws_create($free,0,PROJECTS[$index]['title'],100+(int)$index,lp_starter(PROJECTS[$index]));
ok(activeCount($free)===3,'a Free account can hold three active projects');
$refused=null;
try { ws_create($free,0,PROJECTS[3]['title'],103,lp_starter(PROJECTS[3])); }
catch (WsProjectLimit $e) { $refused=$e; }
ok($refused instanceof WsProjectLimit,'a fourth active project is refused');
ok($refused && $refused->limit===3 && $refused->active===3,'the refusal names the plan limit and the active count');
ok($refused && str_contains($refused->getMessage(),'ارتقا'),'the refusal tells the user how to continue');
ok(copies($free,103)===0 && activeCount($free)===3,'the refused save created nothing');
$plain=false;
try { ws_create($free,0,'پروژهٔ شخصی'); } catch (WsProjectLimit $e) { $plain=true; }
ok($plain,'a plain new workspace is refused too, so the limit is not library-only');

archive($free,$ids[0]);
ok(activeCount($free)===2,'archiving frees an active slot');
$fourth=ws_create($free,0,PROJECTS[3]['title'],103,lp_starter(PROJECTS[3]));
ok(activeCount($free)===3,'the freed slot can be used');
$full=null;
try { ws_create($free,0,PROJECTS[0]['title'],100,lp_starter(PROJECTS[0])); } catch (WsProjectLimit $e) { $full=$e; }
ok($full instanceof WsProjectLimit,'restoring an archived project while full is refused');
ok(activeCount($free)===3 && ws_owned($free,$ids[0],true)['deleted_at']!==null,'nothing was deleted or replaced to make room');
$pro=account('09993000005');
$proRefused=false;
for ($i=4;$i<8;$i++) { try { ws_create($pro,0,PROJECTS[$i]['title'],100+$i,lp_starter(PROJECTS[$i])); } catch (WsProjectLimit $e) { $proRefused=true; } }
ok(!$proRefused && activeCount($pro)===4,'a Pro account keeps adding projects beyond the Free limit');

echo "library view — cards carry title, description, difficulty and category\n";
$viewer=account('09993000006');
$viewerRow=q('SELECT * FROM users WHERE id=?',[$viewer])->fetch();
ob_start(); ws_library($viewerRow); $html=(string)ob_get_clean();
ok(substr_count($html,'data-library-card')===count(PROJECTS),'one card per catalogue project');
ok(str_contains($html,'data-library-search') && str_contains($html,'data-library-filter="category"') && str_contains($html,'data-library-filter="level"'),'the search, category and difficulty controls are rendered');
ok(str_contains($html,'data-library-topic') && str_contains($html,'data-library-reset') && str_contains($html,'data-library-empty'),'category navigation, reset and the empty state are rendered');
ok(str_contains($html,'data-library-open-sheet') && str_contains($html,'data-library-filter-count'),'the mobile filter trigger carries its active-filter badge');
ok(str_contains($html,'<dialog class="pn-sheet" id="library-sheet" data-library-sheet') && str_contains($html,'data-library-sheet-close'),'the mobile sheet is a native dialog with a close control');
ok(str_contains($html,'data-library-sheet-group="category"') && str_contains($html,'data-library-sheet-group="level"'),'the sheet offers the same category and difficulty choices as the selects');
ok(substr_count($html,'data-library-sheet-apply')===1 && str_contains($html,'data-library-sheet-reset'),'the sheet has apply and reset actions');
// Both layouts must drive the same controls, so every chip value has to exist
// as an option in the select the desktop row uses.
$levels=[]; foreach (PROJECTS as $definition) $levels[$definition['level']]=true;
$options=0; foreach (array_keys($levels) as $level) if (str_contains($html,'<option value="'.h($level).'">')) $options++;
$chips=0; foreach (array_keys($levels) as $level) if (str_contains($html,'data-value="'.h($level).'"')) $chips++;
ok($options===count($levels) && $chips===count($levels),'every sheet difficulty chip has a matching select option');
$firstCard=PROJECTS[0];
ok(str_contains($html,h($firstCard['title'])) && str_contains($html,h($firstCard['description'])),'the card shows the title and short description');
ok(str_contains($html,'pn-challenge__level">'.h($firstCard['level'])) && str_contains($html,'pn-challenge__topic">'.h(ws_topic_label($firstCard['topic']))),'the card shows the difficulty level and category');
ok(!str_contains($html,'pn-challenge__goal'),'the library does not repeat the project goal');
ok(str_contains($html,'/workspace/library/save') && str_contains($html,'name="csrf"'),'the save action is a CSRF-protected form');
ob_start(); ws_index($viewerRow); $page=(string)ob_get_clean();
ok(str_contains($page,'data-library') && str_contains($page,'library.js'),'the projects page renders the library and its script');
// The old catalogue picker was folded into the library itself; the page must
// still carry every catalogue card, which is what replaced it.
ok(substr_count($page,'data-library-card')===count(PROJECTS),'the projects page still carries every catalogue card');

// A Free account still sees the whole catalogue; the projects above its plan
// are marked and link to the plans page instead of offering a save the server
// would refuse.
$freeViewer=account('09993000008','free');
$freeRow=q('SELECT * FROM users WHERE id=?',[$freeViewer])->fetch();
$open=0; foreach (PROJECTS as $index=>$definition) if (entitlement_can_project($freeRow,(int)$index)) $open++;
ob_start(); ws_library($freeRow); $freeHtml=(string)ob_get_clean();
ok(substr_count($freeHtml,'data-library-card')===count(PROJECTS),'a Free account sees every catalogue card too');
ok(substr_count($freeHtml,'نیازمند پلن پرو')===count(PROJECTS)-$open,'exactly the projects above the Free plan are marked as locked');
ok($open>0 && str_contains($freeHtml,'/plans'),'a locked card links to the plans page, and some projects stay open');

echo "endpoints — the HTTP layer answers the library the same way\n";
// The page is only a client of these endpoints; a hand-written POST must meet
// the same checks. Each probe is its own process because a refusal ends it.
function probe(int $userId,string $path,array $post,bool $csrf=true): array {
    $db=(string)getenv('LIBRARY_DB');
    $script="<?php\nputenv(".var_export('DB_DSN=sqlite:'.$db,true).");\n"
        ."\$_SERVER['REQUEST_METHOD']='POST';\n\$_SERVER['REQUEST_URI']='/".$path."';\n"
        ."require ".var_export(ROOT.'/src/app.php',true).";\n"
        ."\$_SESSION['uid']=".$userId.";\n"
        ."\$_POST=".var_export($post,true).";\n"
        .($csrf ? "\$_POST['csrf']=csrf();\n" : '')
        ."handle_post(".var_export($path,true).");\n";
    $file=tempnam(sys_get_temp_dir(),'nvlib');
    file_put_contents($file,$script);
    exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg($file).' 2>&1', $out, $status);
    unlink($file);
    $raw=implode("\n",$out);
    $json=json_decode($raw,true);
    return ['status'=>$status,'raw'=>$raw,'json'=>is_array($json)?$json:null];
}
$api=account('09993000007','free');
// Index 12 is a from-zero project, which the plan table opens to every
// account; the free account is the one this block exercises.
$saved=probe($api,'workspace/library/save',['index'=>'12']);
ok(($saved['json']['saved'] ?? null)===true && ($saved['json']['id'] ?? 0)>0,'a POST saves the project and answers with its id');
$savedAgain=probe($api,'workspace/library/save',['index'=>'12']);
ok(($savedAgain['json']['id'] ?? 0)===($saved['json']['id'] ?? -1),'posting the same project again returns the same workspace');
ok((int)q('SELECT COUNT(*) FROM projects p JOIN project_workspaces w ON w.project_id=p.id WHERE p.user_id=? AND p.catalog_index=112',[$api])->fetchColumn()===1,'the repeated POST left one copy');
$removed=probe($api,'workspace/library/remove',['index'=>'12']);
ok(($removed['json']['saved'] ?? null)===false && (int)q('SELECT COUNT(*) FROM project_workspaces w JOIN projects p ON p.id=w.project_id WHERE p.user_id=? AND p.catalog_index=112 AND w.deleted_at IS NOT NULL',[$api])->fetchColumn()===1,'a POST removes the project from the list without deleting its files');
$restored=probe($api,'workspace/library/save',['index'=>'12']);
ok(($restored['json']['id'] ?? 0)===($saved['json']['id'] ?? -1),'restoring returns the original workspace');
foreach (['13','14'] as $extra) probe($api,'workspace/library/save',['index'=>$extra]);
$limited=probe($api,'workspace/library/save',['index'=>'15']);
ok(($limited['json']['code'] ?? null)==='project_limit','a fourth active project is refused over HTTP');
ok(($limited['json']['limit'] ?? null)===3 && ($limited['json']['active'] ?? null)===3,'the refusal carries the limit and the active count');
ok(($limited['json']['upgrade'] ?? null)==='پرو','the refusal offers the next plan up, not the plan the account already has');
ok((int)q('SELECT COUNT(*) FROM projects p JOIN project_workspaces w ON w.project_id=p.id WHERE p.user_id=? AND p.catalog_index=115',[$api])->fetchColumn()===0,'the refused request stored nothing');
// A project above the account's plan is refused by the same endpoint, not only
// hidden from the card: a hand-written POST meets the plan gate too.
$locked=probe($api,'workspace/library/save',['index'=>'5']);
ok(str_contains((string)($locked['json']['error'] ?? ''),'پلن پرو') && (int)q('SELECT COUNT(*) FROM projects p JOIN project_workspaces w ON w.project_id=p.id WHERE p.user_id=? AND p.catalog_index=105',[$api])->fetchColumn()===0,'a Pro-only project is refused over HTTP for a Free account');
$badCsrf=probe($api,'workspace/library/save',['index'=>'16'],false);
ok($badCsrf['json']===null && !str_contains($badCsrf['raw'],'"saved":true'),'a request without a valid token is rejected before it reaches the library');

// The project page has its own start form, and it is a second door to the same
// workspace. A direct POST there has to meet the plan gate too.
function probe_start(int $userId,int $index): array {
    $db=(string)getenv('LIBRARY_DB');
    $script="<?php\nputenv(".var_export('DB_DSN=sqlite:'.$db,true).");\n"
        ."\$_SERVER['REQUEST_METHOD']='POST';\n\$_SERVER['REQUEST_URI']='/projects/start';\n"
        ."require ".var_export(ROOT.'/src/app.php',true).";\n"
        ."\$_SESSION['uid']=".$userId.";\n"
        ."\$_POST=".var_export(['index'=>(string)$index],true).";\n"
        ."\$_POST['csrf']=csrf();\n"
        // redirect() ends the process, so the answer is read from the session
        // and the database at shutdown rather than from the return value.
        ."register_shutdown_function(function(){\$f=\$_SESSION['flash'] ?? []; echo json_encode(['text'=>\$f['text'] ?? '',"
        ."'created'=>(int)q('SELECT COUNT(*) FROM projects WHERE user_id=?',[\$_SESSION['uid']])->fetchColumn()]);});\n"
        ."handle_post('projects/start');\n";
    $file=tempnam(sys_get_temp_dir(),'nvstart');
    file_put_contents($file,$script);
    exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg($file).' 2>&1', $out, $status);
    unlink($file);
    $json=json_decode(implode("\n",$out),true);
    return is_array($json)?$json:[];
}
$starter=account('09993000009','free');
$startLocked=probe_start($starter,5);
ok(str_contains((string)($startLocked['text'] ?? ''),'پلن پرو'),'starting a Pro-only project from its page is refused for a Free account');
ok((int)($startLocked['created'] ?? -1)===0,'the refused start created no project');
$startOpen=probe_start($starter,12);
ok((int)($startOpen['created'] ?? 0)===1,'the same form still starts a project the plan opens');

echo "\n".($fail===0?'ALL PROJECT LIBRARY TESTS PASSED':"SOME SUITES FAILED ($fail failed)")."\n";
exit($fail===0?0:1);
