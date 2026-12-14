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
   registered at all.

   A type holds a list, not a single callable. Task 03 registered the XP handler
   for nine types; a second consumer that assigned the slot would have silently
   removed XP. Registering the same named function twice is a no-op, so a
   bootstrap that runs twice cannot double-pay. */
function gamification_handler_register(string $eventType,callable $handler): void {
    if (gamification_event_definition($eventType)===null) throw new InvalidArgumentException('Cannot register a handler for an undeclared event type.');
    $current=$GLOBALS['gamification_event_handlers'][$eventType] ?? [];
    if (is_string($handler)) {
        foreach ($current as $registered) if ($registered===$handler) return;
    }
    $current[]=$handler;
    $GLOBALS['gamification_event_handlers'][$eventType]=$current;
}

function gamification_handlers_for(string $eventType): array {
    return $GLOBALS['gamification_event_handlers'][$eventType] ?? [];
}

/* The first handler for a type. Kept because a caller that only wants to know
   whether a type is consumed does not need the whole chain. */
function gamification_handler_for(string $eventType): ?callable {
    return gamification_handlers_for($eventType)[0] ?? null;
}

function gamification_handler_types(): array {
    $types=array_keys($GLOBALS['gamification_event_handlers'] ?? []);
    sort($types);
    return $types;
}

/* Removes a type's handlers, or all of them. It exists for tests that swap a
   handler to simulate a failure: with an additive registry, leaving the earlier
   handler in place would run both. Nothing in the application calls it. */
function gamification_handler_clear(?string $eventType=null): void {
    if ($eventType===null) { $GLOBALS['gamification_event_handlers']=[]; return; }
    unset($GLOBALS['gamification_event_handlers'][$eventType]);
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

    // From here on every line this process writes — the handler's, the XP
    // ledger's, the failure record's — carries the event's own correlation id,
    // which is the id the emitting request wrote. That is the link that makes a
    // failed award traceable back to the operation that produced it.
    log_correlation_adopt((string)($event['correlation_id'] ?? ''));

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
        $handlers=gamification_handlers_for((string)$event['event_type']);
        if (!$handlers) {
            gamification_event_finish($eventId,'skipped','no_handler',null);
            gamification_event_audit_processed($event,'skipped','success','no_handler',$actorType,$actorId);
            $pdo->commit();
            // Not an error: a declared type that no module consumes yet. It is
            // logged so the diagnostics can list the types waiting for a handler.
            log_debug('gamification','event_process','Event skipped: no handler',['event_id'=>$eventId,'event_type'=>$event['event_type'],'skip_reason'=>'no_handler']);
            return gamification_processing_result(true,'skipped','هیچ پردازنده‌ای برای این نوع رویداد ثبت نشده است.',gamification_event_by_id($eventId));
        }
        // Every consumer runs in this transaction, in registration order. One
        // that skips does not stop the next: XP may be ineligible while the
        // badge condition is met, or the reverse. A throw from any of them fails
        // the whole event, so a partial effect is never committed.
        $outcomes=[];
        $handled=[];
        foreach ($handlers as $handler) {
            $outcome=$handler($event);
            $skipReason=is_array($outcome) && isset($outcome['skip']) ? (string)$outcome['skip'] : null;
            $outcomes[]=$skipReason ?? 'ok';
            if ($skipReason===null) $handled[]=is_array($outcome) ? $outcome : [];
        }
        if (!$handled) {
            gamification_event_finish($eventId,'skipped','ineligible',null);
            gamification_event_audit_processed($event,'skipped','success','ineligible',$actorType,$actorId,['handler_outcomes'=>$outcomes]);
            $pdo->commit();
            // A validation-style skip from every handler: the event is well
            // formed but this learner does not qualify. Kept apart from a
            // handler that threw, which is a defect and is a failure.
            log_debug('gamification','event_process','Event skipped: ineligible',['event_id'=>$eventId,'event_type'=>$event['event_type'],'skip_reasons'=>$outcomes]);
            return gamification_processing_result(true,'skipped','این رویداد برای پردازش واجد شرایط نیست.',gamification_event_by_id($eventId));
        }
        gamification_event_finish($eventId,'processed',null,null);
        gamification_event_audit_processed($event,'processed','success',null,$actorType,$actorId,['handler_outcomes'=>$outcomes]);
        $pdo->commit();
        log_debug('gamification','event_process','Event processed',['event_id'=>$eventId,'event_type'=>$event['event_type'],'handler_outcomes'=>$outcomes]);
        // The handlers' effects are logged after the commit, never before it: a
        // line written inside the transaction would survive a rollback and
        // claim an award that does not exist.
        foreach ($handled as $outcome) {
            if (isset($outcome['xp'])) {
                log_info('xp','award','XP awarded',[
                    'event_id'=>$eventId,
                    'event_type'=>$event['event_type'],
                    'user_id'=>(int)$event['user_id'],
                    'amount'=>(int)$outcome['xp'],
                    'rule_id'=>isset($outcome['rule_id']) ? (int)$outcome['rule_id'] : null,
                    'level_up'=>(bool)($outcome['level_up'] ?? false),
                ]);
            }
            foreach ((array)($outcome['badges'] ?? []) as $badgeKey) {
                log_info('badges','award','Badge awarded',[
                    'event_id'=>$eventId,
                    'event_type'=>$event['event_type'],
                    'user_id'=>(int)$event['user_id'],
                    'badge_key'=>(string)$badgeKey,
                ]);
            }
            foreach ((array)($outcome['tiers'] ?? []) as $tier) {
                log_info('badges','tier_promotion','Badge tier awarded',[
                    'event_id'=>$eventId,
                    'event_type'=>$event['event_type'],
                    'user_id'=>(int)$event['user_id'],
                    'badge_key'=>(string)($tier['badge_key'] ?? ''),
                    'tier_key'=>(string)($tier['tier_key'] ?? ''),
                    'tier_order'=>(int)($tier['tier_order'] ?? 0),
                ]);
            }
        }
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

function gamification_event_audit_processed(array $event,string $action,string $outcome,?string $failureCategory,string $actorType,?int $actorId,array $extra=[]): void {
    gamification_audit_log([
        'subject_type'=>'event','subject_id'=>(int)$event['id'],'event_key'=>(string)$event['event_key'],
        'action'=>$action,'outcome'=>$outcome,
        'actor_type'=>$actorType,'actor_id'=>$actorId,
        'correlation_id'=>(string)$event['correlation_id'],
        'failure_category'=>$failureCategory,
        'detail_json'=>['event_type'=>(string)$event['event_type'],'source_module'=>(string)$event['source_module'],'attempts'=>(int)$event['attempts']]+$extra,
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
        // The failure is logged only after it has been persisted, so the log
        // line never claims a state the database did not reach. A retryable
        // failure is a warning — the engine has already scheduled the next
        // attempt; a terminal one is an error and needs a person.
        log_exception($error,'gamification','handler_failure',[
            'event_id'=>$eventId,
            'event_type'=>(string)$event['event_type'],
            'source_module'=>(string)$event['source_module'],
            'source_event_id'=>(string)$event['source_event_id'],
            'user_id'=>(int)$event['user_id'],
            'attempts'=>$attempts,
            'max_attempts'=>GAMIFICATION_MAX_ATTEMPTS,
            'retryable'=>$retryable,
            'retry_scheduled'=>$retryAgain,
            'failure_category'=>$category,
            'next_attempt_at'=>$retryAgain ? $availableAt : null,
        ],$retryAgain ? 'warning' : 'error');
    } catch (Throwable $writeError) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        // The failure record itself could not be written. The event is still
        // in the table in its previous state, but nothing now explains why, so
        // this is the one case that deserves a critical line of its own.
        log_exception($writeError,'gamification','failure_record',[
            'event_id'=>$eventId,
            'event_key'=>(string)($event['event_key'] ?? ''),
            'event_type'=>(string)($event['event_type'] ?? ''),
            'attempts'=>$attempts,
            'original_failure'=>$category,
        ],'critical');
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
        // A stale claim means a worker died mid-handler. The event is safely
        // back in `pending`, but the fact that it happened is worth a line: a
        // pattern of these points at the process that keeps dying.
        log_warning('gamification','event_recover','Stale processing lock reclaimed',[
            'event_id'=>(int)$eventId,
            'cutoff'=>$cutoff,
            'failure_category'=>'stale_lock',
        ]);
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

/* One read-only answer to "is anything wrong right now?", assembled from the
   same tables the engine already writes. It exists so an operator does not have
   to remember four queries, and it deliberately reports counts and identifiers
   rather than payloads: this is a diagnostic, not a data export. */
function gamification_event_diagnostics(int $limit=20): array {
    $limit=max(1,min(100,$limit));
    $now=time();
    $counts=gamification_event_status_counts();

    $due=(int)q("SELECT COUNT(*) FROM gamification_events WHERE status='pending' AND available_at<=?",[gamification_event_now()])->fetchColumn();
    $scheduled=(int)q("SELECT COUNT(*) FROM gamification_events WHERE status='pending' AND available_at>?",[gamification_event_now()])->fetchColumn();
    $oldestPending=q("SELECT MIN(created_at) FROM gamification_events WHERE status='pending'")->fetchColumn();
    $oldestAge=$oldestPending ? max(0,$now-(int)strtotime((string)$oldestPending.' UTC')) : null;

    // A claim whose lock has passed the recovery bound is a worker that died.
    // It is reported separately from an ordinary in-flight claim because only
    // the first one is a fault.
    $staleCutoff=gmdate('Y-m-d H:i:s',$now-GAMIFICATION_STALE_LOCK_SECONDS);
    $stale=q("SELECT id,event_type,locked_at,locked_by FROM gamification_events WHERE status='processing' AND locked_at IS NOT NULL AND locked_at<? ORDER BY id ASC LIMIT ".$limit,[$staleCutoff])->fetchAll();

    $withoutHandler=[];
    $handlerTypes=array_flip(gamification_handler_types());
    foreach (q("SELECT event_type,status,COUNT(*) AS total FROM gamification_events WHERE status IN ('pending','failed') GROUP BY event_type,status")->fetchAll() as $row) {
        if (isset($handlerTypes[(string)$row['event_type']])) continue;
        $withoutHandler[(string)$row['event_type']][(string)$row['status']]=(int)$row['total'];
    }

    // An event that has failed more than once is the one worth reading first:
    // it is either a handler defect or a data problem that will not heal.
    $repeated=q("SELECT id,event_type,source_module,attempts,failure_category,last_error FROM gamification_events WHERE attempts>=2 AND status IN ('pending','failed') ORDER BY attempts DESC,id DESC LIMIT ".$limit)->fetchAll();

    $xpFailures=[];
    if (function_exists('gamification_handler_types') && defined('XP_HANDLED_EVENT_SOURCES')) {
        $xpTypes=array_keys(XP_HANDLED_EVENT_SOURCES);
        if ($xpTypes) {
            $placeholders=implode(',',array_fill(0,count($xpTypes),'?'));
            $xpFailures=q("SELECT id,event_type,user_id,source_event_id,attempts,failure_category,last_error FROM gamification_events WHERE status='failed' AND event_type IN (".$placeholders.") ORDER BY id DESC LIMIT ".$limit,$xpTypes)->fetchAll();
        }
    }

    $recentFailures=gamification_event_recent_failures($limit);

    return [
        'generated_at'=>gmdate('Y-m-d\TH:i:s\Z'),
        'counts'=>$counts,
        'pending_due'=>$due,
        'pending_scheduled'=>$scheduled,
        'oldest_pending_age_seconds'=>$oldestAge,
        'stale_processing'=>$stale,
        'stale_processing_count'=>count($stale),
        'without_handler'=>$withoutHandler,
        'repeated_failures'=>$repeated,
        'xp_failures'=>$xpFailures,
        'recent_failures'=>$recentFailures,
        'healthy'=>$counts['failed']===0 && count($stale)===0 && $due<=0,
    ];
}
