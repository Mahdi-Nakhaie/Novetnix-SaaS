<?php
declare(strict_types=1);

function lp_catalog(): array {
    static $catalog;
    return $catalog ??= json_decode(file_get_contents(dirname(__DIR__).'/curriculum/catalog.json'),true,512,JSON_THROW_ON_ERROR);
}
function lp_weekly_challenge(?int $now=null): array {
    $today=gmdate('Y-m-d',$now ?? time());
    $start=strtotime($today.' UTC')-(((int)gmdate('N',strtotime($today.' UTC'))-1)*86400);
    return ['index'=>(int)floor($start/604800)%count(PROJECTS),'start'=>gmdate('Y-m-d H:i:s',$start),'end'=>gmdate('Y-m-d H:i:s',$start+604800)];
}
function lp_version(): string {
    $root=dirname(__DIR__).'/curriculum/';
    // The same four files the Python grader hashes, so a run graded by one
    // version can never be claimed against another.
    return hash('sha256',file_get_contents($root.'catalog.json').file_get_contents($root.'grading.py').file_get_contents($root.'assessment.py').file_get_contents($root.'data/manifest.json').file_get_contents($root.'beginner_cases.json'));
}
function lp_definition(int $catalogIndex): ?array { return lp_catalog()[$catalogIndex-100] ?? null; }
function lp_starter(array $definition): array {
    // A notebook project's solution file is the notebook itself; a Python
    // project keeps its script. Shipping both would let the assessment grade a
    // file the learner never opened, which is exactly the confusion this split
    // removes.
    $notebookPath=lp_notebook_path($definition);
    $files=[];
    if ($notebookPath==='') {
        $code="import json\nfrom pathlib import Path\n\ndef solve(data):\n    raise NotImplementedError('Implement solve using the project guide')\n\nif __name__ == '__main__':\n    data = json.loads(Path('request.json').read_text())\n    result = solve(data)\n    Path('result.json').write_text(json.dumps(result, allow_nan=False))\n    print(result)\n";
        $files['main.py']=['kind'=>'file','data'=>base64_encode($code)];
    }
    // A notebook runs its cells before the challenge is assessed, so its
    // request.json has to be a real payload. The practice file is built from
    // the grader's own case shape with a fixed seed and carries no answer; a
    // project without one ships its catalogue example.
    $practice=dirname(__DIR__).'/curriculum/data/practice/'.$definition['key'].'.json';
    $example=is_file($practice) ? (string)@file_get_contents($practice) : '';
    if ($example==='') $example=json_encode($definition['example']['input'],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT);
    $files['request.json']=['kind'=>'file','data'=>base64_encode($example)];
    // A project that teaches modular design ships its module skeleton, so the
    // learner starts from a structure instead of an empty folder.
    foreach ($definition['starter_files'] ?? [] as $name=>$body) $files[(string)$name]=['kind'=>'file','data'=>base64_encode((string)$body)];
    foreach ($definition['datasets'] as $name) $files[$name]=['kind'=>'file','data'=>base64_encode(file_get_contents(dirname(__DIR__).'/curriculum/data/'.$name))];
    // The project's own notebook is a text file like any other starter, so it
    // is read from the repository and written into the project at the path the
    // entry routing expects. Sample pictures travel the same way; both are read
    // here rather than inlined in the catalogue, so the content stays editable.
    $notebook=$definition['starter_notebook'] ?? null;
    if (is_array($notebook) && is_string($notebook['path'] ?? null) && is_string($notebook['file'] ?? null)) {
        $body=@file_get_contents(dirname(__DIR__).'/curriculum/'.$notebook['file']);
        if (is_string($body)) $files[(string)$notebook['path']]=['kind'=>'file','data'=>base64_encode($body)];
    }
    foreach (is_array($definition['starter_assets'] ?? null) ? $definition['starter_assets'] : [] as $asset) {
        if (!is_array($asset) || !is_string($asset['path'] ?? null) || !is_string($asset['file'] ?? null)) continue;
        $body=@file_get_contents(dirname(__DIR__).'/curriculum/'.$asset['file']);
        if (is_string($body)) $files[(string)$asset['path']]=['kind'=>'file','data'=>base64_encode($body)];
    }
    // Raw starter files, not a built manifest: ws_create validates them against
    // the account's own limits, and a pre-built manifest would be read back as
    // file names ("files", "json", "bytes") and refused as unsupported types.
    return $files;
}
// The notebook a project opens on, or an empty string for a Python project.
// Declared in the catalogue, so the server, the starter and the assessment all
// agree on one path instead of each guessing from the topic.
function lp_notebook_path(array $definition): string {
    $notebook=$definition['starter_notebook'] ?? null;
    return is_array($notebook) && is_string($notebook['path'] ?? null) && $notebook['path']!=='' ? (string)$notebook['path'] : '';
}
// The file a project's assessment runs, decided by the catalogue rather than
// by the request: a notebook project is graded on its notebook, everything
// else on main.py.
function lp_entry_path(array $definition): string {
    return lp_notebook_path($definition) ?: 'main.py';
}
// The file the workspace opens on. Only a file the starter actually ships can
// be the entry, so a project without its notebook still opens on main.py
// instead of a name that does not exist.
function lp_entry(array $definition,array $files): string {
    $preferred=lp_entry_path($definition);
    if (isset($files[$preferred])) return $preferred;
    return isset($files['main.py']) ? 'main.py' : '';
}
// The learner's total comes from the XP ledger, which holds one row per award
// (project completions included). project_completions stays the assessment
// receipt; it is no longer a second place a total is summed from.
function lp_xp(int $userId): int { return learner_xp($userId); }// A project made before its subject moved to a notebook is brought up to the
// current shape the first time it is opened: the notebook file appears, becomes
// the entry and the graded file, and the code the learner already wrote in
// main.py moves into a cell of that notebook instead of disappearing behind it.
// main.py itself stays in the project, so nothing the learner wrote is lost.
// The notebook shipped before this change carried the task text, a demo cell and
// a solve() skeleton. A work notebook is the learner's own surface, so these
// cells are recognised by what they say and removed, while every cell the
// learner wrote or changed is kept.
function lp_notebook_guide_cell(array $cell): bool {
    $source=is_array($cell['source'] ?? null) ? implode('',$cell['source']) : (string)($cell['source'] ?? '');
    $text=trim($source);
    if ($text==='') return false;
    if (($cell['cell_type'] ?? '')==='markdown') {
        foreach (['## دادهٔ تمرینی','## تابع حل','## اجرا و بررسی','## تصویر ورودی','## بررسی نهایی','## مراحل','## ۱.','## ۲.','## ۳.'] as $heading) if (str_contains($text,$heading)) return true;
        if (str_contains($text,'**دادهٔ ورودی:**') && str_contains($text,'**خروجی:**')) return true;
        return str_contains($text,'**هدف:**') && str_contains($text,'این نوتبوک');
    }
    if (($cell['cell_type'] ?? '')!=='code') return true;
    foreach (["# noventix:runner","print('کلیدهای ورودی:'","print('Pillow آماده است')","raise NotImplementedError('این تابع را طبق مراحل کامل کن')","raise NotImplementedError('Implement solve using the project guide')","Image.open('inputs/images/",'Image.open(io.BytesIO',"Path('inputs/images').glob","out_dir = Path('outputs/images')","Image.open(saved[0])"] as $needle) if (str_contains($text,$needle)) return true;
    return false;
}
function lp_notebook_prune(string $raw,string $empty): string {
    $document=json_decode($raw,true,512);
    if (!is_array($document) || !is_array($document['cells'] ?? null)) return $raw;
    $kept=[];
    foreach ($document['cells'] as $cell) if (is_array($cell) && !lp_notebook_guide_cell($cell)) $kept[]=$cell;
    // A learner who has not written yet keeps one empty cell to type in; a
    // learner who has written keeps exactly the cells they wrote.
    if (!$kept) {
        $starter=json_decode($empty,true,512);
        $kept=is_array($starter) && is_array($starter['cells'] ?? null) ? $starter['cells'] : [['cell_type'=>'code','execution_count'=>null,'metadata'=>[],'outputs'=>[],'source'=>[]]];
    }
    if ($kept===$document['cells']) return $raw;
    $document['cells']=$kept;
    return json_encode($document,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n";
}
function lp_upgrade_workspace(int $userId,array $row): array {
    $index=(int)($row['catalog_index'] ?? 0);
    $definition=$index>=100 ? lp_definition($index) : null;
    $path=$definition ? lp_notebook_path($definition) : '';
    $files=json_decode((string)($row['files_json'] ?? ''),true,512);
    if (!is_array($files)) return $row;
    $empty='';
    $notebook=$definition['starter_notebook'] ?? null;
    if ($path!=='' && is_array($notebook) && is_string($notebook['file'] ?? null)) $empty=(string)@file_get_contents(dirname(__DIR__).'/curriculum/'.$notebook['file']);
    if ($path!=='' && !isset($files[$path])) {
        if ($empty==='') return $row;
        $starter=$empty;
        $code=(string)base64_decode((string)($files['main.py']['data'] ?? ''),true);
        if (trim($code)!=='') {
            $document=json_decode($starter,true,512,JSON_THROW_ON_ERROR);
            $document['cells'][]=['cell_type'=>'code','execution_count'=>null,'metadata'=>[],'outputs'=>[],
                'source'=>array_map(static fn(string $line):string=>$line."\n",explode("\n",rtrim(str_replace("\r\n","\n",$code),"\n")))];
            $starter=json_encode($document,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n";
        }
        $files[$path]=['kind'=>'file','data'=>base64_encode($starter)];
    }
    // A project whose subject was retired from the library keeps the notebook
    // it already has, and that notebook is pruned the same way: the learner's
    // code is what stays.
    $entry=(string)($row['entrypoint'] ?? '');
    $target=$path!=='' ? $path : (str_ends_with($entry,'.ipynb') ? $entry : '');
    if ($target==='' || !isset($files[$target])) return $row;
    $raw=(string)base64_decode((string)($files[$target]['data'] ?? ''),true);
    $pruned=lp_notebook_prune($raw,$empty);
    if ($pruned===$raw && $entry===$target) return $row;
    if ($pruned!==$raw) $files[$target]=['kind'=>'file','data'=>base64_encode($pruned)];
    try { ws_save($userId,(int)$row['project_id'],(int)$row['revision'],['files'=>$files]); }
    catch (Throwable $e) {
        // A concurrent save is not a reason to refuse opening the project; the
        // next open brings it to the current shape.
        return $row;
    }
    q('UPDATE project_workspaces SET entrypoint=? WHERE project_id=?',[$target,(int)$row['project_id']]);
    return ws_owned($userId,(int)$row['project_id']);
}
function lp_completion(int $userId,string $key): array|false { return q('SELECT * FROM project_completions WHERE user_id=? AND learning_key=?',[$userId,$key])->fetch(); }
// The challenge a workspace belongs to, in the shape the panel needs before a
// run exists: the catalogue's own criteria in their declared order, the reward
// the catalogue sets, and whether it was already collected. The page renders
// these names as they are; it never invents a criterion or a percentage.
function lp_challenge(?array $definition,int $userId): ?array {
    if (!$definition) return null;
    $criteria=[];
    foreach (array_values($definition['criteria']) as $index=>$title) $criteria[]=['id'=>'c'.($index+1),'order'=>$index+1,'title'=>(string)$title];
    $completion=lp_completion($userId,(string)$definition['key']);
    // The guide a reader works from is the catalogue's own text, so it travels
    // with the challenge instead of being written a second time in the client.
    // Only fields the catalogue actually carries are included: a project with no
    // notes sends no notes, and the panel then shows nothing for it rather than
    // an empty heading.
    $guide=[];
    foreach (['description','goal','notes','input','output','skills','level','topic'] as $field) {
        $value=$definition[$field] ?? null;
        if (is_string($value) && trim($value)!=='') $guide[$field]=$value;
    }
    foreach (['steps','datasets','prerequisites','dependencies'] as $field) {
        $value=$definition[$field] ?? null;
        if (!is_array($value)) continue;
        $list=array_values(array_filter(array_map(static fn($item): ?string => is_string($item) && trim($item)!=='' ? $item : null,$value)));
        if ($list) $guide[$field]=$list;
    }
    if (isset($definition['minutes']) && is_int($definition['minutes'])) $guide['minutes']=$definition['minutes'];
    return ['key'=>(string)$definition['key'],'title'=>(string)$definition['title'],'xp'=>(int)$definition['xp'],'criteria'=>$criteria,
        'completed'=>$completion!==false,'collected_xp'=>$completion!==false?(int)$completion['xp']:0,'total_xp'=>lp_xp($userId),
        'guide'=>$guide];
}
function lp_grant(array $run,array $result,int $userId): bool {
    $definition=lp_definition((int)q('SELECT catalog_index FROM projects WHERE id=? AND user_id=?',[$run['project_id'],$userId])->fetchColumn());
    $assessment=$result['assessment'] ?? null;
    if (!$definition || !is_array($assessment) || ($result['state'] ?? '')!=='succeeded' || ($assessment['passed'] ?? false)!==true || ($assessment['key'] ?? '')!==$definition['key'] || ($run['assessment_key'] ?? '')!==$definition['key'] || !hash_equals(lp_version(),(string)($run['assessment_version'] ?? '')) || !hash_equals(lp_version(),(string)($assessment['version'] ?? ''))) return false;
    $checks=$assessment['checks'] ?? [];
    if (!is_array($checks) || !$checks) return false;
    foreach ($checks as $check) if (($check['passed'] ?? false)!==true || ($check['execution_state'] ?? '')!=='succeeded') return false;
    $pdo=db(); $pdo->beginTransaction();
    try {
        ws_lock_user($userId);
        $workspace=ws_owned($userId,(int)$run['project_id']);
        $stored=ws_run_owned($userId,(int)$run['id']);
        if ((int)$workspace['revision']!==(int)$stored['revision'] || $stored['state']!=='succeeded' || !$stored['remote_id'] || !hash_equals((string)$stored['result_json'],json_encode($result,JSON_THROW_ON_ERROR)) || !hash_equals(hash('sha256',$workspace['files_json']),hash('sha256',$stored['snapshot_json'])) || lp_completion($userId,$definition['key'])) { $pdo->commit(); return false; }
        q('INSERT INTO project_completions(user_id,learning_key,project_id,run_id,revision,snapshot_hash,assessment_version,xp) VALUES (?,?,?,?,?,?,?,?)',[$userId,$definition['key'],$stored['project_id'],$stored['id'],$stored['revision'],hash('sha256',$stored['snapshot_json']),lp_version(),$definition['xp']]);
        // The ledger row is written in the same transaction as the receipt, so a
        // total and the history behind it can never disagree.
        $xpBefore=xp_total($userId);
        learner_xp_award($userId,'project',(string)$definition['key'],(int)$definition['xp']);
        // The project award can cross a level too; the history records it here
        // because this path does not go through the XP handler.
        xp_level_history_record($userId,$xpBefore,$xpBefore+(int)$definition['xp'],null);
        record_activity_event($userId,'project_completed',['key'=>$definition['key'],'run_id'=>(int)$stored['id'],'xp'=>$definition['xp']]);
        // Whether this was the learner's first assessment run for the project.
        // Read inside the transaction, so the flag describes the same moment as
        // the receipt it is reported with.
        $firstTry=(int)q('SELECT COUNT(*) FROM workspace_runs WHERE project_id=? AND assessment_key IS NOT NULL AND id<?',[(int)$stored['project_id'],(int)$stored['id']])->fetchColumn()===0;
        $pdo->commit();
        // The fact is committed; only now may the event engine see it. The XP
        // this completion is worth was already written above, so the XP handler
        // treats the project source as a legacy direct payer and never pays twice.
        gamification_emit_safe(['event_type'=>'project.completed','user_id'=>$userId,'source_module'=>'project','source_entity_type'=>'project','source_entity_id'=>(int)$stored['project_id'],'source_event_id'=>'project:'.(int)$stored['project_id'].':run:'.(int)$stored['id'],'payload'=>['project_id'=>(int)$stored['project_id'],'run_id'=>(int)$stored['id'],'xp'=>(int)$definition['xp']]]);
        gamification_emit_safe(['event_type'=>'challenge.passed','user_id'=>$userId,'source_module'=>'project','source_entity_type'=>'challenge','source_entity_id'=>(int)$stored['project_id'],'source_event_id'=>'challenge:'.$definition['key'].':user:'.$userId,'payload'=>['run_id'=>(int)$stored['id'],'first_try'=>$firstTry]]);
        return true;
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
}
// Collecting the reward is its own request, and the only one that writes XP.
// The run is re-read from the database, so a passed result cannot be supplied
// by the page; the amount comes from the catalogue, never from the request.
// lp_grant() runs under the account lock and the (user, learning_key) primary
// key, so a double click, a replayed request, a reload and two parallel tabs
// all leave exactly one completion row.
function lp_claim(int $userId,int $projectId,int $runId): array {
    $run=ws_run_owned($userId,$runId);
    if ((int)$run['project_id']!==$projectId) throw new InvalidArgumentException('این اجرا متعلق به این پروژه نیست.');
    $definition=lp_definition((int)q('SELECT catalog_index FROM projects WHERE id=? AND user_id=?',[$projectId,$userId])->fetchColumn());
    if (!$definition) throw new InvalidArgumentException('این پروژه چالش آموزشی نیست.');
    $result=json_decode((string)($run['result_json'] ?? ''),true);
    if (!is_array($result)) throw new InvalidArgumentException('نتیجهٔ این اجرا ثبت نشده است؛ ارزیابی را دوباره اجرا کنید.');
    $awarded=lp_grant($run,$result,$userId);
    $completion=lp_completion($userId,(string)$definition['key']);
    if ($completion!==false) return ['awarded'=>$awarded,'already'=>!$awarded,'xp'=>(int)$completion['xp'],'total'=>lp_xp($userId),'key'=>$definition['key']];
    if (!$awarded) throw new InvalidArgumentException('این اجرا شرط دریافت امتیاز را ندارد؛ ارزیابی را روی همین نسخهٔ فایل‌ها دوباره اجرا کنید.');
    return ['awarded'=>true,'already'=>false,'xp'=>(int)$definition['xp'],'total'=>lp_xp($userId),'key'=>$definition['key']];
}
