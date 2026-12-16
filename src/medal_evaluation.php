<?php
declare(strict_types=1);

/* Proposed automatic medal evaluation — READ-ONLY LEGACY PROPOSAL.

   This module scores a learner's stored evidence against the old proposal in
   `database/seeds/gamification/medal-evaluation-proposal.php` so a reviewer can
   compare criteria and thresholds on real data. The approved automatic engine
   now lives in `src/medal_engine.php` (policy row in
   `medal_evaluation_policies`, gate `medal_auto_enabled`, migration 043). This
   file stays deliberately unable to change a medal:

   * no INSERT, UPDATE or DELETE statement exists in this file;
   * nothing in the event engine or the HTTP layer calls it;
   * it has its own `medal_evaluation_is_active()` that is always false; the
     engine's gate is `medal_auto_enabled()`, which no longer reports this
     proposal's state;
   * the only caller is the operator CLI (tools/gamification_medal_simulation.php)
     and the tests.

   Every result still carries `proposed: true, active: false`. */

/* The proposal as data. Kept in the seed directory beside the approved catalog
   so an operator can read the whole proposal in one place. */
function medal_evaluation_proposal(): array {
    static $proposal=null;
    if ($proposal!==null) return $proposal;
    $path=dirname(__DIR__).'/database/seeds/gamification/medal-evaluation-proposal.php';
    if (!is_file($path)) throw new RuntimeException('The medal evaluation proposal file is missing.');
    $loaded=require $path;
    if (!is_array($loaded)) throw new RuntimeException('The medal evaluation proposal is not an array.');
    return $proposal=$loaded;
}

/* The legacy proposal was superseded by the approved Skill Medal engine in
   `medal_engine.php`; the engine's switches (the active policy row and
   `medal_auto_enabled`) never turn this proposal on. It remains a read-only
   simulator. */
function medal_evaluation_is_active(): bool {
    return false;
}

/* The raw evidence for one learner, one entry per proposal criterion, read
   from the existing stored metrics. No new counter and no write. */
function medal_evaluation_evidence(int $userId): array {
    $metrics=learner_achievement_metrics($userId,true);
    $evidence=[];
    foreach (medal_evaluation_proposal()['criteria'] ?? [] as $criterion) {
        $key=(string)($criterion['key'] ?? '');
        $metric=(string)($criterion['metric'] ?? '');
        if ($key==='' || $metric==='') continue;
        $evidence[$key]=max(0,(int)($metrics[$metric] ?? 0));
    }
    return $evidence;
}

/* Scores evidence on a 0..100 scale: Σ weight × min(1, value / target), against
   the proposal's total weight. Returns the breakdown so a reviewer can see
   exactly where every point came from. */
function medal_evaluation_score(array $evidence, ?array $proposal=null): array {
    $proposal ??= medal_evaluation_proposal();
    $total=0.0; $weightSum=0.0; $breakdown=[];
    foreach ($proposal['criteria'] ?? [] as $criterion) {
        $key=(string)($criterion['key'] ?? '');
        if ($key==='') continue;
        $weight=(float)($criterion['weight'] ?? 0);
        $target=max(1.0,(float)($criterion['target'] ?? 1));
        $value=max(0.0,(float)($evidence[$key] ?? 0));
        $ratio=min(1.0,$value/$target);
        $points=$weight*$ratio;
        $total+=$points;
        $weightSum+=$weight;
        $breakdown[]=[
            'key'=>$key,
            'title'=>(string)($criterion['title'] ?? $key),
            'value'=>(int)$value,
            'target'=>(int)$target,
            'weight'=>$weight,
            'points'=>round($points,2),
            'ratio'=>round($ratio,4),
        ];
    }
    $score=$weightSum>0 ? (int)round($total/$weightSum*100) : 0;
    return ['score'=>$score,'breakdown'=>$breakdown,'max_weight'=>$weightSum];
}

/* The highest proposed rank whose minimum score the learner reaches, or null
   when the score is below the first threshold. */
function medal_evaluation_rank_for_score(int $score, ?array $proposal=null): ?array {
    $proposal ??= medal_evaluation_proposal();
    $matched=null;
    foreach ($proposal['thresholds'] ?? [] as $threshold) {
        if ($score>=(int)($threshold['min_score'] ?? PHP_INT_MAX)) $matched=$threshold;
    }
    if ($matched===null) return null;
    return ['rank'=>(string)$matched['rank'],'min_score'=>(int)$matched['min_score']];
}

/* One learner's simulated result. Never changes anything; `active` reports the
   real configuration so a caller can tell the proposal from a live rule. */
function medal_evaluation_suggest(int $userId, ?array $proposal=null): array {
    $proposal ??= medal_evaluation_proposal();
    $evidence=medal_evaluation_evidence($userId);
    $scored=medal_evaluation_score($evidence,$proposal);
    $rank=medal_evaluation_rank_for_score($scored['score'],$proposal);
    $current=function_exists('medal_current') ? medal_current($userId) : null;
    return [
        'user_id'=>$userId,
        'evidence'=>$evidence,
        'score'=>$scored['score'],
        'breakdown'=>$scored['breakdown'],
        'suggested_rank'=>$rank!==null ? $rank['rank'] : null,
        'current_rank'=>$current!==null ? (string)$current['key'] : null,
        'proposed'=>true,
        'active'=>medal_evaluation_is_active(),
        'proposal_id'=>(string)($proposal['proposal_id'] ?? ''),
        'proposal_version'=>(int)($proposal['version'] ?? 0),
    ];
}

/* Simulates the whole proposal over every learner (or the given ids). Read-only. */
function medal_evaluation_simulate(?array $userIds=null, ?array $proposal=null): array {
    $proposal ??= medal_evaluation_proposal();
    if ($userIds===null) {
        $userIds=array_map(static fn(array $row): int => (int)$row['id'],
            q("SELECT id FROM users WHERE role<>'admin' AND trim(name)<>'' ORDER BY id ASC")->fetchAll());
    }
    $results=[];
    foreach ($userIds as $userId) {
        $userId=(int)$userId;
        if ($userId<=0 || !q('SELECT id FROM users WHERE id=?',[$userId])->fetch()) continue;
        $results[]=medal_evaluation_suggest($userId,$proposal);
    }
    return $results;
}
