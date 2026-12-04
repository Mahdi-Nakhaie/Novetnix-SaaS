<?php
declare(strict_types=1);

/*
 * The users module pages: the list, the detail page and the two management
 * actions.
 *
 * The pages own presentation only. Filtering, counting, sorting and every write
 * live in admin_users.php, so the same numbers the list shows are the numbers a
 * test can assert without going through HTML.
 */

function admin_page_users(array $owner,array $query): void {
    $filters=admin_user_filters($query);
    admin_panel_head('admin/users',$owner,'فهرست، جست‌وجو و بررسی حساب‌های کاربران Noventix.');

    try {
        $list=admin_users_list($filters);
    } catch (Throwable $e) {
        error_log('Admin users list failed: '.get_class($e));
        echo adm_error_state('فهرست کاربران بارگذاری نشد','داده‌های کاربران در این لحظه خوانده نشد. چند لحظه بعد دوباره تلاش کنید.',adm_url('admin/users'));
        admin_panel_foot();
        return;
    }

    admin_user_notice($query);

    echo '<section class="adm-welcome adm-welcome--compact">';
    echo '<div class="adm-welcome__text"><p class="adm-welcome__date">'.h(admin_datetime_fa(time())).'</p>'
        .'<h2 class="adm-welcome__title">مدیریت کاربران</h2>'
        .'<p class="adm-welcome__lead">همهٔ حساب‌های ثبت‌شده، با آخرین فعالیت و وضعیت حساب. جست‌وجو، فیلتر و مرتب‌سازی در سرور اعمال می‌شوند، پس آنچه می‌بینید دقیقاً همان چیزی است که در بازه و وضعیت انتخابی وجود دارد.</p></div>';
    echo '</section>';

    if ($filters['error']!==null) {
        echo '<div class="adm-alert" role="alert">'.adm_icon('alert',18).'<span>'.h((string)$filters['error']).'</span></div>';
    }

    echo admin_user_filters_bar($filters);

    $rows=[];
    foreach ($list['rows'] as $row) {
        $rows[]=[
            'user'=>'<div class="adm-user-cell"><span class="adm-user-cell__avatar" aria-hidden="true">'.h(admin_user_initial((string)$row['name'],(string)$row['phone'])).'</span>'
                .'<span class="adm-user-cell__text"><a class="adm-user-cell__name" href="'.h(adm_url('admin/users/'.(int)$row['id'])).'">'.h(admin_user_display_name((string)$row['name'],(string)$row['phone'])).'</a>'
                .'<span class="adm-user-cell__meta" dir="ltr">#'.(int)$row['id'].'</span></span></div>',
            // The mobile number is its own column: the owner scans it, copies it
            // and searches by it far more often than any other field.
            'phone'=>'<span class="adm-table__strong adm-facts__mono" dir="ltr">'.h((string)$row['phone']).'</span>',
            'status'=>adm_status(...array_values(admin_user_status_label((string)$row['status']))),
            'verified'=>admin_user_verified_badge((string)$row['phone_verified_at']),
            'created'=>'<span class="adm-table__muted">'.h(admin_user_date((string)$row['created_at'])).'</span>',
            'last'=>admin_user_last_activity($row['last_activity'] ?? null,$row['last_login'] ?? null),
            'education'=>admin_user_education_summary($row),
        ];
    }

    $keep=admin_user_query_state($filters);
    $sortUrl=static function(string $key,string $direction) use ($keep): string {
        $keep['usort']=$key;
        $keep['udir']=$direction;
        unset($keep['page']);
        return adm_url('admin/users',$keep);
    };

    echo '<div data-adm-live-results aria-live="polite" aria-busy="false">';
    adm_card_open([
        'title'=>'کاربران',
        'subtitle'=>'نمایش '.fa(count($list['rows'])).' کاربر از '.fa($list['filtered']).' نتیجهٔ فیلترشده',
        'actions'=>'<span class="adm-card__count">'.fa($list['total']).' حساب</span>'
            .adm_csv_button(adm_url('admin/export',['what'=>'users']+$keep)),
        'body_class'=>'adm-card__body adm-card__body--flush',
    ]);
    echo adm_table([
        'columns'=>[
            'user'=>['label'=>'کاربر'],
            'phone'=>['label'=>'شماره موبایل'],
            'status'=>['label'=>'وضعیت'],
            'verified'=>['label'=>'تأیید موبایل'],
            'created'=>['label'=>'ثبت‌نام','sort'=>'created'],
            'last'=>['label'=>'آخرین فعالیت','sort'=>'activity'],
            'education'=>['label'=>'پیشرفت'],
        ],
        'rows'=>$rows,
        'sort'=>['key'=>$filters['sort'],'dir'=>$filters['dir']],
        'sort_url'=>$sortUrl,
        'empty'=>[
            'title'=>'کاربری با این فیلترها پیدا نشد',
            'message'=>'عبارت جست‌وجو یا فیلترها را تغییر دهید.',
            'icon'=>'users',
        ],
        'pagination'=>$list['pages']>1
            ? adm_pagination($list['page'],$list['pages'],'admin/users',$keep)
            : '',
    ]);
    adm_card_close();
    echo '</div>';

    admin_panel_foot();
}

function admin_user_filters_bar(array $filters): string {
    $fields=adm_search_input('q',$filters['q'],'نام، نام خانوادگی، موبایل یا شناسه')
        .adm_select('status',$filters['status'],[''=>'همهٔ وضعیت‌ها']+admin_user_statuses(),'وضعیت حساب');
    if (SMS_VERIFICATION_ENABLED) {
        $fields.=adm_select('verified',$filters['verified'],[''=>'همهٔ حساب‌ها','yes'=>'تأییدشده','no'=>'تأییدنشده'],'تأیید موبایل');
    }
    $fields.=adm_date_range('from','to',$filters['from']!==null?admin_local_day($filters['from']):'',$filters['to']!==null?admin_local_day(gmdate('Y-m-d H:i:s',strtotime($filters['to'].' UTC')-86400)):'');
    $fields.=adm_select('usort',$filters['sort'],['created'=>'تاریخ ثبت‌نام','activity'=>'آخرین فعالیت','login'=>'آخرین ورود'],'مرتب‌سازی');

    return adm_filter_toolbar([
        'action'=>url('admin/users'),
        'extra'=>['udir'=>$filters['dir']],
        'fields'=>$fields,
        'reset_url'=>url('admin/users'),
        'live'=>true,
        'live_target'=>'[data-adm-live-results]',
    ]);
}

// The query state a page link has to carry so filters survive pagination and
// sorting. Empty values are dropped, which keeps the URL readable.
function admin_user_query_state(array $filters): array {
    $state=[];
    if ($filters['q']!=='') $state['q']=$filters['q'];
    if ($filters['status']!=='') $state['status']=$filters['status'];
    if ($filters['verified']!=='') $state['verified']=$filters['verified'];
    if ($filters['from']!==null) $state['from']=admin_local_day($filters['from']);
    if ($filters['to']!==null) $state['to']=admin_local_day(gmdate('Y-m-d H:i:s',strtotime($filters['to'].' UTC')-86400));
    $state['usort']=$filters['sort'];
    $state['udir']=$filters['dir'];
    return $state;
}

/* -------------------------------------------------------------------------
 * Detail
 * ---------------------------------------------------------------------- */

function admin_page_user_detail(array $owner,int $userId,array $query): void {
    try {
        $detail=admin_user_detail($userId);
    } catch (Throwable $e) {
        error_log('Admin user detail failed: '.get_class($e));
        admin_panel_head('admin/users',$owner,'جزئیات حساب کاربر.');
        echo adm_error_state('اطلاعات کاربر بارگذاری نشد','داده‌های این حساب در این لحظه خوانده نشد. چند لحظه بعد دوباره تلاش کنید.',adm_url('admin/users'));
        admin_panel_foot();
        return;
    }
    if ($detail===null) {
        admin_page_not_found($owner,'admin/users/'.$userId);
        return;
    }

    $user=$detail['user'];
    $name=admin_user_display_name((string)$user['name'],(string)$user['phone']);
    admin_panel_head('admin/users',$owner,'جزئیات حساب '.$name.'.',null,[
        ['label'=>'مدیریت کاربران','path'=>'admin/users'],
        ['label'=>$name,'path'=>null],
    ]);
    admin_user_notice($query);

    $status=admin_user_status_label((string)$user['status']);
    echo '<section class="adm-user-hero">';
    echo '<div class="adm-user-hero__identity"><span class="adm-user-hero__avatar" aria-hidden="true">'.h(admin_user_initial((string)$user['name'],(string)$user['phone'])).'</span>'
        .'<div><h2 class="adm-user-hero__name">'.h($name).'</h2>'
        .'<p class="adm-user-hero__meta"><span dir="ltr">'.h((string)$user['phone']).'</span><span class="adm-dot" aria-hidden="true"></span><span dir="ltr">#'.(int)$user['id'].'</span></p>'
        .'<p class="adm-user-hero__badges">'.adm_status($status['label'],$status['tone'])
        .admin_user_verified_badge((string)$user['phone_verified_at']).'</p></div></div>';
    echo '<div class="adm-user-hero__actions"><a class="adm-btn adm-btn--ghost adm-btn--sm" href="'.h(adm_url('admin/users')).'">'.adm_icon('chevron-right',16).'<span>بازگشت به فهرست</span></a>'
        .admin_user_action_controls($user,$owner).'</div>';
    echo '</section>';

    if ((string)$user['status']==='suspended') {
        echo '<div class="adm-alert adm-alert--warn" role="status">'.adm_icon('lock',18).'<span><strong>این حساب تعلیق شده است.</strong> '
            .'دلیل: '.h((string)($user['suspended_reason'] ?? '—')).' · زمان: '.h(admin_datetime_fa((int)strtotime((string)$user['suspended_at'].' UTC')))
            .' · توسط: '.h((string)($detail['suspended_by'] ?? 'نامشخص')).'</span></div>';
    }

    admin_user_account_card($detail);
    admin_user_education_section($detail);
    admin_user_subscription_section($detail);
    admin_user_activity_section($userId,$query);

    admin_user_suspend_dialog($user,$owner);
    admin_user_reactivate_dialog($user,$owner);
    admin_panel_foot();
}

function admin_user_account_card(array $detail): void {
    $user=$detail['user'];
    $facts=[
        'نام و نام خانوادگی'=>h(admin_user_display_name((string)$user['name'],(string)$user['phone'])),
        'شماره موبایل'=>'<span dir="ltr" class="adm-facts__mono">'.h((string)$user['phone']).'</span>',
        'شناسه کاربری'=>'<span dir="ltr">#'.(int)$user['id'].'</span>',
        'تاریخ ثبت‌نام'=>h(admin_user_date((string)$user['created_at'])),
        'وضعیت حساب'=>adm_status(...array_values(admin_user_status_label((string)$user['status']))),
        'تأیید شماره موبایل'=>admin_user_verified_badge((string)$user['phone_verified_at']),
        'آخرین ورود'=>$detail['last_login']!==null ? h(admin_user_date($detail['last_login'])) : '<span class="adm-table__muted">بدون ورود ثبت‌شده</span>',
        'آخرین فعالیت'=>$detail['last_activity']!==null ? h(admin_user_date($detail['last_activity'])) : '<span class="adm-table__muted">بدون فعالیت ثبت‌شده</span>',
    ];
    adm_card_open([
        'title'=>'اطلاعات حساب',
        'subtitle'=>'شناسه و وضعیت این حساب',
        'actions'=>adm_csv_button(adm_url('admin/export',['what'=>'user-account','id'=>(int)$user['id']])),
        'body_class'=>'adm-card__body adm-card__body--flush',
    ]);
    echo adm_facts_table($facts);
    adm_card_close(['body_class'=>'adm-card__body adm-card__body--flush']);
}

function admin_user_education_section(array $detail): void {
    $progress=$detail['progress'];
    $cards=[
        ['label'=>'دوره‌های شروع‌شده','value'=>$progress['started'],'available'=>true,'icon'=>'play','tone'=>'brand','hint'=>'دوره‌هایی با حداقل یک درس باز'],
        ['label'=>'دوره‌های تکمیل‌شده','value'=>$progress['completed'],'available'=>true,'icon'=>'check','tone'=>'ok','hint'=>'همهٔ درس‌های دوره تکمیل شده'],
        ['label'=>'پروژه‌های افزوده','value'=>$detail['projects'],'available'=>true,'icon'=>'folder','tone'=>'slate','hint'=>'پروژه‌های این حساب'],
        ['label'=>'XP','value'=>$detail['xp'],'available'=>true,'icon'=>'spark','tone'=>'gold','hint'=>'فقط از پروژه‌های ارزیابی‌شده'],
    ];
    echo '<div class="adm-section-head"><h2 class="adm-section-head__title">وضعیت آموزشی</h2>'
        .'<p class="adm-section-head__lead">فقط داده‌هایی که پلتفرم ثبت کرده است. حسابی که درسی باز نکرده، پیشرفتی هم ندارد.</p></div>';
    echo '<div class="adm-metrics">';
    foreach ($cards as $index=>$card) echo adm_metric_card('edu-'.$index,$card);
    echo '</div>';

    if (!$progress['courses']) {
        echo adm_empty_state('هنوز پیشرفت درسی ثبت نشده','این حساب هیچ درسی را باز نکرده است.','play');
        return;
    }

    $rows=[];
    foreach ($progress['courses'] as $course) {
        $rows[]=[
            'course'=>'<span class="adm-table__strong">'.h($course['title']).'</span>'
                .($progress['last_course'] && $progress['last_course']['id']===$course['id'] ? ' <span class="adm-badge adm-badge--brand">آخرین دوره</span>' : ''),
            'lessons'=>fa($course['lessons_completed']).' از '.fa($course['lessons_total']),
            'percent'=>'<span class="adm-progress" role="img" aria-label="'.h(admin_percent_text((float)$course['percent'])).'">'
                .'<span class="adm-progress__bar"><span class="adm-progress__fill" data-value="'.h((string)min(100,(float)$course['percent'])).'"></span></span>'
                .'<span class="adm-progress__num">'.admin_percent_text($course['percent']).'</span></span>',
            'seen'=>'<span class="adm-table__muted">'.h(admin_user_date($course['last_seen'])).'</span>',
        ];
    }
    adm_card_open([
        'title'=>'پیشرفت دوره‌ها',
        'subtitle'=>'درصد تکمیل بر اساس درس‌های تکمیل‌شدهٔ هر دوره',
        'actions'=>adm_csv_button(adm_url('admin/export',['what'=>'user-courses','id'=>(int)$detail['user']['id']])),
        'body_class'=>'adm-card__body adm-card__body--flush',
    ]);
    echo adm_table([
        'columns'=>[
            'course'=>['label'=>'دوره'],
            'lessons'=>['label'=>'درس‌ها','numeric'=>true],
            'percent'=>['label'=>'پیشرفت'],
            'seen'=>['label'=>'آخرین مشاهده'],
        ],
        'rows'=>$rows,
    ]);
    adm_card_close();
}

function admin_user_subscription_section(array $detail): void {
    $subscription=$detail['subscription'];
    adm_card_open([
        'title'=>'وضعیت اشتراک',
        'subtitle'=>'خلاصهٔ خواندنی؛ مدیریت اشتراک در ماژول خودش انجام می‌شود',
        'actions'=>$subscription!==null
            ? adm_csv_button(adm_url('admin/export',['what'=>'user-subscription','id'=>(int)$detail['user']['id']]))
            : '',
        'body_class'=>'adm-card__body adm-card__body--flush',
    ]);
    if ($subscription===null) {
        echo adm_empty_state('اشتراکی ثبت نشده','برای این حساب هیچ ردیف اشتراکی در سیستم نیست.','card');
    } else {
        echo adm_facts_table([
            'پلن'=>'<span dir="ltr">'.h($subscription['plan']).'</span>',
            'وضعیت'=>adm_status($subscription['active'] ? 'فعال' : 'غیرفعال',$subscription['active'] ? 'ok' : 'neutral'),
            'شروع'=>h(admin_user_date($subscription['starts_at'])),
            'پایان'=>h(admin_user_date($subscription['expires_at'])),
        ]);
    }
    adm_card_close(['body_class'=>'adm-card__body adm-card__body--flush']);
}

function admin_user_activity_section(int $userId,array $query): void {
    $kind=(string)($query['kind'] ?? '');
    if (!in_array($kind,['','login','learning'],true)) $kind='';
    $page=max(1,(int)($query['page'] ?? 1));
    $activity=admin_user_activity($userId,$page,ADMIN_USER_ACTIVITY_PAGE_SIZE,$kind);

    $rows=[];
    foreach ($activity['rows'] as $row) {
        [$label,$tone]=admin_user_event_label((string)$row['event_name']);
        $rows[]=[
            'when'=>'<span class="adm-table__muted">'.h(admin_user_date((string)$row['created_at'])).'</span>',
            'event'=>'<span class="adm-table__strong">'.h($label).'</span><span class="adm-table__code" dir="ltr">'.h((string)$row['event_name']).'</span>',
            'tone'=>adm_status($label,$tone),
        ];
    }

    $tabs='<div class="adm-tabs adm-tabs--inline" role="group" aria-label="نوع فعالیت">';
    foreach ([''=>'همهٔ رویدادها','login'=>'ورودها','learning'=>'فعالیت آموزشی'] as $key=>$label) {
        $tabs.='<a class="adm-tabs__tab'.($kind===$key?' is-active':'').'" href="'.h(adm_url('admin/users/'.$userId,$key===''?[]:['kind'=>$key])).'"'
            .($kind===$key?' aria-current="true"':'').'>'.h($label).'</a>';
    }
    $tabs.='</div>';

    $keep=$kind==='' ? [] : ['kind'=>$kind];
    adm_card_open([
        'title'=>'فعالیت کاربر',
        'subtitle'=>'رویدادهای ثبت‌شدهٔ این حساب، از جدید به قدیم',
        'actions'=>'<span class="adm-card__count">'.fa($activity['total']).' رویداد</span>'
            .adm_csv_button(adm_url('admin/export',['what'=>'user-activity','id'=>$userId]+$keep)),
        'body_class'=>'adm-card__body adm-card__body--flush',
    ]);
    echo '<div class="adm-card__toolbar">'.$tabs.'</div>';
    echo adm_table([
        'columns'=>[
            'when'=>['label'=>'زمان'],
            'event'=>['label'=>'رویداد'],
            'tone'=>['label'=>'نوع'],
        ],
        'rows'=>$rows,
        'empty'=>['title'=>'فعالیتی ثبت نشده','برای این حساب در سیستم رویدادی ثبت نشده است.','clock'],
        'pagination'=>$activity['pages']>1
            ? adm_pagination($activity['page'],$activity['pages'],'admin/users/'.$userId,$keep)
            : '',
    ]);
    adm_card_close();
}

/* -------------------------------------------------------------------------
 * Actions
 * ---------------------------------------------------------------------- */

// The suspend and reactivate controls. The forms are real POSTs to the panel's
// own endpoints with the session CSRF token; the dialogs only ask first, so the
// operation still works with scripting off.
function admin_user_action_controls(array $user,array $owner): string {
    if ((string)$user['role']!=='student') return '';
    if ((string)$user['status']==='suspended') {
        return '<button class="adm-btn adm-btn--primary adm-btn--sm" type="button" data-adm-dialog-open="adm-user-reactivate">'.adm_icon('refresh',16).'<span>فعال‌سازی مجدد</span></button>';
    }
    return '<button class="adm-btn adm-btn--danger adm-btn--sm" type="button" data-adm-dialog-open="adm-user-suspend">'.adm_icon('lock',16).'<span>تعلیق حساب</span></button>';
}

// The dialog id and form id are parameters so a page that lists several
// accounts (the messages viewer) can render one unique dialog per sender
// without duplicating this markup or the reason field's rules.
function admin_user_suspend_dialog(array $user,array $owner,string $dialogId='adm-user-suspend',string $formId='adm-user-suspend-form'): void {
    if ((string)$user['role']!=='student' || (string)$user['status']==='suspended') return;
    $csrf=admin_csrf_token();
    $name=admin_user_display_name((string)$user['name'],(string)$user['phone']);
    $subject='<div class="adm-dialog__subject">'
        .'<span class="adm-dialog__subject-avatar" aria-hidden="true">'.h(admin_user_initial((string)$user['name'],(string)$user['phone'])).'</span>'
        .'<span class="adm-dialog__subject-text"><span class="adm-dialog__subject-name">'.h($name).'</span>'
        .'<span class="adm-dialog__subject-meta" dir="ltr">'.h((string)$user['phone']).' · #'.(int)$user['id'].'</span></span></div>';
    $body='<div class="adm-dialog__warning">'.adm_icon('lock',18)
        .'<span>با ثبت تعلیق، همهٔ نشست‌های باز این کاربر بسته می‌شود و ورود بعدی مسدود می‌ماند. اطلاعات او حذف نمی‌شود و هر زمان می‌توانید حساب را فعال کنید.</span></div>'
        .$subject
        .'<form id="'.h($formId).'" class="adm-form" action="'.h(url('admin/users/'.(int)$user['id'].'/suspend')).'" method="post">'
        .'<input type="hidden" name="csrf" value="'.h($csrf).'">'
        .adm_field([
            'name'=>'reason','label'=>'دلیل تعلیق','type'=>'textarea','required'=>true,'rows'=>4,
            'placeholder'=>'مثلاً: نقض شرایط استفاده یا درخواست پشتیبانی',
            'help'=>'این متن ذخیره می‌شود و همان‌جا که کاربر تلاش می‌کند وارد شود به او نشان داده می‌شود؛ روشن و محترمانه بنویسید.',
        ])
        .'</form>';
    echo adm_dialog([
        'id'=>$dialogId,
        'class'=>'adm-dialog--wide',
        'title'=>'تعلیق حساب',
        'description'=>'دسترسی این کاربر به پلتفرم متوقف می‌شود و دلیل آن برای خودش نمایش داده خواهد شد.',
        'body'=>$body,
        'actions'=>'<button class="adm-btn adm-btn--ghost" type="button" data-adm-dialog-cancel>انصراف</button>'
            .'<button class="adm-btn adm-btn--danger" type="submit" form="'.h($formId).'">'.adm_icon('lock',16).'<span>تعلیق حساب</span></button>',
    ]);
}

function admin_user_reactivate_dialog(array $user,array $owner,string $dialogId='adm-user-reactivate'): void {
    if ((string)$user['role']!=='student' || (string)$user['status']!=='suspended') return;
    $name=admin_user_display_name((string)$user['name'],(string)$user['phone']);
    $body='<div class="adm-dialog__subject">'
        .'<span class="adm-dialog__subject-avatar" aria-hidden="true">'.h(admin_user_initial((string)$user['name'],(string)$user['phone'])).'</span>'
        .'<span class="adm-dialog__subject-text"><span class="adm-dialog__subject-name">'.h($name).'</span>'
        .'<span class="adm-dialog__subject-meta" dir="ltr">'.h((string)$user['phone']).' · #'.(int)$user['id'].'</span></span></div>';
    echo adm_dialog([
        'id'=>$dialogId,
        'title'=>'فعال‌سازی مجدد حساب',
        'description'=>'کاربر می‌تواند دوباره وارد شود و دلیل تعلیق از حساب او پاک می‌شود. این عملیات در گزارش پنل ثبت می‌شود.',
        'body'=>$body,
        'form_action'=>url('admin/users/'.(int)$user['id'].'/reactivate'),
        'csrf'=>admin_csrf_token(),
        'confirm_label'=>'فعال‌سازی',
        'tone'=>'primary',
    ]);
}

/* -------------------------------------------------------------------------
 * POST
 * ---------------------------------------------------------------------- */

// Handles the module's two write endpoints. Returns false for any other path so
// the panel's existing POST router keeps working unchanged.
function admin_users_handle_post(string $path): bool {
    if (!preg_match('~^admin/users/([1-9][0-9]{0,18})/(suspend|reactivate)$~D',$path,$matches)) return false;
    $owner=admin_current();
    if ($owner===null) admin_require();
    if (!admin_csrf_valid()) admin_csrf_refuse();
    $userId=(int)$matches[1];
    $action=$matches[2];

    if ($action==='suspend') {
        $result=admin_user_suspend($userId,(string)($_POST['reason'] ?? ''),(int)$owner['id']);
    } else {
        $result=admin_user_reactivate($userId,(int)$owner['id']);
    }

    if (!$result['ok']) {
        if ($result['code']==='not_found') { admin_page_not_found($owner,'admin/users/'.$userId); exit; }
        $code=$result['code']==='state' ? 'state' : ($result['code']==='forbidden' ? 'forbidden' : 'invalid');
        admin_redirect('admin/users/'.$userId.'?done='.$code);
    }
    admin_redirect('admin/users/'.$userId.'?done='.$result['code']);
}

/* -------------------------------------------------------------------------
 * Small view helpers
 * ---------------------------------------------------------------------- */

function admin_user_display_name(string $name,string $phone): string {
    $name=trim($name);
    return $name!=='' ? $name : 'کاربر '.substr($phone,-4);
}

function admin_user_initial(string $name,string $phone): string {
    $name=trim($name);
    return $name!=='' ? mb_strtoupper(mb_substr($name,0,1)) : substr($phone,-2);
}

// A stored UTC timestamp as the owner's local Jalali date and time.
function admin_user_date(string $utc): string {
    $timestamp=strtotime($utc.' UTC');
    if ($timestamp===false) return '—';
    return admin_datetime_fa($timestamp);
}

function admin_user_verified_badge(string $verifiedAt): string {
    if (!SMS_VERIFICATION_ENABLED) {
        return '<span class="adm-badge adm-badge--neutral" title="تأیید پیامکی در این نسخه فعال نیست">غیرفعال</span>';
    }
    return $verifiedAt!=='' ? adm_status('تأییدشده','ok') : adm_status('تأییدنشده','warn');
}

function admin_user_last_activity(mixed $lastActivity,mixed $lastLogin): string {
    if ($lastActivity===null || $lastActivity==='') {
        return '<span class="adm-table__muted">بدون فعالیت</span>';
    }
    return '<span class="adm-table__muted">'.h(admin_user_date((string)$lastActivity)).'</span>';
}

function admin_user_education_summary(array $row): string {
    $lessons=(int)($row['lessons_completed'] ?? 0);
    if ($lessons===0) return '<span class="adm-table__muted">—</span>';
    return '<span class="adm-badge adm-badge--ok">'.fa($lessons).' درس</span>';
}

function admin_percent_text(float $percent): string {
    return fa(str_replace('.','٫',rtrim(rtrim(number_format($percent,1,'.',''),'0'),'.'))).'٪';
}

// Kept for the pages that already call it; the two field labels are gone and
// the inputs now share the compact date-range look.
function adm_daterange_labeled(string $fromName,mixed $from,string $toName,mixed $to): string {
    return adm_date_range(
        $fromName,
        $toName,
        $from!==null ? admin_local_day((string)$from) : '',
        $to!==null ? admin_local_day(gmdate('Y-m-d H:i:s',strtotime((string)$to.' UTC')-86400)) : ''
    );
}

// The outcome banner after a management action. It is driven by the redirect's
// own query string, so it survives a page reload and needs no session storage.
function admin_user_notice(array $query): void {
    $done=(string)($query['done'] ?? '');
    if ($done==='') return;
    $messages=[
        'suspended'=>['ok','حساب کاربر تعلیق شد و نشست‌های باز آن بسته شد.'],
        'active'=>['ok','حساب کاربر فعال شد و می‌تواند دوباره وارد شود.'],
        'state'=>['warn','وضعیت حساب تغییر نکرد؛ عملیات با وضعیت فعلی سازگار نبود.'],
        'forbidden'=>['warn','این عملیات فقط برای حساب دانشجویان مجاز است.'],
        'invalid'=>['warn','دلیل تعلیق معتبر نبود؛ عملیات انجام نشد.'],
        'renewed'=>['ok','اشتراک تمدید شد و در گزارش پنل ثبت شد.'],
    ];
    if (!isset($messages[$done])) return;
    [$tone,$text]=$messages[$done];
    $icon=$tone==='ok' ? 'check' : 'alert';
    echo '<div class="adm-alert'.($tone==='ok'?' adm-alert--ok':' adm-alert--warn').'" role="status">'.adm_icon($icon,18).'<span>'.h($text).'</span></div>';
}
