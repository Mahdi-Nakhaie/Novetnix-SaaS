<?php
declare(strict_types=1);

/*
 * The supervision pages: dashboard, reports, the report review page, the
 * detection queue, violations and suspended accounts.
 *
 * The pages own presentation and the POST dispatch. Every read comes from
 * admin_moderation.php and every write from community_moderation.php, so a page
 * cannot invent a number or skip a rule the service enforces.
 */

function admin_moderation_notice(array $query): void {
    $done=(string)($query['done'] ?? '');
    if ($done==='') return;
    $messages=[
        'reviewing'=>['warn','گزارش در وضعیت «در حال بررسی» نگه داشته شد.'],
        'confirmed'=>['ok','گزارش تأیید شد و تخلف برای نویسنده ثبت شد.'],
        'rejected'=>['ok','گزارش رد شد و محتوای اصلی بدون تغییر ماند.'],
        'warned'=>['ok','اخطار برای کاربر ثبت شد و در حساب او نمایش داده می‌شود.'],
        'suspended'=>['ok','حساب کاربر به‌صورت موقت تعلیق شد.'],
        'lifted'=>['ok','تعلیق حساب رفع شد و کاربر می‌تواند دوباره مشارکت کند.'],
        'cleared'=>['ok','مورد از صف بررسی خارج شد؛ محتوا سالم تشخیص داده شد.'],
        'flag_confirmed'=>['ok','تخلف تأیید شد و برای نویسنده ثبت شد.'],
        'hidden'=>['ok','محتوا از دید عمومی خارج شد.'],
        'published'=>['ok','محتوا دوباره منتشر شد.'],
        'deleted'=>['ok','محتوا حذف نرم شد و گفت‌وگوهای زیر آن حفظ شدند.'],
        'removed'=>['ok','کامنت حذف شد و ساختار گفت‌وگو حفظ شد.'],
        'unchanged'=>['warn','وضعیت محتوا از قبل همین بود؛ تغییری ثبت نشد.'],
        'scanned'=>['ok','بررسی محتوای تازه انجام شد.'],
        'invalid'=>['warn','ورودی معتبر نبود؛ عملیات انجام نشد.'],
        'state'=>['warn','وضعیت رکورد تغییر کرده بود؛ صفحه را دوباره بارگذاری کنید.'],
        'forbidden'=>['warn','این عملیات برای این حساب مجاز نیست.'],
        'not_found'=>['warn','رکورد موردنظر پیدا نشد.'],
        'failed'=>['warn','عملیات انجام نشد؛ دوباره تلاش کنید.'],
    ];
    if (!isset($messages[$done])) return;
    [$tone,$text]=$messages[$done];
    adm_notice($text,$tone);
}

/* -------------------------------------------------------------------------
 * Dashboard
 * ---------------------------------------------------------------------- */

function admin_page_moderation_dashboard(array $owner,array $query): void {
    community_suspension_sweep();
    $range=admin_range_parse($query);
    admin_panel_head('admin/community/moderation',$owner,'وضعیت نظارت بر انجمن، گزارش‌های کاربران و اقدامات مدیریتی.');

    $stats=admin_moderation_stats($range);
    $series=admin_moderation_series($range);

    echo '<section class="adm-welcome adm-welcome--compact">';
    echo '<div class="adm-welcome__text"><p class="adm-welcome__date">'.h(admin_datetime_fa(time())).'</p>'
        .'<h2 class="adm-welcome__title">داشبورد نظارت بر انجمن</h2>'
        .'<p class="adm-welcome__lead">گزارش‌های کاربران، محتوای مشکوک، اخطارها و تعلیق‌ها در یک نما. نمودارها از بازهٔ انتخابی پیروی می‌کنند و کارت‌های وضعیت فعلی با برچسب مشخص شده‌اند.</p></div>';
    echo '<div class="adm-welcome__range">'.adm_range_picker($range,'admin/community/moderation').'</div>';
    echo '</section>';

    echo '<div class="adm-metrics">';
    echo adm_metric_card('new_reports',['label'=>'گزارش‌های بررسی‌نشده','value'=>$stats['new_reports'],'icon'=>'flag','tone'=>$stats['new_reports']>0?'warn':'ok','detail'=>$range['label'],'hint'=>'گزارش‌های این بازه که هنوز بررسی نشده‌اند.']);
    echo adm_metric_card('reviewing',['label'=>'در حال بررسی','value'=>$stats['reviewing'],'icon'=>'eye','tone'=>'brand','detail'=>$range['label'],'hint'=>'گزارش‌های این بازه که بررسی آن‌ها آغاز شده است.']);
    echo adm_metric_card('decided',['label'=>'رسیدگی‌شده در بازه','value'=>$stats['decided'],'icon'=>'check','tone'=>'ok','detail'=>$range['label'],'hint'=>'گزارش‌های تأیید یا ردشده در این بازه.']);
    echo adm_metric_card('queued',['label'=>'محتوای مشکوک در صف','value'=>$stats['queued'],'icon'=>'alert','tone'=>$stats['queued']>0?'warn':'ok','detail'=>$range['label'],'hint'=>'در این بازه صف شده است؛ تصمیم با بررسی انسانی است.']);
    echo adm_metric_card('suspended',['label'=>'تعلیق‌های ثبت‌شده','value'=>$stats['suspended'],'icon'=>'lock','tone'=>$stats['suspended']>0?'err':'ok','detail'=>$range['label'],'hint'=>'تعلیق‌هایی که در این بازه آغاز شده‌اند.']);
    echo adm_metric_card('warnings',['label'=>'اخطارهای صادرشده','value'=>$stats['warnings'],'icon'=>'mail','tone'=>'gold','detail'=>$range['label'],'hint'=>'اخطارهای ثبت‌شده برای کاربران در این بازه.']);
    echo '</div>';

    echo '<div class="adm-charts">';
    echo adm_chart_card([
        'id'=>'chart-mod-reports','key'=>'mod-reports',
        'title'=>'گزارش‌های کاربران',
        'description'=>'تعداد گزارش‌های ثبت‌شده در هر روز از بازهٔ «'.(string)$range['label'].'»',
        'kind'=>'line','unit'=>'count',
        'series'=>['labels'=>array_column($series['labels'],'label'),'full'=>array_column($series['labels'],'full'),'values'=>$series['reports']],
        'empty'=>'در این بازه گزارشی ثبت نشده است.',
        'fallback'=>adm_series_table($series['labels'],$series['reports'],'گزارش'),
    ]);
    echo adm_chart_card([
        'id'=>'chart-mod-violations','key'=>'mod-violations',
        'title'=>'روند تخلفات ثبت‌شده',
        'description'=>'تخلف‌های تأییدشده (تأیید گزارش یا تشخیص) در هر روز',
        'kind'=>'bar','unit'=>'count',
        'series'=>['labels'=>array_column($series['labels'],'label'),'full'=>array_column($series['labels'],'full'),'values'=>$series['violations']],
        'empty'=>'در این بازه تخلف تأییدشده‌ای ثبت نشده است.',
        'fallback'=>adm_series_table($series['labels'],$series['violations'],'تخلف'),
    ]);
    echo adm_chart_card([
        'id'=>'chart-mod-suspensions','key'=>'mod-suspensions',
        'title'=>'تعلیق‌های شروع‌شده',
        'description'=>'تعلیق‌های موقت ثبت‌شده در هر روز از بازهٔ «'.(string)$range['label'].'»',
        'kind'=>'bar','unit'=>'count',
        'series'=>['labels'=>array_column($series['labels'],'label'),'full'=>array_column($series['labels'],'full'),'values'=>$series['suspensions']],
        'empty'=>'در این بازه تعلیقی ثبت نشده است.',
        'fallback'=>adm_series_table($series['labels'],$series['suspensions'],'تعلیق'),
    ]);
    echo adm_chart_card([
        'id'=>'chart-mod-lifts','key'=>'mod-lifts',
        'title'=>'رفع تعلیق‌ها',
        'description'=>'تعلیق‌هایی که در هر روز رفع شده‌اند (دستی یا با پایان زمان)',
        'kind'=>'line','unit'=>'count',
        'series'=>['labels'=>array_column($series['labels'],'label'),'full'=>array_column($series['labels'],'full'),'values'=>$series['lifts']],
        'empty'=>'در این بازه رفع تعلیقی ثبت نشده است.',
        'fallback'=>adm_series_table($series['labels'],$series['lifts'],'رفع تعلیق'),
    ]);
    $categoryLabels=[];
    $categoryValues=[];
    foreach ($series['categories'] as $code=>$count) {
        $categoryLabels[]=['label'=>community_report_reason_label((string)$code),'full'=>community_report_reason_label((string)$code)];
        $categoryValues[]=$count;
    }
    echo adm_chart_card([
        'id'=>'chart-mod-categories','key'=>'mod-categories',
        'title'=>'توزیع انواع تخلفات',
        'description'=>'دستهٔ تخلف‌های تأییدشده در بازهٔ «'.(string)$range['label'].'»',
        'kind'=>'bar','unit'=>'count',
        'series'=>['labels'=>array_column($categoryLabels,'label'),'full'=>array_column($categoryLabels,'full'),'values'=>$categoryValues],
        'empty'=>'در این بازه تخلف تأییدشده‌ای برای دسته‌بندی وجود ندارد.',
        'fallback'=>adm_series_table($categoryLabels,$categoryValues,'تخلف'),
    ]);
    echo '</div>';

    $recent=admin_moderation_reports_list(['status'=>'','type'=>'','reason'=>'','q'=>'','author'=>'','from'=>null,'to'=>null,'error'=>null,'sort'=>'newest','page'=>1]);
    $rows=[];
    foreach (array_slice($recent['rows'],0,8) as $row) {
        $rows[]=[
            'id'=>'<a class="adm-table__strong" href="'.h(adm_url('admin/community/reports/'.(int)$row['id'])).'">#'.(int)$row['id'].'</a>',
            'content'=>admin_moderation_content_cell($row),
            'author'=>h((string)$row['author_name']),
            'reason'=>h(community_report_reason_label((string)$row['reason'])),
            'status'=>adm_status(...array_values(admin_moderation_status_label((string)$row['status']))),
            'date'=>'<span class="adm-table__muted">'.h(admin_user_date((string)$row['created_at'])).'</span>',
        ];
    }
    adm_card_open(['title'=>'آخرین گزارش‌ها','description'=>'تازه‌ترین گزارش‌های کاربران، صرف‌نظر از وضعیت.',
        'actions'=>adm_btn('همهٔ گزارش‌ها',['variant'=>'ghost','size'=>'sm','href'=>adm_url('admin/community/reports'),'icon'=>'chevron'])]);
    echo adm_table([
        'columns'=>['id'=>['label'=>'شناسه'],'content'=>['label'=>'محتوا'],'author'=>['label'=>'نویسنده'],'reason'=>['label'=>'دلیل'],'status'=>['label'=>'وضعیت'],'date'=>['label'=>'تاریخ']],
        'rows'=>$rows,
        'empty'=>['title'=>'هنوز گزارشی ثبت نشده','گزارش‌های کاربران پس از ثبت، اینجا نمایش داده می‌شوند.','flag'],
    ]);
    adm_card_close();
}

/* -------------------------------------------------------------------------
 * Reports list
 * ---------------------------------------------------------------------- */

function admin_page_moderation_reports(array $owner,array $query): void {
    community_suspension_sweep();
    $filters=admin_moderation_report_filters($query);
    admin_panel_head('admin/community/reports',$owner,'بررسی و تعیین تکلیف گزارش‌های ثبت‌شده توسط کاربران.');

    $list=admin_moderation_reports_list($filters);
    admin_moderation_notice($query);

    echo '<section class="adm-welcome adm-welcome--compact"><div class="adm-welcome__text">'
        .'<h2 class="adm-welcome__title">گزارش‌های کاربران</h2>'
        .'<p class="adm-welcome__lead">هر گزارش به یک پست یا کامنت واقعی متصل است. تعداد گزارش‌ها به‌تنهایی تخلف را اثبات نمی‌کند؛ تصمیم نهایی با بررسی محتوا و ثبت دلیل است.</p></div></section>';

    if ($filters['error']!==null) echo '<div class="adm-alert" role="alert">'.adm_icon('alert',18).'<span>'.h((string)$filters['error']).'</span></div>';

    echo admin_moderation_report_filters_bar($filters);
    echo '<div data-adm-live-results>';

    $rows=[];
    foreach ($list['rows'] as $row) {
        $rows[]=[
            'id'=>'<a class="adm-table__strong" href="'.h(adm_url('admin/community/reports/'.(int)$row['id'])).'">#'.(int)$row['id'].'</a>',
            'type'=>adm_badge(admin_moderation_type_label((string)$row['content_type']),'neutral'),
            'content'=>admin_moderation_content_cell($row),
            'reporter'=>'<span class="adm-table__muted">'.h((string)$row['reporter_name']).'</span>',
            'author'=>admin_moderation_user_cell_from($row['author_user_id'] ?? null,(string)$row['author_name']),
            'reason'=>h(community_report_reason_label((string)$row['reason'])),
            'date'=>'<span class="adm-table__muted">'.h(admin_user_date((string)$row['created_at'])).'</span>',
            'status'=>adm_status(...array_values(admin_moderation_status_label((string)$row['status']))),
            'actions'=>adm_btn('بررسی',['variant'=>'ghost','size'=>'sm','href'=>adm_url('admin/community/reports/'.(int)$row['id']),'icon'=>'chevron']),
        ];
    }
    $keep=admin_moderation_report_query_state($filters);
    echo adm_table([
        'columns'=>[
            'id'=>['label'=>'شناسه'],'type'=>['label'=>'نوع'],'content'=>['label'=>'محتوا'],'reporter'=>['label'=>'گزارش‌دهنده'],
            'author'=>['label'=>'نویسنده'],'reason'=>['label'=>'دلیل'],'date'=>['label'=>'تاریخ'],'status'=>['label'=>'وضعیت'],'actions'=>['label'=>'عملیات'],
        ],
        'rows'=>$rows,
        'empty'=>['title'=>'گزارشی با این فیلترها پیدا نشد','با تغییر وضعیت یا بازه دوباره بررسی کنید.','flag'],
        'pagination'=>$list['pages']>1 ? adm_pagination($list['page'],$list['pages'],'admin/community/reports',$keep) : '',
    ]);
    echo '</div>';
}

function admin_moderation_report_filters_bar(array $filters): string {
    $fields=adm_search_input('q',$filters['q'],'جست‌وجو در شناسه، نام، عنوان یا متن')
        .adm_select('status',$filters['status'],[''=>'همهٔ وضعیت‌ها']+admin_moderation_report_statuses(),'وضعیت گزارش')
        .adm_select('type',$filters['type'],[''=>'همهٔ انواع','post'=>'پست','comment'=>'کامنت'],'نوع محتوا')
        .adm_select('reason',$filters['reason'],[''=>'همهٔ دلایل']+array_map(static fn(array $r): string => $r['label'],community_report_reasons()),'دلیل گزارش')
        .adm_field(['name'=>'author','label'=>'شناسهٔ نویسنده','type'=>'text','value'=>$filters['author'],'dir'=>'ltr','placeholder'=>'مثلاً 12'])
        .adm_date_range('from','to',$filters['from']!==null?admin_local_day($filters['from']):'',$filters['to']!==null?admin_local_day(gmdate('Y-m-d H:i:s',strtotime($filters['to'].' UTC')-86400)):'')
        .adm_select('rsort',$filters['sort'],['newest'=>'تازه‌ترین','oldest'=>'قدیمی‌ترین'],'ترتیب');
    return adm_filter_toolbar([
        'action'=>adm_url('admin/community/reports'),
        'fields'=>$fields,
        'reset_url'=>adm_url('admin/community/reports'),
        'live'=>true,
        'live_target'=>'[data-adm-live-results]',
    ]);
}

function admin_moderation_report_query_state(array $filters): array {
    $state=[];
    foreach (['q','status','type','reason','author','rsort'] as $key) {
        if (($filters[$key] ?? '')!=='') $state[$key]=$filters[$key];
    }
    if ($filters['from']!==null) $state['from']=admin_local_day($filters['from']);
    if ($filters['to']!==null) $state['to']=admin_local_day(gmdate('Y-m-d H:i:s',strtotime($filters['to'].' UTC')-86400));
    return $state;
}

/* -------------------------------------------------------------------------
 * Report review
 * ---------------------------------------------------------------------- */

function admin_page_moderation_report(array $owner,int $reportId,array $query): void {
    community_suspension_sweep();
    $report=admin_moderation_report_detail($reportId);
    if ($report===null) { admin_page_not_found($owner,'admin/community/reports/'.$reportId); return; }
    admin_panel_head('admin/community/reports',$owner,'بررسی گزارش و اقدام روی محتوای گزارش‌شده.',null,[['label'=>'گزارش #'.$reportId,'path'=>null]]);

    admin_moderation_notice($query);
    $closed=in_array((string)$report['status'],['confirmed','rejected'],true);
    $authorId=$report['author_user_id']!==null ? (int)$report['author_user_id'] : null;
    $postId=(int)$report['post_id'];
    $publicHref=admin_moderation_public_href($report);

    echo '<section class="adm-page-head"><div><h2 class="adm-page-head__title">گزارش #'.fa($reportId).'</h2>'
        .'<p class="adm-page-head__desc">'.h(community_report_reason_label((string)$report['reason']))
        .' · '.h(admin_moderation_type_label((string)$report['content_type'])).' · '.h(admin_user_date((string)$report['created_at'])).'</p></div>'
        .'<div class="adm-page-head__actions">'.adm_status(...array_values(admin_moderation_status_label((string)$report['status']))).' '
        .adm_btn('بازگشت به گزارش‌ها',['variant'=>'ghost','size'=>'sm','href'=>adm_url('admin/community/reports'),'icon'=>'chevron']).'</div></section>';

    echo '<div class="adm-mod-grid">';
    echo '<div class="adm-mod-grid__main">';
    admin_moderation_reported_content_card($report,$publicHref);
    admin_moderation_report_facts_card($report);
    admin_moderation_related_reports_card($report);
    admin_moderation_report_audit_card($report);
    echo '</div>';

    echo '<aside class="adm-mod-grid__side">';
    admin_moderation_decision_card($report,$closed);
    admin_moderation_report_actions_card($report,$authorId,$postId,$closed);
    echo '</aside>';
    echo '</div>';
}

function admin_moderation_reported_content_card(array $report,?string $publicHref): void {
    $isPost=(string)$report['content_type']==='post';
    $title=$isPost ? (string)($report['post_title'] ?? '') : 'کامنت زیر «'.(string)($report['post_title'] ?? 'پست').'»';
    $body=$isPost ? (string)($report['post_body'] ?? '') : (string)($report['comment_body'] ?? '');
    $status='';
    if ($isPost) {
        $status=(string)($report['post_status'] ?? '');
        if ($report['post_deleted_at']!==null) $status='deleted';
    } else {
        $status=$report['comment_deleted_at']!==null ? 'deleted' : 'published';
    }
    adm_card_open(['title'=>'محتوای گزارش‌شده','description'=>'همان محتوای واقعی که کاربر گزارش کرده است.']);
    echo '<div class="adm-mod-content">';
    echo '<header class="adm-mod-content__head"><div><span class="adm-badge adm-badge--neutral">'.h(admin_moderation_type_label((string)$report['content_type'])).'</span> '
        .'<strong class="adm-mod-content__title">'.h($title).'</strong></div>'
        .'<span class="adm-table__muted">'.h($status==='deleted' ? 'حذف‌شده' : ($status==='hidden' ? 'مخفی' : 'منتشرشده')).'</span></header>';
    if ($body!=='') echo '<p class="adm-mod-content__body">'.nl2br(h($body)).'</p>';
    echo '<footer class="adm-mod-content__links">';
    echo '<a class="adm-btn adm-btn--ghost adm-btn--sm" href="'.h(adm_url('admin/community/posts/'.$report['post_id'])).'">'.adm_icon('note',16).'<span>مدیریت پست در پنل</span></a>';
    if ($publicHref!==null) echo '<a class="adm-btn adm-btn--ghost adm-btn--sm" href="'.h(url($publicHref)).'" target="_blank" rel="noopener">'.adm_icon('eye',16).'<span>دیدن در انجمن</span></a>';
    else echo '<span class="adm-table__muted">این محتوا اکنون در انجمن قابل مشاهده نیست.</span>';
    echo '</footer></div>';
    adm_card_close();
}

function admin_moderation_report_facts_card(array $report): void {
    $rule=community_report_reason_rule((string)$report['reason']);
    $ruleText=$rule!==null ? community_rule_text($rule) : null;
    adm_card_open(['title'=>'اطلاعات گزارش']);
    echo adm_facts_table([
        'شناسهٔ گزارش'=>'<span dir="ltr">#'.(int)$report['id'].'</span>',
        'دلیل گزارش'=>h(community_report_reason_label((string)$report['reason'])),
        'قانون مرتبط'=>$ruleText!==null ? 'بند '.fa($rule).' — '.h($ruleText) : '<span class="adm-table__muted">دستهٔ عمومی</span>',
        'گزارش‌دهنده'=>admin_moderation_user_cell_from($report['reporter_user_id'],(string)$report['reporter_name']),
        'نویسندهٔ محتوا'=>admin_moderation_user_cell_from($report['author_user_id'],(string)$report['author_name']),
        'توضیحات گزارش‌دهنده'=>trim((string)$report['note'])!=='' ? nl2br(h((string)$report['note'])) : '<span class="adm-table__muted">بدون توضیح</span>',
        'تاریخ ثبت'=>h(admin_user_date((string)$report['created_at'])),
        'وضعیت'=>adm_status(...array_values(admin_moderation_status_label((string)$report['status']))),
        'تصمیم'=>$report['decided_at']!==null ? h(admin_user_date((string)$report['decided_at'])) : '<span class="adm-table__muted">ثبت نشده</span>',
        'دلیل تصمیم'=>trim((string)($report['decision_reason'] ?? ''))!=='' ? nl2br(h((string)$report['decision_reason'])) : '<span class="adm-table__muted">—</span>',
    ]);
    adm_card_close();
}

function admin_moderation_related_reports_card(array $report): void {
    $rows=[];
    foreach ($report['related'] as $row) {
        $rows[]=[
            'id'=>'<a class="adm-table__strong" href="'.h(adm_url('admin/community/reports/'.(int)$row['id'])).'">#'.(int)$row['id'].'</a>',
            'reason'=>h(community_report_reason_label((string)$row['reason'])),
            'status'=>adm_status(...array_values(admin_moderation_status_label((string)$row['status']))),
            'date'=>'<span class="adm-table__muted">'.h(admin_user_date((string)$row['created_at'])).'</span>',
        ];
    }
    adm_card_open(['title'=>'گزارش‌های مرتبط','description'=>'گزارش‌های دیگر دربارهٔ همین محتوا. تعداد گزارش به‌تنهایی اثبات تخلف نیست.']);
    echo adm_table([
        'columns'=>['id'=>['label'=>'شناسه'],'reason'=>['label'=>'دلیل'],'status'=>['label'=>'وضعیت'],'date'=>['label'=>'تاریخ']],
        'rows'=>$rows,
        'empty'=>['title'=>'گزارش مرتبطی وجود ندارد','این محتوا تنها یک بار گزارش شده است.','flag'],
    ]);
    adm_card_close();
}

function admin_moderation_report_audit_card(array $report): void {
    $rows=[];
    foreach ($report['audit'] as $row) {
        $rows[]=[
            'event'=>h(admin_community_event_label((string)$row['event']) ?: (string)$row['event']),
            'actor'=>h((string)($row['username'] ?? 'سیستم')),
            'outcome'=>adm_status($row['outcome']==='success' ? 'موفق' : ($row['outcome']==='denied' ? 'ردشده' : 'ناموفق'),$row['outcome']==='success' ? 'ok' : 'warn'),
            'date'=>'<span class="adm-table__muted">'.h(admin_datetime_fa((int)$row['created_at'])).'</span>',
        ];
    }
    adm_card_open(['title'=>'تاریخچهٔ اقدامات','description'=>'اقدامات مدیریتی ثبت‌شده برای این گزارش.']);
    echo adm_table([
        'columns'=>['event'=>['label'=>'رویداد'],'actor'=>['label'=>'انجام‌دهنده'],'outcome'=>['label'=>'نتیجه'],'date'=>['label'=>'زمان']],
        'rows'=>$rows,
        'empty'=>['title'=>'اقدامی ثبت نشده','تصمیم‌ها و اقدامات پس از ثبت اینجا نمایش داده می‌شوند.','clock'],
    ]);
    adm_card_close();
}

function admin_moderation_decision_card(array $report,bool $closed): void {
    adm_card_open(['title'=>'تصمیم رسیدگی','description'=>'تصمیم فقط با ثبت دلیل ذخیره می‌شود. گزارش تأییدشده تخلف نویسنده را ثبت می‌کند؛ گزارش ردشده هیچ تخلفی نمی‌سازد.']);
    if ($closed) {
        echo '<p class="adm-table__muted">این گزارش بسته شده است و تصمیم آن تغییر نمی‌کند. برای اقدام‌های بعدی از بخش اقدامات استفاده کنید.</p>';
        adm_card_close();
        return;
    }
    echo '<form class="adm-form" action="'.h(url('admin/community/reports/'.(int)$report['id'].'/decide')).'" method="post">'
        .'<input type="hidden" name="csrf" value="'.h(admin_csrf_token()).'">'
        .adm_select_field(['name'=>'decision','label'=>'تصمیم','required'=>true,'options'=>[
            'confirmed'=>'تأیید گزارش (تخلف رخ داده)',
            'rejected'=>'رد گزارش (تخلفی وجود ندارد)',
            'reviewing'=>'نیاز به بررسی بیشتر',
        ],'value'=>(string)$report['status']==='reviewing' ? 'reviewing' : 'confirmed'])
        .adm_field(['name'=>'reason','label'=>'دلیل تصمیم','type'=>'textarea','required'=>true,'rows'=>4,'help'=>'این متن در سابقهٔ گزارش و Audit Log ثبت می‌شود.'])
        .'<div class="adm-form__actions"><button class="adm-btn adm-btn--primary" type="submit">'.adm_icon('check',16).'<span>ثبت تصمیم</span></button></div>'
        .'</form>';
    adm_card_close();
}

function admin_moderation_report_actions_card(array $report,?int $authorId,int $postId,bool $closed): void {
    adm_card_open(['title'=>'اقدامات','description'=>'اقدام‌ها جداگانه و هرکدام در Audit Log ثبت می‌شوند.']);
    $isPost=(string)$report['content_type']==='post';
    $contentRemoved=$isPost ? $report['post_deleted_at']!==null : $report['comment_deleted_at']!==null;
    if ($isPost) {
        $status=(string)($report['post_status'] ?? '');
        if (!$contentRemoved && $status==='published') {
            echo '<form class="adm-inline-action" action="'.h(url('admin/community/reports/'.(int)$report['id'].'/content')).'" method="post">'
                .'<input type="hidden" name="csrf" value="'.h(admin_csrf_token()).'">'
                .'<input type="hidden" name="action" value="hide">'
                .'<button class="adm-btn adm-btn--ghost adm-btn--sm" type="submit">'.adm_icon('eye',16).'<span>مخفی‌کردن پست</span></button></form>';
        } elseif (!$contentRemoved && $status==='hidden') {
            echo '<form class="adm-inline-action" action="'.h(url('admin/community/reports/'.(int)$report['id'].'/content')).'" method="post">'
                .'<input type="hidden" name="csrf" value="'.h(admin_csrf_token()).'">'
                .'<input type="hidden" name="action" value="publish">'
                .'<button class="adm-btn adm-btn--ghost adm-btn--sm" type="submit">'.adm_icon('refresh',16).'<span>انتشار دوباره</span></button></form>';
        }
        if (!$contentRemoved) {
            echo adm_btn('حذف نرم پست',['variant'=>'danger','size'=>'sm','type'=>'button','icon'=>'trash','attrs'=>['data-adm-dialog-open'=>'adm-mod-delete-post']]);
            echo adm_dialog([
                'id'=>'adm-mod-delete-post','title'=>'حذف پست گزارش‌شده',
                'description'=>'پست از فید، پروفایل و لینک مستقیم خارج می‌شود. نظرات و پاسخ‌های زیر آن برای حفظ گفت‌وگو می‌مانند.',
                'form_action'=>url('admin/community/reports/'.(int)$report['id'].'/content'),'csrf'=>admin_csrf_token(),
                'confirm_label'=>'حذف پست','tone'=>'danger',
                'body'=>'<input type="hidden" name="action" value="delete">',
            ]);
        }
    } else {
        if (!$contentRemoved) {
            echo adm_btn('حذف کامنت',['variant'=>'danger','size'=>'sm','type'=>'button','icon'=>'trash','attrs'=>['data-adm-dialog-open'=>'adm-mod-delete-comment']]);
            echo adm_dialog([
                'id'=>'adm-mod-delete-comment','title'=>'حذف کامنت گزارش‌شده',
                'description'=>'اگر کامنت پاسخ دارد، متن آن پاک می‌شود و جای آن نشان «حذف‌شده» می‌ماند تا گفت‌وگو حفظ شود.',
                'form_action'=>url('admin/community/reports/'.(int)$report['id'].'/content'),'csrf'=>admin_csrf_token(),
                'confirm_label'=>'حذف کامنت','tone'=>'danger',
                'body'=>'<input type="hidden" name="action" value="delete">',
            ]);
        }
    }

    if ($authorId!==null) {
        echo '<hr class="adm-divider">';
        echo '<form class="adm-form" action="'.h(url('admin/community/reports/'.(int)$report['id'].'/warn')).'" method="post">'
            .'<input type="hidden" name="csrf" value="'.h(admin_csrf_token()).'">'
            .'<h3 class="adm-form__title">ارسال اخطار</h3>'
            .adm_select_field(['name'=>'category','label'=>'دستهٔ اخطار','required'=>true,'options'=>array_map(static fn(array $r): string => $r['label'],community_report_reasons()),'value'=>(string)$report['reason']])
            .adm_field(['name'=>'reason','label'=>'متن اخطار برای کاربر','type'=>'textarea','required'=>true,'rows'=>3,'help'=>'این متن در مرکز اعلان‌های کاربر نمایش داده می‌شود.'])
            .'<div class="adm-form__actions"><button class="adm-btn adm-btn--primary adm-btn--sm" type="submit">'.adm_icon('mail',16).'<span>ثبت اخطار</span></button></div></form>';

        $suspendFormId='adm-mod-suspend-form';
        echo adm_btn('تعلیق موقت حساب',['variant'=>'danger','size'=>'sm','type'=>'button','icon'=>'lock','attrs'=>['data-adm-dialog-open'=>'adm-mod-suspend']]);
        echo adm_dialog([
            'id'=>'adm-mod-suspend','title'=>'تعلیق موقت حساب','class'=>'adm-dialog--wide',
            'description'=>'حساب تا پایان مدت تعلیق نمی‌تواند پست یا نظر تازه بفرستد، دنبال کند یا بپسندد. ورود و مطالعهٔ محتوای قبلی باز می‌ماند.',
            'body'=>'<form id="'.h($suspendFormId).'" class="adm-form" action="'.h(url('admin/community/reports/'.(int)$report['id'].'/suspend')).'" method="post">'
                .'<input type="hidden" name="csrf" value="'.h(admin_csrf_token()).'">'
                .adm_select_field(['name'=>'category','label'=>'دستهٔ تخلف','required'=>true,'options'=>array_map(static fn(array $r): string => $r['label'],community_report_reasons()),'value'=>(string)$report['reason']])
                .adm_field(['name'=>'reason','label'=>'دلیل عمومی تعلیق','type'=>'textarea','required'=>true,'rows'=>3,'help'=>'کاربر این متن را در حساب خود می‌بیند؛ اطلاعات داخلی را اینجا ننویسید.'])
                .adm_select_field(['name'=>'days','label'=>'مدت تعلیق','required'=>true,'options'=>['1'=>'۲۴ ساعت','3'=>'۳ روز','7'=>'۷ روز','30'=>'۳۰ روز'],'value'=>'7'])
                .adm_field(['name'=>'note','label'=>'توضیح مدیریتی (اختیاری)','type'=>'textarea','rows'=>2,'help'=>'فقط برای بررسی داخلی؛ به کاربر نمایش داده نمی‌شود.'])
                .'</form>',
            'actions'=>'<button class="adm-btn adm-btn--ghost" type="button" data-adm-dialog-cancel>انصراف</button>'
                .'<button class="adm-btn adm-btn--danger" type="submit" form="'.h($suspendFormId).'">'.adm_icon('lock',16).'<span>ثبت تعلیق موقت</span></button>',
        ]);
    } else {
        echo '<p class="adm-table__muted">این محتوا نویسندهٔ کاربری ندارد؛ اخطار و تعلیق برای آن معنا ندارد.</p>';
    }
    adm_card_close();
}

/* -------------------------------------------------------------------------
 * Detection queue
 * ---------------------------------------------------------------------- */

function admin_page_moderation_queue(array $owner,array $query): void {
    $filters=admin_moderation_flag_filters($query);
    admin_panel_head('admin/community/moderation/queue',$owner,'محتوای مشکوکی که تشخیص خودکار برای بررسی انسانی صف کرده است.');
    $list=admin_moderation_flags_list($filters);
    admin_moderation_notice($query);

    echo '<section class="adm-welcome adm-welcome--compact"><div class="adm-welcome__text">'
        .'<h2 class="adm-welcome__title">محتوای مشکوک</h2>'
        .'<p class="adm-welcome__lead">این صف فقط یک کمک است: قواعد سادهٔ قابل‌تنظیم، محتوای مشکوک را علامت می‌زنند و هیچ محتوایی را خودکار حذف یا حساب کسی را تعلیق نمی‌کنند. تصمیم نهایی با شماست.</p></div>'
        .'<div class="adm-welcome__actions"><form action="'.h(url('admin/community/moderation/queue/scan')).'" method="post">'
        .'<input type="hidden" name="csrf" value="'.h(admin_csrf_token()).'">'
        .adm_btn('بررسی محتوای تازه',['variant'=>'primary','type'=>'submit','icon'=>'search']).'</form></div></section>';

    if ($filters['error']!==null) echo '<div class="adm-alert" role="alert">'.adm_icon('alert',18).'<span>'.h((string)$filters['error']).'</span></div>';
    echo admin_moderation_flag_filters_bar($filters);
    echo '<div data-adm-live-results>';

    $rows=[];
    foreach ($list['rows'] as $row) {
        $matches=json_decode((string)$row['matches'],true);
        $matchLabels=[];
        foreach ((array)$matches as $key) $matchLabels[]=community_moderation_match_label((string)$key);
        $rows[]=[
            'id'=>'<span class="adm-table__strong">#'.(int)$row['id'].'</span>',
            'content'=>admin_moderation_content_cell($row),
            'author'=>admin_moderation_user_cell_from($row['author_user_id'] ?? null,(string)$row['author_name']),
            'category'=>adm_badge(community_report_reason_label((string)$row['category']),'warn'),
            'matches'=>'<span class="adm-table__muted">'.h($matchLabels ? implode('، ',$matchLabels) : '—').'</span>',
            'method'=>'<span class="adm-table__muted" dir="ltr">'.h((string)$row['method_version']).'</span>',
            'date'=>'<span class="adm-table__muted">'.h(admin_user_date((string)$row['created_at'])).'</span>',
            'actions'=>admin_moderation_flag_actions($row),
        ];
    }
    echo adm_table([
        'columns'=>['id'=>['label'=>'شناسه'],'content'=>['label'=>'محتوا'],'author'=>['label'=>'نویسنده'],'category'=>['label'=>'دسته'],
            'matches'=>['label'=>'نشانه‌ها'],'method'=>['label'=>'روش'],'date'=>['label'=>'زمان'],'actions'=>['label'=>'تصمیم']],
        'rows'=>$rows,
        'empty'=>['title'=>'صف بررسی خالی است','با این فیلترها محتوای مشکوکی وجود ندارد.','check'],
        'pagination'=>$list['pages']>1 ? adm_pagination($list['page'],$list['pages'],'admin/community/moderation/queue',admin_moderation_flag_query_state($filters)) : '',
    ]);
    echo '</div>';
}

function admin_moderation_flag_filters_bar(array $filters): string {
    $fields=adm_search_input('q',$filters['q'],'جست‌وجو در نام، عنوان یا متن')
        .adm_select('state',$filters['state'],admin_moderation_flag_states(),'وضعیت بررسی')
        .adm_select('type',$filters['type'],[''=>'همهٔ انواع','post'=>'پست','comment'=>'کامنت'],'نوع محتوا')
        .adm_select('category',$filters['category'],[''=>'همهٔ دسته‌ها']+array_map(static fn(array $r): string => $r['label'],community_report_reasons()),'دسته')
        .adm_date_range('from','to',$filters['from']!==null?admin_local_day($filters['from']):'',$filters['to']!==null?admin_local_day(gmdate('Y-m-d H:i:s',strtotime($filters['to'].' UTC')-86400)):'');
    return adm_filter_toolbar(['action'=>adm_url('admin/community/moderation/queue'),'fields'=>$fields,
        'reset_url'=>adm_url('admin/community/moderation/queue'),'live'=>true,'live_target'=>'[data-adm-live-results]']);
}

function admin_moderation_flag_query_state(array $filters): array {
    $state=[];
    foreach (['q','state','type','category'] as $key) if (($filters[$key] ?? '')!=='') $state[$key]=$filters[$key];
    if ($filters['from']!==null) $state['from']=admin_local_day($filters['from']);
    if ($filters['to']!==null) $state['to']=admin_local_day(gmdate('Y-m-d H:i:s',strtotime($filters['to'].' UTC')-86400));
    return $state;
}

function admin_moderation_flag_actions(array $row): string {
    if ((string)$row['state']!=='queued') {
        return adm_badge(admin_moderation_flag_states()[(string)$row['state']] ?? 'بررسی‌شده',(string)$row['state']==='cleared' ? 'ok' : 'err');
    }
    $id=(int)$row['id'];
    return '<details class="adm-inline-details"><summary class="adm-btn adm-btn--ghost adm-btn--sm">بررسی</summary>'
        .'<form class="adm-form adm-form--compact" action="'.h(url('admin/community/moderation/queue/'.$id.'/decide')).'" method="post">'
        .'<input type="hidden" name="csrf" value="'.h(admin_csrf_token()).'">'
        .adm_select_field(['name'=>'decision','label'=>'تصمیم','required'=>true,'options'=>['cleared'=>'سالم است','confirmed'=>'تخلف تأیید شد'],'value'=>'cleared'])
        .adm_field(['name'=>'note','label'=>'توضیح (اختیاری)','type'=>'textarea','rows'=>2])
        .'<div class="adm-form__actions"><button class="adm-btn adm-btn--primary adm-btn--sm" type="submit">ثبت</button></div></form></details>';
}

/* -------------------------------------------------------------------------
 * Violations
 * ---------------------------------------------------------------------- */

function admin_page_moderation_violations(array $owner,array $query): void {
    $filters=admin_moderation_violation_filters($query);
    admin_panel_head('admin/community/violations',$owner,'سوابق تخلف‌های تأییدشدهٔ کاربران و اقدام‌های انجام‌شده.');
    $list=admin_moderation_violations_list($filters);
    admin_moderation_notice($query);

    echo '<section class="adm-welcome adm-welcome--compact"><div class="adm-welcome__text">'
        .'<h2 class="adm-welcome__title">مدیریت تخلفات</h2>'
        .'<p class="adm-welcome__lead">فقط گزارش‌ها و تشخیص‌های تأییدشده اینجا ثبت می‌شوند؛ گزارش ردشده تخلف محسوب نمی‌شود. برای دیدن سابقهٔ کامل هر کاربر، روی نام او بزنید.</p></div></section>';

    if ($filters['error']!==null) echo '<div class="adm-alert" role="alert">'.adm_icon('alert',18).'<span>'.h((string)$filters['error']).'</span></div>';
    echo admin_moderation_violation_filters_bar($filters);
    echo '<div data-adm-live-results>';

    $rows=[];
    foreach ($list['rows'] as $row) {
        $actions=[];
        if ((int)$row['warnings']>0) $actions[]=fa((int)$row['warnings']).' اخطار';
        if ((int)$row['suspensions']>0) $actions[]=fa((int)$row['suspensions']).' تعلیق';
        $rows[]=[
            'id'=>'<span class="adm-table__strong">#'.(int)$row['id'].'</span>',
            'user'=>admin_moderation_user_cell_from($row['user_id'] ?? null,(string)$row['user_name']),
            'category'=>adm_badge(community_report_reason_label((string)$row['category']),'err'),
            'content'=>admin_moderation_content_cell($row),
            'source'=>adm_badge($row['source']==='report' ? 'گزارش کاربر' : ($row['source']==='detection' ? 'تشخیص خودکار' : 'دستی'),'neutral'),
            'date'=>'<span class="adm-table__muted">'.h(admin_user_date((string)$row['created_at'])).'</span>',
            'actions'=>h($actions ? implode(' · ',$actions) : 'بدون اقدام'),
        ];
    }
    echo adm_table([
        'columns'=>['id'=>['label'=>'شناسه'],'user'=>['label'=>'کاربر'],'category'=>['label'=>'نوع تخلف'],'content'=>['label'=>'محتوا'],
            'source'=>['label'=>'منبع'],'date'=>['label'=>'تاریخ'],'actions'=>['label'=>'اقدام انجام‌شده']],
        'rows'=>$rows,
        'empty'=>['title'=>'تخلفی ثبت نشده','تخلف‌ها پس از تأیید گزارش یا تشخیص ثبت می‌شوند.','flag'],
        'pagination'=>$list['pages']>1 ? adm_pagination($list['page'],$list['pages'],'admin/community/violations',admin_moderation_violation_query_state($filters)) : '',
    ]);
    echo '</div>';
}

function admin_moderation_violation_filters_bar(array $filters): string {
    $fields=adm_search_input('q',$filters['q'],'جست‌وجو در نام کاربر یا عنوان پست')
        .adm_select('category',$filters['category'],[''=>'همهٔ انواع']+array_map(static fn(array $r): string => $r['label'],community_report_reasons()),'نوع تخلف')
        .adm_select('source',$filters['source'],[''=>'همهٔ منابع','report'=>'گزارش کاربر','detection'=>'تشخیص خودکار','manual'=>'دستی'],'منبع')
        .adm_field(['name'=>'user','label'=>'شناسهٔ کاربر','type'=>'text','value'=>$filters['user'],'dir'=>'ltr'])
        .adm_date_range('from','to',$filters['from']!==null?admin_local_day($filters['from']):'',$filters['to']!==null?admin_local_day(gmdate('Y-m-d H:i:s',strtotime($filters['to'].' UTC')-86400)):'');
    return adm_filter_toolbar(['action'=>adm_url('admin/community/violations'),'fields'=>$fields,
        'reset_url'=>adm_url('admin/community/violations'),'live'=>true,'live_target'=>'[data-adm-live-results]']);
}

function admin_moderation_violation_query_state(array $filters): array {
    $state=[];
    foreach (['q','category','source','user'] as $key) if (($filters[$key] ?? '')!=='') $state[$key]=$filters[$key];
    if ($filters['from']!==null) $state['from']=admin_local_day($filters['from']);
    if ($filters['to']!==null) $state['to']=admin_local_day(gmdate('Y-m-d H:i:s',strtotime($filters['to'].' UTC')-86400));
    return $state;
}

/* -------------------------------------------------------------------------
 * Suspended accounts
 * ---------------------------------------------------------------------- */

function admin_page_moderation_suspended(array $owner,array $query): void {
    community_suspension_sweep();
    $filters=admin_moderation_suspension_filters($query);
    admin_panel_head('admin/community/suspended-users',$owner,'کاربران تعلیق‌شده، تاریخ پایان و رفع تعلیق.');
    $list=admin_moderation_suspensions_list($filters);
    admin_moderation_notice($query);

    echo '<section class="adm-welcome adm-welcome--compact"><div class="adm-welcome__text">'
        .'<h2 class="adm-welcome__title">کاربران تعلیق‌شده</h2>'
        .'<p class="adm-welcome__lead">تعلیق‌های موقت در پایان زمانشان به‌طور خودکار برداشته می‌شوند. سابقهٔ هر تعلیق، حتی پس از رفع، برای بررسی بعدی می‌ماند.</p></div></section>';

    if ($filters['error']!==null) echo '<div class="adm-alert" role="alert">'.adm_icon('alert',18).'<span>'.h((string)$filters['error']).'</span></div>';
    echo admin_moderation_suspension_filters_bar($filters);
    echo '<div data-adm-live-results>';

    $rows=[];
    foreach ($list['rows'] as $row) {
        $label=community_suspension_state_label((string)$row['state']);
        $rows[]=[
            'user'=>'<div class="adm-user-cell"><span class="adm-user-cell__avatar" aria-hidden="true">'.h(admin_user_initial((string)$row['user_name'],(string)($row['phone'] ?? ''))).'</span>'
                .'<span class="adm-user-cell__text"><a class="adm-user-cell__name" href="'.h(adm_url('admin/users/'.(int)$row['user_id'])).'">'.h((string)$row['user_name']).'</a>'
                .'<span class="adm-user-cell__meta" dir="ltr">#'.(int)$row['user_id'].'</span></span></div>',
            'reason'=>'<span class="adm-table__strong">'.h(mb_substr((string)$row['reason'],0,80)).'</span>',
            'start'=>'<span class="adm-table__muted">'.h(admin_user_date((string)$row['starts_at'])).'</span>',
            'end'=>$row['ends_at']!==null ? '<span class="adm-table__muted">'.h(admin_user_date((string)$row['ends_at'])).'</span>' : '<span class="adm-table__muted">نامشخص</span>',
            'state'=>adm_status($label['label'],$label['tone']),
            'actions'=>adm_btn('جزئیات',['variant'=>'ghost','size'=>'sm','href'=>adm_url('admin/community/suspended-users/'.(int)$row['id']),'icon'=>'chevron']),
        ];
    }
    echo adm_table([
        'columns'=>['user'=>['label'=>'کاربر'],'reason'=>['label'=>'دلیل'],'start'=>['label'=>'شروع'],'end'=>['label'=>'پایان'],'state'=>['label'=>'وضعیت'],'actions'=>['label'=>'عملیات']],
        'rows'=>$rows,
        'empty'=>['title'=>'تعلیقی ثبت نشده','با این فیلترها کاربر تعلیق‌شده‌ای وجود ندارد.','lock'],
        'pagination'=>$list['pages']>1 ? adm_pagination($list['page'],$list['pages'],'admin/community/suspended-users',admin_moderation_suspension_query_state($filters)) : '',
    ]);
    echo '</div>';
}

function admin_moderation_suspension_filters_bar(array $filters): string {
    $fields=adm_search_input('q',$filters['q'],'جست‌وجو در نام، شماره یا شناسه')
        .adm_select('state',$filters['state'],[''=>'همهٔ وضعیت‌ها','active'=>'تعلیق فعال','expired'=>'منقضی‌شده','lifted'=>'رفع‌شده'],'وضعیت')
        .adm_select('category',$filters['category'],[''=>'همهٔ انواع']+array_map(static fn(array $r): string => $r['label'],community_report_reasons()),'نوع تخلف')
        .adm_date_range('from','to',$filters['from']!==null?admin_local_day($filters['from']):'',$filters['to']!==null?admin_local_day(gmdate('Y-m-d H:i:s',strtotime($filters['to'].' UTC')-86400)):'');
    return adm_filter_toolbar(['action'=>adm_url('admin/community/suspended-users'),'fields'=>$fields,
        'reset_url'=>adm_url('admin/community/suspended-users'),'live'=>true,'live_target'=>'[data-adm-live-results]']);
}

function admin_moderation_suspension_query_state(array $filters): array {
    $state=[];
    foreach (['q','state','category'] as $key) if (($filters[$key] ?? '')!=='') $state[$key]=$filters[$key];
    if ($filters['from']!==null) $state['from']=admin_local_day($filters['from']);
    if ($filters['to']!==null) $state['to']=admin_local_day(gmdate('Y-m-d H:i:s',strtotime($filters['to'].' UTC')-86400));
    return $state;
}

function admin_page_moderation_suspension(array $owner,int $suspensionId,array $query): void {
    community_suspension_sweep();
    $row=admin_moderation_suspension_detail($suspensionId);
    if ($row===null) { admin_page_not_found($owner,'admin/community/suspended-users/'.$suspensionId); return; }
    admin_panel_head('admin/community/suspended-users',$owner,'جزئیات تعلیق یک حساب و امکان رفع آن.',null,[['label'=>'تعلیق #'.$suspensionId,'path'=>null]]);
    admin_moderation_notice($query);
    $label=community_suspension_state_label((string)$row['state']);
    $active=(string)$row['state']==='active';

    echo '<section class="adm-page-head"><div><h2 class="adm-page-head__title">تعلیق #'.fa($suspensionId).'</h2>'
        .'<p class="adm-page-head__desc">'.h((string)$row['user_name']).' · '.h(community_report_reason_label((string)$row['category'])).'</p></div>'
        .'<div class="adm-page-head__actions">'.adm_status($label['label'],$label['tone']).' '
        .adm_btn('بازگشت',['variant'=>'ghost','size'=>'sm','href'=>adm_url('admin/community/suspended-users'),'icon'=>'chevron']).'</div></section>';

    echo '<div class="adm-mod-grid"><div class="adm-mod-grid__main">';
    adm_card_open(['title'=>'اطلاعات تعلیق']);
    echo adm_facts_table([
        'کاربر'=>admin_moderation_user_cell_from($row['user_id'] ?? null,(string)$row['user_name']),
        'دلیل عمومی'=>nl2br(h((string)$row['reason'])),
        'توضیح مدیریتی'=>trim((string)$row['note'])!=='' ? nl2br(h((string)$row['note'])) : '<span class="adm-table__muted">—</span>',
        'شروع'=>h(admin_user_date((string)$row['starts_at'])),
        'پایان'=>$row['ends_at']!==null ? h(admin_user_date((string)$row['ends_at'])) : 'نامشخص',
        'وضعیت'=>adm_status($label['label'],$label['tone']),
        'رفع تعلیق'=>$row['lifted_at']!==null ? h(admin_user_date((string)$row['lifted_at'])) : '<span class="adm-table__muted">—</span>',
        'دلیل رفع'=>$row['lift_reason']!==null ? h((string)$row['lift_reason']) : '<span class="adm-table__muted">—</span>',
    ]);
    adm_card_close();

    $history=[];
    foreach ($row['history'] as $h) {
        $history[]=[
            'id'=>'#'.(int)$h['id'],
            'reason'=>h((string)$h['reason']),
            'start'=>h(admin_user_date((string)$h['starts_at'])),
            'end'=>$h['ends_at']!==null ? h(admin_user_date((string)$h['ends_at'])) : 'نامشخص',
            'lifted'=>$h['lifted_at']!==null ? 'رفع‌شده' : '—',
        ];
    }
    adm_card_open(['title'=>'سابقهٔ تعلیق‌های این کاربر']);
    echo adm_table(['columns'=>['id'=>['label'=>'شناسه'],'reason'=>['label'=>'دلیل'],'start'=>['label'=>'شروع'],'end'=>['label'=>'پایان'],'lifted'=>['label'=>'رفع']],
        'rows'=>$history,'empty'=>['title'=>'سابقهٔ دیگری وجود ندارد','این نخستین تعلیق این کاربر است.','lock']]);
    adm_card_close();
    echo '</div><aside class="adm-mod-grid__side">';

    adm_card_open(['title'=>'رفع تعلیق','description'=>'رفع تعلیق سابقه را پاک نمی‌کند؛ فقط حساب به وضعیت فعال برمی‌گردد.']);
    if ($active) {
        $liftFormId='adm-mod-lift-form';
        echo adm_btn('رفع تعلیق',['variant'=>'primary','type'=>'button','icon'=>'refresh','attrs'=>['data-adm-dialog-open'=>'adm-mod-lift']]);
        echo adm_dialog([
            'id'=>'adm-mod-lift','title'=>'رفع تعلیق حساب',
            'description'=>'حساب به وضعیت فعال برمی‌گردد. سابقهٔ تعلیق و تخلف پاک نمی‌شود.',
            'body'=>'<form id="'.h($liftFormId).'" class="adm-form" action="'.h(url('admin/community/suspended-users/'.(int)$row['id'].'/lift')).'" method="post">'
                .'<input type="hidden" name="csrf" value="'.h(admin_csrf_token()).'">'
                .adm_field(['name'=>'reason','label'=>'دلیل رفع تعلیق','type'=>'textarea','required'=>true,'rows'=>3])
                .'</form>',
            'actions'=>'<button class="adm-btn adm-btn--ghost" type="button" data-adm-dialog-cancel>انصراف</button>'
                .'<button class="adm-btn adm-btn--primary" type="submit" form="'.h($liftFormId).'">'.adm_icon('refresh',16).'<span>رفع تعلیق</span></button>',
        ]);
    } else {
        echo '<p class="adm-table__muted">این تعلیق فعال نیست و قابل رفع دستی نیست.</p>';
    }
    adm_card_close();
    echo '</aside></div>';
}

/* -------------------------------------------------------------------------
 * Shared cells
 * ---------------------------------------------------------------------- */

function admin_moderation_user_cell_from(mixed $id,string $name): string {
    $userId=($id!==null && (int)$id>0) ? (int)$id : null;
    return admin_moderation_user_cell($userId,$name);
}

function admin_moderation_user_cell(?int $userId,string $name): string {
    if ($userId===null) return '<span class="adm-table__muted">'.h($name!=='' ? $name : 'حساب حذف‌شده').'</span>';
    return '<a class="adm-table__strong" href="'.h(adm_url('admin/users/'.$userId)).'">'.h($name).'</a>'
        .' <span class="adm-table__muted" dir="ltr">#'.$userId.'</span>';
}

function admin_moderation_content_cell(array $row): string {
    $type=(string)($row['content_type'] ?? '');
    if (($row['content_id'] ?? null)===null || (int)$row['content_id']<=0) return '<span class="adm-table__muted">—</span>';
    $summary=admin_moderation_content_summary($row,64);
    $href=$type==='post' ? adm_url('admin/community/posts/'.(int)$row['post_id']) : adm_url('admin/community/posts/'.(int)$row['post_id']).'#adm-comments';
    return '<a class="adm-table__strong" href="'.h($href).'">'.h($summary).'</a>'
        .'<span class="adm-table__muted" dir="ltr"> '.($type==='post' ? 'post' : 'comment').'#'.(int)$row['content_id'].'</span>';
}

/* -------------------------------------------------------------------------
 * POST
 * ---------------------------------------------------------------------- */

function admin_moderation_handle_post(string $path): bool {
    $routes=[
        '~^admin/community/reports/([1-9][0-9]{0,18})/(decide|warn|suspend|content)$~D'=>'report',
        '~^admin/community/moderation/queue/([1-9][0-9]{0,18})/decide$~D'=>'flag',
        '~^admin/community/moderation/queue/scan$~D'=>'scan',
        '~^admin/community/suspended-users/([1-9][0-9]{0,18})/lift$~D'=>'lift',
        '~^admin/users/([1-9][0-9]{0,18})/(warn|moderate-suspend)$~D'=>'user',
    ];
    $matched=null;
    $matches=[];
    foreach ($routes as $pattern=>$kind) {
        if (preg_match($pattern,$path,$m)) { $matched=$kind; $matches=$m; break; }
    }
    if ($matched===null) return false;

    $owner=admin_current();
    if ($owner===null) admin_require();
    if (!admin_csrf_valid()) admin_csrf_refuse();
    $adminId=(int)$owner['id'];

    if ($matched==='scan') {
        $result=community_moderation_scan_recent($adminId);
        admin_redirect('admin/community/moderation/queue?done=scanned');
    }

    if ($matched==='report') {
        $reportId=(int)$matches[1];
        $action=$matches[2];
        $report=admin_moderation_report_detail($reportId);
        if ($report===null) { admin_page_not_found($owner,'admin/community/reports/'.$reportId); exit; }
        if ($action==='decide') {
            $result=community_report_decide($adminId,$reportId,(string)($_POST['decision'] ?? ''),(string)($_POST['reason'] ?? ''));
        } elseif ($action==='content') {
            $result=admin_moderation_content_action($adminId,$report,(string)($_POST['action'] ?? ''));
        } elseif ($action==='warn') {
            if ($report['author_user_id']===null) admin_redirect('admin/community/reports/'.$reportId.'?done=forbidden');
            $result=community_warning_issue($adminId,(int)$report['author_user_id'],(string)($_POST['category'] ?? ''),(string)($_POST['reason'] ?? ''),$report['violation']['id'] ?? null,$reportId);
        } else {
            if ($report['author_user_id']===null) admin_redirect('admin/community/reports/'.$reportId.'?done=forbidden');
            $days=(int)(filter_var($_POST['days'] ?? '',FILTER_VALIDATE_INT) ?: 0);
            $result=community_suspension_start($adminId,(int)$report['author_user_id'],(string)($_POST['category'] ?? ''),(string)($_POST['reason'] ?? ''),(string)($_POST['note'] ?? ''),$days,$reportId,$report['violation']['id'] ?? null);
        }
        if (!$result['ok']) {
            if ($result['code']==='not_found') { admin_page_not_found($owner,'admin/community/reports/'.$reportId); exit; }
            admin_redirect('admin/community/reports/'.$reportId.'?done='.($result['code']==='state' ? 'state' : ($result['code']==='forbidden' ? 'forbidden' : 'invalid')));
        }
        $code=$action==='decide' ? (string)$result['code'] : ($action==='content' ? (string)$result['code'] : ($action==='warn' ? 'warned' : 'suspended'));
        admin_redirect('admin/community/reports/'.$reportId.'?done='.rawurlencode($code));
    }

    if ($matched==='flag') {
        $flagId=(int)$matches[1];
        $result=community_flag_decide($adminId,$flagId,(string)($_POST['decision'] ?? ''),(string)($_POST['note'] ?? ''));
        if (!$result['ok']) admin_redirect('admin/community/moderation/queue?done='.($result['code']==='not_found' ? 'not_found' : ($result['code']==='state' ? 'state' : 'invalid')));
        admin_redirect('admin/community/moderation/queue?done='.($result['code']==='cleared' ? 'cleared' : 'flag_confirmed'));
    }

    if ($matched==='lift') {
        $suspensionId=(int)$matches[1];
        $result=community_suspension_lift($adminId,$suspensionId,(string)($_POST['reason'] ?? ''));
        if (!$result['ok']) {
            if ($result['code']==='not_found') { admin_page_not_found($owner,'admin/community/suspended-users/'.$suspensionId); exit; }
            admin_redirect('admin/community/suspended-users/'.$suspensionId.'?done='.($result['code']==='state' ? 'state' : 'invalid'));
        }
        admin_redirect('admin/community/suspended-users/'.$suspensionId.'?done=lifted');
    }

    $userId=(int)$matches[1];
    $action=$matches[2];
    if ($action==='warn') {
        $result=community_warning_issue($adminId,$userId,(string)($_POST['category'] ?? ''),(string)($_POST['reason'] ?? ''),null,null);
    } else {
        $days=(int)(filter_var($_POST['days'] ?? '',FILTER_VALIDATE_INT) ?: 0);
        $result=community_suspension_start($adminId,$userId,(string)($_POST['category'] ?? ''),(string)($_POST['reason'] ?? ''),(string)($_POST['note'] ?? ''),$days,null,null);
    }
    if (!$result['ok']) {
        if ($result['code']==='not_found') { admin_page_not_found($owner,'admin/users/'.$userId); exit; }
        admin_redirect('admin/users/'.$userId.'?done='.($result['code']==='state' ? 'state' : ($result['code']==='forbidden' ? 'forbidden' : 'invalid')));
    }
    admin_redirect('admin/users/'.$userId.'?done='.($action==='warn' ? 'warned' : 'suspended'));
}

/** Hides, republishes or soft-deletes the reported content through the panel's
 *  existing community operations, so moderation never duplicates that logic. */
function admin_moderation_content_action(int $adminId,array $report,string $action): array {
    $postId=(int)$report['post_id'];
    if ((string)$report['content_type']==='post') {
        if ($action==='hide') return admin_community_post_set_status($adminId,$postId,'hidden');
        if ($action==='publish') return admin_community_post_set_status($adminId,$postId,'published');
        if ($action==='delete') return admin_community_post_delete($adminId,$postId);
        return ['ok'=>false,'code'=>'invalid'];
    }
    if ($action==='delete') return admin_community_comment_delete($adminId,$postId,(int)$report['content_id']);
    return ['ok'=>false,'code'=>'invalid'];
}

/* -------------------------------------------------------------------------
 * The member's moderation history, embedded in the users module
 * ---------------------------------------------------------------------- */

/**
 * One card on the user detail page: the confirmed-report count, warnings,
 * suspensions and the current account state, plus the two management forms.
 * Rejected reports are shown as a separate, clearly non-punitive number.
 */
function admin_moderation_user_section(int $userId): void {
    $history=admin_moderation_user_history($userId);
    if (!$history) return;
    $user=$history['user'];
    $suspension=community_user_suspension($userId);

    echo '<div class="adm-section-head"><h2 class="adm-section-head__title">سوابق نظارت انجمن</h2>'
        .'<p class="adm-section-head__lead">فقط گزارش‌های تأییدشده تخلف محسوب می‌شوند؛ گزارش ردشده در این شمارش نمی‌آید.</p></div>';

    echo '<div class="adm-metrics">';
    echo adm_metric_card('mod-confirmed',['label'=>'گزارش‌های تأییدشده','value'=>$history['confirmed_reports'],'available'=>true,'icon'=>'flag','tone'=>$history['confirmed_reports']>0?'warn':'ok','hint'=>'گزارش تأییدشده علیه این کاربر']);
    echo adm_metric_card('mod-warnings',['label'=>'اخطارها','value'=>$history['warnings_count'],'available'=>true,'icon'=>'mail','tone'=>'gold','hint'=>'اخطارهای صادرشده برای این کاربر']);
    echo adm_metric_card('mod-suspensions',['label'=>'تعلیق‌ها','value'=>$history['suspensions_count'],'available'=>true,'icon'=>'lock','tone'=>$history['suspensions_count']>0?'err':'ok','hint'=>'کل تعلیق‌های ثبت‌شده، شامل رفع‌شده']);
    echo adm_metric_card('mod-rejected',['label'=>'گزارش‌های ردشده','value'=>$history['rejected_reports'],'available'=>true,'icon'=>'check','tone'=>'slate','hint'=>'گزارش‌هایی که تخلف تشخیص داده نشد']);
    echo '</div>';

    if ($suspension!==null) {
        echo '<div class="adm-alert adm-alert--warn" role="status">'.adm_icon('lock',18).'<span><strong>تعلیق موقت فعال است.</strong> '
            .'دلیل: '.h($suspension['reason']).' · پایان: '.h($suspension['ends_at']!==null ? admin_datetime_fa((int)strtotime($suspension['ends_at'].' UTC')) : 'نامشخص').'</span></div>';
    }

    $violationRows=[];
    foreach ($history['violations'] as $row) {
        $violationRows[]=[
            'id'=>'#'.(int)$row['id'],
            'category'=>adm_badge(community_report_reason_label((string)$row['category']),'err'),
            'content'=>admin_moderation_content_cell($row),
            'source'=>h($row['source']==='report' ? 'گزارش کاربر' : ($row['source']==='detection' ? 'تشخیص خودکار' : 'دستی')),
            'date'=>'<span class="adm-table__muted">'.h(admin_user_date((string)$row['created_at'])).'</span>',
        ];
    }
    adm_card_open(['title'=>'تخلف‌های ثبت‌شده','subtitle'=>'آخرین تخلف‌های تأییدشدهٔ این کاربر','body_class'=>'adm-card__body adm-card__body--flush']);
    echo adm_table(['columns'=>['id'=>['label'=>'شناسه'],'category'=>['label'=>'نوع'],'content'=>['label'=>'محتوا'],'source'=>['label'=>'منبع'],'date'=>['label'=>'تاریخ']],
        'rows'=>$violationRows,'empty'=>['title'=>'تخلفی ثبت نشده','برای این کاربر تخلف تأییدشده‌ای وجود ندارد.','check']]);
    adm_card_close(['body_class'=>'adm-card__body adm-card__body--flush']);

    $warningRows=[];
    foreach ($history['warnings'] as $row) {
        $warningRows[]=[
            'date'=>'<span class="adm-table__muted">'.h(admin_user_date((string)$row['created_at'])).'</span>',
            'category'=>h(community_report_reason_label((string)$row['category'])),
            'reason'=>h(mb_substr((string)$row['reason'],0,90)),
            'read'=>adm_status($row['read_at']!==null ? 'خوانده‌شده' : 'خوانده‌نشده',$row['read_at']!==null ? 'neutral' : 'warn'),
        ];
    }
    adm_card_open(['title'=>'اخطارها','body_class'=>'adm-card__body adm-card__body--flush']);
    echo adm_table(['columns'=>['date'=>['label'=>'تاریخ'],'category'=>['label'=>'دسته'],'reason'=>['label'=>'متن'],'read'=>['label'=>'وضعیت']],
        'rows'=>$warningRows,'empty'=>['title'=>'اخطاری صادر نشده','این کاربر تا امروز اخطاری دریافت نکرده است.','mail']]);
    adm_card_close(['body_class'=>'adm-card__body adm-card__body--flush']);

    $suspensionRows=[];
    foreach ($history['suspensions'] as $row) {
        $label=community_suspension_state_label(community_suspension_state($row));
        $suspensionRows[]=[
            'id'=>'<a class="adm-table__strong" href="'.h(adm_url('admin/community/suspended-users/'.(int)$row['id'])).'">#'.(int)$row['id'].'</a>',
            'reason'=>h(mb_substr((string)$row['reason'],0,70)),
            'start'=>'<span class="adm-table__muted">'.h(admin_user_date((string)$row['starts_at'])).'</span>',
            'end'=>$row['ends_at']!==null ? '<span class="adm-table__muted">'.h(admin_user_date((string)$row['ends_at'])).'</span>' : '<span class="adm-table__muted">نامشخص</span>',
            'state'=>adm_status($label['label'],$label['tone']),
        ];
    }
    adm_card_open(['title'=>'تعلیق‌ها','body_class'=>'adm-card__body adm-card__body--flush']);
    echo adm_table(['columns'=>['id'=>['label'=>'شناسه'],'reason'=>['label'=>'دلیل'],'start'=>['label'=>'شروع'],'end'=>['label'=>'پایان'],'state'=>['label'=>'وضعیت']],
        'rows'=>$suspensionRows,'empty'=>['title'=>'تعلیقی ثبت نشده','این حساب هرگز تعلیق نشده است.','lock']]);
    adm_card_close(['body_class'=>'adm-card__body adm-card__body--flush']);

    if ((string)$user['status']!=='suspended') {
        adm_card_open(['title'=>'اقدام مدیریتی','description'=>'اخطار در مرکز اعلان‌های کاربر دیده می‌شود. تعلیق موقت ورود را نمی‌بندد، اما انتشار پست و نظر، دنبال‌کردن و پسندیدن را تا پایان مدت متوقف می‌کند.']);
        echo '<details class="adm-inline-details"><summary class="adm-btn adm-btn--ghost adm-btn--sm">'.adm_icon('mail',16).'<span>ارسال اخطار</span></summary>'
            .'<form class="adm-form adm-form--compact" action="'.h(url('admin/users/'.$userId.'/warn')).'" method="post">'
            .'<input type="hidden" name="csrf" value="'.h(admin_csrf_token()).'">'
            .adm_select_field(['name'=>'category','label'=>'دستهٔ اخطار','required'=>true,'options'=>array_map(static fn(array $r): string => $r['label'],community_report_reasons())])
            .adm_field(['name'=>'reason','label'=>'متن اخطار برای کاربر','type'=>'textarea','required'=>true,'rows'=>3])
            .'<div class="adm-form__actions"><button class="adm-btn adm-btn--primary adm-btn--sm" type="submit">ثبت اخطار</button></div></form></details>';
        $userSuspendId='adm-mod-user-suspend-'.$userId;
        $userSuspendForm='adm-mod-user-suspend-form-'.$userId;
        echo adm_btn('تعلیق موقت انجمن',['variant'=>'danger','size'=>'sm','type'=>'button','icon'=>'lock','attrs'=>['data-adm-dialog-open'=>$userSuspendId]]);
        echo adm_dialog([
            'id'=>$userSuspendId,'title'=>'تعلیق موقت انجمن','class'=>'adm-dialog--wide',
            'description'=>'حساب تا پایان مدت تعلیق نمی‌تواند پست یا نظر تازه بفرستد، دنبال کند یا بپسندد.',
            'body'=>'<form id="'.h($userSuspendForm).'" class="adm-form" action="'.h(url('admin/users/'.$userId.'/moderate-suspend')).'" method="post">'
                .'<input type="hidden" name="csrf" value="'.h(admin_csrf_token()).'">'
                .adm_select_field(['name'=>'category','label'=>'دستهٔ تخلف','required'=>true,'options'=>array_map(static fn(array $r): string => $r['label'],community_report_reasons())])
                .adm_field(['name'=>'reason','label'=>'دلیل عمومی تعلیق','type'=>'textarea','required'=>true,'rows'=>3,'help'=>'کاربر این متن را در حساب خود می‌بیند.'])
                .adm_select_field(['name'=>'days','label'=>'مدت تعلیق','required'=>true,'options'=>['1'=>'۲۴ ساعت','3'=>'۳ روز','7'=>'۷ روز','30'=>'۳۰ روز'],'value'=>'7'])
                .adm_field(['name'=>'note','label'=>'توضیح مدیریتی (اختیاری)','type'=>'textarea','rows'=>2])
                .'</form>',
            'actions'=>'<button class="adm-btn adm-btn--ghost" type="button" data-adm-dialog-cancel>انصراف</button>'
                .'<button class="adm-btn adm-btn--danger" type="submit" form="'.h($userSuspendForm).'">تعلیق موقت</button>',
        ]);
        adm_card_close();
    }
}
