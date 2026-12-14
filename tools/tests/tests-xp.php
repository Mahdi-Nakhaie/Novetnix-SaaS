<?php

// XP and unlimited levels (task 03): the ledger, the reward rules, the event
// handler, the level curve and the guards around them.
//
// The suite runs against a real SQLite database built from the deployed schema
// and migrations, and drives the real task 02 engine, because the subject of
// most checks is the database's own behaviour — the unique keys, the CHECK
// constraints, the rollback and the level history's uniqueness.

define('ROOT', getenv('APP_ROOT') ?: '/var/www/noventix');
$work = getenv('XP_WORK') ?: '/tmp/nt-xp';
if (!is_dir($work) && !mkdir($work, 0775, true) && !is_dir($work)) { fwrite(STDERR, "cannot create $work\n"); exit(1); }
$dbPath = getenv('XP_DB') ?: $work.'/db.sqlite';
putenv('DB_DSN=sqlite:'.$dbPath);
require ROOT.'/src/app.php';

function ok(string $m): void { echo "  ok  $m\n"; }
function bad(string $m): never { fwrite(STDERR,"FAIL: $m\n"); exit(1); }
function same($got,$want,string $what): void { if ($got!==$want) bad("$what: got ".var_export($got,true).', expected '.var_export($want,true)); ok($what); }
function truthy($got,string $what): void { if (!$got) bad("$what: expected a truthy value, got ".var_export($got,true)); ok($what); }
function throws(callable $fn,string $what): void { try { $fn(); } catch (Throwable $e) { ok($what); return; } bad($what.': nothing was thrown'); }
function xp_count(string $sql,array $params=[]): int { return (int)q($sql,$params)->fetchColumn(); }

db()->exec('PRAGMA busy_timeout=15000');
if (xp_count('SELECT COUNT(*) FROM xp_transactions')>0) {
    fwrite(STDERR,"FAIL: this suite needs a fresh database (run it through tools/tests/run.sh)\n");
    exit(1);
}

// ------------------------------------------------------------------ fixtures

function xp_user(string $phone): int {
    q('INSERT INTO users(name,phone) VALUES (?,?)',['کاربر',$phone]);
    return (int)db()->lastInsertId();
}
function xp_admin(string $username,string $phone,string $status='active'): int {
    $now=time();
    q('INSERT INTO admin_accounts(username,phone,password_hash,status,password_changed_at,created_at,updated_at) VALUES (?,?,?,?,?,?,?)',
        [$username,$phone,password_hash('secret-'.$username,PASSWORD_DEFAULT),$status,$now,$now,$now]);
    return (int)db()->lastInsertId();
}
function xp_rule(string $eventType,int $amount,int $active=1,?int $cap=null): int {
    $version=(int)q('SELECT COALESCE(MAX(rule_version),0)+1 FROM reward_rules WHERE event_type=? AND variant_key=?',[$eventType,''])->fetchColumn();
    if ($active===1) q("UPDATE reward_rules SET active=0 WHERE event_type=? AND variant_key=''",[$eventType]);
    q('INSERT INTO reward_rules(event_type,variant_key,xp_amount,active,rule_version,daily_cap,note) VALUES (?,?,?,?,?,?,?)',[$eventType,'',$amount,$active,$version,$cap,'test rule']);
    return (int)db()->lastInsertId();
}
function xp_switch(bool $on): void {
    $flag=$on ? '1' : '0';
    q("UPDATE gamification_config SET svalue=? WHERE skey='xp_rules_enabled'",[$flag]);
    // The configuration is cached per request; a write has to invalidate it,
    // exactly as the operator tool does in its own process.
    xp_config_flush();
}
function xp_lesson_spec(int $userId,int $lessonId,array $overrides=[]): array {
    return array_merge([
        'event_type'=>'learning.lesson_completed',
        'user_id'=>$userId,
        'source_module'=>'learning',
        'source_entity_type'=>'lesson',
        'source_entity_id'=>$lessonId,
        'source_event_id'=>'lesson:'.$lessonId.':user:'.$userId,
        'payload'=>['course_id'=>1,'lesson_id'=>$lessonId,'quiz_score'=>90],
    ],$overrides);
}

$user=xp_user('09130000001');
$other=xp_user('09130000002');
$admin=xp_admin('owner-xp','09130000009');

echo "A. XP ledger\n";
same(xp_total($user),0,'a new learner starts at zero');
same(xp_ledger_award($user,'backfill','lesson:1',30,['label'=>'lesson','formula_version'=>1]),true,'the first award is written');
same(xp_total($user),30,'the total is the ledger sum');
same(xp_ledger_award($user,'backfill','lesson:1',30),false,'the same source key cannot be awarded twice');
same(xp_total($user),30,'a duplicate award changes nothing');
same(xp_ledger_award($user,'backfill','lesson:2',20),true,'a second, different award is written');
same(xp_total($user),50,'two awards sum');
same(xp_ledger_award($user,'backfill','lesson:3',0),false,'a zero amount is refused');
same(xp_ledger_award($user,'backfill','lesson:3',-10),false,'a negative amount is refused');
same(xp_ledger_award($user,'nonsense','x:1',10),false,'an unknown source is refused');
same(xp_ledger_award($user,'backfill','',10),false,'an empty source key is refused');
throws(fn()=>q("INSERT INTO xp_transactions(user_id,source,source_key,amount) VALUES (?, 'lesson', 'db:1', 0)",[$user]),'the database refuses a zero amount on its own');
throws(fn()=>q("INSERT INTO xp_transactions(user_id,source,source_key,amount) VALUES (?, 'lesson', 'db:2', -5)",[$user]),'the database refuses a negative amount on its own');

$history=xp_history($user);
same($history['xp_total'],50,'the history reports the ledger total');
same($history['total'],2,'the history reports how many rows it pages through');
same(count($history['items']),2,'the history lists both awards');
truthy(array_key_exists('event_id',$history['items'][0]),'a history row names its event column');

// The mechanics above use the backfill source on purpose: it is the one source
// that legitimately exists without an event, so the consistency check below is
// measuring the ledger, not the test's own fixtures.

// A rolled-back transaction leaves no row behind.
$pdo=db();
$pdo->beginTransaction();
xp_ledger_award($user,'backfill','rollback:1',99);
$pdo->rollBack();
same(xp_count("SELECT COUNT(*) FROM xp_transactions WHERE source_key='rollback:1'"),0,'a rolled-back award leaves no row');
same(xp_total($user),50,'a rolled-back award leaves the total unchanged');

same(xp_consistency_report(),[],'the ledger is consistent');
// A row that cannot explain itself is exactly what the report exists to find.
// The schema allows it (event_id is nullable for the legacy sources), so this
// is a reachable state, not a hypothetical one.
q("INSERT INTO xp_transactions(user_id,source,source_key,amount) VALUES (?,'lesson','unexplained:1',10)",[$user]);
$unexplained=xp_consistency_report();
same(count($unexplained),1,'an award with no event and a non-legacy source is reported');
same((string)$unexplained[0]['source_key'],'unexplained:1','the report names the row');
q("DELETE FROM xp_transactions WHERE source_key='unexplained:1'");

echo "B. event integration\n";
xp_switch(false);
$disabled=gamification_event_dispatch(xp_lesson_spec($user,10));
same($disabled['processing']['reason'],'skipped','with the master switch off the event is skipped');
same(xp_total($user),50,'with the switch off nothing is paid');

xp_switch(true);
$noRule=gamification_event_dispatch(xp_lesson_spec($user,11));
same($noRule['processing']['reason'],'skipped','with no active rule the event is skipped');
same(xp_total($user),50,'with no active rule nothing is paid');

$ruleId=xp_rule('learning.lesson_completed',40);
$paid=gamification_event_dispatch(xp_lesson_spec($user,12));
same($paid['processing']['reason'],'processed','an event with an active rule is processed');
same(xp_total($user),90,'the approved amount is paid');
$row=q('SELECT event_id,rule_id,rule_version,formula_version,source FROM xp_transactions WHERE source_key=?',['lesson:12:user:'.$user])->fetch();
same((int)$row['event_id'],(int)$paid['event_id'],'the ledger row names the event that paid it');
same((int)$row['rule_id'],$ruleId,'the ledger row names the rule');
same((int)$row['rule_version'],1,'the ledger row names the rule version');
same((int)$row['formula_version'],xp_level_formula_version(),'the ledger row names the formula version');
same((string)$row['source'],'lesson','the ledger row names its source');

$replay=gamification_event_dispatch(xp_lesson_spec($user,12));
same($replay['duplicate'],true,'a repeated delivery is a duplicate');
same(xp_total($user),90,'a repeated delivery pays nothing');

// The XP domain protects itself even if a second integration tries to pay for
// the same event: the ledger's event_id key refuses the second row.
$eventId=(int)$paid['event_id'];
same(xp_ledger_award($user,'lesson','lesson:12:duplicate',40,['event_id'=>$eventId]),false,'a second award for the same event is refused by the ledger');
same(xp_count('SELECT COUNT(*) FROM xp_transactions WHERE event_id=?',[$eventId]),1,'one event has exactly one ledger row');

// A legacy source is never paid by the handler: the module already paid it.
$legacySpec=['event_type'=>'project.completed','user_id'=>$user,'source_module'=>'project','source_entity_type'=>'project','source_entity_id'=>5,'source_event_id'=>'project:5:run:9','payload'=>['project_id'=>5,'run_id'=>9,'xp'=>60]];
xp_rule('project.completed',60);
$legacy=gamification_event_dispatch($legacySpec);
same($legacy['processing']['reason'],'skipped','a legacy direct payer is skipped by the XP handler');
same(gamification_event_by_id((int)$legacy['event_id'])['failure_category'],'ineligible','the project skip is recorded as ineligible, not as a missing handler');
same(xp_count("SELECT COUNT(*) FROM xp_transactions WHERE source='project'"),0,'the handler does not pay a project twice');

// An event type the XP domain does not handle is skipped, not silently paid.
$unhandled=gamification_event_dispatch(['event_type'=>'community.post_hidden','user_id'=>$user,'source_module'=>'community','source_entity_type'=>'post','source_entity_id'=>3,'source_event_id'=>'post:hidden:3','payload'=>['post_id'=>3]]);
same($unhandled['processing']['reason'],'skipped','an event the XP domain does not handle is skipped');

echo "C. levels\n";
// Every shipped threshold still maps to the level it always did.
$legacyMap=[[0,1],[499,1],[500,2],[1199,2],[1200,3],[2199,3],[2200,4],[3399,4],[3400,5],[4999,5],[5000,6],[6999,6],[7000,7],[9499,7],[9500,8],[12499,8],[12500,9],[15999,9],[16000,10]];
foreach ($legacyMap as [$xp,$level]) same(xp_level_for($xp)['level'],$level,'XP '.$xp.' is level '.$level.' (as shipped)');
same(xp_level_threshold(1),0,'level 1 starts at zero');
foreach (XP_LEGACY_THRESHOLDS as $index=>$threshold) same(xp_level_threshold($index+2),$threshold,'threshold for level '.($index+2).' is unchanged');

// The curve continues instead of stopping.
same(xp_level_for(16000)['level'],10,'16000 is exactly level 10');
same(xp_level_for(16000)['next'],19500,'the next threshold after 16000 is 19500');
same(xp_level_for(19500)['level'],11,'19500 reaches level 11');
same(xp_level_for(19499)['level'],10,'one XP below 19500 is still level 10');
same(xp_level_for(23499)['level'],11,'one XP below the level 12 threshold is still level 11');
same(xp_level_for(23500)['level'],12,'the level 12 threshold is exact');

// The curve is strictly increasing and has no ceiling.
$previous=0;
for ($level=2;$level<=400;$level++) {
    $threshold=xp_level_threshold($level);
    if ($threshold<=$previous) bad('the curve is not strictly increasing at level '.$level);
    $previous=$threshold;
}
ok('the curve is strictly increasing for 400 levels');
truthy(xp_level_threshold(5000)>xp_level_threshold(4999),'the curve has no maximum level');
truthy(xp_level_for(xp_level_threshold(5000))['level']>=5000,'a very high total reaches its level');

// Very large totals are exact and do not overflow into a wrong level.
foreach ([1000000, 100000000, 10000000000] as $big) {
    $level=xp_level_for($big)['level'];
    truthy(xp_level_threshold($level)<=$big,'the reported level fits under a large total ('.$big.')');
    truthy(xp_level_threshold($level+1)>$big,'the next level is above a large total ('.$big.')');
}
same(xp_level_for(-5)['level'],1,'a negative total is treated as zero');

// The reported progress is inside the level's own span.
$level=xp_level_for(16000);
same($level['progress'],0,'progress starts at zero on a threshold');
same(xp_level_for(17750)['progress'],50,'progress is halfway through the level');
same(xp_level_for(19499)['progress'],99,'progress never reaches 100 before the next level');

echo "D. level history and multiple level-ups\n";
$fresh=xp_user('09130000003');
same(xp_level_history($fresh),[],'a new learner has no level history');
$transition=xp_level_history_record($fresh,0,16000,null);
same($transition['from'],1,'the transition starts at level 1');
same($transition['to'],10,'one award can cross nine levels');
same($transition['levels'],[2,3,4,5,6,7,8,9,10],'every crossed level is recorded in order');
same(count(xp_level_history($fresh)),9,'nine transitions are stored');
$again=xp_level_history_record($fresh,0,16000,null);
same($again['levels'],[],'the same transition is not recorded twice');
same(count(xp_level_history($fresh)),9,'the history is unchanged after a replay');

echo "E. administrative correction\n";
$before=xp_total($user);
$grant=xp_admin_grant($user,100,'اصلاح دستی آزمایشی',$admin,'admin-key-0000000001');
same($grant['granted'],true,'an administrator grants XP with a reason');
same(xp_total($user),$before+100,'the grant is written to the ledger');
$replay=xp_admin_grant($user,100,'اصلاح دستی آزمایشی',$admin,'admin-key-0000000001');
same($replay['already'],true,'the same request key cannot grant twice');
same(xp_total($user),$before+100,'a replayed grant changes nothing');
same(xp_count("SELECT COUNT(*) FROM gamification_audit_logs WHERE subject_type='user' AND subject_id=? AND actor_type='admin'",[$user]),1,'the grant is audited with its actor');
throws(fn()=>xp_admin_grant($user,100,'کوتاه',$admin,'admin-key-0000000002'),'a grant without a real reason is refused');
throws(fn()=>xp_admin_grant($user,-50,'کاهش آزمایشی XP',$admin,'admin-key-0000000003'),'a negative adjustment is refused (no reversal policy yet)');
throws(fn()=>xp_admin_grant($user,100,'اصلاح دستی آزمایشی',0,'admin-key-0000000004'),'a grant without an administrator is refused');
throws(fn()=>xp_admin_grant($user,100,'اصلاح دستی آزمایشی',999999,'admin-key-0000000005'),'a grant with an unknown administrator is refused');
$disabledAdmin=xp_admin('disabled-xp','09130000010','disabled');
throws(fn()=>xp_admin_grant($user,100,'اصلاح دستی آزمایشی',$disabledAdmin,'admin-key-0000000006'),'a grant with a disabled administrator is refused');
throws(fn()=>xp_admin_grant($user,100,'اصلاح دستی آزمایشی',$admin,'short'),'a grant with a malformed request key is refused');
throws(fn()=>xp_admin_grant(999999,100,'اصلاح دستی آزمایشی',$admin,'admin-key-0000000007'),'a grant to an unknown user is refused');

echo "F. security\n";
$router=(string)file_get_contents(ROOT.'/src/router.php');
$app=(string)file_get_contents(ROOT.'/src/app.php');
// The read endpoints exist, but nothing accepts an award over HTTP.
same(preg_match('~[\'"]gamification/(award|grant|adjust)~',$router.$app),0,'no HTTP route can award or adjust XP');
same(preg_match('~gamification/summary~',$router),1,'the read summary route exists');
same(preg_match('~gamification/history~',$router),1,'the read history route exists');
// The read routes read the session's own id.
truthy(str_contains((string)file_get_contents(ROOT.'/src/router.php'),'xp_summary($userId)'),'the summary reads the session user, not a request id');
// The handler never takes an amount from the event payload.
$handler=(string)file_get_contents(ROOT.'/src/xp.php');
truthy(!str_contains($handler,"\$event['payload']['xp']"),'the handler never reads an amount from the payload');
truthy(str_contains($handler,'$rule[\'xp_amount\']'),'the handler takes the amount from the rule');

echo "G. concurrency\n";
// Four processes award the same event at the same instant, and four award
// different events for one learner. The ledger must hold exactly one row per
// distinct award and no duplicates.
$worker=$work.'/xp-race-worker.php';
file_put_contents($worker,<<<'PHP'
<?php
define('ROOT',getenv('APP_ROOT'));
putenv('DB_DSN=sqlite:'.getenv('XP_DB'));
require ROOT.'/src/app.php';
db()->exec('PRAGMA busy_timeout=20000');
$mode=getenv('XP_MODE');
$user=(int)getenv('XP_USER');
$key=getenv('XP_KEY');
if ($mode==='event') {
    $result=gamification_event_dispatch([
        'event_type'=>'learning.lesson_completed','user_id'=>$user,'source_module'=>'learning',
        'source_entity_type'=>'lesson','source_entity_id'=>(int)$key,'source_event_id'=>'lesson:'.$key.':user:'.$user,
        'payload'=>['course_id'=>1,'lesson_id'=>(int)$key,'quiz_score'=>90],
    ]);
    echo json_encode(['ok'=>$result['ok'],'duplicate'=>$result['duplicate'] ?? null,'total'=>xp_total($user)]);
} else {
    $ok=xp_ledger_award($user,'lesson','race:'.$key,25,['label'=>'race']);
    echo json_encode(['ok'=>$ok,'total'=>xp_total($user)]);
}
PHP);
$raceUser=xp_user('09130000004');
$env=array_merge(getenv(),['APP_ROOT'=>ROOT,'XP_DB'=>$dbPath,'XP_USER'=>(string)$raceUser]);

// Four identical awards.
$handles=[];$pipes=[];
for ($i=0;$i<4;$i++) $handles[]=proc_open([PHP_BINARY,$worker],[1=>['pipe','w'],2=>['pipe','w']],$pipes[$i],null,array_merge($env,['XP_MODE'=>'ledger','XP_KEY'=>'same']));
$written=0;
foreach ($handles as $index=>$handle) {
    $out=trim(stream_get_contents($pipes[$index][1]));
    $decoded=json_decode($out,true);
    if (!is_array($decoded)) bad('a concurrent award returned nothing usable: '.$out.' '.trim(stream_get_contents($pipes[$index][2])));
    if ($decoded['ok']===true) $written++;
    fclose($pipes[$index][1]); fclose($pipes[$index][2]); proc_close($handle);
}
same($written,1,'four identical awards write once');
same(xp_total($raceUser),25,'four identical awards produce one credit');

// Four different awards for one learner.
$handles=[];$pipes=[];
for ($i=0;$i<4;$i++) $handles[]=proc_open([PHP_BINARY,$worker],[1=>['pipe','w'],2=>['pipe','w']],$pipes[$i],null,array_merge($env,['XP_MODE'=>'ledger','XP_KEY'=>'distinct-'.$i]));
foreach ($handles as $index=>$handle) {
    stream_get_contents($pipes[$index][1]);
    fclose($pipes[$index][1]); fclose($pipes[$index][2]); proc_close($handle);
}
same(xp_total($raceUser),125,'four different awards all land');

// Two learners, same event shape, different users.
$raceUserB=xp_user('09130000005');
$handles=[];$pipes=[];
for ($i=0;$i<2;$i++) {
    $target=$i===0 ? $raceUser : $raceUserB;
    $handles[]=proc_open([PHP_BINARY,$worker],[1=>['pipe','w'],2=>['pipe','w']],$pipes[$i],null,array_merge($env,['XP_MODE'=>'ledger','XP_KEY'=>'shared','XP_USER'=>(string)$target]));
}
foreach ($handles as $index=>$handle) {
    stream_get_contents($pipes[$index][1]);
    fclose($pipes[$index][1]); fclose($pipes[$index][2]); proc_close($handle);
}
same(xp_total($raceUserB),25,'a second learner is credited separately');
// The unique key is (user, source, source_key), so the same key for a second
// learner is a separate award, and the first learner gains exactly one of it.
same(xp_total($raceUser),150,'the first learner gains its own award, not the second learner\'s');

// Concurrent event dispatch of the same fact.
$eventUser=xp_user('09130000006');
$handles=[];$pipes=[];
for ($i=0;$i<4;$i++) $handles[]=proc_open([PHP_BINARY,$worker],[1=>['pipe','w'],2=>['pipe','w']],$pipes[$i],null,array_merge($env,['XP_MODE'=>'event','XP_KEY'=>'777','XP_USER'=>(string)$eventUser]));
$processed=0;
foreach ($handles as $index=>$handle) {
    $decoded=json_decode(trim(stream_get_contents($pipes[$index][1])),true);
    if (is_array($decoded) && ($decoded['duplicate']??null)===false) $processed++;
    fclose($pipes[$index][1]); fclose($pipes[$index][2]); proc_close($handle);
}
same($processed,1,'one concurrent dispatch records the fact');
same(xp_total($eventUser),40,'one concurrent dispatch pays once');

echo "H. legacy parity\n";
// The two paths that already paid before task 03 still pay exactly as they did.
$legacyUser=xp_user('09130000007');
same(learner_xp_award($legacyUser,'achievement','first-spark',30),true,'the achievement path still writes an award');
same(learner_xp($legacyUser),30,'learner_xp reads the same ledger');
same(learner_xp_award($legacyUser,'achievement','first-spark',30),false,'the achievement path is still idempotent');
same(xp_total($legacyUser),30,'one award, one total');
$summary=learner_progress_summary($legacyUser);
same($summary['xp'],30,'the panel summary still reads the same total');
same($summary['level']['level'],1,'the panel level still matches the curve');

// The two paths that paid before task 03 do not go through the XP handler, so
// their level history has to be recorded by the caller. A dropped call there
// would silently lose transitions, so the wiring is asserted directly.
$achievements=(string)file_get_contents(ROOT.'/src/gamification.php');
$projects=(string)file_get_contents(ROOT.'/src/learning_projects.php');
truthy(str_contains($achievements,'xp_level_history_record($userId'),'an achievement claim records the level transition it causes');
truthy(str_contains($projects,'xp_level_history_record($userId'),'a project completion records the level transition it causes');

echo "\nALL XP AND LEVEL TESTS PASSED\n";
