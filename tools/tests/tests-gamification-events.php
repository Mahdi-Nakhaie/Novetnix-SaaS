<?php

// Gamification event engine (task 02): the contract, idempotency, the
// processing lifecycle, transaction safety and the security boundary.
//
// The suite runs against a real SQLite database built from the deployed schema
// and migrations, because the subject of most of these checks is the database's
// own behaviour — the unique keys, the CHECK constraints and the rollback —
// not a mock of it.

define('ROOT', getenv('APP_ROOT') ?: '/var/www/noventix');
$work = getenv('GMEV_WORK') ?: '/tmp/nt-gmev';
if (!is_dir($work) && !mkdir($work, 0775, true) && !is_dir($work)) { fwrite(STDERR, "cannot create $work\n"); exit(1); }
$dbPath = getenv('GMEV_DB') ?: $work.'/db.sqlite';
putenv('DB_DSN=sqlite:'.$dbPath);
require ROOT.'/src/app.php';

function ok(string $m): void { echo "  ok  $m\n"; }
function bad(string $m): never { fwrite(STDERR,"FAIL: $m\n"); exit(1); }
function same($got,$want,string $what): void { if ($got!==$want) bad("$what: got ".var_export($got,true).', expected '.var_export($want,true)); ok($what); }
function truthy($got,string $what): void { if (!$got) bad("$what: expected a truthy value, got ".var_export($got,true)); ok($what); }
function throws(callable $fn,string $what): void {
    try { $fn(); } catch (Throwable $e) { ok($what); return; }
    bad($what.': nothing was thrown');
}
function gm_count(string $sql,array $params=[]): int { return (int)q($sql,$params)->fetchColumn(); }

db()->exec('PRAGMA busy_timeout=15000');

// The checks below count rows, so they need a database nobody has used yet.
// tools/tests/run.sh builds one per suite; a hand-run against a used database
// is refused with this message instead of a confusing fixture collision.
if ((int)q('SELECT COUNT(*) FROM gamification_events')->fetchColumn()>0) {
    fwrite(STDERR,"FAIL: this suite needs a fresh database (run it through tools/tests/run.sh)\n");
    exit(1);
}

// ------------------------------------------------------------------ fixtures

function gm_user(string $phone,string $status='active',?string $until=null): int {
    q('INSERT INTO users(name,phone,status,suspended_until) VALUES (?,?,?,?)',['کاربر',$phone,$status,$until]);
    return (int)db()->lastInsertId();
}
function gm_admin(string $username,string $phone,string $status='active'): int {
    $now=time();
    q('INSERT INTO admin_accounts(username,phone,password_hash,status,password_changed_at,created_at,updated_at) VALUES (?,?,?,?,?,?,?)',
        [$username,$phone,password_hash('secret-'.$username,PASSWORD_DEFAULT),$status,$now,$now,$now]);
    return (int)db()->lastInsertId();
}
function gm_event(int $userId,array $overrides=[]): array {
    return array_merge([
        'event_type'=>'learning.lesson_completed',
        'user_id'=>$userId,
        'source_module'=>'learning',
        'source_entity_type'=>'lesson',
        'source_entity_id'=>88,
        'source_event_id'=>'lesson:88:user:'.$userId,
        'payload'=>['course_id'=>12,'lesson_id'=>88,'quiz_score'=>90],
    ],$overrides);
}

$user=gm_user('09120000001');
$blocked=gm_user('09120000002','suspended',null);
$admin=gm_admin('owner-gm','09120000009');

echo "A. event validation\n";
$recorded=gamification_event_record(gm_event($user));
truthy($recorded['ok'],'a valid event is accepted');
same($recorded['verification_status'],'verified','an accepted event is verified');
same($recorded['duplicate'],false,'the first delivery is not a duplicate');
same($recorded['status'],'pending','a recorded event starts pending');
truthy(is_string($recorded['event_key']) && strlen($recorded['event_key'])===32,'the event key is a 32-character opaque id');

$refusals=[
    'a missing required field is refused'=>gm_event($user,['user_id'=>null,'source_event_id'=>'x:1']),
    'an undeclared event type is refused'=>gm_event($user,['event_type'=>'learning.made_up','source_event_id'=>'x:2']),
    'a module that may not produce this type is refused'=>gm_event($user,['source_module'=>'community','source_event_id'=>'x:3']),
    'the wrong entity type is refused'=>gm_event($user,['source_entity_type'=>'course','source_event_id'=>'x:4']),
    'an unknown user is refused'=>gm_event(999999,['source_event_id'=>'x:5']),
    'a blocked account is refused'=>gm_event($blocked,['source_event_id'=>'x:6']),
    'a payload value of the wrong type is refused'=>gm_event($user,['source_event_id'=>'x:7','payload'=>['course_id'=>'12','lesson_id'=>88,'quiz_score'=>90]]),
    'a payload key outside the contract is refused'=>gm_event($user,['source_event_id'=>'x:8','payload'=>['course_id'=>12,'lesson_id'=>88,'quiz_score'=>90,'secret'=>'x']]),
    'a payload missing a declared key is refused'=>gm_event($user,['source_event_id'=>'x:9','payload'=>['course_id'=>12,'lesson_id'=>88]]),
    'a timestamp far in the future is refused'=>gm_event($user,['source_event_id'=>'x:10','occurred_at'=>gmdate('Y-m-d H:i:s',time()+7200)]),
    'a malformed timestamp is refused'=>gm_event($user,['source_event_id'=>'x:11','occurred_at'=>'13/12/2026']),
    'a malformed source identifier is refused'=>gm_event($user,['source_event_id'=>'has a space']),
];
$expectedReasons=[
    'invalid_user','unknown_event_type','invalid_source','invalid_source_entity','unknown_user','blocked_user',
    'invalid_payload_value','unknown_payload_key','missing_payload_key','future_occurred_at','invalid_occurred_at','invalid_source_event_id',
];
foreach (array_values($refusals) as $index=>$spec) {
    $result=gamification_event_record($spec);
    same($result['ok'],false,array_keys($refusals)[$index]);
    same($result['error']['reason'],$expectedReasons[$index],'the refusal names the reason: '.$expectedReasons[$index]);
    same($result['verification_status'],'rejected','a refused event is reported as rejected');
}
same(gm_count("SELECT COUNT(*) FROM gamification_events WHERE source_event_id LIKE 'x:%'"),0,'a refused event is not stored as a fact');
same(gm_count("SELECT COUNT(*) FROM gamification_audit_logs WHERE action='rejected' AND outcome='denied'"),count($refusals),'every refusal is audited');
$rejection=json_decode((string)q("SELECT detail_json FROM gamification_audit_logs WHERE action='rejected' AND failure_category='invalid_payload_value'")->fetchColumn(),true);
truthy(is_array($rejection) && !array_key_exists('payload',$rejection),'a rejection audit row carries no payload');

$wideSchema=[];
$widePayload=[];
for ($i=0; $i<20; $i++) { $wideSchema['k'.$i]='string'; $widePayload['k'.$i]=str_repeat('a',255); }
same(gamification_event_payload_validate($wideSchema,$widePayload)['reason'],'payload_too_large','an oversized payload is refused');
same(gamification_event_payload_validate(['n'=>'int'],['n'=>1])['ok'],true,'a payload inside the contract passes');

echo "B. idempotency\n";
$again=gamification_event_record(gm_event($user));
same($again['duplicate'],true,'a repeated delivery is reported as a duplicate');
same($again['event_id'],$recorded['event_id'],'a duplicate resolves to the original event');
same(gm_count("SELECT COUNT(*) FROM gamification_events WHERE event_type='learning.lesson_completed' AND user_id=?",[$user]),1,'a repeated delivery writes one row');

$custom=gamification_event_record(gm_event($user,['idempotency_key'=>'custom-key-1']));
same($custom['duplicate'],true,'a custom idempotency key cannot re-record the same fact');
same(gm_count("SELECT COUNT(*) FROM gamification_events WHERE user_id=?",[$user]),1,'the natural source identity is the second guard');

throws(fn()=>q("INSERT INTO gamification_events(event_key,event_type,user_id,source_module,source_entity_type,source_event_id,occurred_at,payload_json,idempotency_key,available_at,correlation_id) VALUES ('k','learning.lesson_completed',?,'learning','lesson','lesson:88:user:".$user."','2026-12-13 00:00:00','{}','other',?,'c')",[$user,gmdate('Y-m-d H:i:s')]),'the database refuses a duplicate source identity on its own');

$otherUser=gm_user('09120000003');
$sameSourceOtherUser=gamification_event_record(gm_event($otherUser,['source_event_id'=>'lesson:88:user:'.$user]));
same($sameSourceOtherUser['duplicate'],true,'a source identifier is scoped to its module and entity, so a producer must include the learner in it');

echo "C. processing\n";
gamification_handler_register('learning.lesson_completed',static function (array $event): array {
    q("INSERT INTO settings(skey,svalue) VALUES ('gm-handled-".$event['id']."','1')");
    return ['handled'=>true];
});
$processed=gamification_event_process((int)$recorded['event_id']);
same($processed['ok'],true,'a registered handler processes the event');
same($processed['status'],'processed','the event ends processed');
same(gm_count("SELECT COUNT(*) FROM settings WHERE skey='gm-handled-".$recorded['event_id']."'"),1,'the handler ran once');
same(gm_count("SELECT COUNT(*) FROM gamification_audit_logs WHERE subject_id=? AND action='processed'",[$recorded['event_id']]),1,'processing is audited');

$second=gamification_event_process((int)$recorded['event_id']);
same($second['ok'],false,'a processed event cannot be processed again');
same($second['reason'],'not_processable','the refusal names the reason');
same(gm_count("SELECT COUNT(*) FROM settings WHERE skey='gm-handled-".$recorded['event_id']."'"),1,'a repeated processing attempt runs no side effect');

// A type with no handler at all: the engine answers no_handler. A type the XP
// domain handles but has no active rule for answers ineligible instead, which
// is a different, equally honest answer — both are asserted below.
$noHandler=gamification_event_record(gm_event($user,['event_type'=>'community.post_hidden','source_module'=>'community','source_entity_type'=>'post','source_entity_id'=>5,'source_event_id'=>'post:hidden:5','payload'=>['post_id'=>5]]));
$skipped=gamification_event_process((int)$noHandler['event_id']);
same($skipped['reason'],'skipped','an event with no handler is skipped');
$skippedRow=gamification_event_by_id((int)$noHandler['event_id']);
same($skippedRow['failure_category'],'no_handler','the skip names its reason');
same($skippedRow['status'],'skipped','a skipped event is terminal');
$handled=gamification_event_record(gm_event($user,['event_type'=>'community.post_published','source_module'=>'community','source_entity_type'=>'post','source_entity_id'=>6,'source_event_id'=>'post:6','payload'=>['post_id'=>6]]));
$ineligible=gamification_event_process((int)$handled['event_id']);
same($ineligible['reason'],'skipped','an event with a handler but no active rule is skipped');
same(gamification_event_by_id((int)$handled['event_id'])['failure_category'],'ineligible','the skip says the rule, not the handler, is why');

gamification_handler_register('darycheh.completed',static function (array $event): array { throw new RuntimeException('boom'); });
$failing=gamification_event_record(gm_event($user,['event_type'=>'darycheh.completed','source_module'=>'darycheh','source_entity_type'=>'attempt','source_entity_id'=>9,'source_event_id'=>'attempt:9','payload'=>['attempt_id'=>9,'scenario_key'=>'s1','independent'=>true]]));
$failed=gamification_event_process((int)$failing['event_id']);
same($failed['ok'],false,'a throwing handler fails the event');
$failedRow=gamification_event_by_id((int)$failing['event_id']);
same($failedRow['status'],'failed','a terminal failure ends failed');
same($failedRow['failure_category'],'handler_terminal','the failure is classified as terminal');
truthy(str_contains((string)$failedRow['last_error'],'boom'),'the failure keeps a diagnosable message');

gamification_handler_register('project.completed',static function (array $event): array { throw new GamificationEventRetryable('later'); });
$retryable=gamification_event_record(gm_event($user,['event_type'=>'project.completed','source_module'=>'project','source_entity_type'=>'project','source_entity_id'=>3,'source_event_id'=>'project:3','payload'=>['project_id'=>3,'run_id'=>7,'xp'=>60]]));
$retryableId=(int)$retryable['event_id'];
for ($attempt=1; $attempt<GAMIFICATION_MAX_ATTEMPTS; $attempt++) {
    gamification_event_process($retryableId);
    $current=gamification_event_by_id($retryableId);
    same($current['status'],'pending','a retryable failure returns the event to pending (attempt '.$attempt.')');
    same($current['failure_category'],'handler_retryable','the retryable failure is classified (attempt '.$attempt.')');
    truthy($current['available_at']>gmdate('Y-m-d H:i:s'),'the retry is scheduled in the future (attempt '.$attempt.')');
    // A scheduled retry is not eligible before its time; the test advances the
    // clock by making the event available again, exactly as waiting would.
    q("UPDATE gamification_events SET available_at=? WHERE id=?",[gmdate('Y-m-d H:i:s'),$retryableId]);
}
$early=gamification_event_record(gm_event($user,['event_type'=>'project.completed','source_module'=>'project','source_entity_type'=>'project','source_entity_id'=>3,'source_event_id'=>'project:3','payload'=>['project_id'=>3,'run_id'=>7,'xp'=>60],'idempotency_key'=>'project:3:again']));
same($early['duplicate'],true,'re-recording a fact whose retry is pending is still a duplicate');

q("UPDATE gamification_events SET available_at=? WHERE id=?",[gmdate('Y-m-d H:i:s'),$retryableId]);
gamification_event_process($retryableId);
$spent=gamification_event_by_id($retryableId);
same($spent['status'],'failed','the attempt budget ends in a terminal failure');
same($spent['failure_category'],'max_attempts','the terminal reason is the spent budget');
same($spent['attempts'],GAMIFICATION_MAX_ATTEMPTS,'the attempt count stops at the budget');

$retried=gamification_event_retry($retryableId,$admin);
same($retried['ok'],true,'an administrator retries a failed event');
same($retried['status'],'pending','a retried event returns to pending');
same(gamification_event_by_id($retryableId)['attempts'],0,'a retry restores the attempt budget');
same(gm_count("SELECT COUNT(*) FROM gamification_audit_logs WHERE subject_id=? AND action='retried' AND actor_type='admin' AND actor_id=?",[$retryableId,$admin]),1,'the retry records who asked');

// A scheduled event is not claimable before it is due.
$future=gamification_event_record(gm_event($user,['event_type'=>'learning.quiz_passed','source_module'=>'quiz','source_entity_type'=>'attempt','source_entity_id'=>44,'source_event_id'=>'attempt:44','payload'=>['lesson_id'=>88,'attempt_id'=>44,'score_percent'=>90,'attempt_no'=>1]]));
q("UPDATE gamification_events SET available_at=? WHERE id=?",[gmdate('Y-m-d H:i:s',time()+3600),(int)$future['event_id']]);
$notDue=gamification_event_process((int)$future['event_id']);
same($notDue['ok'],false,'an event scheduled for later is not processed early');
same($notDue['reason'],'not_due','the refusal names the schedule');

echo "D. transaction safety\n";
gamification_handler_register('learning.course_completed',static function (array $event): array {
    q("INSERT INTO settings(skey,svalue) VALUES ('gm-partial-".$event['id']."','1')");
    throw new RuntimeException('after the write');
});
$partial=gamification_event_record(gm_event($user,['event_type'=>'learning.course_completed','source_module'=>'course','source_entity_type'=>'course','source_entity_id'=>4,'source_event_id'=>'course:4:user:'.$user,'payload'=>['course_id'=>4]]));
gamification_event_process((int)$partial['event_id']);
same(gm_count("SELECT COUNT(*) FROM settings WHERE skey='gm-partial-".$partial['event_id']."'"),0,'a failed handler leaves no partial side effect');
same(gamification_event_by_id((int)$partial['event_id'])['status'],'failed','the failure is still recorded after the rollback');
same(gm_count("SELECT COUNT(*) FROM gamification_events WHERE source_event_id=?",['course:4:user:'.$user]),1,'the event row itself survives the handler rollback');

echo "E. security\n";
throws(fn()=>gamification_event_retry($retryableId,0),'a retry without an administrator is refused');
throws(fn()=>gamification_event_retry($retryableId,999999),'a retry with an unknown administrator is refused');
$disabled=gm_admin('disabled-gm','09120000010','disabled');
throws(fn()=>gamification_event_retry((int)$failing['event_id'],$disabled),'a retry with a disabled administrator is refused');
throws(fn()=>gamification_event_retry((int)$recorded['event_id'],$admin),'a retry of an event that did not fail is refused');
throws(fn()=>gamification_events_inspect(['status'=>'nonsense']),'an unknown status filter is refused');
throws(fn()=>gamification_handler_register('learning.made_up',static fn(): array=>[]),'a handler cannot be registered for an undeclared type');

$router=(string)file_get_contents(ROOT.'/src/router.php');
$app=(string)file_get_contents(ROOT.'/src/app.php');
same(preg_match('~[\'"]gamification/(events|retry|diagnostics)~',$router.$app),0,'the event engine exposes no HTTP route');

echo "F. concurrency\n";
// Four processes register the same logical event at the same time against the
// same database. Exactly one may win; the others must be told it is a duplicate.
$workerPath=$work.'/gm-race-worker.php';
file_put_contents($workerPath,<<<'PHP'
<?php
define('ROOT',getenv('APP_ROOT'));
putenv('DB_DSN=sqlite:'.getenv('GMEV_DB'));
require ROOT.'/src/app.php';
db()->exec('PRAGMA busy_timeout=20000');
$result=gamification_event_record([
    'event_type'=>'learning.lesson_completed',
    'user_id'=>(int)getenv('GMEV_USER'),
    'source_module'=>'learning',
    'source_entity_type'=>'lesson',
    'source_entity_id'=>500,
    'source_event_id'=>'lesson:500:user:'.getenv('GMEV_USER'),
    'payload'=>['course_id'=>12,'lesson_id'=>500,'quiz_score'=>80],
]);
echo json_encode(['ok'=>$result['ok'],'duplicate'=>$result['duplicate'] ?? null]);
PHP);
$env=array_merge(getenv(),['APP_ROOT'=>ROOT,'GMEV_DB'=>$dbPath,'GMEV_USER'=>(string)$otherUser]);
$processes=[];
$errors=[];
for ($i=0; $i<4; $i++) {
    $processes[]=proc_open([PHP_BINARY,$workerPath], [1=>['pipe','w'],2=>['pipe','w']], $pipes[$i], null, $env);
}
$outputs=[];
foreach ($processes as $index=>$process) {
    $outputs[]=stream_get_contents($pipes[$index][1]);
    $errors[]=stream_get_contents($pipes[$index][2]);
    fclose($pipes[$index][1]);
    fclose($pipes[$index][2]);
    proc_close($process);
}
$winners=0;
$duplicates=0;
foreach ($outputs as $output) {
    $decoded=json_decode(trim($output),true);
    if (!is_array($decoded) || ($decoded['ok'] ?? false)!==true) bad('a concurrent registration failed: '.trim($output).' '.trim(implode(' ',$errors)));
    if ($decoded['duplicate']===true) $duplicates++; else $winners++;
}
same(gm_count("SELECT COUNT(*) FROM gamification_events WHERE source_event_id=?",['lesson:500:user:'.$otherUser]),1,'four concurrent registrations write one row');
same($winners,1,'exactly one concurrent registration wins');
same($duplicates,3,'the other three are reported as duplicates');

echo "G. audit and diagnostics\n";
$trail=gamification_event_audit_trail((int)$recorded['event_id']);
$actions=array_column($trail,'action');
truthy(in_array('accepted',$actions,true) && in_array('processed',$actions,true),'the trail records acceptance and processing');
$counts=gamification_event_status_counts();
same(array_keys($counts),GAMIFICATION_EVENT_STATUSES,'the status counts name the whole lifecycle');
truthy($counts['processed']>=1,'the summary counts a processed event');
$inspected=gamification_events_inspect(['status'=>'failed','limit'=>10]);
truthy(count($inspected)>=1,'the diagnostics list filters by status');
truthy(!array_key_exists('payload_json',(array)$inspected[0]),'the diagnostics list does not carry the payload');
truthy(count(gamification_event_types())>=19,'the catalogue declares the types the existing modules can produce');

echo "H. integration surface\n";
// dispatch() is the entry point a producing module will use: it records and
// processes in one call, and a duplicate never reaches the handler.
$dispatched=gamification_event_dispatch(gm_event($user,['event_type'=>'learning.lesson_started','source_module'=>'learning','source_entity_type'=>'lesson','source_entity_id'=>300,'source_event_id'=>'lesson:300:user:'.$user,'payload'=>['course_id'=>12,'lesson_id'=>300]]));
same($dispatched['ok'],true,'dispatch records the event');
same($dispatched['processing']['reason'],'skipped','dispatch processes what it recorded');
$dispatchDuplicate=gamification_event_dispatch(gm_event($user,['event_type'=>'learning.lesson_started','source_module'=>'learning','source_entity_type'=>'lesson','source_entity_id'=>300,'source_event_id'=>'lesson:300:user:'.$user,'payload'=>['course_id'=>12,'lesson_id'=>300]]));
same($dispatchDuplicate['duplicate'],true,'dispatch reports a duplicate');
same(array_key_exists('processing',$dispatchDuplicate),false,'a duplicate is never processed');

db()->beginTransaction();
throws(fn()=>gamification_event_dispatch(gm_event($user,['source_event_id'=>'inside:tx'])),'dispatch refuses to run inside a caller transaction');
db()->rollBack();

// An event abandoned by a dead process is returned to the queue.
$abandoned=gamification_event_record(gm_event($user,['event_type'=>'learning.lesson_reopened','source_module'=>'learning','source_entity_type'=>'lesson','source_entity_id'=>301,'source_event_id'=>'lesson:301:user:'.$user,'payload'=>['course_id'=>12,'lesson_id'=>301]]));
q("UPDATE gamification_events SET status='processing',locked_at=?,locked_by='dead' WHERE id=?",[gmdate('Y-m-d H:i:s',time()-3600),(int)$abandoned['event_id']]);
same(gamification_events_recover_stale(300),1,'an abandoned lock is recovered');
same(gamification_event_by_id((int)$abandoned['event_id'])['status'],'pending','a recovered event returns to pending');
same(gm_count("SELECT COUNT(*) FROM gamification_audit_logs WHERE subject_id=? AND action='recovered'",[$abandoned['event_id']]),1,'the recovery is audited');
same(gamification_events_recover_stale(300),0,'a second recovery finds nothing');

// The pending scan processes what is eligible and leaves the rest.
$pending=gamification_events_process_pending(50);
truthy(count($pending)>=1,'the pending scan processes eligible events');
same(gamification_event_by_id((int)$abandoned['event_id'])['status'],'skipped','a processed pending event is no longer pending');

echo "I. concurrent processing\n";
// Four processes claim the same pending event at the same instant. The claim
// is a conditional UPDATE, so exactly one may run the handler; the handler
// appends one activity row per run, which is what makes "how many times did it
// actually run" measurable rather than inferred.
$raceEvent=gamification_event_record(gm_event($otherUser,['event_type'=>'learning.course_completed','source_module'=>'course','source_entity_type'=>'course','source_entity_id'=>900,'source_event_id'=>'course:900:user:'.$otherUser,'payload'=>['course_id'=>900]]));
$processPath=$work.'/gm-process-worker.php';
file_put_contents($processPath,<<<'PHP'
<?php
define('ROOT',getenv('APP_ROOT'));
putenv('DB_DSN=sqlite:'.getenv('GMEV_DB'));
require ROOT.'/src/app.php';
db()->exec('PRAGMA busy_timeout=20000');
gamification_handler_register('learning.course_completed',static function (array $event): array {
    q('INSERT INTO activities(user_id,event_name,metadata) VALUES (?,?,?)',[(int)$event['user_id'],'gm_race_process',json_encode(['pid'=>getmypid()])]);
    return [];
});
$result=gamification_event_process((int)getenv('GMEV_EVENT'));
echo json_encode(['ok'=>$result['ok'],'reason'=>$result['reason'],'status'=>$result['status']]);
PHP);
$env=array_merge(getenv(),['APP_ROOT'=>ROOT,'GMEV_DB'=>$dbPath,'GMEV_EVENT'=>(string)$raceEvent['event_id']]);
$handles=[];
$pipes=[];
for ($i=0; $i<4; $i++) $handles[]=proc_open([PHP_BINARY,$processPath], [1=>['pipe','w'],2=>['pipe','w']], $pipes[$i], null, $env);
$answers=[];
foreach ($handles as $index=>$handle) {
    $answers[]=trim(stream_get_contents($pipes[$index][1]));
    $errors[]=trim(stream_get_contents($pipes[$index][2]));
    fclose($pipes[$index][1]);
    fclose($pipes[$index][2]);
    proc_close($handle);
}
$processedBy=0;
$refusedBy=0;
foreach ($answers as $answer) {
    $decoded=json_decode($answer,true);
    if (!is_array($decoded)) bad('a concurrent processing attempt returned nothing usable: '.$answer.' '.implode(' ',$errors));
    if ($decoded['ok']===true) $processedBy++; else $refusedBy++;
}
same($processedBy,1,'exactly one concurrent processing attempt wins');
same($refusedBy,3,'the other three are refused');
same(gm_count("SELECT COUNT(*) FROM activities WHERE event_name='gm_race_process'"),1,'the handler ran exactly once');
same(gamification_event_by_id((int)$raceEvent['event_id'])['status'],'processed','the event ends processed once');

echo "\nALL GAMIFICATION EVENT TESTS PASSED\n";
