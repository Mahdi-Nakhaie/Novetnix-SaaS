<?php
declare(strict_types=1);

/* The processing side of the gamification event engine.

   Registration and processing are deliberately separate calls, because a
   module must be able to record a fact without waiting for whatever will later
   consume it, and because a handler that fails must not roll back the domain
   write that produced the event.

   A handler is registered against a declared event type and is the only place
   where a future module attaches behaviour. Task 02 ships no business handler:
   the pipe is built, and a known event with no handler is marked `skipped`
   with the reason `no_handler` rather than being silently ignored or pretended
   to have been processed.

   There is no queue and no scheduler in this application, so nothing here runs
   on its own. Processing happens in the request that recorded the event, or in
   the operator CLI (tools/gamification_events.php). Both paths call the same
   functions and both are idempotent. */

/* A handler reports a failure it knows will succeed on a later attempt by
   throwing this; any other throwable is treated as terminal. */
final class GamificationEventRetryable extends RuntimeException {}

const GAMIFICATION_MAX_ATTEMPTS = 5;
/* A claim older than this is treated as abandoned by a crashed process and may
   be reclaimed. It is a recovery bound, not a timeout for a slow handler. */
const GAMIFICATION_STALE_LOCK_SECONDS = 300;

/* ---------------------------------------------------------------- registry */

/* The registry is process-local by design: a handler is code, and code is
   registered by the file that owns it during bootstrap. Nothing is loaded from
   a string supplied by a request, so an untrusted payload can never name the
   function that runs. A type that is not in the declared catalogue cannot be
   registered at all. */
function gamification_handler_register(string $eventType,callable $handler): void {
    if (gamification_event_definition($eventType)===null) throw new InvalidArgumentException('Cannot register a handler for an undeclared event type.');
    $GLOBALS['gamification_event_handlers'][$eventType]=$handler;
}

function gamification_handler_for(string $eventType): ?callable {
    return $GLOBALS['gamification_event_handlers'][$eventType] ?? null;
}

function gamification_handler_types(): array {
    $types=array_keys($GLOBALS['gamification_event_handlers'] ?? []);
    sort($types);
    return $types;
}

/* ------------------------------------------------------------------ record */

/* Record and process in one call, for a caller that is not inside its own
   transaction. A caller that is inside one records the event in that
   transaction and calls gamification_event_process() after committing, so the
   handler never runs against a fact that has not been committed. */
function gamification_event_dispatch(array $spec): array {
    if (db()->inTransaction()) throw new LogicException('Dispatch requires a committed domain write; use record() inside a transaction.');
    $recorded=gamification_event_record($spec);
    if (!$recorded['ok'] || $recorded['duplicate'] || $recorded['event_id']===null) return $recorded;
    $processed=gamification_event_process((int)$recorded['event_id']);
    return array_merge($recorded,['processing'=>$processed]);
}

/* ---------------------------------------------------------------- processing */

/* Claims one event and runs its handler inside a single transaction.

   The claim is a conditional UPDATE, which is what makes concurrent processing
   impossible: the second caller finds status<>'pending' and is told so instead
   of running the handler again. The transaction covers the claim, the handler
   and the terminal status, so a handler that fails leaves no partial side
   effect and the event is never marked processed before its work committed. */
function gamification_event_process(int $eventId,string $actorType='system',?int $actorId=null): array {
    $pdo=db();
    if ($pdo->inTransaction()) throw new LogicException('Processing owns its transaction; call it after the caller commits.');
    $event=gamification_event_by_id($eventId);
    if ($event===null) return gamification_processing_result(false,'unknown_event','این رویداد وجود ندارد.',null);

    $pdo->beginTransaction();
    try {
        $claimed=q("UPDATE gamification_events SET status='processing',attempts=attempts+1,locked_at=?,locked_by=? WHERE id=? AND status='pending' AND attempts<? AND available_at<=?",[
            gamification_event_now(),
            gamification_process_owner(),
            $eventId,
            GAMIFICATION_MAX_ATTEMPTS,
            gamification_event_now(),
        ])->rowCount()===1;
        if (!$claimed) {
            $pdo->rollBack();
            $current=gamification_event_by_id($eventId);
            return gamification_processing_result(false,gamification_processing_refusal($current),'این رویداد در وضعیت قابل پردازش نیست.',$current);
        }
        $event=gamification_event_by_id($eventId) ?? $event;
        $handler=gamification_handler_for((string)$event['event_type']);
        if ($handler===null) {
            gamification_event_finish($eventId,'skipped','no_handler',null);
            gamification_event_audit_processed($event,'skipped','success','no_handler',$actorType,$actorId);
            $pdo->commit();
            return gamification_processing_result(true,'skipped','هیچ پردازنده‌ای برای این نوع رویداد ثبت نشده است.',gamification_event_by_id($eventId));
        }
        $outcome=$handler($event);
        $skipReason=is_array($outcome) && isset($outcome['skip']) ? (string)$outcome['skip'] : null;
        if ($skipReason!==null) {
            gamification_event_finish($eventId,'skipped','ineligible',null);
            gamification_event_audit_processed($event,'skipped','success','ineligible',$actorType,$actorId);
            $pdo->commit();
            return gamification_processing_result(true,'skipped','این رویداد برای پردازش واجد شرایط نیست.',gamification_event_by_id($eventId));
        }
        gamification_event_finish($eventId,'processed',null,null);
        gamification_event_audit_processed($event,'processed','success',null,$actorType,$actorId);
        $pdo->commit();
        return gamification_processing_result(true,'processed','رویداد پردازش شد.',gamification_event_by_id($eventId));
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        $retryable=$error instanceof GamificationEventRetryable;
        return gamification_event_record_failure($eventId,$retryable,$error,$actorType,$actorId);
    }
}

/* Why a claim was refused. The reason is what an operator needs: "not yet due"
   is a healthy state, "already handled" is a duplicate, and "attempts spent"
   is the one that asks for a decision. */
function gamification_processing_refusal(?array $event): string {
    if ($event===null) return 'unknown_event';
    if ($event['status']!=='pending') return 'not_processable';
    if ((int)$event['attempts']>=GAMIFICATION_MAX_ATTEMPTS) return 'attempts_exhausted';
    if ((string)$event['available_at']>gamification_event_now()) return 'not_due';
    return 'not_processable';
}

/* The terminal status write. `processed_at` is set for every terminal state
   because the table's CHECK requires it; a pending event has none. */
function gamification_event_finish(int $eventId,string $status,?string $failureCategory,?string $lastError): void {
    if (!in_array($status,['processed','skipped','failed'],true)) throw new InvalidArgumentException('Unknown terminal event status.');
    q('UPDATE gamification_events SET status=?,failure_category=?,last_error=?,processed_at=?,locked_at=NULL,locked_by=NULL WHERE id=?',[
        $status,
        $failureCategory,
        $lastError,
        gamification_event_now(),
        $eventId,
    ]);
}

function gamification_event_audit_processed(array $event,string $action,string $outcome,?string $failureCategory,string $actorType,?int $actorId): void {
    gamification_audit_log([
        'subject_type'=>'event','subject_id'=>(int)$event['id'],'event_key'=>(string)$event['event_key'],
        'action'=>$action,'outcome'=>$outcome,
        'actor_type'=>$actorType,'actor_id'=>$actorId,
        'correlation_id'=>(string)$event['correlation_id'],
        'failure_category'=>$failureCategory,
        'detail_json'=>['event_type'=>(string)$event['event_type'],'source_module'=>(string)$event['source_module'],'attempts'=>(int)$event['attempts']],
    ]);
}

/* A failed handler is recorded in its own transaction, after the processing
   transaction has rolled back. That ordering is what keeps two promises: the
   handler's partial writes are gone, and the failure itself is still visible.

   A retryable failure goes back to `pending` with a later availability time
   while attempts remain; once the budget is spent, or when the failure is
   terminal, the event becomes `failed` and only an administrator can retry it.
   Nothing retries automatically, because this application has no scheduler. */
function gamification_event_record_failure(int $eventId,bool $retryable,Throwable $error,string $actorType,?int $actorId): array {
    $pdo=db();
    $event=gamification_event_by_id($eventId);
    if ($event===null) return gamification_processing_result(false,'unknown_event','این رویداد وجود ندارد.',null);
    $attempts=(int)$event['attempts']+1;
    $message=gamification_event_error_text($error);
    $retryAgain=$retryable && $attempts<GAMIFICATION_MAX_ATTEMPTS;
    $status=$retryAgain ? 'pending' : 'failed';
    $category=$retryAgain ? 'handler_retryable' : ($retryable ? 'max_attempts' : 'handler_terminal');
    $availableAt=$retryAgain ? gmdate('Y-m-d H:i:s',time()+gamification_retry_delay($attempts)) : gamification_event_now();
    $pdo->beginTransaction();
    try {
        q('UPDATE gamification_events SET status=?,attempts=?,available_at=?,last_error=?,failure_category=?,processed_at=?,locked_at=NULL,locked_by=NULL WHERE id=?',[
            $status,
            $attempts,
            $availableAt,
            $message,
            $category,
            $retryAgain ? null : gamification_event_now(),
            $eventId,
        ]);
        gamification_audit_log([
            'subject_type'=>'event','subject_id'=>$eventId,'event_key'=>(string)$event['event_key'],
            'action'=>'failed','outcome'=>'failure',
            'actor_type'=>$actorType,'actor_id'=>$actorId,
            'correlation_id'=>(string)$event['correlation_id'],
            'failure_category'=>$category,
            'detail_json'=>['event_type'=>(string)$event['event_type'],'attempts'=>$attempts,'retryable'=>$retryable,'error'=>$message],
        ]);
        $pdo->commit();
    } catch (Throwable $writeError) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        error_log('Gamification failure record could not be written: '.get_class($writeError));
    }
    return gamification_processing_result(false,$category,'پردازش رویداد ناموفق بود.',gamification_event_by_id($eventId));
}

// Exponential backoff in seconds, capped so a retry never waits a day.
function gamification_retry_delay(int $attempts): int {
    $delay=60*(2**max(0,min(6,$attempts-1)));
    return min(3600,$delay);
}

function gamification_process_owner(): string {
    return mb_substr(php_sapi_name().':'.getmypid(),0,64);
}

function gamification_processing_result(bool $ok,string $reason,string $message,?array $event): array {
    return [
        'ok'=>$ok,
        'reason'=>$reason,
        'message'=>$message,
        'event_id'=>$event['id'] ?? null,
        'event_key'=>$event['event_key'] ?? null,
        'status'=>$event['status'] ?? null,
        'attempts'=>$event['attempts'] ?? null,
        'failure_category'=>$event['failure_category'] ?? null,
    ];
}

/* ------------------------------------------------------------------- queue */

/* Events that are eligible now. The caller decides how many to take; the
   engine never walks the table on its own. */
function gamification_events_pending(int $limit=50): array {
    $limit=max(1,min(500,$limit));
    return q("SELECT id FROM gamification_events WHERE status='pending' AND available_at<=? ORDER BY id ASC LIMIT ".$limit,[gamification_event_now()])->fetchAll(PDO::FETCH_COLUMN);
}

/* Processes what is eligible. The list is a snapshot taken before the loop, so
   a failing event cannot make the scan run forever: each id is attempted once
   per call, and a retryable failure schedules itself for later. Returns one
   result per attempted event, including the ones that failed. */
function gamification_events_process_pending(int $limit=50): array {
    $results=[];
    foreach (gamification_events_pending($limit) as $eventId) $results[]=gamification_event_process((int)$eventId);
    return $results;
}

/* ---------------------------------------------------------------- recovery */

/* An event left in `processing` by a process that died would otherwise be stuck
   forever. Only a lock older than the bound is reclaimed, so a genuinely slow
   handler is not stolen from. */
function gamification_events_recover_stale(int $olderThanSeconds=GAMIFICATION_STALE_LOCK_SECONDS): int {
    $cutoff=gmdate('Y-m-d H:i:s',time()-max(60,$olderThanSeconds));
    $stale=q("SELECT id FROM gamification_events WHERE status='processing' AND locked_at IS NOT NULL AND locked_at<?",[$cutoff])->fetchAll(PDO::FETCH_COLUMN);
    $recovered=0;
    foreach ($stale as $eventId) {
        $updated=q("UPDATE gamification_events SET status='pending',locked_at=NULL,locked_by=NULL,failure_category='stale_lock' WHERE id=? AND status='processing'",[(int)$eventId])->rowCount();
        if ($updated!==1) continue;
        $recovered++;
        gamification_audit_log([
            'subject_type'=>'event','subject_id'=>(int)$eventId,
            'action'=>'recovered','outcome'=>'success','actor_type'=>'system',
            'failure_category'=>'stale_lock',
            'detail_json'=>['cutoff'=>$cutoff],
        ]);
    }
    return $recovered;
}

/* Administrative recovery. Only an existing, active administrator account may
   retry, and the retry itself is audited, so "who re-ran this event" is always
   answerable. The attempt budget is restored deliberately: an operator who
   retries has usually fixed the cause and expects a full run. */
function gamification_event_retry(int $eventId,int $adminId): array {
    if ($adminId<=0) throw new InvalidArgumentException('Authorization is required to retry an event.');
    $admin=q("SELECT id FROM admin_accounts WHERE id=? AND status='active'",[$adminId])->fetch();
    if (!$admin) throw new InvalidArgumentException('Authorization is required to retry an event.');
    $event=gamification_event_by_id($eventId);
    if ($event===null) throw new InvalidArgumentException('این رویداد وجود ندارد.');
    if ($event['status']!=='failed') throw new InvalidArgumentException('فقط رویداد ناموفق قابل تلاش دوباره است.');
    $updated=q("UPDATE gamification_events SET status='pending',attempts=0,available_at=?,last_error=NULL,failure_category=NULL,processed_at=NULL,locked_at=NULL,locked_by=NULL WHERE id=? AND status='failed'",[
        gamification_event_now(),
        $eventId,
    ])->rowCount();
    gamification_audit_log([
        'subject_type'=>'event','subject_id'=>$eventId,'event_key'=>(string)$event['event_key'],
        // Two operators retrying at once is not an error: the first reset wins
        // and the second is recorded as a duplicate of an action already done.
        'action'=>'retried','outcome'=>$updated===1 ? 'success' : 'duplicate','actor_type'=>'admin','actor_id'=>$adminId,
        'correlation_id'=>(string)$event['correlation_id'],
        'detail_json'=>['event_type'=>(string)$event['event_type'],'previous_category'=>$event['failure_category'],'reset'=>$updated===1],
    ]);
    return gamification_processing_result($updated===1,'retried',$updated===1?'رویداد برای پردازش دوباره آماده شد.':'این رویداد دیگر ناموفق نیست.',gamification_event_by_id($eventId));
}

/* ----------------------------------------------------------------- diagnostics */

/* The event list an operator or an administrator reads. Every filter is a
   bound parameter; a status outside the lifecycle is refused rather than
   silently ignored. */
function gamification_events_inspect(array $filters=[]): array {
    $where=[];
    $params=[];
    if (isset($filters['status']) && $filters['status']!=='') {
        $status=(string)$filters['status'];
        if (!in_array($status,GAMIFICATION_EVENT_STATUSES,true)) throw new InvalidArgumentException('Unknown event status filter.');
        $where[]='status=?';
        $params[]=$status;
    }
    if (isset($filters['event_type']) && $filters['event_type']!=='') {
        $where[]='event_type=?';
        $params[]=(string)$filters['event_type'];
    }
    if (isset($filters['user_id']) && $filters['user_id']!=='') {
        $userId=filter_var($filters['user_id'],FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if ($userId===false || $userId===null) throw new InvalidArgumentException('Unknown user filter.');
        $where[]='user_id=?';
        $params[]=(int)$userId;
    }
    $limit=max(1,min(200,(int)($filters['limit'] ?? 50)));
    $sql='SELECT id,event_key,event_type,user_id,source_module,source_entity_type,source_entity_id,status,attempts,failure_category,available_at,processed_at,created_at FROM gamification_events'
        .($where ? ' WHERE '.implode(' AND ',$where) : '')
        .' ORDER BY id DESC LIMIT '.$limit;
    return q($sql,$params)->fetchAll();
}

/* Counts by status, which is the fastest way to answer "is the engine
   healthy?" without reading every row. */
function gamification_event_status_counts(): array {
    $counts=array_fill_keys(GAMIFICATION_EVENT_STATUSES,0);
    foreach (q('SELECT status,COUNT(*) AS total FROM gamification_events GROUP BY status')->fetchAll() as $row) {
        if (isset($counts[(string)$row['status']])) $counts[(string)$row['status']]=(int)$row['total'];
    }
    return $counts;
}
