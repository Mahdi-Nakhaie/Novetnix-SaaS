<?php
declare(strict_types=1);

/*
 * Analytics services for the admin panel.
 *
 * Everything here is a calculation over rows the product already writes. The
 * panel never invents a number: a metric with no source is returned as
 * unavailable, and a percentage whose baseline is zero is returned as a state
 * rather than a misleading figure.
 *
 * Two rules shape the code:
 *
 *   1. Time is the owner's time. Every timestamp in the database is UTC, every
 *      bucket, cohort and period boundary is Tehran time. Rows are streamed and
 *      bucketed in PHP instead of being grouped by UTC day in SQL, because a
 *      UTC day boundary is 03:30 local and would move events into the wrong
 *      bucket for a third of the night.
 *   2. Only meaningful activity counts. Registering and merely signing in are
 *      not engagement; the event list below is the definition the whole module
 *      uses, and it is the one the dashboard's "active users" card follows.
 */

// Events that prove the learner did something in the product. A login, a
// registration or a page view is deliberately absent: they say the account
// exists, not that it is being used.
const ANALYTICS_ACTIVE_EVENTS = [
    'course_started',
    'lesson_started',
    'lesson_completed',
    'darycheh_started',
    'darycheh_completed',
    'project_completed',
    'message_sent',
    'user_verified',
];

// How many days of activity a rolling weekly/monthly window looks back.
const ANALYTICS_WAU_WINDOW = 7;
const ANALYTICS_MAU_WINDOW = 30;

function analytics_active_event_placeholders(): string {
    return implode(',',array_fill(0,count(ANALYTICS_ACTIVE_EVENTS),'?'));
}

/* -------------------------------------------------------------------------
 * Time ranges
 * ---------------------------------------------------------------------- */

// The previous period the selected one is compared with. A calendar month is
// compared with the month before it; everything else with the equally long
// window that ends the day before the range starts.
function analytics_previous_range(array $range): array {
    $tz=admin_timezone();
    $from=new DateTimeImmutable($range['from_date'].' 00:00:00',$tz);
    $to=new DateTimeImmutable($range['to_date'].' 00:00:00',$tz);

    if ($range['key']==='this_month') {
        $previousEnd=$from->modify('-1 day');
        $previousStart=$previousEnd->modify('first day of this month');
    } elseif ($range['key']==='last_month') {
        $previousEnd=$from->modify('-1 day');
        $previousStart=$previousEnd->modify('first day of this month');
    } elseif ($range['key']==='today') {
        $previousStart=$from->modify('-1 day');
        $previousEnd=$previousStart;
    } else {
        $length=(int)$from->diff($to)->days+1;
        $previousEnd=$from->modify('-1 day');
        $previousStart=$previousEnd->modify('-'.($length-1).' days');
    }

    return analytics_range_shape('previous',$previousStart,$previousEnd,'دورهٔ قبل');
}

// The same shape admin_range_parse() returns, built from resolved dates. Used
// for the comparison window, which is never requested by the owner directly.
function analytics_range_shape(string $key,DateTimeImmutable $from,DateTimeImmutable $to,string $label): array {
    return [
        'key'=>$key,
        'requested'=>$key,
        'label'=>$label,
        'from_date'=>$from->format('Y-m-d'),
        'to_date'=>$to->format('Y-m-d'),
        'from_ts'=>$from->getTimestamp(),
        'to_ts'=>min(time(),$to->modify('+1 day')->getTimestamp()),
        'error'=>null,
    ];
}

/* -------------------------------------------------------------------------
 * Percentage change
 * ---------------------------------------------------------------------- */

// A change is only a percentage when the baseline is a positive number. With a
// zero baseline the answer is a state ("new" or "no baseline"), never infinity
// and never a fabricated 100%.
function analytics_change(?float $current,?float $previous): array {
    if ($current===null || $previous===null) return ['value'=>null,'state'=>'unknown'];
    if ($previous==0.0) return ['value'=>null,'state'=>$current>0.0 ? 'new' : 'flat_zero'];
    $value=round(($current-$previous)/$previous*100,1);
    return ['value'=>$value,'state'=>$value>0 ? 'up' : ($value<0 ? 'down' : 'flat')];
}

function analytics_change_label(array $change): string {
    if ($change['state']==='new') return 'دورهٔ قبل صفر بود';
    if ($change['state']==='flat_zero') return 'در هر دو دوره صفر';
    if ($change['state']==='unknown' || $change['value']===null) return 'قابل مقایسه نیست';
    $value=(float)$change['value'];
    $number=fa(str_replace('.','٫',rtrim(rtrim(number_format(abs($value),1,'.',''),'0'),'.')));
    if ($value>0) return $number.'٪ بیشتر از دورهٔ قبل';
    if ($value<0) return $number.'٪ کمتر از دورهٔ قبل';
    return 'بدون تغییر نسبت به دورهٔ قبل';
}

/* -------------------------------------------------------------------------
 * Daily activity
 * ---------------------------------------------------------------------- */

// One row per local day, plus the rolling windows. Activity is fetched from 29
// days before the range so the first WAU and MAU value in the range is a real
// seven- and thirty-day window, not a partial one.
function analytics_daily(array $range): array {
    $tz=admin_timezone();
    $start=new DateTimeImmutable($range['from_date'].' 00:00:00',$tz);
    $end=new DateTimeImmutable($range['to_date'].' 00:00:00',$tz);
    [$fromUtc,$toUtc]=admin_range_bounds($range);
    $warmupUtc=gmdate('Y-m-d H:i:s',$start->modify('-'.(ANALYTICS_MAU_WINDOW-1).' days')->getTimestamp());

    $labels=[];
    $full=[];
    $index=[];
    for ($cursor=$start;$cursor<=$end;$cursor=$cursor->modify('+1 day')) {
        $day=$cursor->format('Y-m-d');
        $index[$day]=count($labels);
        $labels[]=fa((int)$cursor->format('j'));
        $full[]=jdate($day.' 12:00:00');
    }
    $count=count($labels);
    $events=array_fill(0,$count,0);
    $activeByDay=[];

    $sql='SELECT user_id,created_at FROM activities WHERE created_at>=? AND created_at<? AND event_name IN ('.analytics_active_event_placeholders().')';
    $statement=q($sql,array_merge([$warmupUtc,$toUtc],ANALYTICS_ACTIVE_EVENTS));
    while ($row=$statement->fetch()) {
        $day=admin_local_day((string)$row['created_at']);
        $activeByDay[$day][(int)$row['user_id']]=true;
        if (isset($index[$day])) $events[$index[$day]]++;
    }

    $registrations=array_fill(0,$count,0);
    $usersBefore=(int)q('SELECT COUNT(*) FROM users WHERE created_at<?',[$fromUtc])->fetchColumn();
    $registrationStatement=q('SELECT created_at FROM users WHERE created_at>=? AND created_at<?',[$fromUtc,$toUtc]);
    while ($row=$registrationStatement->fetch()) {
        $day=admin_local_day((string)$row['created_at']);
        if (isset($index[$day])) $registrations[$index[$day]]++;
    }

    $dau=array_fill(0,$count,0);
    $wau=array_fill(0,$count,0);
    $mau=array_fill(0,$count,0);
    $rangeUsers=[];
    for ($i=0;$i<$count;$i++) {
        $day=$start->modify('+'.$i.' days')->format('Y-m-d');
        $dau[$i]=count($activeByDay[$day] ?? []);
        foreach ($activeByDay[$day] ?? [] as $userId=>$_) $rangeUsers[$userId]=true;
        $wau[$i]=count(analytics_window_users($activeByDay,$start,$i,ANALYTICS_WAU_WINDOW));
        $mau[$i]=count(analytics_window_users($activeByDay,$start,$i,ANALYTICS_MAU_WINDOW));
    }

    $cumulative=[];
    $running=$usersBefore;
    foreach ($registrations as $added) { $running+=$added; $cumulative[]=$running; }

    return [
        'labels'=>$labels,
        'full'=>$full,
        'registrations'=>$registrations,
        'cumulative'=>$cumulative,
        'active'=>$dau,
        'dau'=>$dau,
        'wau'=>$wau,
        'mau'=>$mau,
        'events'=>$events,
        'users_before'=>$usersBefore,
        'registrations_total'=>array_sum($registrations),
        'active_total'=>count($rangeUsers),
        'events_total'=>array_sum($events),
    ];
}

// Distinct users active in the window that ends on the given day.
function analytics_window_users(array $activeByDay,DateTimeImmutable $start,int $dayIndex,int $window): array {
    $users=[];
    // The window may start before the range: the warm-up days were fetched on
    // purpose so the first WAU/MAU value in the range is a full window.
    $first=$dayIndex-$window+1;
    for ($i=$first;$i<=$dayIndex;$i++) {
        $day=$start->modify('+'.$i.' days')->format('Y-m-d');
        foreach ($activeByDay[$day] ?? [] as $userId=>$_) $users[$userId]=true;
    }
    return $users;
}

/* -------------------------------------------------------------------------
 * User metrics
 * ---------------------------------------------------------------------- */

function analytics_user_metrics(array $range,array $daily,?array $previousDaily): array {
    $totalUsers=(int)q('SELECT COUNT(*) FROM users')->fetchColumn();
    $newUsers=$daily['registrations_total'];
    $activeUsers=$daily['active_total'];
    $dau=analytics_last($daily['dau']);
    $wau=analytics_last($daily['wau']);
    $mau=analytics_last($daily['mau']);
    $growthRate=$daily['users_before']>0 ? round($newUsers/$daily['users_before']*100,1) : null;

    $previousNew=$previousDaily['registrations_total'] ?? null;
    $previousActive=$previousDaily['active_total'] ?? null;
    $previousDau=$previousDaily!==null ? analytics_last($previousDaily['dau']) : null;
    $previousWau=$previousDaily!==null ? analytics_last($previousDaily['wau']) : null;
    $previousMau=$previousDaily!==null ? analytics_last($previousDaily['mau']) : null;
    $previousGrowth=null;
    if ($previousDaily!==null && $previousDaily['users_before']>0) {
        $previousGrowth=round($previousDaily['registrations_total']/$previousDaily['users_before']*100,1);
    }

    return [
        'total_users'=>[
            'label'=>'کل کاربران','value'=>$totalUsers,'format'=>'number','available'=>true,
            'hint'=>'حساب‌های ثبت‌شده تا امروز','detail'=>'شامل همهٔ حساب‌های معتبر',
            'icon'=>'users','tone'=>'brand',
        ],
        'new_users'=>[
            'label'=>'کاربران جدید','value'=>$newUsers,'format'=>'number','available'=>true,
            'hint'=>'ثبت‌نام موفق در بازه','detail'=>analytics_change_label(analytics_change($newUsers,$previousNew)),
            'icon'=>'spark','tone'=>'brand','change'=>analytics_change($newUsers,$previousNew),
        ],
        'active_users'=>[
            'label'=>'کاربران فعال','value'=>$activeUsers,'format'=>'number','available'=>true,
            'hint'=>'با حداقل یک رویداد فعالیت معتبر','detail'=>analytics_change_label(analytics_change($activeUsers,$previousActive)),
            'icon'=>'chart','tone'=>'slate','change'=>analytics_change($activeUsers,$previousActive),
        ],
        'dau'=>[
            'label'=>'DAU','value'=>$dau,'format'=>'number','available'=>true,
            'hint'=>'کاربران یکتای فعال در آخرین روز بازه','detail'=>analytics_change_label(analytics_change($dau,$previousDau)),
            'icon'=>'spark','tone'=>'slate','change'=>analytics_change($dau,$previousDau),
        ],
        'wau'=>[
            'label'=>'WAU','value'=>$wau,'format'=>'number','available'=>true,
            'hint'=>'کاربران یکتای فعال در ۷ روز منتهی به پایان بازه','detail'=>analytics_change_label(analytics_change($wau,$previousWau)),
            'icon'=>'users','tone'=>'slate','change'=>analytics_change($wau,$previousWau),
        ],
        'mau'=>[
            'label'=>'MAU','value'=>$mau,'format'=>'number','available'=>true,
            'hint'=>'کاربران یکتای فعال در ۳۰ روز منتهی به پایان بازه','detail'=>analytics_change_label(analytics_change($mau,$previousMau)),
            'icon'=>'users','tone'=>'slate','change'=>analytics_change($mau,$previousMau),
        ],
        'growth_rate'=>[
            'label'=>'نرخ رشد کاربران','value'=>$growthRate,'format'=>'percent','available'=>$growthRate!==null,
            'hint'=>'ثبت‌نام‌های بازه تقسیم بر کاربران ابتدای بازه','detail'=>$growthRate!==null ? analytics_change_label(analytics_change($growthRate,$previousGrowth)) : 'کاربری در ابتدای بازه نبوده است',
            'icon'=>'chart','tone'=>'gold','change'=>analytics_change($growthRate,$previousGrowth),
        ],
    ];
}

function analytics_last(array $values): ?float {
    if (!$values) return null;
    return (float)$values[count($values)-1];
}

/* -------------------------------------------------------------------------
 * Education metrics
 * ---------------------------------------------------------------------- */

// Only the figures the product really records are filled. Course completion and
// challenge completion have no recorded outcome in this build (lesson progress
// has no course-completion row, and challenge_progress only ever holds
// 'started'), so they are returned as unavailable with the reason, never as 0
// dressed up as a measurement.
function analytics_education_metrics(array $range): array {
    [$from,$to]=admin_range_bounds($range);
    $courseStarts=(int)q('SELECT COUNT(*) FROM activities WHERE event_name=? AND created_at>=? AND created_at<?',['course_started',$from,$to])->fetchColumn();
    $lessonCompletions=(int)q('SELECT COUNT(*) FROM lesson_progress WHERE status=? AND completed_at>=? AND completed_at<?',['completed',$from,$to])->fetchColumn();
    $projectStarts=(int)q('SELECT COUNT(*) FROM projects WHERE created_at>=? AND created_at<?',[$from,$to])->fetchColumn();
    $projectCompletions=(int)q('SELECT COUNT(*) FROM project_completions WHERE completed_at>=? AND completed_at<?',[$from,$to])->fetchColumn();
    // The ledger holds one row per award and carries the moment it happened, so
    // this figure includes achievement rewards without inventing a second sum.
    $xp=(int)q('SELECT COALESCE(SUM(amount),0) FROM xp_transactions WHERE created_at>=? AND created_at<?',[$from,$to])->fetchColumn();

    return [
        'course_starts'=>['label'=>'شروع دوره','value'=>$courseStarts,'format'=>'number','available'=>true,'hint'=>'رویداد شروع دوره در بازه','icon'=>'play','tone'=>'brand'],
        'lesson_completions'=>['label'=>'تکمیل درس','value'=>$lessonCompletions,'format'=>'number','available'=>true,'hint'=>'درس‌های تکمیل‌شده در بازه','icon'=>'check','tone'=>'ok'],
        'project_starts'=>['label'=>'شروع پروژه','value'=>$projectStarts,'format'=>'number','available'=>true,'hint'=>'پروژه‌های ساخته‌شده در بازه','icon'=>'folder','tone'=>'slate'],
        'project_completions'=>['label'=>'تکمیل پروژه','value'=>$projectCompletions,'format'=>'number','available'=>true,'hint'=>'ارزیابی موفق پروژه در بازه','icon'=>'badge','tone'=>'gold'],
        'xp_earned'=>['label'=>'XP دریافت‌شده','value'=>$xp,'format'=>'number','available'=>true,'hint'=>'از دفتر تراکنش XP در بازه','icon'=>'spark','tone'=>'gold'],
        'course_completions'=>['label'=>'تکمیل دوره','value'=>null,'format'=>'number','available'=>false,'hint'=>'این رویداد در سیستم ثبت نمی‌شود','icon'=>'check','tone'=>'slate'],
        'challenge_completions'=>['label'=>'تکمیل چالش','value'=>null,'format'=>'number','available'=>false,'hint'=>'وضعیت چالش فقط «شروع‌شده» ثبت می‌شود','icon'=>'flag','tone'=>'slate'],
    ];
}

/* -------------------------------------------------------------------------
 * Comparison
 * ---------------------------------------------------------------------- */

function analytics_comparison(array $current,?array $previous,string $currentLabel,string $previousLabel): array {
    $rows=[];
    foreach (['new_users'=>'کاربران جدید','active_users'=>'کاربران فعال','dau'=>'DAU','wau'=>'WAU','mau'=>'MAU','growth_rate'=>'نرخ رشد'] as $key=>$label) {
        $currentValue=$current[$key]['value'] ?? null;
        $previousValue=$previous[$key]['value'] ?? null;
        $change=analytics_change(
            $currentValue===null ? null : (float)$currentValue,
            $previousValue===null ? null : (float)$previousValue
        );
        $rows[]=[
            'key'=>$key,
            'label'=>$label,
            'current'=>$currentValue,
            'previous'=>$previousValue,
            'change'=>$change,
            'change_label'=>analytics_change_label($change),
            'format'=>$current[$key]['format'] ?? 'number',
        ];
    }
    return ['rows'=>$rows,'current_label'=>$currentLabel,'previous_label'=>$previousLabel];
}

/* -------------------------------------------------------------------------
 * Cohort and retention
 * ---------------------------------------------------------------------- */

// The local Saturday that starts the week containing the timestamp. Iranian
// weeks start on Saturday; using PHP's ISO week (Monday) would split every
// cohort in the wrong place.
function analytics_week_start(DateTimeImmutable $moment): DateTimeImmutable {
    $weekday=(int)$moment->format('N'); // 1 = Monday … 7 = Sunday
    $daysSinceSaturday=($weekday-6+7)%7;
    return $moment->modify('-'.$daysSinceSaturday.' days');
}

function analytics_month_start(DateTimeImmutable $moment): DateTimeImmutable {
    return $moment->modify('first day of this month');
}

function analytics_cohort_options(array $query): array {
    $granularity=($query['granularity'] ?? 'week')==='month' ? 'month' : 'week';
    $tz=admin_timezone();
    $today=new DateTimeImmutable('today',$tz);
    $defaultDays=$granularity==='month' ? 365 : 84;
    $from=$today->modify('-'.($defaultDays-1).' days');
    $to=$today;
    $error=null;

    $fromRaw=latin_digits(trim((string)($query['from'] ?? '')));
    $toRaw=latin_digits(trim((string)($query['to'] ?? '')));
    if ($fromRaw!=='' || $toRaw!=='') {
        $fromParsed=$fromRaw!=='' ? DateTimeImmutable::createFromFormat('!Y-m-d',$fromRaw,$tz) : null;
        $toParsed=$toRaw!=='' ? DateTimeImmutable::createFromFormat('!Y-m-d',$toRaw,$tz) : null;
        if (($fromRaw!=='' && (!$fromParsed || $fromParsed->format('Y-m-d')!==$fromRaw))
            || ($toRaw!=='' && (!$toParsed || $toParsed->format('Y-m-d')!==$toRaw))) {
            $error='تاریخ فیلتر ثبت‌نام معتبر نیست.';
        } elseif ($fromParsed && $toParsed && $fromParsed>$toParsed) {
            $error='تاریخ شروع نباید بعد از تاریخ پایان باشد.';
        } elseif ($fromParsed && $toParsed && (int)$fromParsed->diff($toParsed)->days>365) {
            $error='بازهٔ ثبت‌نام حداکثر یک سال است.';
        } else {
            if ($fromParsed) $from=$fromParsed;
            if ($toParsed) $to=$toParsed;
            if ($to>$today) $to=$today;
        }
    }
    if ($error!==null) {
        $from=$today->modify('-'.($defaultDays-1).' days');
        $to=$today;
    }

    return [
        'granularity'=>$granularity,
        'from_date'=>$from->format('Y-m-d'),
        'to_date'=>$to->format('Y-m-d'),
        'from_ts'=>$from->getTimestamp(),
        'to_ts'=>min(time(),$to->modify('+1 day')->getTimestamp()),
        'periods'=>12,
        'error'=>$error,
    ];
}

// Weekly or monthly cohorts keyed on the user's first successful registration,
// with the retention matrix the heatmap draws. A period that has not finished
// yet is marked incomplete and carries no percentage, so an unfinished week is
// never shown as 0% churn.
function analytics_cohort(array $options): array {
    $granularity=$options['granularity'];
    $tz=admin_timezone();
    $now=new DateTimeImmutable('now',$tz);
    $periods=(int)$options['periods'];
    $fromUtc=gmdate('Y-m-d H:i:s',$options['from_ts']);
    $toUtc=gmdate('Y-m-d H:i:s',$options['to_ts']);

    $users=[];
    $statement=q('SELECT id,created_at FROM users WHERE created_at>=? AND created_at<? ORDER BY created_at',[$fromUtc,$toUtc]);
    while ($row=$statement->fetch()) {
        $registered=(new DateTimeImmutable((string)$row['created_at'],new DateTimeZone('UTC')))->setTimezone($tz);
        $key=($granularity==='month' ? analytics_month_start($registered) : analytics_week_start($registered))->format('Y-m-d');
        $users[(int)$row['id']]=['cohort'=>$key,'registered'=>$registered];
    }

    $cohortStarts=[];
    foreach ($users as $user) $cohortStarts[$user['cohort']]=true;
    ksort($cohortStarts);

    $cohortStartMoments=[];
    foreach (array_keys($cohortStarts) as $key) {
        $cohortStartMoments[$key]=new DateTimeImmutable($key.' 00:00:00',$tz);
    }

    $sizes=[];
    foreach ($users as $user) $sizes[$user['cohort']]=($sizes[$user['cohort']] ?? 0)+1;

    $active=[];
    if ($users && $cohortStartMoments) {
        $earliest=min(array_map(static fn(DateTimeImmutable $d): int => $d->getTimestamp(),$cohortStartMoments));
        $activityFrom=gmdate('Y-m-d H:i:s',$earliest);
        $sql='SELECT a.user_id AS user_id,a.created_at AS at FROM activities a JOIN users u ON u.id=a.user_id '
            .'WHERE u.created_at>=? AND u.created_at<? AND a.created_at>=? AND a.created_at<? '
            .'AND a.event_name IN ('.analytics_active_event_placeholders().')';
        $statement=q($sql,array_merge([$fromUtc,$toUtc,$activityFrom,admin_utc_now()],ANALYTICS_ACTIVE_EVENTS));
        while ($row=$statement->fetch()) {
            $userId=(int)$row['user_id'];
            if (!isset($users[$userId])) continue;
            $moment=(new DateTimeImmutable((string)$row['at'],new DateTimeZone('UTC')))->setTimezone($tz);
            $cohort=$users[$userId]['cohort'];
            $period=analytics_period_index($cohortStartMoments[$cohort],$moment,$granularity);
            if ($period<0) continue;
            $active[$cohort][$period][$userId]=true;
        }
    }

    $maxPeriod=0;
    foreach (array_keys($cohortStartMoments) as $cohortKey) {
        $start=$cohortStartMoments[$cohortKey];
        for ($period=1;$period<$periods;$period++) {
            if (analytics_period_end($start,$period,$granularity)<=$now) $maxPeriod=max($maxPeriod,$period);
        }
    }

    $rows=[];
    $summaryCells=[];
    foreach ($cohortStartMoments as $cohortKey=>$start) {
        $size=$sizes[$cohortKey] ?? 0;
        $cells=[];
        for ($period=0;$period<=$maxPeriod;$period++) {
            $complete=$period===0 ? true : analytics_period_end($start,$period,$granularity)<=$now;
            if ($period===0) {
                $cells[]=['period'=>0,'percent'=>100.0,'active'=>$size,'complete'=>true];
                continue;
            }
            if (!$complete) {
                $cells[]=['period'=>$period,'percent'=>null,'active'=>null,'complete'=>false];
                continue;
            }
            $activeCount=count($active[$cohortKey][$period] ?? []);
            $percent=$size>0 ? round($activeCount/$size*100,1) : null;
            $cells[]=['period'=>$period,'percent'=>$percent,'active'=>$activeCount,'complete'=>true];
            if ($size>0 && $percent!==null) $summaryCells[$period][]=[$activeCount,$size];
        }
        $rows[]=[
            'key'=>$cohortKey,
            'label'=>analytics_cohort_label($start,$granularity),
            'size'=>$size,
            'cells'=>$cells,
        ];
    }
    $rows=array_reverse($rows); // newest cohort first, the way the heatmap reads

    $columns=[];
    for ($period=0;$period<=$maxPeriod;$period++) $columns[]=['index'=>$period,'label'=>analytics_period_label($period,$granularity)];

    return [
        'granularity'=>$granularity,
        'from_date'=>$options['from_date'],
        'to_date'=>$options['to_date'],
        'error'=>$options['error'],
        'columns'=>$columns,
        'rows'=>$rows,
        'summary'=>[
            'cohort_size'=>array_sum($sizes),
            'average_retention'=>analytics_weighted_retention($summaryCells),
            // Week and month retention are different measurements; a monthly
            // cohort has no meaningful "week 4" and a weekly one no "month 1".
            'week1'=>$granularity==='week' ? analytics_weighted_retention([1=>$summaryCells[1] ?? []]) : null,
            'week4'=>$granularity==='week' ? analytics_weighted_retention([4=>$summaryCells[4] ?? []]) : null,
            'month1'=>$granularity==='month' ? analytics_weighted_retention([1=>$summaryCells[1] ?? []]) : null,
        ],
        'empty'=>count($rows)===0,
        'insufficient'=>$maxPeriod===0,
    ];
}

// How many whole periods separate the cohort start from the moment. Negative
// when the activity predates registration, which is ignored.
function analytics_period_index(DateTimeImmutable $cohortStart,DateTimeImmutable $moment,string $granularity): int {
    if ($granularity==='month') {
        return ((int)$moment->format('Y')-(int)$cohortStart->format('Y'))*12+((int)$moment->format('n')-(int)$cohortStart->format('n'));
    }
    return (int)floor(($cohortStart->diff($moment)->days)/7);
}

function analytics_period_end(DateTimeImmutable $cohortStart,int $period,string $granularity): DateTimeImmutable {
    return $granularity==='month'
        ? $cohortStart->modify('+'.$period.' months')->modify('+1 month')
        : $cohortStart->modify('+'.($period+1).' weeks');
}

function analytics_cohort_label(DateTimeImmutable $start,string $granularity): string {
    if ($granularity==='month') {
        $parts=jdate_parts($start->format('Y-m-d').' 12:00:00');
        return analytics_persian_months()[$parts[1]] ?? $start->format('Y-m');
    }
    return 'هفتهٔ '.jdate($start->format('Y-m-d').' 12:00:00');
}

function analytics_period_label(int $period,string $granularity): string {
    if ($period===0) return $granularity==='month' ? 'ماه ثبت‌نام' : 'هفتهٔ ثبت‌نام';
    return $granularity==='month' ? 'ماه '.fa($period) : 'هفتهٔ '.fa($period);
}

function analytics_persian_months(): array {
    return [1=>'فروردین',2=>'اردیبهشت',3=>'خرداد',4=>'تیر',5=>'مرداد',6=>'شهریور',7=>'مهر',8=>'آبان',9=>'آذر',10=>'دی',11=>'بهمن',12=>'اسفند'];
}

// Weighted by cohort size, so a two-person cohort cannot outweigh a two-hundred
// one. Only completed cells are passed in; no completed cell means no number.
function analytics_weighted_retention(array $cellsByPeriod): ?float {
    $active=0;
    $total=0;
    foreach ($cellsByPeriod as $cells) {
        foreach ($cells as [$cellActive,$cellSize]) {
            $active+=$cellActive;
            $total+=$cellSize;
        }
    }
    return $total>0 ? round($active/$total*100,1) : null;
}

/* -------------------------------------------------------------------------
 * Payloads
 * ---------------------------------------------------------------------- */

function analytics_payload(array $range): array {
    $daily=analytics_daily($range);
    $previousRange=analytics_previous_range($range);
    $previousDaily=null;
    try {
        $previousDaily=analytics_daily($previousRange);
    } catch (Throwable $e) {
        // A missing comparison window must not take the current numbers down;
        // the cards then say the change is not comparable.
        error_log('Analytics comparison failed: '.get_class($e));
    }
    $metrics=analytics_user_metrics($range,$daily,$previousDaily);

    return [
        'range'=>[
            'key'=>$range['key'],
            'label'=>$range['label'],
            'from'=>$range['from_date'],
            'to'=>$range['to_date'],
        ],
        'previous_range'=>[
            'label'=>$previousRange['label'],
            'from'=>$previousRange['from_date'],
            'to'=>$previousRange['to_date'],
        ],
        'metrics'=>$metrics,
        'comparison'=>analytics_comparison($metrics,$previousDaily!==null ? analytics_user_metrics($previousRange,$previousDaily,null) : null,$range['label'],$previousRange['label']),
        'education'=>analytics_education_metrics($range),
        'series'=>$daily+[
            'charts'=>[
                'growth'=>$daily['cumulative'],
                'registrations'=>$daily['registrations'],
                'dau'=>$daily['dau'],
                'wau'=>$daily['wau'],
                'mau'=>$daily['mau'],
                'events'=>$daily['events'],
            ],
        ],
    ];
}

function analytics_cohort_payload(array $options): array {
    return analytics_cohort($options);
}
