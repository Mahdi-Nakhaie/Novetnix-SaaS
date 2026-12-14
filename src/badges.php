<?php
declare(strict_types=1);

/* Badges and medals: definitions, the evaluator and the learner's read model.

   Three rules shape this module:

   1. A badge is earned, never claimed. There is no request that writes an
      award. The only writer is badge_event_handler(), which the event engine
      calls on a fact it has already verified, inside the processing
      transaction. A learner cannot ask for a badge; they can only do the thing
      the badge describes.

   2. A condition is data, not code. badge_definitions.criteria_json names an
      event type and a threshold, so a badge can be added, reworded or disabled
      without a deploy, and the evaluator never grows a branch per badge.

   3. A badge pays nothing. There is no xp or nexa column and no ledger write.
      A reward would be a product decision, and none is approved; when one is,
      it is added here deliberately rather than inferred.

   Progress is a count of events the engine already recorded. There is no
   progress table: a second copy of a computable number drifts from the first. */

const BADGE_KINDS = ['badge','medal'];
/* The only metric the engine can answer from stored facts today. A streak or a
   "score above X" condition needs another metric and is added with its own
   tests, not invented here. */
const BADGE_METRICS = ['count'];
const BADGE_KEY_PATTERN = '/^[a-z0-9]+(-[a-z0-9]+)*$/D';
const BADGE_KEY_MAX = 64;
const BADGE_TITLE_MAX = 120;
const BADGE_DESCRIPTION_MAX = 500;
const BADGE_CATEGORY_MAX = 32;
const BADGE_THRESHOLD_MAX = 100000;

// ------------------------------------------------------------------ reading

/* The active definitions, decoded once per request. A CLI that writes a
   definition calls badge_definitions_flush() so the same process sees it. */
function badge_definitions_flush(): void {
    $GLOBALS['badge_definitions_generation']=($GLOBALS['badge_definitions_generation'] ?? 0)+1;
}

function badge_definitions_active(): array {
    $generation=(int)($GLOBALS['badge_definitions_generation'] ?? 0);
    if (isset($GLOBALS['badge_definitions_cache']) && ($GLOBALS['badge_definitions_cache_generation'] ?? -1)===$generation) {
        return $GLOBALS['badge_definitions_cache'];
    }
    $rows=q("SELECT * FROM badge_definitions WHERE active=1 ORDER BY sort_order ASC,badge_key ASC")->fetchAll();
    $definitions=array_map('badge_definition_decode',$rows);
    $GLOBALS['badge_definitions_cache']=$definitions;
    $GLOBALS['badge_definitions_cache_generation']=$generation;
    return $definitions;
}

function badge_definitions_all(): array {
    return array_map('badge_definition_decode',q("SELECT * FROM badge_definitions ORDER BY sort_order ASC,badge_key ASC")->fetchAll());
}

function badge_definition_by_key(string $key): ?array {
    if (!preg_match(BADGE_KEY_PATTERN,$key)) return null;
    $row=q('SELECT * FROM badge_definitions WHERE badge_key=?',[$key])->fetch();
    return $row ? badge_definition_decode($row) : null;
}

/* A row as the rest of the module uses it: integers as integers and the
   condition as an array rather than a JSON string. */
function badge_definition_decode(array $row): array {
    $criteria=json_decode((string)$row['criteria_json'],true);
    return [
        'key'=>(string)$row['badge_key'],
        'title'=>(string)$row['title'],
        'description'=>(string)$row['description'],
        'kind'=>(string)$row['kind'],
        'category'=>(string)$row['category'],
        'criteria'=>is_array($criteria) ? $criteria : [],
        'rules_version'=>(int)$row['rules_version'],
        'active'=>(int)$row['active']===1,
        'sort_order'=>(int)$row['sort_order'],
        'created_at'=>(string)$row['created_at'],
        'updated_at'=>(string)$row['updated_at'],
    ];
}

// --------------------------------------------------------------- validation

/* One definition in, a normalised definition or a reason out. A definition is
   validated when it is written, never when it is evaluated: an invalid row can
   not exist, so the handler on the hot path stays a comparison. */
function badge_definition_validate(array $spec): array {
    $key=is_string($spec['key'] ?? null) ? trim($spec['key']) : '';
    if ($key==='' || strlen($key)>BADGE_KEY_MAX || !preg_match(BADGE_KEY_PATTERN,$key)) {
        return ['ok'=>false,'reason'=>'invalid_key','message'=>'کلید نشان باید حروف کوچک انگلیسی، رقم و خط تیره باشد.'];
    }
    $title=is_string($spec['title'] ?? null) ? trim($spec['title']) : '';
    if ($title==='' || mb_strlen($title)>BADGE_TITLE_MAX) {
        return ['ok'=>false,'reason'=>'invalid_title','message'=>'عنوان نشان باید بین ۱ تا ۱۲۰ نویسه باشد.'];
    }
    $description=is_string($spec['description'] ?? null) ? trim($spec['description']) : '';
    if (mb_strlen($description)>BADGE_DESCRIPTION_MAX) {
        return ['ok'=>false,'reason'=>'invalid_description','message'=>'توضیح نشان بیش از حد بلند است.'];
    }
    $kind=is_string($spec['kind'] ?? null) && $spec['kind']!=='' ? strtolower(trim((string)$spec['kind'])) : 'badge';
    if (!in_array($kind,BADGE_KINDS,true)) {
        return ['ok'=>false,'reason'=>'invalid_kind','message'=>'نوع نشان باید badge یا medal باشد.'];
    }
    $category=is_string($spec['category'] ?? null) && trim((string)$spec['category'])!=='' ? strtolower(trim((string)$spec['category'])) : 'general';
    if (strlen($category)>BADGE_CATEGORY_MAX || !preg_match(BADGE_KEY_PATTERN,$category)) {
        return ['ok'=>false,'reason'=>'invalid_category','message'=>'دسته‌بندی نشان معتبر نیست.'];
    }
    $criteria=badge_criteria_validate($spec['criteria'] ?? null);
    if (!$criteria['ok']) return $criteria;
    $rulesVersion=filter_var($spec['rules_version'] ?? 1,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>1000]]);
    if ($rulesVersion===false) return ['ok'=>false,'reason'=>'invalid_rules_version','message'=>'نسخهٔ قوانین باید عددی مثبت باشد.'];
    $sortOrder=filter_var($spec['sort_order'] ?? 0,FILTER_VALIDATE_INT,['options'=>['min_range'=>-100000,'max_range'=>100000]]);
    if ($sortOrder===false) $sortOrder=0;
    $active=array_key_exists('active',$spec) ? (bool)$spec['active'] : false;
    return ['ok'=>true,'definition'=>[
        'key'=>$key,
        'title'=>$title,
        'description'=>$description,
        'kind'=>$kind,
        'category'=>$category,
        'criteria'=>$criteria['criteria'],
        'rules_version'=>(int)$rulesVersion,
        'active'=>$active,
        'sort_order'=>(int)$sortOrder,
    ]];
}

/* The condition language: one event type, one metric, one threshold.
   The event type must be declared by the engine, so a definition can never
   wait for a fact nobody records. */
function badge_criteria_validate(mixed $raw): array {
    if (!is_array($raw)) return ['ok'=>false,'reason'=>'invalid_criteria','message'=>'شرط کسب نشان معتبر نیست.'];
    $eventType=is_string($raw['event_type'] ?? null) ? trim((string)$raw['event_type']) : '';
    if ($eventType==='' || gamification_event_definition($eventType)===null) {
        return ['ok'=>false,'reason'=>'unknown_event_type','message'=>'نوع رویداد شرط، در فهرست رویدادهای سیستم نیست.'];
    }
    $metric=is_string($raw['metric'] ?? null) ? trim((string)$raw['metric']) : 'count';
    if (!in_array($metric,BADGE_METRICS,true)) {
        return ['ok'=>false,'reason'=>'unknown_metric','message'=>'سنجهٔ شرط پشتیبانی نمی‌شود.'];
    }
    $threshold=filter_var($raw['threshold'] ?? null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>BADGE_THRESHOLD_MAX]]);
    if ($threshold===false) {
        return ['ok'=>false,'reason'=>'invalid_threshold','message'=>'آستانهٔ شرط باید عددی بین ۱ تا ۱۰۰۰۰۰ باشد.'];
    }
    return ['ok'=>true,'criteria'=>['event_type'=>$eventType,'metric'=>$metric,'threshold'=>(int)$threshold]];
}

// ------------------------------------------------------------------ writing

/* Creates a definition. Inactive unless the caller says otherwise: a badge
   that nobody approved must not start awarding because a row was inserted. */
function badge_definition_create(array $spec): array {
    $validated=badge_definition_validate($spec);
    if (!$validated['ok']) {
        log_warning('badges','define','Badge definition refused',['reason'=>$validated['reason']]);
        return ['ok'=>false,'reason'=>$validated['reason'],'message'=>$validated['message']];
    }
    $definition=$validated['definition'];
    if (badge_definition_by_key($definition['key'])!==null) {
        return ['ok'=>false,'reason'=>'duplicate','message'=>'نشانی با این کلید از قبل تعریف شده است.'];
    }
    q('INSERT INTO badge_definitions(badge_key,title,description,kind,category,criteria_json,rules_version,active,sort_order) VALUES (?,?,?,?,?,?,?,?,?)',[
        $definition['key'],
        $definition['title'],
        $definition['description'],
        $definition['kind'],
        $definition['category'],
        json_encode($definition['criteria'],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),
        $definition['rules_version'],
        $definition['active'] ? 1 : 0,
        $definition['sort_order'],
    ]);
    badge_definitions_flush();
    badge_definition_audit('created',$definition);
    log_info('badges','define','Badge definition created',['badge_key'=>$definition['key'],'active'=>$definition['active']]);
    return ['ok'=>true,'definition'=>$definition];
}

/* Edits a definition. A changed condition bumps rules_version automatically,
   so an award can always name the rule it was granted under even if the
   operator forgot to bump it. */
function badge_definition_update(string $key,array $changes): array {
    $existing=badge_definition_by_key($key);
    if ($existing===null) return ['ok'=>false,'reason'=>'unknown_badge','message'=>'نشان موردنظر وجود ندارد.'];
    $merged=array_merge($existing,$changes);
    $merged['key']=$key;
    if (!array_key_exists('rules_version',$changes)) $merged['rules_version']=$existing['rules_version'];
    $validated=badge_definition_validate($merged);
    if (!$validated['ok']) {
        log_warning('badges','define','Badge update refused',['badge_key'=>$key,'reason'=>$validated['reason']]);
        return ['ok'=>false,'reason'=>$validated['reason'],'message'=>$validated['message']];
    }
    $definition=$validated['definition'];
    $criteriaChanged=$definition['criteria']!==$existing['criteria'];
    if ($criteriaChanged && !array_key_exists('rules_version',$changes)) {
        $definition['rules_version']=$existing['rules_version']+1;
    }
    q('UPDATE badge_definitions SET title=?,description=?,kind=?,category=?,criteria_json=?,rules_version=?,active=?,sort_order=?,updated_at=CURRENT_TIMESTAMP WHERE badge_key=?',[
        $definition['title'],
        $definition['description'],
        $definition['kind'],
        $definition['category'],
        json_encode($definition['criteria'],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),
        $definition['rules_version'],
        $definition['active'] ? 1 : 0,
        $definition['sort_order'],
        $key,
    ]);
    badge_definitions_flush();
    badge_definition_audit('updated',$definition);
    log_info('badges','define','Badge definition updated',['badge_key'=>$key,'rules_version'=>$definition['rules_version'],'criteria_changed'=>$criteriaChanged]);
    return ['ok'=>true,'definition'=>$definition,'criteria_changed'=>$criteriaChanged];
}

function badge_definition_set_active(string $key,bool $active): array {
    $existing=badge_definition_by_key($key);
    if ($existing===null) return ['ok'=>false,'reason'=>'unknown_badge','message'=>'نشان موردنظر وجود ندارد.'];
    if ($existing['active']===$active) return ['ok'=>true,'definition'=>$existing,'changed'=>false];
    q('UPDATE badge_definitions SET active=?,updated_at=CURRENT_TIMESTAMP WHERE badge_key=?',[$active ? 1 : 0,$key]);
    badge_definitions_flush();
    $existing['active']=$active;
    badge_definition_audit($active ? 'enabled' : 'disabled',$existing);
    log_info('badges','define',$active ? 'Badge definition enabled' : 'Badge definition disabled',['badge_key'=>$key]);
    return ['ok'=>true,'definition'=>$existing,'changed'=>true];
}

/* A definition change is an operator decision, so it gets an audit row in the
   same generic table the engine uses. The subject is the definition, not an
   event, and the detail names what changed. */
function badge_definition_audit(string $change,array $definition): void {
    gamification_audit_log([
        'subject_type'=>'badge_definition','subject_id'=>null,'event_key'=>null,
        'action'=>'accepted','outcome'=>'success','actor_type'=>'admin','actor_id'=>null,
        'detail_json'=>[
            'change'=>$change,
            'badge_key'=>$definition['key'],
            'rules_version'=>$definition['rules_version'],
            'criteria'=>$definition['criteria'],
            'active'=>$definition['active'],
        ],
    ]);
}

// ------------------------------------------------------------------- engine

/* Registers the evaluator for every event type an active definition targets.
   A type with no badge keeps its existing handler set untouched, so
   `no_handler` still means what it meant before. The read is guarded because
   this runs during bootstrap, before the request's own try/catch. */
function badge_register_handlers(): void {
    try {
        $definitions=badge_definitions_active();
    } catch (Throwable $error) {
        log_exception($error,'badges','register',[],'warning');
        return;
    }
    foreach ($definitions as $definition) {
        $eventType=(string)($definition['criteria']['event_type'] ?? '');
        if (gamification_event_definition($eventType)===null) continue;
        gamification_handler_register($eventType,'badge_event_handler');
    }
}

/* The evaluator. It runs inside the engine's processing transaction and
   returns one of three answers: awarded keys, a skip because no definition
   targets this event type, or a skip because the threshold is not reached.
   A skip is a normal outcome and never fails the event. */
function badge_event_handler(array $event): array {
    $eventType=(string)$event['event_type'];
    $matching=array_values(array_filter(
        badge_definitions_active(),
        static fn(array $definition): bool => ($definition['criteria']['event_type'] ?? '')===$eventType
    ));
    if (!$matching) return ['skip'=>'no_badge_rule'];

    $userId=(int)$event['user_id'];
    $current=badge_metric_count($userId,$eventType,(int)$event['id']);
    $awarded=[];
    foreach ($matching as $definition) {
        if ($current<(int)($definition['criteria']['threshold'] ?? 0)) continue;
        if (badge_award($userId,$definition,$event)) $awarded[]=$definition['key'];
    }
    if (!$awarded) return ['skip'=>'criteria_not_met'];
    return ['badges'=>$awarded];
}

/* How many of this learner's events of one type count toward a condition.

   A verified fact counts once it has been accepted by the engine, whether a
   consumer acted on it or skipped it: a lesson completed while XP is disabled
   is still a completed lesson, and its event ends `skipped`. Only `processed`
   and `skipped` count, plus the event being processed right now (the claim is
   exclusive, so `id=?` names exactly this one). A failed event does not count
   until a retry succeeds, and a pending one has not been decided yet. */
function badge_metric_count(int $userId,string $eventType,?int $currentEventId=null): int {
    if ($userId<=0 || $eventType==='') return 0;
    return (int)q("SELECT COUNT(*) FROM gamification_events WHERE user_id=? AND event_type=? AND (status IN ('processed','skipped') OR id=?)",[
        $userId,
        $eventType,
        $currentEventId ?? 0,
    ])->fetchColumn();
}

/* Writes the award. The primary key (user_id,badge_key) is the duplicate
   guard: a replayed event, a retry or two concurrent workers collide here and
   the second write is a zero-row insert, not a second badge. */
function badge_award(int $userId,array $definition,array $event): bool {
    $eventId=isset($event['id']) ? (int)$event['id'] : null;
    $sql=db()->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'
        ? 'INSERT IGNORE INTO user_badges(user_id,badge_key,event_id,rule_version,awarded_by) VALUES (?,?,?,?,?)'
        : 'INSERT OR IGNORE INTO user_badges(user_id,badge_key,event_id,rule_version,awarded_by) VALUES (?,?,?,?,?)';
    $awarded=q($sql,[$userId,(string)$definition['key'],$eventId,(int)$definition['rules_version'],'system'])->rowCount()===1;
    gamification_audit_log([
        // A badge has no numeric id; the event that earned it is in the detail.
        // Putting the event id in subject_id made the trail read "badge 7".
        'subject_type'=>'badge','subject_id'=>null,'event_key'=>null,
        'action'=>$awarded ? 'accepted' : 'duplicate',
        'outcome'=>$awarded ? 'success' : 'duplicate',
        'actor_type'=>'system','actor_id'=>null,
        'correlation_id'=>(string)($event['correlation_id'] ?? ''),
        'detail_json'=>[
            'badge_key'=>(string)$definition['key'],
            'event_id'=>$eventId,
            'event_type'=>(string)($event['event_type'] ?? ''),
            'rule_version'=>(int)$definition['rules_version'],
        ],
    ]);
    if (!$awarded) {
        // Already earned. Not an error: the guard did its job. Logged at debug
        // so a repeated delivery can be counted without looking like a fault.
        log_debug('badges','award','Badge already earned',['badge_key'=>(string)$definition['key'],'event_id'=>$eventId,'user_id'=>$userId]);
        return false;
    }
    log_debug('badges','award','Badge recorded in the processing transaction',[
        'badge_key'=>(string)$definition['key'],
        'event_id'=>$eventId,
        'user_id'=>$userId,
        'rule_version'=>(int)$definition['rules_version'],
    ]);
    return true;
}

// ----------------------------------------------------------------- read model

/* Turns a query string into the filter array badge_list() expects. Only the
   shape is handled here; the meaning of each value is validated once, inside
   badge_list(), so a direct caller and an HTTP caller follow the same rules. */
function badge_list_filters(array $query): array {
    $filters=['status'=>'all','kind'=>'','key'=>'','page'=>1,'per_page'=>20];
    foreach (['status','kind','key'] as $name) {
        if (isset($query[$name]) && is_string($query[$name])) $filters[$name]=trim($query[$name]);
    }
    foreach (['page','per_page'] as $name) {
        if (!isset($query[$name]) || $query[$name]==='') continue;
        $value=filter_var($query[$name],FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if ($value===false) throw new InvalidArgumentException('شمارهٔ صفحه معتبر نیست.');
        $filters[$name]=$value;
    }
    return $filters;
}

/* The learner's own list. Definitions that are active, plus any definition the
   learner has already earned even if it was disabled afterwards: removing a
   badge from the catalogue must not erase the fact that it was earned. */
function badge_list(int $userId,array $filters=[]): array {
    $status=(string)($filters['status'] ?? 'all');
    if (!in_array($status,['all','earned','locked'],true)) throw new InvalidArgumentException('وضعیت فیلتر نشان معتبر نیست.');
    $kind=(string)($filters['kind'] ?? '');
    if ($kind!=='' && !in_array($kind,BADGE_KINDS,true)) throw new InvalidArgumentException('نوع فیلتر نشان معتبر نیست.');
    $onlyKey=(string)($filters['key'] ?? '');
    if ($onlyKey!=='' && !preg_match(BADGE_KEY_PATTERN,$onlyKey)) throw new InvalidArgumentException('کلید نشان معتبر نیست.');
    $page=max(1,(int)($filters['page'] ?? 1));
    $perPage=max(1,min(50,(int)($filters['per_page'] ?? 20)));

    $rows=q('SELECT d.*,ub.awarded_at FROM badge_definitions d'
        .' LEFT JOIN user_badges ub ON ub.badge_key=d.badge_key AND ub.user_id=?'
        .' WHERE d.active=1 OR ub.user_id IS NOT NULL'
        .' ORDER BY d.sort_order ASC,d.badge_key ASC',[$userId])->fetchAll();
    $definitions=array_map('badge_definition_decode',$rows);
    $awardedAt=[];
    foreach ($rows as $row) if (($row['awarded_at'] ?? null)!==null) $awardedAt[(string)$row['badge_key']]=(string)$row['awarded_at'];

    // One count per event type, not one per badge: two badges on the same fact
    // share the query.
    $counts=[];
    foreach ($definitions as $definition) {
        $eventType=(string)($definition['criteria']['event_type'] ?? '');
        if ($eventType==='' || array_key_exists($eventType,$counts)) continue;
        $counts[$eventType]=badge_metric_count($userId,$eventType);
    }

    $items=[];
    $earnedTotal=0;
    foreach ($definitions as $definition) {
        $earned=isset($awardedAt[$definition['key']]);
        if ($earned) $earnedTotal++;
        if ($kind!=='' && $definition['kind']!==$kind) continue;
        if ($onlyKey!=='' && $definition['key']!==$onlyKey) continue;
        if ($status==='earned' && !$earned) continue;
        if ($status==='locked' && $earned) continue;
        $target=(int)($definition['criteria']['threshold'] ?? 0);
        $current=$earned ? $target : min($target,$counts[(string)($definition['criteria']['event_type'] ?? '')] ?? 0);
        $items[]=[
            'key'=>$definition['key'],
            'title'=>$definition['title'],
            'description'=>$definition['description'],
            'kind'=>$definition['kind'],
            'category'=>$definition['category'],
            'rules_version'=>$definition['rules_version'],
            'earned'=>$earned,
            'awarded_at'=>$earned ? $awardedAt[$definition['key']] : null,
            'progress'=>[
                'current'=>$current,
                'target'=>$target,
                'percent'=>$target>0 ? (int)min(100,floor($current*100/$target)) : 0,
            ],
        ];
    }

    $pages=max(1,(int)ceil(count($items)/$perPage));
    $page=min($page,$pages);
    return [
        'items'=>array_slice($items,($page-1)*$perPage,$perPage),
        'counts'=>['total'=>count($definitions),'earned'=>$earnedTotal,'locked'=>count($definitions)-$earnedTotal],
        'page'=>$page,
        'pages'=>$pages,
        'per_page'=>$perPage,
    ];
}

/* The one-glance answer: how many, of which kind, and the most recent award. */
function badge_summary(int $userId): array {
    $rows=q('SELECT d.kind,ub.badge_key,ub.awarded_at,d.title FROM badge_definitions d'
        .' LEFT JOIN user_badges ub ON ub.badge_key=d.badge_key AND ub.user_id=?'
        .' WHERE d.active=1 OR ub.user_id IS NOT NULL',[$userId])->fetchAll();
    $byKind=array_fill_keys(BADGE_KINDS,0);
    $earned=0;
    $latest=null;
    foreach ($rows as $row) {
        $kind=(string)$row['kind'];
        if (!isset($byKind[$kind])) $byKind[$kind]=0;
        $byKind[$kind]++;
        if ($row['awarded_at']===null) continue;
        $earned++;
        if ($latest===null || (string)$row['awarded_at']>(string)$latest['awarded_at']) {
            $latest=['key'=>(string)$row['badge_key'],'title'=>(string)$row['title'],'awarded_at'=>(string)$row['awarded_at']];
        }
    }
    return ['total'=>count($rows),'earned'=>$earned,'locked'=>count($rows)-$earned,'by_kind'=>$byKind,'latest'=>$latest];
}

/* Counts for the operator diagnostics: which definitions exist, how many
   awards each has, and which ones target a type no handler consumes. */
function badge_stats(int $limit=20): array {
    $limit=max(1,min(100,$limit));
    $definitions=badge_definitions_all();
    $counts=[];
    foreach (q('SELECT badge_key,COUNT(*) AS total FROM user_badges GROUP BY badge_key')->fetchAll() as $row) {
        $counts[(string)$row['badge_key']]=(int)$row['total'];
    }
    $handled=array_flip(gamification_handler_types());
    $items=[];
    foreach ($definitions as $definition) {
        $eventType=(string)($definition['criteria']['event_type'] ?? '');
        $items[]=[
            'key'=>$definition['key'],
            'kind'=>$definition['kind'],
            'active'=>$definition['active'],
            'event_type'=>$eventType,
            'threshold'=>(int)($definition['criteria']['threshold'] ?? 0),
            'rules_version'=>$definition['rules_version'],
            'awards'=>$counts[$definition['key']] ?? 0,
            'has_handler'=>isset($handled[$eventType]),
        ];
    }
    return [
        'definitions'=>count($items),
        'active'=>count(array_filter($items,static fn(array $item): bool => $item['active'])),
        'awards'=>array_sum($counts),
        'items'=>array_slice($items,0,$limit),
    ];
}
