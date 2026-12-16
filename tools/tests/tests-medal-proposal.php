<?php

// Proposed automatic medal evaluation — read-only, NOT active (task 04 final).
//
// Fresh SQLite database from the deployed schema and migrations. Covers the
// proposal shape, the scoring math, thresholds, the guarantee that nothing is
// written and that automatic evaluation stays off.

define('ROOT', getenv('APP_ROOT') ?: '/var/www/noventix');
$work = getenv('MEDPROP_WORK') ?: '/tmp/nt-medprop';
if (!is_dir($work) && !mkdir($work,0775,true) && !is_dir($work)) { fwrite(STDERR,"cannot create $work\n"); exit(1); }
putenv('DB_DSN=sqlite:'.(getenv('MEDPROP_DB') ?: $work.'/db.sqlite'));
putenv('LOG_DIR='.$work.'/logs');
putenv('LOG_LEVEL=debug');
putenv('APP_ENV=test');
require ROOT.'/src/app.php';

function ok(string $m): void { echo "  ok  $m\n"; }
function bad(string $m): never { fwrite(STDERR,"FAIL: $m\n"); exit(1); }
function same($got,$want,string $what): void { if ($got!==$want) bad("$what: got ".var_export($got,true).', expected '.var_export($want,true)); ok($what); }
function truthy($got,string $what): void { if (!$got) bad("$what: expected a truthy value, got ".var_export($got,true)); ok($what); }
function falsy($got,string $what): void { if ($got) bad("$what: expected a falsy value, got ".var_export($got,true)); ok($what); }
function mp_count(string $sql,array $params=[]): int { return (int)q($sql,$params)->fetchColumn(); }

db()->exec('PRAGMA busy_timeout=15000');
if (mp_count('SELECT COUNT(*) FROM user_medals')>0) {
    fwrite(STDERR,"FAIL: this suite needs a fresh database (run it through tools/tests/run.sh)\n");
    exit(1);
}
function mp_user(string $phone,string $name): int {
    q('INSERT INTO users(name,phone) VALUES (?,?)',[$name,$phone]);
    return (int)db()->lastInsertId();
}

echo "\nA. The proposal is a proposal, not an active rule\n";
$proposal=medal_evaluation_proposal();
same($proposal['status'],'proposed','the legacy proposal is marked proposed');
falsy($proposal['approved'],'the legacy proposal is not approved');
falsy($proposal['active'],'the legacy proposal is not active');
same((string)q("SELECT svalue FROM gamification_config WHERE skey='medal_auto_enabled'")->fetchColumn(),'0','the automatic medal gate ships switched off');
falsy(medal_auto_enabled(),'medal_auto_enabled() is false until product approval');
falsy(medal_evaluation_is_active(),'medal_evaluation_is_active() is false for the legacy proposal');

echo "\nB. Criteria and thresholds\n";
$catalog=require ROOT.'/database/seeds/gamification/catalog.php';
$catalogRanks=array_column($catalog['ranks'],'rank_key');
$criteria=$proposal['criteria'];
truthy(count($criteria)>=4,'the proposal names several evidence criteria');
$keys=array_column($criteria,'key');
same(count($keys),count(array_unique($keys)),'criteria keys are unique');
$weightSum=0;
foreach ($criteria as $criterion) {
    truthy((int)$criterion['weight']>0,'criterion '.$criterion['key'].' has a positive weight');
    truthy((int)$criterion['target']>0,'criterion '.$criterion['key'].' has a positive target');
    truthy(is_string($criterion['metric']) && $criterion['metric']!=='','criterion '.$criterion['key'].' reads an existing metric');
    truthy(($criterion['metric'] ?? '')!=='xp','XP is not a criterion (the medal is not the XP level)');
    $weightSum+=(int)$criterion['weight'];
}
same($weightSum,100,'the weights add up to 100');
$metricKeys=array_keys(learner_achievement_metrics(0,true));
foreach ($criteria as $criterion) {
    truthy(in_array($criterion['metric'],$metricKeys,true),'the metric exists in learner_achievement_metrics: '.$criterion['metric']);
}
$thresholds=$proposal['thresholds'];
same(array_column($thresholds,'rank'),$catalogRanks,'the thresholds cover the seven approved ranks in order');
$lastScore=-1; $ascending=true;
foreach ($thresholds as $threshold) {
    if ((int)$threshold['min_score']<=$lastScore) $ascending=false;
    $lastScore=(int)$threshold['min_score'];
}
truthy($ascending,'the thresholds rise strictly from rank to rank');

echo "\nC. Scoring math\n";
$zero=[];
foreach ($criteria as $criterion) $zero[$criterion['key']]=0;
$full=[];
foreach ($criteria as $criterion) $full[$criterion['key']]=(int)$criterion['target'];
$half=[];
foreach ($criteria as $criterion) $half[$criterion['key']]=(int)floor((int)$criterion['target']/2);
same(medal_evaluation_score($zero)['score'],0,'zero evidence scores zero');
same(medal_evaluation_score($full)['score'],100,'evidence at every target scores 100');
$halfScore=medal_evaluation_score($half)['score'];
truthy($halfScore>=48 && $halfScore<=52,'half of every target scores about 50 (got '.$halfScore.')');
$over=[];
foreach ($criteria as $criterion) $over[$criterion['key']]=(int)$criterion['target']*3;
same(medal_evaluation_score($over)['score'],100,'evidence above a target is capped at 100');
$partial=medal_evaluation_score(['verified_projects'=>4]+$zero);
truthy($partial['score']>0 && $partial['score']<100,'one criterion partly met gives a partial score');
$breakdown=$partial['breakdown'];
same(count($breakdown),count($criteria),'the score returns one breakdown row per criterion');
same(array_keys($breakdown[0]),['key','title','value','target','weight','points','ratio'],'each breakdown row explains its points');
same(medal_evaluation_rank_for_score(0),null,'a score below the first threshold suggests no rank');
same(medal_evaluation_rank_for_score(7),null,'a score just below copper suggests no rank');
$expected=[];
foreach ($thresholds as $threshold) $expected[(int)$threshold['min_score']]=(string)$threshold['rank'];
foreach ($expected as $minScore=>$rank) {
    same(medal_evaluation_rank_for_score($minScore)['rank'] ?? null,$rank,'score '.$minScore.' maps to '.$rank);
    if ($minScore>0) same(medal_evaluation_rank_for_score($minScore-1)['rank'] ?? null,$rank==='copper' ? null : $expected[array_keys($expected)[array_search($rank,array_values($expected),true)-1]],'score '.($minScore-1).' maps to the rank below');
}
same(medal_evaluation_rank_for_score(100)['rank'],'titanium','the maximum score maps to the top rank');

echo "\nD. Simulation never changes a medal\n";
$now=time();
q('INSERT INTO admin_accounts(username,phone,password_hash,status,password_changed_at,created_at,updated_at) VALUES (?,?,?,?,?,?,?)',
    ['mp-admin','09080000001',password_hash('secret-mp',PASSWORD_DEFAULT),'active',$now,$now,$now]);
$adminId=(int)db()->lastInsertId();
medal_ranks_seed_for_test($proposal);
$emptyUser=mp_user('09180000001','کاربر بدون شواهد');
$activeUser=mp_user('09180000002','کاربر فعال');
$assigned=medal_assign($assignedUser=$activeUser,'silver','ارزیابی دستی آزمایشی','test','admin',$adminId);
truthy($assigned['ok'],'a fixture medal is assigned manually');
learner_xp_award($activeUser,'lesson','lesson:1',500,'learning.lesson_completed');
$medalsBefore=q('SELECT user_id,rank_key,assigned_at FROM user_medals ORDER BY user_id')->fetchAll();
$historyBefore=q('SELECT id,user_id,new_rank FROM user_medal_history ORDER BY id')->fetchAll();
$autoBefore=(string)q("SELECT svalue FROM gamification_config WHERE skey='medal_auto_enabled'")->fetchColumn();
$results=medal_evaluation_simulate([$emptyUser,$activeUser],$proposal);
same(count($results),2,'the simulation returns one result per requested learner');
same($results[0]['score'],0,'a learner with no evidence scores zero');
same($results[0]['suggested_rank'],null,'a learner with no evidence is suggested no rank');
same($results[0]['current_rank'],null,'the empty learner keeps no rank');
same($results[1]['current_rank'],'silver','the active learner result reports the rank actually held');
truthy($results[1]['proposed']===true && $results[1]['active']===false,'every result is marked proposed and inactive');
same($results[1]['proposal_id'],'medal-evaluation-v1','the result names the proposal id');
same($results[1]['proposal_version'],1,'the result names the proposal version');
$allResults=medal_evaluation_simulate(null,$proposal);
truthy(count($allResults)>=2,'simulating every learner returns a result list');
same(q('SELECT user_id,rank_key,assigned_at FROM user_medals ORDER BY user_id')->fetchAll(),$medalsBefore,'the simulation changed no medal');
same(q('SELECT id,user_id,new_rank FROM user_medal_history ORDER BY id')->fetchAll(),$historyBefore,'the simulation wrote no medal history');
same((string)q("SELECT svalue FROM gamification_config WHERE skey='medal_auto_enabled'")->fetchColumn(),$autoBefore,'the simulation did not switch automatic evaluation on');
falsy(medal_evaluation_is_active(),'automatic evaluation is still off after the simulation');

echo "\nE. The module cannot write\n";
$moduleSource=php_strip_whitespace(ROOT.'/src/medal_evaluation.php');
falsy(preg_match('/\b(INSERT|UPDATE|DELETE|REPLACE)\b/i',$moduleSource)===1,'the evaluation module contains no SQL write statement');
falsy(preg_match('/\b(medal_assign|medal_assign_authorized|gamification_handler_register|nexa_credit|nexa_debit)\s*\(/',$moduleSource)===1,'the evaluation module never assigns a medal or registers a handler');
$cliSource=php_strip_whitespace(ROOT.'/tools/gamification_medal_simulation.php');
falsy(preg_match('/\b(medal_assign|medal_assign_authorized|INSERT|UPDATE|DELETE)\b/i',$cliSource)===1,'the simulation CLI never writes');
$app=(string)file_get_contents(ROOT.'/src/app.php');
truthy(str_contains($app,"require_once __DIR__.'/medal_evaluation.php'"),'the proposal module is loaded for the CLI and tests');
falsy(str_contains($app,'medal_evaluation_apply'),'no activation function is wired into the application');
$proposalFile=(string)file_get_contents(ROOT.'/database/seeds/gamification/medal-evaluation-proposal.php');
truthy(str_contains($proposalFile,'REQUIRES PRODUCT APPROVAL'),'the proposal file states it requires product approval');
falsy(str_contains($proposalFile,'medal_assign('),'the proposal file contains no action');

echo "\n".'All medal proposal checks passed.'."\n";

/* Seeds the seven approved ranks so a fixture medal can be assigned in this
   throwaway database. Uses the same rows as the catalog seed. */
function medal_ranks_seed_for_test(array $proposal): void {
    $catalog=require ROOT.'/database/seeds/gamification/catalog.php';
    foreach ($catalog['ranks'] as $rank) {
        q('INSERT OR IGNORE INTO medal_ranks(rank_key,rank_order,title,title_en) VALUES (?,?,?,?)',[$rank['rank_key'],$rank['rank_order'],$rank['title'],$rank['title_en']]);
    }
}
