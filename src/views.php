<?php
declare(strict_types=1);

// The panel dashboard renders the member's suspension notice, so the view file
// loads the shared moderation helpers on its own.
require_once __DIR__.'/community_rules.php';
require_once __DIR__.'/community_moderation.php';
require_once __DIR__.'/community_report_views.php';

require_once __DIR__.'/icons.php';

function money(int $amount): string { return fa(number_format($amount,0,'.','٬')).' تومان'; }
function linkto(string $path,string $label,string $class=''): void { echo '<a class="'.($class?h($class):'').'" href="'.h(url($path)).'">'.h($label).'</a>'; }
function form_start(string $action,string $class='',bool $customValidation=false,bool $multipart=false): void { echo '<form action="'.h(url($action)).'" method="post" class="'.($class?h($class):'').($customValidation?' custom-validation':'').($multipart?' enctype="multipart/form-data"':'').'"'.($customValidation?' novalidate':'').'><input type="hidden" name="csrf" value="'.h(csrf()).'">'; }
function head_page(string $title,string $description='',bool $panel=false,bool $indexable=false): void {
    global $me,$path;
    if ($panel || !($indexable && seo_public_path($path)) || in_array(http_response_code(),[404,410],true)) header('X-Robots-Tag: noindex, follow');
    if ($panel) header('Cache-Control: private, no-store');
    $full=($title==='خانه' ? 'Noventix | از یادگیری تا ساختن' : h($title).' | Noventix');
    echo '<!doctype html><html lang="fa" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="theme-color" content="#201a35"><title>'.$full.'</title><meta name="description" content="'.h($description ?: 'Noventix؛ آموزش پروژه‌محور پایتون، علم داده و هوش مصنوعی از مطالعه تا ساختن.').'">';
    echo '<meta name="google-site-verification" content="ac80Ad6zRSLvvfcYFAMfV2JVVj8rUKlz49RpTpzwv70"><link rel="icon" href="/assets/favicon.webp?v=2" type="image/webp">';
    seo_head($title,$description ?: 'Noventix؛ آموزش پروژه‌محور پایتون، علم داده و هوش مصنوعی از مطالعه تا ساختن.',$panel,$indexable);
    if ($path==='course/'.FREE_COURSE_SLUG) {
        echo '<link rel="stylesheet" href="/assets/free-course.css?v=3">';
        if ($me && trim($me['name'])!=='') echo '<script src="/assets/free-course.js?v=2" defer></script>';
    }
    if ($path==='' || $path==='articles' || str_starts_with($path,'articles/')) echo '<link rel="stylesheet" href="/assets/articles.css?v=5">';
    // The panel's stylesheet and script change far more often than a hand-kept
    // ?v= number gets bumped, and a stale cache hides every fix at once. Their
    // cache key is therefore the file's own modification time: a deploy is a
    // new URL, with nobody having to remember to edit a constant.
    $assetVer=static function(string $file): string {
        $path=__DIR__.'/../public/assets/'.$file;
        $stamp=@filemtime($path);
        return $stamp===false ? '1' : (string)$stamp;
    };
    if ($path==='') echo '<link rel="stylesheet" href="/assets/landing.css?v=27"><script src="/assets/three.min.js?v=1" defer></script><script src="/assets/three-scene.js?v=1" defer></script><script src="/assets/landing.js?v=8" defer></script>';
    // The courses pages reuse the landing's visual language (surfaces, hero
    // rhythm, drifting chips, 3D cover) but not its WebGL scene or rail script.
    if ($path==='courses' || $path==='courses/all') echo '<link rel="stylesheet" href="/assets/landing.css?v=35"><script src="/assets/courses.js?v=10" defer></script>';
    // A single course page shares the landing styles but not the catalog script.
    if (str_starts_with($path,'course/')) echo '<link rel="stylesheet" href="/assets/landing.css?v=46"><script src="/assets/course-preview.js?v=7" defer></script>';
    if ($path==='about') echo '<link rel="stylesheet" href="/assets/about.css?v=7"><script src="/assets/about.js?v=4" defer></script>';
    if ($path==='contact') echo '<link rel="stylesheet" href="/assets/landing.css?v=28"><link rel="stylesheet" href="/assets/contact.css?v=8"><script src="/assets/contact.js?v=1" defer></script><script src="/assets/nv-select.js?v='.$assetVer('nv-select.js').'" defer></script>';
    // The learners directory is a full page load with its own stylesheet, and it
    // reuses the home page's rotating wireframe in its hero.
    if ($path==='learners') echo '<link rel="stylesheet" href="/assets/learners.css?v='.$assetVer('learners.css').'"><script src="/assets/three.min.js?v=1" defer></script><script src="/assets/three-scene.js?v=1" defer></script>';
    // The community feed is a full page with its own card stylesheet and the
    // small script that turns "more posts" into an in-place append. Without
    // that script the same link still loads the next page.
    if ($path==='community/feed') echo '<link rel="stylesheet" href="/assets/community-feed.css?v='.$assetVer('community-feed.css').'"><script src="/assets/community-feed.js?v='.$assetVer('community-feed.js').'" defer></script>';
    // The post page and its thread: its own stylesheet, and the script that
    // turns writing, editing and "more" into in-place actions. Without the
    // script every one of those is a normal form post and a normal link.
    if (str_starts_with($path,'community/post/')) echo '<link rel="stylesheet" href="/assets/community-post.css?v='.$assetVer('community-post.css').'"><script src="/assets/community-post.js?v='.$assetVer('community-post.js').'" defer></script>';
    // The public rules page and the member's own notices reuse the post page's
    // surface styles for their cards and badges.
    if (in_array($path,['community/rules','community/notices','community/feed'],true)) echo '<link rel="stylesheet" href="/assets/community-post.css?v='.$assetVer('community-post.css').'">';
    // The composer's own page, and the post page whose inline edit form is the
    // same set of fields. The stylesheet and script are small and shared, so a
    // limit or a counter reads the same wherever the field appears.
    if ($path==='dashboard/community/new' || $path==='community/new' || preg_match('~^community/post/[1-9][0-9]*(?:/(?:edit|delete))?$~D',$path)===1) echo '<link rel="stylesheet" href="/assets/community-compose.css?v='.$assetVer('community-compose.css').'"><script src="/assets/community-compose.js?v='.$assetVer('community-compose.js').'" defer></script>';
    // The member profile and its two relationship lists: the follow control,
    // the activity tabs and the member rows. The script only makes the follow
    // control answer in place; without it the form posts and redirects.
    // The member profile, its two relationship lists and the community feed all
    // render the follow control (on the profile header, on member rows and on
    // feed cards), so they share one stylesheet and one script. The feed is a
    // full page of its own and would otherwise show the control unstyled.
    if ($path==='community/feed' || str_starts_with($path,'member/')) echo '<link rel="stylesheet" href="/assets/community-profile.css?v='.$assetVer('community-profile.css').'"><script src="/assets/community-profile.js?v='.$assetVer('community-profile.js').'" defer></script>';
    // The community landing shares the home page's components (container,
    // sections, buttons, code editor) and adds its own dark hero, purpose list
    // and feature cards. landing.js drives the code copy button and the typing
    // effect; both are guarded, so a page without the other landing sections
    // simply gets those two behaviours.
    if ($path==='community') echo '<link rel="stylesheet" href="/assets/landing.css?v='.$assetVer('landing.css').'"><link rel="stylesheet" href="/assets/community.css?v='.$assetVer('community.css').'"><script src="/assets/three.min.js?v=1" defer></script><script src="/assets/three-scene.js?v=1" defer></script><script src="/assets/landing.js?v='.$assetVer('landing.js').'" defer></script>';
    if (!$panel) echo '<link rel="stylesheet" href="/assets/header.css?v=10">';
    $adminPanel=$panel && ($me['role'] ?? '')==='admin';
    $darychehAssets=($path==='dashboard/darycheh' || str_starts_with($path,'dashboard/darycheh/')) ? '<link rel="stylesheet" href="/assets/darycheh.css?v='.$assetVer('darycheh.css').'"><script src="/assets/darycheh.js?v='.$assetVer('darycheh.js').'" defer></script>' : '';
    // The Help Center is a full page load (it is not an SPA section), and its
    // own stylesheet and script are versioned the same way.
    $helpAssets=($path==='dashboard/help' || str_starts_with($path,'dashboard/help/'))
        ? '<link rel="stylesheet" href="/assets/help.css?v='.$assetVer('help.css').'"><script src="/assets/help.js?v='.$assetVer('help.js').'" defer></script>'
        : '';
    // The Support Center is a full page, not an SPA section: its three routes
    // share one stylesheet and one script, versioned by their own mtime.
    $supportAssets=($path==='dashboard/support' || str_starts_with($path,'dashboard/support/'))
        ? '<link rel="stylesheet" href="/assets/support.css?v='.$assetVer('support.css').'"><script src="/assets/support.js?v='.$assetVer('support.js').'" defer></script>'
        : '';
    echo '<link rel="stylesheet" href="/assets/style.css?v=51">'.($adminPanel?'<link rel="stylesheet" href="/assets/design-system.css?v=1"><link rel="stylesheet" href="/assets/admin.css?v=1">':($panel?'<link rel="stylesheet" href="/assets/design-system.css?v=1"><link rel="stylesheet" href="/assets/panel.css?v='.$assetVer('panel.css').'"><script src="/assets/nv-select.js?v='.$assetVer('nv-select.js').'" defer></script><script src="/assets/panel.js?v='.$assetVer('panel.js').'" defer></script>':'')).'<script src="/assets/app.js?v=7" defer></script><script src="/assets/playback-events.js" defer></script>'.$darychehAssets.$helpAssets.$supportAssets.'</head><body class="'.($panel?'is-panel':'').($adminPanel?' is-admin':'').'"'.($panel && !$adminPanel?' data-pn-spa="'.h(implode(',',PANEL_SPA_SECTIONS)).'"':'').'>';
    echo '<div class="noventix-loading" id="noventix-loading" role="status" aria-live="polite" hidden><div class="noventix-loading-card"><span class="noventix-loading-mark" aria-hidden="true">N</span><strong>Noventix</strong><span class="noventix-loading-track" aria-hidden="true"><span></span></span><p>در حال آماده‌سازی فضای یادگیری...</p></div></div>';
    if ($panel) { $GLOBALS['panel_shell']=!$adminPanel; panel_nav(); return; }
    echo '<header class="site-header"><div class="container header-inner"><a href="/" class="brand" aria-label="Noventix، صفحه اصلی"><img src="/assets/noventix-logo.webp?v=2" alt="Noventix" width="72" height="72"><span class="brand-name" lang="en" dir="ltr">Noventix</span></a><nav class="main-nav" aria-label="ناوبری اصلی">';
    // Community and the forum live in the footer only; the header keeps the
    // learning sections and the site pages. Plans stay reachable from the
    // Courses page's own pricing section and from every subscription route, but
    // they are not a header entry: the header answers "where do I learn", not
    // "what does it cost".
    $mainNav=[''=>'خانه','courses'=>'دوره‌ها','articles'=>'مقاله‌ها','projects'=>'پروژه‌ها','glossary'=>'لغت‌نامه','about'=>'درباره ما','contact'=>'تماس با ما'];
    foreach ($mainNav as $href=>$label) linkto($href,$label,trim(($path===$href?'active ':'')));
    echo '</nav><div class="header-actions">';
    echo '<a class="btn btn-small btn-outline cart-button" href="'.h(url('cart')).'" aria-label="سبد خرید"><svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M3 4h2l2.1 10.2a2 2 0 0 0 2 1.6h7.8a2 2 0 0 0 1.9-1.4L20 8H6"/><circle cx="10" cy="19" r="1.2"/><circle cx="17" cy="19" r="1.2"/></svg><span>سبد خرید</span></a>';
    if ($me) linkto('dashboard','پنل من','btn btn-small btn-outline'); else linkto('login','ورود','btn btn-small btn-outline');
    linkto($me?'dashboard':'register','ثبت‌نام رایگان','btn btn-small btn-primary');
    echo '</div><button class="menu-toggle" type="button" aria-label="باز کردن فهرست" aria-expanded="false" aria-controls="mobile-nav">☰</button></div><nav id="mobile-nav" class="mobile-nav" aria-label="ناوبری موبایل">';
    $mobileNav=[''=>'خانه','courses'=>'دوره‌ها','articles'=>'مقاله‌ها','projects'=>'پروژه‌ها','glossary'=>'لغت‌نامه','about'=>'درباره ما','contact'=>'تماس با ما','dashboard'=>'پنل من'];
    foreach ($mobileNav as $href=>$label) linkto($href,$label,trim(($path===$href?'active ':'')));
    if (!$me) { linkto('login','ورود به حساب'); linkto('register','ثبت‌نام'); }
    echo '<a class="btn btn-small btn-outline cart-button mobile-cart-link" href="'.h(url('cart')).'" aria-label="سبد خرید"><svg viewBox="0 0 24 24" width="18" height="18" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M3 4h2l2.1 10.2a2 2 0 0 0 2 1.6h7.8a2 2 0 0 0 1.9-1.4L20 8H6"/><circle cx="10" cy="19" r="1.2"/><circle cx="17" cy="19" r="1.2"/></svg><span>سبد خرید</span></a>';
    echo '</nav></header>';
}
function commerce_paused(): void {
    echo '<main class="container section"><section class="panel-card"><h1>یادگیری در Noventix</h1><p>برای شروع، دوره‌ها را ببین و مسیر مناسب خودت را انتخاب کن.</p>';
    linkto('course/'.FREE_COURSE_SLUG,'مشاهدهٔ دوره ←','btn btn-primary');
    echo '</section></main>';
}
function page_not_found(): void {
    http_response_code(404);
    head_page('یافت نشد','صفحه مورد نظر پیدا نشد.');
    echo '<main class="noventix-not-found"><section class="noventix-not-found-content" aria-labelledby="not-found-title"><span class="noventix-not-found-label">NOVENTIX / LOST PATH</span><div class="noventix-not-found-art" aria-hidden="true"><span class="noventix-not-found-orbit"></span><span class="noventix-not-found-code">404</span><span class="noventix-not-found-dot"></span></div><h1 id="not-found-title">این صفحه پیدا نشد.</h1><p>ممکن است نشانی صفحه تغییر کرده باشد یا لینک اشتباه باشد. از یکی از مسیرهای زیر ادامه بده.</p><div class="noventix-not-found-actions">';
    linkto('','بازگشت به صفحه اصلی','btn btn-primary');
    echo '<a class="btn btn-outline" href="/" data-safe-back hidden>بازگشت به صفحه قبل</a></div></section></main>';
    foot_page();
}
// A URL that used to hold content and is now permanently removed. It uses the
// site's standard shell, never the old body, and 410 tells crawlers to drop it.
function page_gone(): void {
    http_response_code(410);
    head_page('این محتوا حذف شده است','این نشانی برای همیشه حذف شده و محتوای قبلی در دسترس نیست.');
    echo '<main class="noventix-not-found"><section class="noventix-not-found-content" aria-labelledby="gone-title"><span class="noventix-not-found-label">NOVENTIX / GONE</span><div class="noventix-not-found-art" aria-hidden="true"><span class="noventix-not-found-orbit"></span><span class="noventix-not-found-code">410</span><span class="noventix-not-found-dot"></span></div><h1 id="gone-title">این محتوا برای همیشه حذف شده است.</h1><p>این صفحه پیش‌تر در دسترس بود و اکنون به‌طور کامل از انتشار خارج شده است. از یکی از مسیرهای زیر ادامه بده.</p><div class="noventix-not-found-actions">';
    linkto('courses','مشاهدهٔ دوره‌ها','btn btn-primary');
    linkto('projects','پروژه‌های عملی','btn btn-outline');
    echo '</div></section></main>';
    foot_page();
}

/* Sections that can be swapped in place by the client-side navigation layer.
   A section belongs here only when its markup is self-contained: no extra
   stylesheet or script tag, and no inline script. Sections that pull their own
   assets (workspace, darycheh, challenges, projects) stay out and are always
   loaded as a full page, so nothing silently loses its behaviour. */
const PANEL_SPA_SECTIONS = ['','profile','learning','community','nova','subscription','gamification','gamification/progress','activity','settings'];

function panel_nav_groups(array $me): array {
    $role=$me['role'];
    $groups=[
        'فضای یادگیری'=>['dashboard'=>'نمای کلی','dashboard/learning'=>'مسیر یادگیری','dashboard/projects'=>'پروژه‌ها','dashboard/challenges'=>'چالش‌ها'],
        'ابزارها'=>['dashboard/workspace'=>'میزکار پایتون','dashboard/darycheh'=>'دریچه','dashboard/nova'=>'Nova AI'],
        'جامعه و پشتیبانی'=>['dashboard/community'=>'انجمن','messages'=>'پیام‌ها','dashboard/help'=>'مرکز راهنما','dashboard/support'=>'پشتیبانی'],
        'حساب من'=>['dashboard/profile'=>'پروفایل','member/'.$me['id']=>'پروفایل مهارتی','dashboard/gamification'=>'دستاوردهای من','dashboard/gamification/progress'=>'پیشرفت من','dashboard/activity'=>'فعالیت و Streak','dashboard/subscription'=>'اشتراک','dashboard/settings'=>'تنظیمات'],
    ];
    if (!COMMERCE_ENABLED) {
        foreach ($groups as $title=>$group) {
            unset($groups[$title]['dashboard/subscription']);
            if (!$groups[$title]) unset($groups[$title]);
        }
    }
    return $groups;
}

/* The label shown in the top bar for the current path. Shared by the full page
   and the partial response so the breadcrumb can never disagree with the page. */
function panel_section_label(string $path): string {
    global $me;
    if ($path==='dashboard' || $path==='') return 'نمای کلی';
    if ($path==='dashboard/help' || str_starts_with($path,'dashboard/help/')) return 'مرکز راهنما';
    if ($path==='dashboard/support/new') return 'تیکت جدید';
    if ($path==='dashboard/community/new') return 'ایجاد پست';
    if (str_starts_with($path,'dashboard/support/t/')) return 'مکالمهٔ پشتیبانی';
    foreach (panel_nav_groups($me) as $group) foreach ($group as $href=>$label) if ($path===$href) return $label;
    return 'پنل من';
}

function panel_nav(): void {
    global $me,$path;
    $role=$me['role'];
    if ($role==='admin') { admin_nav(); return; }
    $items=$role==='admin'
        ? ['dashboard'=>'Overview','dashboard/users'=>'کاربران','dashboard/users-new'=>'کاربران جدید','dashboard/courses'=>'Courses & Lessons','dashboard/catalog'=>'پروژه‌ها','dashboard/challenges'=>'چالش‌ها','dashboard/subscriptions'=>'اشتراک‌ها','dashboard/payments'=>'پرداخت‌ها','dashboard/community'=>'Community','dashboard/support'=>'پشتیبانی','dashboard/announcements'=>'اعلان‌ها','dashboard/gamification'=>'Gamification','dashboard/analytics'=>'Analytics','dashboard/content'=>'Content','dashboard/glossary'=>'واژه‌نامه','dashboard/profile'=>'پروفایل','dashboard/settings'=>'System Settings']
        : ['dashboard'=>'نمای کلی','dashboard/learning'=>'مسیر یادگیری','dashboard/projects'=>'پروژه‌ها','dashboard/challenges'=>'چالش‌ها','dashboard/community'=>'انجمن','messages'=>'پیام‌ها','dashboard/nova'=>'Nova AI','dashboard/subscription'=>'اشتراک','dashboard/support'=>'پشتیبانی','dashboard/gamification'=>'دستاوردهای من','dashboard/gamification/progress'=>'پیشرفت من','dashboard/activity'=>'فعالیت و Streak','dashboard/profile'=>'پروفایل','dashboard/settings'=>'تنظیمات'];
    $items['dashboard/workspace']='میزکار پایتون';
    $items['dashboard/darycheh']='دریچه';
    if ($role!=='admin') $items['dashboard/help']='مرکز راهنما';
    if ($role!=='admin') $items['member/'.$me['id']]='پروفایل مهارتی';
    if ($role==='admin') {
        $items['dashboard/workspace-templates']='تمرین‌های پایتون';
        $items['dashboard/darycheh-manage']='مدیریت سناریوهای دریچه';
    }
    if (!COMMERCE_ENABLED) unset($items['dashboard/subscription'],$items['dashboard/subscriptions'],$items['dashboard/payments']);
    // Grouped navigation. A group only renders the destinations that survived
    // the feature flags above, so no link ever points at a disabled section.
    $groups=panel_nav_groups($me);
    $icons=[
        'dashboard'=>'grid','dashboard/learning'=>'route','dashboard/projects'=>'folder','dashboard/challenges'=>'flag',
        'dashboard/workspace'=>'terminal','dashboard/darycheh'=>'window','dashboard/nova'=>'spark',
        'dashboard/community'=>'users','messages'=>'mail','dashboard/support'=>'lifebuoy','dashboard/help'=>'note',
        'dashboard/profile'=>'user','dashboard/gamification'=>'award','dashboard/gamification/progress'=>'chart','dashboard/activity'=>'calendar',
        'dashboard/subscription'=>'card','dashboard/settings'=>'gear','member/'.$me['id']=>'badge',
    ];
    $current=panel_section_label($path);
    $roleLabel=$role==='owner'?'مالک پلتفرم':'دانش‌آموز';
    echo '<aside class="sidebar pn-side" id="panel-sidebar"><div class="pn-side__head"><a class="pn-brand" href="/"><img src="/assets/favicon.webp" alt="" width="40" height="40"><span class="pn-brand__text"><strong lang="en" dir="ltr">Noventix</strong><small>'.($role==='owner'?'فضای مالک':'فضای یادگیری').'</small></span></a><button class="pn-collapse" type="button" data-pn-collapse aria-label="جمع کردن منو" aria-expanded="true">'.panel_icon('chevron',18).'</button></div><nav class="pn-nav" aria-label="ناوبری پنل">';
    foreach ($groups as $title=>$group) {
        $links='';
        foreach ($group as $href=>$label) {
            if (!isset($items[$href])) continue;
            $active=$path===$href;
            $links.='<a class="pn-nav__item'.($active?' is-active':'').($path!==''&&str_starts_with($path,$href.'/')?' is-parent':'').'" href="'.h(url($href)).'"'.($active?' aria-current="page"':'').' title="'.h($label).'"><span class="pn-nav__icon">'.panel_icon($icons[$href] ?? 'grid',20).'</span><span class="pn-nav__text">'.h($label).'</span></a>';
        }
        if ($links==='') continue;
        echo '<div class="pn-nav__group"><span class="pn-nav__label">'.h($title).'</span>'.$links.'</div>';
    }
    echo '</nav><div class="pn-side__foot"><a class="pn-side__link" href="/"><span>مشاهدهٔ سایت</span>'.panel_icon('external',18).'</a>';
    form_start('logout');
    echo '<button type="submit" class="pn-side__logout">'.panel_icon('logout',18).'<span>خروج از حساب</span></button></form></div></aside>';
    // Level, XP and the notification bell: three compact controls between the
    // page title and the account block. The account, the site link and every
    // divider stay where they were.
    echo '<div class="panel-body"><header class="panel-top"><button type="button" class="panel-menu" aria-label="باز کردن فهرست پنل" aria-expanded="false" aria-controls="panel-sidebar">☰</button><div class="pn-crumb"><span>پنل من</span><strong>'.h($current).'</strong></div><div class="pn-top-actions">';
    linkto('', 'مشاهدهٔ سایت', 'pn-top-link');
    gamification_header_controls($me);
    echo '<div class="pn-account"><span class="panel-avatar">'.h(mb_substr($me['name'] ?: $me['phone'],0,1)).'</span><div><strong>'.h($me['name'] ?: 'کاربر Noventix').'</strong><span>'.h($roleLabel).'</span></div></div></div></header><div class="pn-progress" data-pn-progress hidden aria-hidden="true"><span></span></div>';
}

/* True when the browser asked for the content region only. The header is the
   only signal, so a plain link or a bookmark always gets the full page. */
function panel_partial_request(): bool {
    return ($_SERVER['REQUEST_METHOD'] ?? 'GET')==='GET' && ($_SERVER['HTTP_X_NOVENTIX_PARTIAL'] ?? '')==='1';
}

/* Tells the client this destination cannot be swapped in place; it should load
   the real page instead. Used for sections that carry their own assets and for
   the admin console, which has a different shell. */
function panel_partial_refuse(string $path): void {
    http_response_code(409);
    header('X-Noventix-Full: 1');
    header('X-Noventix-Location: '.rawurlencode(url($path)));
}

/* The asynchronous counterpart of the dashboard branch in route(): it renders
   the same panel() body, so there is one implementation of every section. The
   caller has already run the same authentication and authorisation checks. */
function panel_partial(string $sub): void {
    global $path;
    ob_start();
    notice();
    $flash=ob_get_clean();
    ob_start();
    panel($sub);
    $html=ob_get_clean();
    // Flash messages belong inside the swapped region, right after <main>.
    if ($flash!=='') {
        $open=strpos($html,'>');
        if ($open!==false) $html=substr($html,0,$open+1).$flash.substr($html,$open+1);
    }
    header('Content-Type: text/html; charset=utf-8');
    header('X-Noventix-Title: '.rawurlencode(panel_section_label($path)));
    header('X-Noventix-Path: '.rawurlencode($path));
    echo $html;
}
function admin_nav(): void {
    global $me,$path;
    $groups=[
        'مدیریت'=>['dashboard'=>'نمای کلی','dashboard/users'=>'کاربران','dashboard/users-new'=>'ثبت‌نام‌های جدید','dashboard/analytics'=>'آمار و گزارش‌ها'],
        'آموزش و محتوا'=>['dashboard/courses'=>'دوره‌ها و درس‌ها','dashboard/catalog'=>'پروژه‌ها','dashboard/challenges'=>'چالش‌ها','dashboard/workspace-templates'=>'تمرین‌های پایتون','dashboard/darycheh-manage'=>'سناریوهای دریچه','dashboard/content'=>'محتوا','dashboard/glossary'=>'واژه‌نامه'],
        'ارتباط با کاربران'=>['dashboard/community'=>'انجمن','dashboard/support'=>'پشتیبانی','dashboard/messages'=>'پیام‌های تماس','dashboard/announcements'=>'اعلان‌ها'],
        'حساب و ابزارها'=>['dashboard/workspace'=>'میزکار پایتون','dashboard/darycheh'=>'دریچه','dashboard/gamification'=>'دستاوردها و پیشرفت','dashboard/profile'=>'پروفایل من','dashboard/settings'=>'تنظیمات سامانه'],
    ];
    if (COMMERCE_ENABLED) $groups['امور مالی']=['dashboard/subscriptions'=>'اشتراک‌ها','dashboard/payments'=>'پرداخت‌ها'];
    $current='مدیریت';
    foreach ($groups as $items) foreach ($items as $href=>$label) if ($path===$href || ($href!=='dashboard' && str_starts_with($path,$href.'/'))) $current=$label;
    echo '<a class="admin-skip" href="#admin-main">رفتن به محتوای اصلی</a><aside class="sidebar" id="admin-sidebar"><a class="panel-brand" href="/"><img src="/assets/favicon.webp" alt="" width="42" height="42"><span lang="en" dir="ltr">Noventix</span></a><div class="sidebar-caption">پنل مدیریت</div><nav aria-label="ناوبری مدیریت">';
    foreach ($groups as $title=>$items) {
        echo '<div class="admin-nav-group"><span class="admin-nav-label">'.h($title).'</span>';
        foreach ($items as $href=>$label) {
            $active=$path===$href || ($href!=='dashboard' && str_starts_with($path,$href.'/'));
            echo '<a href="'.h(url($href)).'"'.($active?' class="selected" aria-current="page"':'').'><span class="admin-nav-mark" aria-hidden="true"></span>'.h($label).'</a>';
        }
        echo '</div>';
    }
    echo '</nav><div class="sidebar-bottom"><a href="/">مشاهدهٔ سایت ↗</a>';
    form_start('logout');
    echo '<button type="submit" class="text-button">خروج از حساب</button></form></div></aside><div class="panel-body"><header class="panel-top"><button type="button" class="panel-menu" aria-label="باز و بسته کردن منوی مدیریت" aria-expanded="false" aria-controls="admin-sidebar">☰</button><div class="admin-breadcrumb"><span>مدیریت پلتفرم</span><strong>'.h($current).'</strong></div><div class="admin-account"><div><strong>'.h($me['name'] ?: 'مدیر').'</strong><span>مدیر پلتفرم</span></div><span class="panel-avatar">'.h(mb_substr($me['name'] ?: 'م',0,1)).'</span></div></header>';
}
function admin_overview(): void {
    global $me;
    echo '<section class="admin-welcome"><div><span class="eyebrow">مرکز مدیریت نوونتیکس</span><h1>سلام، '.h($me['name'] ?: 'مدیر').' </h1><p>کاربران، محتوای آموزشی و ارتباطات پلتفرم را از اینجا مدیریت کنید.</p></div>';
    linkto('dashboard/users','مدیریت کاربران','btn btn-primary');
    echo '</section><div class="stat-grid">';
    $stats=[['کل کاربران','SELECT COUNT(*) FROM users','dashboard/users','حساب ثبت‌شده'],['دوره‌های آموزشی','SELECT COUNT(*) FROM courses','dashboard/courses','دوره در سامانه'],['گفت‌وگوهای انجمن','SELECT COUNT(*) FROM community_posts','dashboard/community','گفت‌وگوی ثبت‌شده'],['پیام‌های تماس','SELECT COUNT(*) FROM contact_messages','dashboard/messages','پیام دریافتی']];
    foreach ($stats as [$label,$sql,$href,$hint]) echo '<a class="stat-card" href="'.h(url($href)).'"><span>'.h($label).'</span><strong>'.fa((int)q($sql)->fetchColumn()).'</strong><small>'.h($hint).' <span aria-hidden="true">←</span></small></a>';
    echo '</div><section class="panel-card"><div class="admin-section-title"><div><span class="eyebrow">دسترسی سریع</span><h2>کارهای روزمرهٔ مدیریت</h2></div><span class="pill">مدیریت پلتفرم</span></div><div class="admin-shortcuts">';
    foreach ([['dashboard/courses','دوره‌ها و درس‌ها','بررسی و مدیریت محتوای آموزشی'],['dashboard/users-new','ثبت‌نام‌های جدید','مشاهدهٔ تازه‌ترین اعضای پلتفرم'],['dashboard/support','پشتیبانی کاربران','بررسی درخواست‌ها و تیکت‌ها'],['dashboard/announcements','اعلان‌ها','اطلاع‌رسانی به یادگیرندگان'],['dashboard/analytics','آمار و گزارش‌ها','مرور داده‌های فعالیت پلتفرم'],['dashboard/glossary','واژه‌نامه','مدیریت واژه‌ها و مفاهیم آموزشی']] as [$href,$label,$hint]) echo '<a href="'.h(url($href)).'"><strong>'.h($label).'<span aria-hidden="true">←</span></strong><span>'.h($hint).'</span></a>';
    echo '</div></section>';
}
function clamp(int $min,int $cur,int $max=99): int { return max($min,min($cur,$max)); }
function pager(int $total,int $perPage,string $base,string $query=''): void {
    $pages=max(1,(int)ceil($total/$perPage)); if ($pages<2) return;
    $page=clamp(1,(int)($_GET['page'] ?? 1),$pages);
    echo '<nav class="pager" aria-label="صفحه‌بندی">';
    if ($page>1) echo '<a href="'.h(url($base.'?page='.($page-1).$query)).'">صفحه قبل</a>'; else echo '<span class="is-disabled">صفحه قبل</span>';
    echo '<span>صفحه '.fa($page).' از '.fa($pages).'</span>';
    if ($page<$pages) echo '<a href="'.h(url($base.'?page='.($page+1).$query)).'">صفحه بعد</a>'; else echo '<span class="is-disabled">صفحه بعد</span>';
    echo '</nav>';
}
function foot_page(bool $panel=false): void {
    if ($panel) { echo '</div></body></html>'; return; }
    echo '<footer class="footer" dir="rtl"><div class="container footer-shell"><div class="footer-main"><div class="footer-intro"><a href="'.h(url('')).'" class="footer-brand" aria-label="Noventix، صفحه اصلی"><img class="footer-mark" src="/assets/noventix-logo.webp?v=2" alt="Noventix" width="64" height="64"><span class="footer-brand-name" lang="en" dir="ltr">Noventix</span></a><p>یادگیری پروژه‌محور پایتون و هوش مصنوعی به زبان فارسی؛ از فهم مفهوم تا ساختن پروژه.</p><p class="footer-message">هر مفهوم، یک قدم برای ساختن بهتر</p></div><nav class="footer-links" aria-label="راهنمای پایین صفحه"><section class="footer-column"><h2>یادگیری و منابع</h2>';
    linkto('articles','مقاله‌های آموزشی'); if (in_array(FREE_COURSE_SLUG,array_column(published_courses(),'slug'),true)) linkto('course/'.FREE_COURSE_SLUG,'دوره‌ها'); linkto('cart','سبد خرید'); linkto('projects','پروژه‌های عملی'); linkto('glossary','واژه‌نامهٔ هوش مصنوعی'); linkto('community','انجمن یادگیری');
    echo '</section><section class="footer-column"><h2>دربارهٔ نوونتیکس</h2>';
    linkto('about','دربارهٔ ما'); linkto('learners','شهر برنامه‌نویس‌ها'); linkto('courses#plans','پلن‌ها و امکانات');
    echo '</section><section class="footer-column"><h2>ارتباط و راهنما</h2>';
    linkto('contact','تماس با ما'); linkto('help','مرکز راهنما'); linkto('dashboard/support','پشتیبانی حساب');
    echo '<div class="footer-socials"><a href="https://instagram.com/noventix.ir" lang="en" dir="ltr">Instagram</a><a href="https://t.me/noventix_ir" lang="en" dir="ltr">Telegram</a><a href="https://www.aparat.com/noventix.ir">آپارات</a></div></section></nav></div><div class="footer-bottom"><div class="footer-trust">'."<a referrerpolicy='origin' target='_blank' href='https://trustseal.enamad.ir/?id=8641030&Code=P20i20MkqQZQ188j2OBeA3QHoZHurpL1'><img referrerpolicy='origin' src='https://trustseal.enamad.ir/logo.aspx?id=8641030&Code=P20i20MkqQZQ188j2OBeA3QHoZHurpL1' alt='' style='cursor:pointer' code='P20i20MkqQZQ188j2OBeA3QHoZHurpL1'></a>".'</div><small>© '.fa(date('Y')).' نوونتیکس؛ تمامی حقوق محفوظ است.</small><nav class="footer-bottom-links" aria-label="قوانین استفاده">';
    linkto('terms','قوانین و مقررات'); linkto('privacy','حریم خصوصی');
    echo '</nav></div></div></footer></body></html>';
}
/* One flash card, floating under the header. Public pages and the messages page
   share it: the message is never written into the page flow, so it cannot push
   the content down or take the full width. */
function flash_card(string $text,string $kind='success'): string {
    $kind=in_array($kind,['success','error','info'],true) ? $kind : 'success';
    // The tone mark leads on the right, the same as the panel's toast, so the
    // first thing a reader sees is how the action ended.
    $icons=['success'=>'✓','error'=>'!','info'=>'i'];
    return '<div class="site-flash" data-site-flash><div role="status" class="notice '.h($kind).'"><span class="site-flash__icon" aria-hidden="true">'.($icons[$kind] ?? 'i').'</span><span class="site-flash__text">'.h($text).'</span><button type="button" class="site-flash__close" data-site-flash-close aria-label="بستن اعلان">×</button></div></div>';
}
function notice(): void {
    if (empty($_SESSION['flash'])) return;
    $f=$_SESSION['flash']; unset($_SESSION['flash']);
    $kind=in_array($f['kind'] ?? '',['success','error','info'],true) ? $f['kind'] : 'success';
    // Inside the panel the flash is one toast in the shared stack; everywhere
    // else it is the same small card, floating in the same place.
    if (!empty($GLOBALS['panel_shell'])) {
        echo '<div class="pn-toast-region" data-pn-toast-region aria-live="polite" aria-relevant="additions">';
        echo pn_toast_item((string)$f['text'],$kind);
        echo '</div>';
        return;
    }
    echo flash_card((string)$f['text'],$kind);
}
function pn_toast_item(string $text,string $kind='success'): string {
    $icons=['success'=>'✓','error'=>'!','info'=>'i'];
    $labels=['success'=>'انجام شد','error'=>'انجام نشد','info'=>'اطلاع'];
    return '<div class="pn-toast-item pn-toast-'.h($kind).'" role="status" data-pn-toast-item><span class="pn-toast-icon" aria-hidden="true">'.($icons[$kind] ?? 'i').'</span><div class="pn-toast-body"><strong>'.h($labels[$kind] ?? 'اطلاع').'</strong><p>'.h($text).'</p></div><button class="pn-toast-close" type="button" data-pn-toast-close aria-label="بستن اعلان">×</button></div>';
}
function section_header(string $eyebrow,string $title,string $body=''): void { echo '<div class="section-header"><span class="eyebrow">'.h($eyebrow).'</span><h2>'.h($title).'</h2>'; if ($body) echo '<p>'.h($body).'</p>'; echo '</div>'; }
function plan_is_available(string $id): bool {
    if ($id==='free') return true;
    return plan_is_purchasable($id);
}
function available_plan_ids(): array {
    return array_values(array_filter(array_keys(PLANS),static fn(string $id): bool=>plan_is_available($id)));
}
function upcoming_plan_cards(): void {
    echo '<div class="upcoming-plans">';
    foreach (['free','pro'] as $id) {
        $p=PLANS[$id];
        echo '<article class="upcoming-plan plan-'.h($id).'" aria-label="پلن '.h($p['name']).'">';
        echo '<span class="eyebrow">'.h($p['tag']).'</span><h2>پلن '.h($p['name']).'</h2><p class="plan-description">'.h($p['summary']).'</p><ul class="plan-focus">';
        foreach (array_slice(plan_features($id),0,3) as $item) echo '<li>'.h($item).'</li>';
        echo '</ul><div class="plan-price">'.($p['price']?money((int)$p['price']):'رایگان').'<small>'.($p['price']?'/ '.plan_period_label():'برای همیشه').'</small></div>';
        plan_cta($id,$id==='pro',$GLOBALS['me'] ?? null);
        echo '</article>';
    }
    echo '</div>';
}
// The CTA a plan card shows depends on who is looking and what they already
// have: a guest is invited to register, an active Pro sees it as current, a
// lapsed Pro is invited to renew, and everyone else can upgrade.
function plan_cta(string $id,bool $featured,?array $viewer): void {
    $state=$viewer ? entitlement_subscription_state($viewer) : null;
    $current=$state['state'] ?? null;
    if ($id==='free') {
        // "Current" only when the account's effective plan really is free and a
        // subscription (or none) is not a lapsed Pro, which reads as expired.
        if ($state && $state['plan']==='free' && $current!=='expired') { echo '<span class="pricing-cta-note btn btn-outline full" aria-disabled="true">پلن فعلی شما</span>'; return; }
        linkto($viewer?'dashboard/subscription':'register',$viewer?'ورود به پنل من':'ساخت حساب رایگان','btn btn-outline full');
        return;
    }
    if ($current==='pro_active' && ($state['plan'] ?? null)==='pro') { echo '<span class="pricing-cta-note btn btn-outline full" aria-disabled="true">پلن فعلی شما</span>'; return; }
    if ($current==='expired' && $state && ($state['expired']['plan'] ?? '')==='pro') { linkto('courses#plans','تمدید پلن پرو','btn btn-primary full'); return; }
    if (plan_is_available($id)) plan_purchase_button($id,'btn '.($featured?'btn-primary':'btn-outline').' full','ارتقا به این پلن');
    else linkto('courses#plans','دیدن جزئیات پلن','btn btn-outline full');
}
/* The plan cards are shared by the dashboard and the courses page. The dark
 * variant is the one the courses page shows; it carries only what the plan
 * table can prove: name, price, one-line description, four real features and
 * the CTA that matches the viewer's state. */
function plan_cards(bool $short=false,string $variant='light'): void {
    global $me;
    $available=available_plan_ids();
    if ($variant==='dark') {
        echo '<div class="plans-band__grid">';
        foreach ($available as $id) {
            $p=PLANS[$id];
            $featured=$id==='pro';
            echo '<article class="planx'.($featured?' planx--pro':'').'" data-plan="'.h($id).'">';
            echo '<h3 class="planx__name">'.h($p['name']).'</h3>';
            echo '<p class="planx__price">'.($p['price']?money((int)$p['price']):'رایگان').($p['price']?'<small>تومان / هر '.plan_period_label().'</small>':'<small>برای همیشه</small>').'</p>';
            echo '<p class="planx__desc">'.h($p['summary']).'</p>';
            echo '<ul class="planx__list">';
            foreach (array_slice(plan_features($id),0,4) as $feature) echo '<li>'.h($feature).'</li>';
            echo '</ul>';
            echo '<div class="planx__cta">';
            plan_cta($id,$featured,$me ?? null);
            echo '</div></article>';
        }
        echo '</div>';
        return;
    }
    echo '<div class="pricing-grid pricing-grid-active">';
    foreach ($available as $id) {
        $p=PLANS[$id];
        $featured=$id==='pro';
        echo '<article class="price-card '.($featured?'featured':'').'" data-plan="'.h($id).'"'.($featured?' aria-label="پیشنهاد ما"':'').'><div class="card-top"><span class="pill">'.h($p['tag']).'</span>'.($featured?'<span class="popular">پیشنهاد ما</span>':'').'</div><h3>'.h($p['name']).'</h3><p class="muted">'.h($p['summary']).'</p><div class="price">'.($p['price']?money($p['price']):'رایگان').'<small>'.($p['price']?'/ '.plan_period_label():'برای همیشه').'</small></div><div class="card-divider"></div><ul class="check-list">';
        $features=plan_features($id);
        foreach (array_slice($features,0,$short?3:count($features)) as $feature) echo '<li>'.h($feature).'</li>';
        echo '</ul>';
        if (!$short) { $limits=plan_limits($id); echo '<div class="plan-limits"><span class="eyebrow">سقف دقیق این پلن</span><table><tbody>'; foreach ($limits as [$label,$value]) echo '<tr><th scope="row">'.h($label).'</th><td>'.h($value).'</td></tr>'; echo '</tbody></table></div>'; }
        plan_cta($id,$featured,$me ?? null);
        echo '</article>';
    }
    echo '</div>';
}
// The plans section and its comparison table are built by the courses page
// module. This wrapper stays so any caller that only wants the plans still gets
// the same sections in the same order.
function plan_section(): void {
    courses_plans_section();
    courses_comparison_section();
}
function community_post_controls(array $post,?array $viewer,string $returnTo): void {
    $id=(int)$post['id'];
    $likes=(int)q("SELECT COUNT(*) FROM post_reactions WHERE post_id=? AND kind='like'",[$id])->fetchColumn();
    $liked=$viewer && (bool)q("SELECT 1 FROM post_reactions WHERE post_id=? AND user_id=? AND kind='like'",[$id,$viewer['id']])->fetchColumn();
    $icon='<svg viewBox="0 0 24 24" width="22" height="22" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M20.8 4.6a5.5 5.5 0 0 0-7.8 0L12 5.7l-1.1-1.1a5.5 5.5 0 0 0-7.8 7.8L12 21l8.8-8.6a5.5 5.5 0 0 0 0-7.8Z"/></svg>';
    echo '<div class="post-actions">';
    if ($viewer) {
        form_start('community/react','react-form');
        echo '<input type="hidden" name="post_id" value="'.$id.'"><input type="hidden" name="kind" value="like"><input type="hidden" name="active" value="'.($liked?'0':'1').'"><input type="hidden" name="return_to" value="'.h($returnTo).'"><button class="heart-button'.($liked?' is-liked':'').'" aria-pressed="'.($liked?'true':'false').'" aria-label="'.($liked?'برداشتن پسند از پست':'پسندیدن پست').'">'.$icon.'<span>'.fa($likes).'</span></button></form>';
    } else echo '<a class="heart-button" href="'.h(url('login')).'" aria-label="برای پسندیدن پست وارد شوید">'.$icon.'<span>'.fa($likes).'</span></a>';
    if ($viewer && ((int)$viewer['id']===(int)$post['user_id'] || $viewer['role']==='admin')) {
        echo '<details class="post-delete"><summary>حذف پست</summary><p>این پست از فید و پروفایل خارج می‌شود؛ نظرات و پاسخ‌ها برای حفظ گفت‌وگو می‌مانند.</p>';
        form_start('community/delete','stack-form');
        echo '<input type="hidden" name="post_id" value="'.$id.'"><input type="hidden" name="return_to" value="'.h($returnTo).'"><label class="delete-confirm"><input type="checkbox" name="confirm" value="delete" required> حذف پست را تأیید می‌کنم</label><button class="btn btn-danger">حذف پست</button></form></details>';
    }
    echo '</div>';
}

/* Cover artwork per catalogue key, shared by every place that renders a project
 * card. The catalogue's own `key` is the join, not the array index, so inserting
 * or reordering a project can never hand it another project's image. The second
 * value lists the formats stored in public/assets for that slug, best first; the
 * last one is the <img> source every browser can decode. A key with no entry
 * keeps the generated visual instead. */
function project_covers(): array {
    static $covers=null;
    return $covers ??= [
        'calculator'=>['house-price-regression',['webp','jpg']],
        'grades'=>['multiclass-flower-classification',['webp','jpg']],
        'sales'=>['diabetes-risk-classification',['webp','jpg']],
        'cleaning'=>['sentiment-analysis',['webp','jpg']],
        'advanced-sales'=>['flight-delay-prediction',['webp','jpg']],
        'weather'=>['weather-temperature-forecast',['webp','jpg']],
        'housing'=>['housing-price-prediction',['webp','jpg']],
        'iris'=>['iris-flower-classification',['webp','jpg']],
        'diabetes'=>['project-nine-neural-network',['webp','jpg']],
        'flights'=>['flight-delay-analysis',['webp','jpg']],
        'sentiment'=>['sentiment-classification',['webp','jpg']],
        'pipeline'=>['machine-learning-pipeline',['webp','jpg']],
        'py-hello'=>['python-welcome-card',['jpg']],
        'py-receipt'=>['python-shopping-receipt',['jpg']],
        'py-temperature'=>['python-temperature-converter',['jpg']],
        'py-conditions'=>['python-grade-conditions',['jpg']],
        'py-loops'=>['python-even-numbers',['jpg']],
        'py-lists'=>['python-measurement-summary',['jpg']],
        'py-strings'=>['python-word-count',['jpg']],
        'py-search'=>['python-book-search',['jpg']],
        'py-dictionary'=>['python-inventory',['jpg']],
        'py-functions'=>['python-cart-discount',['jpg']],
        'py-boolean'=>['python-boolean-rules',['jpg']],
        'py-sets'=>['python-unique-participants',['jpg']],
        'py-reports'=>['python-class-report',['jpg']],
        'py-unicode'=>['python-unicode-id',['jpg']],
        'py-csv'=>['python-csv-sales',['jpg']],
        'py-json'=>['python-json-settings',['jpg']],
        'py-paths'=>['python-file-extensions',['jpg']],
        'py-exceptions'=>['python-safe-number',['jpg']],
        'py-dates'=>['python-deadline-days',['jpg']],
        'py-statistics'=>['python-study-statistics',['jpg']],
        'py-decimal'=>['python-decimal-invoice',['jpg']],
        'py-testing'=>['python-prime-testing',['jpg']],
        'py-numpy'=>['python-numpy-report',['jpg']],
        'py-pandas'=>['python-pandas-expenses',['jpg']],
        'py-password-audit'=>['password-strenght-checker',['webp']],
        'py-sales-tax'=>['shopping-cart-tax-calculater',['webp']],
        'py-text-cleaner'=>['name-list-cleaner',['webp']],
        'py-scoreboard'=>['score-ranking',['webp']],
        'py-frequency-table'=>['tag_frequency_table',['webp']],
        'py-api-payload'=>['signup_payload_validator',['webp']],
        'py-report-builder'=>['performance_report_generator',['webp']],
        'py-task-report'=>['task_status_report',['webp']],
        'py-text-insights'=>['text_statistics_analyzer',['webp']],
        'py-gradebook'=>['weighted_class_grade_report',['webp']],
        'py-csv-pivot'=>['pure_python_pivot_table',['webp']],
        'py-text-adventure'=>['text_based_state_machine_game',['webp']],
        'py-modular-toolkit'=>['multi_module_utility',['webp']],
        'ml-score-regression'=>['student_final_grade_prediction',['webp']],
        'ml-spam-detection'=>['spam_message_detection',['webp']],
        'ml-product-quality'=>['product_quality_classification',['webp']],
        'ml-product-clusters'=>['product_clustering',['webp']],
        'ml-pca-housing'=>['pca_dimensionality_reduction',['webp']],
        'ml-anomaly-machines'=>['sensor_anomaly_detection',['webp']],
        'ml-unlabeled-structure'=>['unsupervised_data_discovery',['webp']],
        'ml-semi-supervised'=>['semi_supervised_classification',['webp']],
        'da-sales-report'=>['store_sales_analysis',['webp']],
        'da-budget-review'=>['revenue_expense_analysis',['webp']],
        'da-product-performance'=>['product_performance_analysis',['webp']],
        'da-time-trends'=>['time_series_trend_analysis',['webp']],
        'da-outlier-audit'=>['outlier_detection',['webp']],
        'da-correlation-map'=>['variable_correlation_analysis',['webp']],
        'da-joined-revenue'=>['multi_table_data_analysis',['webp']],
        'da-transport-ops'=>['transportation_data_analysis',['webp']],
        'da-public-health'=>['public_health_data_analysis',['webp']],
        'da-demographics'=>['population_data_analysis',['webp']],
        'da-finance-risk'=>['small_financial_data_analysis',['webp']],
        'py-budget-ledger'=>['income_expense_tracker',['webp']],
        'py-inventory-alerts'=>['inventory_expiry_alert',['webp']],
        'py-library-oop'=>['library_late_fee',['webp']],
        'py-expression-engine'=>['math_expression_evaluator',['webp']],
        'py-local-index'=>['local_search_index',['webp']],
        'py-budget-check'=>['monthly-budget-tracker',['webp']],
        'py-expenses'=>['monthly-expence-summery',['webp']],
        'py-contacts-dedupe'=>['contact_book_cleaner',['webp']],
        'py-date-range'=>['date-range-day-counter',['webp']],
        'ml-churn-classification'=>['customer_churn_prediction',['webp']],
        'ml-loan-default'=>['loan_default_risk_prediction',['webp']],
        'ml-health-classification'=>['health_risk_classification',['webp']],
        'ml-salary-regression'=>['employee_salary_prediction',['webp']],
        'ml-customer-segments'=>['customer_segmentation_kmeans',['webp']],
        'ml-demand-forecast'=>['daily_energy_consumption_prediction',['webp']],
        'ml-cluster-compare'=>['clustering_methods_comparison',['webp']],
        'ml-ensemble'=>['ensemble_learning',['webp']],
        'ml-feature-selection'=>['feature_selection',['webp']],
        'ml-full-pipeline'=>['end_to_end_machine_learning_pipeline',['webp']],
        'da-customer-behavior'=>['customer_behavior_analysis',['webp']],
        'da-study-outcomes'=>['educational_data_analysis',['webp']],
        'da-missing-data'=>['missing_data_cleaning',['webp']],
        'da-duplicate-rows'=>['duplicate_data_management',['webp']],
        'da-descriptive-stats'=>['descriptive_statistical_analysis',['webp']],
        'da-business-kpis'=>['business_performance_analysis',['webp']],
        'da-analysis-report'=>['analytical_report_creation',['webp']],
        'da-end-to-end'=>['comprehensive_data_analysis',['webp']],
        'py-log-parser'=>['report_level_counter',['webp']],
        'ml-doc-clusters'=>['text_document_clustering',['webp']],
        'ml-basket-rules'=>['market-basket-analysis',['webp']],
    ];
}
function project_cover(int $index): ?array {
    return project_covers()[(string)(PROJECTS[$index]['key'] ?? '')] ?? null;
}

// Nine cards a page: three rows of three, the grid's own shape.
const PROJECTS_PER_PAGE=9;

function project_card_markup(int $i,array $p,?array $cover,string $extraClass=''): string {
    $picture='';
    if ($cover) {
        [$slug,$formats]=$cover;
        $fallback=$formats[array_key_last($formats)];
        $sources='';
        foreach (array_slice($formats,0,-1) as $format) $sources.='<source srcset="/assets/'.h($slug).'.'.h($format).'" type="image/'.h($format).'">';
        // The card names the project in its own heading, so the cover is
        // decorative artwork and carries no alt text of its own.
        $picture='<picture>'.$sources.'<img src="/assets/'.h($slug).'.'.h($fallback).'" alt="" loading="lazy" decoding="async"></picture>';
    }
    $figure='<div class="project-visual visual-'.($i%4).($cover?' has-project-image':'').'">'.$picture.'<span class="visual-number">'.fa(str_pad((string)($i+1),2,'0',STR_PAD_LEFT)).'</span>'.($cover?'':'<span class="visual-glyph">'.(['{ }','◈','◇','⌘'][$i%4]).'</span>').'<span class="visual-label">'.h(strtoupper($p['topic'])).'</span></div>';
    return '<article class="project-card'.($extraClass?' '.$extraClass:'').'">'.$figure.'<div class="project-info"><div class="meta-row"><span class="pill">'.h($p['topic']).'</span><span>'.h($p['level']).'</span></div><h3>'.h($p['title']).'</h3><p>'.h($p['description']).'</p><div class="project-bottom"><span dir="ltr">'.h($p['skills']).'</span><a href="'.h(url('project/'.$i)).'" aria-label="مشاهده پروژه '.h($p['title']).'">مشاهده پروژه ←</a></div></div></article>';
}
function project_cards(?int $limit=null,int $offset=0): void {
    echo '<div class="project-grid">';
    foreach (array_slice(PROJECTS,$offset,$limit,true) as $i=>$p) echo project_card_markup($i,$p,project_cover($i));
    echo '</div>';
}

/* The catalogue paginates on the server: only the current page's nine cards are
 * rendered, and every control is a plain GET link the browser can cache, share
 * and follow without a second request. */
function project_page_number(): int {
    $raw=$_GET['page'] ?? null;
    $page=is_string($raw) ? filter_var($raw,FILTER_VALIDATE_INT) : false;
    return $page===false || $page<1 ? 1 : $page;
}
// Page one is the bare catalogue URL, so no query string is built for it.
function project_page_url(int $page): string {
    $params=$_GET;
    unset($params['page']);
    if ($page>1) $params['page']=$page;
    return url('projects'.($params?'?'.http_build_query($params):''));
}
/* Which page numbers a pager shows: every page when there are few, otherwise the
 * first, the last and the current page's neighbours, with a gap (0) between the
 * runs. Shared by every numbered pager so the rule is written once. */
function pager_numbers(int $page,int $pages): array {
    if ($pages<=7) return range(1,$pages);
    $numbers=[1];
    if ($page>3) $numbers[]=0;
    for ($n=max(2,$page-1);$n<=min($pages-1,$page+1);$n++) $numbers[]=$n;
    if ($page<$pages-2) $numbers[]=0;
    $numbers[]=$pages;
    return $numbers;
}
function project_pager(int $page,int $pages): string {
    if ($pages<2) return '';
    // The controls carry the position themselves — the current number is marked
    // and the steps are disabled at either end — so no separate "page N of M"
    // line is printed above them.
    $html='<nav class="project-pager" aria-label="صفحه‌بندی پروژه‌ها"><div class="project-pager__links">';
    $html.=$page>1
        ? '<a class="project-pager__step" href="'.h(project_page_url($page-1)).'" rel="prev"><span aria-hidden="true">→</span><span>صفحهٔ قبل</span></a>'
        : '<span class="project-pager__step is-disabled" aria-disabled="true"><span aria-hidden="true">→</span><span>صفحهٔ قبل</span></span>';
    foreach (pager_numbers($page,$pages) as $number) {
        if ($number===0) { $html.='<span class="project-pager__gap" aria-hidden="true">…</span>'; continue; }
        $html.=$number===$page
            ? '<span class="project-pager__num is-current" aria-current="page">'.fa($number).'</span>'
            : '<a class="project-pager__num" href="'.h(project_page_url($number)).'" aria-label="صفحهٔ '.fa($number).'">'.fa($number).'</a>';
    }
    $html.=$page<$pages
        ? '<a class="project-pager__step" href="'.h(project_page_url($page+1)).'" rel="next"><span>صفحهٔ بعد</span><span aria-hidden="true">←</span></a>'
        : '<span class="project-pager__step is-disabled" aria-disabled="true"><span>صفحهٔ بعد</span><span aria-hidden="true">←</span></span>';
    return $html.'</div></nav>';
}
function course_cards(array $courses): void {
    if (!$courses) { echo '<div class="empty-state"><h2>هنوز دوره‌ای منتشر نشده است.</h2><p>به‌زودی مسیرهای یادگیری جدید در این بخش قرار می‌گیرند.</p></div>'; return; }
    echo '<div class="course-grid">'; $i=0; $catalog=cart_catalog(); foreach ($courses as $c) { $cartKey='course:'.$c['slug']; echo '<article class="course-card"><div class="course-icon icon-'.($i++%4).'">'.h(mb_substr($c['title'],0,1)).'</div><div class="meta-row"><span class="pill">دوره</span><span>منتشرشده</span></div><h3>'.h($c['title']).'</h3><p>'.h($c['description']).'</p><a class="inline-link" href="'.h(url('course/'.$c['slug'])).'">مشاهدهٔ دوره ←</a>'.(isset($catalog[$cartKey])?'<form method="post" action="'.h(url('cart/add')).'"><input type="hidden" name="csrf" value="'.h(csrf()).'"><input type="hidden" name="key" value="'.h($cartKey).'"><button class="btn btn-outline">افزودن به سبد · '.money((int)$catalog[$cartKey]['price']).'</button></form>':'').'</article>'; } echo '</div>';
}
function home(array $courses): void {
    echo '<main><section class="hero container"><div class="hero-copy"><span class="eyebrow"><span class="dot"></span> مسیر روشن یادگیری هوش مصنوعی</span><h1>یاد بگیر،<br><em>بساز و پیشرفت کن.</em></h1><p>پایتون، علم داده و هوش مصنوعی را با توضیح‌های روشن یاد بگیر و با پروژه‌های واقعی به مهارت قابل استفاده تبدیل کن.</p><div class="hero-buttons">'; linkto('course/'.FREE_COURSE_SLUG,'دیدن دوره‌ها ←','btn btn-primary'); linkto('projects','دیدن پروژه‌ها','btn btn-outline'); echo '</div><div class="hero-proof"><span>✦ مسیر پروژه‌محور</span><span>✦ یادگیری به زبان فارسی</span><span>✦ تمرین واقعی</span></div></div><div class="hero-display hero-code-display"><div class="hero-window hero-code-window" aria-label="نمونه کد پایتون و خروجی آن"><div class="window-top"><span class="window-dots" aria-hidden="true"><i></i><i></i><i></i></span><span dir="ltr">noventix / first_project.py</span><span class="code-label">PYTHON</span></div><div class="hero-code-caption"><span class="hero-code-kicker" dir="ltr">IDEA → CODE → IMPACT</span><h2>ایده‌ات را به کد تبدیل کن.</h2><p>از چند خط ساده تا اولین پروژهٔ واقعی تو.</p></div><div class="hero-code-tab" dir="ltr"><span>first_project.py</span><small>Python 3</small></div><pre dir="ltr" tabindex="0" aria-label="نمونه کد محاسبه میانگین امتیازها"><code><span class="hero-code-line"><span class="code-purple">def</span> <span class="code-yellow">analyze</span>(scores):</span>
<span class="hero-code-line">    total = <span class="code-yellow">sum</span>(scores)</span>
<span class="hero-code-line">    <span class="code-purple">return</span> total / <span class="code-yellow">len</span>(scores)</span>
<span class="hero-code-line"> </span>
<span class="hero-code-line">scores = [<span class="code-blue">12</span>, <span class="code-blue">16</span>, <span class="code-blue">20</span>]</span>
<span class="hero-code-line">average = <span class="code-yellow">analyze</span>(scores)</span>
<span class="hero-code-line"><span class="code-yellow">print</span>(<span class="code-green">f"Average: {average:.1f}"</span>)</span></code></pre><div class="hero-code-terminal"><div><span class="status-dot" aria-hidden="true"></span><span>خروجی نمونه</span><span class="hero-code-terminal-tag" dir="ltr">TERMINAL</span></div><samp dir="ltr">Average: 16.0</samp></div><div class="window-footer"><span>این باکس نمایشی است؛ در میزکار کد بنویس و اجرا کن.</span><a href="/projects">شروع ساخت ←</a></div></div></div></section>';
    echo '<section class="metrics"><div class="container metrics-inner"><div><strong>۰۱</strong><span>مسیرهای روشن و کاربردی</span></div><div><strong>۰۲</strong><span>تمرین روی پروژه واقعی</span></div><div><strong>۰۳</strong><span>بازخورد و رشد مستمر</span></div><div><strong>∞</strong><span>مسیرهای تازه برای ساختن</span></div></div></section>';
    echo '<section class="section container">'; section_header('روش یادگیری ما','از فهمیدن تا ساختن، یک مسیر روشن','هر مفهوم را با توضیح ساده شروع کن، در یک پروژه به کار ببر و نتیجه‌اش را ببین.'); echo '<div class="features-grid"><article class="feature"><div class="feature-icon">◇</div><span class="feature-n">01 / DISCOVER</span><h3>بخوان و بفهم</h3><p>مفهوم‌های پایتون، ماشین لرنینگ و علم داده را در درس‌های کوتاه و هدفمند یاد بگیر.</p></article><article class="feature"><div class="feature-icon">⌘</div><span class="feature-n">02 / BUILD</span><h3>یادگیری با ساختن</h3><p>از تحلیل داده تا مدل‌های یادگیری عمیق، مهارت‌هایت را روی مسئله‌های واقعی آزمایش کن.</p></article><article class="feature"><div class="feature-icon">✳</div><span class="feature-n">03 / GROW</span><h3>پیشرفت قابل مشاهده</h3><p>پروژه‌هایت را در میزکار دنبال کن و با گفت‌وگو در انجمن، راه‌حل‌های بهتری پیدا کن.</p></article></div></section>';
    echo '<section class="section container"><div class="section-row home-section-row">'; section_header('یادگیری در عمل','پروژه‌هایی برای دنیای واقعی','از مسئله‌های کوچک شروع کن و به ساختن راه‌حل‌های قابل ارائه برس.'); linkto('projects','همه پروژه‌ها ←','btn btn-outline home-section-link'); echo '</div>'; project_cards(3); echo '</section>';
    echo '<section class="section dark-band"><div class="container band-inner"><div><span class="eyebrow">یادگیری که به عمل می‌رسد</span><h2>هر مفهوم،<br>یک قدم برای ساختن.</h2><p>مسئله را بفهم، راه‌حل را امتحان کن و مهارتی بساز که در موقعیت‌های تازه هم به کارت بیاید.</p>'; linkto('about','درباره رویکرد ما ←','btn btn-light'); echo '</div><div class="band-steps"><div><span>01</span><strong>درک مفهوم</strong><small>با سؤال درست شروع کن</small></div><div><span>02</span><strong>ساخت پروژه</strong><small>راه‌حل را امتحان کن</small></div><div><span>03</span><strong>انتقال مهارت</strong><small>در مسئله تازه مستقل باش</small></div></div></div></section>';
    echo '<section class="section container"><div class="section-header"><span class="eyebrow">برای شروع، نه وعدهٔ استخدام</span><h2>می‌دانی، اما هنوز نمی‌سازی؟</h2><p>Noventix برای مبتدی‌هایی است که می‌خواهند برنامه‌نویسی و هوش مصنوعی را با حل مسئله و تمرین واقعی یاد بگیرند.</p></div><div class="features-grid"><article class="feature"><h3>۱. حساب بساز</h3><p>نام، شماره و رمز را ثبت کن و همان‌جا وارد سایت شو.</p></article><article class="feature"><h3>۲. دورهٔ رایگان را شروع کن</h3><p>از صفحهٔ دوره، ثبت‌نام کن؛ جلسه‌ها و آزمون‌های موجود در پنل در دسترس‌اند. تکمیل درس به پاسخ آزمون وابسته است، نه صرفاً بازکردن ویدئو.</p></article><article class="feature"><h3>۳. تمرین کن و برگرد</h3><p>فایل‌های تمرینت را در میزکار خصوصی ذخیره کن. اجرای کد به اتصال سرویس ایزوله وابسته است؛ پخش آپارات به‌تنهایی پیشرفت خودکار ثبت نمی‌کند.</p></article></div></section>';
    echo '<section class="section container"><div class="section-header"><span class="eyebrow">پلن‌های Noventix</span><h2>پلن مناسب مسیرت</h2><p>دو پلن ساده: رایگان برای شروع و پرو برای کار جدی؛ هر کدام با منابع اجرا و سقف پروژهٔ خودش.</p></div>'; upcoming_plan_cards(); echo '<div class="home-plans-link">'; linkto('courses#plans','مشاهدهٔ امکانات پلن‌ها','btn btn-outline'); echo '</div></section>';
    echo '<section class="section container"><div class="cta-panel"><span class="eyebrow">آینده از همین قدم شروع می‌شود</span><h2>پروژه بعدی‌ات منتظر توست.</h2><p>مسیرت را انتخاب کن، یاد بگیر و چیزی بساز که بتوانی به آن افتخار کنی.</p>'; linkto('login','رایگان شروع کن ←','btn btn-light'); echo '</div></section></main>';
}
function panel_head(string $title,string $sub,string $variant=''): void { echo '<div class="panel-heading'.($variant!==''?' '.h($variant):'').'"><h1>'.h($title).'</h1><p>'.h($sub).'</p></div>'; }
function course_workspace_duration(?int $minutes): string { return $minutes===null ? 'مدت ثبت نشده' : fa($minutes).' دقیقه'; }
function course_workspace_lesson_link(string $slug,array $lesson): string { return h(url('dashboard/course/'.$slug.'?lesson='.(int)$lesson['id'])); }

function page_course_workspace(?array $course,string $requestedLesson): void {
    if (!$course) { http_response_code(404); echo '<main class="panel-content workspace-error"><div class="empty-state"><span class="eyebrow">404</span><h1>Course پیدا نشد.</h1><p>این Course منتشر نشده یا دیگر در دسترس نیست.</p>'; linkto('dashboard','بازگشت به پنل ←','btn btn-primary'); echo '</div></main>'; return; }
    $selection=course_workspace_selection($course,$requestedLesson); $current=$selection['current']; $duration=course_duration_minutes($course);
    echo '<main class="panel-content course-workspace"><nav class="workspace-breadcrumb" aria-label="مسیر صفحه">'; linkto('dashboard/learning','مسیر یادگیری',''); echo '<span aria-hidden="true">/</span><span aria-current="page">'.h($course['title']).'</span></nav><header class="workspace-header"><div><span class="eyebrow">فضای یادگیری · دوره</span><h1>'.h($course['title']).'</h1><p>'.h($course['description']).'</p></div><div class="workspace-meta"><span>'.fa(count($course['lessons'])).' جلسه</span><span>'.h(course_workspace_duration($duration)).'</span></div></header>';
    if (!$current) { echo '<section class="workspace-empty empty-state"><h2>هنوز Lesson منتشرشده‌ای وجود ندارد.</h2><p>به‌محض انتشار Lesson، مسیر یادگیری از همین‌جا نمایش داده می‌شود.</p></section></main>'; return; }
    $videoHash=lesson_aparat_hash($current['video_url'] ?? null);    echo '<div class="workspace-layout"><section class="workspace-main"><div class="video-placeholder'.($videoHash?' has-aparat':'').'" aria-label="ویدیوی جلسه">';
    if ($videoHash) {
        echo '<iframe class="aparat-embed" src="'.h(lesson_aparat_frame($videoHash)).'" title="جلسهٔ '.fa((int)$current['position']).': '.h($current['title']).'" allow="fullscreen; picture-in-picture" allowfullscreen loading="lazy" referrerpolicy="strict-origin-when-cross-origin"></iframe>';
    } else {
        echo '<div class="video-placeholder-inner"><strong>ویدیوی این جلسه هنوز اضافه نشده است</strong><span>تا زمان انتشار ویدیو، متن درس را در همین صفحه مطالعه کنید.</span></div>';
    }
    echo '</div>'; if ($videoHash) echo '<p class="workspace-video-note">این ویدیو از آپارات پخش می‌شود؛ برای ثبت پیشرفت و تکمیل درس، آزمون پایان درس را با موفقیت بگذرانید.</p>';
    echo '<section class="current-lesson"><div class="workspace-kicker">جلسه '.fa((int)$current['position']).' از '.fa(count($course['lessons'])).'</div><h2>'.h($current['title']).'</h2><div class="current-lesson-meta"><span>'.h(course_workspace_duration($current['duration_minutes']===null?null:(int)$current['duration_minutes'])).'</span><span>متن درس</span></div><p>'.nl2br(h($current['content'])).'</p>';
    $attachments=AI_FOUNDATIONS_ATTACHMENTS[(int)$current['position']] ?? [];
    if ($attachments) {
        echo '<div class="lesson-attachments"><h3>فایل‌های پیوست و دانلود</h3><ul>';
        foreach ($attachments as [$file,$label]) echo '<li><a href="'.h(url('assets/course/'.$file)).'" download><span class="attachment-icon" aria-hidden="true">⬇</span><span>'.h($label).'</span><small dir="ltr">'.h($file).'</small></a></li>';
        echo '</ul></div>';
    }
    echo '</section>';
    ws_lesson_exercises((int)$GLOBALS['me']['id'],(int)$current['id']);
    // The exam replaces the old single-page quiz. The page renders the shell;
    // exam.js fetches the current question and posts one answer at a time, so
    // no earlier question ever reaches the browser again.
    echo '<section class="current-lesson lesson-quiz" data-exam data-exam-lesson="'.(int)$current['id'].'" data-exam-csrf="'.h(csrf()).'"><h2>آزمون پایان درس</h2>';
    if ($course['exam']) {
        $exam=$course['exam'];
        echo '<p class="quiz-lead">پرسش‌ها به ترتیب نمایش داده می‌شوند. پس از ثبت هر پاسخ، پرسش بعدی می‌آید و پاسخ ثبت‌شده قابل تغییر نیست. حد قبولی '.fa(EXAM_PASS_PERCENT).'٪ است.</p>';
        if (!$exam['open'] && $exam['attempts']===0) {
            echo '<div class="exam-start"><button type="button" class="btn btn-primary" data-exam-start>شروع آزمون</button><p class="exam-note">'.fa($exam['pass_percent']).'٪ پاسخ درست برای قبولی لازم است.</p></div>';
        } elseif ($exam['open']) {
            echo '<div class="exam-start"><button type="button" class="btn btn-primary" data-exam-resume>ادامهٔ آزمون جاری</button></div>';
        }
        $latest=$exam['latest'] ?? null;
        if ($latest!==null) {
            if ($latest['passed']) {
                echo '<div class="quiz-result is-passed" data-exam-result-flag="passed"><strong>آزمون را با موفقیت قبول شدی!</strong><span>نمرهٔ '.fa($latest['score']).'٪ — این درس تکمیل شد.</span></div>';
            } else {
                echo '<div class="quiz-result is-failed" data-exam-result-flag="failed"><strong>متأسفانه در این آزمون قبول نشدی.</strong><span>نمرهٔ '.fa($latest['score']).'٪ — با کمی تمرین بیشتر می‌توانی دوباره امتحان کنی.</span></div>';
            }
            echo '<button type="button" class="btn btn-outline" data-exam-retake>شرکت مجدد در آزمون</button>';
        }
        echo '<div class="exam-stage" data-exam-stage hidden aria-live="polite"></div>';
        echo '<p class="exam-status" data-exam-status role="status" aria-live="polite"></p>';
        if ($exam['history']) {
            echo '<div class="exam-history"><h3>تاریخچهٔ تلاش‌ها</h3><div class="nv-table-wrap"><table class="nv-table"><caption class="nv-sr-only">تلاش‌های این آزمون</caption><thead><tr><th scope="col">تلاش</th><th scope="col">تاریخ</th><th scope="col">نمره</th><th scope="col">درست</th><th scope="col">وضعیت</th></tr></thead><tbody>';
            foreach ($exam['history'] as $row) {
                $label=$row['state']==='submitted' ? ($row['passed']?'قبول':'قبول نشده') : 'در جریان';
                $badge=$row['state']!=='submitted' ? 'nv-badge' : ($row['passed']?'nv-badge nv-badge--success':'nv-badge nv-badge--danger');
                echo '<tr><td class="nv-num">'.fa($row['number']).'</td><td class="nv-num">'.h(jdate((string)($row['submitted_at'] ?? $row['started_at']))).'</td><td class="nv-num">'.($row['score']===null?'—':fa($row['score']).'٪').'</td><td class="nv-num">'.($row['correct']===null?'—':fa($row['correct']).' از '.fa($exam['pass_percent']>0?count($course['quiz']['questions']):count($course['quiz']['questions']))).'</td><td><span class="'.h($badge).'">'.h($label).'</span></td></tr>';
            }
            echo '</tbody></table></div></div>';
        }
    } else echo '<p>آزمون معتبری برای این درس منتشر نشده است؛ بازکردن درس یا تماشای ویدئو آن را تکمیل نمی‌کند.</p>';
    echo '</section><nav class="lesson-navigation" aria-label="ناوبری جلسه‌ها">';
    if ($selection['previous']) echo '<a class="lesson-nav-link" href="'.course_workspace_lesson_link($course['slug'],$selection['previous']).'"><span>← جلسهٔ قبلی</span><strong>'.h($selection['previous']['title']).'</strong></a>'; else echo '<span class="lesson-nav-link is-disabled"><span>← جلسهٔ قبلی</span><strong>ابتدای مسیر</strong></span>';
    if ($selection['next'] && empty($selection['next']['locked'])) echo '<a class="lesson-nav-link is-next" href="'.course_workspace_lesson_link($course['slug'],$selection['next']).'"><span>جلسهٔ بعدی →</span><strong>'.h($selection['next']['title']).'</strong></a>'; elseif ($selection['next']) echo '<span class="lesson-nav-link is-disabled is-next"><span>جلسهٔ بعدی →</span><strong>پس از قبولی در آزمون این جلسه باز می‌شود</strong></span>'; else echo '<span class="lesson-nav-link is-disabled is-next"><span>جلسهٔ بعدی →</span><strong>پایان مسیر</strong></span>';
    echo '</nav></section><aside class="workspace-sidebar" aria-label="فهرست جلسه‌ها"><div class="workspace-sidebar-head"><span class="eyebrow">سرفصل‌ها</span><strong>'.fa(count($course['lessons'])).' جلسه</strong></div><div class="workspace-lesson-list">'; foreach ($course['lessons'] as $lesson) { $active=(int)$lesson['id']===(int)$current['id']; $locked=!empty($lesson['locked']); $statusLabel=$locked?'قفل‌شده':['not_started'=>'شروع‌نشده','in_progress'=>'در حال یادگیری','completed'=>'تکمیل‌شده'][$lesson['learning_status']]; $statusClass=$locked?'locked':$lesson['learning_status']; $inner='<span class="workspace-lesson-number">'.fa((int)$lesson['position']).'</span><span class="workspace-lesson-copy"><strong>'.h($lesson['title']).'</strong><small>'.h(course_workspace_duration($lesson['duration_minutes']===null?null:(int)$lesson['duration_minutes'])).'</small><span class="workspace-lesson-status is-'.h($statusClass).'">'.h($statusLabel).'</span></span><span class="workspace-lesson-indicator" aria-hidden="true">'.($active?'●':($locked?'🔒':'')).'</span>'; if ($locked) echo '<span class="workspace-lesson is-locked" aria-disabled="true">'.$inner.'</span>'; else echo '<a class="workspace-lesson'.($active?' is-active':'').'" href="'.course_workspace_lesson_link($course['slug'],$lesson).'"'.($active?' aria-current="true"':'').'>'.$inner.'</a>'; } echo '</div></aside></div></main>';
}
// The Jalali year, month and day of a UTC timestamp. Kept apart from the
// formatting below so a page that wants to print the date its own way can ask
// for the numbers instead of slicing the Persian string apart.
function jdate_parts(string $utc): array {
    $ts=strtotime($utc.' UTC'); if (!$ts) return [0,0,0];
    $gy=(int)date('Y',$ts); $gm=(int)date('n',$ts); $gd=(int)date('j',$ts);
    $jdn=gregorian_day_number($gy,$gm,$gd);
    $jy=$gy-621;
    while (gregorian_day_number($jy+621,3,jalali_march($jy+621))>$jdn) $jy--;
    while (gregorian_day_number($jy+622,3,jalali_march($jy+622))<=$jdn) $jy++;
    $k=$jdn-gregorian_day_number($jy+621,3,jalali_march($jy+621));
    if ($k<=185) { $jm=1+intdiv($k,31); $jd=($k%31)+1; }
    else { $k-=186; $jm=7+intdiv($k,30); $jd=($k%30)+1; }
    return [$jy,$jm,$jd];
}
function jdate(string $utc): string {
    [$jy,$jm,$jd]=jdate_parts($utc);
    if ($jy===0) return '—';
    return fa($jy).'/'.fa(str_pad((string)$jm,2,'0',STR_PAD_LEFT)).'/'.fa(str_pad((string)$jd,2,'0',STR_PAD_LEFT));
}
function gregorian_day_number(int $gy,int $gm,int $gd): int {
    $d=intdiv(($gy+intdiv($gm-8,6)+100100)*1461,4)+intdiv(153*(($gm+9)%12)+2,5)+$gd-34840408;
    return $d-intdiv(intdiv($gy+100100+intdiv($gm-8,6),100)*3,4)+752;
}
function jalali_march(int $gy): int {
    $breaks=[-61,9,38,199,426,686,756,818,1111,1181,1210,1635,2060,2097,2192,2262,2324,2394,2456,3178];
    $jy=$gy-621; $leapJ=-14; $jp=$breaks[0]; $jump=0;
    for ($i=1;$i<count($breaks);$i++) {
        $jm=$breaks[$i]; $jump=$jm-$jp;
        if ($jy<$jm) break;
        $leapJ+=intdiv($jump,33)*8+intdiv($jump%33,4);
        $jp=$jm;
    }
    $n=$jy-$jp;
    $leapJ+=intdiv($n,33)*8+intdiv(($n%33)+3,4);
    if ($jump%33===4 && $jump-$n===4) $leapJ++;
    $leapG=intdiv($gy,4)-intdiv((intdiv($gy,100)+1)*3,4)-150;
    return 20+$leapJ-$leapG;
}
function admin_cohort_data(): array {
    $months=6;
    $current=new DateTimeImmutable('first day of this month',new DateTimeZone('UTC'));
    $start=$current->modify('-'.($months-1).' months');
    $labels=[];
    for ($i=0;$i<$months;$i++) $labels[]=$start->modify('+'.$i.' months')->format('Y-m');
    $cohorts=[]; $userCohorts=[];
    foreach (q('SELECT id,created_at FROM users WHERE created_at>=? ORDER BY created_at ASC',[$start->format('Y-m-d H:i:s')])->fetchAll() as $user) {
        $cohort=substr((string)$user['created_at'],0,7);
        if (!in_array($cohort,$labels,true)) continue;
        $id=(int)$user['id'];
        $userCohorts[$id]=$cohort;
        $cohorts[$cohort]??=['size'=>0,'active'=>array_fill(0,$months,[])];
        $cohorts[$cohort]['size']++;
    }
    foreach (q('SELECT user_id,created_at FROM activities WHERE created_at>=?',[$start->format('Y-m-d H:i:s')])->fetchAll() as $activity) {
        $userId=(int)$activity['user_id'];
        if (!isset($userCohorts[$userId])) continue;
        $cohort=$userCohorts[$userId];
        $activityMonth=substr((string)$activity['created_at'],0,7);
        $cohortDate=DateTimeImmutable::createFromFormat('!Y-m-d',$cohort.'-01',new DateTimeZone('UTC'));
        $activityDate=DateTimeImmutable::createFromFormat('!Y-m-d',$activityMonth.'-01',new DateTimeZone('UTC'));
        if (!$cohortDate || !$activityDate) continue;
        $offset=((int)$activityDate->format('Y')-(int)$cohortDate->format('Y'))*12+(int)$activityDate->format('n')-(int)$cohortDate->format('n');
        if ($offset>=0 && $offset<$months) $cohorts[$cohort]['active'][$offset][$userId]=true;
    }
    ksort($cohorts);
    return ['labels'=>$labels,'rows'=>$cohorts];
}
function bars(array $values,bool $gold=false): void {
    $max=max(1,max($values)); echo '<div class="chart-bars'.($gold?' is-gold':'').'">';
    foreach ($values as $i=>$v) echo '<span style="height:'.round($v/$max*100).'%" title="'.h(fa($v)).'"></span>';
    echo '</div>';
}
function greeting_for(string $role,array $me): array {
    // Only the visitor's own clock and name are used; nothing is invented.
    $hour=(int)(new DateTimeImmutable('now',new DateTimeZone('Asia/Tehran')))->format('G');
    $daypart=$hour<5?'شب‌بخیر':($hour<12?'صبح بخیر':($hour<17?'ظهر بخیر':($hour<20?'عصر بخیر':'شب بخیر')));
    $name=trim((string)($me['name'] ?? ''));
    $space=strpos($name,' ');
    $last=$name==='' ? '' : ' '.h($space===false?$name:mb_substr($name,0,$space));
    return [
        'space'=>$role==='owner'?'فضای مالک':'فضای یادگیری',
        'daypart'=>$daypart,
        'before'=>'سلام'.$last,
        'verb'=>$hour<12?'روز خوبی داشته باشی':($hour<20?'ادامه بده':'خوش بگذرد'),
    ];
}
function panel(string $sub): void {
    global $me,$plan;
    $role=$me['role']; echo '<main class="panel-content"'.($role==='admin'?' id="admin-main" tabindex="-1"':'').'>';
    // A suspended member sees the notice on their own dashboard, not only where
    // a write is refused.
    if ($sub==='') echo community_suspension_banner($me);
    if ($sub==='' && $role==='admin') { admin_overview(); echo '</main>'; return; }
    if ($sub==='') {
        // Everything below is read from the learner's own records; nothing is
        // invented. A failed query degrades to an honest empty state.
        $courseProgress=null; $activeLesson=null; $courseError=false;
        try {
            $courseProgress=dashboard_course_progress((int)$me['id']);
            $activeLesson=$courseProgress ? dashboard_active_lesson((int)$me['id'],$courseProgress) : null;
        } catch (Throwable $e) {
            $courseError=true;
            $courseProgress=null;
        }
        $summary=null;
        try { $summary=skill_profile_for((int)$me['id']); } catch (Throwable $e) { $summary=null; }
        $xp=(int)($summary['level']['xp'] ?? 0);
        $projectCount=(int)q('SELECT COUNT(*) FROM projects WHERE user_id=?',[$me['id']])->fetchColumn();
        $postCount=(int)q("SELECT COUNT(*) FROM community_posts WHERE user_id=? AND status='published' AND deleted_at IS NULL",[$me['id']])->fetchColumn();
        $completed=(int)($courseProgress['completed'] ?? 0);
        $total=(int)($courseProgress['total'] ?? 0);
        $percentage=$courseProgress ? (float)$courseProgress['percentage'] : 0.0;
        $status=(string)($courseProgress['status'] ?? 'not_started');
        $statusLabel=['completed'=>'تکمیل‌شده','in_progress'=>'در حال یادگیری','not_started'=>'شروع‌نشده'][$status] ?? 'شروع‌نشده';
        $statusClass=['completed'=>'pn-status--done','in_progress'=>'pn-status--run','not_started'=>'pn-status--idle'][$status] ?? 'pn-status--idle';
        $lesson=$activeLesson['lesson'] ?? null;
        $lessonHref=$courseProgress && $lesson ? 'dashboard/course/'.$courseProgress['slug'].'?lesson='.(int)$lesson['id'] : '';

        $greeting=greeting_for($role,$me);
        echo '<section class="pn-hero"><div class="pn-hero__copy"><span class="pn-eyebrow">'.h($greeting['space']).' · '.h($greeting['daypart']).'</span><h1>'.$greeting['before'].'، '.h($greeting['verb']).'</h1><p>'.($courseProgress?'مسیرت را از همان‌جایی که رها کردی ادامه بده؛ هر جلسه یک قدم واقعی به جلوست.':'برای شروع، یک دوره را انتخاب کن و اولین جلسه را باز کن؛ مسیر از همان‌جا شکل می‌گیرد.').'</p><div class="pn-hero__actions">';
        if ($lessonHref!=='') linkto($lessonHref,'ادامهٔ یادگیری','pn-btn pn-btn--primary');
        else linkto('course/'.FREE_COURSE_SLUG,'دیدن دوره‌ها','pn-btn pn-btn--primary');
        linkto('dashboard/learning','مسیر یادگیری من','pn-btn pn-btn--ghost');
        echo '</div></div><div class="pn-hero__aside"><div class="pn-ring" data-pn-ring="'.h((string)$percentage).'" role="img" aria-label="پیشرفت دوره '.fa((string)round($percentage)).' درصد"><span class="pn-ring__inner"><strong>'.fa((string)round($percentage)).'٪</strong><small>پیشرفت دوره</small></span></div><span class="pn-hero__plan">'.(COMMERCE_ENABLED?'پلن '.h(PLANS[$plan]['name']):'دسترسی رایگان').'</span></div></section>';

        if ($courseError) {
            echo '<section class="pn-continue"><div class="pn-continue__head"><div><span class="pn-eyebrow">وضعیت دوره</span><h2>دریافت مسیر یادگیری ممکن نشد</h2></div></div><p>صفحه را یک‌بار دوباره باز کن؛ اگر مشکل ادامه داشت، از پشتیبانی کمک بگیر.</p></section>';
        } elseif ($courseProgress) {
            echo '<section class="pn-continue"><div class="pn-continue__head"><div><span class="pn-eyebrow">'.($status==='completed'?'دورهٔ تکمیل‌شده':'ادامهٔ یادگیری').'</span><h2>'.h($courseProgress['title']).'</h2></div><span class="pn-status '.$statusClass.'">'.h($statusLabel).'</span></div><div class="pn-continue__body"><div class="pn-continue__lesson"><span>'.($status==='completed'?'آخرین جلسه':'جلسهٔ جاری').'</span>';
            if ($lesson) echo '<strong>'.h($lesson['title']).'</strong><small>'.($activeLesson['lesson_status']==='in_progress'?'در حال یادگیری':'آمادهٔ شروع').'</small>';
            else echo '<strong>هنوز جلسه‌ای منتشر نشده است</strong><small>به‌محض انتشار، از همین‌جا ادامه بده.</small>';
            echo '</div><div class="pn-meter"><div class="pn-bar" role="progressbar" aria-label="پیشرفت دوره" aria-valuemin="0" aria-valuemax="100" aria-valuenow="'.h((string)round($percentage)).'"><span style="width:'.h((string)$percentage).'%"></span></div><div class="pn-meter__meta"><span><strong>'.fa($completed).'</strong> از '.fa($total).' جلسه تکمیل شده</span><span>'.fa((int)$courseProgress['remaining']).' جلسه باقی مانده</span></div></div></div><div class="pn-continue__foot">';
            if ($status==='completed') {
                linkto('projects','مرور پروژه‌ها','pn-btn pn-btn--primary');
                linkto('dashboard/course/'.$courseProgress['slug'],'مرور دوبارهٔ جلسه‌ها','pn-btn pn-btn--ghost');
            } elseif ($lessonHref!=='') {
                linkto($lessonHref,$activeLesson['lesson_status']==='in_progress'?'ادامهٔ یادگیری':'شروع یادگیری','pn-btn pn-btn--primary');
            }
            echo '</div></section>';
        } else {
            echo '<section class="pn-continue"><div class="pn-continue__head"><div><span class="pn-eyebrow">شروع مسیر</span><h2>هنوز در دوره‌ای ثبت‌نام نکرده‌ای</h2></div><span class="pn-status pn-status--idle">شروع‌نشده</span></div><p>یک دوره را انتخاب کن تا پیشرفتت از همان جلسهٔ اول اینجا ثبت شود.</p><div class="pn-continue__foot">';
            linkto('course/'.FREE_COURSE_SLUG,'دیدن دوره‌ها','pn-btn pn-btn--primary');
            echo '</div></section>';
        }

        $activeWorkspaces=(int)q('SELECT COUNT(*) FROM project_workspaces w JOIN projects p ON p.id=w.project_id WHERE p.user_id=? AND w.deleted_at IS NULL',[$me['id']])->fetchColumn();
        $stats=[
            ['award','جلسهٔ تکمیل‌شده',fa($completed),$total>0?'از '.fa($total).' جلسه':'هنوز جلسه‌ای ثبت نشده','dashboard/learning'],
            ['folder','میزکارهای فعال',fa($activeWorkspaces),'پروژه با فایل و تاریخچه','dashboard/projects'],
            ['users','گفت‌وگوها',fa($postCount),'پست در انجمن','dashboard/community'],
            ['spark','امتیاز تجربه',fa($xp),'XP از فعالیت واقعی','dashboard/gamification'],
        ];
        echo '<div class="pn-stats">';
        foreach ($stats as [$icon,$label,$value,$hint,$href]) echo ($href!==''?'<a class="pn-stat" href="'.h(url($href)).'">':'<div class="pn-stat">').'<span class="pn-stat__icon">'.panel_icon($icon,18).'</span><div><span class="pn-stat__label">'.h($label).'</span><strong>'.h($value).'</strong><small>'.h($hint).'</small></div>'.($href!==''?'</a>':'</div>');
        echo '</div>';

        echo '<div class="pn-grid-2"><section class="pn-card"><span class="pn-eyebrow">گام بعدی</span><h2>'.($courseProgress?'مسیرت را ادامه بده':'اولین قدم را بردار').'</h2><p>'.($courseProgress?'جلسهٔ بعدی را باز کن و آزمون پایانش را بده؛ پیشرفت فقط با عبور از آزمون ثبت می‌شود.':'یک دوره را انتخاب کن و اولین جلسه را بخوان؛ لازم نیست چیزی نصب کنی.').'</p>';
        if ($lessonHref!=='') linkto($lessonHref,'رفتن به جلسهٔ جاری','pn-btn pn-btn--primary');
        else linkto('course/'.FREE_COURSE_SLUG,'انتخاب دوره','pn-btn pn-btn--primary');
        echo '</section><section class="pn-card pn-card--gold"><span class="pn-eyebrow">کنار هم یاد می‌گیریم</span><h2>انجمن Noventix</h2><p>سؤال‌ها، تجربه‌ها و ایده‌ها را با جامعهٔ یادگیری در میان بگذار.</p>';
        linkto('dashboard/community','ورود به انجمن','pn-btn pn-btn--ghost');
        echo '</section></div>';

        echo '<div class="pn-grid-2"><section class="pn-card"><span class="pn-eyebrow">حساب من</span><h2>اطلاعات حساب</h2><dl class="pn-account-list"><div><dt>نام و نام خانوادگی</dt><dd>'.h(trim((string)$me['name'])!==''?$me['name']:'ثبت نشده').'</dd></div><div><dt>شمارهٔ موبایل</dt><dd dir="ltr">'.h(trim((string)$me['phone'])!==''?$me['phone']:'ثبت نشده').'</dd></div></dl>';
        linkto('dashboard/profile','ویرایش پروفایل','pn-btn pn-btn--ghost');
        echo '</section><section class="pn-card"><span class="pn-eyebrow">پشتیبانی</span><h2>سؤالی داری؟</h2><p>برای مشکل حساب، پرداخت یا محتوا یک درخواست ثبت کن تا با سابقهٔ حسابت بررسی شود.</p>';
        linkto('dashboard/support','مرکز پشتیبانی','pn-btn pn-btn--ghost');
        echo '</section></div>';
    } elseif ($sub==='profile') {
        panel_head('پروفایل من','اطلاعات حساب و خلاصهٔ مهارت شما.');
        $summary=skill_profile_for((int)$me['id']);
        echo '<div class="profile-head"><div><span class="profile-avatar">'.h(mb_substr($me['name'] ?: 'ن',0,1)).'</span><div><h2>'.h($me['name'] ?: 'کاربر Noventix').'</h2><p class="muted">'.h($me['phone']).' · سطح '.fa($summary['level']['level']).' · '.fa($summary['level']['xp']).' XP</p><p class="muted">'.h($role==='admin'?'مدیر پلتفرم':($role==='owner'?'مالک پلتفرم':'سازنده‌ای در مسیر یادگیری هوش مصنوعی')).'</p></div></div>';
        linkto('member/'.$me['id'],'دیدن پروفایل مهارتی','btn btn-primary');
        echo '</div><div class="panel-card"><span class="eyebrow">خلاصه مهارت</span><h2>پیشرفت ثبت‌شده</h2><div class="profile-summary-stats">';
        foreach ([['XP',fa($summary['level']['xp'])],['پروژه تأییدشده',fa(count($summary['completions']))],['درس تکمیل‌شده',fa($summary['lessons'])],['پیام خوانده‌نشده',fa(messages_unread((int)$me['id']))]] as [$label,$value]) echo '<div class="skill-stat"><span>'.h($label).'</span><strong>'.h($value).'</strong></div>';
        echo '</div><div class="profile-summary-links">'; linkto('messages','پیام‌های من','btn btn-outline'); linkto('learners','جامعه یادگیرندگان','btn btn-outline'); echo '</div></div>';
        echo '<div class="panel-card narrow">'; form_start('profile/account','stack-form'); echo '<label>نام نمایشی<input name="name" maxlength="100" minlength="2" required value="'.h($me['name']).'" placeholder="نام شما"></label><label>دربارهٔ من<textarea name="bio" maxlength="600" rows="5" placeholder="دربارهٔ مسیر یادگیری، علاقه‌مندی‌ها و مهارت‌هایت بنویس...">'.h((string)($me['bio'] ?? '')).'</textarea><span class="fine-print">حداکثر ۶۰۰ نویسه؛ این متن در پروفایل مهارتی شما نمایش داده می‌شود.</span></label><label>ایمیل (اختیاری)<input type="email" dir="ltr" name="email" maxlength="255" placeholder="you@example.com"></label><label>شماره موبایل<input dir="ltr" disabled value="'.h($me['phone']).'"></label><button class="btn btn-primary">ذخیره تغییرات</button></form><p class="fine-print">شماره موبایل شناسه ورود شماست و از این صفحه قابل تغییر نیست.</p></div>';
        if ($role==='student') {
            echo '<section class="panel-card account-danger"><h2>حذف کامل حساب</h2><p>حساب، پروفایل مهارتی، پروژه‌ها، پیشرفت آموزشی، پست‌ها، پاسخ‌ها، پیام‌ها و اطلاعات وابستهٔ شما برای همیشه حذف می‌شوند. ابتدا اجراها و دانلودهای فعال میزکار را متوقف کنید. این کار برگشت‌پذیر نیست.</p><details><summary>می‌خواهم حسابم را حذف کنم</summary>';
            form_start('account/delete','stack-form');
            echo '<label>رمز عبور فعلی<input type="password" name="password" dir="ltr" autocomplete="current-password" required></label><label>برای تأیید، عبارت «حذف حساب» را بنویسید<input name="confirmation" required autocomplete="off" placeholder="حذف حساب"></label><button class="btn btn-danger">حذف دائمی حساب و اطلاعات من</button></form></details></section>';
        }
    } elseif ($sub==='nova' && $role!=='admin') {
        panel_head('Nova AI','به‌زودی');
        echo '<div class="panel-card"><h2>به‌زودی</h2><p>Nova AI فعلاً غیرفعال است.</p></div>';
    } elseif ($sub==='subscription' && $role!=='admin') {
        $st=entitlement_subscription_state($me);
        panel_head('اشتراک من','پلن فعلی: '.PLANS[$st['plan']]['name']);
        subscription_panel($me);
        echo '<section class="section">'; echo '<div class="section-header"><span class="eyebrow">خرید و تمدید</span><h2>پلن مناسب مسیرت</h2></div>';
        payment_checkout();
        echo '</section>';
    } elseif ($sub==='learning' && $role!=='admin') {
        echo '<div class="panel-heading"><h1>مسیر یادگیری من</h1><p>دوره‌هایی که برای یادگیری انتخاب کرده‌اید.</p></div><div class="panel-list">';
        $rows=q('SELECT course_slug FROM enrollments WHERE user_id=? ORDER BY created_at DESC',[$me['id']])->fetchAll();
        if (!$rows) echo '<div class="empty-state">هنوز دوره‌ای اضافه نکرده‌اید. <a href="/courses">دوره‌ها را ببینید ←</a></div>';
        foreach ($rows as $row) {
            $course=q("SELECT slug,title,description FROM courses WHERE slug=? AND status='published'",[$row['course_slug']])->fetch();
            if ($course) {
                echo '<div class="list-item"><div><span class="pill">دوره</span><h3>'.h($course['title']).'</h3><p>'.h($course['description']).'</p></div><a href="'.h(url('dashboard/course/'.$course['slug'])).'">ادامه یادگیری ←</a></div>';
            } elseif (isset(COURSES[$row['course_slug']])) {
                echo '<div class="list-item"><div><span class="pill">'.h(COURSES[$row['course_slug']]['topic']).'</span><h3>'.h(COURSES[$row['course_slug']]['title']).'</h3></div><a href="'.h(url('course/'.$row['course_slug'])).'">ادامه مطالعه ←</a></div>';
            }
        }
        echo '</div>';
    } elseif ($sub==='learning' && $role!=='admin') {
        echo '<div class="panel-heading"><h1>مسیر یادگیری من</h1><p>دوره‌هایی که برای یادگیری انتخاب کرده‌اید.</p></div><div class="panel-list">';
        $rows=q('SELECT course_slug FROM enrollments WHERE user_id=? ORDER BY created_at DESC',[$me['id']])->fetchAll();
        if (!$rows) echo '<div class="empty-state">هنوز دوره‌ای اضافه نکرده‌اید. <a href="/courses">دوره‌ها را ببینید ←</a></div>';
        foreach ($rows as $row) {
            $course=q("SELECT slug,title,description FROM courses WHERE slug=? AND status='published'",[$row['course_slug']])->fetch();
            if ($course) {
                echo '<div class="list-item"><div><span class="pill">دوره</span><h3>'.h($course['title']).'</h3><p>'.h($course['description']).'</p></div><a href="'.h(url('dashboard/course/'.$course['slug'])).'">ادامه یادگیری ←</a></div>';
            } elseif (isset(COURSES[$row['course_slug']])) {
                echo '<div class="list-item"><div><span class="pill">'.h(COURSES[$row['course_slug']]['topic']).'</span><h3>'.h(COURSES[$row['course_slug']]['title']).'</h3></div><a href="'.h(url('course/'.$row['course_slug'])).'">ادامه مطالعه ←</a></div>';
            }
        }
        echo '</div>';
    } elseif ($sub==='projects' && $role!=='admin') {
        ws_index($me);
    } elseif ($sub==='community/new') {
        // The composer is the community's own panel page. A refused publish
        // comes back here with the typed values and the field messages, so
        // nothing the author wrote is lost.
        panel_head('ایجاد پست جدید','تجربه، پرسش یا ایده‌ات را با جامعهٔ یادگیرندگان به اشتراک بگذار.');
        echo '<nav class="pn-subnav" aria-label="بخش‌های انجمن"><a href="'.h(url('dashboard/community')).'">همهٔ پست‌ها</a>'
            .'<a href="'.h(url('dashboard/community?saved=1')).'">ذخیره‌های من</a>'
            .'<a href="'.h(url('dashboard/community/new')).'" aria-current="page">ایجاد پست</a>'
            .'<a href="'.h(url('community/feed')).'">فید انجمن</a></nav>';
        $draft=(array)($_SESSION['community_compose_draft'] ?? []);
        unset($_SESSION['community_compose_draft']);
        echo community_compose_view(null,$me,(array)($draft['values'] ?? []),(array)($draft['errors'] ?? []),(string)($draft['message'] ?? ''),(int)($draft['status'] ?? 200),true);
    } elseif ($sub==='community') {
        panel_head('Community','از سؤال کوچک تا نمایش بزرگ‌ترین پروژه‌ها.');
        $savedOnly=($_GET['saved'] ?? '')==='1';
        echo '<nav class="pn-subnav" aria-label="بخش‌های انجمن"><a href="/dashboard/community"'.($savedOnly?'':' aria-current="page"').'>همهٔ پست‌ها</a> · <a href="/dashboard/community?saved=1"'.($savedOnly?' aria-current="page"':'').'>ذخیره‌های من</a> · <a href="'.h(url('dashboard/community/new')).'">ایجاد پست</a> · <a href="/community/feed">فید انجمن</a></nav>';
        $page=max(1,(int)($_GET['page'] ?? 1));
        $offset=min($page-1,1000000)*50;
        // Opening one post is a real view: the feed's card links here with
        // ?post=<id>, the post is pinned above the list, and the ledger records
        // one row per member. Listing fifty posts is not fifty views.
        $pinnedId=(int)(filter_var($_GET['post'] ?? '',FILTER_VALIDATE_INT) ?: 0);
        $pinned=$pinnedId>0 ? community_post_for_view($pinnedId) : null;
        if ($pinned) community_post_view_record($pinnedId,(int)$me['id']);
        // The same visibility rule the feed uses: a post moderation has hidden
        // and a post its author removed are both absent here, not only in the
        // public feed. Without it this older panel list would show hidden
        // content and its comments.
        $visible=community_post_visible_sql('p');
        $listWhere=$savedOnly ? " WHERE EXISTS (SELECT 1 FROM post_reactions r WHERE r.post_id=p.id AND r.user_id=? AND r.kind='save') AND ".$visible : ' WHERE '.$visible;
        $listParams=$savedOnly ? [$me['id']] : [];
        if ($pinned) { $listWhere.=' AND p.id<>?'; $listParams[]=$pinnedId; }
        $posts=q('SELECT p.id,p.user_id,p.title,p.body,p.created_at,u.name,u.phone FROM community_posts p JOIN users u ON u.id=p.user_id'.$listWhere.' ORDER BY p.id DESC LIMIT 50 OFFSET '.$offset,$listParams)->fetchAll();
        // The composer is its own page now, with the author strip, the guide and
        // the same validation the server applies. The panel keeps one button to
        // it; the anchor stays so every older link still lands on the button.
        echo '<div class="panel-card narrow-left" id="create-post"><h2>پست تازه در انجمن</h2>'
            .'<p class="muted">فرم کامل ایجاد پست با انتخاب نوع و موضوع، تصویر اختیاری و راهنمای انتشار در صفحهٔ اختصاصی آن است.</p>'
            .'<a class="btn btn-primary" href="'.h(url('dashboard/community/new')).'">ایجاد پست جدید</a></div>';
        // One card renderer for the pinned post and the list, so a post opened
        // from the feed looks exactly like the same post in the list.
        $renderPost=static function(array $p) use ($me): string {
            $id=(int)$p['id'];
            $saves=(int)q("SELECT COUNT(*) FROM post_reactions WHERE post_id=? AND kind='save'",[$id])->fetchColumn();
            $replies=(int)q('SELECT COUNT(*) FROM community_replies WHERE post_id=? AND deleted_at IS NULL',[$id])->fetchColumn();
            $out='<article class="post-card" id="post-'.$id.'"><div class="meta-row"><a class="profile-link" href="'.h(url('member/'.$p['user_id'])).'">'.h($p['name'] ?: mb_substr($p['phone'],0,4).'****').'</a><span>'.h(jdate($p['created_at'])).'</span>';
            if ((int)$p['user_id']!==$me['id']) {
                $following=q('SELECT 1 FROM user_follows WHERE follower_id=? AND followed_id=?',[$me['id'],$p['user_id']])->fetchColumn();
                if ($following) $out.='<span class="pill">دنبال می‌کنید</span>';
                else { ob_start(); form_start('community/follow','react-form'); echo '<input type="hidden" name="user_id" value="'.(int)$p['user_id'].'"><input type="hidden" name="return_to" value="dashboard/community"><button class="text-button">دنبال کردن</button></form>'; $out.=ob_get_clean(); }
                $out.='<a class="text-button" href="'.h(url('member/'.$p['user_id'])).'">پروفایل مهارتی</a>';
            }
            $out.='</div><h2>'.h($p['title']).'</h2><p>'.nl2br(h($p['body'])).'</p><div class="react-row">';
            ob_start(); community_post_controls($p,$me,'dashboard/community'); $out.=ob_get_clean();
            foreach (['save'=>'ذخیره'] as $kind=>$label) {
                $reacted=(bool)q('SELECT 1 FROM post_reactions WHERE post_id=? AND user_id=? AND kind=?',[$id,$me['id'],$kind])->fetchColumn();
                if ($reacted) $label='ذخیره‌شده';
                ob_start(); form_start('community/react','react-form');
                echo '<input type="hidden" name="post_id" value="'.$id.'"><input type="hidden" name="kind" value="'.h($kind).'"><input type="hidden" name="return_to" value="dashboard/community"><button class="text-button"'.($reacted?' disabled':'').'>'.h($label).' '.fa($saves).'</button></form>';
                $out.=ob_get_clean();
            }
            $out.='<a class="text-button" href="'.h(url('community/post/'.$id)).'" data-no-spa>نظر '.fa($replies).'</a></div>';
            $out.='<div class="comment-list">';
            foreach (q('SELECT r.user_id,r.body,r.created_at,u.name FROM community_replies r JOIN users u ON u.id=r.user_id WHERE r.post_id=? AND r.deleted_at IS NULL ORDER BY r.id',[$id])->fetchAll() as $reply) {
                $out.='<div class="comment"><a class="profile-link" href="'.h(url('member/'.$reply['user_id'])).'">'.h($reply['name'] ?: 'کاربر').'</a><p>'.nl2br(h($reply['body'])).'</p></div>';
            }
            $out.='</div>';
            ob_start(); form_start('community/comment','comment-form');
            echo '<input type="hidden" name="post_id" value="'.$id.'"><textarea name="body" required minlength="2" maxlength="2000" rows="2" placeholder="نظر خود را بنویسید…"></textarea><button class="btn btn-small btn-outline">ارسال نظر</button></form>';
            return $out.ob_get_clean().'</article>';
        };
        echo '<div class="panel-list">';
        if ($pinned) echo $renderPost($pinned);
        if (!$posts && !$pinned) echo '<div class="empty-state">هنوز پستی ثبت نشده است.</div>';
        foreach ($posts as $p) echo $renderPost($p);
        echo '</div><nav>';
        $filter=$savedOnly?'&saved=1':'';
        if ($page>1) linkto('dashboard/community?page='.($page-1).$filter,'صفحهٔ قبل','btn btn-outline');
        if (count($posts)===50) linkto('dashboard/community?page='.($page+1).$filter,'صفحهٔ بعد','btn btn-outline');
        echo '</nav>';
    } elseif ($sub==='payments') {
        panel_head('پرداخت‌ها','تاریخچه تراکنش‌های تأییدشده');
        payment_history($me,$role==='admin');
    } elseif ($sub==='gamification') {
        gamification_page((int)$me['id']);
    } elseif ($sub==='gamification/progress') {
        gamification_progress_page((int)$me['id']);
    } elseif ($sub==='activity' && $role!=='admin') {
        panel_head('فعالیت و Streak','هر روزی که واقعاً کار کرده باشی، در این تقویم ثبت می‌شود.');
        $kinds=[['projects','پروژه فعال','پروژه‌هایی که به فهرست خود اضافه کرده‌ای'],['challenge_progress','چالش شروع‌شده','چالش‌هایی که به فهرست خود اضافه کرده‌ای'],['enrollments','مقاله ذخیره‌شده','مقاله‌هایی که در مسیر یادگیری ذخیره کرده‌ای'],['community_posts','گفت‌وگوی انجمن','پست‌هایی که در انجمن منتشر کرده‌ای']];
        $counts=[]; foreach ($kinds as [$table]) $counts[$table]=(int)q("SELECT COUNT(*) FROM $table WHERE user_id=?",[$me['id']])->fetchColumn();
        // A day is active when at least one timestamped action happened on it.
        $days=q('SELECT day,SUM(hits) AS hits FROM ('
            .'SELECT substr(created_at,1,10) AS day,1 AS hits FROM projects WHERE user_id=? '
            .'UNION ALL SELECT substr(created_at,1,10),1 FROM enrollments WHERE user_id=? '
            .'UNION ALL SELECT substr(created_at,1,10),1 FROM challenge_progress WHERE user_id=? '
            .'UNION ALL SELECT substr(created_at,1,10),1 FROM community_posts WHERE user_id=? AND status=\'published\' AND deleted_at IS NULL '
            .') GROUP BY day ORDER BY day DESC LIMIT 60',[$me['id'],$me['id'],$me['id'],$me['id']])->fetchAll();
        $active=array_column($days,'day');
        $run=0; $cursor=new DateTimeImmutable('today',new DateTimeZone('UTC'));
        // Today without activity yet should not break yesterday's streak.
        if (!in_array($cursor->format('Y-m-d'),$active,true)) $cursor=$cursor->modify('-1 day');
        while (in_array($cursor->format('Y-m-d'),$active,true)) { $run++; $cursor=$cursor->modify('-1 day'); }
        $activeMonth=count(array_filter($active,fn($d)=>str_starts_with($d,gmdate('Y-m'))));
        $week=array_fill(0,7,0);
        foreach ($days as $row) { $delta=(int)floor((time()-strtotime($row['day'].' UTC'))/86400); if ($delta>=0 && $delta<7) $week[6-$delta]+=(int)$row['hits']; }
        echo '<div class="stat-grid"><div class="stat-card"><span>Streak فعلی</span><strong>'.fa($run).' روز</strong></div><div class="stat-card"><span>روزهای فعال این ماه</span><strong>'.fa($activeMonth).'</strong></div><div class="stat-card"><span>روزهای ثبت‌شده</span><strong>'.fa(count($days)).'</strong></div><div class="stat-card"><span>کارهای این هفته</span><strong>'.fa(array_sum($week)).'</strong></div></div>';
        echo '<div class="panel-card"><h2>فعالیت هفته</h2><p class="muted">اندازه هر ستون نشان می‌دهد آن روز چقدر درگیر تمرین بوده‌ای.</p><div class="activity-strip">';
        $labels=[]; for ($i=6;$i>=0;$i--) $labels[]=ACTIVITY_LABELS[((int)gmdate('w',strtotime('-'.$i.' days'))+1)%7]; $top=max(1,max($week));
        foreach ($week as $i=>$value) echo '<div class="activity-day"><span class="activity-bar" style="height:'.round($value/$top*100).'%" title="'.h($labels[$i]).' · '.fa($value).' فعالیت"></span><small>'.h($labels[$i]).'</small></div>';
        echo '</div><p class="muted">یک روز فقط وقتی فعال شمرده می‌شود که دست‌کم یک کار واقعی در آن ثبت شده باشد؛ بازدید صفحه حساب نمی‌شود.</p></div>';
        echo '<div class="panel-columns"><section class="panel-card"><h2>شکست فعالیت</h2><div class="panel-list">';
        foreach ($kinds as [$table,$label,$hint]) echo '<div class="usage-row"><span>'.h($label).'<small class="muted"> · '.h($hint).'</small></span><strong>'.fa($counts[$table]).'</strong></div>';
        echo '</div></section><section class="panel-card"><h2>Streak چطور محاسبه می‌شود؟</h2><ul class="check-list"><li>هر روزی که دست‌کم یک کار واقعی ثبت کنی، برای آن روز شمرده می‌شود.</li><li>اگر یک روز کامل بی‌فعالیت بماند، شمارنده به صفر برمی‌گردد؛ روزهای قبلی حفظ می‌شوند.</li><li>فعالیت امروز که هنوز ثبت نشده، Streak دیروز را از بین نمی‌برد.</li></ul></section></div>';
    } elseif ($sub==='challenges') {
        ws_challenges($me);
    } elseif ($sub==='settings') {
        panel_head('تنظیمات','مدیریت اطلاعات حساب و فضای یادگیری.');
        echo '<section class="panel-card narrow"><h2>اطلاعات حساب</h2>';
        form_start('profile/account','stack-form');
        echo '<label>نام نمایشی<input name="name" minlength="2" maxlength="100" required value="'.h($me['name']).'"></label><label>شماره موبایل<input dir="ltr" disabled value="'.h($me['phone']).'"></label><p class="fine-print">شماره موبایل شناسهٔ ورود است و از این صفحه تغییر نمی‌کند.</p><button class="btn btn-primary">ذخیره نام</button></form></section><section class="panel-card"><h2>فضای یادگیری</h2><p>خرید اشتراک فعلاً متوقف است؛ میزکار با سهمیهٔ محدود و دورهٔ رایگان در دسترس‌اند. ارسال اعلان پیامکی و ایمیلی فعال نیست.</p>';
        linkto('dashboard/profile','پروفایل و مهارت‌ها','btn btn-outline');
        echo '</section>';
    } elseif ($role==='admin') admin_panel($sub);
    else { http_response_code(404); echo '<div class="empty-state">این بخش در دسترس نیست.</div>'; }
    echo '</main>';
}
function admin_panel(string $sub): void {
    if ($sub==='subscriptions') {
        echo '<div class="panel-heading"><h1>اشتراک‌ها</h1><p>فعال‌سازی دستی فقط بعد از تأیید پرداخت از مسیر رسمی انجام شود.</p></div><div class="panel-card narrow"><h2>فعال‌سازی اشتراک '.h(plan_period_phrase()).'</h2>'; form_start('admin/activate','stack-form'); echo '<label>شماره موبایل کاربر<input name="phone" type="tel" dir="ltr" placeholder="09123456789" required></label><label>پلن<select name="plan">'; foreach (PLANS as $id=>$p) if($id!=='free') echo '<option value="'.h($id).'">'.h($p['name']).'</option>'; echo '</select></label><button class="btn btn-primary">فعال‌سازی پس از تأیید پرداخت</button></form></div><div class="panel-card"><h2>اشتراک‌های اخیر</h2><div class="table-wrap"><table><thead><tr><th>شماره</th><th>پلن</th><th>وضعیت</th><th>پایان (UTC)</th></tr></thead><tbody>'; foreach (q('SELECT u.phone,s.plan,s.status,s.expires_at FROM subscriptions s JOIN users u ON u.id=s.user_id ORDER BY s.id DESC LIMIT 50')->fetchAll() as $r) echo '<tr><td dir="ltr">'.h($r['phone']).'</td><td>'.h(PLANS[$r['plan']]['name'] ?? $r['plan']).'</td><td>'.h($r['status']).'</td><td dir="ltr">'.h($r['expires_at']).'</td></tr>'; echo '</tbody></table></div></div>';
    } elseif ($sub==='users') {
        panel_head('کاربران','فهرست حساب‌های ثبت‌شده و وضعیت Lead و یادگیری آن‌ها.');
        try {
            $search=is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '';
            echo '<form method="get" class="admin-search"><label>جست‌وجوی نام<input name="q" value="'.h($search).'" maxlength="100" placeholder="نام کاربر را وارد کنید"></label><button class="btn btn-outline">جست‌وجو</button></form>';
            $rows=$search==='' ? q('SELECT id,name,phone,acquisition_source,acquisition_campaign,phone_verified_at FROM users ORDER BY id DESC LIMIT 100')->fetchAll() : q('SELECT id,name,phone,acquisition_source,acquisition_campaign,phone_verified_at FROM users WHERE name LIKE ? ORDER BY id DESC LIMIT 100',['%'.mb_substr($search,0,100).'%'])->fetchAll();
            echo '<div class="panel-card table-wrap"><table><thead><tr><th>نام و نام خانوادگی</th><th>شماره موبایل</th><th>پلن فعال</th><th>وضعیت کاربر</th><th>پیشرفت دوره</th><th>درس‌های تکمیل‌شده</th><th>وضعیت دوره</th><th>منبع جذب</th><th>کمپین</th></tr></thead><tbody>';
            if (!$rows) echo '<tr><td colspan="9" class="muted">کاربری مطابق جست‌وجو یافت نشد یا هنوز ثبت‌نامی انجام نشده است.</td></tr>';
            foreach ($rows as $r) {
                $stage=lead_stage_for_user((int)$r['id']);
                $learning=lead_progress_summary((int)$r['id']);
                $progress=$learning ? fa((string)round((float)$learning['percentage'],1)).'٪' : '—';
                $completed=$learning ? fa((int)$learning['completed']) : '—';
                $completion=match ($learning['status'] ?? null) {
                    'completed'=>'تکمیل‌شده',
                    'in_progress'=>'در حال یادگیری',
                    'not_started'=>'شروع‌نشده',
                    default=>'—'
                };
                $source=trim((string)($r['acquisition_source'] ?? '')) ?: 'Unknown';
                $campaign=trim((string)($r['acquisition_campaign'] ?? '')) ?: '—';
                echo '<tr><td>'.h(trim((string)$r['name']) ?: '—').'</td><td dir="ltr">'.h($r['phone']).'</td><td>'.h(PLANS[plan_for($r)]['name']).'</td><td>'.h($stage['label'] ?? '—').'</td><td dir="ltr">'.h($progress).'</td><td>'.h($completed).'</td><td>'.h($completion).'</td><td>'.h($source).'</td><td dir="ltr">'.h($campaign).'</td></tr>';
            }
            echo '</tbody></table></div>';
        } catch (Throwable $e) {
            echo '<div class="panel-card"><p class="muted">دریافت فهرست کاربران ممکن نشد. لطفاً دوباره تلاش کنید.</p></div>';
        }
    } elseif ($sub==='messages') {
        echo '<div class="panel-heading"><h1>پیام‌های تماس</h1><p>پیام‌های ثبت‌شده از فرم تماس.</p></div><div class="panel-list">'; foreach (q('SELECT * FROM contact_messages ORDER BY id DESC LIMIT 50')->fetchAll() as $r) echo '<div class="list-item"><div><h3>'.h($r['name']).' · '.h($r['phone']!=='' ? $r['phone'] : $r['email']).'</h3><div class="meta-row"><span class="pill">'.h($r['category']!=='' ? $r['category'] : 'بدون دسته').'</span></div><h4>'.h($r['subject']!=='' ? $r['subject'] : 'بدون موضوع').'</h4><p>'.nl2br(h($r['message'])).'</p></div><small>'.h($r['created_at']).'</small></div>'; echo '</div>';
    } elseif ($sub==='courses') {
        panel_head('دوره‌ها و درس‌ها','مدیریت ساختار دوره‌ها، انتشار محتوا، ویدیوی آپارات هر جلسه و ترتیب درس‌ها.');
        course_admin_forms();
        try {
            $courses=q('SELECT id,title,status FROM courses ORDER BY id ASC')->fetchAll();
            $lessons=q('SELECT id,course_id,title,position,status,video_url FROM lessons ORDER BY course_id ASC,position ASC,id ASC')->fetchAll();
            $byCourse=[];
            foreach ($lessons as $lesson) $byCourse[(int)$lesson['course_id']][]=$lesson;
            if (!$courses) echo '<div class="panel-card"><p class="muted">هنوز دوره‌ای ثبت نشده است.</p></div>';
            foreach ($courses as $course) {
                echo '<section class="panel-card"><h2>'.h($course['title']).'</h2><p>شناسه دوره: '.fa((int)$course['id']).' · Status: '.h($course['status'] ?? '—').'</p>';
                $items=$byCourse[(int)$course['id']] ?? [];
                if (!$items) echo '<p class="muted">این دوره هنوز درسی ندارد.</p>';
                else {
                    echo '<div class="table-wrap"><table><thead><tr><th>عنوان درس</th><th>ترتیب</th><th>وضعیت</th><th>ویدئو</th></tr></thead><tbody>';
                    foreach ($items as $lesson) echo '<tr><td>'.h($lesson['title']).' (ID: '.fa((int)$lesson['id']).')</td><td>'.fa((int)$lesson['position']).'</td><td>'.h($lesson['status'] ?? '—').'</td><td>'.(($lesson['video_url'] ?? '')!==''?'<a dir="ltr" href="'.h(lesson_aparat_watch((string)$lesson['video_url'])).'" target="_blank" rel="noopener noreferrer">'.h($lesson['video_url']).'</a>':'ثبت نشده').'</td></tr>';
                    echo '</tbody></table></div>';
                }
                echo '</section>';
            }
        } catch (Throwable $e) {
            echo '<div class="panel-card"><p class="muted">دریافت فهرست دوره‌ها و درس‌ها ممکن نشد. لطفاً دوباره تلاش کنید.</p></div>';
        }
    } elseif ($sub==='projects') {
        echo '<div class="panel-heading"><h1>کاتالوگ پروژه‌ها</h1><p>'.fa(count(PROJECTS)).' پروژه فعال در کاتالوگ.</p></div><div class="panel-card"><p class="muted">کاتالوگ از فایل محتوای برنامه بارگذاری می‌شود؛ ویرایش از پنل هنوز فعال نیست.</p>'; linkto('projects','مشاهده کاتالوگ ←','btn btn-outline'); echo '</div>';
    } elseif ($sub==='users-new') {
        panel_head('کاربران جدید','حساب‌هایی که تازه ثبت‌نام کرده‌اند.');
        echo '<div class="panel-card table-wrap"><table><thead><tr><th>نام</th><th>شماره</th><th>تاریخ عضویت</th></tr></thead><tbody>';
        foreach (q('SELECT name,phone,created_at FROM users ORDER BY id DESC LIMIT 30')->fetchAll() as $r) echo '<tr><td>'.h($r['name'] ?: '—').'</td><td dir="ltr">'.h($r['phone']).'</td><td>'.h(jdate($r['created_at'])).'</td></tr>';
        echo '</tbody></table></div>';
    } elseif ($sub==='catalog') {
        panel_head('پروژه‌ها','کاتالوگ پروژه‌های فعال پلتفرم.');
        echo '<div class="panel-card"><p class="muted">'.fa(count(PROJECTS)).' پروژه فعال در کاتالوگ برنامه.</p>'; linkto('projects','مشاهده کاتالوگ ←','btn btn-outline'); echo '</div>';
        project_cards();
    } elseif ($sub==='payments') {
        require_admin();
        panel_head('مدیریت پرداخت‌ها','تراکنش‌های واقعی زرین‌پال');
        payment_history(require_user(),true);
    } elseif ($sub==='analytics') {
        $since=gmdate('Y-m-d H:i:s',time()-30*86400);
        $rows=[['کاربران ۳۰ روز گذشته',(int)q('SELECT COUNT(*) FROM users WHERE created_at>=?',[$since])->fetchColumn()],['گفت‌وگوهای ۳۰ روز گذشته',(int)q("SELECT COUNT(*) FROM community_posts WHERE created_at>=? AND status='published' AND deleted_at IS NULL",[$since])->fetchColumn()],['پروژه‌های شروع‌شده',(int)q('SELECT COUNT(*) FROM projects')->fetchColumn()],['مقاله‌های ذخیره‌شده',(int)q('SELECT COUNT(*) FROM enrollments')->fetchColumn()]];
        panel_head('آمار و گزارش‌ها','روند فعالیت و درآمد پلتفرم.');
        echo '<div class="stat-grid">'; foreach ($rows as [$label,$value]) echo '<div class="stat-card"><span>'.h($label).'</span><strong>'.fa($value).'</strong></div>'; echo '</div>';
        $users=[]; for ($i=0;$i<8;$i++) $users[]=(int)q('SELECT COUNT(*) FROM users WHERE created_at>=? AND created_at<?',[gmdate('Y-m-d H:i:s',time()-($i+1)*7*86400),gmdate('Y-m-d H:i:s',time()-$i*7*86400)])->fetchColumn();
        $revenue=[]; foreach (PLANS as $id=>$p) if ($p['price']) $revenue[]=(int)q("SELECT COUNT(*) FROM subscriptions WHERE plan=?",[$id])->fetchColumn()*(int)$p['price'];
        while (count($revenue)<8) $revenue[]=0;
        echo '<div class="chart-grid"><section class="panel-card"><h2>ثبت‌نام کاربران</h2><p class="muted">کاربران جدید در ۸ هفته گذشته</p>'; bars(array_reverse($users),true); echo '</section><section class="panel-card"><h2>درآمد پلن‌ها</h2><p class="muted">درآمد ماهانه به تفکیک پلن</p>'; bars(array_slice($revenue,0,8)); echo '</section></div>';
        try {
            $cohort=admin_cohort_data();
            echo '<section class="panel-card cohort-card"><h2>ماندگاری کاربران</h2><p class="muted">مبنای cohort ماه ثبت‌نام است؛ فعالیت بر اساس رویدادهای واقعی جدول activities محاسبه شده است.</p>';
            if (!$cohort['rows']) echo '<div class="empty-state">برای شش ماه اخیر دادهٔ کافی برای cohort وجود ندارد.</div>';
            else {
                echo '<div class="table-wrap"><table class="cohort-table"><thead><tr><th>ماه ثبت‌نام</th><th>کاربران</th>'; foreach ($cohort['labels'] as $label) echo '<th>'.h($label).'</th>'; echo '</tr></thead><tbody>';
                foreach ($cohort['rows'] as $label=>$row) {
                    $cohortIndex=array_search($label,$cohort['labels'],true);
                    echo '<tr><th scope="row" dir="ltr">'.h($label).'</th><td>'.fa($row['size']).'</td>';
                    foreach ($cohort['labels'] as $index=>$month) {
                        $observed=count($cohort['labels'])-1-(int)$cohortIndex;
                        if ($index>$observed) { echo '<td dir="ltr">—</td>'; continue; }
                        $count=count($row['active'][$index] ?? []);
                        $rate=$row['size'] ? round($count/$row['size']*100) : 0;
                        echo '<td dir="ltr"><strong>'.fa($rate).'%</strong><small>'.fa($count).' نفر</small></td>';
                    }
                    echo '</tr>';
                }
                echo '</tbody></table></div>';
            }
            echo '</section>';
        } catch (Throwable $e) {
            echo '<section class="panel-card"><h2>ماندگاری کاربران</h2><p class="muted">دریافت دادهٔ cohort ممکن نشد. لطفاً دوباره تلاش کنید.</p></section>';
        }
        echo '<div class="panel-card"><h2>توزیع پلن‌ها</h2><div class="table-wrap"><table><thead><tr><th>پلن</th><th>اشتراک فعال</th></tr></thead><tbody>'; foreach (PLANS as $id=>$p) echo '<tr><td>'.h($p['name']).'</td><td>'.fa((int)q("SELECT COUNT(*) FROM subscriptions WHERE plan=? AND status='active' AND expires_at>?",[$id,gmdate('Y-m-d H:i:s')])->fetchColumn()).'</td></tr>'; echo '</tbody></table></div></div>';
    } elseif ($sub==='subscriptions') {
        $active=(int)q("SELECT COUNT(*) FROM subscriptions WHERE status='active' AND expires_at>?",[gmdate('Y-m-d H:i:s')])->fetchColumn();
        $proActive=(int)q("SELECT COUNT(DISTINCT user_id) FROM subscriptions WHERE plan='pro' AND status='active' AND expires_at>?",[gmdate('Y-m-d H:i:s')])->fetchColumn();
        panel_head('مدیریت اشتراک‌ها','وضعیت اشتراک‌های فعال و پلن فروش.');
        // Only figures the tables really hold: a subscriber count, not an
        // invented usage meter, and the price/period the checkout charges.
        echo '<div class="sub-layout"><section class="panel-card"><h2>اشتراک‌های فعال</h2><div class="usage-row"><span>کاربر با پلن پرو فعال</span><strong>'.fa($proActive).'</strong></div><div class="usage-row"><span>کل ردیف‌های اشتراک فعال</span><strong>'.fa($active).'</strong></div></section>';
        echo '<section class="plan-tile"><span class="eyebrow">پلن فروش</span><h2>پلن '.h(PLANS['pro']['name']).'</h2><p>'.money((int)PLANS['pro']['price']).' برای '.h(plan_period_phrase()).'</p>'; linkto('dashboard/payment-history','تاریخچهٔ پرداخت‌ها','btn btn-gold'); echo '</section></div>';
        echo '<div class="panel-card narrow"><h2>فعال‌سازی اشتراک '.h(plan_period_phrase()).'</h2>'; form_start('admin/activate','stack-form'); echo '<label>شماره موبایل کاربر<input name="phone" type="tel" dir="ltr" placeholder="09123456789" required></label><label>پلن<select name="plan">'; foreach (PLANS as $id=>$p) if($id!=='free') echo '<option value="'.h($id).'">'.h($p['name']).'</option>'; echo '</select></label><button class="btn btn-primary">فعال‌سازی پس از تأیید پرداخت</button></form></div>';
        echo '<div class="panel-card"><h2>اشتراک‌های اخیر</h2><div class="table-wrap"><table><thead><tr><th>شماره</th><th>پلن</th><th>وضعیت</th><th>پایان</th></tr></thead><tbody>'; foreach (q('SELECT u.phone,s.plan,s.status,s.expires_at FROM subscriptions s JOIN users u ON u.id=s.user_id ORDER BY s.id DESC LIMIT 50')->fetchAll() as $r) echo '<tr><td dir="ltr">'.h($r['phone']).'</td><td>'.h(PLANS[$r['plan']]['name'] ?? $r['plan']).'</td><td>'.h($r['status']).'</td><td>'.h(jdate($r['expires_at'])).'</td></tr>'; echo '</tbody></table></div></div>';
    } elseif ($sub==='support') {
        panel_head('پشتیبانی','تیکت‌های باز و اولویت‌بندی آن‌ها.');
        $open=(int)q("SELECT COUNT(*) FROM tickets WHERE status<>'closed'")->fetchColumn();
        echo '<div class="panel-card narrow-left"><span class="pill">صف درخواست‌های پشتیبانی</span><h2>'.fa($open).' تیکت باز</h2><p class="muted">تیکت‌های اولویت‌دار را بررسی یا تیکت جدیدی ایجاد کن.</p><button type="button" class="btn btn-primary" data-toggle="#ticket-form">ایجاد تیکت</button></div>';
        echo '<div id="ticket-form" class="panel-card narrow" hidden><h2>تیکت جدید</h2>'; form_start('tickets/create','stack-form'); echo '<input type="hidden" name="request_key" value="'.h(bin2hex(random_bytes(12))).'"><label>موضوع<input name="subject" required minlength="5" maxlength="180"></label><label>اولویت<select name="priority">'; foreach (TICKET_PRIORITIES as $pr) echo '<option value="'.h($pr).'">'.h($pr).'</option>'; echo '</select></label><label>شرح مشکل<textarea name="body" required minlength="10" maxlength="5000" rows="5"></textarea></label><button class="btn btn-primary">ثبت تیکت</button></form></div>';
        echo '<div class="panel-list">'; $tickets=q('SELECT t.id,t.public_id,t.subject,t.category,t.priority,t.status,t.created_at,u.name,u.phone FROM tickets t JOIN users u ON u.id=t.user_id ORDER BY COALESCE(t.last_message_at,t.created_at) DESC, t.id DESC LIMIT 40')->fetchAll();
        // One query for every attachment on this page, grouped by ticket, so the
        // list stays a single round trip.
        $filesByTicket=[];
        if ($tickets) {
            $ids=array_map(static fn(array $row): int => (int)$row['id'],$tickets);
            $in=implode(',',array_fill(0,count($ids),'?'));
            foreach (q("SELECT ticket_id,id,original_name FROM ticket_attachments WHERE ticket_id IN ($in) ORDER BY id",$ids)->fetchAll() as $file) {
                $filesByTicket[(int)$file['ticket_id']][]=$file;
            }
        }
        if (!$tickets) echo '<div class="empty-state">هنوز تیکتی ثبت نشده است.</div>';
        foreach ($tickets as $t) {
            echo '<div class="list-item"><div><div class="meta-row"><span class="pill">'.h($t['priority']).'</span><span>'.h(support_status_label((string)$t['status'])).'</span><span>'.h(SUPPORT_CATEGORIES[$t['category']] ?? SUPPORT_CATEGORIES['other']).'</span><span dir="ltr">'.h($t['public_id']).'</span><span>'.h(jdate($t['created_at'])).'</span></div><h3>'.h($t['subject']).'</h3><p>'.h($t['name'] ?: mb_substr($t['phone'],0,4).'****').'</p>';
            if (!empty($filesByTicket[(int)$t['id']])) {
                echo '<p class="list-item__files">';
                foreach ($filesByTicket[(int)$t['id']] as $file) {
                    echo '<a href="'.h(url('tickets/attachment/'.(int)$file['id'])).'" target="_blank" rel="noopener">'.panel_icon('download',14).h((string)$file['original_name']).'</a> ';
                }
                echo '</p>';
            }
            echo '</div></div>';
        }
        echo '</div>';
    } elseif ($sub==='announcements') {
        panel_head('اعلان‌ها','آخرین رخدادهای مسیر یادگیری.');
        echo '<div class="panel-card narrow-left"><h2>ارسال اعلان</h2>'; form_start('announcements/send','stack-form'); echo '<label>عنوان<input name="title" required minlength="3" maxlength="255"></label><label>متن<textarea name="body" required minlength="5" maxlength="2000" rows="4"></textarea></label><button class="btn btn-primary">ارسال اعلان</button></form></div>';
        echo '<div class="panel-list">'; $rows=q('SELECT * FROM announcements ORDER BY id DESC LIMIT 30')->fetchAll();
        if (!$rows) { echo '<div class="empty-state">هنوز اعلانی ثبت نشده است.</div>'; foreach (ANNOUNCEMENTS as $a) echo '<div class="announce-card"><div><h2>'.h($a['title']).'</h2><p>'.h($a['body']).'</p></div><small>'.h($a['ago']).'</small></div>'; }
        else foreach ($rows as $a) echo '<div class="announce-card"><div><h2>'.h($a['title']).'</h2><p>'.h($a['body']).'</p></div><small>'.h(jdate($a['created_at'])).'</small></div>';
        echo '</div>';
    } elseif ($sub==='gamification' || $sub==='gamification/progress') {
        lp_progress_view((int)$me['id']);
    } elseif ($sub==='content') {
        panel_head('محتوا','مدیریت محتوای آموزشی و صفحات عمومی.');
        echo '<div class="panel-card narrow-left"><button type="button" class="btn btn-primary" data-toggle="#content-form">ایجاد محتوا</button></div>';
        echo '<div id="content-form" class="panel-card narrow" hidden><h2>محتوای جدید</h2>'; form_start('content/create','stack-form'); echo '<label>عنوان<input name="title" required minlength="3" maxlength="180"></label><label>نوع<select name="kind"><option value="مقاله">مقاله</option><option value="صفحه">صفحه</option></select></label><button class="btn btn-primary">ذخیره و انتشار</button></form></div>';
        echo '<div class="panel-card"><h2>آخرین آیتم‌ها</h2><div class="content-list">'; $rows=q('SELECT * FROM content_items ORDER BY id DESC LIMIT 30')->fetchAll();
        if (!$rows) $rows=array_map(fn($c)=>['id'=>null,'title'=>$c['title'],'kind'=>$c['kind'],'status'=>$c['status']],CONTENT_ITEMS);
        foreach ($rows as $c) { echo '<div class="content-row"><div><h3>'.h($c['title']).'</h3><span class="muted">'.h($c['kind']).' · '.h($c['status']).'</span></div><div class="content-actions">'; if ($c['id'] && $c['status']!=='منتشرشده') { form_start('content/publish'); echo '<input type="hidden" name="id" value="'.(int)$c['id'].'"><button class="btn btn-small btn-outline">انتشار</button></form>'; } echo '<span class="icon-btn" aria-hidden="true">✎</span></div></div>'; }
        echo '</div></div>';
    } elseif ($sub==='glossary' || str_starts_with($sub,'glossary/')) {
        admin_glossary_panel($sub);
    } elseif ($sub==='settings') {
        panel_head('تنظیمات سامانه','مدیریت تنظیمات مرتبط با هر بخش.');
        echo '<div class="settings-grid">'; foreach (SETTINGS_GROUPS as $g) { $cur=(string)q('SELECT svalue FROM settings WHERE skey=?',[$g['key']])->fetchColumn(); echo '<article class="setting-card"><div><h3>'.h($g['title']).'</h3><span class="muted">'.h($g['hint']).'</span></div>'; form_start('settings/save','setting-form'); echo '<input type="hidden" name="key" value="'.h($g['key']).'"><input name="value" value="'.h($cur).'" placeholder="مقدار تنظیم"><button class="btn btn-small btn-outline">ذخیره</button></form></article>'; }
        echo '</div>';
    } elseif ($sub==='messages') {
        panel_head('پیام‌های تماس','پیام‌های ثبت‌شده از فرم تماس.');
        echo '<div class="panel-list">'; foreach (q('SELECT * FROM contact_messages ORDER BY id DESC LIMIT 50')->fetchAll() as $r) echo '<div class="list-item"><div><h3>'.h($r['name']).' · '.h($r['phone']!=='' ? $r['phone'] : $r['email']).'</h3><div class="meta-row"><span class="pill">'.h($r['category']!=='' ? $r['category'] : 'بدون دسته').'</span></div><h4>'.h($r['subject']!=='' ? $r['subject'] : 'بدون موضوع').'</h4><p>'.nl2br(h($r['message'])).'</p></div><small>'.h(jdate($r['created_at'])).'</small></div>'; echo '</div>';
    } else { http_response_code(404); echo '<div class="empty-state">این بخش در دسترس نیست.</div>'; }
}

// Landing page: a conversion-focused standalone page inspired by managed-cloud
// platforms, built from the real PLANS and published courses. Renders inside
// the shared header/footer so site navigation stays intact.
function page_landing(): void {
    global $me;
    $paid=array_filter(PLANS,static fn(array $p): bool=>$p['price']>0);
    $planOrder=['free','pro'];

    echo '<main class="lp">';

    // Floating code fragments behind every section, the same decorative layer
    // the hero has always had. Hidden from assistive tech and from reduced
    // motion users; purely visual.
    $floatLayer=static function(): string {
        $chips=['import pandas as pd','model.fit(X, y)','for row in rows:','accuracy = 0.94','return result'];
        $html='<div class="lp-float" aria-hidden="true">';
        foreach ($chips as $chip) $html.='<span class="lp-float__chip">'.h($chip).'</span>';
        return $html.'</div>';
    };

    // 1 — Hero
    echo '<section class="lp-hero" aria-labelledby="lp-hero-title">'.$floatLayer().'<div class="lp__container"><div class="lp-hero__grid"><div class="lp-hero__copy"><h1 class="lp-hero__title" id="lp-hero-title">در کمتر از ۵ دقیقه،<br><em>ایده‌ات را به پروژه تبدیل کن</em></h1><p class="lp-hero__lede">Noventix محیطی آماده برای نوشتن، اجرا و ارائه پروژه‌های پایتون و هوش مصنوعی است؛ بدون درگیری با پیچیدگی راه‌اندازی محیط. کد بنویس، اجرا کن و مهارتت را با پروژه‌های واقعی بساز.</p><div class="lp-hero__actions">';
    linkto('register','شروع رایگان ←','lp__btn lp__btn--primary');
    linkto('course/'.FREE_COURSE_SLUG,'دیدن دوره‌ها','lp__btn lp__btn--ghost');
    echo '</div><ul class="lp-hero__proof"><li>میزکار کد آنلاین</li><li>مسیر پروژه‌محور</li><li>یادگیری به زبان فارسی</li></ul></div><div class="lp-hero__visual"><div class="lp-scene" aria-hidden="true"><canvas class="lp-scene__canvas" data-three-scene></canvas><span class="lp-scene__glow"></span></div><div class="lp-code" aria-label="نمونه اجرای کد پایتون در Noventix"><div class="lp-code__bar"><span class="lp-code__dots" aria-hidden="true"><i></i><i></i><i></i></span><span class="lp-code__file"><span class="lp-code__lang" dir="ltr">PYTHON</span><span dir="ltr">first_project.py</span></span><button type="button" class="lp-code__copy" data-copy-code aria-label="کپی کد نمونه">کپی</button></div><div class="lp-code__scroll"><pre class="lp-code__body" dir="ltr" tabindex="0" data-type-code aria-label="کد نمونه محاسبه میانگین نمرات"><code><span class="lp-code__line"><span class="tk-cm"># اولین پروژه: میانگین امتیازها</span></span>
<span class="lp-code__line"><span class="tk-kw">def</span> <span class="tk-fn">analyze</span>(scores):</span>
<span class="lp-code__line">    total = <span class="tk-fn">sum</span>(scores)</span>
<span class="lp-code__line">    <span class="tk-kw">return</span> total / <span class="tk-fn">len</span>(scores)</span>
<span class="lp-code__line"></span>
<span class="lp-code__line">scores = [<span class="tk-num">12</span>, <span class="tk-num">16</span>, <span class="tk-num">20</span>]</span>
<span class="lp-code__line">average = <span class="tk-fn">analyze</span>(scores)</span>
<span class="lp-code__line"><span class="tk-fn">print</span>(<span class="tk-str">f"Average: {average:.1f}"</span>)</span></code></pre></div><div class="lp-code__out"><span class="lp-code__out-dot" aria-hidden="true"></span><span dir="ltr">Average: 16.0</span><span class="lp-code__out-tag">اجرای امن · Python 3</span></div></div></div></div></div></section>';

    // 2 — Trust marquee (circular badges moving along a track)
    $trustItems=[['میزکار پایتون','◇'],['پروژه‌های واقعی','◈'],['آزمون هر جلسه','✦'],['انجمن یادگیرندگان','⌘'],['واژه‌نامهٔ تخصصی','◇'],['پروفایل مهارتی','✳']];
    $trustMarkup=static function(array $items): string {
        $html='';
        foreach ($items as [$label,$mark]) $html.='<li class="lp-trust__item"><span class="lp-trust__disc" aria-hidden="true">'.h($mark).'</span><span class="lp-trust__text">'.h($label).'</span></li>';
        return $html;
    };
    echo '<section class="lp-trust" aria-label="چه چیزهایی همین حالا در دسترس است">'.$floatLayer().'<div class="lp__container"><p class="lp-trust__label">همین حالا در Noventix در دسترس</p></div><div class="lp-marquee lp-marquee--trust"><div class="lp-marquee__track"><ul class="lp-marquee__group">'.$trustMarkup($trustItems).'</ul><ul class="lp-marquee__group" aria-hidden="true">'.$trustMarkup($trustItems).'</ul></div></div></section>';
    // 3 — Differentiators
    // A few code lines rendered as small badges; decorative only, so they are
    // hidden from assistive tech and dropped entirely under reduced motion.
    $codeBadges=static function(array $lines): string {
        $html='<div class="lp-codebadges" aria-hidden="true">';
        foreach ($lines as $line) $html.='<span class="lp-codebadges__badge" dir="ltr">'.h($line).'</span>';
        return $html.'</div>';
    };
    echo '<section class="lp__section lp__section--tinted"><div class="lp__container"><div class="lp__head lp__head--center"><h2 class="lp__title">کاملاً متفاوت با مسیری که تا حالا رفته‌اید</h2><p class="lp__lede">ما کارهای دشوار محیط توسعه را از سر راهتان برداشته‌ایم تا فقط روی یادگیری و ساختن تمرکز کنید.</p></div><div class="lp-diff">';

    echo '<div class="lp-diff__row"><div class="lp-diff__body"><span class="lp-diff__kicker" aria-hidden="true">۱ / محیط آماده</span><h3>میزکار کد، بدون نصب و بدون تنظیمات</h3><p>در مرورگر کد بنویس، فایل و پوشه بساز و امن اجرا کن. لازم نیست برای اولین تمرین، محیط توسعه راه بیندازی؛ منابع همان لحظه در اختیار توست.</p></div><div class="lp-diff__visual"><div class="lp-mini"><div class="lp-mini__status"><span class="lp-mini__status-dot" aria-hidden="true"></span><span>محیط اجرا آماده است</span><span class="lp-mini__status-meta">READY</span></div><div class="lp-quota"><div class="lp-quota__cell"><strong>'.plan_number((int)PLANS['free']['quotas']['exec_seconds']).' ثانیه</strong><span>زمان اجرای هر پروژه</span></div><div class="lp-quota__cell"><strong>'.plan_size((int)PLANS['free']['quotas']['ram_mb']).'</strong><span>حافظهٔ اجرا</span></div><div class="lp-quota__cell"><strong>Python 3</strong><span>نسخهٔ پیش‌فرض</span></div><div class="lp-quota__cell"><strong>ذخیرهٔ خودکار</strong><span>بدون از دست رفتن کار</span></div></div></div></div></div>';

    echo '<div class="lp-diff__row"><div class="lp-diff__body"><span class="lp-diff__kicker" aria-hidden="true">۲ / مسیر روشن</span><h3>جلسه‌ها گام‌به‌گام باز می‌شوند</h3><p>هر جلسه با محتوای روشن و کوتاه شروع می‌شود و تا آزمون آن را نگذرانی، جلسهٔ بعد باز نمی‌شود. این ساختار باعث می‌شود پیشرفت واقعی و نه ظاهری داشته باشی.</p></div><div class="lp-diff__visual"><div class="lp-mini"><ul class="lp-timeline"><li class="lp-timeline__item lp-timeline__item--ok"><strong>جلسهٔ اول تکمیل شد</strong><span class="lp-timeline__meta">آزمون ۱۰۰٪ · باز شد</span></li><li class="lp-timeline__item lp-timeline__item--ok"><strong>جلسهٔ دوم تکمیل شد</strong><span class="lp-timeline__meta">آزمون ۱۰۰٪ · باز شد</span></li><li class="lp-timeline__item lp-timeline__item--run"><strong>جلسهٔ سوم — در حال یادگیری</strong><span class="lp-timeline__meta">آزمون پایان جلسه</span></li><li class="lp-timeline__item"><strong>جلسهٔ چهارم</strong><span class="lp-timeline__meta">پس از عبور از آزمون قبل</span></li></ul></div></div></div>';

    echo '<div class="lp-diff__row"><div class="lp-diff__body"><span class="lp-diff__kicker" aria-hidden="true">۳ / تمرین واقعی</span><h3>از فهمیدن تا ساختن، با پروژه</h3><p>هر مفهوم روی یک مسئلهٔ واقعی پیاده می‌شود: از تمرین‌های مقدماتی پایتون تا تحلیل داده و یادگیری ماشین. نتیجه‌اش نمونه‌کاری است که می‌توانی ارائه کنی.</p></div><div class="lp-diff__visual"><div class="lp-mini"><div class="lp-mini__status"><span class="lp-mini__status-dot" aria-hidden="true"></span><span>پیشرفت مسیر یادگیری</span><span class="lp-mini__status-meta">LIVE</span></div><div class="lp-meter"><div class="lp-meter__row"><span class="lp-meter__label">مقدماتی</span><span class="lp-meter__track"><span class="lp-meter__fill" style="width:100%"></span></span><span class="lp-meter__val">۱۰۰٪</span></div><div class="lp-meter__row"><span class="lp-meter__label">داده</span><span class="lp-meter__track"><span class="lp-meter__fill" style="width:68%"></span></span><span class="lp-meter__val">۶۸٪</span></div><div class="lp-meter__row"><span class="lp-meter__label">یادگیری ماشین</span><span class="lp-meter__track"><span class="lp-meter__fill lp-meter__fill--gold" style="width:34%"></span></span><span class="lp-meter__val">۳۴٪</span></div></div></div></div></div>';

    echo '</div></div></section>';

    // 4 — Feature loop: the cards ride a continuous rail that never stops,
    // duplicating the set so the loop has no seam. Hovering pauses it.
    $features=[
        ['میزکار کد آنلاین','◇','ادیتور، مدیریت فایل و اجرای امن پایتون در مرورگر؛ بدون نصب چیزی.'],
        ['آزمون پایان جلسه','✦','تعمیق یادگیری با آزمون هدفمند؛ عبور از هر جلسه، پیش‌نیاز جلسهٔ بعد.'],
        ['مسیر پروژه‌محور','◈','از تمرین‌های مقدماتی تا تحلیل داده و یادگیری ماشین، روی مسئله‌های واقعی.'],
        ['انجمن یادگیرندگان','⌘','پرسش، هم‌اندیشی و راه‌حل‌های بهتر در کنار بقیهٔ اعضای جامعه.'],
        ['واژه‌نامهٔ تخصصی','◆','اصطلاحات هوش مصنوعی، یادگیری ماشین و علم داده با تعریف روشن.'],
        ['پروفایل مهارتی','✳','پیشرفت واقعی بر اساس پروژه‌های تأییدشده، نه فقط کلیک ویدیو.'],
    ];
    $featureMarkup=static function(array $items): string {
        $html='';
        foreach ($items as $index=>[$label,$mark,$desc]) $html.='<li class="lp-disc"><span class="lp-disc__step" aria-hidden="true">'.fa(str_pad((string)($index+1),2,'0',STR_PAD_LEFT)).'</span><span class="lp-disc__badge" aria-hidden="true">'.h($mark).'</span><strong class="lp-disc__title">'.h($label).'</strong><span class="lp-disc__desc">'.h($desc).'</span></li>';
        return $html;
    };
    echo '<section class="lp__section lp__section--tinted" aria-labelledby="lp-features-title">'.$floatLayer().'<div class="lp__container"><div class="lp__head lp__head--center"><h2 class="lp__title" id="lp-features-title">هر آنچه برای یادگیری و ساختن لازم داری</h2><p class="lp__lede">ابزارهای آموزش، تمرین و اجرا در یک محیط یکپارچه، بدون پراکندگی. مسیر خودش جلو می‌رود؛ برای خواندن هر کارت، روی آن بمان.</p></div></div><div class="lp-marquee lp-marquee--features" aria-label="امکانات پلتفرم"><div class="lp-marquee__track"><ul class="lp-marquee__group">'.$featureMarkup($features).'</ul><ul class="lp-marquee__group" aria-hidden="true">'.$featureMarkup($features).'</ul></div></div></section>';

    // 5 — Workflow steps
    echo '<section class="lp__section lp__section--tinted" aria-labelledby="lp-flow-title">'.$floatLayer().'<div class="lp__container"><div class="lp__head lp__head--center"><h2 class="lp__title" id="lp-flow-title">از ثبت‌نام تا اولین اجرا</h2><p class="lp__lede">نیازی به دانش پیش‌زمینه از زیرساخت نداری؛ مسیر روشن است.</p></div>'.$codeBadges(['python3 main.py','print(result)','accuracy = 0.94']).'<ol class="lp-steps">';
    $steps=[
        ['۱','حساب بساز','با شماره و رمز، حساب رایگانت را بساز و وارد شو. برای شروع کامل، دورهٔ مقدماتی و پروژه‌های عمومی در دسترس‌اند.'],
        ['۲','میزکار را انتخاب کن','پروژه‌ات را از فهرست انتخاب کن یا از صفر بساز. فایل‌ها، پوشه و کد در میزکار خصوصی تو ذخیره می‌شوند.'],
        ['۳','اجرا کن و پیشرفت بگیر','کد را اجرا کن، نتیجه را ببین و با آزمون جلسه‌ها جلو برو. هر قدم یک پروژه و یک مهارت قابل ارائه.'],
    ];
    foreach ($steps as [$num,$title,$desc]) echo '<li class="lp-step"><span class="lp-step__num" aria-hidden="true">'.h($num).'</span><h3>'.h($title).'</h3><p>'.h($desc).'</p></li>';
    echo '</ol></div></section>';

    // 5b — Courses: the same card the courses pages render, so a course looks
    // the same wherever it appears.
    $courseRows=array_slice(courses_index_rows(),0,3);
    if ($courseRows) {
        echo '<section class="lp__section lp__section--popular" aria-labelledby="lp-popular-title">'.$floatLayer().'<div class="lp__container"><div class="lp__head lp__head--center"><h2 class="lp__title" id="lp-popular-title">مسیرهای پیشنهادی این ماه</h2></div><div class="lp-home-courses">';
        $enrolled=courses_enrollments($me);
        echo '<div class="cc-grid cc-grid--home">';
        foreach ($courseRows as $i=>$row) echo course_card_html($row,$me,course_card_holds($row,$me,$enrolled),$i);
        echo '</div><div class="center-link" style="margin-top:2rem">';
        linkto('courses','دیدن همهٔ دوره‌ها ←','btn btn-outline');
        echo '</div></div></div></section>';
    }

    // 6 — Projects: the home page's own cards, same markup and look
    echo '<section class="lp__section lp__section--tinted lp__section--home-cards" aria-labelledby="lp-projects-title">'.$floatLayer().'<div class="lp__container"><div class="lp__head lp__head--split"><div class="lp__head-copy"><div class="lp__head-row"><h2 class="lp__title" id="lp-projects-title">پروژه‌هایی برای دنیای واقعی</h2>';
    linkto('projects','همهٔ پروژه‌ها ←','lp__btn lp__btn--ghost lp__btn--sm');
    echo '</div></div></div><div class="lp-home-cards"><div class="project-grid">'.implode('',array_map(static fn(int $i): string=>project_card_markup($i,PROJECTS[$i],project_cover($i)),array_slice(array_keys(PROJECTS),0,3))).'</div></div></div></section>';

    // 8 — Testimonials: one large card at a time, quote above the words,
    // arrows on both sides stepping through the voices.
    $voices=[
        ['سارا محمدی','از ترم دوم دنبال جایی بودم که فقط ویدیو نباشد. اینجا اولین بار کدم را اجرا کردم و خروجی گرفتم؛ همان لحظه فهمیدم چقدر چیز یاد نگرفته بودم.'],
        ['امیر رضایی','قبلاً برای هر تمرین باید محیط پایتون را روی لپ‌تاپم درست می‌کردم و نصف وقتم می‌رفت. حالا مستقیم می‌نویسم و اجرا می‌کنم؛ پروژه‌های تحلیل داده را همین‌جا تمام کردم.'],
        ['نگار کریمی','آزمون پایان هر جلسه باعث شد واقعاً بفهمم، نه اینکه فقط جلو بروم. وقتی جلسهٔ بعد باز شد، مطمئن بودم جلسهٔ قبل را بلدم.'],
    ];
    echo '<section class="lp__section" aria-labelledby="lp-voices-title">'.$floatLayer().'<div class="lp__container"><div class="lp__head lp__head--center"><h2 class="lp__title" id="lp-voices-title">مسیرشان را چطور شروع کردند</h2></div></div><div class="lp-quotes" data-quotes role="region" aria-roledescription="اسلایدر نظرات" aria-label="تجربهٔ یادگیرندگان"><div class="lp-quotes__frame">';
    foreach ($voices as $index=>[$name,$quote]) {
        echo '<figure class="lp-quote" data-quote data-index="'.fa((string)($index+1)).'" role="group" aria-roledescription="نظر" aria-label="نظر '.fa((string)($index+1)).' از '.fa((string)count($voices)).'"'.($index?' hidden':'').'><span class="lp-quote__mark" aria-hidden="true"></span><blockquote class="lp-quote__text"><p>'.h($quote).'</p></blockquote><figcaption class="lp-quote__who"><strong>'.h($name).'</strong></figcaption></figure>';
    }
    echo '</div><div class="lp-quotes__nav"><button type="button" class="lp-quotes__btn" data-quote-prev aria-label="نظر قبلی">‹</button><p class="lp-quotes__status" aria-live="polite">'.fa('1').' / '.fa((string)count($voices)).'</p><button type="button" class="lp-quotes__btn" data-quote-next aria-label="نظر بعدی">›</button></div><div class="lp-quotes__dots" data-quote-dots aria-hidden="true">';
    foreach ($voices as $index=>$voice) echo '<span'.($index===0?' class="is-active"':'').'></span>';
    echo '</div></div></section>';

    // 9 — Pricing (real PLANS data)
    echo '<section class="lp__section" id="lp-plans" aria-labelledby="lp-plans-title">'.$floatLayer().'<div class="lp__container"><div class="lp__head lp__head--center"><h2 class="lp__title" id="lp-plans-title">برای هر هدف، یک مسیر رشد</h2><p class="lp__lede">دو پلن ساده: رایگان برای شروع و پرو برای کار جدی؛ هر پلن منابع اجرا و سقف پروژهٔ خودش را دارد.</p></div><div class="lp-pricing__grid">';
    foreach ($planOrder as $id) {
        $p=PLANS[$id];
        $featured=$id==='pro';
        echo '<article class="lp-plan'.($featured?' lp-plan--featured':'').'" data-plan="'.h($id).'"><span class="lp-plan__tag">'.h($p['tag']).'</span><h3 class="lp-plan__name">پلن '.h($p['name']).'</h3><div class="lp-plan__price">'.($p['price']?money((int)$p['price']).'<small> / '.plan_period_label().'</small>':'رایگان<small> برای همیشه</small>').'</div><p class="lp-plan__desc">'.h($p['summary']).'</p><ul class="lp-plan__list">';
        foreach (array_slice(plan_features($id),0,4) as $feature) echo '<li>'.h($feature).'</li>';
        echo '</ul><div class="lp-plan__cta">';
        // The free plan is not for sale, so its button starts a free account
        // instead of opening a purchase; only the paid plan says "خرید پلن".
        if ($id==='free') { linkto($me?'dashboard':'register','شروع رایگان ←','lp__btn lp__btn--primary lp__btn--sm lp__btn--block'); }
        elseif (plan_is_available($id)) { plan_purchase_button($id,'lp__btn '.($featured?'lp__btn--gold':'lp__btn--primary').' lp__btn--sm lp__btn--block'); }
        else linkto('courses#plans','دیدن جزئیات پلن','lp__btn lp__btn--ghost lp__btn--sm lp__btn--block');
        echo '</div></article>';
    }
    echo '</div><div class="center-link" style="margin-top:2rem">'; linkto('courses#plans','مقایسهٔ کامل امکانات پلن‌ها ←','btn btn-outline'); echo '</div></div></section>';

    // 9 — FAQ
    echo '<section class="lp__section lp__section--tinted" aria-labelledby="lp-faq-title">'.$floatLayer().'<div class="lp__container"><div class="lp__head lp__head--center"><h2 class="lp__title" id="lp-faq-title">پیش از شروع، بدان</h2></div><div class="lp-faq">';
    $faqs=[
        ['میزکار کد به چه دانشی نیاز دارد؟','فقط آشنایی مقدماتی با پایتون کافی است. جلسه‌ها از مفاهیم پایه شروع می‌شوند و اگر تجربهٔ قبلی نداری، از مسیر مقدماتی و دوره‌های پایه وارد شو.'],
        ['اجرای کد چقدر امن است؟','کدها در محیط ایزوله و با سهمیهٔ منابع محدود اجرا می‌شوند. زمان اجرا، حافظه و حجم فایل هر پلن مشخص است و اعداد دقیق در صفحهٔ قیمت‌گذاری آمده است.'],
        ['آیا رمز عبور و اطلاعات من محافظت می‌شود؟','حساب‌ها با شماره و رمز محافظت می‌شوند و دسترسی به هر بخش با پلن یا خرید دوره تعیین می‌شود. جزئیات در صفحهٔ حریم خصوصی توضیح داده شده است.'],
        ['هزینهٔ پلن‌ها چطور محاسبه می‌شود؟','پلن‌ها دورهٔ '.plan_period_phrase().' دارند و قیمت هر پلن در همین صفحه نمایش داده می‌شود. برای خرید دوره‌های مستقل، مسیر سبد خرید جدا از پلن است.'],
        ['می‌توانم بعداً پلنم را تغییر دهم؟','بله. امکانات و سقف منابعت از پلن فعلی خوانده می‌شود؛ برای ارتقا به صفحهٔ قیمت‌گذاری برو و پلن مناسب را انتخاب کن.'],
    ];
    foreach ($faqs as $i=>[$q,$a]) echo '<details class="lp-faq__item"'.($i===0?' open':'').'><summary>'.h($q).'</summary><div class="lp-faq__body"><p>'.h($a).'</p></div></details>';
    echo '</div></div></section>';
    // FAQPage markup so the same answers can surface as rich results.
    $faqData=['@context'=>'https://schema.org','@type'=>'FAQPage','mainEntity'=>array_map(static fn(array $faq): array=>['@type'=>'Question','name'=>$faq[0],'acceptedAnswer'=>['@type'=>'Answer','text'=>$faq[1]]],$faqs)];
    echo '<script type="application/ld+json">'.json_encode($faqData,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT).'</script>';

    // 10 — Final CTA
    echo '<section class="lp__section"><div class="lp__container"><div class="lp-cta">'.$floatLayer().'<h2>پروژهٔ بعدی‌ات منتظر توست</h2><p>مسیرت را انتخاب کن، یاد بگیر و چیزی بساز که بتوانی به آن افتخار کنی.</p><div class="lp-cta__actions">';
    linkto($me?'dashboard':'register',$me?'ورود به پنل':'رایگان شروع کن ←','lp__btn lp__btn--gold');
    linkto('courses#plans','مشاهدهٔ پلن‌ها','lp__btn lp__btn--ghost');
    echo '</div></div></div></section>';

    echo '</main>';
}
