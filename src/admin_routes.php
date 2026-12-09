<?php
declare(strict_types=1);

/*
 * The panel's single route and navigation registry.
 *
 * Every internal page is described here exactly once: its title, its sidebar
 * label and icon, the group it belongs to, and the function that renders it.
 * The sidebar, the page header, the breadcrumb and the dispatcher all read this
 * array, so a task 03 module is one entry plus its page function — no view has
 * to be edited to make room for it.
 *
 * A route is only navigable while 'enabled' is true. The task 03 modules are
 * registered now so their place in the panel is fixed and their paths are
 * reserved, but they are not links and the dispatcher answers them with the
 * panel's own 404. An unimplemented module must never look usable or lead to a
 * blank page.
 */

function admin_routes(): array {
    static $routes;
    if ($routes!==null) return $routes;
    return $routes=[
        'admin'=>[
            'title'=>'داشبورد مدیریت',
            'nav'=>'داشبورد',
            'icon'=>'grid',
            'group'=>'overview',
            'description'=>'نمای کلی کسب‌وکار',
            'enabled'=>true,
            'handler'=>'admin_page_dashboard',
        ],
        'admin/analytics'=>[
            'title'=>'تحلیل و آمار',
            'nav'=>'تحلیل و آمار',
            'icon'=>'spark',
            'group'=>'business',
            'description'=>'روند رشد و شاخص‌های کلیدی',
            'enabled'=>true,
            'handler'=>'admin_page_analytics',
        ],
        'admin/cohort'=>[
            'title'=>'تحلیل Cohort',
            'nav'=>'تحلیل Cohort',
            'icon'=>'calendar',
            'group'=>'business',
            'description'=>'ماندگاری و رفتار گروه‌های کاربری',
            'enabled'=>true,
            'handler'=>'admin_page_cohort',
        ],
        'admin/users'=>[
            'title'=>'مدیریت کاربران',
            'nav'=>'مدیریت کاربران',
            'icon'=>'users',
            'group'=>'business',
            'description'=>'فهرست و وضعیت حساب‌های دانشجویی',
            'enabled'=>true,
            'handler'=>'admin_page_users',
        ],
        'admin/subscriptions'=>[
            'title'=>'اشتراک‌ها',
            'nav'=>'اشتراک‌ها',
            'icon'=>'card',
            'group'=>'business',
            'description'=>'پلن‌ها، تمدید و انقضا',
            'enabled'=>true,
            'handler'=>'admin_page_subscriptions',
        ],
        'admin/revenue'=>[
            'title'=>'درآمد و گزارش مالی',
            'nav'=>'درآمد و گزارش مالی',
            'icon'=>'badge',
            'group'=>'business',
            'description'=>'پرداخت‌ها و درآمد',
            'enabled'=>true,
            'handler'=>'admin_page_revenue',
        ],
        'admin/support'=>[
            'title'=>'پشتیبانی',
            'nav'=>'پشتیبانی',
            'icon'=>'lifebuoy',
            'group'=>'business',
            'description'=>'تیکت‌های دانشجویان',
            'enabled'=>true,
            'handler'=>'admin_page_support',
        ],
        'admin/messages'=>[
            'title'=>'پیام‌های کاربران',
            'nav'=>'پیام‌های کاربران',
            'icon'=>'mail',
            'group'=>'business',
            'description'=>'مشاهدهٔ پیام‌های مستقیم بین اعضا',
            'enabled'=>true,
            'handler'=>'admin_page_messages',
        ],
        'admin/community'=>[
            'title'=>'مدیریت پست‌های انجمن',
            'nav'=>'مدیریت پست‌ها',
            'icon'=>'note',
            'group'=>'community',
            'description'=>'مشاهده، بررسی و مدیریت محتوای منتشرشده توسط کاربران انجمن',
            'enabled'=>true,
            'handler'=>'admin_page_community_posts',
        ],
        'admin/community/posts/create'=>[
            'title'=>'ایجاد پست جدید',
            'nav'=>'ایجاد پست جدید',
            'icon'=>'plus',
            'group'=>'community',
            'description'=>'انتشار محتوای مدیریتی در انجمن',
            'enabled'=>true,
            'handler'=>'admin_page_community_post_create',
        ],
        'admin/community/rules'=>[
            'title'=>'قوانین انجمن',
            'nav'=>'قوانین انجمن',
            'icon'=>'flag',
            'group'=>'community',
            'description'=>'قوانین رسمی مشارکت در انجمن',
            'enabled'=>true,
            'handler'=>'admin_page_community_rules',
        ],
        'admin/community/moderation'=>[
            'title'=>'داشبورد نظارت',
            'nav'=>'داشبورد نظارت',
            'icon'=>'shield',
            'group'=>'moderation',
            'description'=>'وضعیت گزارش‌ها، تخلف‌ها و تعلیق‌های انجمن',
            'enabled'=>true,
            'handler'=>'admin_page_moderation_dashboard',
        ],
        'admin/community/reports'=>[
            'title'=>'گزارش‌های کاربران',
            'nav'=>'گزارش‌های کاربران',
            'icon'=>'flag',
            'group'=>'moderation',
            'description'=>'بررسی و تعیین تکلیف گزارش‌های ثبت‌شده',
            'enabled'=>true,
            'handler'=>'admin_page_moderation_reports',
        ],
        'admin/community/moderation/queue'=>[
            'title'=>'محتوای مشکوک',
            'nav'=>'محتوای مشکوک',
            'icon'=>'alert',
            'group'=>'moderation',
            'description'=>'صف بررسی محتوایی که تشخیص خودکار علامت زده است',
            'enabled'=>true,
            'handler'=>'admin_page_moderation_queue',
        ],
        'admin/community/violations'=>[
            'title'=>'مدیریت تخلفات',
            'nav'=>'مدیریت تخلفات',
            'icon'=>'note',
            'group'=>'moderation',
            'description'=>'سوابق تخلف‌های تأییدشدهٔ کاربران',
            'enabled'=>true,
            'handler'=>'admin_page_moderation_violations',
        ],
        'admin/community/suspended-users'=>[
            'title'=>'کاربران تعلیق‌شده',
            'nav'=>'کاربران تعلیق‌شده',
            'icon'=>'lock',
            'group'=>'moderation',
            'description'=>'تعلیق‌های فعال، منقضی و رفع‌شده',
            'enabled'=>true,
            'handler'=>'admin_page_moderation_suspended',
        ],
        'admin/help'=>[
            'title'=>'مرکز راهنما',
            'nav'=>'مرکز راهنما',
            'icon'=>'notebook',
            'group'=>'system',
            'description'=>'راهنمای بخش‌های پنل و قاعده‌های محاسبه',
            'enabled'=>true,
            'handler'=>'admin_page_help',
        ],
        'admin/account'=>[
            'title'=>'حساب و تنظیمات',
            'nav'=>'حساب و تنظیمات',
            'icon'=>'gear',
            'group'=>'system',
            'description'=>'اطلاعات حساب مالک و نشست‌های فعال',
            'enabled'=>true,
            'handler'=>'admin_page_account',
        ],
    ];
}

// Sidebar group headings, in the order they appear. A group with no route in
// the registry is simply not rendered, so the list can grow without leaving an
// empty heading behind.
function admin_nav_groups(): array {
    return [
        'overview'=>'نمای کلی',
        'business'=>'مدیریت کسب‌وکار',
        'community'=>'انجمن',
        'moderation'=>'نظارت بر انجمن',
        'system'=>'سیستم',
    ];
}

function admin_route_definition(string $path): ?array {
    return admin_routes()[$path] ?? null;
}

function admin_route_enabled(string $path): bool {
    $route=admin_route_definition($path);
    return $route!==null && $route['enabled']===true;
}

// Routes of one group in registry order, each with its path attached so the
// view never has to carry a second copy of the path.
function admin_nav_group_routes(string $group): array {
    $routes=[];
    foreach (admin_routes() as $path=>$route) {
        if ($route['group']!==$group) continue;
        $routes[$path]=$route;
    }
    return $routes;
}

// The trail for the page header. The dashboard is the root, so it is the only
// page whose trail is a single crumb; every other page hangs beneath it.
function admin_breadcrumb(string $path,array $extra=[]): array {
    $crumbs=[['label'=>'داشبورد','path'=>$path==='admin' ? null : 'admin']];
    if ($path!=='admin') {
        $route=admin_route_definition($path);
        $crumbs[]=['label'=>$route['nav'] ?? 'صفحه', 'path'=>null];
    }
    foreach ($extra as $crumb) $crumbs[]=$crumb;
    return $crumbs;
}
