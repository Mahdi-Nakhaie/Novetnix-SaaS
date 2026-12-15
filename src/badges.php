<?php
declare(strict_types=1);

/* Badges: definitions, tiers, the evaluator and the learner's read model.

   Four rules shape this module:

   1. A badge is earned, never claimed. There is no request that writes an
      award. The only writer is badge_event_handler(), which the event engine
      calls on a fact it has already verified, inside the processing
      transaction. A learner cannot ask for a badge; they can only do the thing
      the badge describes.

   2. A condition is data, not code. A definition or a tier names an event type
      and a threshold, so a badge can be added, reworded or disabled without a
      deploy, and the evaluator never grows a branch per badge.

   3. A badge pays nothing. There is no xp or nexa column and no ledger write.
      A reward would be a product decision, and none is approved; when one is,
      it is added here deliberately rather than inferred.

   4. The current tier is derived. user_badge_tiers is append-only, so the
      highest earned tier_order is the answer and no second copy is stored.

   Five statuses stay distinct, because an approved name is not an approved
   condition: a definition row exists (created); catalog_active lists the
   approved identity; rule_approved records product approval of the condition;
   active is the operator switch; and a tier is only evaluated when all of them
   allow it. */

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

/* How a higher tier may be reached. Both approved shapes are implemented and
   selectable; the initial value is `unset`, which awards only a badge's entry
   tier and refuses every promotion that would need a policy decision. */
const BADGE_PROGRESSION_POLICIES = ['unset','sequential','direct'];

// ------------------------------------------------------------------ reading

/* A write bumps the generation so the same process sees it immediately. */
function badge_definitions_flush(): void {
    $GLOBALS['badge_definitions_generation']=($GLOBALS['badge_definitions_generation'] ?? 0)+1;
}

function badge_definitions_all(): array {
    return array_map('badge_definition_decode',q("SELECT * FROM badge_definitions ORDER BY sort_order ASC,badge_key ASC")->fetchAll());
}

/* Definitions the evaluator may award from: the identity is listed, the rule
   is approved and the operator has switched it on. Registration and evaluation
   both read this, so they cannot disagree. */
function badge_definitions_eligible(): array {
    $generation=(int)($GLOBALS['badge_definitions_generation'] ?? 0);
    if (isset($GLOBALS['badge_definitions_eligible']) && ($GLOBALS['badge_definitions_eligible_generation'] ?? -1)===$generation) {
        return $GLOBALS['badge_definitions_eligible'];
    }
    $rows=q("SELECT * FROM badge_definitions WHERE active=1 AND rule_approved=1 AND catalog_active=1 ORDER BY sort_order ASC,badge_key ASC")->fetchAll();
    $definitions=array_map('badge_definition_decode',$rows);
    $GLOBALS['badge_definitions_eligible']=$definitions;
    $GLOBALS['badge_definitions_eligible_generation']=$generation;
    return $definitions;
}

/* The definitions that participate in evaluation. Before the status split this
   meant `active = 1`; it now also requires the approved rule and the catalog
   entry, and the two are equal for a definition created through the old API.
   Kept as the module's public reading surface. */
function badge_definitions_active(): array {
    return badge_definitions_eligible();
}

function badge_definition_by_key(string $key): ?array {
    if (!preg_match(BADGE_KEY_PATTERN,$key)) return null;
    $row=q('SELECT * FROM badge_definitions WHERE badge_key=?',[$key])->fetch();
    return $row ? badge_definition_decode($row) : null;
}

/* A row as the rest of the module uses it: integers as integers and the
   condition as an array rather than a JSON string. */
function badge_definition_decode(array $row): array {
    $criteria=json_decode((string)($row['criteria_json'] ?? '{}'),true);
    return [
        'key'=>(string)$row['badge_key'],
        'title'=>(string)$row['title'],
        'title_en'=>(string)($row['title_en'] ?? ''),
        'description'=>(string)$row['description'],
        'description_en'=>(string)($row['description_en'] ?? ''),
        'kind'=>(string)$row['kind'],
        'category'=>(string)$row['category'],
        'criteria'=>is_array($criteria) ? $criteria : [],
        'rules_version'=>(int)$row['rules_version'],
        'active'=>(int)$row['active']===1,
        'catalog_active'=>(int)($row['catalog_active'] ?? 1)===1,
        'rule_approved'=>(int)($row['rule_approved'] ?? 0)===1,
        'sort_order'=>(int)$row['sort_order'],
        'created_at'=>(string)$row['created_at'],
        'updated_at'=>(string)$row['updated_at'],
    ];
}

/* The progression policy in force. Read from gamification_config so it can be
   changed without a deploy; the initial value is `unset`. */
function badge_progression_flush(): void {
    $GLOBALS['badge_progression_generation']=($GLOBALS['badge_progression_generation'] ?? 0)+1;
}

function badge_progression_policy(): string {
    $generation=(int)($GLOBALS['badge_progression_generation'] ?? 0);
    if (isset($GLOBALS['badge_progression_cache']) && ($GLOBALS['badge_progression_cache_generation'] ?? -1)===$generation) {
        return $GLOBALS['badge_progression_cache'];
    }
    $value=strtolower(trim((string)q("SELECT svalue FROM gamification_config WHERE skey='badge_progression_policy'")->fetchColumn()));
    if (!in_array($value,BADGE_PROGRESSION_POLICIES,true)) $value='unset';
    $GLOBALS['badge_progression_cache']=$value;
    $GLOBALS['badge_progression_cache_generation']=$generation;
    return $value;
}

// ------------------------------------------------------------- tier catalog

function badge_tier_catalog_all(): array {
    return array_map('badge_tier_decode',q('SELECT * FROM badge_tier_catalog ORDER BY tier_order ASC')->fetchAll());
}

function badge_tier_catalog_by_key(string $key): ?array {
    $row=q('SELECT * FROM badge_tier_catalog WHERE tier_key=?',[$key])->fetch();
    return $row ? badge_tier_decode($row) : null;
}

function badge_tier_decode(array $row): array {
    return [
        'key'=>(string)$row['tier_key'],
        'order'=>(int)$row['tier_order'],
        'title'=>(string)$row['title'],
        'title_en'=>(string)($row['title_en'] ?? ''),
        'description'=>(string)($row['description'] ?? ''),
        'description_en'=>(string)($row['description_en'] ?? ''),
        'active'=>(int)$row['active']===1,
    ];
}

/* A badge's configured tiers, with the catalog names and order joined in: the
   names live in one place and are never copied onto the relationship. */
function badge_tiers_for(string $badgeKey): array {
    $rows=q('SELECT t.*,c.tier_order,c.title,c.title_en,c.description AS catalog_description,c.description_en AS catalog_description_en,c.active AS catalog_active'
        .' FROM badge_tiers t JOIN badge_tier_catalog c ON c.tier_key=t.tier_key'
        .' WHERE t.badge_key=? ORDER BY c.tier_order ASC',[$badgeKey])->fetchAll();
    $tiers=[];
    foreach ($rows as $row) {
        $criteria=json_decode((string)$row['criteria_json'],true);
        $tiers[]=[
            'badge_key'=>(string)$row['badge_key'],
            'key'=>(string)$row['tier_key'],
            'order'=>(int)$row['tier_order'],
            'title'=>(string)$row['title'],
            'title_en'=>(string)($row['title_en'] ?? ''),
            'description'=>(string)($row['catalog_description'] ?? ''),
            'description_en'=>(string)($row['catalog_description_en'] ?? ''),
            'catalog_active'=>(int)($row['catalog_active'] ?? 1)===1,
            'criteria'=>is_array($criteria) ? $criteria : [],
            'rule_approved'=>(int)$row['rule_approved']===1,
            'active'=>(int)$row['active']===1,
            'rules_version'=>(int)$row['rules_version'],
        ];
    }
    return $tiers;
}

function badge_tier_row(string $badgeKey,string $tierKey): ?array {
    foreach (badge_tiers_for($badgeKey) as $tier) if ($tier['key']===$tierKey) return $tier;
    return null;
}

/* The event types any configured tier targets, used to register the evaluator.
   A badge with no tiers has nothing here; its legacy condition is registered
   from badge_definitions. */
function badge_tiers_event_types(): array {
    $types=[];
    foreach (q('SELECT DISTINCT t.criteria_json FROM badge_tiers t JOIN badge_definitions d ON d.badge_key=t.badge_key WHERE d.active=1 AND d.rule_approved=1 AND d.catalog_active=1')->fetchAll() as $row) {
        $criteria=json_decode((string)$row['criteria_json'],true);
        $eventType=is_array($criteria) ? (string)($criteria['event_type'] ?? '') : '';
        if ($eventType!=='') $types[$eventType]=true;
    }
    return array_keys($types);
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
    $titleEn=is_string($spec['title_en'] ?? null) ? trim($spec['title_en']) : '';
    if (mb_strlen($titleEn)>BADGE_TITLE_MAX) {
        return ['ok'=>false,'reason'=>'invalid_title_en','message'=>'عنوان انگلیسی بیش از حد بلند است.'];
    }
    $description=is_string($spec['description'] ?? null) ? trim($spec['description']) : '';
    if (mb_strlen($description)>BADGE_DESCRIPTION_MAX) {
        return ['ok'=>false,'reason'=>'invalid_description','message'=>'توضیح نشان بیش از حد بلند است.'];
    }
    $descriptionEn=is_string($spec['description_en'] ?? null) ? trim($spec['description_en']) : '';
    if (mb_strlen($descriptionEn)>BADGE_DESCRIPTION_MAX) {
        return ['ok'=>false,'reason'=>'invalid_description_en','message'=>'توضیح انگلیسی بیش از حد بلند است.'];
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
    // Backward compatibility: before the split, `active` was the only switch an
    // operator had, so creating an active definition keeps meaning "approved
    // and switched on". A caller that wants them apart says so explicitly.
    $ruleApproved=array_key_exists('rule_approved',$spec) ? (bool)$spec['rule_approved'] : $active;
    $catalogActive=array_key_exists('catalog_active',$spec) ? (bool)$spec['catalog_active'] : true;
    return ['ok'=>true,'definition'=>[
        'key'=>$key,
        'title'=>$title,
        'title_en'=>$titleEn,
        'description'=>$description,
        'description_en'=>$descriptionEn,
        'kind'=>$kind,
        'category'=>$category,
        'criteria'=>$criteria['criteria'],
        'rules_version'=>(int)$rulesVersion,
        'active'=>$active,
        'rule_approved'=>$ruleApproved,
        'catalog_active'=>$catalogActive,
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
    q('INSERT INTO badge_definitions(badge_key,title,title_en,description,description_en,kind,category,criteria_json,rules_version,active,catalog_active,rule_approved,sort_order) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)',[
        $definition['key'],
        $definition['title'],
        $definition['title_en'],
        $definition['description'],
        $definition['description_en'],
        $definition['kind'],
        $definition['category'],
        json_encode($definition['criteria'],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),
        $definition['rules_version'],
        $definition['active'] ? 1 : 0,
        $definition['catalog_active'] ? 1 : 0,
        $definition['rule_approved'] ? 1 : 0,
        $definition['sort_order'],
    ]);
    badge_definitions_flush();
    badge_definition_audit('created',$definition);
    log_info('badges','define','Badge definition created',['badge_key'=>$definition['key'],'active'=>$definition['active'],'rule_approved'=>$definition['rule_approved']]);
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
    q('UPDATE badge_definitions SET title=?,title_en=?,description=?,description_en=?,kind=?,category=?,criteria_json=?,rules_version=?,active=?,catalog_active=?,rule_approved=?,sort_order=?,updated_at=CURRENT_TIMESTAMP WHERE badge_key=?',[
        $definition['title'],
        $definition['title_en'],
        $definition['description'],
        $definition['description_en'],
        $definition['kind'],
        $definition['category'],
        json_encode($definition['criteria'],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),
        $definition['rules_version'],
        $definition['active'] ? 1 : 0,
        $definition['catalog_active'] ? 1 : 0,
        $definition['rule_approved'] ? 1 : 0,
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
   same generic table the engine uses. */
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
            'rule_approved'=>$definition['rule_approved'] ?? false,
        ],
    ]);
}

/* Creates or updates the association between one badge and one tier. The
   condition is validated here; it is not activated here. A new association
   starts unapproved and inactive, so adding the row cannot award anything. */
function badge_tier_save(string $badgeKey,string $tierKey,array $spec): array {
    $badge=badge_definition_by_key($badgeKey);
    if ($badge===null) return ['ok'=>false,'reason'=>'badge_not_found','message'=>'نشان موردنظر وجود ندارد.'];
    $catalogTier=badge_tier_catalog_by_key($tierKey);
    if ($catalogTier===null) return ['ok'=>false,'reason'=>'tier_not_found','message'=>'این سطح در کاتالوگ سطوح نیست.'];
    $criteria=badge_criteria_validate($spec['criteria'] ?? null);
    if (!$criteria['ok']) return $criteria;
    $existing=badge_tier_row($badgeKey,$tierKey);
    $active=array_key_exists('active',$spec) ? (bool)$spec['active'] : false;
    $ruleApproved=array_key_exists('rule_approved',$spec) ? (bool)$spec['rule_approved'] : $active;
    $rulesVersion=isset($spec['rules_version']) ? max(1,(int)$spec['rules_version']) : ($existing['rules_version'] ?? 1);
    $sortOrder=isset($spec['sort_order']) ? (int)$spec['sort_order'] : ($existing['order'] ?? $catalogTier['order']);
    if ($existing!==null && $existing['criteria']!==$criteria['criteria'] && !isset($spec['rules_version'])) $rulesVersion++;
    $json=json_encode($criteria['criteria'],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
    $sql=db()->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'
        ? 'INSERT INTO badge_tiers(badge_key,tier_key,criteria_json,rule_approved,active,rules_version,sort_order) VALUES (?,?,?,?,?,?,?) ON DUPLICATE KEY UPDATE criteria_json=VALUES(criteria_json),rule_approved=VALUES(rule_approved),active=VALUES(active),rules_version=VALUES(rules_version),sort_order=VALUES(sort_order),updated_at=CURRENT_TIMESTAMP'
        : 'INSERT INTO badge_tiers(badge_key,tier_key,criteria_json,rule_approved,active,rules_version,sort_order) VALUES (?,?,?,?,?,?,?) ON CONFLICT(badge_key,tier_key) DO UPDATE SET criteria_json=excluded.criteria_json,rule_approved=excluded.rule_approved,active=excluded.active,rules_version=excluded.rules_version,sort_order=excluded.sort_order,updated_at=CURRENT_TIMESTAMP';
    q($sql,[$badgeKey,$tierKey,$json,$ruleApproved ? 1 : 0,$active ? 1 : 0,$rulesVersion,$sortOrder]);
    gamification_audit_log([
        'subject_type'=>'badge_tier_definition','subject_id'=>null,'event_key'=>null,
        'action'=>'accepted','outcome'=>'success','actor_type'=>'admin','actor_id'=>null,
        'detail_json'=>['change'=>$existing===null ? 'created' : 'updated','badge_key'=>$badgeKey,'tier_key'=>$tierKey,'criteria'=>$criteria['criteria'],'active'=>$active,'rule_approved'=>$ruleApproved,'rules_version'=>$rulesVersion],
    ]);
    log_info('badges','tier_define',$existing===null ? 'Badge tier created' : 'Badge tier updated',[
        'badge_key'=>$badgeKey,'tier_key'=>$tierKey,'active'=>$active,'rule_approved'=>$ruleApproved,'rules_version'=>$rulesVersion,
    ]);
    return ['ok'=>true,'created'=>$existing===null,'tier'=>badge_tier_row($badgeKey,$tierKey)];
}

// ------------------------------------------------------------------ earned

/* The learner's earned tiers for one badge, lowest order first. This is the
   history: a row is written once and never updated or deleted. */
function badge_earned_tiers(int $userId,string $badgeKey): array {
    $rows=q('SELECT h.tier_key,h.tier_order,h.awarded_at,h.rule_version,c.title,c.title_en'
        .' FROM user_badge_tiers h LEFT JOIN badge_tier_catalog c ON c.tier_key=h.tier_key'
        .' WHERE h.user_id=? AND h.badge_key=? ORDER BY h.tier_order ASC',[$userId,$badgeKey])->fetchAll();
    $tiers=[];
    foreach ($rows as $row) {
        $tiers[]=[
            'key'=>(string)$row['tier_key'],
            'order'=>(int)$row['tier_order'],
            'title'=>(string)($row['title'] ?? ''),
            'title_en'=>(string)($row['title_en'] ?? ''),
            'awarded_at'=>(string)$row['awarded_at'],
            'rule_version'=>(int)$row['rule_version'],
        ];
    }
    return $tiers;
}

/* The current tier: the earned record with the highest award-time order. It is
   computed, never stored, so it cannot drift from the ledger. */
function badge_current_tier(int $userId,string $badgeKey): ?array {
    $tiers=badge_earned_tiers($userId,$badgeKey);
    if (!$tiers) return null;
    $current=$tiers[0];
    foreach ($tiers as $tier) if ($tier['order']>$current['order']) $current=$tier;
    return $current;
}

// ------------------------------------------------------------ award service

/* Awards one tier of one badge. This is the only function that writes
   user_badge_tiers, and it is never reachable from an HTTP request.

   Every refusal carries a machine-readable reason, so a caller can tell "the
   learner is not there yet" (criteria_not_met) from "the product has not
   approved this rule" (earning_rule_unapproved) from "a policy is missing"
   (progression_policy_unapproved). */
function badge_tier_award(int $userId,string $badgeKey,string $tierKey,int $metric,?int $eventId=null,?string $correlationId=null): array {
    if ($userId<=0) return badge_award_result(false,'user_not_found','کاربر مشخص نیست.');
    $user=q('SELECT id FROM users WHERE id=?',[$userId])->fetch();
    if (!$user) return badge_award_result(false,'user_not_found','کاربر موردنظر وجود ندارد.');
    $definition=badge_definition_by_key($badgeKey);
    if ($definition===null) return badge_award_result(false,'badge_not_found','نشان موردنظر وجود ندارد.');
    if (!$definition['catalog_active']) return badge_award_result(false,'badge_inactive','این نشان در فهرست رسمی نیست.');
    if (!$definition['rule_approved']) return badge_award_result(false,'earning_rule_unapproved','شرط کسب این نشان هنوز تأیید نشده است.');
    if (!$definition['active']) return badge_award_result(false,'earning_rule_inactive','شرط کسب این نشان فعال نیست.');
    $tier=badge_tier_row($badgeKey,$tierKey);
    if ($tier===null) return badge_award_result(false,'tier_not_assigned','این سطح به این نشان تخصیص داده نشده است.');
    if (!$tier['catalog_active']) return badge_award_result(false,'tier_not_found','این سطح در کاتالوگ فعال نیست.');
    if (!$tier['rule_approved']) return badge_award_result(false,'tier_rule_unapproved','شرط این سطح هنوز تأیید نشده است.');
    if (!$tier['active']) return badge_award_result(false,'tier_inactive','شرط این سطح فعال نیست.');

    $policy=badge_progression_policy();
    $progression=badge_tier_progression_check($userId,$badgeKey,$tier,$policy);
    if (!$progression['ok']) return badge_award_result(false,$progression['reason'],$progression['message']);

    $threshold=(int)($tier['criteria']['threshold'] ?? 0);
    if ($metric<$threshold) return badge_award_result(false,'criteria_not_met','شرط این سطح کامل نشده است.',['current'=>$metric,'target'=>$threshold]);

    if (badge_tier_earned($userId,$badgeKey,$tierKey)) return badge_award_result(false,'already_earned','این سطح قبلاً کسب شده است.');

    $pdo=db();
    $ownTransaction=!$pdo->inTransaction();
    if ($ownTransaction) $pdo->beginTransaction();
    try {
        // The badge-level row is written first so a learner who earns a tier
        // also holds the badge. Both inserts ignore a duplicate.
        $badgeSql=($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql' ? 'INSERT IGNORE' : 'INSERT OR IGNORE')
            .' INTO user_badges(user_id,badge_key,event_id,rule_version,awarded_by) VALUES (?,?,?,?,?)';
        $badgeCreated=q($badgeSql,[$userId,$badgeKey,$eventId,(int)$definition['rules_version'],'system'])->rowCount()===1;
        $tierSql=($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql' ? 'INSERT IGNORE' : 'INSERT OR IGNORE')
            .' INTO user_badge_tiers(user_id,badge_key,tier_key,tier_order,event_id,rule_version,awarded_by) VALUES (?,?,?,?,?,?,?)';
        $awarded=q($tierSql,[$userId,$badgeKey,$tierKey,(int)$tier['order'],$eventId,(int)$tier['rules_version'],'system'])->rowCount()===1;
        gamification_audit_log([
            'subject_type'=>'badge_tier','subject_id'=>null,'event_key'=>null,
            'action'=>$awarded ? 'accepted' : 'duplicate',
            'outcome'=>$awarded ? 'success' : 'duplicate',
            'actor_type'=>'system','actor_id'=>null,
            'correlation_id'=>$correlationId,
            'detail_json'=>['badge_key'=>$badgeKey,'tier_key'=>$tierKey,'tier_order'=>(int)$tier['order'],'event_id'=>$eventId,'rules_version'=>(int)$tier['rules_version']],
        ]);
        if ($ownTransaction) $pdo->commit();
        if (!$awarded) return badge_award_result(false,'already_earned','این سطح قبلاً کسب شده است.');
        log_debug('badges','tier_award','Tier recorded in the processing transaction',[
            'badge_key'=>$badgeKey,'tier_key'=>$tierKey,'tier_order'=>(int)$tier['order'],'event_id'=>$eventId,'user_id'=>$userId,'rules_version'=>(int)$tier['rules_version'],
        ]);
        return badge_award_result(true,'awarded','این سطح کسب شد.',[
            'tier_order'=>(int)$tier['order'],
            'rule_version'=>(int)$tier['rules_version'],
            // The badge-level row is new only the first time; a later tier must
            // not be reported as "the badge was awarded" again.
            'badge_created'=>$badgeCreated,
        ]);
    } catch (Throwable $error) {
        if ($ownTransaction && $pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
}

function badge_tier_earned(int $userId,string $badgeKey,string $tierKey): bool {
    return (bool)q('SELECT 1 FROM user_badge_tiers WHERE user_id=? AND badge_key=? AND tier_key=?',[$userId,$badgeKey,$tierKey])->fetchColumn();
}

/* Whether a tier may be reached under the current policy.
   `unset` awards only the badge's entry tier — the lowest order the operator
   configured — because that needs no decision about skipping. Any higher tier
   is refused until sequential-versus-direct is approved. */
function badge_tier_progression_check(int $userId,string $badgeKey,array $tier,string $policy): array {
    $orders=[];
    foreach (badge_tiers_for($badgeKey) as $configured) $orders[]=$configured['order'];
    if (!$orders) return ['ok'=>false,'reason'=>'tier_not_assigned','message'=>'این سطح به این نشان تخصیص داده نشده است.'];
    sort($orders);
    $entryOrder=$orders[0];
    $order=(int)$tier['order'];
    if ($order<=$entryOrder) return ['ok'=>true,'reason'=>'','message'=>''];
    if ($policy==='unset') return ['ok'=>false,'reason'=>'progression_policy_unapproved','message'=>'سیاست ارتقای سطح هنوز تأیید نشده است.'];
    if ($policy==='sequential') {
        $previous=null;
        foreach ($orders as $candidate) { if ($candidate>=$order) break; $previous=$candidate; }
        if ($previous!==null) {
            $earned=(int)q('SELECT COUNT(*) FROM user_badge_tiers WHERE user_id=? AND badge_key=? AND tier_order=?',[$userId,$badgeKey,$previous])->fetchColumn();
            if ($earned===0) return ['ok'=>false,'reason'=>'tier_not_earned','message'=>'سطح پیشین این نشان کسب نشده است.'];
        }
    }
    return ['ok'=>true,'reason'=>'','message'=>''];
}

function badge_award_result(bool $ok,string $reason,string $message,array $extra=[]): array {
    return array_merge(['ok'=>$ok,'reason'=>$reason,'message'=>$message],$extra);
}

// ------------------------------------------------------------------- engine

/* Registers the evaluator for every event type an eligible definition targets,
   through its legacy condition or through one of its configured tiers. A type
   no badge targets keeps its existing handler set, so `no_handler` still means
   what it meant before. The read is guarded because this runs during
   bootstrap, before the request's own try/catch. */
function badge_register_handlers(): void {
    try {
        $definitions=badge_definitions_eligible();
        $tierTypes=badge_tiers_event_types();
    } catch (Throwable $error) {
        log_exception($error,'badges','register',[],'warning');
        return;
    }
    $types=[];
    foreach ($definitions as $definition) {
        $eventType=(string)($definition['criteria']['event_type'] ?? '');
        if ($eventType!=='') $types[$eventType]=true;
    }
    foreach ($tierTypes as $eventType) $types[(string)$eventType]=true;
    foreach (array_keys($types) as $eventType) badge_register_event_type((string)$eventType);
}

/* One registration point for the badge consumer. The registry refuses an
   undeclared type, and this is the only place that can pass one. */
function badge_register_event_type(string $eventType): void {
    if (gamification_event_definition($eventType)===null) return;
    gamification_handler_register($eventType,'badge_event_handler');
}

/* The evaluator. It runs inside the engine's processing transaction and
   returns the badges and tiers it awarded, or a skip when nothing applied. A
   skip is a normal outcome and never fails the event. */
function badge_event_handler(array $event): array {
    $eventType=(string)$event['event_type'];
    $userId=(int)$event['user_id'];
    $eventId=isset($event['id']) ? (int)$event['id'] : null;
    $correlationId=(string)($event['correlation_id'] ?? '');
    $current=badge_metric_count($userId,$eventType,$eventId);

    $awardedBadges=[];
    $awardedTiers=[];
    $skips=[];

    foreach (badge_definitions_eligible() as $definition) {
        $tiers=badge_tiers_for((string)$definition['key']);
        if ($tiers) {
            foreach ($tiers as $tier) {
                if ((string)($tier['criteria']['event_type'] ?? '')!==$eventType) continue;
                $result=badge_tier_award($userId,(string)$definition['key'],(string)$tier['key'],$current,$eventId,$correlationId);
                if ($result['ok']) {
                    $awardedTiers[]=['badge_key'=>(string)$definition['key'],'tier_key'=>(string)$tier['key'],'tier_order'=>(int)$tier['order']];
                    if (!empty($result['badge_created'])) $awardedBadges[(string)$definition['key']]=true;
                } elseif ($result['reason']!=='already_earned') {
                    $skips[(string)$result['reason']]=true;
                }
            }
            continue;
        }
        // Legacy: a definition with no tiers keeps its single condition.
        if ((string)($definition['criteria']['event_type'] ?? '')!==$eventType) continue;
        if ($current<(int)($definition['criteria']['threshold'] ?? 0)) { $skips['criteria_not_met']=true; continue; }
        if (badge_award($userId,$definition,$event)) $awardedBadges[(string)$definition['key']]=true;
    }

    if (!$awardedBadges && !$awardedTiers) {
        if (array_key_exists('progression_policy_unapproved',$skips)) return ['skip'=>'progression_policy_unapproved'];
        return ['skip'=>$skips ? (string)array_key_first($skips) : 'no_badge_rule'];
    }
    $out=['badges'=>array_keys($awardedBadges)];
    if ($awardedTiers) $out['tiers']=$awardedTiers;
    return $out;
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

/* Writes the badge-level award for a definition with no tiers. The primary key
   (user_id,badge_key) is the duplicate guard: a replayed event, a retry or two
   concurrent workers collide here and the second write is a zero-row insert. */
function badge_award(int $userId,array $definition,array $event): bool {
    $eventId=isset($event['id']) ? (int)$event['id'] : null;
    $sql=db()->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'
        ? 'INSERT IGNORE INTO user_badges(user_id,badge_key,event_id,rule_version,awarded_by) VALUES (?,?,?,?,?)'
        : 'INSERT OR IGNORE INTO user_badges(user_id,badge_key,event_id,rule_version,awarded_by) VALUES (?,?,?,?,?)';
    $awarded=q($sql,[$userId,(string)$definition['key'],$eventId,(int)$definition['rules_version'],'system'])->rowCount()===1;
    gamification_audit_log([
        // A badge has no numeric id; the event that earned it is in the detail.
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

/* Every configured tier, grouped by badge, for the whole page. */
function badge_tiers_by_badge(): array {
    $tiers=[];
    foreach (q('SELECT t.badge_key,t.tier_key,t.criteria_json,t.rule_approved,t.active,t.rules_version,c.tier_order,c.title,c.title_en,c.active AS catalog_active'
        .' FROM badge_tiers t JOIN badge_tier_catalog c ON c.tier_key=t.tier_key ORDER BY c.tier_order ASC')->fetchAll() as $row) {
        $criteria=json_decode((string)$row['criteria_json'],true);
        $tiers[(string)$row['badge_key']][]=[
            'key'=>(string)$row['tier_key'],
            'order'=>(int)$row['tier_order'],
            'title'=>(string)$row['title'],
            'title_en'=>(string)($row['title_en'] ?? ''),
            'catalog_active'=>(int)$row['catalog_active']===1,
            'rule_approved'=>(int)$row['rule_approved']===1,
            'active'=>(int)$row['active']===1,
            'criteria'=>is_array($criteria) ? $criteria : [],
        ];
    }
    return $tiers;
}

/* One learner's earned tiers, grouped by badge, lowest order first. */
function badge_earned_tiers_by_badge(int $userId): array {
    $tiers=[];
    foreach (q('SELECT h.badge_key,h.tier_key,h.tier_order,h.awarded_at,h.rule_version,c.title,c.title_en'
        .' FROM user_badge_tiers h LEFT JOIN badge_tier_catalog c ON c.tier_key=h.tier_key'
        .' WHERE h.user_id=? ORDER BY h.tier_order ASC',[$userId])->fetchAll() as $row) {
        $tiers[(string)$row['badge_key']][]=[
            'key'=>(string)$row['tier_key'],
            'order'=>(int)$row['tier_order'],
            'title'=>(string)($row['title'] ?? ''),
            'title_en'=>(string)($row['title_en'] ?? ''),
            'awarded_at'=>(string)$row['awarded_at'],
            'rule_version'=>(int)$row['rule_version'],
        ];
    }
    return $tiers;
}

/* The learner's event count per event type any listed badge cares about. One
   query per distinct type, shared by every badge that targets it. */
function badge_event_counts(int $userId,array $definitions,array $tiersByBadge): array {
    $counts=[];
    foreach ($definitions as $definition) {
        $eventTypes=[(string)($definition['criteria']['event_type'] ?? '')];
        foreach ($tiersByBadge[$definition['key']] ?? [] as $tier) $eventTypes[]=(string)($tier['criteria']['event_type'] ?? '');
        foreach ($eventTypes as $eventType) {
            if ($eventType==='' || array_key_exists($eventType,$counts)) continue;
            $counts[$eventType]=badge_metric_count($userId,$eventType);
        }
    }
    return $counts;
}

/* The learner's own list. A definition is visible when its identity is in the
   catalog, when it is switched on, or when the learner already earned it: a
   disabled badge a learner holds is still theirs. */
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
        .' WHERE d.catalog_active=1 OR d.active=1 OR ub.user_id IS NOT NULL'
        .' ORDER BY d.sort_order ASC,d.badge_key ASC',[$userId])->fetchAll();
    $definitions=array_map('badge_definition_decode',$rows);
    $awardedAt=[];
    foreach ($rows as $row) if (($row['awarded_at'] ?? null)!==null) $awardedAt[(string)$row['badge_key']]=(string)$row['awarded_at'];

    // Tiers, earned tiers and counts are loaded once for the page, not once
    // per badge, and each by its own function.
    $tiersByBadge=badge_tiers_by_badge();
    $earnedTiersByBadge=badge_earned_tiers_by_badge($userId);
    $counts=badge_event_counts($userId,$definitions,$tiersByBadge);

    $items=[];
    $earnedTotal=0;
    foreach ($definitions as $definition) {
        $earned=isset($awardedAt[$definition['key']]);
        if ($earned) $earnedTotal++;
        if ($kind!=='' && $definition['kind']!==$kind) continue;
        if ($onlyKey!=='' && $definition['key']!==$onlyKey) continue;
        if ($status==='earned' && !$earned) continue;
        if ($status==='locked' && $earned) continue;
        $items[]=badge_list_item($definition,$earned,$awardedAt[$definition['key']] ?? null,$tiersByBadge[$definition['key']] ?? [],$earnedTiersByBadge[$definition['key']] ?? [],$counts);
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

/* One badge as the API returns it. `progress` is a real figure for a legacy
   single-condition badge and `null` once the badge has tiers: no tier
   threshold is approved, and a percentage would be invented. */
function badge_list_item(array $definition,bool $earned,?string $awardedAt,array $tiers,array $earnedTiers,array $counts): array {
    $currentTier=null;
    foreach ($earnedTiers as $tier) if ($currentTier===null || $tier['order']>$currentTier['order']) $currentTier=$tier;
    $earnedKeys=[];
    foreach ($earnedTiers as $tier) $earnedKeys[$tier['key']]=true;
    $availableTiers=[];
    foreach ($tiers as $tier) {
        $availableTiers[]=[
            'key'=>$tier['key'],
            'order'=>$tier['order'],
            'title'=>$tier['title'],
            'title_en'=>$tier['title_en'],
            'earned'=>isset($earnedKeys[$tier['key']]),
        ];
    }
    $progress=null;
    // A figure is returned only when a condition exists to measure. A catalog
    // identity whose rule is not approved has no target, so it reports null
    // rather than a misleading zero out of zero.
    $conditionMet=$tiers || (string)($definition['criteria']['event_type'] ?? '')!=='';
    if ($conditionMet && !$tiers) {
        $target=(int)($definition['criteria']['threshold'] ?? 0);
        $current=$earned ? $target : min($target,$counts[(string)($definition['criteria']['event_type'] ?? '')] ?? 0);
        $progress=['current'=>$current,'target'=>$target,'percent'=>$target>0 ? (int)min(100,floor($current*100/$target)) : 0];
    }
    return [
        'key'=>$definition['key'],
        'title'=>$definition['title'],
        'title_en'=>$definition['title_en'],
        'description'=>$definition['description'],
        'description_en'=>$definition['description_en'],
        'kind'=>$definition['kind'],
        'category'=>$definition['category'],
        'rules_version'=>$definition['rules_version'],
        'catalog_active'=>$definition['catalog_active'],
        'earned'=>$earned,
        'awarded_at'=>$earned ? $awardedAt : null,
        'current_tier'=>$currentTier,
        'earned_tiers'=>$earnedTiers,
        'available_tiers'=>$availableTiers,
        'progress'=>$progress,
    ];
}

/* The one-glance answer: how many, of which kind, the most recent award and
   how the learner's earned badges are spread across the tier catalog. */
function badge_summary(int $userId): array {
    $rows=q('SELECT d.badge_key,d.kind,ub.awarded_at,d.title FROM badge_definitions d'
        .' LEFT JOIN user_badges ub ON ub.badge_key=d.badge_key AND ub.user_id=?'
        .' WHERE d.catalog_active=1 OR d.active=1 OR ub.user_id IS NOT NULL',[$userId])->fetchAll();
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
    $catalog=badge_tier_catalog_all();
    $byTier=[];
    foreach ($catalog as $tier) $byTier[$tier['key']]=0;
    $byTier['none']=0;
    $highest=[];
    foreach (q('SELECT badge_key,tier_order FROM user_badge_tiers WHERE user_id=?',[$userId])->fetchAll() as $row) {
        $badge=(string)$row['badge_key'];
        if (!isset($highest[$badge]) || (int)$row['tier_order']>$highest[$badge]) $highest[$badge]=(int)$row['tier_order'];
    }
    foreach ($rows as $row) {
        if ($row['awarded_at']===null) continue;
        $order=$highest[(string)$row['badge_key']] ?? null;
        $matched='none';
        if ($order!==null) foreach ($catalog as $tier) if ($tier['order']===$order) $matched=$tier['key'];
        $byTier[$matched]=($byTier[$matched] ?? 0)+1;
    }
    return ['total'=>count($rows),'earned'=>$earned,'locked'=>count($rows)-$earned,'by_kind'=>$byKind,'by_tier'=>$byTier,'latest'=>$latest];
}

/* Counts for the operator diagnostics: which definitions exist, how many
   awards each has, which tiers it uses and whether anything consumes its
   events. */
function badge_stats(int $limit=20): array {
    $limit=max(1,min(100,$limit));
    $definitions=badge_definitions_all();
    $counts=[];
    foreach (q('SELECT badge_key,COUNT(*) AS total FROM user_badges GROUP BY badge_key')->fetchAll() as $row) {
        $counts[(string)$row['badge_key']]=(int)$row['total'];
    }
    $tierCounts=[];
    foreach (q('SELECT badge_key,COUNT(*) AS total FROM badge_tiers GROUP BY badge_key')->fetchAll() as $row) {
        $tierCounts[(string)$row['badge_key']]=(int)$row['total'];
    }
    $earnedTierCounts=[];
    foreach (q('SELECT badge_key,COUNT(*) AS total FROM user_badge_tiers GROUP BY badge_key')->fetchAll() as $row) {
        $earnedTierCounts[(string)$row['badge_key']]=(int)$row['total'];
    }
    $handled=array_flip(gamification_handler_types());
    $items=[];
    foreach ($definitions as $definition) {
        $eventType=(string)($definition['criteria']['event_type'] ?? '');
        $items[]=[
            'key'=>$definition['key'],
            'kind'=>$definition['kind'],
            'active'=>$definition['active'],
            'rule_approved'=>$definition['rule_approved'],
            'catalog_active'=>$definition['catalog_active'],
            'event_type'=>$eventType,
            'threshold'=>(int)($definition['criteria']['threshold'] ?? 0),
            'rules_version'=>$definition['rules_version'],
            'tiers'=>$tierCounts[$definition['key']] ?? 0,
            'awards'=>$counts[$definition['key']] ?? 0,
            'earned_tiers'=>$earnedTierCounts[$definition['key']] ?? 0,
            'has_handler'=>isset($handled[$eventType]),
        ];
    }
    return [
        'definitions'=>count($items),
        'active'=>count(array_filter($items,static fn(array $item): bool => $item['active'])),
        'awards'=>array_sum($counts),
        'earned_tiers'=>array_sum($earnedTierCounts),
        'progression_policy'=>badge_progression_policy(),
        'items'=>array_slice($items,0,$limit),
    ];
}

// ------------------------------------------------------- featured badges

/* The approved specialist badges a learner may feature on the public skill
   profile. Read from the catalog seed, which is the single list of those seven
   identities; a badge outside it is never selectable. */
function badge_specialist_keys(): array {
    $keys=[];
    foreach ((gamification_catalog_definitions()['badges'] ?? []) as $badge) {
        $key=(string)($badge['badge_key'] ?? '');
        if ($key!=='') $keys[]=$key;
    }
    return $keys;
}

/* Earned specialist badges of one learner, with their current featured state.
   A candidate exists only because the learner already holds the user_badges
   row, so "only earned badges are selectable" is structural rather than a UI
   rule. */
function badge_featured_candidates(int $userId): array {
    $keys=badge_specialist_keys();
    if (!$keys || $userId<=0) return [];
    $marks=implode(',',array_fill(0,count($keys),'?'));
    $rows=q('SELECT d.badge_key,d.title,d.title_en,d.sort_order,ub.awarded_at,ub.featured_order'
        .' FROM user_badges ub JOIN badge_definitions d ON d.badge_key=ub.badge_key AND d.kind=\'badge\' AND d.catalog_active=1'
        .' WHERE ub.user_id=? AND ub.badge_key IN ('.$marks.')'
        .' ORDER BY CASE WHEN ub.featured_order IS NULL THEN 1 ELSE 0 END,ub.featured_order,d.sort_order,d.badge_key',
        array_merge([$userId],$keys))->fetchAll();
    $items=[];
    foreach ($rows as $row) {
        $items[]=[
            'key'=>(string)$row['badge_key'],
            'title'=>(string)$row['title'],
            'title_en'=>(string)$row['title_en'],
            'awarded_at'=>(string)$row['awarded_at'],
            'featured_order'=>$row['featured_order']===null ? null : (int)$row['featured_order'],
            'featured'=>$row['featured_order']!==null,
        ];
    }
    return $items;
}

/* The learner's featured badges in display order — what a public profile shows. */
function badge_featured_list(int $userId): array {
    $featured=array_values(array_filter(badge_featured_candidates($userId),static fn(array $item): bool=>$item['featured']));
    usort($featured,static fn(array $a,array $b): int=>$a['featured_order']<=>$b['featured_order']);
    return array_map(static fn(array $item): array=>[
        'key'=>$item['key'],
        'title'=>$item['title'],
        'title_en'=>$item['title_en'],
        'awarded_at'=>$item['awarded_at'],
        'order'=>$item['featured_order'],
    ],$featured);
}

function badge_selection_result(bool $ok,string $reason,string $message,array $extra=[]): array {
    return array_merge(['ok'=>$ok,'reason'=>$reason,'message'=>$message,'selected'=>[]],$extra);
}

/* Saves the public selection and its order. `$keys` is the ordered list of
   badge slugs (first is shown first). Only an earned specialist badge of this
   learner is accepted; an unearned key is refused rather than ignored. The
   whole change is one transaction, so the order can never be half-written. */
function badge_selection_save(int $userId,array $keys): array {
    if ($userId<=0 || !q('SELECT id FROM users WHERE id=?',[$userId])->fetch()) {
        return badge_selection_result(false,'user_not_found','کاربر موردنظر وجود ندارد.');
    }
    $saved=badge_featured_list($userId);
    $cleaned=[]; $seen=[];
    foreach ($keys as $key) {
        if (!is_string($key)) return badge_selection_result(false,'invalid_key','کلید نشان منتخب معتبر نیست.',['selected'=>$saved]);
        $key=trim($key);
        if ($key==='') continue;
        if (!preg_match(BADGE_KEY_PATTERN,$key)) return badge_selection_result(false,'invalid_key','کلید نشان منتخب معتبر نیست.',['selected'=>$saved]);
        if (isset($seen[$key])) return badge_selection_result(false,'duplicate_key','یک نشان نمی‌تواند دو بار انتخاب شود.',['selected'=>$saved]);
        $seen[$key]=true;
        $cleaned[]=$key;
    }
    $specialists=array_flip(badge_specialist_keys());
    if (count($cleaned)>count($specialists)) {
        return badge_selection_result(false,'too_many','حداکثر '.fa(count($specialists)).' نشان می‌تواند انتخاب شود.',['selected'=>$saved]);
    }
    $earned=[];
    foreach (badge_featured_candidates($userId) as $candidate) $earned[$candidate['key']]=true;
    foreach ($cleaned as $key) {
        if (!isset($specialists[$key])) return badge_selection_result(false,'not_selectable','این نشان قابل انتخاب در پروفایل نیست.',['selected'=>$saved]);
        if (!isset($earned[$key])) return badge_selection_result(false,'not_earned','فقط نشان‌های کسب‌شده قابل انتخاب هستند.',['selected'=>$saved]);
    }
    $pdo=db();
    $own=!$pdo->inTransaction();
    if ($own) $pdo->beginTransaction();
    try {
        q('UPDATE user_badges SET featured_order=NULL WHERE user_id=? AND featured_order IS NOT NULL',[$userId]);
        foreach ($cleaned as $index=>$key) {
            $updated=q('UPDATE user_badges SET featured_order=? WHERE user_id=? AND badge_key=?',[$index+1,$userId,$key]);
            if ($updated->rowCount()!==1) {
                if ($own && $pdo->inTransaction()) $pdo->rollBack();
                return badge_selection_result(false,'not_earned','فقط نشان‌های کسب‌شده قابل انتخاب هستند.',['selected'=>$saved]);
            }
        }
        if ($own) $pdo->commit();
    } catch (Throwable $error) {
        if ($own && $pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
    log_info('badges','selection','Featured badges saved',['user_id'=>$userId,'count'=>count($cleaned)]);
    return badge_selection_result(true,'saved','نشان‌های منتخب ذخیره شد.',['selected'=>badge_featured_list($userId)]);
}
