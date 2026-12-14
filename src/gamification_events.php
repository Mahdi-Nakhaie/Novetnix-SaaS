<?php
declare(strict_types=1);

/* Gamification event engine: the event contract, its validation and its
   storage.

   One question lives here: "is this a fact worth recording, and has it already
   been recorded?" Processing lives in gamification_engine.php, so a module can
   record what happened without knowing what will later be done with it, and a
   future reward module can decide what a fact is worth without knowing how it
   was recorded.

   Two rules shape the file:

   1. A stored event is a fact. It is written only after the producing module
      has committed its own domain write, and it never carries user content:
      the payload is a small, declared set of identifiers and numbers.
   2. Identity is a database constraint, not a convention. A second delivery of
      the same logical event loses to UNIQUE(idempotency_key) or to
      UNIQUE(source_module, source_entity_type, source_event_id) and is
      reported as a duplicate instead of being processed twice.

   Nothing here grants XP, NEXA or any other reward. Task 02 builds the pipe,
   not the water. */

/* Every event type the platform may record. `sources` names the modules
   allowed to produce it, `entity` is the kind of row it describes, and
   `payload` is the complete set of keys it must carry — a key that is not
   listed is refused rather than stored, so a producer cannot smuggle arbitrary
   data into the audit trail.

   Only sources that exist in the codebase are declared. A competition, quest
   or season event type is added by the task that builds that module; declaring
   it here today would be an event type nobody can honestly produce. */
const GAMIFICATION_EVENT_TYPES = [
    'user.registered' => ['entity'=>'user','sources'=>['auth'],'payload'=>[]],
    'user.verified' => ['entity'=>'user','sources'=>['auth'],'payload'=>[]],
    'learning.lesson_started' => ['entity'=>'lesson','sources'=>['learning'],'payload'=>['course_id'=>'int','lesson_id'=>'int']],
    'learning.lesson_completed' => ['entity'=>'lesson','sources'=>['learning'],'payload'=>['course_id'=>'int','lesson_id'=>'int','quiz_score'=>'int']],
    'learning.quiz_passed' => ['entity'=>'attempt','sources'=>['quiz'],'payload'=>['lesson_id'=>'int','attempt_id'=>'int','score_percent'=>'int','attempt_no'=>'int']],
    'learning.course_completed' => ['entity'=>'course','sources'=>['course'],'payload'=>['course_id'=>'int']],
    'learning.lesson_reopened' => ['entity'=>'lesson','sources'=>['learning'],'payload'=>['course_id'=>'int','lesson_id'=>'int']],
    'project.created' => ['entity'=>'project','sources'=>['project'],'payload'=>['project_id'=>'int','catalog_index'=>'int']],
    'project.completed' => ['entity'=>'project','sources'=>['project'],'payload'=>['project_id'=>'int','run_id'=>'int','xp'=>'int']],
    'challenge.passed' => ['entity'=>'challenge','sources'=>['project'],'payload'=>['run_id'=>'int','first_try'=>'bool']],
    'workspace.run_succeeded' => ['entity'=>'run','sources'=>['workspace'],'payload'=>['run_id'=>'int','project_id'=>'int','seconds'=>'int']],
    'dataset.imported' => ['entity'=>'dataset','sources'=>['dataset'],'payload'=>['dataset_id'=>'string','project_id'=>'int']],
    'darycheh.started' => ['entity'=>'attempt','sources'=>['darycheh'],'payload'=>['attempt_id'=>'int','scenario_key'=>'string']],
    'darycheh.completed' => ['entity'=>'attempt','sources'=>['darycheh'],'payload'=>['attempt_id'=>'int','scenario_key'=>'string','independent'=>'bool']],
    'community.post_published' => ['entity'=>'post','sources'=>['community'],'payload'=>['post_id'=>'int']],
    'community.reply_published' => ['entity'=>'reply','sources'=>['community'],'payload'=>['reply_id'=>'int','post_id'=>'int']],
    'community.post_hidden' => ['entity'=>'post','sources'=>['community'],'payload'=>['post_id'=>'int']],
    'subscription.activated' => ['entity'=>'subscription','sources'=>['commerce'],'payload'=>['subscription_id'=>'int','plan'=>'string']],
    'subscription.expired' => ['entity'=>'subscription','sources'=>['commerce'],'payload'=>['subscription_id'=>'int','plan'=>'string']],
];

/* The processing lifecycle. `pending` and `processing` are in flight;
   `processed`, `skipped` and `failed` are terminal until an administrator
   retries a failed event. */
const GAMIFICATION_EVENT_STATUSES = ['pending','processing','processed','failed','skipped'];

const GAMIFICATION_EVENT_PAYLOAD_MAX_KEYS = 20;
const GAMIFICATION_EVENT_PAYLOAD_MAX_BYTES = 4096;
const GAMIFICATION_EVENT_SOURCE_ID_MAX = 128;
const GAMIFICATION_EVENT_IDEMPOTENCY_MAX = 190;
/* A producer may stamp a fact a little ahead of the server clock (a callback
   that arrived while the runner's clock was ahead); an hour is generous and
   still refuses a timestamp that would sort every future event first. */
const GAMIFICATION_EVENT_FUTURE_SKEW_SECONDS = 3600;
const GAMIFICATION_EVENT_EARLIEST_UTC = '2000-01-01 00:00:00';

/* Audit vocabulary. The database checks these too; the guard here fails fast
   with a message that names the mistake instead of a constraint violation. */
const GAMIFICATION_AUDIT_ACTIONS = ['accepted','duplicate','rejected','processed','skipped','failed','retried','recovered'];
const GAMIFICATION_AUDIT_OUTCOMES = ['success','failure','denied','duplicate'];
const GAMIFICATION_AUDIT_ACTORS = ['system','admin','user'];

function gamification_event_definition(string $eventType): ?array {
    return GAMIFICATION_EVENT_TYPES[$eventType] ?? null;
}

function gamification_event_types(): array {
    return array_keys(GAMIFICATION_EVENT_TYPES);
}

// The modules that may produce an event, as one sorted list for diagnostics.
function gamification_event_sources(): array {
    $sources=[];
    foreach (GAMIFICATION_EVENT_TYPES as $definition) foreach ($definition['sources'] as $source) $sources[$source]=true;
    $sources=array_keys($sources);
    sort($sources);
    return $sources;
}

function gamification_event_now(): string {
    return gmdate('Y-m-d H:i:s');
}

/* The event's own correlation id. When the event is recorded during an HTTP
   request the request's id is reused, so the event row and the request log line
   carry the same value and either one leads to the other. A CLI or background
   caller has no request id and gets a fresh random one. */
function gamification_event_correlation_id(): string {
    if (function_exists('log_correlation_id')) {
        $existing=log_correlation_id();
        if (preg_match('/^[A-Za-z0-9._-]{8,64}$/D',$existing)) return $existing;
    }
    return bin2hex(random_bytes(16));
}

// --------------------------------------------------------------- validation

/* Validation returns a reason instead of throwing: a malformed event is an
   expected input from another module, not an exceptional state, and the caller
   needs the reason to log and to answer consistently. */
function gamification_event_reject(string $reason,string $message): array {
    return ['ok'=>false,'reason'=>$reason,'message'=>$message];
}

function gamification_event_validate(array $spec): array {
    $eventType=is_string($spec['event_type'] ?? null) ? trim($spec['event_type']) : '';
    $definition=gamification_event_definition($eventType);
    if ($definition===null) return gamification_event_reject('unknown_event_type','نوع رویداد شناخته‌شده نیست.');

    $source=is_string($spec['source_module'] ?? null) ? trim($spec['source_module']) : '';
    if ($source==='' || !in_array($source,$definition['sources'],true)) return gamification_event_reject('invalid_source','منبع این رویداد مجاز نیست.');

    $entityType=is_string($spec['source_entity_type'] ?? null) ? trim($spec['source_entity_type']) : '';
    if ($entityType!==$definition['entity']) return gamification_event_reject('invalid_source_entity','نوع موجودیت منبع با این رویداد هم‌خوان نیست.');

    $sourceEventId=is_string($spec['source_event_id'] ?? null) ? trim($spec['source_event_id']) : '';
    if ($sourceEventId==='' || strlen($sourceEventId)>GAMIFICATION_EVENT_SOURCE_ID_MAX || !preg_match('/^[A-Za-z0-9:_.\-]+$/D',$sourceEventId)) {
        return gamification_event_reject('invalid_source_event_id','شناسهٔ رویداد منبع معتبر نیست.');
    }

    $userId=filter_var($spec['user_id'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    if ($userId===false || $userId===null) return gamification_event_reject('invalid_user','کاربر این رویداد معتبر نیست.');
    $user=q('SELECT id,status,suspended_until FROM users WHERE id=?',[$userId])->fetch();
    if (!$user) return gamification_event_reject('unknown_user','کاربر این رویداد وجود ندارد.');
    if (user_blocked_by_suspension($user)) return gamification_event_reject('blocked_user','حساب این کاربر مسدود است.');

    $entityId=null;
    if (array_key_exists('source_entity_id',$spec) && $spec['source_entity_id']!==null) {
        $entityId=filter_var($spec['source_entity_id'],FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if ($entityId===false || $entityId===null) return gamification_event_reject('invalid_source_entity','شناسهٔ موجودیت منبع معتبر نیست.');
    }

    $occurredAt=array_key_exists('occurred_at',$spec) && $spec['occurred_at']!==null ? (string)$spec['occurred_at'] : gamification_event_now();
    $occurredError=gamification_event_timestamp_error($occurredAt);
    if ($occurredError!==null) return gamification_event_reject($occurredError,'زمان رویداد معتبر نیست.');

    $payload=$spec['payload'] ?? [];
    if (!is_array($payload)) return gamification_event_reject('invalid_payload','دادهٔ رویداد معتبر نیست.');
    $payloadResult=gamification_event_payload_validate($definition['payload'],$payload);
    if (!$payloadResult['ok']) return $payloadResult;

    $idempotencyKey=array_key_exists('idempotency_key',$spec) && $spec['idempotency_key']!==null
        ? (string)$spec['idempotency_key']
        : gamification_event_default_idempotency_key($eventType,(int)$userId,$source,$entityType,$sourceEventId);
    if ($idempotencyKey==='' || strlen($idempotencyKey)>GAMIFICATION_EVENT_IDEMPOTENCY_MAX || !preg_match('/^[A-Za-z0-9:_.\-]+$/D',$idempotencyKey)) {
        return gamification_event_reject('invalid_idempotency_key','شناسهٔ یکتایی رویداد معتبر نیست.');
    }

    return ['ok'=>true,'event'=>[
        'event_type'=>$eventType,
        'user_id'=>(int)$userId,
        'source_module'=>$source,
        'source_entity_type'=>$entityType,
        'source_entity_id'=>$entityId,
        'source_event_id'=>$sourceEventId,
        'occurred_at'=>$occurredAt,
        'payload'=>$payloadResult['payload'],
        'idempotency_key'=>$idempotencyKey,
    ]];
}

function gamification_event_timestamp_error(string $value): ?string {
    if (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D',$value)) return 'invalid_occurred_at';
    $stamp=strtotime($value.' UTC');
    if ($stamp===false) return 'invalid_occurred_at';
    if ($value<GAMIFICATION_EVENT_EARLIEST_UTC) return 'invalid_occurred_at';
    if ($stamp>time()+GAMIFICATION_EVENT_FUTURE_SKEW_SECONDS) return 'future_occurred_at';
    return null;
}

/* The payload is whitelisted against the declared keys: a key the contract
   does not name is refused, and a declared key with the wrong type is refused.
   Nothing is coerced, because a silently coerced figure is a figure nobody can
   trust later. */
function gamification_event_payload_validate(array $schema,array $payload): array {
    if ($payload!==[] && array_is_list($payload)) return gamification_event_reject('invalid_payload','دادهٔ رویداد باید یک نگاشت کلید-مقدار باشد.');
    if (count($payload)>GAMIFICATION_EVENT_PAYLOAD_MAX_KEYS) return gamification_event_reject('payload_too_large','دادهٔ رویداد بیش از حد بزرگ است.');
    foreach (array_keys($payload) as $key) {
        if (!is_string($key) || !array_key_exists($key,$schema)) return gamification_event_reject('unknown_payload_key','دادهٔ رویداد شامل کلید ناشناخته است.');
    }
    $normalized=[];
    foreach ($schema as $key=>$type) {
        if (!array_key_exists($key,$payload)) return gamification_event_reject('missing_payload_key','دادهٔ رویداد کامل نیست.');
        $value=$payload[$key];
        $valid=match ($type) {
            'int'=>is_int($value),
            'string'=>is_string($value) && strlen($value)<=255,
            'bool'=>is_bool($value),
            default=>false,
        };
        if (!$valid) return gamification_event_reject('invalid_payload_value','نوع یکی از مقادیر رویداد معتبر نیست.');
        $normalized[$key]=$value;
    }
    $encoded=json_encode($normalized,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
    if (strlen($encoded)>GAMIFICATION_EVENT_PAYLOAD_MAX_BYTES) return gamification_event_reject('payload_too_large','دادهٔ رویداد بیش از حد بزرگ است.');
    return ['ok'=>true,'payload'=>$normalized];
}

/* The default processing identity. It is derived from the fact itself — the
   type, the learner and the source's own key — so two deliveries of the same
   fact produce the same value without any shared state, and a producer that
   supplies its own key overrides it deliberately rather than by accident. */
function gamification_event_default_idempotency_key(string $eventType,int $userId,string $sourceModule,string $sourceEntityType,string $sourceEventId): string {
    return hash('sha256',implode('|',[$eventType,(string)$userId,$sourceModule,$sourceEntityType,$sourceEventId]));
}

// ------------------------------------------------------------------ storage

function gamification_event_row_to_array(array $row): array {
    $row['id']=(int)$row['id'];
    $row['user_id']=(int)$row['user_id'];
    $row['source_entity_id']=$row['source_entity_id']===null ? null : (int)$row['source_entity_id'];
    $row['attempts']=(int)$row['attempts'];
    $decoded=json_decode((string)$row['payload_json'],true);
    $row['payload']=is_array($decoded) ? $decoded : [];
    unset($row['payload_json']);
    return $row;
}

function gamification_event_by_key(string $eventKey): ?array {
    if ($eventKey==='') return null;
    $row=q('SELECT * FROM gamification_events WHERE event_key=?',[$eventKey])->fetch();
    return $row ? gamification_event_row_to_array($row) : null;
}

function gamification_event_by_id(int $eventId): ?array {
    if ($eventId<=0) return null;
    $row=q('SELECT * FROM gamification_events WHERE id=?',[$eventId])->fetch();
    return $row ? gamification_event_row_to_array($row) : null;
}

/* Records one verified fact. The insert is guarded by the database's own
   unique keys, so this function can be called by a retried request, a
   re-delivered callback or two parallel tabs and still produce one row.

   When the caller is already inside a transaction the insert joins it: that is
   what makes an event and the domain write it describes commit together. When
   the caller is not, the insert gets its own transaction. */
function gamification_event_record(array $spec): array {
    $validated=gamification_event_validate($spec);
    if (!$validated['ok']) {
        gamification_event_audit_rejection($spec,$validated);
        return ['ok'=>false,'verification_status'=>'rejected','error'=>['code'=>'invalid_event','reason'=>$validated['reason'],'message'=>$validated['message']]];
    }
    $event=$validated['event'];
    $pdo=db();
    $ownTransaction=!$pdo->inTransaction();
    if ($ownTransaction) $pdo->beginTransaction();
    try {
        $eventKey=bin2hex(random_bytes(16));
        $correlationId=gamification_event_correlation_id();
        $now=gamification_event_now();
        $values=[$eventKey,$event['event_type'],$event['user_id'],$event['source_module'],$event['source_entity_type'],$event['source_entity_id'],$event['source_event_id'],$event['occurred_at'],json_encode($event['payload'],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),$event['idempotency_key'],$now,$correlationId];
        // Both engines support an insert that ignores a unique collision, which
        // is what turns a repeated delivery into a zero-row write instead of an
        // exception the caller would have to classify.
        $insert=($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql' ? 'INSERT IGNORE' : 'INSERT OR IGNORE')
            .' INTO gamification_events(event_key,event_type,user_id,source_module,source_entity_type,source_entity_id,source_event_id,occurred_at,payload_json,idempotency_key,available_at,correlation_id)'
            .' VALUES (?,?,?,?,?,?,?,?,?,?,?,?)';
        $inserted=q($insert,$values)->rowCount()===1;
        if (!$inserted) {
            $existing=gamification_event_find_duplicate($event['idempotency_key'],$event['source_module'],$event['source_entity_type'],$event['source_event_id']);
            if ($existing===null) {
                // The row exists but is not visible to this connection: another
                // transaction is mid-insert. Report it as a duplicate without
                // inventing an id.
                if ($ownTransaction) $pdo->commit();
                return ['ok'=>true,'verification_status'=>'verified','duplicate'=>true,'event_id'=>null,'event_key'=>null,'status'=>'pending','correlation_id'=>null];
            }
            gamification_audit_log([
                'subject_type'=>'event','subject_id'=>$existing['id'],'event_key'=>$existing['event_key'],
                'action'=>'duplicate','outcome'=>'duplicate',
                'actor_type'=>gamification_event_actor_type($spec),'actor_id'=>gamification_event_actor_id($spec),
                'correlation_id'=>$existing['correlation_id'],
                'detail_json'=>['event_type'=>$event['event_type'],'source_module'=>$event['source_module'],'status'=>$existing['status']],
            ]);
            if ($ownTransaction) $pdo->commit();
            // A duplicate is the engine working as designed — a retried request
            // or a re-delivered callback. It is recorded at debug so it can be
            // counted, and never at error, because it is not a failure.
            log_debug('gamification','event_record','Duplicate event ignored',[
                'event_id'=>(int)$existing['id'],
                'event_type'=>$event['event_type'],
                'source_module'=>$event['source_module'],
                'source_event_id'=>$event['source_event_id'],
                'duplicate'=>true,
                'existing_status'=>$existing['status'],
            ]);
            return ['ok'=>true,'verification_status'=>'verified','duplicate'=>true,'event_id'=>$existing['id'],'event_key'=>$existing['event_key'],'status'=>$existing['status'],'correlation_id'=>$existing['correlation_id']];
        }
        $eventId=(int)$pdo->lastInsertId();
        gamification_audit_log([
            'subject_type'=>'event','subject_id'=>$eventId,'event_key'=>$eventKey,
            'action'=>'accepted','outcome'=>'success',
            'actor_type'=>gamification_event_actor_type($spec),'actor_id'=>gamification_event_actor_id($spec),
            'correlation_id'=>$correlationId,
            'detail_json'=>['event_type'=>$event['event_type'],'source_module'=>$event['source_module']],
        ]);
        if ($ownTransaction) $pdo->commit();
        // The line says which transaction the row belongs to. When the caller
        // owns it, this line is a staging notice, not proof of a committed
        // fact: the row can still be rolled back, and the log must not claim
        // otherwise.
        log_debug('gamification','event_record',$ownTransaction ? 'Event recorded' : 'Event staged in caller transaction',[
            'event_id'=>$eventId,
            'event_type'=>$event['event_type'],
            'source_module'=>$event['source_module'],
            'source_event_id'=>$event['source_event_id'],
            'user_id'=>$event['user_id'],
            'committed'=>$ownTransaction,
        ]);
        return ['ok'=>true,'verification_status'=>'verified','duplicate'=>false,'event_id'=>$eventId,'event_key'=>$eventKey,'status'=>'pending','correlation_id'=>$correlationId];
    } catch (Throwable $e) {
        if ($ownTransaction && $pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

/* A duplicate is found by its processing identity first and by the fact's own
   identity second, because a producer that supplied a custom idempotency key
   may still collide with the natural key. */
function gamification_event_find_duplicate(string $idempotencyKey,string $sourceModule,string $sourceEntityType,string $sourceEventId): ?array {
    $row=q('SELECT * FROM gamification_events WHERE idempotency_key=?',[$idempotencyKey])->fetch();
    if (!$row) $row=q('SELECT * FROM gamification_events WHERE source_module=? AND source_entity_type=? AND source_event_id=?',[$sourceModule,$sourceEntityType,$sourceEventId])->fetch();
    return $row ? gamification_event_row_to_array($row) : null;
}

function gamification_event_actor_type(array $spec): string {
    $actor=(string)($spec['actor_type'] ?? 'system');
    return in_array($actor,GAMIFICATION_AUDIT_ACTORS,true) ? $actor : 'system';
}

function gamification_event_actor_id(array $spec): ?int {
    $id=filter_var($spec['actor_id'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    return $id===false || $id===null ? null : (int)$id;
}

/* A refused event is not stored as a fact, because every row in
   gamification_events must be countable as something that happened. The audit
   row keeps the identifiers and the reason — never the payload — so a module
   that sends malformed events can be found and fixed. */
function gamification_event_audit_rejection(array $spec,array $validated): void {
    $context=[
        'event_type'=>is_string($spec['event_type'] ?? null) ? mb_substr((string)$spec['event_type'],0,64) : '',
        'source_module'=>is_string($spec['source_module'] ?? null) ? mb_substr((string)$spec['source_module'],0,32) : '',
        'source_entity_type'=>is_string($spec['source_entity_type'] ?? null) ? mb_substr((string)$spec['source_entity_type'],0,32) : '',
        'reason'=>$validated['reason'],
        'rejected'=>true,
    ];
    // A refusal is a caller defect, not an engine outage: it is logged as a
    // warning with the reason code so a module that sends malformed events can
    // be found, and it never looks like a processing failure in the log.
    log_warning('gamification','event_reject','Event refused by validation',$context);
    gamification_audit_log([
        'subject_type'=>'event','subject_id'=>null,'event_key'=>null,
        'action'=>'rejected','outcome'=>'denied',
        'actor_type'=>gamification_event_actor_type($spec),'actor_id'=>gamification_event_actor_id($spec),
        'correlation_id'=>gamification_event_correlation_id(),
        'failure_category'=>$validated['reason'],
        'detail_json'=>[
            'event_type'=>is_string($spec['event_type'] ?? null) ? mb_substr((string)$spec['event_type'],0,64) : '',
            'source_module'=>is_string($spec['source_module'] ?? null) ? mb_substr((string)$spec['source_module'],0,32) : '',
            'source_entity_type'=>is_string($spec['source_entity_type'] ?? null) ? mb_substr((string)$spec['source_entity_type'],0,32) : '',
            'reason'=>$validated['reason'],
        ],
    ]);
}

// -------------------------------------------------------------------- audit

/* One append-only row per engine decision. The detail is identifiers and
   reason codes only: no payload body, no password, no token, no phone number. */
function gamification_audit_log(array $row): void {
    $action=(string)($row['action'] ?? '');
    $outcome=(string)($row['outcome'] ?? '');
    $actorType=(string)($row['actor_type'] ?? 'system');
    if (!in_array($action,GAMIFICATION_AUDIT_ACTIONS,true)) throw new InvalidArgumentException('Unknown gamification audit action.');
    if (!in_array($outcome,GAMIFICATION_AUDIT_OUTCOMES,true)) throw new InvalidArgumentException('Unknown gamification audit outcome.');
    if (!in_array($actorType,GAMIFICATION_AUDIT_ACTORS,true)) throw new InvalidArgumentException('Unknown gamification audit actor.');
    $detail=$row['detail_json'] ?? null;
    $detailJson=is_array($detail) ? json_encode($detail,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE) : null;
    q('INSERT INTO gamification_audit_logs(subject_type,subject_id,event_key,action,outcome,actor_type,actor_id,correlation_id,failure_category,detail_json) VALUES (?,?,?,?,?,?,?,?,?,?)',[
        (string)$row['subject_type'],
        isset($row['subject_id']) && $row['subject_id']!==null ? (int)$row['subject_id'] : null,
        $row['event_key'] ?? null,
        $action,
        $outcome,
        $actorType,
        isset($row['actor_id']) && $row['actor_id']!==null ? (int)$row['actor_id'] : null,
        $row['correlation_id'] ?? null,
        $row['failure_category'] ?? null,
        $detailJson,
    ]);
}

// The audit trail of one event, oldest first, for diagnostics.
function gamification_event_audit_trail(int $eventId,int $limit=50): array {
    if ($eventId<=0) return [];
    $limit=max(1,min(200,$limit));
    $rows=q('SELECT action,outcome,actor_type,actor_id,correlation_id,failure_category,detail_json,created_at FROM gamification_audit_logs WHERE subject_type=? AND subject_id=? ORDER BY id ASC LIMIT '.$limit,['event',$eventId])->fetchAll();
    foreach ($rows as &$row) {
        $detail=json_decode((string)($row['detail_json'] ?? ''),true);
        $row['detail']=is_array($detail) ? $detail : [];
        unset($row['detail_json']);
    }
    unset($row);
    return $rows;
}

/* The last events that ended in a failed or skipped state, newest first. A
   diagnostics reader gets the category and a short message, which is enough to
   decide whether an event needs a retry; the full detail stays in the audit
   trail. */
function gamification_event_recent_failures(int $limit=50): array {
    $limit=max(1,min(200,$limit));
    return q("SELECT id,event_key,event_type,source_module,status,attempts,failure_category,last_error,processed_at,created_at FROM gamification_events WHERE status IN ('failed','skipped') ORDER BY id DESC LIMIT ".$limit)->fetchAll();
}

// A short, non-secret label for a message that will be stored in a VARCHAR.
function gamification_event_error_text(Throwable $error): string {
    $message=trim($error->getMessage())!=='' ? $error->getMessage() : get_class($error);
    return mb_substr($message,0,500);
}

/* Emits one event from a domain module, after that module has committed its own
   write.

   The call is deliberately forgiving: a learner's lesson, project or post has
   already been saved, and an engine problem must not turn a successful action
   into an error page. What is no longer silent is the failure itself: it is
   written to the application log with the event type, the source entity, the
   learner and the correlation id, so a lost event can be found and explained
   instead of disappearing.

   The limit is stated rather than hidden: without a durable outbox the event is
   lost. The log is how an operator learns that it happened, and the fact that
   the learner's own record still exists is what makes a manual re-emit
   possible. See docs/observability/event-tracing.md. */
function gamification_emit_safe(array $spec): void {
    if (db()->inTransaction()) {
        // The caller is inside its own transaction, where dispatch cannot run.
        // The event is dropped, not queued, so this is the one case where the
        // operator has to be told rather than left to wonder why nothing was
        // recorded. The fix is in the caller: record inside the transaction,
        // process after it commits.
        log_warning('gamification','event_emit','Event emission skipped inside an open transaction',[
            'event_type'=>mb_substr((string)($spec['event_type'] ?? ''),0,64),
            'source_module'=>mb_substr((string)($spec['source_module'] ?? ''),0,32),
            'source_event_id'=>mb_substr((string)($spec['source_event_id'] ?? ''),0,128),
            'user_id'=>$spec['user_id'] ?? null,
            'lost_event'=>true,
            'reason'=>'caller_in_transaction',
        ]);
        return;
    }
    try {
        gamification_event_dispatch($spec);
    } catch (Throwable $error) {
        log_exception($error,'gamification','event_emit',[
            'event_type'=>mb_substr((string)($spec['event_type'] ?? ''),0,64),
            'source_module'=>mb_substr((string)($spec['source_module'] ?? ''),0,32),
            'source_entity_type'=>mb_substr((string)($spec['source_entity_type'] ?? ''),0,32),
            'source_entity_id'=>$spec['source_entity_id'] ?? null,
            'source_event_id'=>mb_substr((string)($spec['source_event_id'] ?? ''),0,128),
            'user_id'=>$spec['user_id'] ?? null,
            'lost_event'=>true,
        ],'error');
    }
}
