<?php
declare(strict_types=1);

function skill_badge(array $level,string $class=''): string {
    return '<span class="skill-level '.h($class).'"><span>سطح</span><strong>'.fa($level['level']).'</strong></span>';
}

function skill_meter(int $percent,string $label): void {
    $percent=max(0,min(100,$percent));
    echo '<div class="skill-meter" role="progressbar" aria-label="'.h($label).'" aria-valuemin="0" aria-valuemax="100" aria-valuenow="'.$percent.'"><span style="width:'.$percent.'%"></span><small>'.fa($percent).'٪</small></div>';
}

function skill_completion_title(string $key): array {
    foreach (PROJECTS as $index=>$project) if ($project['key']===$key) return ['title'=>$project['title'],'topic'=>$project['topic'],'index'=>$index];
    return ['title'=>$key,'topic'=>'','index'=>null];
}

/* A small medal image for member rows, suggestion strips and feed cards. A
   member with no rank renders nothing at all. */
function profile_medal_chip(?array $medal,string $class='pf-medal'): string {
    if (!$medal || empty($medal['key'])) return '';
    $key=(string)$medal['key'];
    $art=gamification_artwork_url(GAMIFICATION_MEDAL_ARTWORK[$key] ?? '');
    if ($art===null) return '';
    return '<img class="'.$class.'" src="'.h($art).'" alt="'.h('مدال مهارت '.($medal['title'] ?? '')).'" width="24" height="24" loading="lazy" decoding="async">';
}

/* The global medal on the public profile header: the artwork and the rank name
   in both languages. A learner with no rank gets no block, never a default. */
function profile_medal_block(?array $medal): string {
    if (!$medal || empty($medal['key'])) return '';
    $key=(string)$medal['key'];
    $title=(string)($medal['title'] ?? '');
    $titleEn=(string)($medal['title_en'] ?? '');
    $art=gamification_artwork_url(GAMIFICATION_MEDAL_ARTWORK[$key] ?? '');
    $html='<div class="profile-medal" data-profile-medal="'.h($key).'">';
    if ($art!==null) $html.='<img class="profile-medal__art" src="'.h($art).'" alt="'.h('مدال مهارت '.$title).'" width="132" height="132" loading="lazy" decoding="async">';
    $html.='<span class="profile-medal__copy"><span class="profile-medal__label">مدال مهارت</span><strong class="profile-medal__title">'.h($title).'</strong>'.($titleEn!==''?'<span class="profile-medal__en" lang="en" dir="ltr">'.h($titleEn).'</span>':'').'</span></div>';
    return $html;
}

/* «نشان‌های منتخب» — the specialist badges the learner chose to feature.
   Visitors see only the selected badges (and nothing when none is selected).
   The owner also gets the selection form: only earned badges are listed, each
   with a checkbox and an order number; the backend re-checks ownership. */
function profile_featured_badges_section(array $profile,bool $own): void {
    $selected=is_array($profile['selected_badges'] ?? null) ? $profile['selected_badges'] : [];
    if (!$own && !$selected) return;
    echo '<section class="profile-card profile-featured" id="featured-badges"><span class="eyebrow">هویت تخصصی</span><h2>نشان‌های منتخب</h2>';
    if ($selected) {
        echo '<ul class="profile-featured__list">';
        foreach ($selected as $badge) {
            $key=(string)$badge['key'];
            $art=gamification_artwork_url(GAMIFICATION_SPECIALIST_ARTWORK[$key] ?? '');
            echo '<li class="profile-featured__item" data-featured-badge="'.h($key).'">';
            if ($art!==null) echo '<div class="profile-featured__art"><img src="'.h($art).'" alt="'.h('نشان '.$badge['title']).'" width="88" height="88" loading="lazy" decoding="async"></div>';
            echo '<div class="profile-featured__copy"><strong>'.h((string)$badge['title']).'</strong>'.((string)($badge['title_en'] ?? '')!==''?'<span lang="en" dir="ltr">'.h((string)$badge['title_en']).'</span>':'').'</div></li>';
        }
        echo '</ul>';
    } elseif ($own) {
        echo '<p class="muted">هنوز نشان منتخبی انتخاب نشده است.</p>';
    }
    if ($own) {
        $candidates=function_exists('badge_featured_candidates') ? badge_featured_candidates((int)$profile['id']) : [];
        echo '<div class="profile-featured__manage">';
        if (!$candidates) {
            echo '<p class="muted">برای انتخاب نشان منتخب، ابتدا باید یک نشان تخصصی کسب کنی. نشان‌هایی که کسب کنی همین‌جا برای انتخاب نمایش داده می‌شوند.</p>';
        } else {
            echo '<p class="profile-featured__hint">نشان‌هایی را که کسب کرده‌ای انتخاب کن تا در این بخش از پروفایل عمومی نمایش داده شوند. عدد «ترتیب» جای نمایش را مشخص می‌کند.</p>';
            echo '<form class="profile-featured__form" action="'.h(url('badges/selected')).'" method="post">';
            echo '<input type="hidden" name="csrf" value="'.h(csrf()).'">';
            echo '<ul class="profile-featured__choices">';
            foreach ($candidates as $candidate) {
                $key=(string)$candidate['key'];
                $checked=$candidate['featured'];
                $orderValue=$candidate['featured_order']!==null ? (string)(int)$candidate['featured_order'] : '';
                $art=gamification_artwork_url(GAMIFICATION_SPECIALIST_ARTWORK[$key] ?? '');
                echo '<li class="profile-featured__choice'.($checked?' is-selected':'').'">';
                echo '<label class="profile-featured__check"><input type="checkbox" name="selected[]" value="'.h($key).'"'.($checked?' checked':'').'>';
                if ($art!==null) echo '<img src="'.h($art).'" alt="" width="44" height="44" loading="lazy" decoding="async">';
                echo '<span><strong>'.h((string)$candidate['title']).'</strong>'.((string)$candidate['title_en']!==''?'<small lang="en" dir="ltr">'.h((string)$candidate['title_en']).'</small>':'').'</span></label>';
                echo '<label class="profile-featured__order"><span>ترتیب</span><input type="number" name="order['.h($key).']" min="1" max="7" inputmode="numeric" value="'.h($orderValue).'" placeholder="—"></label>';
                echo '</li>';
            }
            echo '</ul>';
            echo '<button type="submit" class="btn btn-primary profile-featured__save">ذخیرهٔ نشان‌های منتخب</button>';
            echo '</form>';
        }
        echo '</div>';
    }
    echo '</section>';
}

function profile_progress_section(array $profile): void {
    $level=$profile['level'];
    echo '<section class="profile-card profile-progress"><div class="profile-progress-head"><div><span class="eyebrow">مهارت</span><h2>پیشرفت مهارتی</h2></div>'.skill_badge($level).'</div><div class="skill-stats">';
    foreach ([['XP',fa($level['xp']),'مجموع امتیاز پروژه‌های تأییدشده'],['پروژه تکمیل‌شده',fa(count($profile['completions'])).' از '.fa(count(PROJECTS)),'پس از ارزیابی موفق'],['درس تکمیل‌شده',fa($profile['lessons']),'دوره‌های منتشرشده']] as [$label,$value,$hint]) echo '<div class="skill-stat"><span>'.h($label).'</span><strong>'.h($value).'</strong><small>'.h($hint).'</small></div>';
    echo '</div><p class="skill-next">';
    if ($level['next']===null) echo 'به بالاترین سطح فعلی رسیده‌اید؛ هر پروژه تازه هنوز XP اضافه می‌کند.';
    else echo 'تا سطح '.fa($level['level']+1).'، '.fa($level['next']-$level['xp']).' XP دیگر لازم است.';
    echo '</p>';
    skill_meter($level['progress'],'پیشرفت تا سطح بعد');
    echo '</section>';
}

function profile_skills_section(array $profile): void {
    echo '<section class="profile-card"><span class="eyebrow">نقشه مهارت</span><h2>توانایی در هر حوزه</h2><p class="muted">درصدها فقط از پروژه‌های تأییدشدهٔ همین حساب محاسبه می‌شوند.</p><ul class="skill-topic-list">';
    foreach ($profile['topics'] as $topic) {
        $level=$topic['level'] ?? skill_level((int)$topic['earned']);
        $next=$level['next']===null ? 'بالاترین سطح' : fa($level['next']-$level['xp']).' XP تا سطح بعد';
        echo '<li><div class="skill-topic-head"><strong>'.h(skill_topic_label((string)$topic['topic'])).'</strong><span>'.fa($topic['earned']).' از '.fa($topic['max']).' XP · '.fa($topic['completed']).' پروژه · سطح '.fa($level['level']).' · '.h($next).'</span></div>';
        skill_meter($topic['percent'],'مهارت '.skill_topic_label((string)$topic['topic']));
        echo '</li>';
    }
    echo '</ul></section>';
}

function profile_projects_section(array $profile): void {
    $all=$profile['completions'] ?? [];
    $top=profile_top_projects($all,PROFILE_PROJECTS_CARD);
    echo '<section class="profile-card profile-projects"><span class="eyebrow">دستاورد</span><h2>پروژه‌های تکمیل‌شده</h2>';
    if (!$top) {
        echo '<p class="muted">هنوز پروژهٔ تأییدشده‌ای ثبت نشده است؛ نتیجهٔ ارزیابی پروژه‌ها پس از تأیید همین‌جا نمایش داده می‌شود.</p>';
    } else {
        echo '<p class="muted">تاپ‌ترین پروژه‌های تأییدشده بر اساس امتیاز کسب‌شده.</p><ul class="pf-projects">';
        foreach ($top as $completion) echo profile_project_item($completion);
        echo '</ul>';
        if (count($all)>count($top)) {
            echo '<a class="inline-link profile-projects__all" href="'.h(url('member/'.(int)$profile['id'].'?tab=projects')).'#profile-activity">همهٔ پروژه‌های تکمیل‌شده ←</a>';
        }
    }
    echo '</section>';
}

function profile_follow_section(array $profile,bool $own): void {
    $viewer=user();
    $following=$viewer!==null && (int)$viewer['id']!==(int)$profile['id'] && follow_is((int)$viewer['id'],(int)$profile['id']);
    $counts=follow_counts((int)$profile['id']);
    echo '<section class="profile-card"><span class="eyebrow">'.($own?'ارتباط من':'دنبال کردن').'</span><h2>'.($own?'شبکهٔ من':'مسیر این عضو').'</h2>';
    echo '<div class="skill-stats">';
    foreach ([['دنبال‌کننده',fa($counts['followers']),'member/'.$profile['id'].'/followers'],['دنبال‌شده',fa($counts['following']),'member/'.$profile['id'].'/following']] as [$label,$value,$href]) {
        echo '<a class="skill-stat skill-stat--link" href="'.h(url($href)).'"><span>'.h($label).'</span><strong>'.h($value).'</strong></a>';
    }
    echo '</div>';
    if (!$own) {
        echo '<p class="muted">با دنبال کردن، پست‌های این عضو در تب «دنبال‌شده‌ها»ی فید شما نمایش داده می‌شود.</p>';
        echo follow_button(['id'=>(int)$profile['id'],'name'=>$profile['name'],'following'=>$following],$viewer,'member/'.$profile['id']);
    }
    echo '</section>';
}

function profile_community_section(array $profile,bool $own): void {
    $counts=profile_community_counts((int)$profile['id']);
    $follow=follow_counts((int)$profile['id']);
    echo '<section class="profile-card"><span class="eyebrow">انجمن</span><h2>حضور در جامعه</h2><div class="skill-stats">';
    echo '<a class="skill-stat skill-stat--link" href="'.h(url('member/'.$profile['id'])).'#profile-activity"><span>گفت‌وگو</span><strong>'.fa($counts['posts']).'</strong></a>';
    echo '<a class="skill-stat skill-stat--link" href="'.h(url('member/'.$profile['id'].'?tab=replies')).'#profile-activity"><span>پاسخ</span><strong>'.fa($counts['replies']).'</strong></a>';
    echo '<a class="skill-stat skill-stat--link" href="'.h(url('member/'.$profile['id'].'/followers')).'"><span>دنبال‌کننده</span><strong>'.fa($follow['followers']).'</strong></a>';
    echo '<a class="skill-stat skill-stat--link" href="'.h(url('member/'.$profile['id'].'/following')).'"><span>دنبال‌شده</span><strong>'.fa($follow['following']).'</strong></a>';
    echo '</div>';
    linkto('community/feed','رفتن به فید انجمن ←','inline-link');
    echo '</section>';
}

function page_skill_profile(array $profile,bool $own,bool $signedIn): void {
    message_notice();
    $viewer=user();
    // The activity area is a real tab over stored rows; the tab and its page
    // come from the URL, so a list can be linked and the back button works.
    $tab=(string)($_GET['tab'] ?? 'posts');
    if (!in_array($tab,['posts','replies','projects'],true)) $tab='posts';
    $page=filter_var($_GET['page'] ?? 1,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]) ?: 1;
    $followCounts=follow_counts((int)$profile['id']);
    $following=$viewer!==null && !$own && follow_is((int)$viewer['id'],(int)$profile['id']);
    $avatar=h(mb_substr($profile['name'] ?: 'ک',0,1));
    $medal=is_array($profile['medal'] ?? null) ? $profile['medal'] : null;
    echo '<main class="profile-page"><div class="container"><nav class="profile-crumb" aria-label="مسیر صفحه"><a href="'.h(url('learners')).'">جامعه یادگیرندگان</a><span aria-current="page">'.h($profile['name']).'</span></nav>';
    echo '<section class="profile-hero"><div class="profile-hero-main"><div class="profile-identity"><span class="profile-avatar'.($profile['profile_image']?' has-image':'').'">'.$avatar.'</span><div><span class="eyebrow">'.($own?'پروفایل مهارتی من':'عضو انجمن Noventix').'</span><h1>'.h($profile['name']).'</h1><p class="muted">'.h($profile['role']==='admin'?'تیم Noventix':'عضو جامعه').' · عضویت از '.h(jdate($profile['joined'])).'</p>'
        .'<div class="profile-follow-facts"><a href="'.h(url('member/'.$profile['id'].'/followers')).'"><strong data-follow-count-for="'.(int)$profile['id'].'">'.fa($followCounts['followers']).'</strong> دنبال‌کننده</a>'
        .'<a href="'.h(url('member/'.$profile['id'].'/following')).'"><strong>'.fa($followCounts['following']).'</strong> دنبال‌شده</a></div></div></div></div>'
        .profile_medal_block($medal).'<div class="profile-actions">';
    if ($own) { linkto('dashboard/profile','ویرایش پروفایل','btn btn-outline'); linkto('messages','پیام‌های من','btn btn-outline'); }
    else {
        echo follow_button(['id'=>(int)$profile['id'],'name'=>$profile['name'],'following'=>$following],$viewer,'member/'.$profile['id']);
        echo member_message_form($profile['id'],$signedIn);
    }
    echo '</div></section><div class="profile-grid"><div class="profile-column">';
    profile_progress_section($profile);
    profile_featured_badges_section($profile,$own);
    profile_skills_section($profile);
    profile_projects_section($profile);
    echo profile_activity_tabs((int)$profile['id'],$tab,$page,$own);
    $about=trim((string)($profile['bio'] ?? ''));
    echo '</div><aside class="profile-column">';
    profile_community_section($profile,$own);
    profile_follow_section($profile,$own);
    echo '<section class="profile-card"><span class="eyebrow">دربارهٔ این پروفایل</span><h2>'.($about!==''?'دربارهٔ من':'چه چیزی اینجا دیده می‌شود؟').'</h2><p class="muted">'.($about!==''?nl2br(h($about)):'فقط پیشرفت واقعی ثبت‌شده نمایش داده می‌شود: پروژه‌هایی که ارزیابی را گذرانده‌اند و درس‌هایی که با آزمون تکمیل شده‌اند. شماره تماس و ایمیل هیچ‌وقت نمایش داده نمی‌شود.').'</p></section></aside></div>';
    // A reader who is not the owner is looking for people like this one, so
    // the profile ends with real, followable members.
    if (!$own) echo '<div class="profile-suggest-wrap">'.suggestions_view(follow_suggestions($viewer,4),$viewer,'member/'.$profile['id']).'</div>';
    echo '</div></main>';
}

// Identity of the message control (ids, labels) lives here so the compact form on
// cards and the full form on a profile stay the same component.
function member_message_form(int $memberId,bool $signedIn,?string $returnTo=null,string $class='message-compose'): string {
    $returnTo ??= 'member/'.$memberId;
    $me=user();
    if (!$signedIn || !$me) return '<a class="btn btn-small btn-outline" href="'.h(url('login')).'">برای پیام دادن وارد شوید</a>';
    if ((int)$me['id']===$memberId) return '';
    $state=message_peer_state((int)$me['id'],$memberId);
    if ($state==='self') return '';
    $label=$state==='request'?'درخواست پیام':'ارسال پیام';
    ob_start();
    form_start('messages/send',$class);
    echo '<input type="hidden" name="recipient" value="'.$memberId.'"><input type="hidden" name="return_to" value="'.h($returnTo).'"><input type="hidden" name="form_token" value="'.h(message_token()).'"><label for="message-'.$memberId.'">پیام برای این عضو</label><textarea id="message-'.$memberId.'" name="body" required minlength="1" maxlength="2000" rows="2" placeholder="پیام کوتاه و محترمانه…"></textarea><button class="btn btn-small btn-primary">'.$label.'</button>';
    if ($state==='request') echo '<p class="fine-print">تا وقتی این عضو درخواست را نپذیرد، پیام برای او نمایش داده نمی‌شود.</p>';
    echo '</form>';
    return (string)ob_get_clean();
}

// A learner's page in the directory: the page number is the only state a link
// has to carry, and the search term rides along so paging never loses it.
function learner_page_url(int $page,string $query): string {
    $params=[];
    if ($query!=='') $params['q']=$query;
    if ($page>1) $params['page']=$page;
    return url('learners'.($params?'?'.http_build_query($params):''));
}
function learner_pager(int $page,int $pages,string $query): string {
    if ($pages<2) return '';
    $html='<nav class="lv-pager" aria-label="صفحه‌بندی اعضا"><div class="lv-pager__links">';
    $html.=$page>1
        ? '<a class="lv-pager__step" href="'.h(learner_page_url($page-1,$query)).'" rel="prev"><span aria-hidden="true">→</span><span>صفحهٔ قبل</span></a>'
        : '<span class="lv-pager__step is-disabled" aria-disabled="true"><span aria-hidden="true">→</span><span>صفحهٔ قبل</span></span>';
    foreach (pager_numbers($page,$pages) as $number) {
        if ($number===0) { $html.='<span class="lv-pager__gap" aria-hidden="true">…</span>'; continue; }
        $html.=$number===$page
            ? '<span class="lv-pager__num is-current" aria-current="page">'.fa($number).'</span>'
            : '<a class="lv-pager__num" href="'.h(learner_page_url($number,$query)).'" aria-label="صفحهٔ '.fa($number).'">'.fa($number).'</a>';
    }
    $html.=$page<$pages
        ? '<a class="lv-pager__step" href="'.h(learner_page_url($page+1,$query)).'" rel="next"><span>صفحهٔ بعد</span><span aria-hidden="true">←</span></a>'
        : '<span class="lv-pager__step is-disabled" aria-disabled="true"><span>صفحهٔ بعد</span><span aria-hidden="true">←</span></span>';
    return $html.'</div></nav>';
}

function page_learners(array $directory,string $query,bool $signedIn): void {
    $searchIcon='<svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>';
    echo '<main class="profile-page learners-page"><div class="container">';
    // The hero is the page's one dark surface, with the same rotating wireframe
    // the home page uses; the copy sits above it and the search bar overlaps the
    // edge below it.
    echo '<section class="lv-hero"><div class="lv-hero__scene" aria-hidden="true"><canvas class="lv-hero__canvas" data-three-scene></canvas><span class="lv-hero__glow"></span></div><div class="lv-hero__copy"><span class="lv-hero__eyebrow"><span class="dot" aria-hidden="true"></span>شهر برنامه‌نویس‌ها</span><h1>یک پروفایل برای هر یادگیرنده</h1><p class="lv-hero__lead">پیشرفت واقعی اعضای انجمن را ببین؛ از هر پروفایل می‌توانی گفت‌وگو را شروع کنی.</p><p class="lv-hero__meta">'.($query!=='' ? fa($directory['total']).' نتیجه برای «'.h($query).'»' : fa($directory['total']).' عضو در جامعه').' · مرتب‌شده بر اساس XP</p></div></section>';
    echo '<form class="lv-search" action="'.h(url('learners')).'" method="get" role="search"><label class="sr-only" for="q">جست‌وجوی اعضا</label><div class="lv-search__field"><span class="lv-search__icon" aria-hidden="true">'.$searchIcon.'</span><input id="q" name="q" value="'.h($query).'" maxlength="60" placeholder="نام عضو یا موضوع مهارت، مثل Python" autocomplete="off"></div><button class="lv-search__submit">جست‌وجو</button></form>';
    if (!$directory['learners']) echo '<div class="empty-state lv-empty"><p>عضوی با این مشخصات پیدا نشد. عبارت دیگری را امتحان کنید.</p></div>';
    else {
        echo '<ul class="lv-grid">';
        foreach ($directory['learners'] as $learner) {
            $learnerMedal=is_array($learner['medal'] ?? null) ? $learner['medal'] : null;
            $medalArt=$learnerMedal!==null ? gamification_artwork_url(GAMIFICATION_MEDAL_ARTWORK[(string)$learnerMedal['key']] ?? '') : null;
            $medalMarkup=$medalArt!==null
                ? '<span class="lv-card__medal" title="'.h('مدال مهارت: '.$learnerMedal['title']).'"><img class="lv-card__medal-art" src="'.h($medalArt).'" alt="'.h('مدال '.$learnerMedal['title']).'" width="64" height="64" loading="lazy" decoding="async"><span class="lv-card__medal-name">'.h($learnerMedal['title']).'</span></span>'
                : '';
            echo '<li class="lv-card-item"><a class="lv-card" href="'.h(url('member/'.$learner['id'])).'"><span class="lv-card__arrow" aria-hidden="true">←</span>'.$medalMarkup.'<span class="lv-card__avatar">'.h(mb_substr($learner['name'] ?: 'ک',0,1)).'</span><strong class="lv-card__name">'.h($learner['name']).'</strong>'.skill_badge($learner['level'],'is-card').'<span class="lv-card__stats"><span class="lv-card__stat"><strong>'.fa($learner['xp']).'</strong><small>XP</small></span><span class="lv-card__stat"><strong>'.fa($learner['completed']).'</strong><small>پروژهٔ تکمیل‌شده</small></span></span></a></li>';
        }
        echo '</ul>';
        echo learner_pager($directory['page'],$directory['pages'],$query);
    }
    echo '</div></main>';
}
