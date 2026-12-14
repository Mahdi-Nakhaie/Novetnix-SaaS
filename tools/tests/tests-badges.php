<?php

// Badges and medals (task 04-A): definitions, the evaluator, idempotency,
// concurrency, rollback, the read model and the boundary that makes a badge
// unclaimable.
//
// The suite runs against a real SQLite database built from the deployed schema
// and migrations, and drives the real event engine, because the subject of most
// checks is the database's own behaviour — the primary key that refuses a second
// award, the transaction that rolls a failed award back, the migration that must
// be repeatable.

define('ROOT', getenv('APP_ROOT') ?: '/var/www/noventix');
$work = getenv('BADGES_WORK') ?: '/tmp/nt-badges';
if (!is_dir($work) && !mkdir($work, 0775, true) && !is_dir($work)) { fwrite(STDERR, "cannot create $work\n"); exit(1); }
$dbPath = getenv('BADGES_DB') ?: $work.'/db.sqlite';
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
function bg_count(string $sql,array $params=[]): int { return (int)q($sql,$params)->fetchColumn(); }
function bg_logs(): array {
    $records=[];
    foreach (glob(log_directory().'/app-*.log*') ?: [] as $file) {
        if (str_ends_with($file,'.gz')) continue;
        foreach (@file($file,FILE_IGNORE_NEW_LINES|FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $decoded=json_decode($line,true);
            if (is_array($decoded)) $records[]=$decoded;
        }
    }
    return $records;
}
function bg_find(array $filters): ?array {
    foreach (array_reverse(bg_logs()) as $record) {
        $match=true;
        foreach ($filters as $key=>$value) if (($record[$key] ?? null)!==$value) { $match=false; break; }
        if ($match) return $record;
    }
    return null;
}

db()->exec('PRAGMA busy_timeout=15000');
if (bg_count('SELECT COUNT(*) FROM badge_definitions')>0) {
    fwrite(STDERR,"FAIL: this suite needs a fresh database (run it through tools/tests/run.sh)\n");
    exit(1);
}

// ------------------------------------------------------------------ fixtures

function bg_user(string $phone): int {
    q('INSERT INTO users(name,phone) VALUES (?,?)',['کاربر',$phone]);
    return (int)db()->lastInsertId();
}
function bg_definition(string $key,int $threshold=2,string $eventType='learning.lesson_completed',bool $active=true): array {
    $result=badge_definition_create([
        'key'=>$key,
        'title'=>'نشان '.$key,
        'description'=>'شرط آزمایشی.',
        'kind'=>'badge',
        'category'=>'learning',
        'criteria'=>['event_type'=>$eventType,'metric'=>'count','threshold'=>$threshold],
        'active'=>$active,
        'sort_order'=>10,
    ]);
    if (!$result['ok']) bad('definition '.$key.' was refused: '.$result['message']);
    return $result['definition'];
}
function bg_spec(int $userId,int $lessonId): array {
    return [
        'event_type'=>'learning.lesson_completed',
        'user_id'=>$userId,
        'source_module'=>'learning',
        'source_entity_type'=>'lesson',
        'source_entity_id'=>$lessonId,
        'source_event_id'=>'lesson:'.$lessonId.':user:'.$userId,
        'payload'=>['course_id'=>1,'lesson_id'=>$lessonId,'quiz_score'=>90],
    ];
}
function bg_dispatch(int $userId,int $lessonId): array {
    $result=gamification_event_dispatch(bg_spec($userId,$lessonId));
    if (!$result['ok']) bad('event dispatch failed: '.json_encode($result));
    return $result;
}

// ------------------------------------------------------------- A. definitions

echo "A. Definition create and retrieve\n";
$definition=bg_definition('first-lesson',1);
same($definition['key'],'first-lesson','a definition is created with its key');
same($definition['active'],true,'it is active when asked');
$loaded=badge_definition_by_key('first-lesson');
truthy($loaded!==null,'the definition can be retrieved by key');
same($loaded['criteria']['threshold'],1,'the condition round-trips through the database');
same($loaded['criteria']['event_type'],'learning.lesson_completed','the event type round-trips');
same($loaded['rules_version'],1,'a new definition starts at rules version 1');
same(badge_definition_by_key('missing-badge'),null,'an unknown key resolves to null');
same(badge_definition_by_key('Not A Key'),null,'an invalid key never reaches the database');

$duplicate=badge_definition_create(['key'=>'first-lesson','title'=>'تکراری','criteria'=>['event_type'=>'learning.lesson_completed','metric'=>'count','threshold'=>1]]);
same($duplicate['ok'],false,'a duplicate key is refused');
same($duplicate['reason'],'duplicate','the refusal names the duplicate');

echo "\nB. Invalid definitions are refused\n";
foreach ([
    ['key'=>'Bad Key','title'=>'x','criteria'=>['event_type'=>'learning.lesson_completed','metric'=>'count','threshold'=>1]],
    ['key'=>'no-title','title'=>'','criteria'=>['event_type'=>'learning.lesson_completed','metric'=>'count','threshold'=>1]],
    ['key'=>'bad-kind','title'=>'x','kind'=>'trophy','criteria'=>['event_type'=>'learning.lesson_completed','metric'=>'count','threshold'=>1]],
    ['key'=>'bad-event','title'=>'x','criteria'=>['event_type'=>'learning.made_up','metric'=>'count','threshold'=>1]],
    ['key'=>'bad-metric','title'=>'x','criteria'=>['event_type'=>'learning.lesson_completed','metric'=>'streak','threshold'=>1]],
    ['key'=>'bad-threshold','title'=>'x','criteria'=>['event_type'=>'learning.lesson_completed','metric'=>'count','threshold'=>0]],
] as $spec) {
    $result=badge_definition_create($spec);
    same($result['ok'],false,'refused: '.$spec['key']);
}
same(bg_count('SELECT COUNT(*) FROM badge_definitions'),1,'no invalid definition reached the table');

echo "\nC. Update bumps the rules version\n";
$updated=badge_definition_update('first-lesson',['criteria'=>['event_type'=>'learning.lesson_completed','metric'=>'count','threshold'=>3]]);
same($updated['ok'],true,'a definition can be updated');
same($updated['criteria_changed'],true,'the change is reported');
same($updated['definition']['rules_version'],2,'a changed condition bumps the rules version automatically');
$copyOnly=badge_definition_update('first-lesson',['title'=>'عنوان تازه']);
same($copyOnly['definition']['rules_version'],2,'a copy-only change keeps the version');

echo "\nD. Enable and disable\n";
badge_definition_set_active('first-lesson',false);
same(badge_definition_by_key('first-lesson')['active'],false,'a definition can be disabled');
same(count(array_filter(badge_definitions_active(),static fn(array $d): bool => $d['key']==='first-lesson')),0,'a disabled definition is not evaluated');
badge_definition_set_active('first-lesson',true);
same(count(array_filter(badge_definitions_active(),static fn(array $d): bool => $d['key']==='first-lesson')),1,'re-enabling restores it');

// ---------------------------------------------------------------- E. awarding

echo "\nE. Award on a met condition\n";
$user=bg_user('09140000001');
// The definition now needs 3 lessons. Registration is bootstrap-time, so a
// definition created in this process has to be attached explicitly.
badge_register_handlers();
$first=bg_dispatch($user,101);
// Both consumers skip (XP rules are off and one of three is not a badge), so
// the event ends `skipped`. That is still a completed lesson and must count.
same($first['processing']['status'],'skipped','an event every consumer skips ends skipped');
same(badge_metric_count($user,'learning.lesson_completed'),1,'a skipped event still counts toward a condition');
same(bg_count('SELECT COUNT(*) FROM user_badges WHERE user_id=?',[$user]),0,'one lesson of three awards nothing');
bg_dispatch($user,102);
same(bg_count('SELECT COUNT(*) FROM user_badges WHERE user_id=?',[$user]),0,'two lessons of three still award nothing');
$third=bg_dispatch($user,103);
same($third['processing']['status'],'processed','the event that awards a badge is processed');
same(bg_count('SELECT COUNT(*) FROM user_badges WHERE user_id=? AND badge_key=?',[$user,'first-lesson']),1,'the third lesson earns the badge');
$award=q('SELECT badge_key,event_id,rule_version,awarded_by FROM user_badges WHERE user_id=?',[$user])->fetch();
same((int)$award['event_id'],(int)$third['event_id'],'the award names the event that earned it');
same((int)$award['rule_version'],2,'the award stores the rules version in force');
same((string)$award['awarded_by'],'system','the award is attributed to the engine');
same(bg_count("SELECT COUNT(*) FROM gamification_audit_logs WHERE subject_type='badge' AND action='accepted'"),1,'the award is audited');
same(bg_count('SELECT COUNT(*) FROM xp_transactions WHERE user_id=?',[$user]),0,'a badge pays no XP');

echo "\nF. A failed or skipped event does not count\n";
$userF=bg_user('09140000002');
q("INSERT INTO gamification_events(event_key,event_type,user_id,source_module,source_entity_type,source_event_id,occurred_at,payload_json,idempotency_key,available_at,status,processed_at,correlation_id) VALUES ('failed-fact','learning.lesson_completed',?,'learning','lesson','failed:1','2026-12-14 00:00:00','{}','failed-fact',?,'failed',?,'c')",[$userF,gmdate('Y-m-d H:i:s'),gmdate('Y-m-d H:i:s')]);
same(badge_metric_count($userF,'learning.lesson_completed'),0,'a failed event does not count toward a condition');

echo "\nG. Duplicate award prevention\n";
$again=badge_award($user,badge_definition_by_key('first-lesson'),['id'=>(int)$third['event_id'],'correlation_id'=>'probe']);
same($again,false,'a second write for the same learner and badge is refused');
same(bg_count('SELECT COUNT(*) FROM user_badges WHERE user_id=? AND badge_key=?',[$user,'first-lesson']),1,'the primary key keeps exactly one row');
$duplicateDispatch=gamification_event_dispatch(bg_spec($user,103));
same($duplicateDispatch['duplicate'],true,'a replayed event is a duplicate at the engine');
same(bg_count('SELECT COUNT(*) FROM user_badges WHERE user_id=?',[$user]),1,'a replayed event awards nothing new');

echo "\nH. Different events for one learner\n";
$userH=bg_user('09140000003');
bg_definition('three-lessons',3);
bg_definition('five-lessons',5);
badge_register_handlers();
bg_dispatch($userH,201);
bg_dispatch($userH,202);
bg_dispatch($userH,203);
same(bg_count('SELECT COUNT(*) FROM user_badges WHERE user_id=? AND badge_key=?',[$userH,'three-lessons']),1,'a second badge on the same event type is earned independently');
same(bg_count('SELECT COUNT(*) FROM user_badges WHERE user_id=? AND badge_key=?',[$userH,'first-lesson']),1,'every definition whose threshold is met awards, not only the first');
same(bg_count('SELECT COUNT(*) FROM user_badges WHERE user_id=? AND badge_key=?',[$userH,'five-lessons']),0,'a higher-threshold badge did not fire early');
$medal=bg_definition('course-medal',1,'learning.course_completed');
same($medal['kind'],'badge','kind defaults to badge when not given');

// ------------------------------------------------------------- I. concurrency

echo "\nI. Concurrent awards\n";
$userC=bg_user('09140000004');
bg_dispatch($userC,301);
$eventId=(int)q('SELECT id FROM gamification_events WHERE user_id=? LIMIT 1',[$userC])->fetchColumn();
$worker=$work.'/badge-worker.php';
file_put_contents($worker,<<<'PHP'
<?php
define('ROOT',getenv('APP_ROOT'));
putenv('DB_DSN=sqlite:'.getenv('BADGES_DB'));
putenv('LOG_DIR='.getenv('BADGES_LOG'));
require ROOT.'/src/app.php';
db()->exec('PRAGMA busy_timeout=20000');
$definition=badge_definition_by_key((string)getenv('BADGE_KEY'));
$result=badge_award((int)getenv('BADGE_USER'),$definition,['id'=>(int)getenv('BADGE_EVENT'),'correlation_id'=>'race']);
echo $result ? 'awarded' : 'already';
PHP);
$env=array_merge(getenv(),['APP_ROOT'=>ROOT,'BADGES_DB'=>$dbPath,'BADGES_LOG'=>$work.'/logs','BADGE_KEY'=>'first-lesson','BADGE_USER'=>(string)$userC,'BADGE_EVENT'=>(string)$eventId]);
$handles=[]; $pipes=[];
for ($i=0;$i<4;$i++) $handles[]=proc_open([PHP_BINARY,$worker],[1=>['pipe','w'],2=>['pipe','w']],$pipes[$i],null,$env);
$answers=[];
foreach ($handles as $index=>$handle) {
    $answers[]=trim(stream_get_contents($pipes[$index][1]));
    $errors=trim(stream_get_contents($pipes[$index][2]));
    proc_close($handle);
    if ($errors!=='') bad('worker error: '.$errors);
}
same(count(array_filter($answers,static fn(string $a): bool => $a==='awarded')),1,'exactly one concurrent worker awards the badge');
same(count(array_filter($answers,static fn(string $a): bool => $a==='already')),3,'the other three see the award already present');
same(bg_count('SELECT COUNT(*) FROM user_badges WHERE user_id=? AND badge_key=?',[$userC,'first-lesson']),1,'concurrency leaves exactly one row');

// ------------------------------------------------- J. both consumers run

echo "\nJ. XP and badges share one event\n";
$userJ=bg_user('09140000005');
q("UPDATE gamification_config SET svalue='1' WHERE skey='xp_rules_enabled'");
xp_config_flush();
q("UPDATE reward_rules SET active=0 WHERE event_type='learning.lesson_completed' AND variant_key=''");
q("INSERT INTO reward_rules(event_type,variant_key,xp_amount,active,rule_version,note) VALUES ('learning.lesson_completed','',30,1,1,'badges suite')");
bg_definition('single-lesson',1);
gamification_handler_clear('learning.lesson_completed');
xp_register_handlers();
badge_register_handlers();
$both=bg_dispatch($userJ,401);
same($both['processing']['status'],'processed','the event is processed with both consumers');
same(bg_count('SELECT COUNT(*) FROM xp_transactions WHERE user_id=?',[$userJ]),1,'the XP consumer paid');
same(bg_count('SELECT COUNT(*) FROM user_badges WHERE user_id=? AND badge_key=?',[$userJ,'single-lesson']),1,'the badge consumer awarded');
truthy(bg_find(['module'=>'xp','operation'=>'award','event_id'=>(int)$both['event_id']])!==null,'the XP award is logged after commit');
truthy(bg_find(['module'=>'badges','operation'=>'award','event_id'=>(int)$both['event_id']])!==null,'the badge award is logged after commit');
$badgeLine=bg_find(['module'=>'badges','operation'=>'award','event_id'=>(int)$both['event_id']]);
same($badgeLine['correlation_id'],(string)$both['correlation_id'],'the badge line carries the event correlation id');
same($badgeLine['badge_key'],'single-lesson','the badge line names the badge');

echo "\nK. A failing consumer rolls the whole event back\n";
$userK=bg_user('09140000006');
gamification_handler_clear('learning.lesson_completed');
xp_register_handlers();
badge_register_handlers();
gamification_handler_register('learning.lesson_completed',static function(array $event): array { throw new RuntimeException('later consumer failed'); });
$failedEvent=gamification_event_dispatch(bg_spec($userK,501));
same($failedEvent['processing']['ok'],false,'a throwing consumer fails the event');
same(bg_count('SELECT COUNT(*) FROM user_badges WHERE user_id=?',[$userK]),0,'no badge is committed');
same(bg_count('SELECT COUNT(*) FROM xp_transactions WHERE user_id=?',[$userK]),0,'no XP is committed');
same((string)gamification_event_by_id((int)$failedEvent['event_id'])['status'],'failed','the event ends failed, not processed');
truthy(bg_find(['operation'=>'handler_failure','event_id'=>(int)$failedEvent['event_id']])!==null,'the failure is logged with its event');

// --------------------------------------------------------------- L. read model

echo "\nL. The read model is scoped to one learner\n";
$userL=bg_user('09140000007');
$otherL=bg_user('09140000008');
bg_definition('one-lesson',1);
// K left a deliberately failing consumer in place; the read model needs a
// healthy chain again.
gamification_handler_clear('learning.lesson_completed');
xp_register_handlers();
badge_register_handlers();
bg_dispatch($userL,601);
$listL=badge_list($userL);
$listOther=badge_list($otherL);
$earnedL=array_values(array_filter($listL['items'],static fn(array $i): bool => $i['earned']));
$earnedOther=array_values(array_filter($listOther['items'],static fn(array $i): bool => $i['earned']));
same(count($earnedL)>=1,true,'the learner sees their own earned badge');
same(count($earnedOther),0,'another learner sees none of it');
same($listL['counts']['earned'],count($earnedL),'the counts agree with the items');
$locked=badge_list($otherL,['status'=>'locked']);
same(count(array_filter($locked['items'],static fn(array $i): bool => $i['earned'])),0,'the locked filter returns no earned badge');
$earnedOnly=badge_list($userL,['status'=>'earned']);
same(count(array_filter($earnedOnly['items'],static fn(array $i): bool => !$i['earned'])),0,'the earned filter returns no locked badge');
$one=badge_list($userL,['key'=>'one-lesson']);
same(count($one['items']),1,'a single badge can be read through the list');
same($one['items'][0]['progress']['percent'],100,'an earned badge is at 100 percent');
$partial=badge_list($userL,['key'=>'first-lesson']);
same($partial['items'][0]['progress']['current'],1,'a locked badge reports its current count');
same($partial['items'][0]['progress']['percent'],33,'a locked badge reports partial progress');
throws(fn()=>badge_list($userL,['status'=>'nonsense']),'an unknown status filter is refused');
throws(fn()=>badge_list($userL,['kind'=>'trophy']),'an unknown kind filter is refused');
throws(fn()=>badge_list_filters(['page'=>'abc']),'a non-numeric page is refused');
$summaryL=badge_summary($userL);
truthy($summaryL['earned']>=1,'the summary counts the earned badge');
truthy($summaryL['latest']!==null,'the summary names the latest award');
same(badge_summary($otherL)['earned'],0,'the summary is scoped to the learner');

// ------------------------------------------------------- M. the HTTP boundary

echo "\nM. No request can award a badge\n";
$router=(string)file_get_contents(ROOT.'/src/router.php');
$app=(string)file_get_contents(ROOT.'/src/app.php');
same(preg_match("~['\"]gamification/badges(?:/[a-z]+)?['\"]\\s*(?:\\)|\\|\\||\\{)~",$router),1,'the two read routes exist');
falsy(str_contains($app,"'gamification/badges"),'no POST handler accepts a badge path');
falsy(str_contains($app,'badge_award('),'the request layer never calls the award writer');
$writers=[];
foreach (glob(ROOT.'/src/*.php') ?: [] as $file) {
    $source=(string)file_get_contents($file);
    if (preg_match_all('~INSERT (?:OR IGNORE )?INTO user_badges~',$source,$matches)) $writers[]=basename($file);
}
same($writers,['badges.php'],'only the badge module writes an award');
same(bg_count('SELECT COUNT(*) FROM user_badges WHERE user_id=?',[$userL]),count($earnedL),'the stored awards match what the learner sees');

// ------------------------------------------------------------ N. migration

echo "\nN. The migration is repeatable\n";
$migration=(string)file_get_contents(ROOT.'/database/migrations/039_badges.sqlite.sql');
$before=bg_count('SELECT COUNT(*) FROM user_badges');
try {
    foreach (preg_split('/;\s*\n/',$migration) as $statement) {
        $statement=trim($statement);
        if ($statement==='' || str_starts_with($statement,'--')) continue;
        db()->exec($statement);
    }
    ok('re-applying the migration on a populated database is a no-op');
} catch (Throwable $e) {
    bad('re-applying the migration failed: '.$e->getMessage());
}
same(bg_count('SELECT COUNT(*) FROM user_badges'),$before,'the repeat did not touch existing awards');

// ------------------------------------------------------------- O. diagnostics

echo "\nO. Diagnostics\n";
$stats=badge_stats(50);
truthy($stats['definitions']>=3,'diagnostics count the definitions');
truthy($stats['active']>=2,'diagnostics count the active ones');
truthy($stats['awards']>=1,'diagnostics count the awards');
$first=array_values(array_filter($stats['items'],static fn(array $i): bool => $i['key']==='first-lesson'))[0] ?? null;
truthy($first!==null,'diagnostics list each definition');
truthy($first['has_handler'],'a definition whose event type is consumed reports a handler');

echo "\nALL BADGE CHECKS PASSED\n";
