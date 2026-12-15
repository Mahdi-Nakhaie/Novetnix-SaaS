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
        default=>'bell',
    };
}

// ------------------------------------------------------------- the page

/* The two destinations share one header: a compact title and the switch between
   the achievement list and the progress report. Each page renders only its own
   content underneath. */
function gamification_switch(string $active): void {
    $tabs=[
        ['overview','dashboard/gamification','grid','نمای کلی'],
        ['achievements','dashboard/gamification/achievements','award','دستاوردها'],
        ['progress','dashboard/gamification/progress','chart','پیشرفت من'],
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

/* The global medal view: the current rank with its artwork, the seven ranks in
   approved order, and the permanent history. Artwork is attached only to ranks
   the learner has actually held; a learner with no rank keeps `rank` null and
   never receives a default Copper. */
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

function gamification_nexa_kind_label(string $kind): string {
    return match ($kind) {
        'earn'=>'کسب‌شده',
        'spend'=>'خرج‌شده',
        default=>'اصلاح موجودی',
    };
}

function gamification_nexa_amount(int $amount): string {
    return ($amount>0 ? '+' : '−').gamification_number(abs($amount));
}

function gamification_iso_time(string $utc): string {
    return str_replace(' ','T',$utc).'Z';
}

/* The central gamification page. Five independent systems in five clear
   sections, and every figure arrives here already calculated by its own
   module: XP/level from learner_progress_summary(), achievements from
   gamification.php, badges from badge_list(), the medal from medal_read() and
   NEXA from nexa_read(). Nothing on this page computes a balance, a level or
   an award. */
function gamification_overview_page(int $userId): void {
    $summary=learner_progress_summary($userId);
    $level=$summary['level'];
    $report=learner_progress_report($userId);
    $achievements=(int)$report['stats']['achievements'];
    $achievementsTotal=(int)$summary['achievements_total'];
    $claimable=count(learner_claimable_achievements($userId));
    $xpRecent=xp_history($userId,1,5);
    $badges=gamification_specialist_badges($userId);
    $medal=gamification_medal_view($userId);
    $nexa=nexa_read($userId,1,5);
    $nexaArtwork=gamification_artwork_url(GAMIFICATION_NEXA_ARTWORK);

    panel_head('سفر یادگیری من','سطح، تجربه، نشان‌ها، رتبهٔ مهارت و کیف پول NEXA؛ همه از داده‌های واقعی و ثبت‌شده در نونتیکس.','panel-heading--gm');
    echo '<div class="gmv" data-gmv-page>';
    gamification_switch('overview');

    // Hero — the one dark, dimensional surface on the page, like the home page.
    $medalTitle=$medal['earned'] && $medal['rank']!==null ? (string)$medal['rank']['title'] : 'بدون رتبه';
    $medalHint=$medal['earned'] && $medal['rank']!==null ? ((string)($medal['rank']['title_en'] ?? '') ?: 'رتبهٔ فعال') : 'هنوز رتبه‌ای ثبت نشده';
    $levelHint=$level['next']===null ? 'بالاترین سطح' : gamification_number((int)$summary['remaining_xp']).' XP تا سطح '.fa((int)$level['level']+1);
    $coinMarkup=$nexaArtwork!==null ? '<img class="gmv-stat__coin" src="'.h($nexaArtwork).'" alt="" width="26" height="26" loading="lazy" decoding="async">' : panel_icon('card',20);
    echo '<section class="gmv-hero" data-gmv-hero aria-labelledby="gmv-hero-title">';
    echo '<div class="gmv-hero__scene" aria-hidden="true"><canvas class="gmv-hero__canvas" data-three-scene></canvas><span class="gmv-hero__glow"></span></div>';
    echo '<div class="gmv-hero__copy"><span class="gmv-hero__eyebrow"><span class="gmv-hero__dot" aria-hidden="true"></span>گیمیفیکیشن نونتیکس</span>'
        .'<h1 class="gmv-hero__title" id="gmv-hero-title">مسیر پیشرفت تو،<br><em>در یک نگاه</em></h1>'
        .'<p class="gmv-hero__lead">هر عدد این صفحه از فعالیت واقعی تو در پلتفرم ساخته شده است: تجربه و سطح، دستاوردهای قابل دریافت، نشان‌های تخصصی، رتبهٔ مهارت و موجودی کیف پول NEXA.</p></div>';
    echo '<dl class="gmv-hero__stats">';
    echo '<div class="gmv-stat" data-gmv-reveal><dt><span class="gmv-stat__icon" aria-hidden="true">'.panel_icon('trophy',20).'</span>سطح فعلی</dt><dd>'.fa((int)$level['level']).'<span class="gmv-stat__hint">'.h($levelHint).'</span></dd></div>';
    echo '<div class="gmv-stat" data-gmv-reveal><dt><span class="gmv-stat__icon" aria-hidden="true">'.panel_icon('spark',20).'</span>تجربه (XP)</dt><dd>'.gamification_number((int)$summary['xp']).'<span class="gmv-stat__hint">از دفتر تراکنش‌ها</span></dd></div>';
    echo '<div class="gmv-stat" data-gmv-reveal><dt><span class="gmv-stat__icon" aria-hidden="true">'.panel_icon('badge',20).'</span>نشان تخصصی</dt><dd>'.fa($badges['earned']).' از '.fa($badges['total']).'<span class="gmv-stat__hint">فقط نشان‌های کسب‌شده</span></dd></div>';
    echo '<div class="gmv-stat" data-gmv-reveal><dt><span class="gmv-stat__icon" aria-hidden="true">'.panel_icon('award',20).'</span>رتبهٔ مهارت</dt><dd>'.h($medalTitle).'<span class="gmv-stat__hint">'.h($medalHint).'</span></dd></div>';
    echo '<div class="gmv-stat gmv-stat--nexa" data-gmv-reveal><dt><span class="gmv-stat__icon" aria-hidden="true">'.$coinMarkup.'</span>موجودی NEXA</dt><dd>'.gamification_number((int)$nexa['balance']).'<span class="gmv-stat__hint">واحد NEXA</span></dd></div>';
    echo '</dl></section>';

    echo '<div class="gmv-grid">';

    // 1 — XP and level.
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

    // 2 — Global skill medal.
    echo '<article class="gmv-card gmv-card--medal" data-gmv-reveal aria-labelledby="gmv-medal-title">';
    echo '<header class="gmv-card__head"><span class="gmv-card__icon is-gold" aria-hidden="true">'.panel_icon('award',22).'</span><div><h2 id="gmv-medal-title">رتبهٔ مهارت (مدال)</h2><p>یک مدال واحد برای کل مهارت فنی تو؛ رتبه‌ها مستقل از نشان‌های تخصصی هستند.</p></div></header>';
    if ($medal['earned'] && $medal['rank']!==null) {
        $rank=$medal['rank'];
        echo '<div class="gmv-medal">';
        if (($rank['artwork'] ?? null)!==null) echo '<div class="gmv-medal__art"><img src="'.h((string)$rank['artwork']).'" alt="'.h('مدال '.$rank['title']).'" width="160" height="160" loading="lazy" decoding="async"></div>';
        echo '<div class="gmv-medal__copy"><span class="gmv-pill is-gold">رتبهٔ فعال</span><h3>'.h((string)$rank['title']).'</h3>';
        if ((string)($rank['title_en'] ?? '')!=='') echo '<span class="gmv-medal__en" lang="en" dir="ltr">'.h((string)$rank['title_en']).'</span>';
        echo '<p>ثبت‌شده در '.h(jdate((string)$rank['assigned_at'])).'</p></div></div>';
    } else {
        echo '<div class="gmv-empty gmv-empty--medal"><span class="gmv-empty__mark" aria-hidden="true">'.panel_icon('award',26).'</span><strong>هنوز رتبه‌ای برای تو ثبت نشده است</strong><p>مدال مهارت پس از ارزیابی توسط تیم نونتیکس ثبت می‌شود. تا آن زمان مدالی نمایش داده نمی‌شود و رتبه‌ای به‌صورت پیش‌فرض در نظر گرفته نمی‌شود.</p></div>';
    }
    $currentKey=$medal['earned'] && $medal['rank']!==null ? (string)$medal['rank']['key'] : null;
    echo '<ol class="gmv-ladder" aria-label="رتبه‌های مدال مهارت به ترتیب">';
    foreach ($medal['ranks'] as $rank) {
        $isCurrent=$currentKey!==null && (string)$rank['key']===$currentKey;
        echo '<li class="gmv-ladder__item'.($isCurrent?' is-current':'').'"'.($isCurrent?' aria-current="true"':'').'><span class="gmv-ladder__order">'.fa((int)$rank['order']).'</span><span class="gmv-ladder__name">'.h((string)$rank['title']).'</span>'.((string)($rank['title_en'] ?? '')!==''?'<span class="gmv-ladder__en" lang="en" dir="ltr">'.h((string)$rank['title_en']).'</span>':'').'</li>';
    }
    echo '</ol>';
    if ($medal['history']) {
        echo '<div class="gmv-activity"><h3>تاریخچهٔ رتبه‌ها</h3><ul class="gmv-list">';
        foreach ($medal['history'] as $entry) {
            $from=(string)($entry['previous_title'] ?? '');
            $change=$from!=='' ? 'از '.$from.' به '.(string)$entry['new_title'] : (string)$entry['new_title'];
            echo '<li class="gmv-list__item">';
            if (($entry['artwork'] ?? null)!==null) echo '<img class="gmv-list__thumb" src="'.h((string)$entry['artwork']).'" alt="" width="34" height="34" loading="lazy" decoding="async">';
            else echo '<span class="gmv-list__icon is-gold" aria-hidden="true">'.panel_icon('award',16).'</span>';
            echo '<span class="gmv-list__body"><strong>'.h($change).'</strong><time datetime="'.h(gamification_iso_time((string)$entry['created_at'])).'">'.h(jdate((string)$entry['created_at'])).'</time></span></li>';
        }
        echo '</ul></div>';
    }
    echo '</article>';

    // 3 — Specialist badges: earned-only artwork, no tiers.
    echo '<article class="gmv-card gmv-card--badges" data-gmv-reveal aria-labelledby="gmv-badges-title">';
    echo '<header class="gmv-card__head"><span class="gmv-card__icon" aria-hidden="true">'.panel_icon('badge',22).'</span><div><h2 id="gmv-badges-title">نشان‌های تخصصی</h2><p>هر نشان یک هویت تخصصی مستقل است. فقط نشان‌هایی که کسب کرده‌ای با تصویر اصلی خود نمایش داده می‌شوند.</p></div></header>';
    echo '<p class="gmv-counter"><strong>'.fa($badges['earned']).'</strong> از '.fa($badges['total']).' نشان تخصصی کسب شده است</p>';
    $earnedBadges=array_values(array_filter($badges['items'],static fn(array $badge): bool=>$badge['earned']));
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
    echo '</article>';

    // 4 — NEXA wallet: authoritative balance and recent ledger movements.
    echo '<article class="gmv-card gmv-card--nexa" data-gmv-reveal aria-labelledby="gmv-nexa-title">';
    $nexaHeadIcon=$nexaArtwork!==null ? '<img class="gmv-card__coin" src="'.h($nexaArtwork).'" alt="" width="24" height="24" loading="lazy" decoding="async">' : panel_icon('card',22);
    echo '<header class="gmv-card__head"><span class="gmv-card__icon is-gold" aria-hidden="true">'.$nexaHeadIcon.'</span><div><h2 id="gmv-nexa-title">کیف پول NEXA</h2><p>واحد پول مجازی نونتیکس؛ موجودی از جمع دفتر تراکنش‌ها به دست می‌آید و جدا از XP و مدال است.</p></div></header>';
    echo '<div class="gmv-wallet"><div class="gmv-wallet__balance">';
    if ($nexaArtwork!==null) echo '<img class="gmv-wallet__coin" src="'.h($nexaArtwork).'" alt="سکهٔ NEXA" width="64" height="64" loading="lazy" decoding="async">';
    echo '<div><span class="gmv-wallet__label">موجودی فعلی</span><strong class="gmv-wallet__amount">'.gamification_number((int)$nexa['balance']).'</strong><span class="gmv-wallet__unit" lang="en" dir="ltr">NEXA</span></div></div>';
    echo '<dl class="gmv-wallet__facts"><div><dt>مجموع اعتبار ثبت‌شده</dt><dd>'.gamification_number((int)$nexa['earned_total']).'</dd></div><div><dt>مجموع برداشت ثبت‌شده</dt><dd>'.gamification_number((int)$nexa['spent_total']).'</dd></div></dl></div>';
    echo '<div class="gmv-activity"><h3>آخرین تراکنش‌ها</h3>';
    if (!$nexa['transactions']) {
        echo '<p class="gmv-empty-line">هنوز تراکنشی در کیف پول تو ثبت نشده است.</p>';
    } else {
        echo '<ul class="gmv-list">';
        foreach ($nexa['transactions'] as $entry) {
            $amount=(int)$entry['amount'];
            $isPlus=$amount>=0;
            echo '<li class="gmv-list__item"><span class="gmv-list__icon '.($isPlus?'is-plus':'is-minus').'" aria-hidden="true">'.panel_icon($isPlus?'plus':'chevron',16).'</span><span class="gmv-list__body"><strong>'.h(gamification_nexa_kind_label((string)$entry['kind'])).'</strong><span>'.h((string)$entry['reason']).'</span><time datetime="'.h(gamification_iso_time((string)$entry['created_at'])).'">'.h(gamification_ago((string)$entry['created_at'])).'</time></span><span class="gmv-list__amount '.($isPlus?'is-plus':'is-minus').'">'.gamification_nexa_amount($amount).' <small lang="en" dir="ltr">NEXA</small></span></li>';
        }
        echo '</ul>';
    }
    echo '</div></article>';

    // 5 — Achievements summary, with the way to claim from the achievement page.
    echo '<article class="gmv-card gmv-card--achievements" data-gmv-reveal aria-labelledby="gmv-achievements-title">';
    echo '<header class="gmv-card__head"><span class="gmv-card__icon" aria-hidden="true">'.panel_icon('trophy',22).'</span><div><h2 id="gmv-achievements-title">دستاوردها</h2><p>دستاوردها هدف‌های مبتنی بر فعالیت‌اند و پاداش هرکدام با دکمهٔ دریافت، پس از بررسی سرور، به XP تو اضافه می‌شود.</p></div></header>';
    $achPercent=$achievementsTotal>0 ? (int)round($achievements*100/$achievementsTotal) : 0;
    echo '<div class="gmv-ach"><div class="gmv-big"><span>دستاوردهای دریافت‌شده</span><strong>'.fa($achievements).' از '.fa($achievementsTotal).'</strong></div>';
    if ($claimable>0) echo '<span class="gmv-pill is-gold">'.fa($claimable).' دستاورد آمادهٔ دریافت</span>';
    echo '</div>';
    echo '<div class="pn-bar" role="progressbar" aria-label="پیشرفت دستاوردها" aria-valuemin="0" aria-valuemax="100" aria-valuenow="'.$achPercent.'"><span data-gm-bar data-value="'.$achPercent.'"></span></div>';
    $achLinkLabel=$claimable>0 ? 'رفتن به دستاوردها و دریافت پاداش‌ها' : 'دیدن همهٔ دستاوردها';
    echo '<footer class="gmv-card__foot"><a class="gmv-link" href="'.h(url('dashboard/gamification/achievements')).'">'.h($achLinkLabel).' <span aria-hidden="true">←</span></a></footer></article>';

    echo '</div></div>';
}
