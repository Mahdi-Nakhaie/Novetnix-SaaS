<?php
declare(strict_types=1);

/* The level curve: how much XP a level costs, which level a total reaches, and
   the record of the levels a learner has actually crossed.

   The curve is versioned and stored, not compiled in. Version 1 reproduces the
   nine thresholds the product has shipped since launch, so no existing learner
   changes level, and then continues the same arithmetic past level 10 instead
   of stopping there. That continuation is the only thing version 1 adds: the
   last gap the shipped table uses is 3500 XP, and the gap has grown by 500 per
   level at the end of the table, so it keeps growing by 500. Nothing here is an
   invented constant — 16000, 3500 and 500 all come from the table that is live
   today.

   Everything is integer arithmetic. The threshold has a closed form, and the
   inverse is a binary search over that form, so a learner at level 9000 costs
   the same few steps as a learner at level 12. */

/* The shipped table, verbatim: the total XP at which each of levels 2..10
   begins. Level 1 begins at 0. These nine numbers are also the regression
   fixture — the suite asserts every one of them still maps to its old level. */
const XP_LEGACY_THRESHOLDS = [500, 1200, 2200, 3400, 5000, 7000, 9500, 12500, 16000];

/* The continuation, taken from the end of the table: the last gap is 3500 and
   the last growth of the gap is 500. */
const XP_CURVE_BASE_XP = 16000;
const XP_CURVE_BASE_LEVEL = 10;
const XP_CURVE_FIRST_GAP = 3500;
const XP_CURVE_GAP_GROWTH = 500;

/* A ceiling that keeps the closed form inside a 64-bit integer. It is not a
   level cap in any product sense — it is where the arithmetic would stop being
   exact, and it is far above anything a learner can reach. */
const XP_CURVE_MAX_LEVEL = 1000000;

/* The active model and its version. A missing or malformed row falls back to
   version 1 rather than inventing a curve. */
function xp_level_model(): array {
    static $cache=null,$generation=-1;
    $current=(int)($GLOBALS['xp_config_generation'] ?? 0);
    if ($generation!==$current) { $cache=null; $generation=$current; }
    if ($cache!==null) return $cache;
    $model=trim((string)q("SELECT svalue FROM gamification_config WHERE skey='level_model'")->fetchColumn());
    $version=(int)q("SELECT svalue FROM gamification_config WHERE skey='level_model_version'")->fetchColumn();
    if ($model==='') $model='legacy_continuation';
    if ($version<1) $version=1;
    return $cache=['model'=>$model,'version'=>$version];
}

function xp_level_formula_version(): int {
    return xp_level_model()['version'];
}

/* The total XP at which `$level` begins. Level 1 begins at 0.
   For levels 2..10 this returns the shipped threshold; above that it returns
   the closed form 16000 + 3500m + 250m(m-1) with m = level - 10, which is the
   sum of a gap that starts at 3500 and grows by 500 per level. */
function xp_level_threshold(int $level): int {
    if ($level<=1) return 0;
    if ($level<=10) return XP_LEGACY_THRESHOLDS[$level-2];
    $m=min($level,XP_CURVE_MAX_LEVEL)-XP_CURVE_BASE_LEVEL;
    return XP_CURVE_BASE_XP + XP_CURVE_FIRST_GAP*$m + intdiv(XP_CURVE_GAP_GROWTH*$m*($m-1),2);
}

/* Which level a total reaches. Below the shipped ceiling this is the same small
   scan the product always did; above it, a binary search over the closed form.
   Both are exact, and neither walks every level. */
function xp_level_for(int $xp): array {
    if ($xp<0) $xp=0;
    if ($xp<XP_CURVE_BASE_XP) {
        $level=1;
        foreach (XP_LEGACY_THRESHOLDS as $index=>$threshold) {
            if ($xp<$threshold) break;
            $level=$index+2;
        }
    } else {
        $low=XP_CURVE_BASE_LEVEL;
        $high=XP_CURVE_MAX_LEVEL;
        while ($low<$high) {
            $mid=$low+intdiv($high-$low+1,2);
            if (xp_level_threshold($mid)<=$xp) $low=$mid; else $high=$mid-1;
        }
        $level=$low;
    }
    $floor=xp_level_threshold($level);
    $next=xp_level_threshold($level+1);
    $span=max(1,$next-$floor);
    return [
        'level'=>$level,
        'xp'=>$xp,
        'floor'=>$floor,
        'next'=>$next,
        'remaining'=>max(0,$next-$xp),
        'progress'=>(int)min(100,max(0,intdiv(($xp-$floor)*100,$span))),
        'formula_version'=>xp_level_formula_version(),
    ];
}

/* One row per level crossed. The unique key (user_id, level) is the guard: a
   replayed award, a retry or a duplicate integration finds the level already
   recorded and writes nothing. A single award that crosses three levels writes
   three rows, in order, so the history says exactly what happened. */
function xp_level_history_record(int $userId,int $xpBefore,int $xpAfter,?int $eventId=null): array {
    if ($userId<=0 || $xpAfter<=$xpBefore) return [];
    $from=xp_level_for($xpBefore)['level'];
    $to=xp_level_for($xpAfter)['level'];
    if ($to<=$from) return [];
    $version=xp_level_formula_version();
    $recorded=[];
    // Both engines support an insert that ignores the unique collision, which
    // is what turns a replayed award into a zero-row write.
    $insert=(db()->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql' ? 'INSERT IGNORE' : 'INSERT OR IGNORE')
        .' INTO xp_level_history(user_id,level,xp_before,xp_after,event_id,formula_version) VALUES (?,?,?,?,?,?)';
    for ($level=$from+1;$level<=$to;$level++) {
        $inserted=q($insert,[$userId,$level,$xpBefore,$xpAfter,$eventId,$version])->rowCount()===1;
        if ($inserted) $recorded[]=$level;
    }
    return ['from'=>$from,'to'=>$to,'levels'=>$recorded];
}

function xp_level_history(int $userId,int $limit=50): array {
    if ($userId<=0) return [];
    $limit=max(1,min(200,$limit));
    return q('SELECT level,xp_before,xp_after,event_id,formula_version,created_at FROM xp_level_history WHERE user_id=? ORDER BY level DESC LIMIT '.$limit,[$userId])->fetchAll();
}
