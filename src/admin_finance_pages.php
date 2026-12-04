<?php
declare(strict_types=1);

/*
 * The finance pages: revenue dashboard, transactions, subscriptions and their
 * detail pages, the CSV export and the one management action (manual renewal).
 *
 * Presentation only. Every figure comes from admin_finance.php, so the page, the
 * chart, the CSV and the tests all read the same calculation.
 */

function admin_page_revenue(array $owner,array $query): void {
    $range=admin_range_parse($query);
    $tab=($query['tab'] ?? '')==='transactions' ? 'transactions' : 'overview';
    admin_panel_head('admin/revenue',$owner,'درآمد تأییدشده، تراکنش‌ها و وضعیت اشتراک‌ها.');

    echo '<section class="adm-welcome adm-welcome--compact">';
    echo '<div class="adm-welcome__text"><p class="adm-welcome__date">'.h(admin_datetime_fa(time())).'</p>'
        .'<h2 class="adm-welcome__title">درآمد و گزارش مالی</h2>'
        .'<p class="adm-welcome__lead">درآمد فقط از پرداخت‌های تأییدشده ساخته می‌شود و به سهم اشتراک و دوره تفکیک می‌شود. سفارش‌های در انتظار و ناموفق در هیچ عدد درآمدی حساب نمی‌شوند. این صفحه فقط می‌خواند و وضعیت هیچ پرداختی را تغییر نمی‌دهد.</p></div>';
    // The overview refreshes from its own JSON route; the transactions tab is a
    // server-rendered list, so its range control navigates normally and the
    // list, its filters and the page count all come back from the server.
    $endpoint=$tab==='transactions' ? null : url('admin/api/revenue');
    echo '<div class="adm-welcome__range">'.adm_range_picker($range,'admin/revenue',['tab'=>$tab==='transactions'?'transactions':''],$endpoint).'</div>';
    echo '</section>';

    admin_finance_tabs($tab,$range);

    try {
        if ($tab==='transactions') {
            admin_finance_transactions($range,$query);
        } else {
            admin_finance_overview($range,$query);
        }
    } catch (Throwable $e) {
        error_log('Admin revenue page failed: '.get_class($e));
        echo adm_error_state('گزارش مالی بارگذاری نشد','داده‌های مالی در این لحظه خوانده نشد. چند لحظه بعد دوباره تلاش کنید.',adm_url('admin/revenue',['range'=>$range['key']]));
    }

    admin_panel_foot();
}

function admin_finance_tabs(string $tab,array $range): void {
    $keep=['range'=>$range['key']];
    if ($range['key']==='custom') $keep+=['from'=>$range['from_date'],'to'=>$range['to_date']];
    echo '<div class="adm-tabs adm-tabs--inline" role="group" aria-label="بخش‌های مالی">';
    foreach (['overview'=>'نمای مالی','transactions'=>'تراکنش‌ها'] as $key=>$label) {
        $params=$keep;
        if ($key==='transactions') $params['tab']='transactions';
        $isActive=$tab===$key;
        echo '<a class="adm-tabs__tab'.($isActive?' is-active':'').'" href="'.h(adm_url('admin/revenue',$params)).'"'.($isActive?' aria-current="true"':'').'>'.h($label).'</a>';
    }
    echo '</div>';
}

function admin_finance_overview(array $range,array $query): void {
    $metrics=finance_metrics($range);
    $series=finance_series($range);
    $summary=finance_revenue_summary($range);

    echo '<div class="adm-metrics" data-adm-metrics>';
    foreach ($metrics as $key=>$metric) echo adm_metric_card((string)$key,$metric);
    echo '</div>';

    echo '<div class="adm-charts">';
    echo adm_chart_card([
        'id'=>'chart-revenue','key'=>'revenue','title'=>'روند درآمد','description'=>'مجموع پرداخت‌های تأییدشده در هر روز، به تومان',
        'kind'=>'area','unit'=>'toman',
        'series'=>['labels'=>$series['labels'],'full'=>$series['full'],'values'=>$series['total']],
        'empty'=>'در این بازه پرداخت تأییدشده‌ای ثبت نشده است.',
        'fallback'=>adm_series_table($series['labels'],$series['total'],'درآمد',true),
    ]);
    echo adm_chart_card([
        'id'=>'chart-subscription-revenue','key'=>'subscription_revenue','title'=>'درآمد اشتراک','description'=>'سهم پلن‌ها از پرداخت‌های تأییدشده، به تومان',
        'kind'=>'bar','unit'=>'toman',
        'series'=>['labels'=>$series['labels'],'full'=>$series['full'],'values'=>$series['subscription']],
        'empty'=>'در این بازه فروش اشتراکی ثبت نشده است.',
        'fallback'=>adm_series_table($series['labels'],$series['subscription'],'درآمد اشتراک',true),
    ]);
    echo adm_chart_card([
        'id'=>'chart-course-revenue','key'=>'course_revenue','title'=>'درآمد دوره','description'=>'سهم دوره‌ها از پرداخت‌های تأییدشده، به تومان',
        'kind'=>'bar','unit'=>'toman',
        'series'=>['labels'=>$series['labels'],'full'=>$series['full'],'values'=>$series['course']],
        'empty'=>'در این بازه فروش دوره‌ای ثبت نشده است.',
        'fallback'=>adm_series_table($series['labels'],$series['course'],'درآمد دوره',true),
    ]);
    echo adm_chart_card([
        'id'=>'chart-paid-count','key'=>'paid_count','title'=>'پرداخت‌های موفق','description'=>'تعداد سفارش پرداخت‌شده در هر روز',
        'kind'=>'line','unit'=>'count',
        'series'=>['labels'=>$series['labels'],'full'=>$series['full'],'values'=>$series['success']],
        'empty'=>'در این بازه پرداخت موفقی ثبت نشده است.',
        'fallback'=>adm_series_table($series['labels'],$series['success'],'پرداخت موفق'),
    ]);
    echo adm_chart_card([
        'id'=>'chart-failed-count','key'=>'failed_count','title'=>'پرداخت‌های ناموفق','description'=>'سفارش‌هایی که درگاه آن‌ها را تأیید نکرد',
        'kind'=>'bar','unit'=>'count',
        'series'=>['labels'=>$series['labels'],'full'=>$series['full'],'values'=>$series['failed']],
        'empty'=>'در این بازه پرداخت ناموفقی ثبت نشده است.',
        'fallback'=>adm_series_table($series['labels'],$series['failed'],'پرداخت ناموفق'),
    ]);
    echo adm_chart_card([
        'id'=>'chart-new-subscriptions','key'=>'new_subscriptions','title'=>'اشتراک‌های جدید','description'=>'اشتراک‌هایی که در هر روز شروع شده‌اند',
        'kind'=>'bar','unit'=>'count',
        'series'=>['labels'=>$series['labels'],'full'=>$series['full'],'values'=>$series['new_subscriptions']],
        'empty'=>'در این بازه اشتراک جدیدی شروع نشده است.',
        'fallback'=>adm_series_table($series['labels'],$series['new_subscriptions'],'اشتراک جدید'),
    ]);
    echo '</div>';

    echo '<div class="adm-alert adm-alert--info" role="status" data-adm-finance-empty'.($summary['count']>0?' hidden':'').'>'
        .adm_icon('inbox',18).'<span>در این بازه تراکنشی ثبت نشده است. بازهٔ دیگری را انتخاب کنید یا بازهٔ سفارشی را بزرگ‌تر بگیرید.</span></div>';

    admin_finance_reconciliation($range,$summary);
    admin_finance_notes();
}

// The line that proves the split adds up. If a paid order carries an amount the
// stored items do not explain, it is named here instead of being hidden inside
// one of the two revenue lines.
function admin_finance_reconciliation(array $range,array $summary): void {
    $total=$summary['total'];
    $share=static function(int $part) use ($total): string {
        if ($total<=0) return '—';
        return admin_percent_text(round($part/$total*100,1));
    };
    $rows=[
        ['line'=>'درآمد اشتراک','amount'=>$summary['subscription'],'share'=>$share($summary['subscription'])],
        ['line'=>'درآمد دوره','amount'=>$summary['course'],'share'=>$share($summary['course'])],
    ];
    if (!$summary['reconciled']) {
        $rows[]=['line'=>'مبلغ تخصیص‌نیافته','amount'=>$summary['unattributed'],'share'=>$share($summary['unattributed'])];
    }
    $rows[]=['line'=>'جمع درآمد تأییدشده','amount'=>$total,'share'=>$total>0?'۱۰۰٪':'—'];

    $html=adm_table([
        'columns'=>[
            'line'=>['label'=>'جزء'],
            'amount'=>['label'=>'مبلغ (تومان)','numeric'=>true],
            'share'=>['label'=>'سهم','numeric'=>true],
        ],
        'rows'=>array_map(static fn(array $row): array => [
            'line'=>'<span class="adm-table__strong">'.h($row['line']).'</span>',
            'amount'=>plan_toman($row['amount']),
            'share'=>$row['share'],
        ],$rows),
    ]);
    adm_card_open([
        'title'=>'تفکیک و تطبیق درآمد',
        'subtitle'=>'جمع دو خط درآمد باید برابر جمع کل باشد؛ بازهٔ «'.$range['label'].'»',
        'actions'=>'<a class="adm-btn adm-btn--ghost adm-btn--sm" href="'.h(adm_url('admin/revenue/export',['what'=>'revenue','range'=>$range['key']]+($range['key']==='custom'?['from'=>$range['from_date'],'to'=>$range['to_date']]:[]))).'">'.adm_icon('download',16).'<span>CSV</span></a>',
        'body_class'=>'adm-card__body adm-card__body--flush',
    ]);
    echo $html;
    echo '<p class="adm-card__footnote">'.($summary['reconciled']
        ? 'هر دو خط با جمع کل می‌خوانند؛ مبلغی خارج از این دو دسته ثبت نشده است.'
        : 'بخشی از مبلغ سفارش‌های پرداخت‌شده با اقلام ذخیره‌شدهٔ همان سفارش نمی‌خواند و جدا نمایش داده می‌شود.').'</p>';
    adm_card_close();
}

function admin_finance_notes(): void {
    echo adm_section('قواعد محاسبه',
        '<p><strong>درآمد</strong> مجموع سفارش‌هایی است که وضعیت آن‌ها «پرداخت‌شده» است و با تاریخ پرداخت در بازه قرار می‌گیرند. سفارش در انتظار، لغوشده و ناموفق در هیچ عدد درآمدی حساب نمی‌شود.</p>'
        .'<p><strong>تفکیک</strong> از اقلام ذخیره‌شدهٔ همان سفارش می‌آید: مبلغ قلم پلن به درآمد اشتراک و مبلغ قلم دوره به درآمد دوره. اشتراک Pro شامل دوره‌های پولی نیست، پس خرید این دو از هم جدا ثبت می‌شود.</p>'
        .'<p><strong>واحد پول</strong> ذخیره‌سازی ریال است و همهٔ اعداد این صفحه تومان‌اند (تقسیم بر ۱۰). <strong>اشتراک فعال</strong> و <strong>اشتراک منقضی</strong> وضعیت همین لحظه‌اند، نه بازهٔ انتخابی.</p>'
        .'<p><strong>بازپرداخت</strong> در این سیستم پیاده‌سازی نشده است؛ هیچ مبلغ بازپرداختی نمایش داده نمی‌شود و عملیات Refund در پنل وجود ندارد.</p>');
}

/* -------------------------------------------------------------------------
 * Transactions
 * ---------------------------------------------------------------------- */

function admin_finance_transactions(array $range,array $query): void {
    $filters=finance_order_filters_for_range($query,$range);
    $list=finance_orders_list($filters);

    $rows=[];
    foreach ($list['rows'] as $row) {
        $kind=finance_order_kind($row);
        $gateway=finance_order_gateway($row['authority']);
        $status=finance_order_status_label((string)$row['status']);
        $rows[]=[
            'id'=>'<a class="adm-table__code" dir="ltr" href="'.h(adm_url('admin/revenue/'.(int)$row['id'])).'">#'.(int)$row['id'].'</a>',
            'user'=>'<span class="adm-table__strong">'.h(admin_user_display_name((string)($row['name'] ?? ''),(string)($row['phone'] ?? ''))).'</span>'
                .'<span class="adm-table__code" dir="ltr">'.h((string)($row['phone'] ?? '')).'</span>',
            'kind'=>adm_badge($kind['label'],$kind['tone']),
            'amount'=>'<span class="adm-table__strong">'.plan_toman(finance_order_toman($row)).'</span>',
            'gateway'=>adm_badge($gateway['label'],$gateway['tone']),
            'status'=>adm_status($status[0],$status[1]),
            'created'=>'<span class="adm-table__muted">'.h(admin_user_date((string)$row['created_at'])).'</span>',
            'paid'=>$row['paid_at']!==null ? '<span class="adm-table__muted">'.h(admin_user_date((string)$row['paid_at'])).'</span>' : '<span class="adm-table__muted">—</span>',
        ];
    }

    $keep=finance_order_query_state($filters);
    echo admin_finance_order_filters_bar($filters);

    adm_card_open([
        'title'=>'تراکنش‌ها',
        'subtitle'=>'نمایش '.fa(count($list['rows'])).' سفارش از '.fa($list['filtered']).' نتیجهٔ فیلترشده',
        'actions'=>'<span class="adm-card__count">'.fa($list['total']).' سفارش</span>'
            .'<a class="adm-btn adm-btn--ghost adm-btn--sm" href="'.h(adm_url('admin/revenue/export',['what'=>'transactions']+$keep)).'">'.adm_icon('download',16).'<span>CSV</span></a>',
        'body_class'=>'adm-card__body adm-card__body--flush',
    ]);
    echo adm_table([
        'columns'=>[
            'id'=>['label'=>'شناسه'],
            'user'=>['label'=>'کاربر'],
            'kind'=>['label'=>'نوع خرید'],
            'amount'=>['label'=>'مبلغ','numeric'=>true],
            'gateway'=>['label'=>'درگاه'],
            'status'=>['label'=>'وضعیت'],
            'created'=>['label'=>'ایجاد'],
            'paid'=>['label'=>'پرداخت'],
        ],
        'rows'=>$rows,
        'empty'=>['title'=>'تراکنشی با این فیلترها نیست','message'=>'بازه یا فیلترها را تغییر دهید.','icon'=>'card'],
        'pagination'=>$list['pages']>1 ? adm_pagination($list['page'],$list['pages'],'admin/revenue',$keep+['tab'=>'transactions']) : '',
    ]);
    adm_card_close();
}

function admin_finance_order_filters_bar(array $filters): string {
    $fields=adm_search_input('q',$filters['q'],'شناسه، پیگیری، نام یا موبایل')
        .adm_select('status',$filters['status'],[''=>'همهٔ وضعیت‌ها']+finance_order_statuses(),'وضعیت')
        .adm_select('kind',$filters['kind'],[''=>'همهٔ خریدها','plan'=>'اشتراک','course'=>'دوره'],'نوع خرید')
        .adm_select('gateway',$filters['gateway'],[''=>'همهٔ درگاه‌ها','sandbox'=>'درگاه آزمایشی','zarinpal'=>'زرین‌پال','none'=>'بدون درگاه'],'درگاه')
        .adm_daterange_labeled('from',$filters['from'],'to',$filters['to'])
        .'<label class="adm-field"><span class="adm-field__label">از مبلغ (تومان)</span><span class="adm-input adm-input--date"><input type="number" min="0" step="1000" name="min" value="'.h($filters['min']!==null ? (string)$filters['min'] : '').'" aria-label="از مبلغ"></span></label>'
        .'<label class="adm-field"><span class="adm-field__label">تا مبلغ (تومان)</span><span class="adm-input adm-input--date"><input type="number" min="0" step="1000" name="max" value="'.h($filters['max']!==null ? (string)$filters['max'] : '').'" aria-label="تا مبلغ"></span></label>';
    return adm_filter_toolbar([
        'action'=>url('admin/revenue'),
        'extra'=>['tab'=>'transactions'],
        'fields'=>$fields,
        'reset_url'=>adm_url('admin/revenue',['tab'=>'transactions']),
    ]);
}

function finance_order_query_state(array $filters): array {
    $state=['tab'=>'transactions'];
    if ($filters['q']!=='') $state['q']=$filters['q'];
    if ($filters['status']!=='') $state['status']=$filters['status'];
    if ($filters['kind']!=='') $state['kind']=$filters['kind'];
    if ($filters['gateway']!=='') $state['gateway']=$filters['gateway'];
    if ($filters['from']!==null) $state['from']=admin_local_day($filters['from']);
    if ($filters['to']!==null) $state['to']=admin_local_day(gmdate('Y-m-d H:i:s',strtotime($filters['to'].' UTC')-86400));
    if ($filters['min']!==null) $state['min']=$filters['min'];
    if ($filters['max']!==null) $state['max']=$filters['max'];
    return $state;
}

function admin_page_transaction_detail(array $owner,int $orderId,array $query): void {
    try {
        $detail=finance_order_detail($orderId);
    } catch (Throwable $e) {
        error_log('Admin transaction detail failed: '.get_class($e));
        admin_panel_head('admin/revenue',$owner,'جزئیات تراکنش.');
        echo adm_error_state('تراکنش بارگذاری نشد','اطلاعات این سفارش در این لحظه خوانده نشد.',adm_url('admin/revenue',['tab'=>'transactions']));
        admin_panel_foot();
        return;
    }
    if ($detail===null) { admin_page_not_found($owner,'admin/revenue/'.$orderId); return; }

    $order=$detail['order'];
    admin_panel_head('admin/revenue',$owner,'جزئیات سفارش #'.(int)$order['id'].'.',null,[
        ['label'=>'درآمد و گزارش مالی','path'=>'admin/revenue'],
        ['label'=>'سفارش #'.(int)$order['id'],'path'=>null],
    ]);

    echo '<section class="adm-user-hero"><div class="adm-user-hero__identity">'
        .'<div><h2 class="adm-user-hero__name">سفارش <span dir="ltr">#'.(int)$order['id'].'</span></h2>'
        .'<p class="adm-user-hero__meta">'.h(admin_user_date((string)$order['created_at'])).'<span class="adm-dot" aria-hidden="true"></span>'.h($detail['kind']['label']).'</p>'
        .'<p class="adm-user-hero__badges">'.adm_status($detail['status'][0],$detail['status'][1]).adm_badge($detail['gateway']['label'],$detail['gateway']['tone']).'</p></div></div>'
        .'<div class="adm-user-hero__actions"><a class="adm-btn adm-btn--ghost adm-btn--sm" href="'.h(adm_url('admin/revenue',['tab'=>'transactions'])).'">'.adm_icon('chevron-right',16).'<span>بازگشت به تراکنش‌ها</span></a></div></section>';

    $facts=[
        'شناسه سفارش'=>'<span dir="ltr">#'.(int)$order['id'].'</span>',
        'کاربر'=>'<a href="'.h(adm_url('admin/users/'.(int)$order['user_id'])).'">'.h(admin_user_display_name((string)($order['name'] ?? ''),(string)($order['phone'] ?? ''))).'</a>',
        'شماره موبایل'=>'<span dir="ltr">'.h((string)($order['phone'] ?? '')).'</span>',
        'نوع خرید'=>h($detail['kind']['label']),
        'مبلغ'=>plan_toman($detail['split']['total']),
        'واحد پول'=>'تومان (ذخیره‌سازی ریال)',
        'درگاه'=>h($detail['gateway']['label']),
        'وضعیت'=>adm_status($detail['status'][0],$detail['status'][1]),
        'تاریخ ایجاد'=>h(admin_user_date((string)$order['created_at'])),
        'تاریخ پرداخت'=>$order['paid_at']!==null ? h(admin_user_date((string)$order['paid_at'])) : '<span class="adm-table__muted">پرداخت نشده</span>',
        'شماره پیگیری'=>$order['ref_id']!==null && $order['ref_id']!=='' ? '<span dir="ltr">'.h((string)$order['ref_id']).'</span>' : '<span class="adm-table__muted">—</span>',
    ];
    adm_card_open([
        'title'=>'اطلاعات تراکنش',
        'subtitle'=>'فقط داده‌های ثبت‌شدهٔ سیستم؛ توکن یا کلید درگاه جایی ذخیره و نمایش داده نمی‌شود',
        'actions'=>adm_csv_button(adm_url('admin/export',['what'=>'order','id'=>(int)$order['id']])),
        'body_class'=>'adm-card__body adm-card__body--flush',
    ]);
    echo adm_facts_table($facts);
    adm_card_close(['body_class'=>'adm-card__body adm-card__body--flush']);

    $itemRows=[];
    foreach ($detail['items'] as $item) {
        $itemRows[]=[
            'item'=>'<span class="adm-table__strong">'.h($item['title']).'</span><span class="adm-table__code" dir="ltr">'.h($item['slug']).'</span>',
            'type'=>adm_badge($item['type']==='plan'?'اشتراک':'دوره',$item['type']==='plan'?'brand':'slate'),
            'price'=>plan_toman((int)$item['price']),
        ];
    }
    adm_card_open([
        'title'=>'اقلام سفارش',
        'subtitle'=>'همان اقلامی که هنگام پرداخت ذخیره و هنگام تأیید دوباره قیمت‌گذاری شده‌اند',
        'actions'=>$itemRows ? adm_csv_button(adm_url('admin/export',['what'=>'order-items','id'=>(int)$order['id']])) : '',
        'body_class'=>'adm-card__body adm-card__body--flush',
    ]);
    if (!$itemRows) {
        echo adm_empty_state('قلمی ثبت نشده','این سفارش اقلام ذخیره‌شده ندارد.','inbox');
    } else {
        echo adm_table([
            'columns'=>[
                'item'=>['label'=>'قلم'],
                'type'=>['label'=>'نوع'],
                'price'=>['label'=>'مبلغ','numeric'=>true],
            ],
            'rows'=>$itemRows,
        ]);
    }
    adm_card_close();

    if ($detail['subscription']!==null) {
        $sub=$detail['subscription'];
        adm_card_open([
            'title'=>'اشتراک مرتبط',
            'subtitle'=>'این سفارش این اشتراک را ساخته است',
            'actions'=>adm_csv_button(adm_url('admin/export',['what'=>'subscription','id'=>(int)$sub['id']])),
            'body_class'=>'adm-card__body adm-card__body--flush',
        ]);
        echo adm_facts_table([
            'شناسه اشتراک'=>'<a href="'.h(adm_url('admin/subscriptions/'.(int)$sub['id'])).'" dir="ltr">#'.(int)$sub['id'].'</a>',
            'پلن'=>h(PLANS[$sub['plan']]['name'] ?? (string)$sub['plan']),
            'شروع'=>h(admin_user_date((string)$sub['starts_at'])),
            'پایان'=>h(admin_user_date((string)$sub['expires_at'])),
        ]);
        adm_card_close(['body_class'=>'adm-card__body adm-card__body--flush']);
    }

    echo adm_section('دسترسی این صفحه',
        '<p>این صفحه فقط می‌خواند. وضعیت پرداخت تنها از مسیر تأیید سمت سرور درگاه تغییر می‌کند؛ هیچ کنترل یا دکمه‌ای در پنل وجود ندارد که سفارشی را بدون تأیید درگاه «پرداخت‌شده» کند.</p>');

    admin_panel_foot();
}

/* -------------------------------------------------------------------------
 * Subscriptions
 * ---------------------------------------------------------------------- */

function admin_page_subscriptions(array $owner,array $query): void {
    $filters=finance_subscription_filters($query);
    admin_panel_head('admin/subscriptions',$owner,'اشتراک‌های ثبت‌شده، وضعیت و تاریخ انقضا.');

    try {
        $list=finance_subscriptions_list($filters);
    } catch (Throwable $e) {
        error_log('Admin subscriptions list failed: '.get_class($e));
        echo adm_error_state('فهرست اشتراک‌ها بارگذاری نشد','داده‌های اشتراک در این لحظه خوانده نشد.',adm_url('admin/subscriptions'));
        admin_panel_foot();
        return;
    }

    echo '<section class="adm-welcome adm-welcome--compact">';
    echo '<div class="adm-welcome__text"><p class="adm-welcome__date">'.h(admin_datetime_fa(time())).'</p>'
        .'<h2 class="adm-welcome__title">اشتراک‌ها</h2>'
        .'<p class="adm-welcome__lead">هر ردیف یک دورهٔ اشتراک است که یک پرداخت تأییدشده ساخته است. وضعیت «منقضی» از تاریخ پایان همین لحظه خوانده می‌شود و پایان اشتراک، اطلاعات یا پروژه‌های کاربر را حذف نمی‌کند.</p></div>';
    echo '</section>';

    if ($filters['error']!==null) {
        echo '<div class="adm-alert" role="alert">'.adm_icon('alert',18).'<span>'.h((string)$filters['error']).'</span></div>';
    }

    $rows=[];
    foreach ($list['rows'] as $row) {
        $state=finance_subscription_state($row);
        $rows[]=[
            'user'=>'<a class="adm-table__strong" href="'.h(adm_url('admin/users/'.(int)$row['user_id'])).'">'.h(admin_user_display_name((string)($row['name'] ?? ''),(string)($row['phone'] ?? ''))).'</a>'
                .'<span class="adm-table__code" dir="ltr">'.h((string)($row['phone'] ?? '')).'</span>',
            'plan'=>adm_badge(PLANS[$row['plan']]['name'] ?? (string)$row['plan'],$row['plan']==='pro'?'brand':'slate'),
            'state'=>adm_status($state['label'],$state['tone']),
            'starts'=>'<span class="adm-table__muted">'.h(admin_user_date((string)$row['starts_at'])).'</span>',
            'expires'=>'<span class="adm-table__muted">'.h(admin_user_date((string)$row['expires_at'])).'</span>',
            'amount'=>$row['order_id']!==null ? plan_toman(finance_order_toman($row)) : '<span class="adm-table__muted">—</span>',
            'order'=>$row['order_id']!==null ? '<a class="adm-table__code" dir="ltr" href="'.h(adm_url('admin/revenue/'.(int)$row['order_id'])).'">#'.(int)$row['order_id'].'</a>' : '<span class="adm-table__muted">—</span>',
            'renewed'=>admin_finance_last_renewal_cell((int)$row['id']),
        ];
    }

    $keep=finance_subscription_query_state($filters);
    $sortUrl=static function(string $key,string $direction) use ($keep): string {
        $keep['ssort']=$key;
        $keep['sdir']=$direction;
        unset($keep['page']);
        return adm_url('admin/subscriptions',$keep);
    };

    echo admin_finance_subscription_filters_bar($filters);

    adm_card_open([
        'title'=>'اشتراک‌ها',
        'subtitle'=>'نمایش '.fa(count($list['rows'])).' اشتراک از '.fa($list['filtered']).' نتیجهٔ فیلترشده',
        'actions'=>'<span class="adm-card__count">'.fa($list['total']).' اشتراک</span>'
            .'<a class="adm-btn adm-btn--ghost adm-btn--sm" href="'.h(adm_url('admin/revenue/export',['what'=>'subscriptions']+$keep)).'">'.adm_icon('download',16).'<span>CSV</span></a>',
        'body_class'=>'adm-card__body adm-card__body--flush',
    ]);
    echo adm_table([
        'columns'=>[
            'user'=>['label'=>'کاربر'],
            'plan'=>['label'=>'پلن'],
            'state'=>['label'=>'وضعیت'],
            'starts'=>['label'=>'شروع','sort'=>'starts'],
            'expires'=>['label'=>'پایان','sort'=>'expires'],
            'amount'=>['label'=>'مبلغ پرداخت‌شده','numeric'=>true],
            'order'=>['label'=>'سفارش'],
            'renewed'=>['label'=>'آخرین تمدید'],
        ],
        'rows'=>$rows,
        'sort'=>['key'=>$filters['sort'],'dir'=>$filters['dir']],
        'sort_url'=>$sortUrl,
        'empty'=>['title'=>'اشتراکی با این فیلترها نیست','message'=>'بازه یا فیلترها را تغییر دهید.','icon'=>'card'],
        'pagination'=>$list['pages']>1 ? adm_pagination($list['page'],$list['pages'],'admin/subscriptions',$keep) : '',
    ]);
    adm_card_close();

    echo adm_section('دربارهٔ وضعیت‌ها',
        '<p><strong>فعال</strong> یعنی اشتراک شروع شده و پایان آن نرسیده است. <strong>منقضی</strong> یعنی تاریخ پایان گذشته یا سیستم آن را با اشتراک بعدی بسته است. وضعیت «لغوشده» تنها وقتی نمایش داده می‌شود که ردیفی با این وضعیت وجود داشته باشد؛ سیستم فعلی لغو اشتراک تولید نمی‌کند و این صفحه آن را نمی‌سازد.</p>');

    admin_panel_foot();
}

function admin_finance_subscription_filters_bar(array $filters): string {
    $fields=adm_search_input('q',$filters['q'],'نام یا شماره موبایل')
        .adm_select('plan',$filters['plan'],[''=>'همهٔ پلن‌ها']+finance_plan_options(),'پلن')
        .adm_select('status',$filters['status'],[''=>'همهٔ وضعیت‌ها','active'=>'فعال','expired'=>'منقضی','cancelled'=>'لغوشده'],'وضعیت')
        .adm_daterange_labeled('from',$filters['from'],'to',$filters['to'])
        .adm_select('ssort',$filters['sort'],['starts'=>'تاریخ شروع','expires'=>'تاریخ پایان'],'مرتب‌سازی');
    return adm_filter_toolbar([
        'action'=>url('admin/subscriptions'),
        'extra'=>['sdir'=>$filters['dir']],
        'fields'=>$fields,
        'reset_url'=>url('admin/subscriptions'),
    ]);
}

function finance_subscription_query_state(array $filters): array {
    $state=[];
    if ($filters['q']!=='') $state['q']=$filters['q'];
    if ($filters['plan']!=='') $state['plan']=$filters['plan'];
    if ($filters['status']!=='') $state['status']=$filters['status'];
    if ($filters['from']!==null) $state['from']=admin_local_day($filters['from']);
    if ($filters['to']!==null) $state['to']=admin_local_day(gmdate('Y-m-d H:i:s',strtotime($filters['to'].' UTC')-86400));
    $state['ssort']=$filters['sort'];
    $state['sdir']=$filters['dir'];
    return $state;
}

function admin_finance_last_renewal_cell(int $subscriptionId): string {
    $renewal=finance_subscription_last_renewal($subscriptionId);
    if ($renewal===null) return '<span class="adm-table__muted">—</span>';
    $suffix=$renewal['source']==='manual' ? ' <span class="adm-badge adm-badge--warn">دستی</span>' : '';
    return '<span class="adm-table__muted">'.h(admin_user_date($renewal['at'])).'</span>'.$suffix;
}

function admin_page_subscription_detail(array $owner,int $subscriptionId,array $query): void {
    try {
        $detail=finance_subscription_detail($subscriptionId);
    } catch (Throwable $e) {
        error_log('Admin subscription detail failed: '.get_class($e));
        admin_panel_head('admin/subscriptions',$owner,'جزئیات اشتراک.');
        echo adm_error_state('اشتراک بارگذاری نشد','اطلاعات این اشتراک در این لحظه خوانده نشد.',adm_url('admin/subscriptions'));
        admin_panel_foot();
        return;
    }
    if ($detail===null) { admin_page_not_found($owner,'admin/subscriptions/'.$subscriptionId); return; }

    $subscription=$detail['subscription'];
    $name=admin_user_display_name((string)($subscription['name'] ?? ''),(string)($subscription['phone'] ?? ''));
    admin_panel_head('admin/subscriptions',$owner,'جزئیات اشتراک '.$name.'.',null,[
        ['label'=>'اشتراک‌ها','path'=>'admin/subscriptions'],
        ['label'=>'اشتراک #'.(int)$subscription['id'],'path'=>null],
    ]);
    admin_user_notice($query);

    echo '<section class="adm-user-hero"><div class="adm-user-hero__identity">'
        .'<div><h2 class="adm-user-hero__name">اشتراک <span dir="ltr">#'.(int)$subscription['id'].'</span></h2>'
        .'<p class="adm-user-hero__meta"><a href="'.h(adm_url('admin/users/'.(int)$subscription['user_id'])).'">'.h($name).'</a><span class="adm-dot" aria-hidden="true"></span><span dir="ltr">'.h((string)($subscription['phone'] ?? '')).'</span></p>'
        .'<p class="adm-user-hero__badges">'.adm_badge(PLANS[$subscription['plan']]['name'] ?? (string)$subscription['plan'],'brand').adm_status($detail['state']['label'],$detail['state']['tone']).'</p></div></div>'
        .'<div class="adm-user-hero__actions"><a class="adm-btn adm-btn--ghost adm-btn--sm" href="'.h(adm_url('admin/subscriptions')).'">'.adm_icon('chevron-right',16).'<span>بازگشت به فهرست</span></a>'
        .admin_finance_renew_control($subscription,$detail['state']).'</div></section>';

    $facts=[
        'پلن'=>h(PLANS[$subscription['plan']]['name'] ?? (string)$subscription['plan']),
        'وضعیت'=>adm_status($detail['state']['label'],$detail['state']['tone']),
        'تاریخ شروع'=>h(admin_user_date((string)$subscription['starts_at'])),
        'تاریخ پایان'=>h(admin_user_date((string)$subscription['expires_at'])),
        'مبلغ پرداخت‌شده'=>$detail['paid']!==null ? plan_toman($detail['paid']) : '<span class="adm-table__muted">بدون پرداخت ثبت‌شده</span>',
        'آخرین تمدید'=>$detail['last_renewal']!==null
            ? h(admin_user_date($detail['last_renewal']['at'])).($detail['last_renewal']['source']==='manual'?' (دستی)':'')
            : '<span class="adm-table__muted">—</span>',
    ];
    adm_card_open([
        'title'=>'اطلاعات اشتراک',
        'subtitle'=>'این دورهٔ اشتراک و منبع آن',
        'actions'=>adm_csv_button(adm_url('admin/export',['what'=>'subscription','id'=>(int)$subscription['id']])),
        'body_class'=>'adm-card__body adm-card__body--flush',
    ]);
    echo adm_facts_table($facts);
    adm_card_close(['body_class'=>'adm-card__body adm-card__body--flush']);

    adm_card_open([
        'title'=>'پرداخت مرتبط',
        'subtitle'=>'سفارشی که این اشتراک را ساخته است',
        'actions'=>$detail['order']!==null ? adm_csv_button(adm_url('admin/export',['what'=>'order','id'=>(int)$detail['order']['id']])) : '',
        'body_class'=>'adm-card__body adm-card__body--flush',
    ]);
    if ($detail['order']===null) {
        echo adm_empty_state('پرداختی به این اشتراک وصل نیست','این اشتراک بدون سفارش پرداخت ثبت شده است؛ مثلاً تمدید دستی. هیچ پرداختی برای آن جعل نشده است.','card');
    } else {
        $order=$detail['order'];
        $status=finance_order_status_label((string)$order['status']);
        echo adm_facts_table([
            'سفارش'=>'<a href="'.h(adm_url('admin/revenue/'.(int)$order['id'])).'" dir="ltr">#'.(int)$order['id'].'</a>',
            'مبلغ'=>plan_toman(finance_order_toman($order)),
            'وضعیت'=>adm_status($status[0],$status[1]),
            'تاریخ پرداخت'=>$order['paid_at']!==null ? h(admin_user_date((string)$order['paid_at'])) : '—',
            'پیگیری'=>'<span dir="ltr">'.h((string)($order['ref_id'] ?? '—')).'</span>',
        ]);
    }
    adm_card_close(['body_class'=>'adm-card__body adm-card__body--flush']);

    if ($detail['history']) {
        $rows=[];
        foreach ($detail['history'] as $row) {
            $state=finance_subscription_state($row);
            $rows[]=[
                'id'=>'<a class="adm-table__code" dir="ltr" href="'.h(adm_url('admin/subscriptions/'.(int)$row['id'])).'">#'.(int)$row['id'].'</a>',
                'plan'=>adm_badge(PLANS[$row['plan']]['name'] ?? (string)$row['plan'],'slate'),
                'state'=>adm_status($state['label'],$state['tone']),
                'starts'=>'<span class="adm-table__muted">'.h(admin_user_date((string)$row['starts_at'])).'</span>',
                'expires'=>'<span class="adm-table__muted">'.h(admin_user_date((string)$row['expires_at'])).'</span>',
            ];
        }
        adm_card_open([
            'title'=>'سایر اشتراک‌های این کاربر',
            'subtitle'=>'تاریخچه باقی می‌ماند؛ ردیف‌ها هرگز حذف نمی‌شوند',
            'actions'=>adm_csv_button(adm_url('admin/export',['what'=>'subscription-history','id'=>(int)$subscription['id']])),
            'body_class'=>'adm-card__body adm-card__body--flush',
        ]);
        echo adm_table([
            'columns'=>['id'=>['label'=>'شناسه'],'plan'=>['label'=>'پلن'],'state'=>['label'=>'وضعیت'],'starts'=>['label'=>'شروع'],'expires'=>['label'=>'پایان']],
            'rows'=>$rows,
        ]);
        adm_card_close();
    }

    admin_finance_renew_dialog($subscription,$detail['state']);
    echo adm_section('دربارهٔ تمدید دستی',
        '<p>تمدید دستی تاریخ پایان را یک دورهٔ '.fa(BILLING_PERIOD_DAYS).' روزه جلو می‌برد و در گزارش داخلی پنل با دلیل و نام مالک ثبت می‌شود. این عملیات هیچ سفارش یا پرداختی نمی‌سازد و مبلغی به سوابق مالی اضافه نمی‌کند.</p>');

    admin_panel_foot();
}

function admin_finance_renew_control(array $subscription,array $state): string {
    if ($state['key']==='cancelled') return '';
    return '<button class="adm-btn adm-btn--primary adm-btn--sm" type="button" data-adm-dialog-open="adm-subscription-renew">'.adm_icon('refresh',16).'<span>تمدید دستی</span></button>';
}

function admin_finance_renew_dialog(array $subscription,array $state): void {
    if ($state['key']==='cancelled') return;
    $body='<form id="adm-subscription-renew-form" class="adm-form" action="'.h(url('admin/subscriptions/'.(int)$subscription['id'].'/renew')).'" method="post">'
        .'<input type="hidden" name="csrf" value="'.h(admin_csrf_token()).'">'
        .adm_field([
            'name'=>'reason','label'=>'دلیل تمدید','type'=>'textarea','required'=>true,
            'placeholder'=>'مثلاً: پرداخت خارج از درگاه تأیید شد یا جبران اختلال سرویس',
            'help'=>'این دلیل همراه نام مالک در گزارش داخلی پنل ثبت می‌شود.',
        ])
        .'<p class="adm-form__note">با تمدید، تاریخ پایان یک دورهٔ '.fa(BILLING_PERIOD_DAYS).' روزه جلو می‌رود. هیچ پرداخت یا سفارشی ثبت نمی‌شود.</p>'
        .'</form>';
    echo adm_dialog([
        'id'=>'adm-subscription-renew',
        'title'=>'تمدید دستی اشتراک',
        'description'=>'اشتراک '.fa(BILLING_PERIOD_DAYS).' روز دیگر ادامه پیدا می‌کند.',
        'body'=>$body,
        'actions'=>'<button class="adm-btn adm-btn--ghost" type="button" data-adm-dialog-cancel>انصراف</button>'
            .'<button class="adm-btn adm-btn--primary" type="submit" form="adm-subscription-renew-form">تمدید</button>',
    ]);
}

/* -------------------------------------------------------------------------
 * JSON endpoint
 * ---------------------------------------------------------------------- */

function admin_api_revenue(): void {
    if (admin_current()===null) { admin_api_json(401,['error'=>'unauthorized']); return; }
    $range=admin_range_parse($_GET);
    if ($range['error']!==null) { admin_api_json(400,['error'=>'invalid_range','message'=>$range['error']]); return; }
    try {
        admin_api_json(200,finance_payload($range));
    } catch (Throwable $e) {
        error_log('Admin revenue API failed: '.get_class($e));
        admin_api_json(503,['error'=>'unavailable']);
    }
}

/* -------------------------------------------------------------------------
 * POST
 * ---------------------------------------------------------------------- */

function admin_finance_handle_post(string $path): bool {
    if (!preg_match('~^admin/subscriptions/([1-9][0-9]{0,18})/renew$~D',$path,$matches)) return false;
    $owner=admin_current();
    if ($owner===null) admin_require();
    if (!admin_csrf_valid()) admin_csrf_refuse();
    $result=finance_subscription_renew((int)$matches[1],(string)($_POST['reason'] ?? ''),(int)$owner['id']);
    if (!$result['ok']) {
        if ($result['code']==='not_found') { admin_page_not_found($owner,'admin/subscriptions/'.$matches[1]); exit; }
        admin_redirect('admin/subscriptions/'.$matches[1].'?done='.($result['code']==='state'?'state':'invalid'));
    }
    admin_redirect('admin/subscriptions/'.$matches[1].'?done=renewed');
}
