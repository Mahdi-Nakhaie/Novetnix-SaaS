<?php
declare(strict_types=1);

/* The gamification surface: the level/XP controls in the panel header, the
   notification panel behind the bell, and the two destinations they lead to —
   "دستاوردهای من" (the achievement cards) and "پیشرفت من" (the report).

   Every figure on this file's pages comes from gamification.php, which reads
   stored rows. No view here decides whether an achievement is complete, and no
   view computes a level. */

// Persian relative time from a stored UTC timestamp; the panel's own format.
function gamification_ago(string $utc): string {
    $stamp=strtotime($utc.' UTC');
    if ($stamp===false) return '—';
    $seconds=max(0,time()-$stamp);
    if ($seconds<60) return 'همین حالا';
    if ($seconds<3600) return fa(intdiv($seconds,60)).' دقیقه پیش';
    if ($seconds<86400) return fa(intdiv($seconds,3600)).' ساعت پیش';
    if ($seconds<604800) return fa(intdiv($seconds,86400)).' روز پیش';
    return jdate($utc);
}

function gamification_number(int $value): string {
    return fa(number_format($value,0,'.','٬'));
}

/* A Skill Score is a 0..100 number that can carry one decimal. It is printed
   with Persian digits and separators so it reads like the rest of the panel. */
function gamification_score(float $value): string {
    $text=number_format(round($value,1),1,'٫','٬');
    $text=preg_replace('~٫0$~u','',$text) ?? $text;
    return fa($text);
}

function gamification_status_label(string $status): string {
    return match ($status) {
        'claimed'=>'دریافت‌شده',
        'claimable'=>'آمادهٔ دریافت',
        'in_progress'=>'در حال پیشرفت',
        default=>'قفل‌شده',
    };
}

/* A progress bar whose width is set from its data attribute by the panel
   script. The percentage is also written as text next to it, so the figure is
   readable before the script runs. */
function gamification_meter(int $percent,string $label,bool $gold=false): void {
    $percent=max(0,min(100,$percent));
    echo '<div class="pn-meter'.($gold?' pn-meter--gold':'').'"><div class="pn-bar" role="progressbar" aria-label="'.h($label).'" aria-valuemin="0" aria-valuemax="100" aria-valuenow="'.$percent.'"><span data-gm-bar data-value="'.$percent.'"></span></div><div class="pn-meter__meta"><span>'.h($label).'</span><strong>'.fa($percent).'٪</strong></div></div>';
}

/* One column chart. Heights are the bar's data attribute; the value is printed
   under each column, so the chart is still exact without the script. */
function gamification_columns(array $series,string $caption): void {
    $max=0;
    foreach ($series as $point) $max=max($max,(int)$point['value']);
    $max=max(1,$max);
    $total=0;
    foreach ($series as $point) $total+=(int)$point['value'];
    echo '<div class="gm-chart" data-gm-chart data-max="'.$max.'" role="img" aria-label="'.h($caption.'؛ مجموع '.gamification_number($total)).'">';
    foreach ($series as $point) {
        $value=(int)$point['value'];
        echo '<div class="gm-chart__col'.($value>0?' has-value':'').'" title="'.h((string)$point['label'].' · '.gamification_number($value)).'"><span class="gm-chart__bar" data-gm-bar data-value="'.(int)round($value/$max*100).'"></span><span class="gm-chart__value">'.gamification_number($value).'</span><small class="gm-chart__label">'.h((string)($point['short'] ?? $point['label'])).'</small></div>';
    }
    echo '</div>';
}

function gamification_trend(array $series,int $withData,string $caption,string $emptyHint): void {
    if ($withData<2) {
        echo '<div class="gm-empty"><span class="gm-empty__icon" aria-hidden="true">'.panel_icon('chart',22).'</span><strong>'.h($emptyHint).'</strong><p>به‌محض ثبت فعالیت بیشتر، این نمودار از داده‌های واقعی ساخته می‌شود.</p></div>';
        return;
    }
    gamification_columns($series,$caption);
}

// ------------------------------------------------------- header controls

/* The three controls the header gains: the level badge with its progress
   popover, the XP figure, and the bell. They sit between the page title and
   the account block, so nothing that already existed moves or changes. */
function gamification_header_controls(array $me): void {
    $summary=learner_progress_summary((int)$me['id']);
    $feed=notifications_feed((int)$me['id']);
    $level=$summary['level'];
    $next=$level['next'];
    $popLabel=$next===null ? 'بالاترین سطح' : 'تا سطح '.fa($level['level']+1).' · '.gamification_number($summary['remaining_xp']).' XP باقی مانده';
    echo '<div class="pn-top-meta">';
    echo '<div class="pn-level" data-pn-level="'.(int)$level['level'].'"><a class="pn-level__badge" href="'.h(url('dashboard/gamification')).'" aria-describedby="pn-level-pop">'
        .panel_icon('trophy',18).'<span data-pn-level-badge>سطح '.fa($level['level']).'</span></a>'
        .'<div class="pn-level__pop" id="pn-level-pop" role="tooltip"><div class="pn-level__pop-head"><strong data-gm-pop-level>سطح '.fa($level['level']).'</strong><span data-gm-pop-xp>'.gamification_number($summary['xp']).' XP</span></div>'
        .'<div class="pn-bar" role="progressbar" aria-label="پیشرفت تا سطح بعدی" aria-valuemin="0" aria-valuemax="100" aria-valuenow="'.(int)$level['progress'].'"><span data-gm-bar data-value="'.(int)$level['progress'].'"></span></div>'
        .'<p data-gm-pop-next>'.h($popLabel).'</p><a class="pn-level__pop-link" href="'.h(url('dashboard/gamification/progress')).'">دیدن پیشرفت من ←</a></div></div>';
    echo '<a class="pn-xp" href="'.h(url('dashboard/gamification')).'" aria-label="'.gamification_number($summary['xp']).' XP · دیدن پیشرفت">'.panel_icon('spark',18).'<span class="pn-xp__num" data-pn-xp-value>'.gamification_number($summary['xp']).'</span><small class="pn-xp__unit">XP</small></a>';
    echo '<div class="pn-bell" data-pn-bell data-pn-unread="'.(int)$feed['unread'].'" data-pn-endpoint="'.h(url('notifications/read')).'">';
    echo '<button type="button" class="pn-bell__btn" data-pn-bell-toggle aria-expanded="false" aria-controls="pn-notifications" aria-label="اعلان‌ها'.($feed['unread']>0 ? ' · '.fa($feed['unread']).' خوانده‌نشده' : '').'">'.panel_icon('bell',20).($feed['unread']>0 ? '<span class="pn-bell__count" data-pn-bell-count>'.fa($feed['unread']).'</span>' : '<span class="pn-bell__count" data-pn-bell-count hidden></span>').'</button>';
    echo '<div class="pn-notif" id="pn-notifications" hidden aria-label="اعلان‌ها"><header class="pn-notif__head"><div><strong>اعلان‌ها</strong><span data-pn-bell-summary>'.($feed['unread']>0 ? fa($feed['unread']).' خوانده‌نشده' : 'همه خوانده شده').'</span></div>';
    if ($feed['unread']>0) echo '<button type="button" class="pn-notif__all" data-pn-bell-read-all>خواندن همه</button>';
    echo '</header>';
    if (!$feed['items']) {
        echo '<div class="pn-notif__empty">'.panel_icon('bell',22).'<strong>اعلانی نداری</strong><p>پیام تازه، پاسخ پشتیبانی، نظر زیر پست‌هایت و دستاوردهای آمادهٔ دریافت اینجا نمایش داده می‌شوند.</p></div>';
    } else {
        echo '<ul class="pn-notif__list">';
        foreach ($feed['items'] as $item) {
            echo '<li class="pn-notif__item is-'.h((string)$item['kind']).'" data-pn-notif="'.h((string)$item['id']).'"><a class="pn-notif__link" href="'.h(url((string)$item['href'])).'"><span class="pn-notif__icon" aria-hidden="true">'.panel_icon(gamification_notification_icon((string)$item['kind']),18).'</span><span class="pn-notif__copy"><strong>'.h((string)$item['title']).'</strong><span>'.h((string)$item['body']).'</span><time datetime="'.h(str_replace(' ','T',(string)$item['at']).'Z').'">'.h(gamification_ago((string)$item['at'])).'</time></span></a>';
            if (in_array((string)$item['kind'],['message','support','comment','warning','suspension','report'],true)) echo '<button type="button" class="pn-notif__read" data-pn-notif-read aria-label="علامت‌گذاری به‌عنوان خوانده‌شده">'.panel_icon('tick',16).'</button>';
            echo '</li>';
        }
        echo '</ul>';
        echo '<footer class="pn-notif__foot"><a href="'.h(url('messages')).'">پیام‌ها</a><a href="'.h(url('dashboard/support')).'">پشتیبانی</a><a href="'.h(url('dashboard/gamification')).'">دستاوردها</a></footer>';
    }
    echo '</div></div>';
    echo '</div>';
}

function gamification_notification_icon(string $kind): string {
    return match ($kind) {
        'message'=>'mail',
        'support'=>'lifebuoy',
        'comment'=>'users',
        'warning'=>'alert',
        'suspension'=>'lock',
        'report'=>'flag',
        'achievement'=>'award',
        'medal'=>'trophy',
        default=>'bell',
    };
}

// ------------------------------------------------------------- the page

/* The two destinations share one header: a compact title and the switch between
   the achievement list and the progress report. Each page renders only its own
   content underneath. */
function gamification_switch(string $active): void {
    $tabs=[
        ['overview','dashboard/gamification','grid','قلمرو من'],
        ['nexa','dashboard/gamification/nexa','card','کیف پول NEXA'],
        ['progress','dashboard/gamification/progress','chart','پیشرفت من'],
        ['achievements','dashboard/gamification/achievements','trophy','دستاوردهای من'],
    ];
    echo '<nav class="gm-jump" aria-label="بخش‌های صفحه">';
    foreach ($tabs as [$key,$href,$icon,$label]) {
        echo '<a href="'.h(url($href)).'"'.($active===$key?' aria-current="page"':'').'>'.panel_icon($icon,16).'<span>'.h($label).'</span></a>';
    }
    echo '</nav>';
}

function gamification_page(int $userId): void {
    $cards=learner_achievements($userId);

    panel_head('دستاوردهای من','','panel-heading--gm');
    echo '<div class="gm" data-gm-page data-gm-endpoint="'.h(url('achievements/claim')).'" data-gm-csrf="'.h(csrf()).'">';
    gamification_switch('achievements');

    $counts=['all'=>count($cards),'claimable'=>0,'claimed'=>0,'in_progress'=>0,'locked'=>0];
    foreach ($cards as $card) $counts[(string)$card['status']]++;
    echo '<section class="gm-section" aria-label="دستاوردها">';
    if ($counts['claimable']>0) {
        echo '<div class="gm-ready" role="status"><span class="gm-ready__icon" aria-hidden="true">'.panel_icon('spark',18).'</span><p class="gm-ready__copy"><strong>'.fa($counts['claimable']).' دستاورد آمادهٔ دریافت است.</strong> پاداششان را از همین کارت‌ها بگیر.</p></div>';
    }
    $filters=[['all','همهٔ دستاوردها',$counts['all']],['claimable','آمادهٔ دریافت',$counts['claimable']],['in_progress','در حال پیشرفت',$counts['in_progress']],['claimed','تکمیل‌شده',$counts['claimed']],['locked','قفل‌شده',$counts['locked']]];
    echo '<div class="gm-filters" role="group" aria-label="فیلتر دستاوردها" data-gm-filters>';
    foreach ($filters as [$value,$label,$count]) echo '<button type="button" class="gm-filter'.($value==='all'?' is-active':'').'" data-gm-filter="'.$value.'" aria-pressed="'.($value==='all'?'true':'false').'">'.h($label).'<span>'.fa($count).'</span></button>';
    echo '</div>';

    echo '<div class="gm-grid" data-gm-grid>';
    foreach ($cards as $card) gamification_card($card);
    echo '</div>';
    echo '<div class="gm-empty" data-gm-empty hidden>'.panel_icon('award',22).'<strong>دستاوردی با این فیلتر نیست</strong><p>فیلتر را پاک کن تا همهٔ دستاوردها را ببینی.</p><button type="button" class="pn-btn pn-btn--ghost" data-gm-filter-reset>نمایش همه</button></div>';
    echo '</section></div>';
}

function gamification_progress_page(int $userId): void {
    $summary=learner_progress_summary($userId);
    $report=learner_progress_report($userId);
    $level=$summary['level'];
    $stats=$report['stats'];
    $completion=$report['completion'];

    panel_head('پیشرفت من','','panel-heading--gm');
    echo '<div class="gm">';
    gamification_switch('progress');

    echo '<section class="gm-section" aria-label="پیشرفت من">';

    // Summary: level, XP, distance to the next level, collected achievements.
    echo '<article class="gm-summary"><div class="gm-summary__level"><span class="gm-summary__medal" aria-hidden="true">'.panel_icon('trophy',26).'</span><div><span class="gm-summary__caption">سطح فعلی</span><strong class="gm-summary__figure" data-gm-level-figure>'.fa($level['level']).'</strong></div></div>';
    echo '<div class="gm-summary__meter">'.($level['next']===null
        ? '<div class="gm-summary__top"><strong>بالاترین سطح</strong><span data-gm-summary-xp>'.gamification_number($summary['xp']).' XP</span></div><p>به انتهای مسیر سطح‌بندی رسیده‌ای؛ تجربهٔ بعدی سطح تازه‌ای باز نمی‌کند.</p>'
        : '<div class="gm-summary__top"><strong data-gm-summary-xp>'.gamification_number($summary['xp']).' XP</strong><span data-gm-summary-remaining>'.gamification_number($summary['remaining_xp']).' XP تا سطح '.fa($level['level']+1).'</span></div>'.'<div class="pn-bar" role="progressbar" aria-label="پیشرفت تا سطح بعدی" aria-valuemin="0" aria-valuemax="100" aria-valuenow="'.(int)$level['progress'].'"><span data-gm-bar data-value="'.(int)$level['progress'].'"></span></div><p>'.fa((int)$level['progress']).'٪ از مسیر سطح '.fa($level['level']).' تا سطح '.fa($level['level']+1).' طی شده است.</p>')
    .'</div>';
    echo '<dl class="gm-summary__facts"><div><dt>دستاوردهای دریافت‌شده</dt><dd data-gm-achievements-figure>'.fa($summary['achievements']).' از '.fa($summary['achievements_total']).'</dd></div><div><dt>روزهای متوالی فعالیت</dt><dd>'.fa($stats['streak']).' روز</dd></div><div><dt>مجموع XP</dt><dd data-gm-xp-figure>'.gamification_number($summary['xp']).'</dd></div></dl></article>';

    // Main figures. A zero is a fact, not an empty state.
    $figures=[
        ['badge','پروژه‌های تکمیل‌شده',gamification_number($stats['projects']),'پروژه با اجرای موفق'],
        ['flag','چالش‌های موفق',gamification_number($stats['challenges']),'ارزیابی خودکار پاس‌شده'],
        ['check','درس‌های تکمیل‌شده',gamification_number($stats['lessons']),'درس با آزمون تأییدشده'],
        ['book','دوره‌های تکمیل‌شده',gamification_number($stats['courses']),'دورهٔ کامل‌شده'],
        ['spark','مجموع XP',gamification_number($stats['xp']),'از تراکنش‌های ثبت‌شده'],
        ['award','دستاوردهای دریافت‌شده',fa($stats['achievements']).' از '.fa($summary['achievements_total']),'پاداش جمع‌شده'],
        ['flame','روزهای متوالی فعالیت',fa($stats['streak']),'بهترین رکورد: '.fa($stats['streak_best']).' روز'],
        ['play','اجرای موفق کد',gamification_number($stats['runs']),'اجرای ثبت‌شده در سرور'],
    ];
    echo '<div class="gm-figures">';
    foreach ($figures as [$icon,$label,$value,$hint]) echo '<div class="gm-figure"><span class="gm-figure__icon" aria-hidden="true">'.panel_icon($icon,20).'</span><span class="gm-figure__label">'.h($label).'</span><strong class="gm-figure__value">'.h($value).'</strong><small>'.h($hint).'</small></div>';
    echo '</div>';

    // Charts, each with its own honest empty state.
    echo '<div class="gm-charts">';
    echo '<article class="gm-panel"><header><h3>روند XP در هفته‌های اخیر</h3><p>مجموع XP ثبت‌شده در دفتر تراکنش‌ها، هفته‌به‌هفته.</p></header>';
    gamification_trend($report['xp_series'],$report['xp_weeks_with_data'],'نمودار XP هفتگی','هنوز XP در دو هفتهٔ متفاوت ثبت نشده است');
    echo '</article>';
    echo '<article class="gm-panel"><header><h3>فعالیت‌های آموزشی در ۱۴ روز اخیر</h3><p>هر ستون، تعداد درس، چالش و اجرای موفق آن روز است.</p></header>';
    gamification_trend($report['activity_series'],$report['activity_days_with_data'],'نمودار فعالیت روزانه','در دو هفتهٔ اخیر فعالیت کافی ثبت نشده است');
    echo '</article>';
    echo '<article class="gm-panel"><header><h3>میزان تکمیل پروژه‌ها و چالش‌ها</h3><p>چالش پاس‌شده از کل کتابخانه، و پروژه‌هایی که دست‌کم یک اجرای موفق دارند.</p></header><div class="gm-meters">';
    gamification_meter($completion['challenges_percent'],'چالش‌های موفق: '.fa($completion['challenges']).' از '.fa($completion['challenges_total']));
    gamification_meter($completion['projects_percent'],'پروژه‌های اجراشده: '.fa($completion['projects_ran']).' از '.fa($completion['projects_created']),true);
    echo '</div><dl class="gm-panel__facts"><div><dt>درس‌های تأییدشده</dt><dd>'.fa($stats['lessons']).'</dd></div><div><dt>دیتاست‌های واردشده</dt><dd>'.fa($stats['datasets']).'</dd></div><div><dt>اجرای موفق</dt><dd>'.fa($stats['runs']).'</dd></div></dl></article>';
    echo '</div>';
    echo '</section></div>';
}

function gamification_card(array $card): void {
    $status=(string)$card['status'];
    $claimable=$status==='claimable';
    $icon=(string)$card['icon'];
    $goal=(int)$card['goal'];
    echo '<article class="gm-card is-'.h($status).'" data-gm-card data-status="'.h($status).'" data-key="'.h((string)$card['key']).'" data-xp="'.(int)$card['xp'].'" aria-labelledby="gm-card-'.h((string)$card['key']).'">';
    echo '<div class="gm-card__top"><span class="gm-card__icon" aria-hidden="true">'.panel_icon($icon,22).'</span><span class="gm-card__status">'.($status==='claimed'?panel_icon('tick',14):'').h(gamification_status_label($status)).'</span></div>';
    echo '<h3 class="gm-card__title" id="gm-card-'.h((string)$card['key']).'">'.h((string)$card['title']).'</h3>';
    echo '<p class="gm-card__desc">'.h((string)$card['description']).'</p>';
    echo '<p class="gm-card__criteria"><span class="gm-card__criteria-label">معیار تکمیل</span><span class="gm-card__criteria-text">'.h((string)$card['criteria']).'</span></p>';
    if ($goal>1 || $status==='in_progress') {
        echo '<div class="gm-card__progress"><div class="pn-bar" role="progressbar" aria-label="پیشرفت دستاورد" aria-valuemin="0" aria-valuemax="100" aria-valuenow="'.(int)$card['percent'].'"><span data-gm-bar data-value="'.(int)$card['percent'].'"></span></div><small>'.fa((int)$card['value']).' از '.fa($goal).' · '.fa((int)$card['percent']).'٪</small></div>';
    }
    echo '<div class="gm-card__foot"><span class="gm-card__xp'.($status==='claimed'?' is-claimed':'').'">'.panel_icon('spark',15).'+'.fa((int)$card['xp']).' XP</span>';
    if ($status==='claimed') {
        echo '<span class="gm-card__done">'.panel_icon('tick',16).' دریافت‌شده</span>';
    } else {
        // The label is the same in every state, as the brief asks; a disabled
        // button says why in its title and the badge above it names the state.
        echo '<button type="button" class="gm-claim" data-gm-claim="'.h((string)$card['key']).'"'.($claimable?'':' disabled title="پس از تکمیل معیار این دستاورد فعال می‌شود"').'>دریافت XP</button>';
    }
    echo '</div></article>';
}

// ------------------------------------------------------------- overview

/* The approved artwork each specialist badge owns, keyed by the badge's
   permanent slug. A badge without its file renders no image at all (never a
   placeholder or a broken icon); a badge the learner has not earned renders no
   image either. There are no tiers, levels or locked states here. */
const GAMIFICATION_SPECIALIST_ARTWORK = [
    'python-alchemist'=>'badges/python_alchemist.webp',
    'neural-architect'=>'badges/neural_architect.webp',
    'data-explorer'=>'badges/data_explorer.webp',
    'bug-hunter'=>'badges/bug_hunter.webp',
    'analytical-mind'=>'badges/analytical_mind.webp',
    'future-builder'=>'badges/future_builder.webp',
    'challenge-conqueror'=>'badges/challenge_conqueror.webp',
];

/* The approved artwork for the seven global medal ranks, in rank order. */
const GAMIFICATION_MEDAL_ARTWORK = [
    'copper'=>'medals/copper_medal.webp',
    'bronze'=>'medals/bronze_medal.webp',
    'silver'=>'medals/silver_medal.webp',
    'gold'=>'medals/gold_medal.webp',
    'platinum'=>'medals/platinum_medal.webp',
    'diamond'=>'medals/diamond_medal.webp',
    'titanium'=>'medals/titanium_medal.webp',
];

const GAMIFICATION_NEXA_ARTWORK = 'currency/nexa_coin.webp';

/* Resolves a file under public/assets/gamification/ to its public URL. Returns
   null when the file is absent, so a missing asset is reported by omission
   instead of a broken <img>. */
function gamification_artwork_url(string $relative): ?string {
    $relative=ltrim($relative,'/');
    if ($relative==='' || str_contains($relative,'..')) return null;
    return is_file(dirname(__DIR__).'/public/assets/gamification/'.$relative) ? '/assets/gamification/'.$relative : null;
}

/* The display name of the learner whose realm is being rendered. A blank name
   falls back to the same neutral label the rest of the panel uses. */
function gamification_user_name(int $userId): string {
    $name=trim((string)q('SELECT name FROM users WHERE id=?',[$userId])->fetchColumn());
    return $name!=='' ? $name : 'یادگیرندهٔ نوونتیکس';
}

/* Date and UTC time of a stored timestamp, in the panel's Jalali format. */
function gamification_datetime(string $utc): string {
    $stamp=strtotime($utc.' UTC');
    if ($stamp===false) return jdate($utc);
    return jdate($utc).' · '.fa(gmdate('H:i',$stamp));
}

/* The seven specialist badges and this learner's earned state, read from the
   existing badge backend. Tier fields returned by the API stay out of this
   view on purpose: the approved model is one identity per badge. */
function gamification_specialist_badges(int $userId): array {
    $list=badge_list($userId,['kind'=>'badge','per_page'=>50]);
    $items=[];
    foreach ($list['items'] as $item) {
        $key=(string)$item['key'];
        if (!isset(GAMIFICATION_SPECIALIST_ARTWORK[$key])) continue;
        $earned=(bool)$item['earned'];
        $items[]=[
            'key'=>$key,
            'title'=>(string)$item['title'],
            'title_en'=>(string)($item['title_en'] ?? ''),
            'description'=>trim((string)($item['description'] ?? '')),
            'earned'=>$earned,
            'awarded_at'=>$earned && ($item['awarded_at'] ?? null)!==null ? (string)$item['awarded_at'] : null,
            'artwork'=>$earned ? gamification_artwork_url(GAMIFICATION_SPECIALIST_ARTWORK[$key]) : null,
        ];
    }
    return [
        'items'=>$items,
        'total'=>count(GAMIFICATION_SPECIALIST_ARTWORK),
        'earned'=>count(array_filter($items,static fn(array $badge): bool=>$badge['earned'])),
    ];
}

/* The global medal view: the current rank with its artwork, the server-side
   Skill Score and progress to the next rank, the seven ranks in approved order,
   and the permanent history. A learner who has not been initialized yet keeps
   `rank` null; registration and the migration backfill write the initial Copper
   rank as a real row, never as a display fallback. */
function gamification_medal_view(int $userId): array {
    $medal=medal_read($userId);
    $current=$medal['rank'];
    if (is_array($current)) {
        $current['artwork']=gamification_artwork_url(GAMIFICATION_MEDAL_ARTWORK[(string)$current['key']] ?? '');
    }
    $history=[];
    foreach ($medal['history'] as $entry) {
        $entry['artwork']=gamification_artwork_url(GAMIFICATION_MEDAL_ARTWORK[(string)($entry['new_rank'] ?? '')] ?? '');
        $history[]=$entry;
    }
    $ranks=[];
    foreach ($medal['ranks'] as $rank) $ranks[]=$rank;
    return [
        'earned'=>(bool)$medal['earned'],
        'rank'=>is_array($current) ? $current : null,
        'history'=>$history,
        'ranks'=>$ranks,
        'score'=>(float)($medal['score'] ?? 0.0),
        'skill'=>is_array($medal['skill'] ?? null) ? $medal['skill'] : ['score'=>0.0,'components'=>[],'evidence_count'=>0,'policy_version'=>null],
        'progress'=>is_array($medal['progress'] ?? null) ? $medal['progress'] : null,
        'auto_enabled'=>(bool)($medal['auto_enabled'] ?? false),
        'evaluation_status'=>(string)($medal['evaluation_status'] ?? 'awaiting_evidence'),
    ];
}

function gamification_xp_label(array $entry): string {
    $source=(string)($entry['source'] ?? '');
    $label=(string)($entry['label'] ?? '');
    $known=[
        'learning.lesson_completed'=>'تکمیل درس',
        'learning.quiz_passed'=>'قبولی در آزمون',
        'learning.course_completed'=>'تکمیل دوره',
        'challenge.passed'=>'پاس‌کردن چالش',
        'dataset.imported'=>'واردکردن دیتاست',
        'darycheh.completed'=>'تکمیل دریچه',
        'community.post_published'=>'انتشار در انجمن',
        'community.reply_published'=>'پاسخ در انجمن',
        'project.completed'=>'تکمیل پروژه',
        'project_completion'=>'تکمیل پروژه',
        'admin_grant'=>'اعتبار از طرف تیم نونتیکس',
    ];
    if (isset($known[$label])) return $known[$label];
    if (isset($known[$source])) return $known[$source];
    return match ($source) {
        'achievement'=>'پاداش دستاورد',
        'project'=>'تکمیل پروژه',
        'lesson'=>'تکمیل درس',
        'quiz'=>'قبولی در آزمون',
        'course'=>'تکمیل دوره',
        'challenge'=>'پاس‌کردن چالش',
        'dataset'=>'واردکردن دیتاست',
        'darycheh'=>'تکمیل دریچه',
        'community'=>'فعالیت در انجمن',
        'admin'=>'اعتبار از طرف تیم نونتیکس',
        'backfill'=>'تجربهٔ پیشین',
        default=>'فعالیت یادگیری',
    };
}

function gamification_nexa_amount(int $amount): string {
    return ($amount>0 ? '+' : '−').gamification_number(abs($amount));
}

function gamification_iso_time(string $utc): string {
    return str_replace(' ','T',$utc).'Z';
}

/* One stage of the vertical medal progression path. The state comes from the
   rank order the backend reports: a rank below the current one was passed
   (earned), the current one is the learner's rank, and every higher rank is
   still locked. A learner with no rank has no earned stage at all and never
   sees a default Copper. Locked stages render a metallic chain-lock, never the
   full-colour medal. */
function gamification_medal_stage(array $rank,string $state): string {
    $key=(string)$rank['key'];
    $order=(int)$rank['order'];
    $title=(string)$rank['title'];
    $titleEn=(string)($rank['title_en'] ?? '');
    $html='<li class="gmp__stage is-'.$state.'" data-gmp-stage="'.h($key).'" data-state="'.$state.'"'.($state==='current'?' aria-current="true"':'').'>';
    $html.='<div class="gmp__medal">';
    if ($state==='locked') {
        $html.='<div class="gmp__art gmp__art--lock" aria-hidden="true"><span class="gmp__chain">'.panel_icon('chain',36).'</span><span class="gmp__lock">'.panel_icon('lock',22).'</span></div>';
    } else {
        $art=gamification_artwork_url(GAMIFICATION_MEDAL_ARTWORK[$key] ?? '');
        $html.='<div class="gmp__art">'.($art!==null
            ? '<img src="'.h($art).'" alt="'.h('مدال '.$title).'" width="150" height="150" loading="lazy" decoding="async">'
            : panel_icon('award',42)).'</div>';
    }
    $html.='<span class="gmp__connector" aria-hidden="true"></span></div>';
    $html.='<div class="gmp__copy"><div class="gmp__top"><span class="gmp__order" aria-label="'.h('مرحلهٔ '.fa($order)).'">'.fa($order).'</span>';
    $html.='<div class="gmp__titles"><h3 class="gmp__name">'.h($title).'</h3>'.($titleEn!==''?'<span class="gmp__en" lang="en" dir="ltr">'.h($titleEn).'</span>':'').'</div></div>';
    $html.='<span class="gmp__status">';
    if ($state==='earned') $html.=panel_icon('tick',16).'<span>کسب‌شده</span>';
    elseif ($state==='current') $html.=panel_icon('spark',16).'<span>رتبهٔ فعلی تو</span>';
    else $html.=panel_icon('lock',16).'<span>در انتظار کسب</span>';
    $html.='</span></div></li>';
    return $html;
}

/* The realm page — «قلمرو من». XP/level, the global medal and its vertical
   progression path, the earned specialist badges and the NEXA balance summary,
   each read from its own module (learner_progress_summary, medal_read,
   badge_list, nexa_read). Achievements are a separate system with their own
   page and are not displayed here. */
function gamification_overview_page(int $userId): void {
    $summary=learner_progress_summary($userId);
    $level=$summary['level'];
    $xpRecent=xp_history($userId,1,5);
    $badges=gamification_specialist_badges($userId);
    $medal=gamification_medal_view($userId);
    $nexa=nexa_read($userId,1,3);
    $nexaArtwork=gamification_artwork_url(GAMIFICATION_NEXA_ARTWORK);
    $userName=gamification_user_name($userId);
    $earnedBadges=array_values(array_filter($badges['items'],static fn(array $badge): bool=>$badge['earned']));
    $currentRank=$medal['earned'] && $medal['rank']!==null ? $medal['rank'] : null;
    $currentOrder=$currentRank!==null ? (int)$currentRank['order'] : 0;
    $balance=(int)$nexa['balance'];
    $levelHint=$level['next']===null ? 'بالاترین سطح' : gamification_number((int)$summary['remaining_xp']).' XP تا سطح '.fa((int)$level['level']+1);
    $nexaIcon=$nexaArtwork!==null ? '<img class="gmv-fact__coin" src="'.h($nexaArtwork).'" alt="" width="24" height="24" loading="lazy" decoding="async">' : panel_icon('card',20);

    panel_head('قلمرو من','قلمرو مهارت تو در نونتیکس: سطح، مدال مهارت، نشان‌های تخصصی و کیف پول NEXA؛ همه از داده‌های واقعی ثبت‌شده.','panel-heading--gm');
    echo '<div class="gmv gmv--realm" data-gmv-page>';
    gamification_switch('overview');

    // Hero — one dark, dimensional surface: the learner's name, level, XP and
    // progress, the medal, the badge count and the NEXA balance.
    echo '<section class="gmv-hero" data-gmv-hero aria-labelledby="gmv-hero-title">';
    echo '<div class="gmv-hero__scene" aria-hidden="true"><canvas class="gmv-hero__canvas" data-three-scene></canvas><span class="gmv-hero__glow"></span></div>';
    echo '<div class="gmv-hero__copy"><span class="gmv-hero__eyebrow"><span class="gmv-hero__dot" aria-hidden="true"></span>قلمرو من</span>'
        .'<h1 class="gmv-hero__title" id="gmv-hero-title">'.h($userName).'</h1>'
        .'<p class="gmv-hero__lead">این قلمرو، هویت مهارتی توست: سطحی که با تجربهٔ واقعی بالا رفته، نشان‌هایی که کسب کرده‌ای، رتبه‌ای که برای کل مهارتت ثبت شده و دارایی NEXA تو.</p></div>';
    echo '<div class="gmv-hero__compose">';
    echo '<div class="gmv-hero__level"><span class="gmv-hero__level-label">سطح فعلی</span><div class="gmv-hero__level-row"><strong class="gmv-hero__level-num">'.fa((int)$level['level']).'</strong><span class="gmv-hero__xp">'.gamification_number((int)$summary['xp']).' <small lang="en" dir="ltr">XP</small></span></div>';
    if ($level['next']===null) {
        echo '<p class="gmv-hero__next">به بالاترین سطح رسیده‌ای.</p>';
    } else {
        echo '<p class="gmv-hero__next">'.gamification_number((int)$summary['remaining_xp']).' XP تا سطح '.fa((int)$level['level']+1).'</p>'
            .'<div class="pn-bar" role="progressbar" aria-label="پیشرفت تا سطح بعدی" aria-valuemin="0" aria-valuemax="100" aria-valuenow="'.(int)$level['progress'].'"><span data-gm-bar data-value="'.(int)$level['progress'].'"></span></div>';
    }
    echo '</div>';
    echo '<dl class="gmv-hero__facts">';
    echo '<div class="gmv-fact"><dt>مدال مهارت</dt><dd>';
    if ($currentRank!==null) {
        if (($currentRank['artwork'] ?? null)!==null) echo '<img class="gmv-fact__art" src="'.h((string)$currentRank['artwork']).'" alt="" width="44" height="44" loading="lazy" decoding="async">';
        echo '<span><strong>'.h((string)$currentRank['title']).'</strong><small lang="en" dir="ltr">'.h((string)($currentRank['title_en'] ?? '')).'</small></span>';
    } else {
        echo '<span><strong>بدون رتبه</strong><small>هنوز ثبت نشده</small></span>';
    }
    echo '</dd></div>';
    echo '<div class="gmv-fact"><dt>نشان‌های تخصصی</dt><dd><span><strong>'.fa($badges['earned']).' از '.fa($badges['total']).'</strong><small>'.($badges['earned']>0?'نشان کسب‌شده':'هنوز کسب نشده').'</small></span></dd></div>';
    echo '<div class="gmv-fact gmv-fact--nexa"><dt>کیف پول NEXA</dt><dd><span class="gmv-fact__coins">'.$nexaIcon.'<span><strong>'.gamification_number($balance).'</strong><small lang="en" dir="ltr">NEXA</small></span></span></dd></div>';
    echo '</dl></div></section>';

    // مسیر رشد در یک نگاه — a connected five-node summary, not a second wallet
    // or a second medal path.
    echo '<section class="gmr" data-gmv-reveal aria-labelledby="gmr-title">';
    echo '<header class="gmr__head"><h2 id="gmr-title">مسیر رشد در یک نگاه</h2><p>جای فعلی تو روی مسیر: سطح، پیشرفت تجربه، رتبهٔ مهارت، نشان‌ها و دارایی NEXA.</p></header>';
    echo '<ol class="gmr__rail">';
    echo '<li class="gmr__node"><span class="gmr__icon" aria-hidden="true">'.panel_icon('trophy',22).'</span><span class="gmr__label">سطح فعلی</span><strong class="gmr__value">'.fa((int)$level['level']).'</strong><span class="gmr__hint">'.gamification_number((int)$summary['xp']).' XP</span></li>';
    echo '<li class="gmr__node"><span class="gmr__icon" aria-hidden="true">'.panel_icon('spark',22).'</span><span class="gmr__label">پیشرفت تا سطح بعد</span><strong class="gmr__value">'.fa((int)$level['progress']).'٪</strong><span class="gmr__hint">'.h($levelHint).'</span></li>';
    echo '<li class="gmr__node"><span class="gmr__icon" aria-hidden="true">'.panel_icon('award',22).'</span><span class="gmr__label">رتبهٔ مهارت</span><strong class="gmr__value">'.h($currentRank!==null ? (string)$currentRank['title'] : 'بدون رتبه').'</strong><span class="gmr__hint">'.h($currentRank!==null ? ((string)($currentRank['title_en'] ?? '') ?: 'رتبهٔ فعال') : 'هنوز ثبت نشده').'</span></li>';
    echo '<li class="gmr__node"><span class="gmr__icon" aria-hidden="true">'.panel_icon('badge',22).'</span><span class="gmr__label">نشان‌های تخصصی</span><strong class="gmr__value">'.fa($badges['earned']).' از '.fa($badges['total']).'</strong><span class="gmr__hint">'.($badges['earned']>0 ? 'نشان کسب‌شده' : 'هنوز نشان کسب نشده').'</span></li>';
    echo '<li class="gmr__node gmr__node--nexa"><span class="gmr__icon" aria-hidden="true">'.($nexaArtwork!==null ? '<img class="gmr__coin" src="'.h($nexaArtwork).'" alt="" width="26" height="26" loading="lazy" decoding="async">' : panel_icon('card',22)).'</span><span class="gmr__label">موجودی NEXA</span><strong class="gmr__value">'.gamification_number($balance).'</strong><a class="gmr__link" href="'.h(url('dashboard/gamification/nexa')).'">کیف پول NEXA <span aria-hidden="true">←</span></a></li>';
    echo '</ol></section>';

    echo '<div class="gmv-grid">';

    // XP and level detail.
    echo '<article class="gmv-card gmv-card--xp" data-gmv-reveal aria-labelledby="gmv-xp-title">';
    echo '<header class="gmv-card__head"><span class="gmv-card__icon" aria-hidden="true">'.panel_icon('spark',22).'</span><div><h2 id="gmv-xp-title">سطح و تجربه</h2><p>XP از دفتر تراکنش‌های واقعی خوانده می‌شود و سطح با منحنی رسمی پلتفرم محاسبه شده است.</p></div></header>';
    echo '<div class="gmv-bigs"><div class="gmv-big"><span>سطح فعلی</span><strong>'.fa((int)$level['level']).'</strong></div><div class="gmv-big"><span>مجموع XP</span><strong>'.gamification_number((int)$summary['xp']).'</strong></div></div>';
    if ($level['next']===null) {
        echo '<p class="gmv-empty-line">به بالاترین سطح رسیده‌ای.</p>';
    } else {
        echo '<div class="gmv-progress"><div class="gmv-progress__top"><strong>پیشرفت تا سطح '.fa((int)$level['level']+1).'</strong><span>'.gamification_number((int)$summary['remaining_xp']).' XP باقی مانده</span></div>'
            .'<div class="pn-bar" role="progressbar" aria-label="پیشرفت تا سطح بعدی" aria-valuemin="0" aria-valuemax="100" aria-valuenow="'.(int)$level['progress'].'"><span data-gm-bar data-value="'.(int)$level['progress'].'"></span></div>'
            .'<p>'.fa((int)$level['progress']).'٪ از مسیر طی شده؛ سطح '.fa((int)$level['level']+1).' از '.gamification_number((int)$level['next']).' XP آغاز می‌شود.</p></div>';
    }
    echo '<div class="gmv-activity"><h3>آخرین فعالیت‌های XP</h3>';
    if (!$xpRecent['items']) {
        echo '<p class="gmv-empty-line">هنوز XP ثبت نشده است. با تکمیل درس‌ها، پروژه‌ها و چالش‌ها اولین تجربه‌هایت را بساز.</p>';
    } else {
        echo '<ul class="gmv-list">';
        foreach ($xpRecent['items'] as $entry) {
            $amount=(int)$entry['amount'];
            echo '<li class="gmv-list__item"><span class="gmv-list__icon is-plus" aria-hidden="true">'.panel_icon('spark',16).'</span><span class="gmv-list__body"><strong>'.h(gamification_xp_label($entry)).'</strong><time datetime="'.h(gamification_iso_time((string)$entry['created_at'])).'">'.h(gamification_ago((string)$entry['created_at'])).'</time></span><span class="gmv-list__amount is-plus">'.gamification_nexa_amount($amount).' <small lang="en" dir="ltr">XP</small></span></li>';
        }
        echo '</ul>';
    }
    echo '</div><footer class="gmv-card__foot"><a class="gmv-link" href="'.h(url('dashboard/gamification/progress')).'">گزارش کامل پیشرفت <span aria-hidden="true">←</span></a></footer></article>';

    // NEXA balance summary with the way to the independent wallet page.
    echo '<article class="gmv-card gmv-card--nexa" data-gmv-reveal aria-labelledby="gmv-nexa-title">';
    $nexaHeadIcon=$nexaArtwork!==null ? '<img class="gmv-card__coin" src="'.h($nexaArtwork).'" alt="" width="24" height="24" loading="lazy" decoding="async">' : panel_icon('card',22);
    echo '<header class="gmv-card__head"><span class="gmv-card__icon is-gold" aria-hidden="true">'.$nexaHeadIcon.'</span><div><h2 id="gmv-nexa-title">کیف پول NEXA</h2><p>واحد پول مجازی نونتیکس؛ موجودی از جمع دفتر تراکنش‌ها به دست می‌آید و جدا از XP و مدال است.</p></div></header>';
    echo '<div class="gmv-wallet"><div class="gmv-wallet__balance">';
    if ($nexaArtwork!==null) echo '<img class="gmv-wallet__coin" src="'.h($nexaArtwork).'" alt="سکهٔ NEXA" width="64" height="64" loading="lazy" decoding="async">';
    echo '<div><span class="gmv-wallet__label">موجودی فعلی</span><strong class="gmv-wallet__amount">'.gamification_number($balance).'</strong><span class="gmv-wallet__unit" lang="en" dir="ltr">NEXA</span></div></div>';
    echo '<dl class="gmv-wallet__facts"><div><dt>مجموع دریافتی</dt><dd>'.gamification_number((int)$nexa['earned_total']).'</dd></div><div><dt>مجموع مصرف‌شده</dt><dd>'.gamification_number((int)$nexa['spent_total']).'</dd></div></dl></div>';
    if ($nexa['transactions']) {
        echo '<ul class="gmv-list">';
        foreach ($nexa['transactions'] as $entry) {
            $amount=(int)$entry['amount'];
            $isPlus=$amount>=0;
            echo '<li class="gmv-list__item"><span class="gmv-list__icon '.($isPlus?'is-plus':'is-minus').'" aria-hidden="true">'.panel_icon($isPlus?'plus':'chevron',16).'</span><span class="gmv-list__body"><strong>'.h((string)($entry['category_label'] ?? 'تراکنش NEXA')).'</strong><span>'.h((string)$entry['reason']).'</span></span><span class="gmv-list__amount '.($isPlus?'is-plus':'is-minus').'">'.gamification_nexa_amount($amount).' <small lang="en" dir="ltr">NEXA</small></span></li>';
        }
        echo '</ul>';
    } else {
        echo '<p class="gmv-empty-line">هنوز تراکنشی در کیف پول NEXA ثبت نشده است.</p>';
    }
    echo '<footer class="gmv-card__foot"><a class="gmv-link" href="'.h(url('dashboard/gamification/nexa')).'">رفتن به کیف پول NEXA <span aria-hidden="true">←</span></a></footer></article>';

    echo '</div>';

    // Medal progression path — a large vertical path with seven connected stages.
    echo '<section class="gmp" data-gmv-reveal aria-labelledby="gmp-title">';
    echo '<header class="gmp__head"><span class="gmp__eyebrow">'.panel_icon('award',18).'مدال مهارت</span><h2 id="gmp-title">مسیر رتبهٔ مهارت</h2><p>هفت مرحله از کارآموز تا استثنایی. رتبه‌ای که فعلاً داری با تصویر رنگی و برجسته مشخص است و مراحل بالاتر تا زمان کسب، با قفل زنجیری بسته می‌مانند.</p></header>';
    if ($currentRank!==null) {
        $progress=is_array($medal['progress'] ?? null) ? $medal['progress'] : [];
        $nextRank=is_array($progress['next'] ?? null) ? $progress['next'] : null;
        $skill=$medal['skill'];
        if ($progress===[]) {
            echo '<div class="gmp__current" data-gmp-current="'.h((string)$currentRank['key']).'">';
            if (($currentRank['artwork'] ?? null)!==null) echo '<img class="gmp__current-art" src="'.h((string)$currentRank['artwork']).'" alt="'.h('مدال '.$currentRank['title']).'" width="72" height="72" loading="lazy" decoding="async">';
            echo '<div class="gmp__current-copy"><span class="gmp__status-label">رتبهٔ فعلی تو</span><strong class="gmp__current-title">'.h((string)$currentRank['title']).'</strong>'.((string)($currentRank['title_en'] ?? '')!==''?'<span class="gmp__current-en" lang="en" dir="ltr">'.h((string)$currentRank['title_en']).'</span>':'').'</div></div>';
            echo '<p class="gmp__independence" data-gmp-inactive="1">ارزیابی خودکار امتیاز مهارت در حال حاضر فعال نیست؛ رتبهٔ ثبت‌شدهٔ تو محفوظ است.</p>';
        } else {
            echo '<div class="gmp__status" data-gmp-summary>';
            echo '<div class="gmp__status-head">';
            echo '<div class="gmp__current" data-gmp-current="'.h((string)$currentRank['key']).'">';
            if (($currentRank['artwork'] ?? null)!==null) echo '<img class="gmp__current-art" src="'.h((string)$currentRank['artwork']).'" alt="'.h('مدال '.$currentRank['title']).'" width="72" height="72" loading="lazy" decoding="async">';
            echo '<div class="gmp__current-copy"><span class="gmp__status-label">رتبهٔ فعلی تو</span><strong class="gmp__current-title">'.h((string)$currentRank['title']).'</strong>'.((string)($currentRank['title_en'] ?? '')!==''?'<span class="gmp__current-en" lang="en" dir="ltr">'.h((string)$currentRank['title_en']).'</span>':'').'</div></div>';
            echo '<div class="gmp__score"><span class="gmp__status-label">امتیاز مهارت</span><strong class="gmp__score-num" data-gmp-score="'.h(number_format((float)$medal['score'],1,'.','')).'">'.gamification_score((float)$medal['score']).'</strong><small>از ۱۰۰</small></div>';
            echo '</div>';
            echo '<p class="gmp__explain">رتبه مهارتی شما بر اساس کیفیت پروژه‌ها، نتایج ارزیابی‌های فنی و عملکرد شما در چالش‌ها به‌صورت خودکار تعیین می‌شود.</p>';
            if ((int)$skill['evidence_count']===0) {
                echo '<p class="gmp__awaiting" data-gmp-awaiting="1">هنوز شواهد تأییدشده‌ای ثبت نشده است؛ با تکمیل پروژه، قبولی در آزمون یا تکمیل مستقل چالش‌های دریچه، امتیاز مهارت محاسبه می‌شود.</p>';
            }
            if ($nextRank!==null) {
                $percent=max(0,min(100,(int)($progress['percent'] ?? 0)));
                $required=is_array($progress['required'] ?? null) ? $progress['required'] : [];
                $counts=is_array($progress['counts'] ?? null) ? $progress['counts'] : [];
                echo '<div class="gmp__next" data-gmp-next="'.h((string)$nextRank['key']).'">';
                echo '<div class="gmp__next-top"><strong>پیشرفت تا رتبهٔ '.h((string)$nextRank['title']).'</strong><span>'.gamification_score((float)($progress['remaining'] ?? 0)).' امتیاز باقی مانده</span></div>';
                echo '<div class="pn-bar" role="progressbar" aria-label="پیشرفت تا رتبهٔ بعدی" aria-valuemin="0" aria-valuemax="100" aria-valuenow="'.$percent.'"><span data-gm-bar data-value="'.$percent.'"></span></div>';
                echo '<p class="gmp__next-hint">'.fa($percent).'٪ مسیر تا «'.h((string)$nextRank['title']).'» طی شده است.</p>';
                echo '<h3 class="gmp__reqs-title">پیش‌نیازهای رتبهٔ '.h((string)$nextRank['title']).'</h3>';
                echo '<ul class="gmp__reqs">';
                $reqLabels=['project'=>'پروژه‌های تأییدشده','assessment'=>'ارزیابی‌های فنی','challenge'=>'چالش‌های مستقل دریچه'];
                foreach ($reqLabels as $category=>$label) {
                    $have=(int)($counts[$category] ?? 0);
                    $need=(int)($required[$category] ?? 0);
                    $met=$have>=$need;
                    echo '<li class="gmp__req'.($met?' is-met':'').'" data-gmp-req="'.$category.'"><span>'.h($label).'</span><strong>'.fa($have).' از '.fa($need).($met?'<span class="gmp__req-mark" aria-hidden="true">'.panel_icon('tick',14).'</span>':'').'</strong></li>';
                }
                $scoreMet=(bool)($progress['score_met'] ?? false);
                echo '<li class="gmp__req'.($scoreMet?' is-met':'').'" data-gmp-req="score"><span>حداقل امتیاز مهارت</span><strong>'.gamification_score((float)($nextRank['min_score'] ?? 0)).($scoreMet?'<span class="gmp__req-mark" aria-hidden="true">'.panel_icon('tick',14).'</span>':'').'</strong></li>';
                echo '</ul></div>';
            } else {
                echo '<p class="gmp__top" data-gmp-top="1">به بالاترین رتبهٔ مهارت رسیده‌ای.</p>';
            }
            echo '<p class="gmp__independence">XP، کیف پول NEXA و نشان‌های تخصصی در محاسبهٔ رتبهٔ مهارت نقشی ندارند؛ این رتبه فقط از شواهد تأییدشدهٔ مهارتی محاسبه می‌شود.</p>';
            echo '</div>';
        }
    } else {
        echo '<div class="gmp__empty" role="status"><span class="gmp__empty-mark" aria-hidden="true">'.panel_icon('award',28).'</span><div><strong>رتبهٔ مهارتی هنوز برای این حساب ثبت نشده است</strong><p>رتبهٔ آغازین کارآموز هنگام ثبت‌نام و برای حساب‌های قدیمی ثبت می‌شود. ارزیابی خودکار امتیاز مهارت در حال حاضر فعال نیست.</p></div></div>';
    }
    echo '<ol class="gmp__path" aria-label="مراحل مسیر مدال مهارت">';
    foreach ($medal['ranks'] as $rank) {
        $order=(int)$rank['order'];
        if ($currentOrder>0 && $order===$currentOrder) $state='current';
        elseif ($currentOrder>0 && $order<$currentOrder) $state='earned';
        else $state='locked';
        echo gamification_medal_stage($rank,$state);
    }
    echo '</ol>';
    if ($medal['history']) {
        echo '<div class="gmp__history"><h3>تاریخچهٔ رتبه‌ها</h3><ul class="gmv-list">';
        foreach ($medal['history'] as $entry) {
            $from=(string)($entry['previous_title'] ?? '');
            $change=$from!=='' ? 'از '.$from.' به '.(string)$entry['new_title'] : (string)$entry['new_title'];
            echo '<li class="gmv-list__item">';
            if (($entry['artwork'] ?? null)!==null) echo '<img class="gmv-list__thumb" src="'.h((string)$entry['artwork']).'" alt="" width="34" height="34" loading="lazy" decoding="async">';
            else echo '<span class="gmv-list__icon is-gold" aria-hidden="true">'.panel_icon('award',16).'</span>';
            echo '<span class="gmv-list__body"><strong>'.h($change).'</strong><time datetime="'.h(gamification_iso_time((string)$entry['created_at'])).'">'.h(jdate((string)$entry['created_at'])).'</time>';
            if (isset($entry['new_score']) && $entry['new_score']!==null) {
                echo '<span class="gmp__history-score">امتیاز مهارت هنگام این تغییر: '.gamification_score((float)$entry['new_score']).'</span>';
            }
            echo '</span></li>';
        }
        echo '</ul></div>';
    }
    echo '</section>';

    // Specialist badges — earned only, original artwork, no tiers.
    echo '<section class="gmv-card gmv-card--badges" data-gmv-reveal aria-labelledby="gmv-badges-title">';
    echo '<header class="gmv-card__head"><span class="gmv-card__icon" aria-hidden="true">'.panel_icon('badge',22).'</span><div><h2 id="gmv-badges-title">نشان‌های تخصصی من</h2><p>هر نشان یک هویت تخصصی مستقل است. فقط نشان‌هایی که کسب کرده‌ای با تصویر اصلی خود نمایش داده می‌شوند.</p></div></header>';
    echo '<p class="gmv-counter"><strong>'.fa($badges['earned']).'</strong> از '.fa($badges['total']).' نشان تخصصی کسب کرده‌ای</p>';
    if (!$earnedBadges) {
        echo '<div class="gmv-empty"><span class="gmv-empty__mark" aria-hidden="true">'.panel_icon('badge',26).'</span><strong>هنوز نشان تخصصی به دست نیاورده‌ای</strong><p>نشان‌ها بر اساس فعالیت واقعی و تأییدشده در پلتفرم اعطا می‌شوند و پس از کسب، تصویر اصلی‌شان اینجا نمایش داده می‌شود.</p></div>';
    } else {
        echo '<ul class="gmv-badges">';
        foreach ($earnedBadges as $badge) {
            echo '<li class="gmv-badge" data-gmv-reveal>';
            if (($badge['artwork'] ?? null)!==null) echo '<div class="gmv-badge__art"><img src="'.h((string)$badge['artwork']).'" alt="'.h('نشان '.$badge['title']).'" width="132" height="132" loading="lazy" decoding="async"></div>';
            echo '<div class="gmv-badge__copy"><strong class="gmv-badge__title">'.h($badge['title']).'</strong>';
            if ($badge['title_en']!=='') echo '<span class="gmv-badge__en" lang="en" dir="ltr">'.h($badge['title_en']).'</span>';
            if ($badge['description']!=='') echo '<p>'.h($badge['description']).'</p>';
            if ($badge['awarded_at']!==null) echo '<time class="gmv-badge__date" datetime="'.h(gamification_iso_time($badge['awarded_at'])).'">کسب‌شده در '.h(jdate($badge['awarded_at'])).'</time>';
            echo '</div></li>';
        }
        echo '</ul>';
    }
    echo '</section>';

    echo '</div>';
}
