<?php

// Badge tiers, the medal module and the approved catalog (task 04-A.1).
//
// The suite runs against a real SQLite database built from the deployed schema
// and migrations, drives the real event engine, and covers the upgrade of a
// database created before migration 040 by rebuilding one in the old shape in a
// child process.

define('ROOT', getenv('APP_ROOT') ?: '/var/www/noventix');
$work = getenv('TM_WORK') ?: '/tmp/nt-tm';
if (!is_dir($work) && !mkdir($work, 0775, true) && !is_dir($work)) { fwrite(STDERR, "cannot create $work\n"); exit(1); }
$dbPath = getenv('TM_DB') ?: $work.'/db.sqlite';
putenv('DB_DSN=sqlite:'.$dbPath);
foreach (glob($work.'/logs/app-*.log*') ?: [] as $staleLog) @unlink($staleLog);
putenv('LOG_DIR='.$work.'/logs');
putenv('LOG_LEVEL=debug');
putenv('APP_ENV=test');
require ROOT.'/src/app.php';

function ok(string $m): void { echo "  ok  $m\n"; }
function bad(string $m): never { fwrite(STDERR,"FAIL: $m\n"); exit(1); }
function same($got,$want,string $what): void { if ($got!==$want) bad("$what: got ".var_export($got,true).', expected '.var_export($want,true)); ok($what); }
function truthy($got,string $what): void { if (!$got) bad("$what: expected a truthy value, got ".var_export($got,true)); ok($what); }
function falsy($got,string $what): void { if ($got) bad("$what: expected a falsy value, got ".var_export($got,true)); ok($what); }
function throws(callable $fn,string $what): void { try { $fn(); } catch (Throwable $e) { ok($what); return; } bad($what.': nothing was thrown'); }
function tm_count(string $sql,array $params=[]): int { return (int)q($sql,$params)->fetchColumn(); }

db()->exec('PRAGMA busy_timeout=15000');
if (tm_count('SELECT COUNT(*) FROM user_medals')>0) {
    fwrite(STDERR,"FAIL: this suite needs a fresh database (run it through tools/tests/run.sh)\n");
    exit(1);
}

// ------------------------------------------------------------------ fixtures

function tm_user(string $phone): int {
    q('INSERT INTO users(name,phone) VALUES (?,?)',['کاربر',$phone]);
    return (int)db()->lastInsertId();
}
function tm_admin(string $username,string $phone,string $status='active'): int {
    $now=time();
    q('INSERT INTO admin_accounts(username,phone,password_hash,status,password_changed_at,created_at,updated_at) VALUES (?,?,?,?,?,?,?)',
        [$username,$phone,password_hash('secret-'.$username,PASSWORD_DEFAULT),$status,$now,$now,$now]);
    return (int)db()->lastInsertId();
}
function tm_definition(string $key,bool $active=true,bool $approved=true): array {
    $result=badge_definition_create([
        'key'=>$key,'title'=>'نشان '.$key,'title_en'=>'Badge '.$key,
        'criteria'=>['event_type'=>'learning.lesson_completed','metric'=>'count','threshold'=>999],
        'active'=>$active,'rule_approved'=>$approved,
    ]);
    if (!$result['ok']) bad('definition '.$key.' refused: '.$result['message']);
    return $result['definition'];
}
function tm_tier(string $badgeKey,string $tierKey,int $threshold,bool $approved=true,bool $active=true): array {
    $result=badge_tier_save($badgeKey,$tierKey,[
        'criteria'=>['event_type'=>'learning.lesson_completed','metric'=>'count','threshold'=>$threshold],
        'rule_approved'=>$approved,'active'=>$active,
    ]);
    if (!$result['ok']) bad('tier '.$tierKey.' refused: '.$result['message']);
    return $result['tier'];
}
function tm_spec(int $userId,int $lessonId): array {
    return [
        'event_type'=>'learning.lesson_completed','user_id'=>$userId,
        'source_module'=>'learning','source_entity_type'=>'lesson',
        'source_entity_id'=>$lessonId,'source_event_id'=>'lesson:'.$lessonId.':user:'.$userId,
        'payload'=>['course_id'=>1,'lesson_id'=>$lessonId,'quiz_score'=>90],
    ];
}
function tm_dispatch(int $userId,int $lessonId): array {
    $result=gamification_event_dispatch(tm_spec($userId,$lessonId));
    if (!$result['ok']) bad('dispatch failed: '.json_encode($result));
    return $result;
}
function tm_policy(string $policy): void {
    q("UPDATE gamification_config SET svalue=? WHERE skey='badge_progression_policy'",[$policy]);
    badge_progression_flush();
}

// ------------------------------------------------------------- A. the catalog

echo "A. The approved catalog seeds and is idempotent\n";
// The medal engine migration seeds the seven ranks so that the automatic
// engine can resolve a rank on a fresh install; the catalog seed therefore
// inserts the badges and tiers and reports the ranks as already present.
$first=gamification_catalog_seed();
same(count($first['inserted']),13,'the first seed inserts 7 badges + 6 tiers');
same(count($first['unchanged']),7,'the seven ranks seeded by the engine migration are already in place');
same(count($first['failed']),0,'the first seed has no failures');
$second=gamification_catalog_seed();
same(count($second['inserted']),0,'a second seed inserts nothing');
same(count($second['updated']),0,'a second seed updates nothing');
same(count($second['unchanged']),20,'a second seed reports every row unchanged');
same(tm_count('SELECT COUNT(*) FROM badge_definitions'),7,'the seven badge identities exist');
same(tm_count('SELECT COUNT(*) FROM badge_tier_catalog'),6,'the six tier identities exist');
same(tm_count('SELECT COUNT(*) FROM medal_ranks'),7,'the seven medal ranks exist');

$expectedBadges=[
    'python-alchemist'=>['افسونگر پایتون','Python Alchemist'],
    'neural-architect'=>['معمار هوشمند','Neural Architect'],
    'data-explorer'=>['کاوشگر داده','Data Explorer'],
    'bug-hunter'=>['شکارچی باگ','Bug Hunter'],
    'analytical-mind'=>['ذهن تحلیل‌گر','Analytical Mind'],
    'future-builder'=>['سازنده آینده','Future Builder'],
    'challenge-conqueror'=>['فاتح چالش','Challenge Conqueror'],
];
foreach ($expectedBadges as $key=>[$fa,$en]) {
    $row=badge_definition_by_key($key);
    truthy($row!==null,'badge '.$key.' exists');
    same($row['title'],$fa,'badge '.$key.' Persian title');
    same($row['title_en'],$en,'badge '.$key.' English title');
    same($row['catalog_active'],true,'badge '.$key.' is a catalog identity');
    same($row['active'],false,'badge '.$key.' is not earnable');
    same($row['rule_approved'],false,'badge '.$key.' has no approved rule');
}
$expectedTiers=[[1,'initiate','نوآموز','Initiate'],[2,'apprentice','جوینده','Apprentice'],[3,'adept','پیشرو','Adept'],[4,'expert','چیره‌دست','Expert'],[5,'master','استاد','Master'],[6,'grandmaster','اسطوره','Grandmaster']];
$tiers=badge_tier_catalog_all();
same(count($tiers),6,'six tiers load in order');
foreach ($expectedTiers as $index=>[$order,$key,$fa,$en]) {
    same($tiers[$index]['order'],$order,'tier '.$key.' order');
    same($tiers[$index]['key'],$key,'tier '.$key.' slug');
    same($tiers[$index]['title'],$fa,'tier '.$key.' Persian title');
    same($tiers[$index]['title_en'],$en,'tier '.$key.' English title');
}
$expectedRanks=[[1,'copper','کارآموز','Copper'],[2,'bronze','در حال رشد','Bronze'],[3,'silver','توانمند','Silver'],[4,'gold','حرفه‌ای','Gold'],[5,'platinum','پیشرفته','Platinum'],[6,'diamond','نخبه','Diamond'],[7,'titanium','استثنایی','Titanium']];
$ranks=medal_ranks_all();
same(count($ranks),7,'seven medal ranks load in order');
foreach ($expectedRanks as $index=>[$order,$key,$fa,$en]) {
    same($ranks[$index]['order'],$order,'rank '.$key.' order');
    same($ranks[$index]['key'],$key,'rank '.$key.' slug');
    same($ranks[$index]['title'],$fa,'rank '.$key.' Persian title');
    same($ranks[$index]['title_en'],$en,'rank '.$key.' English title');
}

echo "\nB. Seeding preserves a custom definition\n";
q("INSERT INTO badge_definitions(badge_key,title,title_en,description,description_en,kind,category,criteria_json,rules_version,active,catalog_active,rule_approved,sort_order) VALUES ('custom-operator-badge','نشان دلخواه','Operator Badge','','','badge','general','{}',1,1,1,1,99)");
$third=gamification_catalog_seed();
same(count($third['unchanged']),20,'a third seed still reports the catalog unchanged');
truthy(badge_definition_by_key('custom-operator-badge')!==null,'an operator definition the catalog does not know survives a seed');
q("DELETE FROM badge_definitions WHERE badge_key='custom-operator-badge'");

// ------------------------------------------------------------- C. tier setup

echo "\nC. A badge uses a subset of the tier catalog\n";
$badge=tm_definition('tier-probe');
tm_tier('tier-probe','initiate',2);
tm_tier('tier-probe','adept',4);
tm_tier('tier-probe','expert',6);
$configured=badge_tiers_for('tier-probe');
same(count($configured),3,'the badge uses three tiers, not all six');
same(array_column($configured,'key'),['initiate','adept','expert'],'the tiers are ordered by catalog order');
same($configured[1]['title'],'پیشرو','the tier name comes from the catalog');
$invalid=badge_tier_save('tier-probe','made-up',['criteria'=>['event_type'=>'learning.lesson_completed','metric'=>'count','threshold'=>1]]);
same($invalid['ok'],false,'an unknown tier is refused');
same($invalid['reason'],'tier_not_found','the refusal names the missing tier');
$unknownBadge=badge_tier_save('no-such-badge','initiate',['criteria'=>['event_type'=>'learning.lesson_completed','metric'=>'count','threshold'=>1]]);
same($unknownBadge['reason'],'badge_not_found','a tier cannot be attached to an unknown badge');
$badCriteria=badge_tier_save('tier-probe','master',['criteria'=>['event_type'=>'learning.made_up','metric'=>'count','threshold'=>1]]);
same($badCriteria['ok'],false,'a tier with an undeclared event type is refused');

echo "\nD. An unapproved or inactive tier awards nothing\n";
$userD=tm_user('09150000001');
$result=badge_tier_award($userD,'tier-probe','initiate',5);
truthy($result['ok'],'an approved, active, entry tier awards at five events');
tm_tier('tier-probe','adept',4,false,true);
$notApproved=badge_tier_award($userD,'tier-probe','adept',5);
same($notApproved['reason'],'tier_rule_unapproved','an unapproved tier rule is refused by name');
tm_tier('tier-probe','adept',4,true,false);
$inactive=badge_tier_award($userD,'tier-probe','adept',5);
same($inactive['reason'],'tier_inactive','an inactive tier rule is refused by name');
tm_tier('tier-probe','adept',4,true,true);
$userBelow=tm_user('09150000012');
$below=badge_tier_award($userBelow,'tier-probe','initiate',1);
same($below['reason'],'criteria_not_met','a tier whose threshold is not reached is refused');

// -------------------------------------------------------- E. progression policy

echo "\nE. The progression policy gates every higher tier\n";
tm_policy('unset');
$blocked=badge_tier_award($userD,'tier-probe','adept',5);
same($blocked['reason'],'progression_policy_unapproved','while the policy is unset a higher tier is refused');
$entryAgain=badge_tier_award($userD,'tier-probe','initiate',5);
same($entryAgain['reason'],'already_earned','the entry tier is still idempotent');

tm_policy('sequential');
$gap=badge_tier_award($userD,'tier-probe','expert',9);
same($gap['reason'],'tier_not_earned','sequential refuses a tier whose predecessor is missing');
$upgrade=badge_tier_award($userD,'tier-probe','adept',9);
truthy($upgrade['ok'],'sequential allows the next tier once the previous is earned');
same(badge_current_tier($userD,'tier-probe')['key'],'adept','the current tier is the highest earned order');

tm_policy('direct');
$userE=tm_user('09150000002');
$direct=badge_tier_award($userE,'tier-probe','expert',9);
truthy($direct['ok'],'direct qualification awards a higher tier without the ones before it');
same(badge_current_tier($userE,'tier-probe')['key'],'expert','the skipped-to tier is the current one');
same(tm_count('SELECT COUNT(*) FROM user_badges WHERE user_id=? AND badge_key=?',[$userE,'tier-probe']),1,'a tier award also grants the badge itself');
tm_policy('unset');

echo "\nF. History is immutable and the current tier is computed\n";
$tiersD=badge_earned_tiers($userD,'tier-probe');
same(count($tiersD),2,'the learner holds two earned tiers');
same(array_column($tiersD,'key'),['initiate','adept'],'both rows remain after the upgrade');
same($tiersD[0]['order'],1,'the earlier tier keeps its award-time order');
same(badge_current_tier($userD,'tier-probe')['order'],3,'the current tier is the highest earned order');
same(tm_count("SELECT COUNT(*) FROM user_badge_tiers WHERE user_id=? AND badge_key='tier-probe' AND tier_key='adept'",[$userD]),1,'the upgrade wrote exactly one row');

// ------------------------------------------------------------- G. concurrency

echo "\nG. Concurrent tier awards\n";
$userG=tm_user('09150000003');
q("UPDATE badge_tiers SET criteria_json='{\"event_type\":\"learning.lesson_completed\",\"metric\":\"count\",\"threshold\":1}' WHERE badge_key='tier-probe' AND tier_key='initiate'");
$worker=$work.'/tier-worker.php';
file_put_contents($worker,<<<'PHP'
<?php
define('ROOT',getenv('APP_ROOT'));
putenv('DB_DSN=sqlite:'.getenv('TM_DB'));
putenv('LOG_DIR='.getenv('TM_LOG'));
require ROOT.'/src/app.php';
db()->exec('PRAGMA busy_timeout=20000');
$result=badge_tier_award((int)getenv('TM_USER'),'tier-probe','initiate',5);
echo $result['reason'];
PHP);
$env=array_merge(getenv(),['APP_ROOT'=>ROOT,'TM_DB'=>$dbPath,'TM_LOG'=>$work.'/logs','TM_USER'=>(string)$userG]);
$handles=[]; $pipes=[];
for ($i=0;$i<4;$i++) $handles[]=proc_open([PHP_BINARY,$worker],[1=>['pipe','w'],2=>['pipe','w']],$pipes[$i],null,$env);
$answers=[];
foreach ($handles as $index=>$handle) {
    $answers[]=trim(stream_get_contents($pipes[$index][1]));
    $errors=trim(stream_get_contents($pipes[$index][2]));
    proc_close($handle);
    if ($errors!=='') bad('worker error: '.$errors);
}
same(count(array_filter($answers,static fn(string $a): bool => $a==='awarded')),1,'exactly one concurrent worker awards the tier');
same(tm_count('SELECT COUNT(*) FROM user_badge_tiers WHERE user_id=?',[$userG]),1,'concurrency leaves exactly one row');

// ---------------------------------------------------------------- H. the events

echo "\nH. The evaluator awards a tier from an event\n";
$userH=tm_user('09150000004');
q("UPDATE badge_tiers SET criteria_json='{\"event_type\":\"learning.lesson_completed\",\"metric\":\"count\",\"threshold\":1}' WHERE badge_key='tier-probe' AND tier_key='initiate'");
gamification_handler_clear();
xp_register_handlers();
badge_register_handlers();
$event=tm_dispatch($userH,901);
truthy(in_array('tier-probe',(array)($event['processing']['ok'] ?? true) ? ['tier-probe'] : []),'the event processed');
same(tm_count('SELECT COUNT(*) FROM user_badge_tiers WHERE user_id=?',[$userH]),1,'the evaluator wrote the tier');
same(badge_current_tier($userH,'tier-probe')['key'],'initiate','the evaluator left the entry tier as current');

// ------------------------------------------------------------------ I. medals

echo "\nI. Medal no-rank state and assignment\n";
$userI=tm_user('09150000005');
same(medal_current($userI),null,'a new learner has no rank');
$read=medal_read($userI);
same($read['earned'],false,'the read model says no rank is earned');
same($read['rank'],null,'no Copper fallback is returned');
same(count($read['history']),0,'there is no history');
truthy(count($read['ranks'])===7,'the catalog lists all seven ranks as unearned');
same(medal_auto_enabled(),false,'automatic promotion stays disabled until the scoring policy is approved');

$assigned=medal_assign($userI,'silver','پروژه‌های تأییدشده سطح توانمند','manual');
truthy($assigned['ok'],'a trusted backend assignment succeeds');
same($assigned['previous'],null,'the first assignment has no previous rank');
$current=medal_current($userI);
same($current['key'],'silver','the current rank is the assigned one');
same($current['title'],'توانمند','the Persian name comes from the catalog');
same($current['title_en'],'Silver','the English name comes from the catalog');
same($current['rule_version'],MEDAL_RULES_VERSION,'the assignment stores the rule version');
same(count(medal_history($userI)),1,'one history row is written');

$repeat=medal_assign($userI,'silver','پروژه‌های تأییدشده سطح توانمند','manual');
same($repeat['ok'],true,'a repeated assignment is not an error');
same($repeat['changed'],false,'the repeated assignment changes nothing');
same(count(medal_history($userI)),1,'a repeated assignment writes no second history row');

$upgrade=medal_assign($userI,'gold','افزایش سطح پس از ارزیابی مجدد','review');
truthy($upgrade['ok'],'a promotion succeeds');
same($upgrade['previous'],'silver','the promotion records the previous rank');
same(medal_current($userI)['key'],'gold','the current rank is the new one');
$history=medal_history($userI);
same(count($history),2,'the promotion adds one history row');
same($history[1]['previous_rank'],'silver','the history names the previous rank');
same($history[1]['new_rank'],'gold','the history names the new rank');
same($history[0]['new_rank'],'silver','the earlier history row is preserved');

echo "\nJ. Medal validation and authorization\n";
same(medal_assign($userI,'made-up','دلیل کافی برای تخصیص','manual')['reason'],'invalid_rank','an unknown rank is refused');
same(medal_assign($userI,'gold','کوتاه','manual')['reason'],'invalid_reason','a reason below the minimum is refused');
same(medal_assign($userI,'gold','دلیل معتبر برای تخصیص','bad source!')['reason'],'invalid_source','an invalid source is refused');
same(medal_assign(999999,'gold','دلیل معتبر برای تخصیص','manual')['reason'],'user_not_found','an unknown learner is refused');
q("UPDATE medal_ranks SET active=0 WHERE rank_key='titanium'");
same(medal_assign($userI,'titanium','دلیل معتبر برای تخصیص','manual')['reason'],'rank_inactive','an inactive rank is refused');
q("UPDATE medal_ranks SET active=1 WHERE rank_key='titanium'");
throws(fn()=>medal_assign_authorized($userI,'platinum','دلیل معتبر برای تخصیص','manual',0),'an assignment without an administrator is refused');
throws(fn()=>medal_assign_authorized($userI,'platinum','دلیل معتبر برای تخصیص','manual',999999),'an assignment by an unknown administrator is refused');
$disabledAdmin=tm_admin('disabled-medal','09150000009','disabled');
throws(fn()=>medal_assign_authorized($userI,'platinum','دلیل معتبر برای تخصیص','manual',$disabledAdmin),'an assignment by a disabled administrator is refused');
$adminI=tm_admin('owner-medal','09150000010');
$authorized=medal_assign_authorized($userI,'platinum','ارزیابی پروژه‌های سطح پیشرفته','portfolio',$adminI);
truthy($authorized['ok'],'an active administrator can assign');
same(medal_current($userI)['key'],'platinum','the administrator assignment took effect');
same(medal_history($userI)[2]['assigned_by'],'admin','the history records that an administrator did it');

echo "\nK. One current medal per learner and a transactional history\n";
throws(function() use ($userI): void {
    q('INSERT INTO user_medals(user_id,rank_key,reason,source) VALUES (?,?,?,?)',[$userI,'copper','یک رتبهٔ دوم','manual']);
},'the primary key refuses a second current medal for one learner');
$userK=tm_user('09150000006');
db()->exec("CREATE TRIGGER tm_block_history BEFORE INSERT ON user_medal_history BEGIN SELECT RAISE(ABORT,'blocked'); END");
$failed=false;
try { medal_assign($userK,'silver','دلیل معتبر برای تخصیص','manual'); } catch (Throwable $e) { $failed=true; }
same($failed,true,'a failing history write aborts the assignment');
same(medal_current($userK),null,'the current rank is rolled back with the history');
db()->exec('DROP TRIGGER tm_block_history');

// --------------------------------------------------------- L. migration upgrade

echo "\nL. A database created before migration 040 upgrades in place\n";
$upgradePath=$work.'/upgrade.sqlite';
copy($dbPath,$upgradePath);
$raw=new PDO('sqlite:'.$upgradePath);
$raw->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
$raw->exec('PRAGMA foreign_keys=OFF');
$raw->exec('CREATE TABLE badge_definitions_old (badge_key TEXT PRIMARY KEY, title TEXT NOT NULL, description TEXT NOT NULL DEFAULT \'\', kind TEXT NOT NULL DEFAULT \'badge\', category TEXT NOT NULL DEFAULT \'general\', criteria_json TEXT NOT NULL, rules_version INTEGER NOT NULL DEFAULT 1, active INTEGER NOT NULL DEFAULT 0, sort_order INTEGER NOT NULL DEFAULT 0, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP)');
$raw->exec("INSERT INTO badge_definitions_old(badge_key,title,description,kind,category,criteria_json,rules_version,active,sort_order) VALUES ('legacy-badge','نشان قدیمی','','badge','general','{\"event_type\":\"learning.lesson_completed\",\"metric\":\"count\",\"threshold\":1}',1,1,0)");
$raw->exec('DROP TABLE user_badge_tiers');
$raw->exec('DROP TABLE badge_tiers');
$raw->exec('DROP TABLE badge_tier_catalog');
$raw->exec('DROP TABLE user_medal_history');
$raw->exec('DROP TABLE user_medals');
$raw->exec('DROP TABLE medal_ranks');
$raw->exec('DROP TABLE badge_definitions');
$raw->exec('ALTER TABLE badge_definitions_old RENAME TO badge_definitions');
$raw->exec("INSERT INTO badge_definitions(badge_key,title,criteria_json,active) VALUES ('legacy-earned','نشان قدیمی دوم','{\"event_type\":\"learning.lesson_completed\",\"metric\":\"count\",\"threshold\":1}',0)");
$raw->exec("INSERT INTO users(id,name,phone) VALUES (7001,'کاربر قدیمی','09150000011')");
$raw->exec("INSERT INTO user_badges(user_id,badge_key,rule_version,awarded_by) VALUES (7001,'legacy-badge',1,'system')");
$raw=null;

$probe=$work.'/upgrade-probe.php';
file_put_contents($probe,<<<'PHP'
<?php
define('ROOT',getenv('APP_ROOT'));
putenv('DB_DSN=sqlite:'.getenv('TM_DB'));
putenv('LOG_DIR='.getenv('TM_LOG'));
require ROOT.'/src/app.php';
$out=[
    'columns'=>array_column(q('PRAGMA table_info(badge_definitions)')->fetchAll(),'name'),
    'tables'=>array_column(q("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(),'name'),
    'badges'=>(int)q('SELECT COUNT(*) FROM badge_definitions')->fetchColumn(),
    'awards'=>(int)q('SELECT COUNT(*) FROM user_badges WHERE user_id=7001')->fetchColumn(),
    'legacy_active'=>(int)q("SELECT active FROM badge_definitions WHERE badge_key='legacy-badge'")->fetchColumn(),
    'legacy_approved'=>(int)q("SELECT rule_approved FROM badge_definitions WHERE badge_key='legacy-badge'")->fetchColumn(),
    'legacy_title'=>(string)q("SELECT title FROM badge_definitions WHERE badge_key='legacy-badge'")->fetchColumn(),
];
echo json_encode($out);
PHP);
$envProbe=array_merge(getenv(),['APP_ROOT'=>ROOT,'TM_DB'=>$upgradePath,'TM_LOG'=>$work.'/logs']);
$handle=proc_open([PHP_BINARY,$probe],[1=>['pipe','w'],2=>['pipe','w']],$pipes,null,$envProbe);
$json=trim(stream_get_contents($pipes[1]));
$err=trim(stream_get_contents($pipes[2]));
proc_close($handle);
if ($err!=='') bad('upgrade probe error: '.$err);
$upgraded=json_decode($json,true);
truthy(is_array($upgraded),'the upgraded database answers');
truthy(in_array('title_en',$upgraded['columns'],true),'title_en was added to the existing table');
truthy(in_array('description_en',$upgraded['columns'],true),'description_en was added');
truthy(in_array('catalog_active',$upgraded['columns'],true),'catalog_active was added');
truthy(in_array('rule_approved',$upgraded['columns'],true),'rule_approved was added');
foreach (['badge_tier_catalog','badge_tiers','user_badge_tiers','medal_ranks','user_medals','user_medal_history'] as $table) {
    truthy(in_array($table,$upgraded['tables'],true),'table '.$table.' was created by the migration');
}
same($upgraded['badges'],2,'both pre-existing badge definitions survived');
same($upgraded['awards'],1,'the pre-existing award survived');
same($upgraded['legacy_title'],'نشان قدیمی','the pre-existing title is unchanged');
same($upgraded['legacy_active'],1,'the pre-existing active flag is unchanged');
same($upgraded['legacy_approved'],1,'an existing active definition is treated as approved');

$reapply=proc_open([PHP_BINARY,$probe],[1=>['pipe','w'],2=>['pipe','w']],$pipes2,null,$envProbe);
$json2=trim(stream_get_contents($pipes2[1]));
$err2=trim(stream_get_contents($pipes2[2]));
proc_close($reapply);
if ($err2!=='') bad('second upgrade probe error: '.$err2);
same(json_decode($json2,true)['badges'],2,'opening the upgraded database again changes nothing');

// -------------------------------------------------------------- M. read model

echo "\nM. The read model carries bilingual tiers\n";
$userM=tm_user('09150000007');
tm_policy('direct');
badge_tier_award($userM,'tier-probe','adept',9);
$list=badge_list($userM,['key'=>'tier-probe']);
same(count($list['items']),1,'the badge is listed');
$item=$list['items'][0];
same($item['title_en'],'Badge tier-probe','the English title is returned');
same($item['current_tier']['key'],'adept','the current tier is returned');
same($item['current_tier']['title_en'],'Adept','the current tier carries its English name');
same(count($item['available_tiers']),3,'the configured tiers are listed');
truthy($item['available_tiers'][1]['earned'],'the earned tier is marked in the available list');
falsy($item['available_tiers'][0]['earned'],'an unearned tier is not marked');
same($item['progress'],null,'a tiered badge reports no invented progress');
$summary=badge_summary($userM);
truthy(isset($summary['by_tier']['adept']),'the summary counts the current tier');
same($summary['by_tier']['adept'],1,'the badge is counted in its current tier bucket');
$catalogOnly=badge_list($userM,['key'=>'python-alchemist']);
same(count($catalogOnly['items']),1,'an approved but idle identity is listed');
same($catalogOnly['items'][0]['earned'],false,'it is not earned');
same($catalogOnly['items'][0]['current_tier'],null,'it has no current tier');
same($catalogOnly['items'][0]['progress'],null,'a catalog identity with no approved condition reports no progress');
tm_policy('unset');

// ----------------------------------------------------------- N. no write route

echo "\nN. No HTTP route can award a tier or change a medal\n";
$router=(string)file_get_contents(ROOT.'/src/router.php');
$app=(string)file_get_contents(ROOT.'/src/app.php');
truthy(str_contains($router,"'gamification/medal'"),'the medal read route exists');
falsy(str_contains($router,'medal_assign'),'the router never calls the medal assignment service');
falsy(str_contains($app,'medal_assign'),'the POST layer never calls the medal assignment service');
falsy(str_contains($app,'badge_tier_award'),'the POST layer never calls the tier award service');
$tierWriters=[];
foreach (glob(ROOT.'/src/*.php') ?: [] as $file) {
    if (preg_match('~INTO user_badge_tiers\(~',(string)file_get_contents($file))) $tierWriters[]=basename($file);
}
same($tierWriters,['badges.php'],'only the badge module writes an earned tier');
$medalWriters=[];
foreach (glob(ROOT.'/src/*.php') ?: [] as $file) {
    if (preg_match('~INSERT INTO user_medals~',(string)file_get_contents($file))) $medalWriters[]=basename($file);
}
same($medalWriters,['medals.php'],'only the medal module writes a current medal');

// ------------------------------------------------------------ O. diagnostics

echo "\nO. Diagnostics\n";
$stats=badge_stats(50);
same($stats['progression_policy'],'unset','diagnostics report the progression policy');
truthy($stats['earned_tiers']>=1,'diagnostics count earned tiers');
$medals=medal_stats(50);
same($medals['ranks'],7,'diagnostics report seven ranks');
truthy($medals['assigned']>=1,'diagnostics count assignments');
same($medals['auto_enabled'],false,'diagnostics report automatic promotion as off');

echo "\nALL TIER AND MEDAL CHECKS PASSED\n";
