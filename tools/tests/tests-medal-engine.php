<?php

// Automatic Skill Medal engine (task 05).
//
// Runs against a fresh SQLite database built from the deployed schema and
// migrations. Covers the shipped-off default, the policy gate, verified
// evidence, the scoring math, one-step promotion with no demotion, the three
// domain event adapters through real fixture rows, the promotion notification
// read marks and the Copper initialization/backfill statements.

define('ROOT', getenv('APP_ROOT') ?: '/var/www/noventix');
$work = getenv('MEDAL_ENGINE_WORK') ?: '/tmp/nt-medal-engine';
if (!is_dir($work) && !mkdir($work, 0775, true) && !is_dir($work)) { fwrite(STDERR, "cannot create $work\n"); exit(1); }
putenv('DB_DSN=sqlite:'.(getenv('MEDAL_ENGINE_DB') ?: $work.'/db.sqlite'));
putenv('LOG_DIR='.$work.'/logs');
putenv('LOG_LEVEL=debug');
putenv('APP_ENV=test');
foreach (glob($work.'/logs/app-*.log*') ?: [] as $staleLog) @unlink($staleLog);
require ROOT.'/src/app.php';

function ok(string $m): void { echo "  ok  $m\n"; }
function bad(string $m): never { fwrite(STDERR,"FAIL: $m\n"); exit(1); }
function same($got,$want,string $what): void { if ($got!==$want) bad("$what: got ".var_export($got,true).', expected '.var_export($want,true)); ok($what); }
function truthy($got,string $what): void { if (!$got) bad("$what: expected a truthy value, got ".var_export($got,true)); ok($what); }
function falsy($got,string $what): void { if ($got) bad("$what: expected a falsy value, got ".var_export($got,true)); ok($what); }
function me_count(string $sql,array $params=[]): int { return (int)q($sql,$params)->fetchColumn(); }

db()->exec('PRAGMA busy_timeout=15000');
if (me_count('SELECT COUNT(*) FROM users')>0) {
    fwrite(STDERR,"FAIL: this suite needs a fresh database (run it through tools/tests/run.sh)\n");
    exit(1);
}

// ------------------------------------------------------------------ fixtures

$mePhone=0;
function me_user(string $name='کاربر'): int {
    global $mePhone;
    $mePhone++;
    q('INSERT INTO users(name,phone) VALUES (?,?)',[$name,sprintf('0912555%04d',$mePhone)]);
    return (int)db()->lastInsertId();
}
function me_policy_arrays(): array {
    $row=q('SELECT * FROM medal_evaluation_policies WHERE policy_version=1 AND active=0')->fetch();
    if (!$row) bad('the migration did not seed proposed policy version 1');
    return medal_policy_decode($row);
}
function me_policy_save_valid(array $policy): array {
    return medal_policy_save($policy['weights'],$policy['thresholds'],$policy['requirements']);
}
$courseId=null; $lessonCounter=0;
function me_lesson(): int {
    global $courseId,$lessonCounter;
    $lessonCounter++;
    if ($courseId===null) {
        q('INSERT INTO courses(slug,title,description,status) VALUES (?,?,?,?)',['me-course','دورهٔ آزمون','توضیح','published']);
        $courseId=(int)db()->lastInsertId();
    }
    q('INSERT INTO lessons(course_id,title,content,position,status) VALUES (?,?,?,?,?)',[$courseId,'درس '.$lessonCounter,'متن',$lessonCounter,'published']);
    return (int)db()->lastInsertId();
}
function me_quiz_attempt(int $userId,int $lessonId,int $score=90,?int $passed=1,string $state='submitted',int $attemptNo=1): int {
    q('INSERT INTO quiz_attempts(user_id,lesson_id,quiz_version,attempt_no,question_order,option_orders,pass_percent,question_count,state,position,submitted_at,score_percent,correct_count,incorrect_count,unanswered_count,passed) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',[
        $userId,$lessonId,'v1',$attemptNo,'[]','{}',70,3,$state,0,$state==='submitted'?'2026-01-05 10:00:00':null,$score,3,0,0,$passed,
    ]);
    return (int)db()->lastInsertId();
}
function me_project_fixture(int $userId,int $catalogIndex=100,string $completedAt='2026-01-06 10:00:00',string $snapshotText='print(1)'.PHP_EOL,array $checkOverrides=[]): array {
    $definition=lp_definition($catalogIndex);
    if (!$definition) bad('catalog definition '.$catalogIndex.' is missing');
    $snapshot=json_encode(['main.py'=>$snapshotText],JSON_THROW_ON_ERROR);
    $snapshotHash=hash('sha256',$snapshot);
    $checks=[];
    for ($i=1;$i<=3;$i++) $checks[]=array_merge(['passed'=>true,'execution_state'=>'succeeded'],$checkOverrides[$i-1] ?? []);
    $assessment=['passed'=>true,'key'=>$definition['key'],'version'=>lp_version(),'met'=>3,'total'=>3,'checks'=>$checks];
    $result=json_encode(['state'=>'succeeded','assessment'=>$assessment],JSON_THROW_ON_ERROR);
    q('INSERT INTO projects(user_id,catalog_index) VALUES (?,?)',[$userId,$catalogIndex]);
    $projectId=(int)db()->lastInsertId();
    q('INSERT INTO workspace_runs(project_id,request_key,revision,entrypoint,snapshot_json,assessment_key,assessment_version,state,result_json,created_at) VALUES (?,?,?,?,?,?,?,?,?,?)',[
        $projectId,'req-'.$projectId,3,'main.py',$snapshot,$definition['key'],lp_version(),'succeeded',$result,$completedAt,
    ]);
    $runId=(int)db()->lastInsertId();
    q('INSERT INTO project_completions(user_id,learning_key,project_id,run_id,revision,snapshot_hash,assessment_version,xp,completed_at) VALUES (?,?,?,?,?,?,?,?,?)',[
        $userId,$definition['key'],$projectId,$runId,3,$snapshotHash,lp_version(),$definition['xp'],$completedAt,
    ]);
    return ['project_id'=>$projectId,'run_id'=>$runId,'key'=>$definition['key'],'xp'=>(int)$definition['xp'],'definition'=>$definition];
}
function me_darycheh_fixture(int $userId,string $scenarioKey='me-scenario',string $engineVersion='2',int $difficulty=2,int $passed=1,int $independent=1,string $support='none',int $score=8,int $maxScore=10,string $evaluatedAt='2026-01-07 10:00:00'): array {
    $definition=json_encode(['scenario_key'=>$scenarioKey,'difficulty'=>$difficulty],JSON_THROW_ON_ERROR);
    q('INSERT INTO darycheh_releases(scenario_key,content_version,definition_schema_version,engine_version,assessment_version,definition_hash,definition_json,availability) VALUES (?,?,?,?,?,?,?,?)',[
        $scenarioKey,'v1',1,$engineVersion,'a1',hash('sha256',$definition),$definition,'available',
    ]);
    $releaseId=(int)db()->lastInsertId();
    q('INSERT INTO darycheh_attempts(user_id,release_id,scenario_key,attempt_no,start_request_key,start_fingerprint,status,active_slot,current_step_key,revision,state_json,completed_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)',[
        $userId,$releaseId,$scenarioKey,1,'start-'.$userId.'-'.$scenarioKey,'fp-'.$userId,'completed',null,'summary',2,'{}','2026-01-07 09:30:00',
    ]);
    $attemptId=(int)db()->lastInsertId();
    q('INSERT INTO darycheh_actions(attempt_id,seq,request_key,request_fingerprint,action_type,step_key,base_revision,result_revision,payload_json,outcome_json,result_state_hash) VALUES (?,?,?,?,?,?,?,?,?,?,?)',[
        $attemptId,1,'action-1','fp-a1','submit','summary',0,1,'{}','{}','hash-1',
    ]);
    q('INSERT INTO darycheh_evaluations(attempt_id,source_action_seq,scope,round_no,assessment_hash,input_hash,evidence_json,result_json,score,max_score,passed,support_level,is_independent,created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)',[
        $attemptId,1,'summary',1,'ah-1','ih-1','{}','{}',$score,$maxScore,$passed,$support,$independent,$evaluatedAt,
    ]);
    $evaluationId=(int)db()->lastInsertId();
    return ['attempt_id'=>$attemptId,'evaluation_id'=>$evaluationId,'scenario_key'=>$scenarioKey];
}
function me_record(int $userId,string $category,string $sourceType,string $sourceId,float $score,float $complexity,string $at,array $meta,int $policyVersion): array {
    return medal_evidence_record($userId,$category,$sourceType,$sourceId,$score,$complexity,$at,$meta,$policyVersion);
}
function me_activate(): void {
    q("UPDATE gamification_config SET svalue='1' WHERE skey='medal_auto_enabled'");
}
function me_deactivate(): void {
    q("UPDATE gamification_config SET svalue='0' WHERE skey='medal_auto_enabled'");
}

// ------------------------------------------------- A. shipped-off default gate

echo "\nA. The engine ships off and does nothing without approval\n";
same(medal_auto_enabled(),false,'medal_auto_enabled() is false by default');
same(medal_policy_active(),null,'no policy is active by default');
same(me_count('SELECT COUNT(*) FROM medal_evaluation_policies'),1,'the migration seeds exactly one proposed policy');
same(me_count('SELECT COUNT(*) FROM medal_evaluation_policies WHERE active=1'),0,'the seeded policy is inactive');
same(me_count('SELECT COUNT(*) FROM medal_ranks'),7,'all seven ranks are seeded');
$seeded=me_policy_arrays();
same($seeded['version'],1,'the seeded policy is version 1');
same(array_keys($seeded['weights']),['project','assessment','challenge','consistency'],'the seeded weights name the three evidence categories and consistency');
same($seeded['thresholds']['copper'],0,'Copper has no score threshold');
truthy($seeded['thresholds']['titanium']> $seeded['thresholds']['diamond'] && $seeded['thresholds']['titanium']<=100,'the top threshold is above the previous one and at most 100');
$summary=medal_engine_summary();
same($summary['auto_enabled'],false,'the summary reports automatic promotion off');
same($summary['policy'],null,'the summary reports no active policy');
same($summary['scored_users'],0,'nobody is scored yet');
same($summary['promotions'],0,'no automatic promotions exist');

$uGate=me_user('کاربر دروازه');
$noPolicy=medal_recalculate($uGate);
same($noPolicy['ok'],false,'recalculate refuses without an active policy');
same($noPolicy['reason'],'no_active_policy','the refusal names the missing active policy');
same(me_count('SELECT COUNT(*) FROM medal_evidence'),0,'no evidence is written without a policy');
same(me_count('SELECT COUNT(*) FROM medal_skill_scores'),0,'no score is written without a policy');

$gateEvent=['user_id'=>$uGate,'event_type'=>'learning.quiz_passed','payload'=>['lesson_id'=>1,'attempt_id'=>1,'score_percent'=>90,'attempt_no'=>1]];
same(medal_event_handler($gateEvent)['skip'] ?? null,'rules_disabled','with the gate off the handler skips as rules_disabled');
me_activate();
same(medal_event_handler($gateEvent)['skip'] ?? null,'policy_not_approved','with the gate on but no active policy the handler skips as policy_not_approved');
me_deactivate();
same(medal_event_handler($gateEvent)['skip'] ?? null,'rules_disabled','turning the gate back off restores the skip');
same(me_count('SELECT COUNT(*) FROM medal_evidence'),0,'a skipped handler records no evidence');

// ------------------------------------------------- B. policy shape and version

echo "\nB. A policy is validated, versioned and activated explicitly\n";
$before=me_policy_arrays();
$badWeight=$before['weights']; $badWeight['project']=39;
same(medal_policy_save($badWeight,$before['thresholds'],$before['requirements'])['reason'],'invalid_policy','weights that do not total 100 are refused');
$negative=$before['weights']; $negative['project']=-1; $negative['consistency']=56;
same(medal_policy_save($negative,$before['thresholds'],$before['requirements'])['reason'],'invalid_policy','a negative weight is refused');
$badThreshold=$before['thresholds']; $badThreshold['silver']=30;
same(medal_policy_save($before['weights'],$badThreshold,$before['requirements'])['reason'],'invalid_policy','a threshold that does not rise is refused');
$highThreshold=$before['thresholds']; $highThreshold['titanium']=101;
same(medal_policy_save($before['weights'],$highThreshold,$before['requirements'])['reason'],'invalid_policy','a threshold above 100 is refused');
$badCopper=$before['thresholds']; $badCopper['copper']=5;
same(medal_policy_save($before['weights'],$badCopper,$before['requirements'])['reason'],'invalid_policy','a non-zero starting threshold is refused');
$missingRequirement=$before['requirements']; unset($missingRequirement['bronze']);
same(medal_policy_save($before['weights'],$before['thresholds'],$missingRequirement)['reason'],'invalid_policy','a rank without minimum evidence is refused');
$badRequirement=$before['requirements']; $badRequirement['bronze']['project']='1';
same(medal_policy_save($before['weights'],$before['thresholds'],$badRequirement)['reason'],'invalid_policy','a non-integer minimum evidence count is refused');
same(me_count('SELECT COUNT(*) FROM medal_evaluation_policies'),1,'no invalid save created a policy row');
same(medal_policy_active(),null,'invalid saves left no policy active');

$saved=me_policy_save_valid($before);
truthy($saved['ok'],'a valid policy saves');
same($saved['reason'],'saved','the save reports saved');
same($saved['version'],2,'the new policy is version 2');
$active=medal_policy_active();
truthy($active!==null,'the saved policy becomes active');
same($active['version'],2,'the active policy is the newly saved version');
same(me_count('SELECT COUNT(*) FROM medal_evaluation_policies WHERE active=1'),1,'exactly one policy row is active');
same(me_count('SELECT active FROM medal_evaluation_policies WHERE policy_version=1'),0,'the previous version is deactivated');
same($active['weights'],$before['weights'],'the saved weights are read back unchanged');
same($active['thresholds'],$before['thresholds'],'the saved thresholds are read back unchanged');
same($active['requirements'],$before['requirements'],'the saved minimum evidence is read back unchanged');

// --------------------------------------------------------- C. evidence ledger

echo "\nC. Evidence is validated, recorded once and deduplicated\n";
$validations=[
    'unknown user'=>medal_evidence_validate(999999,'project','project_run','p:1',90,1,'2026-01-01 10:00:00'),
    'unknown category'=>medal_evidence_validate($uGate,'xp','project_run','p:1',90,1,'2026-01-01 10:00:00'),
    'invalid source type'=>medal_evidence_validate($uGate,'project','Bad Type','p:1',90,1,'2026-01-01 10:00:00'),
    'invalid source id'=>medal_evidence_validate($uGate,'project','project_run','has a space',90,1,'2026-01-01 10:00:00'),
    'score above 100'=>medal_evidence_validate($uGate,'project','project_run','p:1',101,1,'2026-01-01 10:00:00'),
    'negative score'=>medal_evidence_validate($uGate,'project','project_run','p:1',-1,1,'2026-01-01 10:00:00'),
    'zero complexity'=>medal_evidence_validate($uGate,'project','project_run','p:1',90,0,'2026-01-01 10:00:00'),
    'complexity above 1'=>medal_evidence_validate($uGate,'project','project_run','p:1',90,1.2,'2026-01-01 10:00:00'),
    'malformed evidence time'=>medal_evidence_validate($uGate,'project','project_run','p:1',90,1,'01/01/2026'),
];
$expectedErrors=[
    'unknown user'=>'user_not_found','unknown category'=>'invalid_category','invalid source type'=>'invalid_source_type',
    'invalid source id'=>'invalid_source_id','score above 100'=>'invalid_score','negative score'=>'invalid_score',
    'zero complexity'=>'invalid_complexity','complexity above 1'=>'invalid_complexity','malformed evidence time'=>'invalid_evidence_time',
];
foreach ($validations as $label=>$error) same($error,$expectedErrors[$label],$label.' is refused with '.$expectedErrors[$label]);
same(medal_evidence_validate($uGate,'project','project_run','project:k:run:1',90,1,'2026-01-01 10:00:00'),null,'a valid evidence request passes validation');

$first=me_record($uGate,'project','project_run','project:k:run:1',90.126,0.85678,'2026-01-01 10:00:00',['project_key'=>'k','run_id'=>1],2);
truthy($first['ok'],'valid evidence is recorded');
truthy($first['inserted'],'the first delivery inserts');
same($first['reason'],'recorded','the first delivery reports recorded');
truthy(is_int($first['id']) && $first['id']>0,'the new evidence row has an id');
$row=q('SELECT * FROM medal_evidence WHERE id=?',[$first['id']])->fetch();
same((float)$row['score'],90.13,'the score is stored rounded to two decimals');
same((float)$row['complexity'],0.8568,'the complexity is stored rounded to four decimals');
same((int)$row['policy_version'],2,'the evidence keeps the policy version that recorded it');

$second=me_record($uGate,'project','project_run','project:k:run:1',10,0.1,'2026-02-01 10:00:00',['project_key'=>'other'],2);
truthy($second['ok'],'a duplicate delivery is still a valid call');
falsy($second['inserted'],'the duplicate does not insert');
same($second['reason'],'duplicate','the duplicate reports duplicate');
same($second['id'],$first['id'],'the duplicate resolves to the existing row');
same(me_count('SELECT COUNT(*) FROM medal_evidence WHERE user_id=?',[$uGate]),1,'the duplicate leaves one row');
same((float)q('SELECT score FROM medal_evidence WHERE id=?',[$first['id']])->fetchColumn(),90.13,'the duplicate does not overwrite the original score');
$invalid=me_record($uGate,'project','project_run','p:bad',150,1,'2026-01-01 10:00:00',[],2);
falsy($invalid['ok'],'invalid evidence is not recorded');
same($invalid['reason'],'invalid_score','the refusal carries the validation reason');

// ------------------------------------------------------------- D. scoring math

echo "\nD. Scoring uses diminishing returns and one signal per competence\n";
same(medal_diminishing_sum([]),0.0,'no contributions score zero');
same(medal_diminishing_sum([1]),63.21,'one full contribution scores 63.21');
same(medal_diminishing_sum([1,1]),86.47,'a second full contribution adds less than the first');
same(medal_diminishing_sum([2]),63.21,'a contribution above 1 is clamped');
same(medal_diminishing_sum([-1]),0.0,'a negative contribution is ignored');

function me_calc_row(string $category,string $sourceId,float $score,float $complexity,string $at,array $meta): array {
    return ['category'=>$category,'source_id'=>$sourceId,'score'=>$score,'complexity'=>$complexity,'evidence_at'=>$at,'metadata'=>$meta];
}
$single=[me_calc_row('project','project:p1:run:1',100,1,'2026-01-01 10:00:00',['project_key'=>'p1'])];
$calc=medal_calculate($single,$before);
same($calc['components']['project']['score'],63.21,'one full project scores 63.21 in its category');
same($calc['components']['assessment']['score'],0.0,'no assessment evidence scores zero');
same($calc['components']['challenge']['score'],0.0,'no challenge evidence scores zero');
same($calc['components']['consistency']['score'],16.75,'one signal gives 16.75 consistency (days 8 + volume 3.75 + coverage 5)');
same($calc['components']['project']['points'],25.28,'project contributes weight 40% of 63.21');
same($calc['components']['consistency']['points'],2.51,'consistency contributes weight 15% of 16.75');
same($calc['score'],27.8,'the weighted total is 27.8');
same($calc['evidence_count'],1,'one canonical signal');
same($calc['counts'],['project'=>1,'assessment'=>0,'challenge'=>0],'counts report one project');

$sameProject=array_merge($single,[me_calc_row('project','project:p1:run:2',40,1,'2026-01-02 10:00:00',['project_key'=>'p1'])]);
$calcSame=medal_calculate($sameProject,$before);
same($calcSame['score'],27.8,'a weaker second row for the same project adds nothing');
same($calcSame['counts']['project'],1,'the same project counts once');
same($calcSame['evidence_count'],1,'the same project is one canonical signal');

$twoLessons=array_merge($single,[
    me_calc_row('assessment','quiz:1',60,1,'2026-01-02 10:00:00',['lesson_id'=>1]),
    me_calc_row('assessment','quiz:2',90,1,'2026-01-03 10:00:00',['lesson_id'=>1]),
]);
$calcAssess=medal_calculate($twoLessons,$before);
same($calcAssess['counts']['assessment'],1,'two attempts on one lesson count as one assessment');
same($calcAssess['components']['assessment']['score'],55.51,'the best attempt on the lesson is used (90 -> 55.51)');
same($calcAssess['evidence_count'],2,'the repeated lesson adds no canonical signal');

$moreAssessment=array_merge($twoLessons,[me_calc_row('assessment','quiz:3',50,1,'2026-01-04 10:00:00',['lesson_id'=>2])]);
$calcMore=medal_calculate($moreAssessment,$before);
same($calcMore['counts']['assessment'],2,'a second lesson counts as a second assessment');
truthy($calcMore['components']['assessment']['score']>$calcAssess['components']['assessment']['score'],'a second lesson raises the assessment category');
same($calcMore['evidence_count'],3,'the second lesson adds a canonical signal');

$manyDuplicates=array_merge($single,array_fill(0,8,me_calc_row('assessment','quiz:9',90,1,'2026-01-05 10:00:00',['lesson_id'=>7])));
$calcDup=medal_calculate($manyDuplicates,$before);
same($calcDup['counts']['assessment'],1,'nine rows on one lesson count as one assessment');
same($calcDup['evidence_count'],2,'nine rows on one lesson add one canonical signal');

$challenge=medal_calculate([me_calc_row('challenge','darycheh:1:1',100,0.7,'2026-01-08 10:00:00',['scenario_key'=>'s1'])],$before);
truthy($challenge['components']['challenge']['score']>0,'a challenge contributes to its category');
same($challenge['counts'],['project'=>0,'assessment'=>0,'challenge'=>1],'the challenge counts one scenario');

$expectedRequirements=['bronze'=>['project'=>1,'assessment'=>1,'challenge'=>0],'titanium'=>['project'=>6,'assessment'=>6,'challenge'=>5]];
foreach ($expectedRequirements as $rankKey=>$expected) same(medal_rank_requirement($before,$rankKey),$expected,'the '.$rankKey.' minimum evidence is read from the policy');
truthy(medal_requirements_met(['project'=>1,'assessment'=>1,'challenge'=>0],$expectedRequirements['bronze']),'met counts satisfy the minimum');
falsy(medal_requirements_met(['project'=>1,'assessment'=>0,'challenge'=>0],$expectedRequirements['bronze']),'a missing category fails the minimum');
same(medal_rank_by_order(3)['key'] ?? null,'silver','rank order 3 resolves to Silver');
same(medal_rank_by_order(8),null,'there is no eighth rank');

// -------------------------------------- E. lifecycle, gating, one-step, no demotion

echo "\nE. Initialization, gating, one-step promotion and no demotion\n";
$uInit=me_user('کاربر آغاز');
$init=medal_initialize_user($uInit);
truthy($init['ok'],'initialization succeeds');
same($init['reason'],'assigned','the first initialization assigns Copper');
truthy($init['changed'],'the first initialization is a change');
same(medal_current($uInit)['key'],'copper','the learner now holds Copper as a real row');
same(medal_current($uInit)['source'],'initial','the row records the initial source');
$hist=medal_history($uInit);
same(count($hist),1,'initialization writes one history row');
same($hist[0]['previous_rank'],null,'the initial history has no previous rank');
same($hist[0]['new_rank'],'copper','the initial history records Copper');
same($hist[0]['source'],'initial','the initial history records the initial source');
same($hist[0]['new_score'],0.0,'the initial history records score zero');
$again=medal_initialize_user($uInit);
same($again['reason'],'already','a second initialization reports already');
falsy($again['changed'],'a second initialization changes nothing');
same(count(medal_history($uInit)),1,'a second initialization writes no extra history');
same(medal_assign($uInit,'copper','تلاش برای ثبت دوبارهٔ آغاز','initial','system')['reason'],'already','an initial assignment never duplicates an existing rank');

$uGateInit=medal_initialize_user($uGate,55.5);
truthy($uGateInit['changed'],'initializing with a score stores it');
$gateHist=medal_history($uGate);
same($gateHist[0]['new_score'],55.5,'the initial history keeps the supplied score');
same($gateHist[0]['policy_version'],2,'the initial history records the active policy version');

// Learner C: enough for Bronze, but the gate is off.
$uC=me_user('کاربر گیت');
medal_initialize_user($uC);
me_record($uC,'project','project_run','project:c:run:1',100,1,'2026-01-10 10:00:00',['project_key'=>'c1'],2);
me_record($uC,'assessment','quiz_attempt','quiz:101',100,1,'2026-01-11 10:00:00',['lesson_id'=>101],2);
me_deactivate();
$off=medal_recalculate($uC);
truthy($off['ok'],'recalculation works while promotion is off');
same($off['promoted'],null,'with the gate off nothing is promoted');
same(medal_current($uC)['key'],'copper','the learner stays Copper while the gate is off');
truthy($off['score']>=30,'the evidence alone reaches the Bronze threshold');
$policyNow=medal_policy_active();
$progress=medal_progress($policyNow,medal_current($uC),['score'=>$off['score']],medal_evidence_counts(medal_evidence_rows($uC)));
truthy($progress['eligible'],'the learner is eligible for the next rank');
same($progress['next']['key'],'bronze','the next rank is Bronze');
same($progress['requirements_met'],true,'the minimum evidence is met');
same($progress['score_met'],true,'the score threshold is met');
same((float)$progress['remaining'],0.0,'no score remains to the threshold');
$changesBefore=me_count('SELECT COUNT(*) FROM medal_score_changes WHERE user_id=?',[$uC]);
$offAgain=medal_recalculate($uC);
same($offAgain['score'],$off['score'],'recalculating unchanged evidence gives the same score');
same(me_count('SELECT COUNT(*) FROM medal_score_changes WHERE user_id=?',[$uC]),$changesBefore,'an unchanged score writes no score-change row');
same(me_count('SELECT COUNT(*) FROM user_medal_history WHERE user_id=?',[$uC]),1,'no promotion history exists while the gate is off');
$changeRow=q('SELECT * FROM medal_score_changes WHERE user_id=? ORDER BY id ASC LIMIT 1',[$uC])->fetch();
same($changeRow['previous_score'],null,'the first score change starts from null');
same((float)$changeRow['new_score'],$off['score'],'the score change records the new score');
same((int)$changeRow['policy_version'],2,'the score change records the policy version');

me_activate();
$on=medal_recalculate($uC);
same($on['promoted'],'bronze','with the gate on and policy active the eligible learner is promoted to Bronze');
same(medal_current($uC)['key'],'bronze','the current rank is Bronze');
$promo=medal_history($uC);
same(count($promo),2,'the promotion adds one history row');
same($promo[1]['previous_rank'],'copper','the promotion history names the previous rank');
same($promo[1]['new_rank'],'bronze','the promotion history names the new rank');
same($promo[1]['source'],'skill-engine','the promotion history records the skill engine source');
same($promo[1]['assigned_by'],'system','the promotion was made by the system');
same($promo[1]['policy_version'],2,'the promotion history records the policy version');
same($promo[1]['new_score'],$on['score'],'the promotion history records the new score');
truthy(is_array($promo[1]['evidence_refs']) && count($promo[1]['evidence_refs'])===2,'the promotion history references the evidence used');
$ref=$promo[1]['evidence_refs'][0];
same(array_keys($ref),['category','source_type','source_id','evidence_id'],'each evidence reference names the source and the evidence row');
truthy(me_count('SELECT COUNT(*) FROM medal_evidence WHERE id=?',[$ref['evidence_id']])===1,'the referenced evidence row exists');
$onAgain=medal_recalculate($uC);
same($onAgain['promoted'],null,'a learner who does not meet the next rank is not promoted again');
same(medal_current($uC)['key'],'bronze','the rank is unchanged by the repeat');
same(count(medal_history($uC)),2,'the repeat writes no promotion history');

// No demotion: removing evidence lowers the score but never the rank.
me_record($uC,'project','project_run','project:c:run:2',100,1,'2026-01-12 10:00:00',['project_key'=>'c2'],2);
$higher=medal_recalculate($uC);
truthy($higher['score']>=$off['score'],'a second verified project raises the score');
q("DELETE FROM medal_evidence WHERE user_id=? AND source_id='project:c:run:2'",[$uC]);
$lower=medal_recalculate($uC);
truthy($lower['score']<$higher['score'],'removing evidence lowers the recomputed score');
same($lower['promoted'],null,'a lower score never produces a promotion');
same(medal_current($uC)['key'],'bronze','the earned Bronze rank is kept when the score drops');
same(count(medal_history($uC)),2,'a lower score adds no history row');

// Learner D: eligible for the top rank, but each calculation promotes one step.
$uD=me_user('کاربر پلکان');
medal_initialize_user($uD);
$days=['2026-01-01','2026-01-02','2026-01-03','2026-01-04','2026-01-05','2026-01-06'];
foreach ($days as $i=>$day) {
    me_record($uD,'project','project_run','project:d'.$i.':run:'.$i,100,1,$day.' 09:00:00',['project_key'=>'d'.$i],2);
    me_record($uD,'assessment','quiz_attempt','quiz:d'.$i,90,1,$day.' 10:00:00',['lesson_id'=>200+$i],2);
    me_record($uD,'challenge','darycheh_evaluation','darycheh:d'.$i,$i===5?100:85,0.85,$day.' 11:00:00',['scenario_key'=>'ds'.$i],2);
}
$firstStep=medal_recalculate($uD);
same($firstStep['promoted'],'bronze','the first calculation promotes exactly one step to Bronze');
same(medal_current($uD)['key'],'bronze','the learner holds Bronze after the first calculation');
truthy($firstStep['score']>=60,'the score already meets a higher threshold');
$secondStep=medal_recalculate($uD);
same($secondStep['promoted'],'silver','the second calculation promotes one step to Silver');
$thirdStep=medal_recalculate($uD);
same($thirdStep['promoted'],'gold','the third calculation promotes one step to Gold');
same(medal_current($uD)['key'],'gold','the learner holds Gold after three calculations');
$historyD=medal_history($uD);
same(count($historyD),4,'four history rows: initial, Bronze, Silver, Gold');
same(array_column($historyD,'new_rank'),['copper','bronze','silver','gold'],'history records every step in order');
same(array_column($historyD,'previous_rank'),[null,'copper','bronze','silver'],'each promotion names its predecessor');
foreach ([1,2,3] as $index) {
    same($historyD[$index]['source'],'skill-engine','step '.$index.' is an automatic promotion');
    same($historyD[$index]['assigned_by'],'system','step '.$index.' was assigned by the system');
    truthy(count($historyD[$index]['evidence_refs'])>0,'step '.$index.' references evidence');
}
$changesD=q('SELECT previous_score,new_score FROM medal_score_changes WHERE user_id=? ORDER BY id ASC',[$uD])->fetchAll();
truthy(count($changesD)>=1,'score changes are recorded for the learner');
same($changesD[0]['previous_score'],null,'the first score change starts from null');
same((float)$changesD[0]['new_score'],$firstStep['score'],'the first score change records the first score');

// --------------------------------------------------- F. domain event adapters

echo "\nF. Only verified domain records become evidence\n";
$uProj=me_user('کاربر پروژه');
$projFix=me_project_fixture($uProj,100);
$projectEvent=['user_id'=>$uProj,'event_type'=>'project.completed','payload'=>['project_id'=>$projFix['project_id'],'run_id'=>$projFix['run_id'],'xp'=>$projFix['xp']]];
$projectEvidence=medal_event_evidence($projectEvent);
truthy(is_array($projectEvidence),'a fully passed, hash-matching completion yields evidence');
same($projectEvidence['category'],'project','the completion is project evidence');
same($projectEvidence['source_type'],'project_run','the source type is project_run');
same($projectEvidence['source_id'],'project:'.$projFix['key'].':run:'.$projFix['run_id'],'the source id names the project and run');
same($projectEvidence['score'],100.0,'a fully met assessment scores 100');
same($projectEvidence['complexity'],0.7,'three criteria give complexity 0.7');
same($projectEvidence['evidence_at'],'2026-01-06 10:00:00','the evidence time is the completion time');
same($projectEvidence['metadata']['project_key'],$projFix['key'],'the metadata names the catalog project');
same($projectEvidence['metadata']['criteria'],3,'the metadata records the criterion count');
truthy(medal_event_evidence(['user_id'=>$uProj+9999,'event_type'=>'project.completed','payload'=>$projectEvent['payload']])===null,'another learner cannot claim the completion');
$projOther=me_user('کاربر دیگر');
truthy(medal_event_evidence(['user_id'=>$projOther,'event_type'=>'project.completed','payload'=>$projectEvent['payload']])===null,'a completion cannot be attributed to someone else');
$projFail=me_user('کاربر رد');
$projFailFix=me_project_fixture($projFail,101,'2026-01-06 11:00:00','print(2)'.PHP_EOL,[['passed'=>false]]);
truthy(medal_event_evidence(['user_id'=>$projFail,'event_type'=>'project.completed','payload'=>['project_id'=>$projFailFix['project_id'],'run_id'=>$projFailFix['run_id'],'xp'=>$projFailFix['xp']]])===null,'a failed check rejects the completion');
$projTamper=me_user('کاربر دستکاری');
$projTamperFix=me_project_fixture($projTamper,102);
q('UPDATE workspace_runs SET snapshot_json=? WHERE id=?',['{"main.py":"tampered"}',$projTamperFix['run_id']]);
truthy(medal_event_evidence(['user_id'=>$projTamper,'event_type'=>'project.completed','payload'=>['project_id'=>$projTamperFix['project_id'],'run_id'=>$projTamperFix['run_id'],'xp'=>$projTamperFix['xp']]])===null,'a snapshot that no longer matches its hash is rejected');
$projBadRun=me_user('کاربر اجرای خطا');
$projBadRunFix=me_project_fixture($projBadRun,103);
q("UPDATE workspace_runs SET state='failed' WHERE id=?",[$projBadRunFix['run_id']]);
truthy(medal_event_evidence(['user_id'=>$projBadRun,'event_type'=>'project.completed','payload'=>['project_id'=>$projBadRunFix['project_id'],'run_id'=>$projBadRunFix['run_id'],'xp'=>$projBadRunFix['xp']]])===null,'a run that did not succeed is rejected');
truthy(medal_event_evidence(['user_id'=>$uProj,'event_type'=>'project.completed','payload'=>['project_id'=>$projFix['project_id'],'run_id'=>999999,'xp'=>$projFix['xp']]])===null,'an unknown run is rejected');

$lesson=me_lesson();
$uQuiz=me_user('کاربر آزمون');
$quizId=me_quiz_attempt($uQuiz,$lesson,90,1);
$quizEvent=['user_id'=>$uQuiz,'event_type'=>'learning.quiz_passed','payload'=>['lesson_id'=>$lesson,'attempt_id'=>$quizId,'score_percent'=>90,'attempt_no'=>1]];
$quizEvidence=medal_event_evidence($quizEvent);
truthy(is_array($quizEvidence),'a passed submitted quiz yields evidence');
same($quizEvidence['category'],'assessment','the quiz is assessment evidence');
same($quizEvidence['source_type'],'quiz_attempt','the source type is quiz_attempt');
same($quizEvidence['source_id'],'quiz:'.$quizId,'the source id names the attempt');
same($quizEvidence['score'],90.0,'the evidence records the attempt score');
same($quizEvidence['complexity'],1.0,'a quiz has full complexity');
same($quizEvidence['metadata']['lesson_id'],$lesson,'the metadata names the lesson');
$failedQuiz=me_user('کاربر آزمون رد');
$failedQuizId=me_quiz_attempt($failedQuiz,$lesson,40,0,'submitted',1);
truthy(medal_event_evidence(['user_id'=>$failedQuiz,'event_type'=>'learning.quiz_passed','payload'=>['lesson_id'=>$lesson,'attempt_id'=>$failedQuizId,'score_percent'=>40,'attempt_no'=>1]])===null,'a failed quiz attempt is rejected');
$activeQuiz=me_user('کاربر آزمون باز');
$activeQuizId=me_quiz_attempt($activeQuiz,$lesson,90,null,'active',1);
truthy(medal_event_evidence(['user_id'=>$activeQuiz,'event_type'=>'learning.quiz_passed','payload'=>['lesson_id'=>$lesson,'attempt_id'=>$activeQuizId,'score_percent'=>90,'attempt_no'=>1]])===null,'an unsubmitted quiz attempt is rejected');
truthy(medal_event_evidence(['user_id'=>$uQuiz,'event_type'=>'learning.quiz_passed','payload'=>['lesson_id'=>$lesson+999,'attempt_id'=>$quizId,'score_percent'=>90,'attempt_no'=>1]])===null,'a payload lesson that differs from the attempt is rejected');
$belowPass=me_user('کاربر زیر آستانه');
$belowPassId=me_quiz_attempt($belowPass,$lesson,50,1,'submitted',1);
truthy(medal_event_evidence(['user_id'=>$belowPass,'event_type'=>'learning.quiz_passed','payload'=>['lesson_id'=>$lesson,'attempt_id'=>$belowPassId,'score_percent'=>50,'attempt_no'=>1]])===null,'a score below pass_percent is rejected even if marked passed');

$uDary=me_user('کاربر چالش');
$daryFix=me_darycheh_fixture($uDary,'me-scenario','2',2,1,1,'none',8,10);
$daryEvent=['user_id'=>$uDary,'event_type'=>'darycheh.completed','payload'=>['attempt_id'=>$daryFix['attempt_id'],'scenario_key'=>'me-scenario','independent'=>true]];
$daryEvidence=medal_event_evidence($daryEvent);
truthy(is_array($daryEvidence),'an independent passed Darycheh evaluation yields evidence');
same($daryEvidence['category'],'challenge','the Darycheh evaluation is challenge evidence');
same($daryEvidence['source_type'],'darycheh_evaluation','the source type is darycheh_evaluation');
same($daryEvidence['source_id'],'darycheh:'.$daryFix['attempt_id'].':'.$daryFix['evaluation_id'],'the source id names the attempt and evaluation');
same($daryEvidence['score'],80.0,'the evidence score is the percentage of max_score');
same($daryEvidence['complexity'],0.85,'difficulty 2 gives complexity 0.85');
same($daryEvidence['metadata']['scenario_key'],'me-scenario','the metadata names the scenario');
same($daryEvidence['metadata']['difficulty'],2,'the metadata records the difficulty');
$uHelper=me_user('کاربر کمک‌گرفته');
$helperFix=me_darycheh_fixture($uHelper,'me-scenario-help','2',1,1,0,'hinted');
truthy(medal_event_evidence(['user_id'=>$uHelper,'event_type'=>'darycheh.completed','payload'=>['attempt_id'=>$helperFix['attempt_id'],'scenario_key'=>'me-scenario-help','independent'=>false]])===null,'a hinted evaluation is rejected');
truthy(medal_event_evidence(['user_id'=>$uDary,'event_type'=>'darycheh.completed','payload'=>['attempt_id'=>$daryFix['attempt_id'],'scenario_key'=>'other-scenario','independent'=>true]])===null,'a scenario key that differs from the attempt is rejected');
$uDaryFail=me_user('کاربر چالش رد');
$daryFailFix=me_darycheh_fixture($uDaryFail,'me-scenario-fail','2',1,0,1,'none');
truthy(medal_event_evidence(['user_id'=>$uDaryFail,'event_type'=>'darycheh.completed','payload'=>['attempt_id'=>$daryFailFix['attempt_id'],'scenario_key'=>'me-scenario-fail','independent'=>true]])===null,'a failed evaluation is rejected');
$uDaryV1=me_user('کاربر چالش قدیمی');
$daryV1Fix=me_darycheh_fixture($uDaryV1,'me-scenario-v1','1',1,1,1,'none');
$v1Evidence=medal_event_evidence(['user_id'=>$uDaryV1,'event_type'=>'darycheh.completed','payload'=>['attempt_id'=>$daryV1Fix['attempt_id'],'scenario_key'=>'me-scenario-v1','independent'=>true]]);
same($v1Evidence['complexity']??null,0.7,'a first-engine scenario uses default difficulty 1 (complexity 0.7)');

echo "\nF2. The handler records evidence and the event engine runs it\n";
$uHandler=me_user('کاربر پردازش');
medal_initialize_user($uHandler);
$handlerLesson=me_lesson();
$handlerQuiz=me_quiz_attempt($uHandler,$handlerLesson,95,1,'submitted',1);
$handlerEvent=['user_id'=>$uHandler,'event_type'=>'learning.quiz_passed','payload'=>['lesson_id'=>$handlerLesson,'attempt_id'=>$handlerQuiz,'score_percent'=>95,'attempt_no'=>1]];
$handled=medal_event_handler($handlerEvent);
truthy(isset($handled['medal']),'the handler returns the medal outcome');
same($handled['medal']['evidence_inserted'],true,'the first handled event inserts evidence');
truthy($handled['medal']['score']>0,'the handler recalculates a positive score');
same(me_count('SELECT COUNT(*) FROM medal_evidence WHERE user_id=?',[$uHandler]),1,'one evidence row is stored');
$handledAgain=medal_event_handler($handlerEvent);
same($handledAgain['medal']['evidence_inserted'],false,'a repeated event inserts no second evidence row');
same(me_count('SELECT COUNT(*) FROM medal_evidence WHERE user_id=?',[$uHandler]),1,'the repeated event leaves one evidence row');
$invalidHandled=medal_event_handler(['user_id'=>$failedQuiz,'event_type'=>'learning.quiz_passed','payload'=>['lesson_id'=>$lesson,'attempt_id'=>$failedQuizId,'score_percent'=>40,'attempt_no'=>1]]);
same($invalidHandled['skip']??null,'invalid_or_unverified_evidence','an unverified record is skipped by the handler');

$uDispatchQuiz=me_user('کاربر ارسال آزمون');
$dispatchQuizLesson=me_lesson();
$dispatchQuizId=me_quiz_attempt($uDispatchQuiz,$dispatchQuizLesson,90,1,'submitted',1);
$quizSpec=[
    'event_type'=>'learning.quiz_passed','user_id'=>$uDispatchQuiz,
    'source_module'=>'quiz','source_entity_type'=>'attempt','source_entity_id'=>$dispatchQuizId,
    'source_event_id'=>'quiz:'.$dispatchQuizId,
    'payload'=>['lesson_id'=>$dispatchQuizLesson,'attempt_id'=>$dispatchQuizId,'score_percent'=>90,'attempt_no'=>1],
];
$dispatchQuiz=gamification_event_dispatch($quizSpec);
truthy($dispatchQuiz['ok'],'a quiz passed event is accepted by the event engine');
same($dispatchQuiz['processing']['status']??null,'processed','the quiz event is processed');
same(me_count("SELECT COUNT(*) FROM medal_evidence WHERE user_id=? AND source_id=?",[$uDispatchQuiz,'quiz:'.$dispatchQuizId]),1,'the event engine adapter records quiz evidence');
$dispatchQuizAgain=gamification_event_dispatch($quizSpec);
truthy($dispatchQuizAgain['duplicate']??false,'a duplicate delivery is reported as duplicate');
same(me_count("SELECT COUNT(*) FROM medal_evidence WHERE user_id=? AND source_id=?",[$uDispatchQuiz,'quiz:'.$dispatchQuizId]),1,'the duplicate delivery adds no evidence');

$uDispatchProj=me_user('کاربر ارسال پروژه');
$dispatchProjFix=me_project_fixture($uDispatchProj,104);
$projectSpec=[
    'event_type'=>'project.completed','user_id'=>$uDispatchProj,
    'source_module'=>'project','source_entity_type'=>'project','source_entity_id'=>$dispatchProjFix['project_id'],
    'source_event_id'=>'project-completed:'.$dispatchProjFix['run_id'],
    'payload'=>['project_id'=>$dispatchProjFix['project_id'],'run_id'=>$dispatchProjFix['run_id'],'xp'=>$dispatchProjFix['xp']],
];
$dispatchProject=gamification_event_dispatch($projectSpec);
same($dispatchProject['processing']['status']??null,'processed','the project completed event is processed');
same(me_count("SELECT COUNT(*) FROM medal_evidence WHERE user_id=? AND category='project'",[$uDispatchProj]),1,'the event engine adapter records project evidence');

$uDispatchDary=me_user('کاربر ارسال چالش');
$dispatchDaryFix=me_darycheh_fixture($uDispatchDary,'dispatch-scenario','2',3,1,1,'none');
$darySpec=[
    'event_type'=>'darycheh.completed','user_id'=>$uDispatchDary,
    'source_module'=>'darycheh','source_entity_type'=>'attempt','source_entity_id'=>$dispatchDaryFix['attempt_id'],
    'source_event_id'=>'darycheh-completed:'.$dispatchDaryFix['attempt_id'],
    'payload'=>['attempt_id'=>$dispatchDaryFix['attempt_id'],'scenario_key'=>'dispatch-scenario','independent'=>true],
];
$dispatchDary=gamification_event_dispatch($darySpec);
same($dispatchDary['processing']['status']??null,'processed','the darycheh completed event is processed');
$daryStored=q("SELECT score,complexity FROM medal_evidence WHERE user_id=? AND category='challenge'",[$uDispatchDary])->fetch();
same((float)$daryStored['score'],80.0,'the dispatched Darycheh evidence keeps its score');
same((float)$daryStored['complexity'],1.0,'difficulty 3 gives complexity 1.0');

// ------------------------------------------ G. promotion notifications and reads

echo "\nG. Promotions appear in notifications until read\n";
$notifications=notifications_medals($uD,10);
same(count($notifications),3,'only the three promotions appear, not the initial Copper');
same(array_column($notifications,'kind'),['medal','medal','medal'],'each item is a medal notification');
$newRanks=[];
foreach ($notifications as $item) $newRanks[]=(string)q('SELECT new_rank FROM user_medal_history WHERE id=?',[$item['object_id']])->fetchColumn();
sort($newRanks);
same($newRanks,['bronze','gold','silver'],'the notifications are the promotions, newest first');
foreach ($notifications as $item) {
    falsy($item['read'],'a new promotion notification is unread');
    truthy(str_contains($item['id'],'medal:'),'the notification id is namespaced');
}
$promotionItem=$notifications[0];
$otherUser=me_user('کاربر دیگر اعلان');
falsy(notification_mark_read($otherUser,'medal',$promotionItem['object_id']),'another learner cannot mark the promotion read');
same(me_count('SELECT COUNT(*) FROM medal_promotion_reads WHERE user_id=? AND history_id=?',[$otherUser,$promotionItem['object_id']]),0,'another learner has no read mark for it');
truthy(notification_mark_read($uD,'medal',$promotionItem['object_id']),'the owner can mark the promotion read');
same(me_count('SELECT COUNT(*) FROM medal_promotion_reads WHERE user_id=? AND history_id=?',[$uD,$promotionItem['object_id']]),1,'the read mark is stored once');
same(count(notifications_medals($uD,10)),2,'a read promotion leaves the unread list');
$initialHistoryId=(int)q("SELECT id FROM user_medal_history WHERE user_id=? AND source='initial'",[$uInit])->fetchColumn();
falsy(notification_mark_read($uInit,'medal',$initialHistoryId),'the initial Copper row is not a promotion and cannot be marked read');
$marked=notifications_mark_all_read($uD);
truthy($marked>=2,'mark-all-read marks the remaining promotion notifications');
same(count(notifications_medals($uD,10)),0,'no promotion notification remains unread');

// ----------------------------------------------- H. coverage and backfill statements

echo "\nH. Existing accounts are backfilled to Copper exactly once\n";
$uBackfill=me_user('کاربر بازگشت');
same(medal_current($uBackfill),null,'a newly inserted account has no rank until initialized');
$migrationText=(string)file_get_contents(ROOT.'/database/migrations/043_skill_medal_engine.sqlite.sql');
same(preg_match('/(INSERT OR IGNORE INTO user_medals\(.*?;)/s',$migrationText,$medalBackfillMatch),1,'the migration contains the Copper backfill statement');
preg_match_all('/INSERT INTO user_medal_history\(.*?;/s',$migrationText,$historyBackfillMatches);
truthy(count($historyBackfillMatches[0])>=1,'the migration contains the Copper history backfill statement');
$medalBackfillSql=$medalBackfillMatch[1];
$historyBackfillSql=$historyBackfillMatches[0][count($historyBackfillMatches[0])-1];
db()->exec($medalBackfillSql);
db()->exec($historyBackfillSql);
same(medal_current($uBackfill)['key']??null,'copper','the backfill gives an existing account Copper');
same(medal_current($uBackfill)['source']??null,'initial','the backfilled row records the initial source');
$backfillHistory=medal_history($uBackfill);
same(count($backfillHistory),1,'the backfill writes one history row');
same($backfillHistory[0]['new_rank'],'copper','the history row records Copper');
same($backfillHistory[0]['previous_rank'],null,'the history row has no previous rank');
db()->exec($medalBackfillSql);
db()->exec($historyBackfillSql);
same(me_count('SELECT COUNT(*) FROM user_medals WHERE user_id=?',[$uBackfill]),1,'a repeated backfill adds no second rank row');
same(count(medal_history($uBackfill)),1,'a repeated backfill adds no second history row');
for ($i=0;$i<2;$i++) {
    q('INSERT INTO users(name,phone) VALUES (?,?)',['کاربر پوشش',sprintf('0912666%04d',$i+1)]);
}
$missingBefore=me_count('SELECT COUNT(*) FROM users u LEFT JOIN user_medals m ON m.user_id=u.id WHERE m.user_id IS NULL');
truthy($missingBefore>=2,'users without a rank exist before initialization');
$covered=medal_initialize_missing();
same($covered['checked'],$missingBefore,'the sweep checks every learner without a rank');
same($covered['initialized'],$missingBefore,'the sweep initializes every learner without a rank');
same(me_count('SELECT COUNT(*) FROM users u LEFT JOIN user_medals m ON m.user_id=u.id WHERE m.user_id IS NULL'),0,'every learner now has a rank');
same(medal_current($uC)['key'],'bronze','the sweep never changes an existing Bronze rank');
same(medal_current($uD)['key'],'gold','the sweep never changes an existing Gold rank');
$coveredAgain=medal_initialize_missing();
same($coveredAgain['checked'],0,'a second sweep finds nobody missing');
same($coveredAgain['initialized'],0,'a second sweep initializes nobody');

echo "\nALL MEDAL ENGINE CHECKS PASSED\n";
