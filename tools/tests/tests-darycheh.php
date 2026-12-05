<?php

/* Darecheh integration suite.
 *
 * Runs the real engine against a throwaway SQLite database built from the
 * deployed schema. It proves three things that code inspection cannot:
 *
 *   1. every published scenario can be started and completed,
 *   2. the optimal answer path really reaches a passing, independent summary,
 *      so the rubric is wired to the answers instead of decorating the page,
 *   3. the guarantees around idempotency, revision conflicts and ownership
 *      still hold after engine 2 was added.
 *
 * Engine 1 keeps its own regression path because five live attempts depend on
 * it; engine 2 runs every built-in scenario through the full eight steps. */

define('ROOT',getenv('APP_ROOT') ?: '/var/www/noventix');
putenv('DB_DSN=sqlite:'.(getenv('DARYCHEH_DB') ?: '/tmp/nt-darycheh/db.sqlite'));
require ROOT.'/src/app.php';

function ok(string $m): void { echo "  ok  $m\n"; }
function bad(string $m): never { fwrite(STDERR,"FAIL: $m\n"); exit(1); }
function same($got,$want,string $what): void { if ($got!==$want) bad($what.': got '.var_export($got,true).', expected '.var_export($want,true)); ok($what); }
function truthy($got,string $what): void { if (!$got) bad($what.': expected a truthy value'); ok($what); }
function falsy($got,string $what): void { if ($got) bad($what.': expected a falsy value'); ok($what); }
function request_key(): string { return bin2hex(random_bytes(16)); }

function account(string $phone,string $name='کاربر دریچه'): int {
    q('INSERT INTO users(name,phone,role) VALUES (?,?,?)',[$name,$phone,'student']);
    return (int)db()->lastInsertId();
}

function expect_error(callable $fn,int $status,string $what): void {
    try { $fn(); } catch (DarychehError $e) { same($e->status,$status,$what.' ['.$e->getMessage().']'); return; }
    bad($what.': no DarychehError was thrown');
}

/* The best answer for one field, derived from the definition itself. */
function best_answer(array $field,?string $route): mixed {
    if ($route!==null) return $route;
    if ($field['kind']==='order') return $field['correct'];
    if ($field['kind']==='multi') {
        $keys=[];
        foreach ($field['options'] as $key=>$option) if (dr2_opt($option)['score']>0) $keys[]=(string)$key;
        return array_slice($keys,0,(int)$field['max']);
    }
    $best=null; $score=-1;
    foreach ($field['options'] as $key=>$option) {
        $value=dr2_opt($option)['score'];
        if ($value>$score) { $score=$value; $best=(string)$key; }
    }
    return $best;
}

function payload_for(array $stage,array $view): array {
    $kind=$stage['kind']; $payload=[];
    foreach ($stage['fields'] as $key=>$field) {
        $route=null;
        if ($field['navigation'] ?? false) {
            if ($kind==='retry') $route=($view['main']['passed'] ?? false)?'continue':'revise';
            elseif ($kind==='transfer_feedback') $route='finish';
            else $route=array_key_first($field['options']);
        }
        $payload[$key]=best_answer($field,$route);
    }
    return $payload;
}

/* Walks one engine-2 attempt to the report using the best answers and returns
 * the finished view. */
function walk2(int $userId,string $scenario): array {
    $start=dr_start($userId,$scenario,request_key());
    $id=$start['attempt_id'];
    for ($guard=0;$guard<40;$guard++) {
        $view=dr_view($userId,$id);
        if ($view['stage']['kind']==='report') return $view;
        $payload=payload_for($view['stage'],$view);
        dr_act($userId,$id,$view['revision'],request_key(),'submit',$payload);
    }
    bad('engine-2 walk did not reach the report: '.$scenario);
}

echo "catalogue\n";
$scenarios=dr_available_scenarios();
same(count($scenarios),15,'fifteen scenarios are listed');
$difficulties=array_column($scenarios,'difficulty');
$sorted=$difficulties; sort($sorted);
same($difficulties,$sorted,'difficulty rises with the catalogue order');
same(count(array_unique(array_column($scenarios,'scenario_key'))),15,'scenario keys are unique');
same(count(array_unique(array_column($scenarios,'title'))),15,'titles are unique');

echo "\nengine 2 — every built-in scenario completes on the optimal path\n";
$learner=account('09120000001');
foreach (dr2_builtin_all() as $key=>$definition) {
    $view=walk2($learner,$key);
    $summary=$view['summary'];
    same($view['status'],'completed',$key.' is completed');
    same($summary['percent'],100,$key.' reaches 100% on the optimal path');
    truthy($summary['passed'],$key.' passes');
    same($summary['ending'],'independent',$key.' ends as independent evidence');
    truthy($summary['is_independent'],$key.' is independent');
    same(count($summary['dimensions']),count($definition['rubric']['dimensions']),$key.' scores every declared dimension');
    foreach ($summary['skills'] as $skill) same($skill['status'],'assessed',$key.' assesses skill '.$skill['label']);
}

echo "\nengine 2 — a weak answer is scored as partial or wrong, not passed\n";
$weak=account('09120000002');
$start=dr_start($weak,'wrong-item-complaint',request_key());
$id=$start['attempt_id'];
$definition=dr2_builtin('wrong-item-complaint');
$badPayload=['signals'=>['weather','discount_history','packing_photo','public_post']];
dr_act($weak,$id,$start['revision'],request_key(),'submit',[]);
$view=dr_view($weak,$id);
dr_act($weak,$id,$view['revision'],request_key(),'submit',$badPayload);
$view=dr_view($weak,$id);
same($view['stage']['kind'],'problem','evidence accepted and moved on');
$problem=$definition['steps']['problem']['fields'];
$wrong=[];
foreach ($problem as $key=>$field) $wrong[$key]=array_key_last($field['options']);
dr_act($weak,$id,$view['revision'],request_key(),'submit',$wrong);
$view=dr_view($weak,$id);
same($view['stage']['kind'],'solution','problem accepted and moved on');
dr_act($weak,$id,$view['revision'],request_key(),'submit',['steps'=>['delete','discount','log','resolve']]);
$view=dr_view($weak,$id);
same($view['stage']['kind'],'consequence','solution accepted and moved on');
$consequence=$definition['steps']['consequence']['fields'];
$wrongPredictions=[];
foreach ($consequence as $key=>$field) $wrongPredictions[$key]=array_key_last($field['options']);
dr_act($weak,$id,$view['revision'],request_key(),'submit',$wrongPredictions);
$view=dr_view($weak,$id);
same($view['stage']['kind'],'feedback','consequence accepted and moved on');
falsy($view['main']['passed'],'a weak path does not pass the main evaluation');
truthy($view['main']['percent']<100,'a weak path scores below 100');
$states=[];
foreach ($view['main']['criteria'] as $criterion) $states[$criterion['passed']?'passed':'failed']=true;
truthy(isset($states['failed']),'at least one criterion is reported as not met');

echo "\nengine 2 — retry is blocked until the main decisions pass\n";
/* dr_start resumes an active attempt, so each block uses its own account. */
$blocked=account('09120000006');
$retryStart=dr_start($blocked,'wrong-item-complaint',request_key());
$retryId=$retryStart['attempt_id'];
dr_act($blocked,$retryId,$retryStart['revision'],request_key(),'submit',[]);
$v=dr_view($blocked,$retryId);
dr_act($blocked,$retryId,$v['revision'],request_key(),'submit',$badPayload);
$v=dr_view($blocked,$retryId);
dr_act($blocked,$retryId,$v['revision'],request_key(),'submit',$wrong);
$v=dr_view($blocked,$retryId);
dr_act($blocked,$retryId,$v['revision'],request_key(),'submit',['steps'=>['delete','discount','log','resolve']]);
$v=dr_view($blocked,$retryId);
dr_act($blocked,$retryId,$v['revision'],request_key(),'submit',$wrongPredictions);
$v=dr_view($blocked,$retryId);
same($v['stage']['kind'],'feedback','weak attempt reached feedback');
dr_act($blocked,$retryId,$v['revision'],request_key(),'submit',[]);
$v=dr_view($blocked,$retryId);
same($v['stage']['kind'],'retry','feedback advances to the retry decision');
expect_error(fn()=>dr_act($blocked,$retryId,$v['revision'],request_key(),'submit',['route'=>'continue']),409,'continue is blocked while the main decisions fail');
dr_act($blocked,$retryId,$v['revision'],request_key(),'submit',['route'=>'revise']);
$v=dr_view($blocked,$retryId);
same($v['stage']['kind'],'solution','revise route returns to the solution step');
$weakIds=q('SELECT COUNT(*) FROM darycheh_attempts WHERE user_id=? AND scenario_key=?',[$blocked,'wrong-item-complaint'])->fetchColumn();
same((int)$weakIds,1,'a revise route does not create a second attempt');

echo "\nengine 2 — duplicate and unknown options are rejected by the server\n";
$dupeUser=account('09120000007');
$dup=dr_start($dupeUser,'wrong-item-complaint',request_key());
$dupId=$dup['attempt_id'];
dr_act($dupeUser,$dupId,$dup['revision'],request_key(),'submit',[]);
$dupView=dr_view($dupeUser,$dupId);
expect_error(fn()=>dr_act($dupeUser,$dupId,$dupView['revision'],request_key(),'submit',['signals'=>['order_record','order_record','packing_photo','chat_log']]),422,'a duplicate multi selection is rejected');
expect_error(fn()=>dr_act($dupeUser,$dupId,$dupView['revision'],request_key(),'submit',['signals'=>['order_record','not_a_real_option','packing_photo','chat_log']]),422,'an unknown option is rejected');
expect_error(fn()=>dr_act($dupeUser,$dupId,$dupView['revision'],request_key(),'submit',['signals'=>['order_record','packing_photo','chat_log']]),422,'a short selection is rejected');
same((int)q('SELECT COUNT(*) FROM darycheh_actions WHERE attempt_id=?',[$dupId])->fetchColumn(),2,'rejected payloads leave no action rows');

echo "\nidempotency, concurrency and ownership\n";
$owner=account('09120000003');
$intruder=account('09120000004');
$idemKey=request_key();
$first=dr_start($owner,'priority-under-deadline',$idemKey);
$second=dr_start($owner,'priority-under-deadline',$idemKey);
same($first['attempt_id'],$second['attempt_id'],'the same start request key returns the same attempt');
same($first['revision'],$second['revision'],'the replay returns the same revision');
$view=dr_view($owner,$first['attempt_id']);
$actionKey=request_key();
$payload=payload_for($view['stage'],$view);
$act=dr_act($owner,$first['attempt_id'],$view['revision'],$actionKey,'submit',$payload);
$replay=dr_act($owner,$first['attempt_id'],$view['revision'],$actionKey,'submit',$payload);
same($act,$replay,'the same action key replays the same receipt');
expect_error(fn()=>dr_act($owner,$first['attempt_id'],$view['revision'],$actionKey,'submit',['picks'=>['sla','blocker','revenue']]),409,'a reused key with different data is rejected');
expect_error(fn()=>dr_act($owner,$first['attempt_id'],$view['revision'],request_key(),'submit',$payload),409,'a stale revision is rejected');
expect_error(fn()=>dr_view($intruder,$first['attempt_id']),404,'another account cannot read the attempt');
expect_error(fn()=>dr_act($intruder,$first['attempt_id'],$replay['revision'],request_key(),'submit',$payload),404,'another account cannot act on the attempt');

echo "\nengine 1 regression — the stored order simulation still works\n";
$legacy=account('09120000005');
$legacyDef=require ROOT.'/content/darycheh.php';
$legacyStart=dr_start($legacy,$legacyDef['scenario_key'],request_key());
$legacyId=$legacyStart['attempt_id'];
$lv=dr_view($legacy,$legacyId);
same($lv['engine'] ?? '1','1','engine 1 view reports its engine');
same($lv['stage']['kind'],'intro','engine 1 starts at the intro');
dr_act($legacy,$legacyId,$lv['revision'],request_key(),'submit',[]);
$lv=dr_view($legacy,$legacyId);
same($lv['stage']['kind'],'evidence','engine 1 intro advances to evidence');
$evidenceOptions=$legacyDef['steps']['evidence']['fields']['selected']['options'];
$correctEvidence=array_slice(array_keys($evidenceOptions),0,4);
dr_act($legacy,$legacyId,$lv['revision'],request_key(),'submit',['selected'=>$correctEvidence]);
$lv=dr_view($legacy,$legacyId);
same($lv['stage']['kind'],'problem','engine 1 evidence accepted');
$correctProblem=[];
foreach ($legacyDef['steps']['problem']['fields'] as $key=>$field) $correctProblem[$key]=$legacyDef['rubric']['problem'][$key];
dr_act($legacy,$legacyId,$lv['revision'],request_key(),'submit',$correctProblem);
$lv=dr_view($legacy,$legacyId);
same($lv['stage']['kind'],'solution','engine 1 problem accepted');
dr_act($legacy,$legacyId,$lv['revision'],request_key(),'submit',['order'=>array_keys($legacyDef['operations'])]);
$lv=dr_view($legacy,$legacyId);
same($lv['stage']['kind'],'consequence','engine 1 solution accepted');
$predictions=[];
foreach ($legacyDef['tests'] as $test) $predictions[$test['key']]=$test['expected'];
dr_act($legacy,$legacyId,$lv['revision'],request_key(),'submit',$predictions);
$lv=dr_view($legacy,$legacyId);
same($lv['stage']['kind'],'feedback','engine 1 consequence accepted');
truthy($lv['main']['passed'],'engine 1 optimal path passes its tests');
same($lv['main']['score'],16,'engine 1 optimal path scores 16 of 16');
dr_act($legacy,$legacyId,$lv['revision'],request_key(),'submit',[]);
$lv=dr_view($legacy,$legacyId);
same($lv['stage']['kind'],'retry','engine 1 feedback advances to the retry decision');
dr_act($legacy,$legacyId,$lv['revision'],request_key(),'submit',['route'=>'continue']);
$lv=dr_view($legacy,$legacyId);
same($lv['stage']['kind'],'transfer','engine 1 continue route reaches transfer');
same($lv['bundle']['previously_exposed'],false,'a fresh transfer bundle is independent');
$transfer=['cause'=>'duplicate','order'=>'before','remaining'=>$legacyDef['transfer_bundles'][$lv['bundle']['key']]['remaining'],'test'=>'invalid'];
dr_act($legacy,$legacyId,$lv['revision'],request_key(),'submit',$transfer);
$lv=dr_view($legacy,$legacyId);
same($lv['stage']['kind'],'transfer_feedback','engine 1 transfer evaluated');
dr_act($legacy,$legacyId,$lv['revision'],request_key(),'submit',['route'=>'finish']);
$lv=dr_view($legacy,$legacyId);
same($lv['stage']['kind'],'report','engine 1 reaches the report');
same($lv['status'],'completed','engine 1 attempt is completed');
same($lv['summary']['score'],20,'engine 1 optimal path scores 20 of 20');
truthy($lv['summary']['is_independent'],'engine 1 summary is independent');

echo "\nprogress projection\n";
$progress=dr_progress($learner);
truthy(count($progress['groups'])>0,'completed attempts produce progress groups');
truthy(count($progress['skill_groups'])>0,'completed attempts produce skill groups');

echo "\nall darecheh checks passed\n";
