<?php
declare(strict_types=1);

/*
 * The shell every internal admin page is rendered inside: document head,
 * sidebar, header and the content area.
 *
 * The shell reads its navigation from admin_routes(), never from a list kept
 * here. That is the whole reason a task 03 module needs one registry entry and
 * one page function: the sidebar, the page title and the breadcrumb follow
 * automatically.
 *
 * Layout is done with CSS grid and flex on purpose. There is no absolutely
 * positioned panel and no fixed height, so the page has one scroll container
 * and cannot produce a horizontal scrollbar; the mobile drawer is the same
 * sidebar, moved by a class on the body.
 */

function admin_panel_head(string $path,array $owner,string $description='',?string $title=null,array $extraCrumbs=[]): void {
    $route=admin_route_definition($path);
    $title=$title ?? (string)($route['title'] ?? 'پنل مدیریت');
    header('X-Robots-Tag: noindex, nofollow');
    echo '<!doctype html><html lang="fa" dir="rtl" class="no-js"><head><meta charset="utf-8">'
        .'<meta name="viewport" content="width=device-width,initial-scale=1">'
        .'<meta name="theme-color" content="#21112F">'
        .'<title>'.h($title).' | پنل مدیریت Noventix</title>'
        .'<meta name="description" content="'.h($description!=='' ? $description : 'پنل مدیریت Noventix').'">'
        .'<meta name="robots" content="noindex,nofollow">'
        .'<link rel="icon" href="/assets/favicon.webp?v=2" type="image/webp">'
        .'<link rel="stylesheet" href="/assets/style.css?v=46">'
        .'<link rel="stylesheet" href="/assets/admin-panel.css?v='.admin_asset_version('admin-panel.css').'">'
        .'</head><body class="adm">';
    echo '<a class="adm-skip" href="#adm-content">پرش به محتوای اصلی</a>';
    echo '<div class="adm-shell" data-adm-shell>';
    admin_sidebar($path,$owner);
    echo '<div class="adm-main">';
    admin_topbar($path,$owner,$title,$extraCrumbs);
    echo '<main class="adm-content" id="adm-content" tabindex="-1">';
}

function admin_panel_foot(): void {
    echo '</main></div></div>';
    echo '<button class="adm-scrim" type="button" aria-label="بستن منو" data-adm-drawer-close hidden></button>';
    echo admin_logout_dialog();
    echo adm_toast_region();
    echo '<script src="/assets/admin.js?v='.admin_asset_version('admin.js').'" defer></script>';
    echo '</body></html>';
}

function admin_sidebar(string $path,array $owner): void {
    echo '<aside class="adm-sidebar" id="adm-sidebar" aria-label="ناوبری پنل مدیریت">';
    echo '<div class="adm-sidebar__brand">'
        .'<a class="adm-brand" href="'.h(url('admin')).'"><img src="/assets/noventix-logo.webp?v=2" alt="" width="34" height="34">'
        .'<span class="adm-brand__text"><span class="adm-brand__name" lang="en" dir="ltr">Noventix</span><span class="adm-brand__tag">پنل مدیریت</span></span></a>'
        .adm_icon_btn('sidebar','جمع کردن منو',['variant'=>'ghost','size'=>'sm','class'=>'adm-sidebar__collapse','attrs'=>['data-adm-collapse'=>'1','aria-controls'=>'adm-sidebar','aria-expanded'=>'true']])
        .'</div>';
    echo '<nav class="adm-nav">';
    foreach (admin_nav_groups() as $groupKey=>$groupLabel) {
        $routes=admin_nav_group_routes($groupKey);
        if (!$routes) continue;
        echo '<div class="adm-nav__group"><p class="adm-nav__heading">'.h($groupLabel).'</p><ul class="adm-nav__list">';
        foreach ($routes as $routePath=>$route) {
            $isActive=$routePath===$path;
            $icon=adm_icon((string)$route['icon'],20);
            $label='<span class="adm-nav__label">'.h((string)$route['nav']).'</span>';
            if ($route['enabled']===true) {
                echo '<li><a class="adm-nav__link'.($isActive?' is-active':'').'" href="'.h(url($routePath)).'"'
                    .($isActive?' aria-current="page"':'').' data-tip="'.h((string)$route['nav']).'">'.$icon.$label.'</a></li>';
            } else {
                echo '<li><span class="adm-nav__link is-locked" aria-disabled="true" data-tip="'.h((string)$route['nav']).' — به‌زودی">'
                    .$icon.$label.'<span class="adm-nav__soon">به‌زودی</span></span></li>';
            }
        }
        echo '</ul></div>';
    }
    echo '</nav>';
    echo '<div class="adm-sidebar__foot">';
    echo '<div class="adm-owner"><span class="adm-owner__avatar" aria-hidden="true">'.h(mb_strtoupper(mb_substr((string)$owner['username'],0,1))).'</span>'
        .'<span class="adm-owner__text"><span class="adm-owner__name" dir="ltr">'.h((string)$owner['username']).'</span>'
        .'<span class="adm-owner__role">مالک پلتفرم</span></span>'
        .admin_logout_button()
        .'</div>';
    echo '</div>';
    echo '</aside>';
}

function admin_topbar(string $path,array $owner,?string $title=null,array $extraCrumbs=[]): void {
    $route=admin_route_definition($path);
    $title=$title ?? (string)($route['title'] ?? 'پنل مدیریت');
    echo '<header class="adm-topbar">';
    echo adm_icon_btn('sidebar','باز کردن منو',['variant'=>'ghost','class'=>'adm-topbar__menu','attrs'=>['data-adm-drawer-toggle'=>'1','aria-controls'=>'adm-sidebar','aria-expanded'=>'false']]);
    echo '<div class="adm-topbar__titles"><h1 class="adm-topbar__title">'.h($title).'</h1>'.adm_breadcrumb(admin_breadcrumb($path,$extraCrumbs)).'</div>';
    echo '<div class="adm-topbar__actions">';
    echo '<span class="adm-topbar__status">'.adm_status('نشست فعال','ok').'</span>';
    $menu='<a class="adm-menu__item" role="menuitem" href="'.h(url('admin/account')).'">'.adm_icon('gear',18).'<span>حساب و تنظیمات</span></a>'
        .'<div class="adm-menu__sep" role="separator"></div>'
        .'<button class="adm-menu__item adm-menu__item--danger" type="submit" form="adm-logout-form" role="menuitem">'.adm_icon('logout',18).'<span>خروج از پنل</span></button>';
    $trigger='<span class="adm-profile"><span class="adm-profile__avatar" aria-hidden="true">'.h(mb_strtoupper(mb_substr((string)$owner['username'],0,1))).'</span>'
        .'<span class="adm-profile__name" dir="ltr">'.h((string)$owner['username']).'</span>'.adm_icon('chevron-down',16).'</span>';
    echo adm_dropdown('adm-profile-menu',$trigger,$menu);
    echo '</div></header>';
}

// Logout has to be reachable from every page and has to work without scripting,
// so it is a real submit button inside a real form. The script asks for
// confirmation first; the form posts to the same guarded endpoint either way.
function admin_logout_button(string $label='خروج',string $class=''): string {
    return '<button class="adm-icon-btn adm-icon-btn--ghost adm-icon-btn--sm'.($class!==''?' '.h($class):'').'" type="submit"'
        .' form="adm-logout-form" aria-label="'.h($label).'" data-tip="'.h($label).'">'.adm_icon('logout',18).'</button>';
}

// The logout confirmation. The form it guards is a real POST to admin/logout
// with the session CSRF token; the dialog only asks before it is sent, and the
// sidebar button works without it when scripting is off.
function admin_logout_dialog(): string {
    $csrf=admin_csrf_token();
    return '<form id="adm-logout-form" action="'.h(url('admin/logout')).'" method="post" data-adm-logout-form hidden>'
        .'<input type="hidden" name="csrf" value="'.h($csrf).'"></form>'
        .adm_dialog([
            'id'=>'adm-logout-dialog',
            'title'=>'خروج از پنل مدیریت',
            'description'=>'نشست این مرورگر بسته می‌شود و برای ورود دوباره باید نام کاربری، شماره موبایل و رمز عبور را وارد کنید.',
            'actions'=>'<button class="adm-btn adm-btn--ghost" type="button" data-adm-dialog-cancel>انصراف</button>'
                .'<button class="adm-btn adm-btn--danger" type="button" data-adm-logout-confirm>خروج از پنل</button>',
        ]);
}
