<?php
declare(strict_types=1);

/*
 * The messages viewer: every direct message between two learners, read-only.
 *
 * The owner opens it to see what members write to each other. Nothing here
 * sends, edits, deletes or marks a message; the only action is the existing
 * suspension, offered on the sender of a message so an abusive account can be
 * stopped from the same screen.
 */

function admin_page_messages(array $owner,array $query): void {
    $filters=admin_messages_filters($query);
    admin_panel_head('admin/messages',$owner,'مشاهدهٔ پیام‌های بین کاربران و بررسی پیام‌های نامناسب.');

    try {
        $counts=admin_messages_counts();
        $list=admin_messages_list($filters);
    } catch (Throwable $e) {
        error_log('Admin messages list failed: '.get_class($e));
        echo adm_error_state('پیام‌ها بارگذاری نشد','پیام‌های کاربران در این لحظه خوانده نشد. چند لحظه بعد دوباره تلاش کنید.',adm_url('admin/messages'));
        admin_panel_foot();
        return;
    }

    echo '<section class="adm-welcome adm-welcome--compact">';
    echo '<div class="adm-welcome__text"><p class="adm-welcome__date">'.h(admin_datetime_fa(time())).'</p>'
        .'<h2 class="adm-welcome__title">پیام‌های کاربران</h2>'
        .'<p class="adm-welcome__lead">همهٔ پیام‌های مستقیم بین اعضا، همان‌طور که در پنل خودشان ثبت شده است. این صفحه فقط می‌خواند؛ برای توقف یک حساب از همان ردیف پیام، دکمهٔ «تعلیق» را بزنید.</p></div>';
    echo '</section>';

    admin_messages_metrics($counts);

    if ($filters['error']!==null) {
        echo '<div class="adm-alert" role="alert">'.adm_icon('alert',18).'<span>'.h((string)$filters['error']).'</span></div>';
    }

    $rows=[];
    $senders=[];
    foreach ($list['rows'] as $message) {
        $senderId=(int)$message['sender_id'];
        $recipientId=(int)$message['recipient_id'];
        $senderName=admin_user_display_name((string)$message['sender_name'],(string)$message['sender_phone']);
        $recipientName=admin_user_display_name((string)$message['recipient_name'],(string)$message['recipient_phone']);
        $body=trim((string)$message['body']);
        $excerpt=mb_strlen($body)>150 ? mb_substr($body,0,150).'…' : $body;
        $rows[]=[
            'sender'=>'<div class="adm-user-cell"><span class="adm-user-cell__avatar" aria-hidden="true">'.h(admin_user_initial((string)$message['sender_name'],(string)$message['sender_phone'])).'</span>'
                .'<span class="adm-user-cell__text"><a class="adm-user-cell__name" href="'.h(adm_url('admin/users/'.$senderId)).'">'.h($senderName).'</a>'
                .'<span class="adm-user-cell__meta" dir="ltr">'.h((string)$message['sender_phone']).'</span></span></div>',
            'recipient'=>'<span class="adm-table__strong">'.h($recipientName).'</span>'
                .'<span class="adm-table__code" dir="ltr">'.h((string)$message['recipient_phone']).'</span>',
            'body'=>'<span class="adm-msg-excerpt">'.h($excerpt).'</span>',
            'created'=>'<span class="adm-table__muted">'.h(admin_user_date((string)$message['created_at'])).'</span>',
            'state'=>$message['read_at']===null ? adm_status('خوانده‌نشده','warn') : adm_status('خوانده‌شده','ok'),
            'actions'=>'<div class="adm-row-actions">'
                .adm_btn('مشاهدهٔ گفت‌وگو',['variant'=>'outline','size'=>'sm','href'=>adm_url('admin/messages/'.$senderId.'/'.$recipientId),'icon'=>'mail'])
                .((string)$message['sender_role']==='student' && (string)$message['sender_status']==='active'
                    ? adm_btn('تعلیق فرستنده',['variant'=>'danger','size'=>'sm','type'=>'button','icon'=>'lock','attrs'=>['data-adm-dialog-open'=>'adm-msg-suspend-'.$senderId]])
                    : '')
                .'</div>',
        ];
        if ((string)$message['sender_role']==='student' && (string)$message['sender_status']==='active') {
            $senders[$senderId]=[
                'id'=>$senderId,
                'name'=>(string)$message['sender_name'],
                'phone'=>(string)$message['sender_phone'],
                'role'=>'student',
                'status'=>'active',
            ];
        }
    }

    $keep=admin_messages_query_state($filters);
    echo admin_messages_filters_bar($filters);

    echo '<div data-adm-live-results aria-live="polite" aria-busy="false">';
    adm_card_open([
        'title'=>'همهٔ پیام‌ها',
        'subtitle'=>'نمایش '.fa(count($list['rows'])).' پیام از '.fa($list['total']).' نتیجهٔ فیلترشده',
        'actions'=>'<span class="adm-card__count">'.fa($counts['total']).' پیام</span>'
            .adm_csv_button(adm_url('admin/export',['what'=>'messages']+$keep)),
        'body_class'=>'adm-card__body adm-card__body--flush',
    ]);
    echo adm_table([
        'columns'=>[
            'sender'=>['label'=>'فرستنده'],
            'recipient'=>['label'=>'گیرنده'],
            'body'=>['label'=>'متن پیام'],
            'created'=>['label'=>'زمان ارسال'],
            'state'=>['label'=>'وضعیت خواندن'],
            'actions'=>['label'=>'اقدام'],
        ],
        'rows'=>$rows,
        'empty'=>['title'=>'پیامی با این فیلترها نیست','message'=>'عبارت جست‌وجو یا بازهٔ تاریخ را تغییر دهید.','icon'=>'mail'],
        'pagination'=>$list['pages']>1 ? adm_pagination($list['page'],$list['pages'],'admin/messages',$keep) : '',
    ]);
    adm_card_close();

    // The dialogs travel with the rows: a live filter replaces this whole
    // block, so the button in a new row always finds its own dialog.
    foreach ($senders as $senderId=>$user) {
        admin_user_suspend_dialog($user,$owner,'adm-msg-suspend-'.$senderId,'adm-msg-suspend-form-'.$senderId);
    }
    echo '</div>';

    admin_panel_foot();
}

function admin_messages_metrics(array $counts): void {
    $cards=[
        'total'=>['label'=>'کل پیام‌ها','value'=>$counts['total'],'format'=>'number','available'=>true,'hint'=>'همهٔ پیام‌های مستقیم ثبت‌شده','icon'=>'mail','tone'=>'brand'],
        'unread'=>['label'=>'خوانده‌نشده','value'=>$counts['unread'],'format'=>'number','available'=>true,'hint'=>'پیام‌هایی که گیرنده هنوز باز نکرده','icon'=>'inbox','tone'=>'err'],
        'threads'=>['label'=>'گفت‌وگوها','value'=>$counts['threads'],'format'=>'number','available'=>true,'hint'=>'تعداد جفت‌های کاربری که با هم پیام دارند','icon'=>'users','tone'=>'slate'],
    ];
    echo '<div class="adm-metrics adm-metrics--three" data-adm-metrics>';
    foreach ($cards as $key=>$card) echo adm_metric_card((string)$key,$card);
    echo '</div>';
}

function admin_messages_filters_bar(array $filters): string {
    $fields=adm_search_input('q',$filters['q'],'متن پیام، نام یا موبایل فرستنده و گیرنده')
        .adm_select('state',$filters['state'],[''=>'همهٔ پیام‌ها','unread'=>'خوانده‌نشده','read'=>'خوانده‌شده'],'وضعیت خواندن')
        .adm_date_range('from','to',
            $filters['from']!==null ? admin_local_day($filters['from']) : '',
            $filters['to']!==null ? admin_local_day(gmdate('Y-m-d H:i:s',strtotime($filters['to'].' UTC')-86400)) : '');
    if ($filters['user']>0) {
        $user=admin_message_user($filters['user']);
        if ($user!==null) {
            $fields.='<span class="adm-chip">'.adm_icon('user',16).h(admin_user_display_name((string)$user['name'],(string)$user['phone']))
                .'<a class="adm-chip__x" href="'.h(adm_url('admin/messages',array_diff_key(admin_messages_query_state($filters),['user'=>1]))).'" aria-label="حذف فیلتر کاربر">'.adm_icon('close',14).'</a></span>';
        }
    }
    return adm_filter_toolbar([
        'action'=>url('admin/messages'),
        'fields'=>$fields,
        'reset_url'=>url('admin/messages'),
        'live'=>true,
        'live_target'=>'[data-adm-live-results]',
    ]);
}

/* -------------------------------------------------------------------------
 * One conversation
 * ---------------------------------------------------------------------- */

function admin_page_message_thread(array $owner,int $firstId,int $secondId,array $query): void {
    $first=admin_message_user($firstId);
    $second=admin_message_user($secondId);
    if ($first===null || $second===null || $firstId===$secondId) {
        admin_page_not_found($owner,'admin/messages');
        return;
    }
    try {
        $thread=admin_messages_thread($firstId,$secondId);
    } catch (Throwable $e) {
        error_log('Admin message thread failed: '.get_class($e));
        admin_panel_head('admin/messages',$owner,'گفت‌وگوی دو کاربر.');
        echo adm_error_state('گفت‌وگو بارگذاری نشد','این گفت‌وگو در این لحظه خوانده نشد. چند لحظه بعد دوباره تلاش کنید.',adm_url('admin/messages'));
        admin_panel_foot();
        return;
    }

    $firstName=admin_user_display_name((string)$first['name'],(string)$first['phone']);
    $secondName=admin_user_display_name((string)$second['name'],(string)$second['phone']);
    admin_panel_head('admin/messages',$owner,'گفت‌وگوی '.$firstName.' و '.$secondName.'.',null,[
        ['label'=>'پیام‌های کاربران','path'=>'admin/messages'],
        ['label'=>$firstName.' و '.$secondName,'path'=>null],
    ]);

    echo '<section class="adm-user-hero"><div class="adm-user-hero__identity">'
        .'<div><h2 class="adm-user-hero__name">گفت‌وگوی '.h($firstName).' و '.h($secondName).'</h2>'
        .'<p class="adm-user-hero__meta"><span dir="ltr">#'.(int)$first['id'].'</span><span class="adm-dot" aria-hidden="true"></span><span dir="ltr">#'.(int)$second['id'].'</span>'
        .'<span class="adm-dot" aria-hidden="true"></span>'.fa(count($thread['rows'])).' پیام</p>'
        .'<p class="adm-user-hero__badges">'.adm_status(admin_messages_role_label((string)$first['role']),'neutral')
        .adm_status(admin_messages_status_label((string)$first['status']),admin_messages_status_tone((string)$first['status'])).'</p></div></div>'
        .'<div class="adm-user-hero__actions"><a class="adm-btn adm-btn--ghost adm-btn--sm" href="'.h(adm_url('admin/messages')).'">'.adm_icon('chevron-right',16).'<span>بازگشت به فهرست</span></a></div></section>';

    echo '<div class="adm-thread-layout">';
    echo '<section class="adm-conv" aria-label="متن گفت‌وگو">';
    echo '<header class="adm-conv__head"><h2>پیام‌ها</h2><span class="adm-card__count">'.fa(count($thread['rows'])).' پیام</span></header>';
    if ($thread['truncated']) {
        echo '<p class="adm-thread-note">'.adm_icon('alert',16).' فقط '.fa(ADMIN_MESSAGES_THREAD_LIMIT).' پیام آخر این گفت‌وگو نمایش داده می‌شود.</p>';
    }
    if (!$thread['rows']) {
        echo adm_empty_state('پیامی در این گفت‌وگو نیست','بین این دو کاربر پیامی ثبت نشده است.','mail');
    } else {
        echo '<ol class="adm-conv__list">';
        foreach ($thread['rows'] as $message) admin_messages_bubble($message,$firstId,$first,$second);
        echo '</ol>';
    }
    echo '</section>';

    echo '<aside class="adm-conv__side">';
    admin_message_participant_card($first,$owner);
    admin_message_participant_card($second,$owner);
    echo '</aside>';
    echo '</div>';

    admin_user_suspend_dialog($first,$owner,'adm-msg-suspend-'.$firstId,'adm-msg-suspend-form-'.$firstId);
    admin_user_suspend_dialog($second,$owner,'adm-msg-suspend-'.$secondId,'adm-msg-suspend-form-'.$secondId);
    admin_user_reactivate_dialog($first,$owner,'adm-msg-reactivate-'.$firstId);
    admin_user_reactivate_dialog($second,$owner,'adm-msg-reactivate-'.$secondId);

    admin_panel_foot();
}

// One bubble. The text is escaped; it is a learner's input and never markup.
// The first participant's messages sit on one side and the second's on the
// other, so a reader can follow the exchange without reading every name.
function admin_messages_bubble(array $message,int $firstId,array $first,array $second): void {
    $fromFirst=(int)$message['sender_id']===$firstId;
    $sender=$fromFirst ? $first : $second;
    $name=admin_user_display_name((string)$sender['name'],(string)$sender['phone']);
    echo '<li class="adm-msg '.($fromFirst?'adm-msg--user':'adm-msg--right').'">';
    echo '<div class="adm-msg__who"><span class="adm-msg__avatar" aria-hidden="true">'.h(admin_user_initial((string)$sender['name'],(string)$sender['phone'])).'</span>'
        .'<span class="adm-msg__name">'.h($name).'</span>'
        .'<time class="adm-msg__time" datetime="'.h((string)$message['created_at']).'">'.h(admin_user_date((string)$message['created_at'])).'</time></div>';
    echo '<div class="adm-msg__body">'.nl2br(h((string)$message['body'])).'</div>';
    echo '<div class="adm-msg__meta">'.($message['read_at']===null
        ? '<span class="adm-msg__read">خوانده نشده</span>'
        : '<span class="adm-msg__read is-read">خوانده شده</span>').'</div>';
    echo '</li>';
}

function admin_message_participant_card(array $user,array $owner): void {
    $name=admin_user_display_name((string)$user['name'],(string)$user['phone']);
    adm_card_open(['title'=>'یکی از طرف‌های گفت‌وگو','subtitle'=>'هویت و وضعیت همین حساب','body_class'=>'adm-card__body']);
    echo '<div class="adm-thread-person">'
        .'<span class="adm-thread-person__avatar" aria-hidden="true">'.h(admin_user_initial((string)$user['name'],(string)$user['phone'])).'</span>'
        .'<div class="adm-thread-person__text"><span class="adm-thread-person__name">'.h($name).'</span>'
        .'<span class="adm-thread-person__meta" dir="ltr">'.h((string)$user['phone']).' · #'.(int)$user['id'].'</span></div></div>';
    echo '<div class="adm-thread-person__badges">'
        .adm_status(admin_messages_role_label((string)$user['role']),'neutral')
        .adm_status(admin_messages_status_label((string)$user['status']),admin_messages_status_tone((string)$user['status']))
        .'</div>';
    echo '<div class="adm-thread-person__actions">'
        .adm_btn('پروفایل کاربر',['variant'=>'outline','size'=>'sm','href'=>adm_url('admin/users/'.(int)$user['id']),'icon'=>'users']);
    if ((string)$user['role']==='student' && (string)$user['status']==='active') {
        echo adm_btn('تعلیق حساب',['variant'=>'danger','size'=>'sm','type'=>'button','icon'=>'lock','attrs'=>['data-adm-dialog-open'=>'adm-msg-suspend-'.(int)$user['id']]]);
    } elseif ((string)$user['role']==='student' && (string)$user['status']==='suspended') {
        echo adm_btn('فعال‌سازی مجدد',['variant'=>'primary','size'=>'sm','type'=>'button','icon'=>'refresh','attrs'=>['data-adm-dialog-open'=>'adm-msg-reactivate-'.(int)$user['id']]]);
    }
    echo '</div>';
    adm_card_close();
}

function admin_messages_role_label(string $role): string {
    return $role==='admin' ? 'مدیر' : ($role==='student' ? 'دانشجو' : 'کاربر');
}

function admin_messages_status_label(string $status): string {
    return $status==='suspended' ? 'تعلیق‌شده' : 'فعال';
}

function admin_messages_status_tone(string $status): string {
    return $status==='suspended' ? 'err' : 'ok';
}
