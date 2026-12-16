<?php
declare(strict_types=1);

/* The automatic global Skill Medal engine.

   The score is evidence-based, not activity-based. Only three verified domain
   records may enter the evidence ledger: an assessment receipt validated by
   lp_grant(), a submitted quiz result, and a completed Darycheh evaluation.
   XP, NEXA, badges and login frequency are never read here.

   The policy is data, not scattered constants. One active row supplies the
   category weights, rank thresholds and minimum evidence counts. Scores and
   promotions are calculated and written on the server inside the event
   handler's transaction; a repeated event or evidence key cannot score twice. */

const MEDAL_EVIDENCE_CATEGORIES=['project','assessment','challenge'];
/* The policy weights cover the three evidence categories plus the consistency
   component calculated from those same verified signals. */
const MEDAL_WEIGHT_CATEGORIES=['project','assessment','challenge','consistency'];

function medal_policy_decode(array $row): array {
    $decode=static function(mixed $value): array {
        $decoded=is_string($value) ? json_decode($value,true) : $value;
        return is_array($decoded) ? $decoded : [];
    };
    return [
        'version'=>(int)$row['policy_version'],
        'weights'=>$decode($row['weights_json'] ?? []),
        'thresholds'=>$decode($row['thresholds_json'] ?? []),
        'requirements'=>$decode($row['requirements_json'] ?? []),
    ];
}

/* The only source of weights, thresholds, minimum evidence and consistency
   rules is an active row in medal_evaluation_policies. The seeded version 1 is
   proposed and inactive until product approval, so there is deliberately no
   code fallback: without an approved active policy the engine does nothing. */
function medal_policy_active(): ?array {
    $sql='SELECT * FROM medal_evaluation_policies WHERE active=1 ORDER BY policy_version DESC LIMIT 1';
    if (db()->inTransaction() && db()->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql') $sql.=' LOCK IN SHARE MODE';
    $row=q($sql)->fetch();
    return $row ? medal_policy_decode($row) : null;
}

/* A new policy is a new row. Old score changes and promotions keep the version
   they were calculated under, so changing a threshold never rewrites history. */
function medal_policy_save(array $weights,array $thresholds,array $requirements): array {
    $ranks=array_column(medal_ranks_active(),'key');
    $weightSum=0;
    foreach (MEDAL_WEIGHT_CATEGORIES as $category) {
        $value=$weights[$category] ?? null;
        if (!is_numeric($value) || (float)$value<0) return medal_result(false,'invalid_policy','وزن یکی از دسته‌های سیاست معتبر نیست.');
        $weightSum+=(float)$value;
    }
    if (abs($weightSum-100.0)>0.001) return medal_result(false,'invalid_policy','مجموع وزن‌های سیاست باید ۱۰۰ باشد.');
    foreach ($ranks as $index=>$rankKey) {
        if (!isset($thresholds[$rankKey]) || !is_numeric($thresholds[$rankKey])) return medal_result(false,'invalid_policy','آستانهٔ یکی از رتبه‌ها معتبر نیست.');
        if ($index>0) {
            $previous=$ranks[$index-1];
            if ((float)$thresholds[$rankKey]<=(float)$thresholds[$previous] || (float)$thresholds[$rankKey]>100) return medal_result(false,'invalid_policy','آستانه‌های رتبه‌ها باید صعودی و حداکثر ۱۰۰ باشند.');
        } elseif ((float)$thresholds[$rankKey]!==0.0) {
            return medal_result(false,'invalid_policy','آستانهٔ رتبهٔ آغازین باید صفر باشد.');
        }
    }
    foreach ($ranks as $index=>$rankKey) {
        if ($index===0) continue;
        $need=$requirements[$rankKey] ?? null;
        if (!is_array($need)) return medal_result(false,'invalid_policy','حداقل شواهد یکی از رتبه‌ها معتبر نیست.');
        foreach (MEDAL_EVIDENCE_CATEGORIES as $category) {
            if (!isset($need[$category]) || !is_int($need[$category]) || $need[$category]<0) return medal_result(false,'invalid_policy','حداقل شواهد یکی از دسته‌ها معتبر نیست.');
        }
    }
    $pdo=db(); $own=!$pdo->inTransaction();
    if ($own) $pdo->beginTransaction();
    try {
        $version=(int)q('SELECT COALESCE(MAX(policy_version),0)+1 FROM medal_evaluation_policies')->fetchColumn();
        q('UPDATE medal_evaluation_policies SET active=0');
        q('INSERT INTO medal_evaluation_policies(policy_version,weights_json,thresholds_json,requirements_json,active) VALUES (?,?,?,?,1)',[
            $version,
            json_encode(array_intersect_key($weights,array_flip(MEDAL_WEIGHT_CATEGORIES)),JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),
            json_encode($thresholds,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),
            json_encode($requirements,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),
        ]);
        if ($own) $pdo->commit();
    } catch (Throwable $error) {
        if ($own && $pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
    return medal_result(true,'saved','سیاست امتیاز مهارت ذخیره شد.',['version'=>$version]);
}

// ------------------------------------------------------------------ evidence

function medal_evidence_validate(int $userId,string $category,string $sourceType,string $sourceId,float $score,float $complexity,string $evidenceAt): ?string {
    if ($userId<=0 || !q('SELECT 1 FROM users WHERE id=?',[$userId])->fetchColumn()) return 'user_not_found';
    if (!in_array($category,MEDAL_EVIDENCE_CATEGORIES,true)) return 'invalid_category';
    // Source types are machine identifiers from the adapters below
    // (project_run, quiz_attempt, darycheh_evaluation), so unlike a rank key
    // they may separate words with an underscore as well as a hyphen.
    if ($sourceType==='' || strlen($sourceType)>64 || !preg_match('/^[a-z0-9]+([_-][a-z0-9]+)*$/D',$sourceType)) return 'invalid_source_type';
    if ($sourceId==='' || strlen($sourceId)>190 || !preg_match('/^[A-Za-z0-9:_.\-]+$/D',$sourceId)) return 'invalid_source_id';
    if (!is_finite($score) || $score<0 || $score>100) return 'invalid_score';
    if (!is_finite($complexity) || $complexity<=0 || $complexity>1) return 'invalid_complexity';
    // Evidence time is the canonical database datetime, parsed strictly in UTC
    // so free-form or ambiguous strings can never enter the ledger.
    $parsedEvidenceAt=DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',$evidenceAt,new DateTimeZone('UTC'));
    if ($parsedEvidenceAt===false || $parsedEvidenceAt->format('Y-m-d H:i:s')!==$evidenceAt) return 'invalid_evidence_time';
    return null;
}

/* Writes one verified fact. The UNIQUE key is the anti-farming boundary: a
   second delivery of the same domain record is reported as a duplicate and
   never becomes a second contribution. */
function medal_evidence_record(int $userId,string $category,string $sourceType,string $sourceId,float $score,float $complexity,string $evidenceAt,array $metadata,int $policyVersion): array {
    $error=medal_evidence_validate($userId,$category,$sourceType,$sourceId,$score,$complexity,$evidenceAt);
    if ($error!==null) return ['ok'=>false,'reason'=>$error,'inserted'=>false,'id'=>null];
    $insert=db()->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql' ? 'INSERT IGNORE' : 'INSERT OR IGNORE';
    $encoded=json_encode($metadata,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
    $inserted=q($insert.' INTO medal_evidence(user_id,category,source_type,source_id,score,complexity,evidence_at,metadata_json,policy_version) VALUES (?,?,?,?,?,?,?,?,?)',[
        $userId,$category,$sourceType,$sourceId,round($score,2),round($complexity,4),$evidenceAt,$encoded,$policyVersion,
    ])->rowCount()===1;
    $id=(int)q('SELECT id FROM medal_evidence WHERE user_id=? AND category=? AND source_type=? AND source_id=?',[$userId,$category,$sourceType,$sourceId])->fetchColumn();
    return ['ok'=>true,'reason'=>$inserted ? 'recorded' : 'duplicate','inserted'=>$inserted,'id'=>$id ?: null];
}

function medal_evidence_rows(int $userId,bool $lock=false): array {
    $sql='SELECT id,user_id,category,source_type,source_id,score,complexity,evidence_at,metadata_json,policy_version FROM medal_evidence WHERE user_id=? ORDER BY evidence_at ASC,id ASC';
    if ($lock && db()->inTransaction() && db()->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql') $sql.=' FOR UPDATE';
    $rows=q($sql,[$userId])->fetchAll();
    foreach ($rows as &$row) {
        $row['id']=(int)$row['id'];
        $row['user_id']=(int)$row['user_id'];
        $row['score']=(float)$row['score'];
        $row['complexity']=(float)$row['complexity'];
        $row['policy_version']=(int)$row['policy_version'];
        $meta=json_decode((string)$row['metadata_json'],true);
        $row['metadata']=is_array($meta) ? $meta : [];
        unset($row['metadata_json']);
    }
    unset($row);
    return $rows;
}

/* Distinct evidence counts for eligibility: repeated quiz attempts on one
   lesson and repeated runs of one scenario count as one competence signal. */
function medal_evidence_counts(array $rows): array {
    $projects=[]; $lessons=[]; $scenarios=[];
    foreach ($rows as $row) {
        $meta=$row['metadata'] ?? [];
        if ($row['category']==='project') $projects[(string)($meta['project_key'] ?? $row['source_id'])]=true;
        elseif ($row['category']==='assessment') $lessons[(string)($meta['lesson_id'] ?? $row['source_id'])]=true;
        elseif ($row['category']==='challenge') $scenarios[(string)($meta['scenario_key'] ?? $row['source_id'])]=true;
    }
    return ['project'=>count($projects),'assessment'=>count($lessons),'challenge'=>count($scenarios)];
}

/* Diminishing-return category aggregation: one strong result is meaningful;
   many simple results add less and less instead of linearly buying a rank. */
function medal_diminishing_sum(array $contributions): float {
    $sum=0.0;
    foreach ($contributions as $value) $sum+=max(0.0,min(1.0,$value));
    return $sum>0 ? round(100*(1-exp(-$sum)),2) : 0.0;
}

function medal_calculate(array $rows,array $policy): array {
    $grouped=['project'=>[],'assessment'=>[],'challenge'=>[]];
    foreach ($rows as $row) if (isset($grouped[$row['category']])) $grouped[$row['category']][]=$row;

    // One canonical signal per project, exactly like the lesson and scenario
    // rules below: a repeated row for the same project can never buy extra
    // category score.
    $bestProjects=[];
    foreach ($grouped['project'] as $row) {
        $key=(string)($row['metadata']['project_key'] ?? $row['source_id']);
        $value=$row['score']/100*$row['complexity'];
        $bestProjects[$key]=max($bestProjects[$key] ?? 0.0,$value);
    }
    $project=array_values($bestProjects);

    // Best verified result per lesson prevents repeated easy attempts farming.
    $bestLessons=[];
    foreach ($grouped['assessment'] as $row) {
        $key=(string)($row['metadata']['lesson_id'] ?? $row['source_id']);
        $bestLessons[$key]=max($bestLessons[$key] ?? 0.0,$row['score']);
    }
    $assessment=[];
    foreach ($bestLessons as $value) $assessment[]=$value/100*0.9;

    $bestScenarios=[];
    foreach ($grouped['challenge'] as $row) {
        $key=(string)($row['metadata']['scenario_key'] ?? $row['source_id']);
        $value=$row['score']/100*$row['complexity'];
        $bestScenarios[$key]=max($bestScenarios[$key] ?? 0.0,$value);
    }

    $category=['project'=>medal_diminishing_sum($project),'assessment'=>medal_diminishing_sum($assessment),'challenge'=>medal_diminishing_sum($bestScenarios)];

    // Consistency uses one canonical signal per competence (project, best
    // lesson result, best scenario result). Retaking an easy item therefore
    // cannot manufacture more consistency than doing another project or
    // lesson. It never reads a login or any activity counter.
    $signals=[];
    $projectBest=[];
    foreach ($grouped['project'] as $row) {
        $key=(string)($row['metadata']['project_key'] ?? $row['source_id']);
        if (!isset($projectBest[$key]) || $row['score']>$projectBest[$key]['score']) $projectBest[$key]=$row;
    }
    foreach ($projectBest as $row) $signals[]=$row;
    $lessonBest=[];
    foreach ($grouped['assessment'] as $row) {
        $key=(string)($row['metadata']['lesson_id'] ?? $row['source_id']);
        if (!isset($lessonBest[$key]) || $row['score']>$lessonBest[$key]['score']) $lessonBest[$key]=$row;
    }
    foreach ($lessonBest as $row) $signals[]=$row;
    $scenarioBest=[];
    foreach ($grouped['challenge'] as $row) {
        $key=(string)($row['metadata']['scenario_key'] ?? $row['source_id']);
        if (!isset($scenarioBest[$key]) || $row['score']>$scenarioBest[$key]['score']) $scenarioBest[$key]=$row;
    }
    foreach ($scenarioBest as $row) $signals[]=$row;

    $days=[]; $covered=[]; $byCategory=['project'=>[],'assessment'=>[],'challenge'=>[]];
    foreach ($signals as $row) {
        $days[substr($row['evidence_at'],0,10)]=true;
        if (isset($byCategory[$row['category']])) $byCategory[$row['category']][]=$row['score'];
        $covered[$row['category']]=true;
    }
    $improvement=0.0;
    $improvingCategories=0;
    foreach ($byCategory as $scores) {
        if (count($scores)<2) continue;
        $improvingCategories++;
        $improvement+=max(0.0,(end($scores)-$scores[0])/100);
    }
    $improvement=$improvingCategories>0 ? $improvement/$improvingCategories : 0.0;
    $category['consistency']=min(100.0,
        40*min(1.0,count($days)/5)
        +30*min(1.0,count($signals)/8)
        +15*(count($covered)/3)
        +15*$improvement);

    $weights=$policy['weights'] ?? [];
    $total=0.0; $components=[];
    foreach (['project','assessment','challenge','consistency'] as $key) {
        $weight=(float)($weights[$key] ?? 0);
        $points=$category[$key]*$weight/100;
        $total+=$points;
        $components[$key]=['score'=>round($category[$key],2),'weight'=>$weight,'points'=>round($points,2)];
    }
    return [
        'score'=>round(max(0.0,min(100.0,$total)),2),
        'components'=>$components,
        'evidence_count'=>count($signals),
        'counts'=>medal_evidence_counts($rows),
    ];
}

function medal_skill_read(int $userId): array {
    $row=q('SELECT score,policy_version,components_json,evidence_count,calculated_at FROM medal_skill_scores WHERE user_id=?',[$userId])->fetch();
    if (!$row) {
        $policy=medal_policy_active();
        return ['score'=>0.0,'policy_version'=>$policy['version'] ?? null,'components'=>[],'evidence_count'=>0,'calculated_at'=>null];
    }
    $components=json_decode((string)$row['components_json'],true);
    return [
        'score'=>(float)$row['score'],
        'policy_version'=>(int)$row['policy_version'],
        'components'=>is_array($components) ? $components : [],
        'evidence_count'=>(int)$row['evidence_count'],
        'calculated_at'=>(string)$row['calculated_at'],
    ];
}

function medal_rank_requirement(array $policy,string $rankKey): array {
    $requirements=$policy['requirements'][$rankKey] ?? [];
    return [
        'project'=>(int)($requirements['project'] ?? 0),
        'assessment'=>(int)($requirements['assessment'] ?? 0),
        'challenge'=>(int)($requirements['challenge'] ?? 0),
    ];
}

function medal_requirements_met(array $counts,array $required): bool {
    foreach (['project','assessment','challenge'] as $category) if ((int)($counts[$category] ?? 0)<(int)($required[$category] ?? 0)) return false;
    return true;
}

function medal_rank_by_order(int $order): ?array {
    foreach (medal_ranks_active() as $rank) if ($rank['order']===$order) return $rank;
    return null;
}

function medal_progress(array $policy,?array $current,array $skill,array $counts): array {
    $currentOrder=$current!==null ? (int)$current['order'] : 0;
    $next=medal_rank_by_order($currentOrder+1);
    if ($next===null) return ['next'=>null,'eligible'=>false,'requirements_met'=>false,'remaining'=>0,'percent'=>100,'required'=>['project'=>0,'assessment'=>0,'challenge'=>0]];
    $threshold=(float)($policy['thresholds'][$next['key']] ?? 100);
    $required=medal_rank_requirement($policy,$next['key']);
    $requirementsMet=medal_requirements_met($counts,$required);
    $scoreMet=$skill['score']>=$threshold;
    return [
        'next'=>['key'=>$next['key'],'title'=>$next['title'],'title_en'=>$next['title_en'],'order'=>$next['order'],'min_score'=>$threshold],
        'eligible'=>$scoreMet && $requirementsMet,
        'requirements_met'=>$requirementsMet,
        'remaining'=>max(0,round($threshold-$skill['score'],1)),
        'percent'=>$threshold>0 ? (int)min(100,floor($skill['score']/$threshold*100)) : 100,
        'required'=>$required,
        'counts'=>$counts,
        'score_met'=>$scoreMet,
    ];
}

// ------------------------------------------------------------------ lifecycle

function medal_lock_user(int $userId): void {
    if (db()->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql') q('SELECT id FROM users WHERE id=? FOR UPDATE',[$userId]);
    else q('UPDATE users SET status=status WHERE id=?',[$userId]);
}

/* Copper is a real rank row plus its append-only history, not a display
   fallback. Calling this repeatedly returns the existing rank unchanged. */
function medal_initialize_user(int $userId,?float $initialScore=null): array {
    $user=q('SELECT id FROM users WHERE id=?',[$userId])->fetch();
    if (!$user) return medal_result(false,'user_not_found','کاربر موردنظر وجود ندارد.');
    $existing=medal_current($userId);
    if ($existing!==null) return medal_result(true,'already','رتبهٔ کاربر از قبل ثبت شده است.',['previous'=>$existing['key'],'rank'=>$existing['key'],'changed'=>false]);
    $policy=medal_policy_active();
    $details=['previous_score'=>null,'new_score'=>medal_score_clamp($initialScore ?? 0.0),'evidence_refs'=>[]];
    if ($policy!==null) $details['policy_version']=$policy['version'];
    return medal_assign($userId,'copper','رتبهٔ آغازین بر اساس سیاست مدال مهارت','initial','system',null,$details);
}

function medal_score_clamp(float $score): float {
    return round(max(0.0,min(100.0,$score)),2);
}

function medal_initialize_missing(): array {
    $ids=array_map('intval',q('SELECT u.id FROM users u LEFT JOIN user_medals m ON m.user_id=u.id WHERE m.user_id IS NULL ORDER BY u.id')->fetchAll(PDO::FETCH_COLUMN));
    $initialized=0;
    foreach ($ids as $id) {
        $result=medal_initialize_user($id);
        if ($result['ok'] && ($result['changed'] ?? false)) $initialized++;
    }
    return ['checked'=>count($ids),'initialized'=>$initialized];
}

/* Recalculates the server-side score and, at most, promotes one rank. It is
   called inside the event-handler transaction; a standalone caller joins its
   own transaction. Inactivity is never an input, so a missing event cannot
   lower a score or revoke a rank. */
function medal_recalculate(int $userId,?int $triggerEvidenceId=null): array {
    $pdo=db(); $own=!$pdo->inTransaction();
    if ($own) $pdo->beginTransaction();
    try {
        medal_lock_user($userId);
        // Evidence and score are read after the learner lock, so concurrent
        // deliveries cannot calculate from different snapshots and overwrite
        // each other's newer score. Without an approved active policy there is
        // nothing to recalculate.
        $policy=medal_policy_active();
        if ($policy===null) {
            if ($own) $pdo->rollBack();
            return ['ok'=>false,'reason'=>'no_active_policy','score'=>null,'previous_score'=>null,'policy_version'=>null,'components'=>[],'evidence_count'=>0,'promoted'=>null,'rank'=>medal_current($userId)];
        }
        $rows=medal_evidence_rows($userId,true);
        $calculation=medal_calculate($rows,$policy);
        $previousScoreRow=q('SELECT score FROM medal_skill_scores WHERE user_id=?',[$userId])->fetch();
        $previousScore=$previousScoreRow ? (float)$previousScoreRow['score'] : null;
        $score=$calculation['score'];
        $encoded=json_encode($calculation['components'],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
        if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql') {
            q('INSERT INTO medal_skill_scores(user_id,score,policy_version,components_json,evidence_count,calculated_at) VALUES (?,?,?,?,?,?) ON DUPLICATE KEY UPDATE score=VALUES(score),policy_version=VALUES(policy_version),components_json=VALUES(components_json),evidence_count=VALUES(evidence_count),calculated_at=VALUES(calculated_at)',[
                $userId,$score,$policy['version'],$encoded,$calculation['evidence_count'],gmdate('Y-m-d H:i:s'),
            ]);
        } else {
            q('INSERT INTO medal_skill_scores(user_id,score,policy_version,components_json,evidence_count,calculated_at) VALUES (?,?,?,?,?,?) ON CONFLICT(user_id) DO UPDATE SET score=excluded.score,policy_version=excluded.policy_version,components_json=excluded.components_json,evidence_count=excluded.evidence_count,calculated_at=excluded.calculated_at',[
                $userId,$score,$policy['version'],$encoded,$calculation['evidence_count'],gmdate('Y-m-d H:i:s'),
            ]);
        }
        if ($previousScore===null || abs($previousScore-$score)>0.0001) {
            q('INSERT INTO medal_score_changes(user_id,previous_score,new_score,policy_version,reason,evidence_id) VALUES (?,?,?,?,?,?)',[
                $userId,$previousScore,$score,$policy['version'],'محاسبهٔ دوباره از شواهد تأییدشده',$triggerEvidenceId,
            ]);
        }
        $before=medal_current($userId);
        if ($before===null) medal_initialize_user($userId,$score);
        $promoted=null;
        if (medal_auto_enabled()) {
            $current=medal_current($userId);
            $progress=medal_progress($policy,$current,$calculation,$calculation['counts']);
            $next=$progress['next'];
            if ($current!==null && $next!==null && $progress['eligible']) {
                $refs=[];
                foreach ($rows as $row) {
                    $refs[]=['category'=>$row['category'],'source_type'=>$row['source_type'],'source_id'=>$row['source_id'],'evidence_id'=>$row['id']];
                }
                $result=medal_assign($userId,(string)$next['key'],'ارتقای خودکار بر اساس شواهد تأییدشده و سیاست امتیاز مهارت','skill-engine','system',null,[
                    'policy_version'=>$policy['version'],'previous_score'=>$previousScore,
                    'new_score'=>$score,'evidence_refs'=>$refs,
                ]);
                if ($result['ok'] && ($result['changed'] ?? false)) $promoted=(string)$next['key'];
            }
        }
        if ($own) $pdo->commit();
        return [
            'ok'=>true,'score'=>$score,'previous_score'=>$previousScore,
            'policy_version'=>$policy['version'],'components'=>$calculation['components'],
            'evidence_count'=>$calculation['evidence_count'],'promoted'=>$promoted,
            'rank'=>medal_current($userId),
        ];
    } catch (Throwable $error) {
        if ($own && $pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
}

// -------------------------------------------------------------- event adapter

function medal_event_evidence(array $event): ?array {
    $userId=(int)$event['user_id'];
    $type=(string)$event['event_type'];
    $payload=$event['payload'] ?? [];
    if ($type==='project.completed') {
        $runId=(int)($payload['run_id'] ?? 0);
        $row=q('SELECT c.*,r.state,r.result_json,r.snapshot_json,r.assessment_key,r.assessment_version,r.revision AS run_revision,r.project_id AS run_project_id,p.user_id AS owner_id,p.catalog_index
            FROM project_completions c JOIN workspace_runs r ON r.id=c.run_id JOIN projects p ON p.id=c.project_id
            WHERE c.run_id=? AND c.user_id=? AND c.project_id=?',[$runId,$userId,(int)($payload['project_id'] ?? 0)])->fetch();
        if (!$row || (int)$row['owner_id']!==$userId || (int)$row['run_revision']!==(int)$row['revision'] || (string)$row['run_project_id']!==(string)$row['project_id']) return null;
        if ($row['state']!=='succeeded' || !hash_equals((string)$row['snapshot_hash'],hash('sha256',(string)$row['snapshot_json']))) return null;
        $result=json_decode((string)$row['result_json'],true);
        $assessment=is_array($result) ? ($result['assessment'] ?? null) : null;
        if (!is_array($assessment) || ($assessment['passed'] ?? false)!==true || ($assessment['key']??'')!==$row['assessment_key']) return null;
        if (!hash_equals((string)$row['assessment_version'],(string)($assessment['version'] ?? ''))) return null;
        $checks=$assessment['checks'] ?? [];
        if (!is_array($checks) || !$checks) return null;
        foreach ($checks as $check) if (($check['passed']??false)!==true || ($check['execution_state']??'')!=='succeeded') return null;
        $met=(int)($assessment['met'] ?? 0); $total=(int)($assessment['total'] ?? count($checks));
        if ($met<=0 || $total<=0 || $met!==$total) return null;
        $definition=function_exists('lp_definition') ? lp_definition((int)$row['catalog_index']) : null;
        $projectKey=(string)($definition['key'] ?? $row['learning_key']);
        return [
            'category'=>'project','source_type'=>'project_run','source_id'=>'project:'.$row['learning_key'].':run:'.$runId,
            'score'=>100.0*$met/$total,
            'complexity'=>min(1.0,0.6+max(0,$total-2)*0.1),
            'evidence_at'=>(string)$row['completed_at'],
            'metadata'=>['project_key'=>$projectKey,'run_id'=>$runId,'criteria'=>$total,'met'=>$met],
        ];
    }
    if ($type==='learning.quiz_passed') {
        $attemptId=(int)($payload['attempt_id'] ?? 0);
        $row=q('SELECT * FROM quiz_attempts WHERE id=? AND user_id=?',[$attemptId,$userId])->fetch();
        if (!$row || $row['state']!=='submitted' || (int)$row['passed']!==1 || $row['score_percent']===null) return null;
        if ((int)$row['lesson_id']!==(int)($payload['lesson_id'] ?? 0)) return null;
        if ((int)$row['score_percent']<(int)$row['pass_percent']) return null;
        return [
            'category'=>'assessment','source_type'=>'quiz_attempt','source_id'=>'quiz:'.$attemptId,
            'score'=>(float)$row['score_percent'],'complexity'=>1.0,
            'evidence_at'=>(string)$row['submitted_at'],
            'metadata'=>['lesson_id'=>(int)$row['lesson_id'],'attempt_no'=>(int)$row['attempt_no'],'attempt_id'=>$attemptId],
        ];
    }
    if ($type==='darycheh.completed') {
        $attemptId=(int)($payload['attempt_id'] ?? 0);
        $row=q("SELECT a.*,r.definition_json,r.engine_version,e.id AS evaluation_id,e.score,e.max_score,e.passed AS evaluation_passed,e.created_at AS evaluated_at
            FROM darycheh_attempts a JOIN darycheh_releases r ON r.id=a.release_id
            JOIN darycheh_evaluations e ON e.attempt_id=a.id
            WHERE a.id=? AND a.user_id=? AND a.status='completed' AND e.scope='summary'
              AND e.is_independent=1 AND e.support_level='none'
            ORDER BY e.id DESC LIMIT 1",[$attemptId,$userId])->fetch();
        if (!$row || (int)$row['evaluation_passed']!==1 || (int)$row['max_score']<=0) return null;
        if ((string)$row['scenario_key']!==(string)($payload['scenario_key'] ?? '')) return null;
        $definition=json_decode((string)$row['definition_json'],true);
        $difficulty=is_array($definition) && (string)$row['engine_version']==='2' ? (int)($definition['difficulty'] ?? 0) : 1;
        if (!in_array($difficulty,[1,2,3],true)) return null;
        return [
            'category'=>'challenge','source_type'=>'darycheh_evaluation','source_id'=>'darycheh:'.$attemptId.':'.$row['evaluation_id'],
            'score'=>100.0*(int)$row['score']/(int)$row['max_score'],
            'complexity'=>0.7+0.15*($difficulty-1),
            'evidence_at'=>(string)$row['evaluated_at'],
            'metadata'=>['scenario_key'=>(string)$row['scenario_key'],'attempt_id'=>$attemptId,'evaluation_id'=>(int)$row['evaluation_id'],'difficulty'=>$difficulty],
        ];
    }
    return null;
}

function medal_event_handler(array $event): array {
    if (!medal_auto_enabled()) return ['skip'=>'rules_disabled'];
    $policy=medal_policy_active();
    if ($policy===null) return ['skip'=>'policy_not_approved'];
    medal_lock_user((int)$event['user_id']);
    $evidence=medal_event_evidence($event);
    if ($evidence===null) return ['skip'=>'invalid_or_unverified_evidence'];
    $recorded=medal_evidence_record(
        (int)$event['user_id'],$evidence['category'],$evidence['source_type'],$evidence['source_id'],
        (float)$evidence['score'],(float)$evidence['complexity'],(string)$evidence['evidence_at'],
        (array)$evidence['metadata'],(int)$policy['version']
    );
    if (!$recorded['ok']) return ['skip'=>'evidence_'.$recorded['reason']];
    $result=medal_recalculate((int)$event['user_id'],$recorded['id']);
    return ['medal'=>['score'=>$result['score'],'promoted'=>$result['promoted'],'evidence_inserted'=>$recorded['inserted']]];
}

function medal_register_handlers(): void {
    foreach (['project.completed','learning.quiz_passed','darycheh.completed'] as $eventType) gamification_handler_register($eventType,'medal_event_handler');
}

// --------------------------------------------------------------- CLI/report

function medal_engine_summary(): array {
    $policy=medal_policy_active();
    $scores=q('SELECT COUNT(*) AS users,AVG(score) AS average_score FROM medal_skill_scores')->fetch();
    return [
        'policy'=>$policy,
        'auto_enabled'=>medal_auto_enabled(),
        'scored_users'=>(int)($scores['users'] ?? 0),
        'average_score'=>$scores && $scores['average_score']!==null ? round((float)$scores['average_score'],1) : null,
        'promotions'=>(int)q("SELECT COUNT(*) FROM user_medal_history WHERE source='skill-engine'")->fetchColumn(),
    ];
}
