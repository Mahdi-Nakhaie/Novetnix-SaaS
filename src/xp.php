<?php
declare(strict_types=1);

/* The XP domain: the one place a learner's experience total is written.

   It is the first real consumer of the task 02 event engine, and it keeps the
   same rule the engine keeps: a module reports a verified fact, and the amount
   that fact is worth is decided here, from an approved configuration row — not
   from the module, not from a request, and not from a constant in a handler.

   Three things are deliberately absent:

   - No amount is hardcoded. A reward rule that is not active pays nothing, and
     every rule ships inactive because no per-event value has been approved.
     With the master switch off, the pipeline is live and honest: events are
     recorded, the handler answers "skip", and no XP moves.
   - No balance is stored. The total is SUM(amount) over the ledger, which is
     the simplest reliable projection on this database and cannot disagree with
     its own history.
   - No correction edits a row. An administrator may add a reasoned grant,
     which is a new ledger row; reversals wait for an approved policy. */

const XP_LEGACY_DIRECT_SOURCES = ['project','achievement'];

/* Events whose XP is already paid by the module that owns the fact. The event
   is still recorded (the engine records every fact), but the XP handler must
   never pay a second time — that is exactly the duplicate integration the
   ledger's unique keys are meant to catch, and skipping is cheaper than
   relying on the constraint to refuse a wrong design. */
const XP_HANDLED_EVENT_SOURCES = [
    'learning.lesson_completed'=>'lesson',
    'learning.quiz_passed'=>'quiz',
    'learning.course_completed'=>'course',
    'challenge.passed'=>'challenge',
    'dataset.imported'=>'dataset',
    'darycheh.completed'=>'darycheh',
    'community.post_published'=>'community',
    'community.reply_published'=>'community',
    // Registered so the handler can answer "the module already paid" instead of
    // the engine reporting a missing handler for a type we know about.
    'project.completed'=>'project',
];

/* The cache lives for one request, and a write bumps the generation so the
   same request sees the change immediately. Without this, a switch flipped
   mid-request would keep answering the old value — the exact bug a stale
   configuration cache produces in production. */
function xp_config_flush(): void {
    $GLOBALS['xp_config_generation']=($GLOBALS['xp_config_generation'] ?? 0)+1;
}

function xp_config_value(string $key,string $default=''): string {
    static $cache=[],$generation=-1;
    $current=(int)($GLOBALS['xp_config_generation'] ?? 0);
    if ($generation!==$current) { $cache=[]; $generation=$current; }
    if (array_key_exists($key,$cache)) return $cache[$key];
    $value=trim((string)q('SELECT svalue FROM gamification_config WHERE skey=?',[$key])->fetchColumn());
    return $cache[$key]=$value==='' ? $default : $value;
}

/* The master switch. Off means "the pipeline runs, nothing pays" — the state
   the product is in until the reward schedule is approved. */
function xp_rules_enabled(): bool {
    return xp_config_value('xp_rules_enabled','0')==='1';
}

/* The active rule for an event type, or null. A rule is only ever read while it
   is active, so withdrawing one stops future awards without touching history. */
function xp_rule_for(string $eventType,string $variant=''): ?array {
    $row=q('SELECT id,event_type,variant_key,xp_amount,rule_version,daily_cap,conditions_json FROM reward_rules WHERE event_type=? AND variant_key=? AND active=1 ORDER BY rule_version DESC LIMIT 1',[$eventType,$variant])->fetch();
    if (!$row) return null;
    $row['id']=(int)$row['id'];
    $row['xp_amount']=(int)$row['xp_amount'];
    $row['rule_version']=(int)$row['rule_version'];
    $row['daily_cap']=$row['daily_cap']===null ? null : (int)$row['daily_cap'];
    return $row;
}

// Every rule the operator can see, active or not, for the CLI and the tests.
function xp_rules_all(): array {
    return q('SELECT id,event_type,variant_key,xp_amount,active,rule_version,daily_cap,note,effective_from FROM reward_rules ORDER BY event_type,variant_key,rule_version DESC')->fetchAll();
}

/* How much of a rule's cap the learner has already used today. The ledger is
   the counter, so a cap can never drift from the awards it limits. */
function xp_rule_used_today(int $userId,int $ruleId): int {
    return (int)q('SELECT COALESCE(SUM(amount),0) FROM xp_transactions WHERE user_id=? AND rule_id=? AND created_at>=?',[$userId,$ruleId,gmdate('Y-m-d 00:00:00')])->fetchColumn();
}

// ---------------------------------------------------------------- the ledger

/* One row per award. The unique keys — (user, source, source_key) from the
   original ledger and (event_id) from task 03 — are what make a retried or
   duplicated award a zero-row write rather than a second credit. */
function xp_ledger_award(int $userId,string $source,string $sourceKey,int $amount,array $meta=[]): bool {
    if ($userId<=0 || $amount<=0 || $sourceKey==='') return false;
    if (!in_array($source,['project','achievement','lesson','quiz','course','challenge','dataset','darycheh','community','admin','backfill'],true)) return false;
    $label=mb_substr((string)($meta['label'] ?? ''),0,64);
    $eventId=isset($meta['event_id']) && $meta['event_id']!==null ? (int)$meta['event_id'] : null;
    $ruleId=isset($meta['rule_id']) && $meta['rule_id']!==null ? (int)$meta['rule_id'] : null;
    $ruleVersion=isset($meta['rule_version']) && $meta['rule_version']!==null ? (int)$meta['rule_version'] : null;
    $formulaVersion=isset($meta['formula_version']) && $meta['formula_version']!==null ? (int)$meta['formula_version'] : null;
    $reversalOf=isset($meta['reversal_of']) && $meta['reversal_of']!==null ? (int)$meta['reversal_of'] : null;
    $sql=db()->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'
        ? 'INSERT IGNORE INTO xp_transactions(user_id,source,source_key,amount,label,event_id,rule_id,rule_version,formula_version,reversal_of) VALUES (?,?,?,?,?,?,?,?,?,?)'
        : 'INSERT OR IGNORE INTO xp_transactions(user_id,source,source_key,amount,label,event_id,rule_id,rule_version,formula_version,reversal_of) VALUES (?,?,?,?,?,?,?,?,?,?)';
    return q($sql,[$userId,$source,$sourceKey,$amount,$label,$eventId,$ruleId,$ruleVersion,$formulaVersion,$reversalOf])->rowCount()===1;
}

function xp_total(int $userId): int {
    if ($userId<=0) return 0;
    return (int)q('SELECT COALESCE(SUM(amount),0) FROM xp_transactions WHERE user_id=?',[$userId])->fetchColumn();
}

function xp_summary(int $userId): array {
    $total=xp_total($userId);
    $level=xp_level_for($total);
    return [
        'xp'=>$total,
        'level'=>$level['level'],
        'floor'=>$level['floor'],
        'next'=>$level['next'],
        'remaining'=>$level['remaining'],
        'progress'=>$level['progress'],
        'formula_version'=>$level['formula_version'],
        'rules_enabled'=>xp_rules_enabled(),
    ];
}

/* The learner's own history, newest first. Every row can explain itself: the
   source, the label, the amount and the moment. */
function xp_history(int $userId,int $page=1,int $perPage=20): array {
    $perPage=max(1,min(50,$perPage));
    $page=max(1,$page);
    $total=(int)q('SELECT COUNT(*) FROM xp_transactions WHERE user_id=?',[$userId])->fetchColumn();
    $rows=q('SELECT id,source,source_key,amount,label,event_id,rule_id,rule_version,formula_version,reversal_of,created_at FROM xp_transactions WHERE user_id=? ORDER BY created_at DESC,id DESC LIMIT '.$perPage.' OFFSET '.min($page-1,10000)*$perPage,[$userId])->fetchAll();
    foreach ($rows as &$row) {
        $row['id']=(int)$row['id'];
        $row['amount']=(int)$row['amount'];
        $row['event_id']=$row['event_id']===null ? null : (int)$row['event_id'];
        $row['rule_id']=$row['rule_id']===null ? null : (int)$row['rule_id'];
    }
    unset($row);
    // `total` is the number of rows the pager pages through; `xp_total` is what
    // they add up to. Two different questions, so two different names.
    return ['items'=>$rows,'total'=>$total,'xp_total'=>xp_total($userId),'page'=>$page,'pages'=>max(1,(int)ceil($total/$perPage))];
}

/* The consistency check the brief asks for.

   The total is derived, so a balance cannot disagree with its own history. What
   can still go wrong is a row that cannot explain itself: an award that claims
   to come from an event but carries no event id, or an amount the constraints
   should have refused. Both are returned; an empty result is the healthy
   state. */
function xp_consistency_report(int $limit=50): array {
    $limit=max(1,min(500,$limit));
    $sources=implode(',',array_map(static fn(string $s): string => "'".$s."'",XP_LEGACY_DIRECT_SOURCES));
    return q('SELECT id,user_id,source,source_key,amount,event_id FROM xp_transactions'
        .' WHERE amount<=0 OR (event_id IS NULL AND source NOT IN ('.$sources.",'admin','backfill'))"
        .' ORDER BY id LIMIT '.$limit)->fetchAll();
}

// ------------------------------------------------------------ event handler

/* Attaches the XP handler to every event type this domain understands. The
   registry refuses an undeclared type, so this list can never name a type the
   engine does not know. Whether a type actually pays is decided by its rule,
   not by being registered. */
function xp_register_handlers(): void {
    foreach (array_keys(XP_HANDLED_EVENT_SOURCES) as $eventType) gamification_handler_register($eventType,'xp_event_handler');
}

/* The XP handler the engine calls for an eligible event.

   It runs inside the engine's processing transaction, so the ledger row, the
   level history and the event's terminal status commit together: a processed
   event can never exist without its XP effect, and a failed handler can never
   leave half an award behind.

   Returning ['skip' => reason] is the honest answer when no approved rule
   exists. The engine records the event as skipped/ineligible, which is
   visible in the diagnostics instead of being silently swallowed. */
function xp_event_handler(array $event): array {
    $eventType=(string)$event['event_type'];
    if (!isset(XP_HANDLED_EVENT_SOURCES[$eventType])) return ['skip'=>'unhandled_type'];
    $source=XP_HANDLED_EVENT_SOURCES[$eventType];
    if (in_array($source,XP_LEGACY_DIRECT_SOURCES,true)) return ['skip'=>'legacy_source'];
    if (!xp_rules_enabled()) return ['skip'=>'rules_disabled'];
    $rule=xp_rule_for($eventType);
    if ($rule===null || $rule['xp_amount']<=0) return ['skip'=>'no_active_rule'];
    $userId=(int)$event['user_id'];
    if ($rule['daily_cap']!==null && xp_rule_used_today($userId,$rule['id'])+$rule['xp_amount']>$rule['daily_cap']) return ['skip'=>'daily_cap'];
    $xpBefore=xp_total($userId);
    $awarded=xp_ledger_award($userId,$source,(string)$event['source_event_id'],$rule['xp_amount'],[
        'label'=>$eventType,
        'event_id'=>(int)$event['id'],
        'rule_id'=>$rule['id'],
        'rule_version'=>$rule['rule_version'],
        'formula_version'=>xp_level_formula_version(),
    ]);
    // A zero-row write means the ledger already holds this award — the second
    // guard doing its job. It is not an error and must not fail the event.
    if (!$awarded) {
        log_debug('xp','award','XP award already present',['event_id'=>(int)$event['id'],'event_type'=>$eventType,'user_id'=>$userId]);
        return ['skip'=>'already_awarded'];
    }
    $xpAfter=$xpBefore+$rule['xp_amount'];
    $transition=xp_level_history_record($userId,$xpBefore,$xpAfter,(int)$event['id']);
    record_activity_event($userId,'xp_awarded',['event_type'=>$eventType,'amount'=>$rule['xp_amount'],'rule_id'=>$rule['id'],'level'=>$transition['to'] ?? null]);
    log_info('xp','award','XP awarded',[
        'event_id'=>(int)$event['id'],
        'event_type'=>$eventType,
        'user_id'=>$userId,
        'amount'=>$rule['xp_amount'],
        'rule_id'=>$rule['id'],
        'xp_after'=>$xpAfter,
        'level_up'=>$transition!==[],
        'level'=>(int)($transition['to'] ?? 0),
    ]);
    return ['xp'=>$rule['xp_amount'],'rule_id'=>$rule['id'],'level_up'=>$transition!==[] ,'levels'=>$transition['levels'] ?? []];
}

// ------------------------------------------------- administrative adjustment

/* An administrator may add XP with a written reason. This is a grant, never an
   edit: it writes one ledger row of its own, records who asked and why in the
   audit trail, and leaves every earlier row untouched.

   A negative adjustment is refused, because a reversal policy has not been
   approved (open decision D-05). Refusing is safer than inventing one. */
function xp_admin_grant(int $userId,int $amount,string $reason,int $adminId,string $requestKey): array {
    if ($adminId<=0) throw new InvalidArgumentException('Authorization is required to adjust XP.');
    $admin=q("SELECT id FROM admin_accounts WHERE id=? AND status='active'",[$adminId])->fetch();
    if (!$admin) throw new InvalidArgumentException('Authorization is required to adjust XP.');
    $reason=trim($reason);
    if (mb_strlen($reason)<8) throw new InvalidArgumentException('دلیل اصلاح باید حداقل ۸ نویسه باشد.');
    if ($amount<=0) throw new InvalidArgumentException('مقدار اصلاح باید مثبت باشد؛ کسر XP نیازمند سیاست تأییدشدهٔ بازگشت است.');
    if ($amount>100000) throw new InvalidArgumentException('مقدار اصلاح بیش از سقف مجاز است.');
    $user=q('SELECT id FROM users WHERE id=?',[$userId])->fetch();
    if (!$user) throw new InvalidArgumentException('کاربر موردنظر وجود ندارد.');
    $requestKey=trim($requestKey);
    if (!preg_match('/^[A-Za-z0-9_-]{16,64}$/D',$requestKey)) throw new InvalidArgumentException('شناسهٔ درخواست معتبر نیست.');
    $sourceKey='admin:'.$requestKey;
    $xpBefore=xp_total($userId);
    $awarded=xp_ledger_award($userId,'admin',$sourceKey,$amount,[
        'label'=>'admin_grant',
        'formula_version'=>xp_level_formula_version(),
    ]);
    if (!$awarded) return ['granted'=>false,'already'=>true,'total'=>$xpBefore,'level'=>xp_level_for($xpBefore)];
    $xpAfter=$xpBefore+$amount;
    $transition=xp_level_history_record($userId,$xpBefore,$xpAfter,null);
    gamification_audit_log([
        'subject_type'=>'user','subject_id'=>$userId,
        'action'=>'accepted','outcome'=>'success','actor_type'=>'admin','actor_id'=>$adminId,
        'correlation_id'=>$requestKey,
        'detail_json'=>['kind'=>'xp_admin_grant','amount'=>$amount,'reason'=>$reason,'total_after'=>$xpAfter],
    ]);
    return ['granted'=>true,'already'=>false,'total'=>$xpAfter,'level'=>xp_level_for($xpAfter),'levels'=>$transition['levels'] ?? []];
}
