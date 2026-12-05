<?php
declare(strict_types=1);

/* The gamification surface: the level/XP controls in the panel header, the
   notification panel behind the bell, and the "پیشرفت و دستاوردهای من" page.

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
        echo '<div class="gm-chart__col'.($value>0?' has-value':'').'" title="'.h((string)$point['label'].' · '.gamification_number($value)).'"><span class="gm-chart__bar" data-gm-bar data-value="'.(int)round($value/$max*100).'"></span><span class="gm-chart__value">'.gamification_number($value).'</span><small class="gm-chart__label">'.h((string)$point['label']).'</small></div>';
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
        .'<p data-gm-pop-next>'.h($popLabel).'</p><a class="pn-level__pop-link" href="'.h(url('dashboard/gamification')).'">دیدن پیشرفت و دستاوردها ←</a></div></div>';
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
            if (in_array((string)$item['kind'],['message','support','comment'],true)) echo '<button type="button" class="pn-notif__read" data-pn-notif-read aria-label="علامت‌گذاری به‌عنوان خوانده‌شده">'.panel_icon('tick',16).'</button>';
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
        'achievement'=>'award',
        default=>'bell',
    };
}

// ------------------------------------------------------------- the page

function gamification_page(int $userId): void {
    $summary=learner_progress_summary($userId);
    $cards=learner_achievements($userId);
    $report=learner_progress_report($userId);
    $level=$summary['level'];
    $stats=$report['stats'];
    $completion=$report['completion'];

    panel_head('پیشرفت و دستاوردهای من','هر قدمی که برای یادگیری برمی‌داری، تو را به مهارت‌های بزرگ‌تری نزدیک می‌کند.','panel-heading--display');
    echo '<div class="gm" data-gm-page data-gm-endpoint="'.h(url('achievements/claim')).'" data-gm-csrf="'.h(csrf()).'">';

    // The page's own jump navigation: two sections, one click apart.
    echo '<nav class="gm-jump" aria-label="بخش‌های صفحه"><a href="#gm-achievements">'.panel_icon('award',16).' دستاوردهای من <span>'.fa($summary['achievements']).' از '.fa($summary['achievements_total']).'</span></a><a href="#gm-progress">'.panel_icon('chart',16).' پیشرفت من <span>'.gamification_number($summary['xp']).' XP</span></a></nav>';

    // ------------------------------------------------------ achievements
    $counts=['all'=>count($cards),'claimable'=>0,'claimed'=>0,'in_progress'=>0,'locked'=>0];
    foreach ($cards as $card) $counts[(string)$card['status']]++;
    echo '<section class="gm-section" id="gm-achievements" aria-labelledby="gm-achievements-title">';
    echo '<header class="gm-section__head"><div><span class="pn-eyebrow">دستاوردهای من</span><h2 id="gm-achievements-title">هر نشان، نتیجهٔ یک کار واقعی است</h2><p>معیار تکمیل هر دستاورد در سرور بررسی می‌شود؛ فقط دستاوردی که واقعاً کامل شده باشد پاداش دارد.</p></div><div class="gm-section__figure"><strong>'.fa($counts['claimed']).'</strong><span>از '.fa($counts['all']).' دستاورد دریافت شده</span></div></header>';
    if ($counts['claimable']>0) {
        echo '<p class="gm-ready" role="status">'.panel_icon('spark',16).' <strong>'.fa($counts['claimable']).' دستاورد آمادهٔ دریافت است.</strong> پاداششان را از همین کارت‌ها بگیر.</p>';
    }
    $filters=[['all','همهٔ دستاوردها',$counts['all']],['claimable','آمادهٔ دریافت',$counts['claimable']],['in_progress','در حال پیشرفت',$counts['in_progress']],['claimed','تکمیل‌شده',$counts['claimed']],['locked','قفل‌شده',$counts['locked']]];
    echo '<div class="gm-filters" role="group" aria-label="فیلتر دستاوردها" data-gm-filters>';
    foreach ($filters as [$value,$label,$count]) echo '<button type="button" class="gm-filter'.($value==='all'?' is-active':'').'" data-gm-filter="'.$value.'" aria-pressed="'.($value==='all'?'true':'false').'">'.h($label).'<span>'.fa($count).'</span></button>';
    echo '</div>';

    echo '<div class="gm-grid" data-gm-grid>';
    foreach ($cards as $card) gamification_card($card);
    echo '</div>';
    echo '<div class="gm-empty" data-gm-empty hidden>'.panel_icon('award',22).'<strong>دستاوردی با این فیلتر نیست</strong><p>فیلتر را پاک کن تا همهٔ دستاوردها را ببینی.</p><button type="button" class="pn-btn pn-btn--ghost" data-gm-filter-reset>نمایش همه</button></div>';
    echo '</section>';

    // ---------------------------------------------------------- progress
    echo '<section class="gm-section" id="gm-progress" aria-labelledby="gm-progress-title">';
    echo '<header class="gm-section__head"><div><span class="pn-eyebrow">پیشرفت من</span><h2 id="gm-progress-title">وضعیت واقعی مسیر یادگیری</h2><p>همهٔ اعداد از فعالیت‌های ثبت‌شده در حساب تو خوانده می‌شوند؛ هیچ عدد نمایشی در این صفحه ساخته نمی‌شود.</p></div></header>';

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

    echo '<p class="gm-note">دستاوردها یک‌بار پاداش می‌دهند. «کدنویس مستقل» در این فهرست نیست، چون این پلتفرم معیار معتبری برای تشخیص نوشتن پروژه بدون راه‌حل آماده ندارد و معیار ساختگی ساخته نمی‌شود.</p>';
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
