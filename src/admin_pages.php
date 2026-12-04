<?php
declare(strict_types=1);

/*
 * The panel's pages.
 *
 * A page function receives the resolved owner and the request's query array,
 * renders itself inside the shared shell, and is named by the registry in
 * admin_routes.php. Access is decided before a page function is called, so
 * nothing in this file reads a cookie or checks a session.
 *
 * Each page resolves its data in one call and catches a data failure at the
 * page boundary: a broken query renders an error card inside the shell instead
 * of an empty page or the site-wide 503.
 */

function admin_page_dashboard(array $owner,array $query): void {
    $range=admin_range_parse($query);
    admin_panel_head('admin',$owner,'نمای کلی کسب‌وکار Noventix.');
    $payload=null;
    $loadError=null;
    try {
        $payload=admin_dashboard_payload($range);
    } catch (Throwable $e) {
        error_log('Admin dashboard data failed: '.get_class($e));
        $loadError='داده‌های داشبورد در این لحظه خوانده نشد. چند لحظه بعد دوباره تلاش کنید.';
    }

    echo '<section class="adm-welcome">';
    echo '<div class="adm-welcome__text"><p class="adm-welcome__date">'.h(admin_datetime_fa(time())).'</p>'
        .'<h2 class="adm-welcome__title">خوش آمدید، <span dir="ltr">'.h((string)$owner['username']).'</span></h2>'
        .'<p class="adm-welcome__lead">این نمای کلی از داده‌های ثبت‌شدهٔ پلتفرم در بازهٔ انتخابی است. با تغییر بازه، شاخص‌ها و نمودارها هم‌زمان به‌روز می‌شوند.</p></div>';
    echo '<div class="adm-welcome__range">'.adm_range_picker($range,'admin',[],url('admin/api/dashboard')).'</div>';
    echo '</section>';

    if ($loadError!==null) {
        echo adm_error_state('داشبورد بارگذاری نشد',$loadError,adm_url('admin',['range'=>$range['key']]));
        admin_panel_foot();
        return;
    }

    echo '<div class="adm-metrics" data-adm-metrics>';
    foreach ($payload['metrics'] as $key=>$metric) echo adm_metric_card((string)$key,$metric);
    echo '</div>';

    $series=$payload['series'];
    echo '<div class="adm-charts">';
    echo adm_chart_card([
        'id'=>'chart-users','key'=>'users',
        'title'=>'ثبت‌نام روزانه',
        'description'=>'کاربران جدید در هر روز از بازهٔ «'.(string)$range['label'].'»',
        'kind'=>'line',
        'unit'=>'count',
        'series'=>['labels'=>array_column($series['labels'],'label'),'full'=>array_column($series['labels'],'full'),'values'=>$series['users']],
        'empty'=>'در این بازه ثبت‌نامی انجام نشده است.',
        'fallback'=>adm_series_table($series['labels'],$series['users'],'ثبت‌نام'),
    ]);
    echo adm_chart_card([
        'id'=>'chart-revenue','key'=>'revenue',
        'title'=>'درآمد روزانه',
        'description'=>'مجموع پرداخت‌های موفق در هر روز، به تومان',
        'kind'=>'bar',
        'unit'=>'toman',
        'series'=>['labels'=>array_column($series['labels'],'label'),'full'=>array_column($series['labels'],'full'),'values'=>$series['revenue']],
        'empty'=>'در این بازه پرداخت موفقی ثبت نشده است.',
        'fallback'=>adm_series_table($series['labels'],$series['revenue'],'درآمد',true),
    ]);
    echo '</div>';

    admin_dashboard_activity($range,$query);
    admin_panel_foot();
}

// The panel's own audit trail, with a working search, outcome filter, sort and
// pagination. This is the only list in task 02 that has enough rows to need
// them, and it is real data the panel already writes.
function admin_dashboard_activity(array $range,array $query): void {
    $outcome=(string)($query['aoutcome'] ?? '');
    if (!in_array($outcome,['success','failure','denied'],true)) $outcome='';
    $search=trim((string)($query['aq'] ?? ''));
    $sort=(string)($query['asort'] ?? 'desc')==='asc' ? 'asc' : 'desc';
    $page=max(1,(int)($query['page'] ?? 1));
    $keep=['range'=>$range['key']];
    if ($range['key']==='custom') $keep+=['from'=>$range['from_date'],'to'=>$range['to_date']];
    if ($search!=='') $keep['aq']=mb_substr($search,0,40);
    if ($outcome!=='') $keep['aoutcome']=$outcome;
    $keep['asort']=$sort;

    $events=admin_audit_events($page,6,['outcome'=>$outcome,'q'=>$search,'sort'=>$sort]);
    $rows=[];
    foreach ($events['rows'] as $row) {
        $rows[]=[
            'when'=>'<span class="adm-table__muted">'.h((string)$row['when']).'</span>',
            'event'=>'<span class="adm-table__strong">'.h((string)$row['label']).'</span><span class="adm-table__code" dir="ltr">'.h((string)$row['event']).'</span>',
            'outcome'=>adm_status((string)$row['label'],(string)$row['tone']),
        ];
    }

    $filters=adm_filter_toolbar([
        'action'=>url('admin'),
        'extra'=>$keep,
        'fields'=>adm_search_input('aq',$search,'جستجو در رویدادها')
            .adm_select('aoutcome',$outcome,[''=>'همهٔ نتیجه‌ها','success'=>'موفق','failure'=>'ناموفق','denied'=>'رد شده'],'نتیجه'),
        'reset_url'=>adm_url('admin',['range'=>$range['key']]),
    ]);

    adm_card_open([
        'title'=>'رویدادهای پنل',
        'subtitle'=>'آخرین رخدادهای امنیتی و عملیاتی این پنل، از گزارش داخلی خود پنل',
        'actions'=>'<span class="adm-card__count">'.fa($events['total']).' رویداد</span>'
            .adm_csv_button(adm_url('admin/export',['what'=>'audit','aq'=>$search,'aoutcome'=>$outcome,'asort'=>$sort])),
        'body_class'=>'adm-card__body adm-card__body--flush',
    ]);
    echo $filters;
    echo adm_table([
        'columns'=>[
            'when'=>['label'=>'زمان','sort'=>'when'],
            'event'=>['label'=>'رویداد'],
            'outcome'=>['label'=>'نتیجه'],
        ],
        'rows'=>$rows,
        'sort'=>['key'=>'when','dir'=>$sort],
        'sort_url'=>static fn(string $key,string $dir): string => adm_url('admin',array_merge($keep,['asort'=>$dir,'page'=>1])),
        'empty'=>[
            'title'=>$search!=='' || $outcome!=='' ? 'رویدادی با این فیلتر پیدا نشد' : 'هنوز رویدادی ثبت نشده است',
            'message'=>$search!=='' || $outcome!=='' ? 'عبارت جستجو یا فیلتر نتیجه را تغییر دهید.' : 'رویدادهای ورود، خروج و دسترسی این پنل در همین جدول ثبت می‌شوند.',
            'icon'=>'note',
        ],
        'pagination'=>adm_pagination($events['page'],$events['pages'],url('admin'),$keep),
    ]);
    adm_card_close(['body_class'=>'adm-card__body adm-card__body--flush']);
}

function admin_page_account(array $owner,array $query): void {
    $tab=(string)($query['tab'] ?? 'account');
    if (!in_array($tab,['account','sessions'],true)) $tab='account';
    admin_panel_head('admin/account',$owner,'اطلاعات حساب مالک و نشست‌های فعال پنل مدیریت.');
    $sessions=admin_active_sessions((int)$owner['id']);
    $currentSessionId=(int)($owner['session_id'] ?? 0);
    $currentSession=null;
    foreach ($sessions as $session) if ((int)$session['id']===$currentSessionId) $currentSession=$session;

    echo '<section class="adm-page-head"><div><h2 class="adm-page-head__title">حساب مالک</h2>'
        .'<p class="adm-page-head__lead">این صفحه فقط اطلاعات حساب مالک و نشست‌های فعال را نشان می‌دهد. تغییر رمز عبور و مدیریت مدیران در این نسخه فعال نیست.</p></div>'
        .'<span class="adm-badge adm-badge--ok">دسترسی مالک</span></section>';

    echo adm_tabs(['account'=>'اطلاعات حساب','sessions'=>'نشست‌های فعال'],$tab,url('admin/account'));

    if ($tab==='account') {
        adm_card_open([
            'title'=>'مشخصات حساب',
            'subtitle'=>'این مقادیر از حساب مالک در دیتابیس خوانده می‌شوند.',
            'actions'=>adm_csv_button(adm_url('admin/export',['what'=>'account'])),
            'body_class'=>'adm-card__body adm-card__body--flush',
        ]);
        echo adm_facts_table([
            'نام کاربری'=>'<span dir="ltr" class="adm-facts__mono">'.h((string)$owner['username']).'</span>',
            'نقش'=>adm_badge('مالک پلتفرم','brand'),
            'تاریخ ساخت حساب'=>h(admin_datetime_fa((int)$owner['created_at'])),
            'وضعیت حساب'=>adm_status('فعال','ok'),
            'شماره موبایل'=>'<span dir="ltr" class="adm-facts__mono">'.h(admin_phone_masked((string)$owner['phone'])).'</span>',
            'نشست این مرورگر'=>$currentSession!==null
                ? adm_status('فعال تا '.admin_datetime_fa((int)$currentSession['expires_at']),'ok')
                : adm_status('نامشخص','warn'),
        ]);
        adm_card_close();
    } else {
        $rows=[];
        foreach ($sessions as $session) {
            $isCurrent=(int)$session['id']===$currentSessionId;
            $rows[]=[
                'session'=>'<span class="adm-table__strong" dir="ltr">#'.h((string)$session['id']).'</span>'
                    .($isCurrent?' '.adm_badge('این مرورگر','brand'):''),
                'started'=>h(admin_datetime_fa((int)$session['created_at'])),
                'seen'=>h(admin_datetime_fa((int)$session['last_seen_at'])),
                'expires'=>h(admin_datetime_fa((int)$session['expires_at'])),
            ];
        }
        adm_card_open([
            'title'=>'نشست‌های فعال',
            'subtitle'=>'هر ورود موفق یک نشست جدا می‌سازد؛ بستن مرورگر نشست را فوراً پایان نمی‌دهد.',
            'actions'=>adm_csv_button(adm_url('admin/export',['what'=>'sessions'])),
            'body_class'=>'adm-card__body adm-card__body--flush',
        ]);
        echo adm_table([
            'columns'=>[
                'session'=>['label'=>'نشست'],
                'started'=>['label'=>'شروع'],
                'seen'=>['label'=>'آخرین فعالیت'],
                'expires'=>['label'=>'انقضای خودکار'],
            ],
            'rows'=>$rows,
            'empty'=>['title'=>'نشست فعالی نیست','message'=>'نشست این مرورگر همین حالا فعال است؛ این پیام نباید دیده شود.','icon'=>'lock'],
        ]);
        adm_card_close(['body_class'=>'adm-card__body adm-card__body--flush']);
    }

    adm_card_open(['title'=>'خروج از حساب','subtitle'=>'نشست این مرورگر بسته می‌شود. نشست‌های دیگر تا انقضای خودشان معتبر می‌مانند.','tone'=>'quiet']);
    echo '<div class="adm-danger-row"><p>برای پایان دادن به این نشست، خارج شوید. برای ورود دوباره به نام کاربری، شماره موبایل و رمز عبور نیاز دارید.</p>'
        .'<button class="adm-btn adm-btn--danger" type="submit" form="adm-logout-form" data-adm-logout-open>'.adm_icon('logout',18).'<span>خروج از پنل</span></button></div>';
    adm_card_close();
    admin_panel_foot();
}

// The last page a logged-in owner can reach: an unknown or not-yet-enabled
// path inside the real shell, so the panel answers in its own voice and the
// sidebar stays usable.
function admin_page_not_found(array $owner,string $path): void {
    http_response_code(404);
    admin_panel_head($path,$owner,'این صفحه در پنل مدیریت وجود ندارد.');
    echo '<section class="adm-page-head"><div><h2 class="adm-page-head__title">این صفحه در دسترس نیست</h2>'
        .'<p class="adm-page-head__lead">نشانی واردشده معتبر نیست یا این بخش هنوز در پنل فعال نشده است.</p></div></section>';
    echo adm_empty_state('صفحه پیدا نشد','از منوی کنار صفحه یکی از بخش‌های فعال را انتخاب کنید.','search',
        adm_btn('بازگشت به داشبورد',['variant'=>'primary','href'=>url('admin'),'icon'=>'grid']));
    admin_panel_foot();
}

// The dashboard's data endpoint. It is the same payload the first render used,
// so the script never has to know how a number is computed; it only formats.
// Anonymous callers get 401 JSON, never an HTML redirect, because a fetch()
// cannot act on a redirect to the login page.
function admin_api_dashboard(): void {
    header('Content-Type: application/json; charset=utf-8');
    $owner=admin_current();
    if ($owner===null) {
        http_response_code(401);
        echo json_encode(['error'=>'unauthorized','message'=>'نشست شما معتبر نیست. صفحه را دوباره بارگذاری کنید.'],JSON_UNESCAPED_UNICODE);
        return;
    }
    $range=admin_range_parse($_GET);
    if (($range['error'] ?? null)!==null) {
        http_response_code(400);
        echo json_encode(['error'=>'invalid_range','message'=>$range['error']],JSON_UNESCAPED_UNICODE);
        return;
    }
    try {
        $payload=admin_dashboard_payload($range);
    } catch (Throwable $e) {
        error_log('Admin dashboard API failed: '.get_class($e));
        http_response_code(503);
        echo json_encode(['error'=>'unavailable','message'=>'داده‌های داشبورد در این لحظه خوانده نشد.'],JSON_UNESCAPED_UNICODE);
        return;
    }
    echo json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
}
