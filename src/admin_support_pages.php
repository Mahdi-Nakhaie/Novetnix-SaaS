<?php
declare(strict_types=1);

/*
 * The support pages: the queue with its counters, the ticket detail with the
 * conversation and the reply box, and the two write endpoints.
 *
 * Presentation only. The counters, the list, the thread and every write come
 * from admin_support.php, which in turn uses the product's support service, so
 * the student panel and this page always read the same ticket.
 */

function admin_page_support(array $owner,array $query): void {
    $filters=admin_support_filters($query);
    admin_panel_head('admin/support',$owner,'صف درخواست‌های پشتیبانی، پاسخ‌گویی و وضعیت تیکت‌ها.');

    try {
        $counts=admin_support_counts();
        $list=admin_support_list($owner,$filters);
    } catch (Throwable $e) {
        error_log('Admin support list failed: '.get_class($e));
        echo adm_error_state('مرکز پشتیبانی بارگذاری نشد','داده‌های پشتیبانی در این لحظه خوانده نشد. چند لحظه بعد دوباره تلاش کنید.',adm_url('admin/support'));
        admin_panel_foot();
        return;
    }

    echo '<section class="adm-welcome adm-welcome--compact">';
    echo '<div class="adm-welcome__text"><p class="adm-welcome__date">'.h(admin_datetime_fa(time())).'</p>'
        .'<h2 class="adm-welcome__title">مرکز پشتیبانی</h2>'
        .'<p class="adm-welcome__lead">همهٔ تیکت‌های دانشجویان در همان سیستمی که پنل دانشجو از آن می‌خواند. پاسخ شما در همان مکالمه ثبت می‌شود و وضعیت تیکت هم‌زمان در هر دو پنل عوض می‌شود.</p></div>';
    echo '</section>';

    admin_support_metrics($counts);

    if ($filters['error']!==null) {
        echo '<div class="adm-alert" role="alert">'.adm_icon('alert',18).'<span>'.h((string)$filters['error']).'</span></div>';
    }

    $rows=[];
    foreach ($list['items'] as $ticket) {
        $rows[]=[
            'ticket'=>'<a class="adm-table__strong" href="'.h(adm_url('admin/support/'.(string)$ticket['public_id'])).'">'.h((string)$ticket['subject']).'</a>'
                .'<span class="adm-table__code" dir="ltr">'.h((string)$ticket['public_id']).'</span>',
            'user'=>'<span class="adm-table__strong">'.h((string)($ticket['owner']['name'] ?? '')).'</span>'
                .'<span class="adm-table__code" dir="ltr">'.h((string)($ticket['owner']['phone'] ?? '')).'</span>',
            'category'=>adm_badge((string)$ticket['category_label'],'neutral'),
            'priority'=>adm_status((string)$ticket['priority_label'],admin_support_priority_tone((string)$ticket['priority'])),
            'status'=>adm_status((string)$ticket['status_label'],admin_support_status_tone((string)$ticket['status'])),
            'created'=>'<span class="adm-table__muted">'.h(admin_user_date((string)$ticket['created_at'])).'</span>',
            'activity'=>admin_support_activity_cell($ticket),
        ];
    }

    $keep=admin_support_query_state($filters);
    $sortUrl=static function(string $key,string $direction) use ($keep): string {
        $keep['tsort']=$key;
        unset($keep['page']);
        return adm_url('admin/support',$keep);
    };
    // The three sorts the brief asks for are links, so the order is a server
    // decision rather than a client rearrangement of one page.
    $sortLinks='<div class="adm-sort-links" role="group" aria-label="ترتیب نمایش">';
    foreach (['activity'=>'آخرین فعالیت','created'=>'جدیدترین','oldest'=>'قدیمی‌ترین'] as $key=>$label) {
        $isActive=$filters['sort']===$key;
        $sortLinks.='<a class="adm-sort-links__link'.($isActive?' is-active':'').'" href="'.h($sortUrl($key,'desc')).'"'.($isActive?' aria-current="true"':'').'>'.h($label).'</a>';
    }
    $sortLinks.='</div>';

    echo admin_support_filters_bar($filters);

    adm_card_open([
        'title'=>'تیکت‌ها',
        'subtitle'=>'نمایش '.fa(count($list['items'])).' تیکت از '.fa($list['total']).' نتیجهٔ فیلترشده',
        'actions'=>$sortLinks.'<span class="adm-card__count">'.fa($counts['total']).' تیکت</span>'
            .adm_csv_button(adm_url('admin/export',['what'=>'support']+$keep)),
        'body_class'=>'adm-card__body adm-card__body--flush',
    ]);
    echo adm_table([
        'columns'=>[
            'ticket'=>['label'=>'تیکت'],
            'user'=>['label'=>'کاربر'],
            'category'=>['label'=>'دسته'],
            'priority'=>['label'=>'اولویت'],
            'status'=>['label'=>'وضعیت'],
            'created'=>['label'=>'ثبت'],
            'activity'=>['label'=>'آخرین فعالیت'],
        ],
        'rows'=>$rows,
        'empty'=>['title'=>'تیکتی با این فیلترها نیست','message'=>'فیلترها یا بازهٔ تاریخ را تغییر دهید.','icon'=>'lifebuoy'],
        'pagination'=>$list['pages']>1 ? adm_pagination($list['page'],$list['pages'],'admin/support',$keep) : '',
    ]);
    adm_card_close();

    // Guests have no account to own a ticket, so the contact form stores their
    // message in the contact table; the desk reads them here, beside the queue,
    // so nothing submitted on that form lives outside the support section.
    $guestMessages=q('SELECT name,phone,category,subject,message,created_at FROM contact_messages ORDER BY id DESC LIMIT 20')->fetchAll();
    if ($guestMessages) {
        $guestRows=[];
        foreach ($guestMessages as $message) {
            $guestRows[]=[
                'message'=>'<span class="adm-table__strong">'.h((string)$message['subject']).'</span>'
                    .'<span class="adm-table__muted">'.h(mb_strimwidth((string)$message['message'],0,120,'…','UTF-8')).'</span>',
                'who'=>'<span class="adm-table__strong">'.h((string)$message['name']).'</span>'
                    .'<span class="adm-table__code" dir="ltr">'.h((string)$message['phone']).'</span>',
                'category'=>adm_badge((string)$message['category'],'neutral'),
                'created'=>'<span class="adm-table__muted">'.h(admin_user_date((string)$message['created_at'])).'</span>',
            ];
        }
        adm_card_open([
            'title'=>'پیام‌های فرم تماس',
            'subtitle'=>'پیام مهمانانی که هنوز حساب ندارند؛ '.fa(count($guestRows)).' پیام آخر',
            'body_class'=>'adm-card__body adm-card__body--flush',
        ]);
        echo adm_table([
            'columns'=>[
                'message'=>['label'=>'پیام'],
                'who'=>['label'=>'فرستنده'],
                'category'=>['label'=>'دسته'],
                'created'=>['label'=>'ثبت'],
            ],
            'rows'=>$guestRows,
            'empty'=>['title'=>'پیامی ثبت نشده','message'=>'پیام‌های فرم تماس اینجا نمایش داده می‌شوند.','icon'=>'mail'],
        ]);
        adm_card_close();
    }

    admin_panel_foot();
}

function admin_support_metrics(array $counts): void {
    $cards=[
        'total'=>['label'=>'کل تیکت‌ها','value'=>$counts['total'],'format'=>'number','available'=>true,'hint'=>'همهٔ تیکت‌های ثبت‌شده','icon'=>'lifebuoy','tone'=>'brand'],
        'awaiting_support'=>['label'=>'در انتظار پاسخ مدیر','value'=>$counts['awaiting_support'],'format'=>'number','available'=>true,'hint'=>'تیکت باز یا منتظر پشتیبانی','icon'=>'inbox','tone'=>'gold'],
        'awaiting_user'=>['label'=>'در انتظار پاسخ کاربر','value'=>$counts['awaiting_user'],'format'=>'number','available'=>true,'hint'=>'پاسخ داده شده و خوانده نشده','icon'=>'clock','tone'=>'slate'],
        'open'=>['label'=>'تیکت‌های باز','value'=>$counts['open'],'format'=>'number','available'=>true,'hint'=>'هر تیکت غیربسته','icon'=>'folder','tone'=>'brand'],
        'closed'=>['label'=>'تیکت‌های بسته','value'=>$counts['closed'],'format'=>'number','available'=>true,'hint'=>'بسته‌شده','icon'=>'check','tone'=>'ok'],
        'new_today'=>['label'=>'تیکت جدید امروز','value'=>$counts['new_today'],'format'=>'number','available'=>true,'hint'=>'ثبت‌شده از ابتدای امروز','icon'=>'spark','tone'=>'slate'],
        'unread_messages'=>['label'=>'پیام خوانده‌نشده','value'=>$counts['unread_messages'],'format'=>'number','available'=>true,'hint'=>'پیام دانشجویان که مدیر نخوانده','icon'=>'mail','tone'=>'err'],
    ];
    echo '<div class="adm-metrics" data-adm-metrics>';
    foreach ($cards as $key=>$card) echo adm_metric_card((string)$key,$card);
    echo '</div>';
}

function admin_support_status_tone(string $status): string {
    return [
        'open'=>'brand',
        'awaiting_support'=>'gold',
        'awaiting_user'=>'slate',
        'answered'=>'ok',
        'closed'=>'neutral',
    ][$status] ?? 'neutral';
}

function admin_support_priority_tone(string $priority): string {
    return ['urgent'=>'err','high'=>'gold','normal'=>'neutral','low'=>'slate'][$priority] ?? 'neutral';
}

function admin_support_activity_cell(array $ticket): string {
    $last=(string)($ticket['last_message_at'] ?? '')!=='' ? (string)$ticket['last_message_at'] : (string)$ticket['created_at'];
    $unread=(int)($ticket['unread_count'] ?? 0);
    return '<span class="adm-table__muted">'.h(admin_user_date($last)).'</span>'
        .($unread>0 ? ' <span class="adm-badge adm-badge--err">'.fa($unread).' خوانده‌نشده</span>' : '');
}

function admin_support_filters_bar(array $filters): string {
    $fields=adm_search_input('q',$filters['q'],'شناسه، موضوع، نام یا موبایل')
        .adm_select('status',$filters['status'],[''=>'همهٔ وضعیت‌ها']+admin_support_status_options(),'وضعیت')
        .adm_select('priority',$filters['priority'],[''=>'همهٔ اولویت‌ها']+SUPPORT_PRIORITIES,'اولویت')
        .adm_select('category',$filters['category'],[''=>'همهٔ دسته‌ها']+SUPPORT_CATEGORIES,'دسته')
        .adm_daterange_labeled('from',$filters['from'],'to',$filters['to']);
    return adm_filter_toolbar([
        'action'=>url('admin/support'),
        'extra'=>['tsort'=>$filters['sort']],
        'fields'=>$fields,
        'reset_url'=>url('admin/support'),
    ]);
}

/* -------------------------------------------------------------------------
 * Detail
 * ---------------------------------------------------------------------- */

// The one place an attachment leaves the server for the panel. The service
// rebuilds the path from the stored basename and checks the ticket's owner or
// the admin role first, so a guessed id cannot reach another ticket's file.
function admin_support_send_attachment(array $owner,int $attachmentId): void {
    try {
        [$row,$file]=admin_support_attachment_open($owner,$attachmentId);
    } catch (TicketError $e) {
        admin_page_not_found($owner,'admin/support/attachment/'.$attachmentId);
        return;
    }
    $inline=in_array((string)$row['mime_type'],['image/jpeg','image/png','image/webp','image/gif','application/pdf','text/plain'],true);
    $name=str_replace(['"','\\',"\r","\n"],' ',(string)$row['original_name']);
    header('Content-Type: '.(string)$row['mime_type']);
    header('Content-Disposition: '.($inline?'inline':'attachment').'; filename="'.$name.'"; filename*=UTF-8\'\''.rawurlencode($name));
    header('Content-Length: '.filesize($file));
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');
    readfile($file);
}

function admin_page_support_ticket(array $owner,string $publicId,array $query): void {
    // Opening the thread is the moment the owner sees the learner's messages, so
    // the read state is recorded here. It is the service's own read event and is
    // idempotent; it never moves a ticket's status for an admin viewer.
    admin_support_mark_read($owner,$publicId);
    try {
        $detail=admin_support_detail($owner,$publicId);
    } catch (Throwable $e) {
        error_log('Admin support detail failed: '.get_class($e));
        admin_panel_head('admin/support',$owner,'جزئیات تیکت پشتیبانی.');
        echo adm_error_state('تیکت بارگذاری نشد','این تیکت در این لحظه خوانده نشد. چند لحظه بعد دوباره تلاش کنید.',adm_url('admin/support'));
        admin_panel_foot();
        return;
    }
    if ($detail===null) { admin_page_not_found($owner,'admin/support/'.$publicId); return; }

    $ticket=$detail['ticket'];
    $closed=(string)$ticket['status']==='closed';
    admin_panel_head('admin/support',$owner,'مکالمهٔ تیکت '.$publicId.'.',null,[
        ['label'=>'پشتیبانی','path'=>'admin/support'],
        ['label'=>(string)$ticket['subject'],'path'=>null],
    ]);
    admin_support_notice($query);

    echo '<section class="adm-user-hero"><div class="adm-user-hero__identity">'
        .'<div><h2 class="adm-user-hero__name">'.h((string)$ticket['subject']).'</h2>'
        .'<p class="adm-user-hero__meta"><span dir="ltr">'.h($publicId).'</span><span class="adm-dot" aria-hidden="true"></span>'.h((string)$ticket['category_label']).'<span class="adm-dot" aria-hidden="true"></span>ثبت '.h(admin_user_date((string)$ticket['created_at'])).'</p>'
        .'<p class="adm-user-hero__badges">'.adm_status((string)$ticket['status_label'],admin_support_status_tone((string)$ticket['status']))
        .adm_status((string)$ticket['priority_label'],admin_support_priority_tone((string)$ticket['priority'])).'</p></div></div>'
        .'<div class="adm-user-hero__actions"><a class="adm-btn adm-btn--ghost adm-btn--sm" href="'.h(adm_url('admin/support')).'">'.adm_icon('chevron-right',16).'<span>بازگشت به صف</span></a>'
        .'<button class="adm-btn adm-btn--primary adm-btn--sm" type="button" data-adm-dialog-open="adm-support-status">'.adm_icon('refresh',16).'<span>تغییر وضعیت</span></button></div></section>';

    admin_support_ticket_facts($ticket,$detail);

    $attachmentsByMessage=[];
    foreach ($detail['attachments'] as $attachment) $attachmentsByMessage[(int)($attachment['id'] ?? 0)]=$attachment;

    echo '<div class="adm-support-layout">';
    echo '<section class="adm-conv" aria-label="تاریخچهٔ مکالمه">';
    echo '<header class="adm-conv__head"><h2>مکالمه</h2><span class="adm-card__count">'.fa(count($detail['messages'])).' پیام</span></header>';
    if (!$detail['messages']) {
        echo adm_empty_state('پیامی در این تیکت نیست','مکالمه‌ای برای نمایش ثبت نشده است.','inbox');
    } else {
        echo '<ol class="adm-conv__list">';
        foreach ($detail['messages'] as $message) admin_support_bubble($message);
        echo '</ol>';
    }
    echo '</section>';

    echo '<aside class="adm-conv__side">';
    admin_support_reply_form($publicId,$closed);
    admin_support_attachments_card($detail['attachments']);
    admin_support_user_card($detail);
    echo '</aside>';
    echo '</div>';

    admin_support_status_dialog($publicId,$ticket);
    admin_panel_foot();
}

function admin_support_ticket_facts(array $ticket,array $detail): void {
    $facts=[
        'شناسه تیکت'=>'<span dir="ltr">'.h((string)$ticket['public_id']).'</span>',
        'وضعیت'=>adm_status((string)$ticket['status_label'],admin_support_status_tone((string)$ticket['status'])),
        'اولویت'=>adm_status((string)$ticket['priority_label'],admin_support_priority_tone((string)$ticket['priority'])),
        'دسته'=>h((string)$ticket['category_label']),
        'تاریخ ایجاد'=>h(admin_user_date((string)$ticket['created_at'])),
        'آخرین فعالیت'=>h(admin_user_date((string)($ticket['last_message_at'] ?? '')!=='' ? (string)$ticket['last_message_at'] : (string)$ticket['created_at'])),
    ];
    adm_card_open([
        'title'=>'اطلاعات تیکت',
        'subtitle'=>'وضعیت و دسته‌بندی این درخواست',
        'actions'=>adm_csv_button(adm_url('admin/export',['what'=>'ticket','id'=>(string)$ticket['public_id']])),
        'body_class'=>'adm-card__body adm-card__body--flush',
    ]);
    echo adm_facts_table($facts);
    adm_card_close(['body_class'=>'adm-card__body adm-card__body--flush']);
}

function admin_support_user_card(array $detail): void {
    $owner=$detail['ticket']['owner'] ?? null;
    adm_card_open(['title'=>'کاربر','subtitle'=>'فقط اطلاعات لازم برای پاسخ‌گویی','body_class'=>'adm-card__body']);
    if ($owner===null) {
        echo adm_empty_state('کاربر نامشخص','این تیکت به حسابی وصل نیست.','users');
    } else {
        echo '<dl class="adm-facts">'
            .'<div class="adm-facts__row"><dt>نام</dt><dd>'.h((string)$owner['name']).'</dd></div>'
            .'<div class="adm-facts__row"><dt>موبایل</dt><dd dir="ltr">'.h((string)$owner['phone']).'</dd></div>'
            .'<div class="adm-facts__row"><dt>شناسه کاربری</dt><dd dir="ltr">#'.(int)$owner['id'].'</dd></div>'
            .'</dl>'
            .'<a class="adm-btn adm-btn--outline adm-btn--sm adm-btn--block" href="'.h(adm_url('admin/users/'.(int)$owner['id'])).'">'.adm_icon('users',16).'<span>مشاهدهٔ پروفایل در مدیریت کاربران</span></a>';
    }
    adm_card_close();
}

// A message bubble. The text is escaped here; the student's own message is
// untrusted input and never becomes markup.
function admin_support_bubble(array $message): void {
    $support=(string)$message['sender_type']==='admin';
    $read=$message['read_at']!==null;
    echo '<li class="adm-msg '.($support?'adm-msg--support':'adm-msg--user').'">';
    echo '<div class="adm-msg__who"><span class="adm-msg__avatar" aria-hidden="true">'.h($support ? 'پ' : mb_substr((string)$message['sender_name'],0,1)).'</span>'
        .'<span class="adm-msg__name">'.h($support ? 'پشتیبانی Noventix' : (string)$message['sender_name']).'</span>'
        .'<time class="adm-msg__time" datetime="'.h(admin_user_date((string)$message['created_at'])).'">'.h(admin_user_date((string)$message['created_at'])).'</time></div>';
    echo '<div class="adm-msg__body">'.nl2br(h((string)$message['message'])).'</div>';
    echo '<div class="adm-msg__meta">'.($support
        ? '<span class="adm-msg__read'.($read?' is-read':'').'">'.($read?'خوانده شد':'خوانده نشده').'</span>'
        : '<span class="adm-msg__read is-read">پیام کاربر</span>').'</div>';
    echo '</li>';
}

function admin_support_reply_form(string $publicId,bool $closed): void {
    adm_card_open(['title'=>'پاسخ به کاربر','subtitle'=>'در همان مکالمه ثبت می‌شود و در پنل دانشجو دیده می‌شود','body_class'=>'adm-card__body']);
    if ($closed) {
        echo adm_empty_state('این تیکت بسته است','برای پاسخ، ابتدا وضعیت را از «تغییر وضعیت» به باز برگردانید.','lock');
        adm_card_close();
        return;
    }
    $form='<form id="adm-support-reply-form" class="adm-form" action="'.h(url('admin/support/'.$publicId.'/reply')).'" method="post">'
        .'<input type="hidden" name="csrf" value="'.h(admin_csrf_token()).'">'
        .'<input type="hidden" name="request_key" value="'.h(bin2hex(random_bytes(16))).'">'
        .adm_field([
            'name'=>'message','label'=>'متن پاسخ','type'=>'textarea','required'=>true,'rows'=>6,
            'placeholder'=>'پاسخ روشن و کوتاه بنویسید؛ کاربر همان را در پنل خود می‌بیند.',
            'help'=>'حداکثر '.fa(SUPPORT_MESSAGE_MAX).' نویسه.',
        ])
        .'<button class="adm-btn adm-btn--primary" type="submit">'.adm_icon('send',16).'<span>ارسال پاسخ</span></button>'
        .'</form>';
    echo $form;
    adm_card_close();
}

function admin_support_attachments_card(array $attachments): void {
    adm_card_open(['title'=>'پیوست‌ها','subtitle'=>'فایل‌های همین تیکت؛ دانلود فقط با مجوز مالک انجام می‌شود','body_class'=>'adm-card__body']);
    if (!$attachments) {
        echo adm_empty_state('پیوستی ندارد','برای این تیکت فایلی ثبت نشده است.','file');
        adm_card_close();
        return;
    }
    echo '<ul class="adm-attach">';
    foreach ($attachments as $attachment) {
        echo '<li><a href="'.h(adm_url('admin/support/attachment/'.(int)$attachment['id'])).'">'.adm_icon('download',16)
            .'<span>'.h((string)$attachment['name']).'</span><small>'.h(support_attachment_size_label((int)$attachment['size'])).'</small></a></li>';
    }
    echo '</ul>';
    adm_card_close();
}

function admin_support_status_dialog(string $publicId,array $ticket): void {
    $body='<form id="adm-support-status-form" class="adm-form" action="'.h(url('admin/support/'.$publicId.'/status')).'" method="post">'
        .'<input type="hidden" name="csrf" value="'.h(admin_csrf_token()).'">'
        .adm_select('status',(string)$ticket['status'],admin_support_status_options(),'وضعیت جدید')
        .adm_field([
            'name'=>'reason','label'=>'توضیح (اختیاری)','type'=>'textarea','rows'=>3,
            'placeholder'=>'مثلاً: اطلاعات تکمیلی از کاربر دریافت شد',
            'help'=>'این توضیح در گزارش داخلی پنل ثبت می‌شود.',
        ])
        .'</form>';
    echo adm_dialog([
        'id'=>'adm-support-status',
        'title'=>'تغییر وضعیت تیکت',
        'description'=>'وضعیت جدید در پنل دانشجو هم نمایش داده می‌شود و تغییر در گزارش پنل ثبت می‌شود.',
        'body'=>$body,
        'actions'=>'<button class="adm-btn adm-btn--ghost" type="button" data-adm-dialog-cancel>انصراف</button>'
            .'<button class="adm-btn adm-btn--primary" type="submit" form="adm-support-status-form">ثبت وضعیت</button>',
    ]);
}

function admin_support_notice(array $query): void {
    $done=(string)($query['done'] ?? '');
    if ($done==='') return;
    $messages=[
        'replied'=>['ok','پاسخ ارسال شد و در مکالمه ثبت شد.'],
        'duplicate'=>['ok','این پاسخ قبلاً ثبت شده بود؛ پیام تکراری ساخته نشد.'],
        'status'=>['ok','وضعیت تیکت به‌روز شد.'],
        'same'=>['warn','وضعیت تیکت تغییری نکرد.'],
        'invalid'=>['warn','متن پاسخ معتبر نبود؛ پیام ارسال نشد.'],
        'invalid_status'=>['warn','وضعیت انتخاب‌شده معتبر نبود.'],
        'transition'=>['warn','این تغییر وضعیت از وضعیت فعلی مجاز نیست.'],
        'closed'=>['warn','این تیکت بسته است؛ ابتدا آن را باز کنید.'],
        'key_conflict'=>['warn','این کلید درخواست به تیکت دیگری تعلق دارد؛ پاسخ جدیدی ثبت نشد.'],
    ];
    if (!isset($messages[$done])) return;
    [$tone,$text]=$messages[$done];
    // The outcome is an alert over the page, not a coloured strip inside it.
    adm_notice($text,$tone);
}

/* -------------------------------------------------------------------------
 * POST
 * ---------------------------------------------------------------------- */

function admin_support_handle_post(string $path): bool {
    if (!preg_match('~^admin/support/(NV-[A-F0-9]{12})/(reply|status)$~D',$path,$matches)) return false;
    $owner=admin_current();
    if ($owner===null) admin_require();
    if (!admin_csrf_valid()) admin_csrf_refuse();
    $publicId=$matches[1];

    if ($matches[2]==='reply') {
        $result=admin_support_reply($owner,$publicId,(string)($_POST['message'] ?? ''),(string)($_POST['request_key'] ?? ''));
        if (!$result['ok']) {
            if ($result['code']==='not_found') { admin_page_not_found($owner,'admin/support/'.$publicId); exit; }
            $code=match ($result['code']) {
                'closed'=>'closed',
                'duplicate_request'=>'key_conflict',
                default=>'invalid',
            };
            admin_redirect('admin/support/'.$publicId.'?done='.$code);
        }
        admin_redirect('admin/support/'.$publicId.'?done='.($result['deduplicated'] ? 'duplicate' : 'replied'));
    }

    $result=admin_support_set_status($owner,$publicId,(string)($_POST['status'] ?? ''),(string)($_POST['reason'] ?? ''));
    if (!$result['ok']) {
        if ($result['code']==='not_found') { admin_page_not_found($owner,'admin/support/'.$publicId); exit; }
        $code=in_array($result['code'],['invalid_status'],true) ? 'invalid_status' : 'transition';
        admin_redirect('admin/support/'.$publicId.'?done='.$code);
    }
    admin_redirect('admin/support/'.$publicId.'?done='.($result['changed'] ? 'status' : 'same'));
}
