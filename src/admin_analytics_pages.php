<?php
declare(strict_types=1);

/*
 * The analytics pages and their JSON endpoints.
 *
 * A page here does three things only: resolve the requested range, ask the
 * analytics service for a payload, and render that payload with the shared kit.
 * No number is calculated in this file, so the page and the JSON endpoint can
 * never disagree about what the same range means.
 */

function admin_page_analytics(array $owner,array $query): void {
    $range=admin_range_parse($query);
    admin_panel_head('admin/analytics',$owner,'شاخص‌های رشد و فعالیت کاربران بر پایهٔ دادهٔ واقعی پلتفرم.');

    echo '<section class="adm-welcome adm-welcome--compact">';
    echo '<div class="adm-welcome__text"><p class="adm-welcome__date">'.h(admin_datetime_fa(time())).'</p>'
        .'<h2 class="adm-welcome__title">تحلیل و آمار</h2>'
        .'<p class="adm-welcome__lead">رشد کاربران، فعالیت روزانه و شاخص‌های آموزشی در بازهٔ «'.h((string)$range['label']).'». هر عدد از رویدادهای ثبت‌شدهٔ پلتفرم محاسبه می‌شود و شاخص بدون منبع، عدد نمایش نمی‌دهد.</p></div>';
    echo '<div class="adm-welcome__range">'.adm_range_picker($range,'admin/analytics',[],url('admin/api/analytics')).'</div>';
    echo '</section>';

    try {
        $payload=analytics_payload($range);
    } catch (Throwable $e) {
        error_log('Admin analytics data failed: '.get_class($e));
        echo adm_error_state('تحلیل و آمار بارگذاری نشد','داده‌های تحلیلی در این لحظه خوانده نشد. چند لحظه بعد دوباره تلاش کنید.',adm_url('admin/analytics',['range'=>$range['key']]));
        admin_panel_foot();
        return;
    }

    echo '<div class="adm-metrics" data-adm-metrics>';
    foreach ($payload['metrics'] as $key=>$metric) echo adm_metric_card((string)$key,$metric);
    echo '</div>';

    $series=$payload['series'];
    echo '<div class="adm-charts">';
    echo adm_chart_card([
        'id'=>'chart-growth','key'=>'growth','title'=>'رشد کل کاربران',
        'description'=>'تعداد تجمعی حساب‌های ثبت‌شده تا پایان هر روز',
        'kind'=>'area','unit'=>'count',
        'series'=>['labels'=>$series['labels'],'full'=>$series['full'],'values'=>$series['cumulative']],
        'empty'=>'هنوز حسابی ثبت نشده است.',
        'fallback'=>adm_series_table($series['labels'],$series['cumulative'],'کل کاربران'),
    ]);
    echo adm_chart_card([
        'id'=>'chart-registrations','key'=>'registrations','title'=>'ثبت‌نام جدید',
        'description'=>'کاربران جدید در هر روز از بازهٔ «'.(string)$range['label'].'»',
        'kind'=>'bar','unit'=>'count',
        'series'=>['labels'=>$series['labels'],'full'=>$series['full'],'values'=>$series['registrations']],
        'empty'=>'در این بازه ثبت‌نامی انجام نشده است.',
        'fallback'=>adm_series_table($series['labels'],$series['registrations'],'ثبت‌نام'),
    ]);
    echo adm_chart_card([
        'id'=>'chart-dau','key'=>'dau','title'=>'روند DAU',
        'description'=>'کاربران یکتای فعال در هر روز',
        'kind'=>'line','unit'=>'count',
        'series'=>['labels'=>$series['labels'],'full'=>$series['full'],'values'=>$series['dau']],
        'empty'=>'در این بازه فعالیتی ثبت نشده است.',
        'fallback'=>adm_series_table($series['labels'],$series['dau'],'DAU'),
    ]);
    echo adm_chart_card([
        'id'=>'chart-wau','key'=>'wau','title'=>'روند WAU',
        'description'=>'کاربران یکتای فعال در ۷ روز منتهی به هر روز',
        'kind'=>'line','unit'=>'count',
        'series'=>['labels'=>$series['labels'],'full'=>$series['full'],'values'=>$series['wau']],
        'empty'=>'برای محاسبهٔ WAU داده کافی نیست.',
        'fallback'=>adm_series_table($series['labels'],$series['wau'],'WAU'),
    ]);
    echo adm_chart_card([
        'id'=>'chart-mau','key'=>'mau','title'=>'روند MAU',
        'description'=>'کاربران یکتای فعال در ۳۰ روز منتهی به هر روز',
        'kind'=>'line','unit'=>'count',
        'series'=>['labels'=>$series['labels'],'full'=>$series['full'],'values'=>$series['mau']],
        'empty'=>'برای محاسبهٔ MAU داده کافی نیست.',
        'fallback'=>adm_series_table($series['labels'],$series['mau'],'MAU'),
    ]);
    echo adm_chart_card([
        'id'=>'chart-events','key'=>'events','title'=>'فعالیت کاربران',
        'description'=>'تعداد رویدادهای فعالیت معتبر در هر روز',
        'kind'=>'bar','unit'=>'count',
        'series'=>['labels'=>$series['labels'],'full'=>$series['full'],'values'=>$series['events']],
        'empty'=>'در این بازه رویداد فعالیتی ثبت نشده است.',
        'fallback'=>adm_series_table($series['labels'],$series['events'],'رویداد'),
    ]);
    echo '</div>';

    admin_analytics_comparison($payload);
    admin_analytics_education($payload);
    admin_analytics_definition();

    admin_panel_foot();
}

function admin_analytics_comparison(array $payload): void {
    $rows=[];
    foreach ($payload['comparison']['rows'] as $row) {
        $rows[]=[
            'metric'=>'<span class="adm-table__strong">'.h((string)$row['label']).'</span>',
            'current'=>analytics_value_html($row['current'],(string)$row['format']),
            'previous'=>analytics_value_html($row['previous'],(string)$row['format']),
            'change'=>adm_status(analytics_change_label($row['change']),analytics_change_tone($row['change'])),
        ];
    }
    $exportParams=['what'=>'analytics','range'=>$payload['range']['key']];
    if ($payload['range']['key']==='custom') $exportParams+=['from'=>$payload['range']['from'],'to'=>$payload['range']['to']];
    adm_card_open([
        'title'=>'مقایسه با دورهٔ قبل',
        'subtitle'=>'بازهٔ «'.$payload['range']['label'].'» در برابر «'.$payload['previous_range']['label'].'» ('.$payload['previous_range']['from'].' تا '.$payload['previous_range']['to'].')',
        'actions'=>adm_csv_button(adm_url('admin/export',$exportParams)),
        'body_class'=>'adm-card__body adm-card__body--flush',
    ]);
    echo adm_table([
        'columns'=>[
            'metric'=>['label'=>'شاخص'],
            'current'=>['label'=>'بازهٔ جاری','numeric'=>true],
            'previous'=>['label'=>'دورهٔ قبل','numeric'=>true],
            'change'=>['label'=>'تغییر'],
        ],
        'rows'=>$rows,
        'empty'=>['title'=>'داده‌ای برای مقایسه نیست','message'=>'در دو دورهٔ متوالی رویدادی ثبت نشده است.'],
    ]);
    adm_card_close();
}

function admin_analytics_education(array $payload): void {
    echo '<div class="adm-section-head"><h2 class="adm-section-head__title">شاخص‌های آموزشی</h2>'
        .'<p class="adm-section-head__lead">فقط شاخص‌هایی که سیستم واقعاً ثبت می‌کند. شاخص بدون منبع با «—» نمایش داده می‌شود.</p></div>';
    echo '<div class="adm-metrics adm-metrics--education">';
    foreach ($payload['education'] as $key=>$metric) echo adm_metric_card((string)$key,$metric);
    echo '</div>';
}

function admin_analytics_definition(): void {
    $events=implode('، ',array_map(static fn(string $event): string => '<code>'.$event.'</code>',ANALYTICS_ACTIVE_EVENTS));
    echo adm_section('فعالیت معتبر یعنی چه؟',
        '<p>«کاربر فعال» کسی است که در بازه دست‌کم یک رویداد فعالیت معتبر داشته باشد: '.$events.'. ورود به حساب و ثبت‌نام در این شمارش نمی‌آیند، چون وجود حساب را نشان می‌دهند نه استفاده از آن.</p>'
        .'<p>DAU کاربران یکتای فعال در یک روز است؛ WAU و MAU پنجرهٔ غلتان ۷ و ۳۰ روزه‌اند. نرخ رشد، ثبت‌نام‌های بازه تقسیم بر تعداد کاربران ابتدای بازه است. اگر مقدار پایهٔ مقایسه صفر باشد، درصد نمایش داده نمی‌شود و وضعیت «دورهٔ قبل صفر بود» می‌آید.</p>');
}

function admin_page_cohort(array $owner,array $query): void {
    $options=analytics_cohort_options($query);
    admin_panel_head('admin/cohort',$owner,'ماندگاری کاربران بر پایهٔ هفته و ماه ثبت‌نام واقعی.');

    echo '<section class="adm-welcome adm-welcome--compact">';
    echo '<div class="adm-welcome__text"><p class="adm-welcome__date">'.h(admin_datetime_fa(time())).'</p>'
        .'<h2 class="adm-welcome__title">تحلیل Cohort</h2>'
        .'<p class="adm-welcome__lead">هر گروه از کاربران بر اساس هفته یا ماه اولین ثبت‌نام واقعی ساخته می‌شود و ماندگاری آن در دوره‌های بعدی سنجیده می‌شود. دوره‌ای که هنوز تمام نشده، خالی می‌ماند.</p></div>';
    echo '<div class="adm-cohort__controls">'.admin_cohort_granularity_tabs($options).'</div>';
    echo '</section>';

    try {
        $payload=analytics_cohort_payload($options);
    } catch (Throwable $e) {
        error_log('Admin cohort data failed: '.get_class($e));
        echo adm_error_state('تحلیل Cohort بارگذاری نشد','داده‌های ماندگاری در این لحظه خوانده نشد. چند لحظه بعد دوباره تلاش کنید.',adm_url('admin/cohort',['granularity'=>$options['granularity']]));
        admin_panel_foot();
        return;
    }

    admin_cohort_filters($options);

    if ($payload['error']!==null) {
        echo '<div class="adm-alert" role="alert">'.adm_icon('alert',18).'<span>'.h((string)$payload['error']).'</span></div>';
    }

    admin_cohort_summary($payload);
    admin_cohort_heatmap($payload);
    admin_cohort_definition($payload);

    admin_panel_foot();
}

function admin_cohort_granularity_tabs(array $options): string {
    // The toggle is a real link per granularity, not a tab id: the page reads
    // ?granularity=week|month, so a link that only changed ?tab= would look
    // active and change nothing.
    $html='<div class="adm-tabs" role="group" aria-label="نوع Cohort">';
    foreach (['week'=>'هفتگی','month'=>'ماهانه'] as $key=>$label) {
        $isActive=$options['granularity']===$key;
        $html.='<a class="adm-tabs__tab'.($isActive?' is-active':'').'"'
            .' href="'.h(adm_url('admin/cohort',['granularity'=>$key,'from'=>$options['from_date'],'to'=>$options['to_date']])).'"'
            .($isActive?' aria-current="true"':'').'>'.h($label).'</a>';
    }
    return $html.'</div>';
}

function admin_cohort_filters(array $options): void {
    $form='<label class="adm-field"><span class="adm-field__label">از تاریخ ثبت‌نام</span>'
        .'<span class="adm-input adm-input--date"><input type="date" name="from" value="'.h($options['from_date']).'" aria-label="از تاریخ ثبت‌نام"></span></label>'
        .'<label class="adm-field"><span class="adm-field__label">تا تاریخ ثبت‌نام</span>'
        .'<span class="adm-input adm-input--date"><input type="date" name="to" value="'.h($options['to_date']).'" aria-label="تا تاریخ ثبت‌نام"></span></label>'
        .'<input type="hidden" name="granularity" value="'.h($options['granularity']).'">';
    echo adm_filter_toolbar([
        'action'=>url('admin/cohort'),
        'fields'=>$form,
        'reset_url'=>adm_url('admin/cohort',['granularity'=>$options['granularity']]),
    ]);
}

function admin_cohort_summary(array $payload): void {
    $summary=$payload['summary'];
    $cards=[
        'cohort_size'=>['label'=>'اندازهٔ کل Cohort','value'=>$summary['cohort_size'],'format'=>'number','available'=>true,'hint'=>'کاربران در بازهٔ ثبت‌نام','icon'=>'users','tone'=>'brand'],
        'average_retention'=>['label'=>'میانگین ماندگاری','value'=>$summary['average_retention'],'format'=>'percent','available'=>$summary['average_retention']!==null,'hint'=>'میانگین وزنی دوره‌های کامل، بدون دورهٔ صفر','icon'=>'chart','tone'=>'gold'],
        'week1'=>['label'=>'ماندگاری هفتهٔ ۱','value'=>$summary['week1'],'format'=>'percent','available'=>$summary['week1']!==null,'hint'=>'کاربران فعال در هفتهٔ بعد از ثبت‌نام','icon'=>'calendar','tone'=>'slate'],
        'week4'=>['label'=>'ماندگاری هفتهٔ ۴','value'=>$summary['week4'],'format'=>'percent','available'=>$summary['week4']!==null,'hint'=>'کاربران فعال چهار هفته بعد','icon'=>'calendar','tone'=>'slate'],
        'month1'=>['label'=>'ماندگاری ماه ۱','value'=>$summary['month1'],'format'=>'percent','available'=>$summary['month1']!==null,'hint'=>$payload['granularity']==='month' ? 'کاربران فعال در ماه بعد' : 'فقط در حالت ماهانه','icon'=>'calendar','tone'=>'slate'],
    ];
    echo '<div class="adm-metrics">';
    foreach ($cards as $key=>$card) echo adm_metric_card((string)$key,$card);
    echo '</div>';
}

function admin_cohort_heatmap(array $payload): void {
    $columns=['cohort'=>['label'=>'Cohort'],'size'=>['label'=>'اندازه','numeric'=>true]];
    foreach ($payload['columns'] as $column) $columns['p'.$column['index']]=['label'=>(string)$column['label'],'numeric'=>true];

    $rows=[];
    foreach ($payload['rows'] as $row) {
        $cells=[
            'cohort'=>'<span class="adm-table__strong">'.h((string)$row['label']).'</span>',
            'size'=>fa((int)$row['size']),
        ];
        foreach ($row['cells'] as $cell) {
            $cells['p'.$cell['period']]=admin_cohort_cell($cell,$row['size']);
        }
        $rows[]=$cells;
    }

    adm_card_open([
        'title'=>'نقشهٔ حرارتی ماندگاری',
        'subtitle'=>'هر خانه: درصد کاربران Cohort که در آن دوره دست‌کم یک فعالیت معتبر داشته‌اند.',
        'actions'=>'<span class="adm-card__count">'.fa(count($payload['rows'])).' Cohort</span>'
            .adm_csv_button(adm_url('admin/export',['what'=>'cohort','granularity'=>$payload['granularity'],'from'=>$payload['from_date'],'to'=>$payload['to_date']])),
        'body_class'=>'adm-card__body adm-card__body--flush',
    ]);
    if ($payload['empty']) {
        echo adm_empty_state('Cohortی در این بازه نیست','در بازهٔ ثبت‌نام انتخاب‌شده هیچ کاربری ثبت‌نام نکرده است. بازه را بزرگ‌تر کنید.','users');
    } elseif ($payload['insufficient']) {
        echo adm_empty_state('داده برای محاسبهٔ ماندگاری کافی نیست','Cohortها ساخته شده‌اند اما هنوز هیچ دورهٔ کاملی بعد از ثبت‌نام آن‌ها نگذشته است.','chart');
        echo adm_table(['columns'=>$columns,'rows'=>$rows,'class'=>'adm-table--heat']);
    } else {
        echo adm_table(['columns'=>$columns,'rows'=>$rows,'class'=>'adm-table--heat']);
    }
    adm_card_close();
}

// One heatmap cell. The percentage is the number; the tooltip says how many
// people it stands for, because 25% of four users is a different fact from 25%
// of four hundred. A cell whose period has not finished carries no number.
function admin_cohort_cell(array $cell,int $cohortSize): string {
    if ($cell['complete']!==true || $cell['percent']===null) {
        return '<span class="adm-heat adm-heat--na" title="این دوره هنوز کامل نشده است">—</span>';
    }
    $percent=(float)$cell['percent'];
    $label=fa(str_replace('.','٫',rtrim(rtrim(number_format($percent,1,'.',''),'0'),'.'))).'٪';
    $title=fa((int)$cell['active']).' کاربر فعال از '.fa($cohortSize).' نفر';
    return '<span class="adm-heat '.analytics_heat_class($percent).'" title="'.h($title).'">'.$label.'</span>';
}

function analytics_heat_class(float $percent): string {
    if ($percent>=80) return 'adm-heat--r5';
    if ($percent>=60) return 'adm-heat--r4';
    if ($percent>=40) return 'adm-heat--r3';
    if ($percent>=20) return 'adm-heat--r2';
    return 'adm-heat--r1';
}

function admin_cohort_definition(array $payload): void {
    $unit=$payload['granularity']==='month' ? 'ماه' : 'هفته';
    echo adm_section('روش محاسبه',
        '<p>هر Cohort از کاربرانی ساخته می‌شود که اولین ثبت‌نام موفقشان در یک '.$unit.' مشخص بوده است. ماندگاری دورهٔ n برابر است با تعداد کاربران همان Cohort که در آن '.$unit.' دست‌کم یک رویداد فعالیت معتبر داشته‌اند، تقسیم بر اندازهٔ اولیهٔ Cohort و ضرب در ۱۰۰.</p>'
        .'<p>دورهٔ صفر به تعریف ۱۰۰٪ است. دوره‌ای که هنوز تمام نشده با «—» نمایش داده می‌شود، نه صفر. میانگین ماندگاری وزنی است و دورهٔ صفر را در بر نمی‌گیرد. همهٔ مرزها بر اساس وقت تهران و هفتهٔ آغازشده از شنبه محاسبه می‌شوند.</p>');
}

/* -------------------------------------------------------------------------
 * JSON endpoints
 * ---------------------------------------------------------------------- */

function admin_api_json(int $status,array $payload): void {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
}

function admin_api_analytics(): void {
    if (admin_current()===null) { admin_api_json(401,['error'=>'unauthorized']); return; }
    $range=admin_range_parse($_GET);
    if ($range['error']!==null) { admin_api_json(400,['error'=>'invalid_range','message'=>$range['error']]); return; }
    try {
        admin_api_json(200,analytics_payload($range));
    } catch (Throwable $e) {
        error_log('Admin analytics API failed: '.get_class($e));
        admin_api_json(503,['error'=>'unavailable']);
    }
}

function admin_api_cohort(): void {
    if (admin_current()===null) { admin_api_json(401,['error'=>'unauthorized']); return; }
    $options=analytics_cohort_options($_GET);
    if ($options['error']!==null) { admin_api_json(400,['error'=>'invalid_range','message'=>$options['error']]); return; }
    try {
        admin_api_json(200,analytics_cohort_payload($options));
    } catch (Throwable $e) {
        error_log('Admin cohort API failed: '.get_class($e));
        admin_api_json(503,['error'=>'unavailable']);
    }
}

function analytics_value_html(mixed $value,string $format): string {
    if ($value===null) return '<span class="adm-metric__na">—</span>';
    if ($format==='percent') {
        return fa(str_replace('.','٫',rtrim(rtrim(number_format((float)$value,1,'.',''),'0'),'.'))).'٪';
    }
    return fa((string)$value);
}

function analytics_change_tone(array $change): string {
    if ($change['state']==='up') return 'ok';
    if ($change['state']==='down') return 'warn';
    return 'neutral';
}
