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

function profile_activity_section(array $profile,bool $own): void {
    echo '<section class="profile-card"><span class="eyebrow">'.($own?'تاریخچه من':'فعالیت‌های تأییدشده').'</span><h2>پروژه‌های تکمیل‌شده</h2>';
    if (!$profile['completions']) {
        echo '<div class="empty-state"><p>'.($own?'هنوز پروژه‌ای با موفقیت ارزیابی نشده است.':'این عضو هنوز پروژه‌ای را کامل نکرده است.').'</p>';
        if ($own) linkto('projects','دیدن پروژه‌ها ←','btn btn-small btn-outline');
        echo '</div></section>';
        return;
    }
    echo '<ul class="completion-list">';
    foreach ($profile['completions'] as $completion) {
        $project=skill_completion_title((string)$completion['learning_key']);
        echo '<li><span class="pill">'.h($project['topic']).'</span><span class="completion-title">';
        if ($project['index']!==null) echo '<a href="'.h(url('project/'.$project['index'])).'">'.h($project['title']).'</a>'; else echo h($project['title']);
        echo '</span><span class="completion-meta">'.fa((int)$completion['xp']).' XP · '.h(jdate((string)$completion['completed_at'])).'</span></li>';
    }
    echo '</ul></section>';
}

function profile_follow_section(array $profile,bool $own): void {
    if ($own) return;
    $viewer=user();
    if (!$viewer) return;
    $following=(bool)q('SELECT 1 FROM user_follows WHERE follower_id=? AND followed_id=?',[(int)$viewer['id'],$profile['id']])->fetchColumn();
    echo '<section class="profile-card"><span class="eyebrow">دنبال کردن</span><h2>مسیر این عضو</h2>';
    if ($following) echo '<p class="muted">این عضو را دنبال می‌کنید؛ پیام‌های شما مستقیم به صندوق او می‌رسند.</p>';
    else {
        echo '<p class="muted">با دنبال کردن، پست‌های این عضو را در انجمن راحت‌تر پیدا می‌کنید و پیام شما بدون درخواست پذیرش ارسال می‌شود.</p>';
        form_start('community/follow','react-form');
        echo '<input type="hidden" name="user_id" value="'.$profile['id'].'"><button class="btn btn-small btn-outline">دنبال کردن</button></form>';
    }
    echo '</section>';
}

function profile_community_section(array $profile,bool $own): void {
    echo '<section class="profile-card"><span class="eyebrow">انجمن</span><h2>حضور در جامعه</h2><div class="skill-stats">';
    foreach ([['گفت‌وگو',fa($profile['posts'])],['پاسخ',fa($profile['replies'])],['دنبال‌کننده',fa($profile['followers'])],['دنبال‌شده',fa($profile['following'])]] as [$label,$value]) echo '<div class="skill-stat"><span>'.h($label).'</span><strong>'.h($value).'</strong></div>';
    echo '</div>';
    if ($own) linkto('community','رفتن به انجمن ←','inline-link');
    echo '</section>';
}

function page_skill_profile(array $profile,bool $own,bool $signedIn): void {
    message_notice();
    $avatar=h(mb_substr($profile['name'] ?: 'ک',0,1));
    echo '<main class="profile-page"><div class="container"><nav class="profile-crumb" aria-label="مسیر صفحه"><a href="'.h(url('learners')).'">جامعه یادگیرندگان</a><span aria-current="page">'.h($profile['name']).'</span></nav>';
    echo '<section class="profile-hero"><div class="profile-hero-main"><div class="profile-identity"><span class="profile-avatar'.($profile['profile_image']?' has-image':'').'">'.$avatar.'</span><div><span class="eyebrow">'.($own?'پروفایل مهارتی من':'عضو انجمن Noventix').'</span><h1>'.h($profile['name']).'</h1><p class="muted">'.h($profile['role']==='admin'?'تیم Noventix':'عضو جامعه').' · عضویت از '.h(jdate($profile['joined'])).'</p></div></div></div><div class="profile-actions">';
    if ($own) { linkto('dashboard/profile','ویرایش پروفایل','btn btn-outline'); linkto('messages','پیام‌های من','btn btn-outline'); }
    else echo member_message_form($profile['id'],$signedIn);
    echo '</div></section><div class="profile-grid"><div class="profile-column">';
    profile_progress_section($profile);
    profile_skills_section($profile);
    profile_activity_section($profile,$own);
    $about=trim((string)($profile['bio'] ?? ''));
    echo '</div><aside class="profile-column">';
    profile_community_section($profile,$own);
    profile_follow_section($profile,$own);
    echo '<section class="profile-card"><span class="eyebrow">دربارهٔ این پروفایل</span><h2>'.($about!==''?'دربارهٔ من':'چه چیزی اینجا دیده می‌شود؟').'</h2><p class="muted">'.($about!==''?nl2br(h($about)):'فقط پیشرفت واقعی ثبت‌شده نمایش داده می‌شود: پروژه‌هایی که ارزیابی را گذرانده‌اند و درس‌هایی که با آزمون تکمیل شده‌اند. شماره تماس و ایمیل هیچ‌وقت نمایش داده نمی‌شود.').'</p></section></aside></div></div></main>';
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
            echo '<li class="lv-card-item"><a class="lv-card" href="'.h(url('member/'.$learner['id'])).'"><span class="lv-card__arrow" aria-hidden="true">←</span><span class="lv-card__avatar">'.h(mb_substr($learner['name'] ?: 'ک',0,1)).'</span><strong class="lv-card__name">'.h($learner['name']).'</strong>'.skill_badge($learner['level'],'is-card').'<span class="lv-card__stats"><span class="lv-card__stat"><strong>'.fa($learner['xp']).'</strong><small>XP</small></span><span class="lv-card__stat"><strong>'.fa($learner['completed']).'</strong><small>پروژهٔ تکمیل‌شده</small></span></span></a></li>';
        }
        echo '</ul>';
        echo learner_pager($directory['page'],$directory['pages'],$query);
    }
    echo '</div></main>';
}
