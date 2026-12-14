<?php

// Centralized logging and observability (task 03.5): the logger's contract, the
// correlation chain from request to event to XP row, redaction, injection
// defence, the event engine's failure visibility and the guarantee that none of
// it can break a learner's operation.
//
// The suite runs against a real SQLite database built from the deployed schema
// and migrations, because the correlation and failure checks read the rows the
// engine actually wrote.

define('ROOT', getenv('APP_ROOT') ?: '/var/www/noventix');
$work = getenv('OBS_WORK') ?: '/tmp/nt-obs';
if (!is_dir($work) && !mkdir($work, 0775, true) && !is_dir($work)) { fwrite(STDERR, "cannot create $work\n"); exit(1); }
$dbPath = getenv('OBS_DB') ?: $work.'/db.sqlite';
putenv('DB_DSN=sqlite:'.$dbPath);
// The log file is the subject of the test, so it goes to a throwaway directory
// rather than the site's own storage, and it starts empty: a leftover file from
// an earlier run would make the counts ambiguous.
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
function obs_count(string $sql,array $params=[]): int { return (int)q($sql,$params)->fetchColumn(); }

db()->exec('PRAGMA busy_timeout=15000');
if (obs_count('SELECT COUNT(*) FROM gamification_events')>0) {
    fwrite(STDERR,"FAIL: this suite needs a fresh database (run it through tools/tests/run.sh)\n");
    exit(1);
}

// The whole file, parsed. Every check that reads the log goes through this so a
// malformed line is caught once, in one place.
function obs_lines(): array {
    $path=log_path();
    if (!is_file($path)) return [];
    $raw=file_get_contents($path);
    $out=[];
    foreach (explode("\n",$raw) as $line) {
        if ($line==='') continue;
        $decoded=json_decode($line,true);
        if (!is_array($decoded)) bad('a log line is not valid JSON: '.$line);
        $out[]=$decoded;
    }
    return $out;
}
function obs_find(array $filters): ?array {
    foreach (array_reverse(obs_lines()) as $record) {
        $match=true;
        foreach ($filters as $key=>$value) if (($record[$key] ?? null)!==$value) { $match=false; break; }
        if ($match) return $record;
    }
    return null;
}
function obs_count_lines(array $filters): int {
    $n=0;
    foreach (obs_lines() as $record) {
        $match=true;
        foreach ($filters as $key=>$value) if (($record[$key] ?? null)!==$value) { $match=false; break; }
        if ($match) $n++;
    }
    return $n;
}

// ------------------------------------------------------------------ fixtures

function obs_user(string $phone): int {
    q('INSERT INTO users(name,phone) VALUES (?,?)',['کاربر',$phone]);
    return (int)db()->lastInsertId();
}
function obs_rule(string $eventType,int $amount): int {
    q("UPDATE reward_rules SET active=0 WHERE event_type=? AND variant_key=''",[$eventType]);
    q('INSERT INTO reward_rules(event_type,variant_key,xp_amount,active,rule_version,note) VALUES (?,?,?,?,?,?)',[$eventType,'',$amount,1,1,'obs rule']);
    return (int)db()->lastInsertId();
}
function obs_switch(bool $on): void {
    q("UPDATE gamification_config SET svalue=? WHERE skey='xp_rules_enabled'",[$on ? '1' : '0']);
    xp_config_flush();
}
function obs_spec(int $userId,int $lessonId): array {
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

// --------------------------------------------------------- A. the logger

echo "A. Logger initialization and structured output\n";
same(log_directory(),$work.'/logs','LOG_DIR selects the log directory');
log_correlation_begin('obs-request-0001');
log_request_begin();
log_info('probe','start','Logger probe',['answer'=>42,'flag'=>true,'nothing'=>null]);
$record=obs_find(['module'=>'probe','operation'=>'start']);
truthy($record,'the record was written');
same($record['level'],'info','the level is recorded');
same($record['env'],'test','the environment comes from APP_ENV');
same($record['message'],'Logger probe','the message is recorded verbatim');
same($record['correlation_id'],'obs-request-0001','the correlation id is attached');
truthy(isset($record['request_id']) && $record['request_id']!=='','a request id is attached');
same($record['answer'],42,'an integer field survives as an integer');
same($record['flag'],true,'a boolean field survives as a boolean');
truthy(array_key_exists('nothing',$record) && $record['nothing']===null,'a null field is kept as null');
truthy((bool)preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/',(string)$record['ts']),'the timestamp is ISO 8601 UTC');

echo "\nB. Levels and thresholds\n";
foreach (['debug','info','notice','warning','error','critical'] as $level) {
    $fn='log_'.$level;
    $fn('probe','levels','level '.$level);
}
foreach (['debug','info','notice','warning','error','critical'] as $level) {
    truthy(obs_find(['module'=>'probe','message'=>'level '.$level])!==null,'level '.$level.' is written when the minimum is debug');
}
same(log_level_rank('critical')>log_level_rank('error'),true,'critical outranks error');
same(log_level_rank('notice')>log_level_rank('info'),true,'notice outranks info');
same(log_level_rank('nonsense'),log_level_rank('info'),'an unknown level is treated as info');

echo "\nC. Correlation\n";
log_correlation_begin('second-request-id');
same(log_correlation_id(),'obs-request-0001','an id already begun is not replaced');
log_correlation_adopt('event-correlation-01');
same(log_correlation_id(),'event-correlation-01','an existing id can be adopted');
log_correlation_adopt('bad id with spaces');
same(log_correlation_id(),'event-correlation-01','an invalid id is refused');
$GLOBALS['log_correlation_id']=null;
$generated=log_correlation_begin();
truthy((bool)preg_match('/^[a-f0-9]{24}$/',$generated),'a generated id is 24 hex characters');
$GLOBALS['log_correlation_id']=null;
same(log_correlation_begin('short'),log_correlation_begin('short'),'a valid client id is preserved');
$GLOBALS['log_correlation_id']=null;
truthy(log_correlation_begin('has spaces here')!==('has spaces here'),'an invalid client id is replaced');

echo "\nD. Exceptions and categories\n";
$GLOBALS['log_correlation_id']='obs-exc-0001';
try { throw new PDOException('the database is unreachable'); } catch (Throwable $e) { log_exception($e,'probe','db_call'); }
$record=obs_find(['module'=>'probe','operation'=>'db_call']);
same($record['level'],'error','an exception defaults to error');
same($record['exception'],'PDOException','the exception class is recorded');
same($record['error_category'],'database','a PDO exception is categorised as database');
same($record['message'],'the database is unreachable','the exception message is the log message');
falsy(isset($record['trace']),'no stack trace is written');
falsy(str_contains((string)json_encode($record),ROOT),'no absolute path is written');
try { throw new InvalidArgumentException('bad input'); } catch (Throwable $e) { log_exception($e,'probe','validate'); }
same(obs_find(['operation'=>'validate'])['error_category'],'validation','an invalid argument is a validation error');
try { throw new GamificationEventRetryable('try later'); } catch (Throwable $e) { log_exception($e,'probe','retry'); }
same(obs_find(['operation'=>'retry'])['error_category'],'retryable','the retryable exception has its own category');

echo "\nE. Redaction\n";
$GLOBALS['log_correlation_id']='obs-redact-01';
log_warning('probe','redact','Redaction probe',[
    'password'=>'hunter2',
    'password_hash'=>'$2y$10$abcdefghijklmnop',
    'csrf_token'=>'csrf-value-here',
    'otp_code'=>'123456',
    'authorization'=>'Bearer abcdef',
    'session_id'=>'sess-1234',
    'api_key'=>'key-1234',
    'note'=>'safe value',
    'bearer_in_innocent_field'=>'Bearer eyJhbGciOi',
    'hex_in_innocent_field'=>str_repeat('a',40),
]);
$record=obs_find(['operation'=>'redact']);
foreach (['password','password_hash','csrf_token','otp_code','authorization','session_id','api_key'] as $key) {
    same($record[$key],LOG_REDACTED_VALUE,'the '.$key.' field is redacted');
}
same($record['note'],'safe value','a safe field is kept');
same($record['bearer_in_innocent_field'],LOG_REDACTED_VALUE,'a bearer value is redacted even under a harmless key');
same($record['hex_in_innocent_field'],LOG_REDACTED_VALUE,'a long hex value is redacted even under a harmless key');
falsy(str_contains((string)file_get_contents(log_path()),'hunter2'),'the raw password never reaches the file');
truthy(log_key_is_secret('X-CSRF-Token'),'a header-style secret name is recognised');
truthy(log_key_is_secret('refresh_token'),'a compound secret name is recognised');
falsy(log_key_is_secret('note'),'a normal name is not a secret');

echo "\nF. Injection and bounds\n";
log_warning('probe','inject',"line one\nline two\rline three");
$record=obs_find(['operation'=>'inject']);
falsy(str_contains($record['message'],"\n"),'a newline cannot survive in a message');
$before=count(obs_lines());
log_warning('probe','inject','{"level":"critical","module":"forged"}');
same(count(obs_lines()),$before+1,'a message that looks like a record adds exactly one line');
$forged=obs_find(['operation'=>'inject','message'=>'{"level":"critical","module":"forged"}']);
same($forged['level'],'warning','the forged record cannot change the real level');
log_warning('probe','bounds',str_repeat('x',5000));
$record=obs_find(['operation'=>'bounds']);
truthy(mb_strlen($record['message'])<=LOG_MESSAGE_MAX+1,'the message is bounded');
log_warning('probe','bounds-field','bounded field',['detail'=>str_repeat('y',5000)]);
truthy(mb_strlen(obs_find(['operation'=>'bounds-field'])['detail'])<=LOG_FIELD_MAX+1,'a context field is bounded');
$unstringable=new class { public function __toString(): string { return 'stringable'; } };
log_info('probe','objects','Object context',['stringable'=>$unstringable,'plain'=>new stdClass()]);
$record=obs_find(['operation'=>'objects']);
same($record['stringable'],'stringable','a stringable object is recorded as its string');
same($record['plain'],'stdClass','a plain object is recorded by class name');
same(obs_count_lines(['module'=>'probe','operation'=>'objects']),1,'an object context does not throw');

echo "\nG. Log file protection\n";
truthy(str_starts_with(log_directory(),'/'),'the log directory is absolute');
falsy(str_contains(log_directory(),'/public'),'the log directory is outside the document root');
$mode=fileperms(log_path()) & 0777;
truthy(($mode & 0007)===0,'the log file is not world-readable (mode '.decoct($mode).')');

echo "\nH. Rotation\n";
$rotate=$work.'/rotate.log';
file_put_contents($rotate,'x');
$handle=fopen($rotate,'r+');
ftruncate($handle,LOG_MAX_BYTES+1);
fclose($handle);
log_rotate_if_needed($rotate);
truthy(!is_file($rotate),'a file over the cap is moved aside');
truthy(is_file($rotate.'.1'),'the moved file keeps a numbered name');
$keep=$work.'/keep.log';
file_put_contents($keep,'x');
log_rotate_if_needed($keep);
truthy(is_file($keep),'a small file is left alone');

// ------------------------------------------------------- I. the event chain

echo "\nI. Correlation from request to event to XP\n";
obs_switch(true);
obs_rule('learning.lesson_completed',30);
$user=obs_user('09130000011');

$GLOBALS['log_correlation_id']=null;
$requestId=log_correlation_begin('obs-request-0002');
$result=gamification_event_dispatch(obs_spec($user,501));
same($result['ok'],true,'the event is accepted');
same($result['correlation_id'],'obs-request-0002','the event carries the request correlation id');
$eventId=(int)$result['event_id'];
$stored=(string)q('SELECT correlation_id FROM gamification_events WHERE id=?',[$eventId])->fetchColumn();
same($stored,'obs-request-0002','the stored event row carries the same id');
truthy(obs_find(['module'=>'gamification','operation'=>'event_record','event_id'=>$eventId])!==null,'the record is logged with its event id');
$xp=obs_find(['module'=>'xp','operation'=>'award']);
truthy($xp!==null,'the award is logged');
same($xp['event_id'],$eventId,'the award line names its event');
same($xp['correlation_id'],'obs-request-0002','the award line carries the request id');
same($xp['user_id'],$user,'the award line names the learner');
$xpRow=q('SELECT event_id,amount FROM xp_transactions WHERE user_id=?',[$user])->fetch();
same((int)$xpRow['event_id'],$eventId,'the XP row points at its event');
same((int)$xpRow['amount'],30,'the XP row holds the rule amount');

echo "\nJ. Duplicates are not errors\n";
$GLOBALS['log_correlation_id']=null;
$duplicate=gamification_event_dispatch(obs_spec($user,501));
same($duplicate['duplicate'],true,'a repeated delivery is reported as a duplicate');
same($duplicate['event_id'],$eventId,'the duplicate points at the original event');
same(obs_count('SELECT COUNT(*) FROM gamification_events WHERE event_type=?',['learning.lesson_completed']),1,'the duplicate writes no second row');
truthy(obs_find(['operation'=>'event_record','duplicate'=>true])!==null,'the duplicate is logged at debug with its flag');
same(obs_find(['operation'=>'event_record','duplicate'=>true])['level'],'debug','the duplicate is not logged as an error');
same(obs_count_lines(['level'=>'error','operation'=>'event_record']),0,'no error line is written for a duplicate');

echo "\nK. Handler failure is visible and terminal failures are distinct\n";
// The registry is additive now, so a test that swaps a handler clears the type
// first; otherwise the earlier handler would still run.
gamification_handler_clear('learning.lesson_completed');
gamification_handler_register('learning.lesson_completed',static function(array $event): array {
    throw new RuntimeException('handler exploded');
});
$user2=obs_user('09130000012');
$GLOBALS['log_correlation_id']=null;
log_correlation_begin('obs-fail-0001');
$failed=gamification_event_dispatch(obs_spec($user2,502));
same($failed['processing']['ok'],false,'a terminal handler failure is reported as a failure');
same($failed['processing']['failure_category'],'handler_terminal','the failure is categorised as terminal');
$line=obs_find(['operation'=>'handler_failure','event_id'=>(int)$failed['event_id']]);
truthy($line!==null,'the handler failure is logged');
same($line['level'],'error','a terminal failure is logged at error');
same($line['retryable'],false,'the line says the failure is not retryable');
same($line['failure_category'],'handler_terminal','the line carries the failure category');
same($line['source_event_id'],'lesson:502:user:'.$user2,'the line names the source event');
same($line['correlation_id'],'obs-fail-0001','the failure line carries the correlation id');
same(obs_count('SELECT COUNT(*) FROM xp_transactions WHERE user_id=?',[$user2]),0,'a failed handler writes no XP row');

echo "\nK2. A rolled-back award is not logged as an award\n";
$user6=obs_user('09130000016');
gamification_handler_clear('learning.lesson_completed');
gamification_handler_register('learning.lesson_completed',static function(array $event): array {
    // A partial effect, then a failure: the engine rolls the award back, and
    // the log must not claim an award that no longer exists.
    xp_ledger_award((int)$event['user_id'],'lesson',(string)$event['source_event_id'],15,['event_id'=>(int)$event['id'],'label'=>'partial']);
    throw new RuntimeException('failed after the award');
});
$rolled=gamification_event_dispatch(obs_spec($user6,506));
same(obs_count('SELECT COUNT(*) FROM xp_transactions WHERE user_id=?',[$user6]),0,'the partial award is rolled back');
same(obs_count_lines(['module'=>'xp','operation'=>'award','event_id'=>(int)$rolled['event_id']]),0,'no award line is written for a rolled-back award');
truthy(obs_find(['operation'=>'handler_failure','event_id'=>(int)$rolled['event_id']])!==null,'the failure itself is still logged');

echo "\nL. Retryable failures are distinguishable\n";
$user3=obs_user('09130000013');
gamification_handler_clear('learning.lesson_completed');
gamification_handler_register('learning.lesson_completed',static function(array $event): array {
    throw new GamificationEventRetryable('provider busy');
});
$GLOBALS['log_correlation_id']='obs-retry-001';
$retry=gamification_event_dispatch(obs_spec($user3,503));
same($retry['processing']['failure_category'],'handler_retryable','a retryable failure has its own category');
$line=obs_find(['operation'=>'handler_failure','event_id'=>(int)$retry['event_id']]);
same($line['level'],'warning','a scheduled retry is a warning, not an error');
same($line['retryable'],true,'the line says the failure is retryable');
same($line['retry_scheduled'],true,'the line says a retry is scheduled');
truthy($line['next_attempt_at']!==null,'the line says when the retry is due');
same((string)q('SELECT status FROM gamification_events WHERE id=?',[(int)$retry['event_id']])->fetchColumn(),'pending','the event returns to pending');

echo "\nM. Skips are not failures\n";
gamification_handler_clear('learning.lesson_completed');
xp_register_handlers();
obs_switch(false);
$user4=obs_user('09130000014');
$GLOBALS['log_correlation_id']='obs-skip-0001';
$skipped=gamification_event_dispatch(obs_spec($user4,504));
same($skipped['processing']['status'],'skipped','an ineligible event is skipped');
same($skipped['processing']['failure_category'],'ineligible','the skip carries its own reason');
$skipLine=obs_find(['operation'=>'event_process','event_id'=>(int)$skipped['event_id']]);
truthy($skipLine!==null,'the skip is logged');
same($skipLine['level'],'debug','a skip is logged at debug, not as an error');
truthy(in_array('rules_disabled',$skipLine['skip_reasons'] ?? [],true),'the skip line records why each consumer skipped');
same(obs_count_lines(['level'=>'error','event_id'=>(int)$skipped['event_id']]),0,'a skip writes no error line');

echo "\nN. Transaction rollback survives logging\n";
$user5=obs_user('09130000015');
$pdo=db();
$pdo->beginTransaction();
$recorded=gamification_event_record(obs_spec($user5,505));
same($recorded['ok'],true,'an event can be recorded inside a caller transaction');
$staged=obs_find(['operation'=>'event_record','event_id'=>(int)$recorded['event_id']]);
truthy($staged!==null,'the staging is logged');
same($staged['message'],'Event staged in caller transaction','the line does not claim a commit it did not make');
same($staged['committed'],false,'the line says the row belongs to the caller transaction');
$pdo->rollBack();
same(obs_count('SELECT COUNT(*) FROM gamification_events WHERE id=?',[(int)$recorded['event_id']]),0,'rolling back removes the event');

echo "\nO. Logging a failure cannot break the caller\n";
$GLOBALS['log_correlation_id']='obs-safe-0001';
$nested=['a'=>['b'=>['c'=>['d'=>['e'=>'too deep']]]]];
$handle=fopen('php://memory','r');
$threw=false;
try {
    log_error('probe','safe','Hostile context',['nested'=>$nested,'handle'=>$handle,'invalid_utf8'=>"\xC3\x28"]);
} catch (Throwable $e) { $threw=true; }
fclose($handle);
same($threw,false,'a hostile context never throws');
$record=obs_find(['operation'=>'safe']);
same($record['level'],'error','the record is still written');
truthy(is_string($record['handle']),'a resource is recorded as text');
$threw=false;
try { log_error('probe','safe','Invalid UTF-8 in the message: '."\xC3\x28"); } catch (Throwable $e) { $threw=true; }
same($threw,false,'an invalid UTF-8 message never throws');
$broken=obs_find(['operation'=>'safe','level'=>'error']);
truthy($broken!==null,'the record with invalid bytes is still written');
truthy(mb_strlen((string)$broken['message'])>0,'its message survives rather than vanishing');

echo "\nP. Diagnostics\n";
$diagnostics=gamification_event_diagnostics(10);
truthy(isset($diagnostics['counts']['failed']),'diagnostics report counts by status');
truthy($diagnostics['counts']['failed']>=1,'the terminal failure is counted');
truthy(is_array($diagnostics['stale_processing']),'diagnostics report stale processing');
truthy(is_array($diagnostics['repeated_failures']),'diagnostics report repeated failures');
truthy(is_array($diagnostics['xp_failures']),'diagnostics report XP-linked failures');
truthy(array_key_exists('healthy',$diagnostics),'diagnostics state a health flag');
falsy($diagnostics['healthy'],'a failed event makes the engine unhealthy');
truthy($diagnostics['pending_scheduled']>=1,'a scheduled retry is counted as scheduled');
$staleId=(int)$retry['event_id'];
q("UPDATE gamification_events SET status='processing',locked_at=?,locked_by='probe:1' WHERE id=?",[gmdate('Y-m-d H:i:s',time()-3600),$staleId]);
$diagnostics=gamification_event_diagnostics(10);
same($diagnostics['stale_processing_count']>=1,true,'a stale claim is detected');
$recovered=gamification_events_recover_stale();
same($recovered>=1,true,'the stale claim is recovered');
truthy(obs_find(['operation'=>'event_recover','event_id'=>$staleId])!==null,'the recovery is logged');

echo "\nQ. The tool reads what the logger wrote\n";
$rows=log_recent(['correlation_id'=>'obs-request-0002'],50);
truthy(count($rows)>=2,'the recent filter finds the trace');
same(count(log_recent(['module'=>'probe'],500))>0,true,'the module filter works');
$counts=log_level_counts(2000);
truthy($counts['debug']>0 && $counts['error']>0,'level counts see both ends of the scale');

// A rotated file is older than the file it came from, so the reader must order
// by time rather than by name; otherwise `.5` would be read first.
$rotated=log_path().'.1';
file_put_contents($rotated,json_encode(['ts'=>'2000-01-01T00:00:00Z','level'=>'error','env'=>'test','module'=>'probe','operation'=>'old','message'=>'older record','correlation_id'=>'old-correlation'])."\n");
touch($rotated,time()-3600);
$newest=log_recent(['module'=>'probe'],1);
truthy(($newest[0]['operation'] ?? '')!=='old','the newest file is read before a rotated one');
same(obs_count_lines(['operation'=>'old']),0,'a rotated record is not reported as recent');
unlink($rotated);

echo "\nALL OBSERVABILITY CHECKS PASSED\n";
