<?php
declare(strict_types=1);

// This module reports a failed list through the shared logger. It is also
// loaded on its own by its test, so it loads the logger itself rather than
// assuming the bootstrap already did.
require_once __DIR__.'/logger.php';

// Student Support Center: the list, the new-ticket form and the conversation.
//
// The pages are server-rendered from the same services the JSON API exposes, so
// a signed-out or scriptless reader still sees real data, and support.js only
// removes reloads: sending a message, creating a ticket and receiving an answer
// happen without leaving the page, but every one of them goes through the same
// validated endpoints.

function support_url(string $publicId=''): string {
    return $publicId==='' ? url('dashboard/support') : url('dashboard/support/t/'.$publicId);
}

// Persian date and time in one line. The server stores UTC, so the label is
// generated from the same value the API returns instead of the browser clock.
function support_datetime(?string $utc): string {
    if ($utc===null || $utc==='') return '—';
    $ts=strtotime($utc.' UTC');
    if ($ts===false) return '—';
    return jdate($utc).' · '.fa(str_pad((string)date('H:i',$ts),5,'0',STR_PAD_LEFT));
}

function support_iso(?string $utc): string {
    if ($utc===null || $utc==='') return '';
    $ts=strtotime($utc.' UTC');
    return $ts===false ? '' : gmdate('c',$ts);
}

// A status badge carries a glyph and the label the backend sent, never colour
// alone: the same information survives a monochrome screen and screen readers.
function support_status_badge(string $status,string $label,string $extra=''): string {
    // A dot plus the backend's label. The dot only repeats what the text says,
    // so the badge survives colour blindness, greyscale and a screen reader,
    // and the page's script can refresh it by class and text alone.
    return '<span class="sup-badge is-'.h($status).$extra.'" data-sup-status="'.h($status).'"><span class="sup-badge__dot" aria-hidden="true"></span><span data-sup-status-label>'.h($label).'</span></span>';
}

function support_category_chip(string $code,string $label): string {
    return '<span class="sup-chip" data-sup-category="'.h($code).'">'.h($label).'</span>';
}

function support_filter_url(array $state,array $changes=[]): string {
    $next=array_merge($state,$changes);
    $query=[];
    if (($next['status'] ?? '')!=='') $query['status']=(string)$next['status'];
    if (($next['sort'] ?? '')!=='' && $next['sort']!=='activity') $query['sort']=(string)$next['sort'];
    if ((int)($next['page'] ?? 1)>1) $query['page']=(int)$next['page'];
    return url('dashboard/support'.($query ? '?'.http_build_query($query) : ''));
}

function support_ticket_row_meta(array $ticket): string {
    $unread=(int)($ticket['unread_count'] ?? 0);
    $badge=$unread>0 ? '<span class="sup-unread" data-sup-unread aria-label="'.fa($unread).' پیام خوانده‌نشده"><span aria-hidden="true">•</span>'.fa($unread).'</span>' : '';
    return support_status_badge((string)$ticket['status'],(string)$ticket['status_label']).$badge;
}

/* --------------------------------------------------------------------------
   The list
   -------------------------------------------------------------------------- */
function support_center_page(array $u): void {
    $status=(string)($_GET['status'] ?? '');
    if (!support_status_valid($status)) $status='';
    $sort=(string)($_GET['sort'] ?? 'activity');
    if (!in_array($sort,['activity','created','status'],true)) $sort='activity';
    $page=support_page_int($_GET['page'] ?? null,1,1,100000);
    $state=['status'=>$status,'sort'=>$sort,'page'=>$page];

    $counts=null; $list=null; $failed=false;
    try {
        $counts=ticket_counts((int)$u['id']);
        $list=ticket_list($u,['status'=>$status,'sort'=>$sort],$page,SUPPORT_PAGE_DEFAULT);
    } catch (Throwable $e) {
        $failed=true;
        app_error_log('Support list failed',$e);
    }

    echo '<main class="panel-content nv-sup" data-sup-root>';
    echo '<header class="sup-hero">';
    echo '<div class="sup-hero__copy"><span class="sup-eyebrow">'.panel_icon('lifebuoy',16).'پشتیبانی حساب</span><h1>مرکز پشتیبانی</h1><p>درخواست‌های پشتیبانی خود را ثبت و پیگیری کنید.</p></div>';
    echo '<div class="sup-hero__side">';
    echo '<div class="sup-total" data-sup-total><span>'.fa($counts===null ? '—' : $counts['total']).'</span><small>تیکت ثبت‌شده</small></div>';
    echo '<a class="btn btn-primary sup-new-btn" href="'.h(url('dashboard/support/new')).'">'.panel_icon('plus',18).'<span>تیکت جدید</span></a>';
    echo '</div></header>';

    if ($failed) {
        echo '<section class="sup-state is-error" role="alert"><span class="sup-state__icon">'.panel_icon('alert',22).'</span><h2>فهرست تیکت‌ها دریافت نشد</h2><p>ارتباط با سرور برقرار نشد. محتوای صفحه دست‌نخورده باقی مانده است؛ می‌توانید دوباره تلاش کنید.</p><a class="btn btn-outline" href="'.h(support_filter_url($state)).'">'.panel_icon('refresh',16).'<span>تلاش دوباره</span></a></section></main>';
        return;
    }

    if ($counts['total']===0 && $status==='') {
        echo '<section class="sup-empty" aria-labelledby="sup-empty-title">';
        echo '<span class="sup-empty__art" aria-hidden="true">'.panel_icon('inbox',40).'</span>';
        echo '<h2 id="sup-empty-title">هنوز تیکتی ثبت نکرده‌اید</h2>';
        echo '<p>اگر به راهنمایی یا پشتیبانی نیاز دارید، می‌توانید اولین درخواست خود را ثبت کنید.</p>';
        echo '<a class="btn btn-primary" href="'.h(url('dashboard/support/new')).'">ثبت اولین تیکت</a>';
        echo '</section></main>';
        return;
    }

    // Filters and ordering are ordinary GET controls: the server answers a
    // filtered page, so the section works without a script and the URL can be
    // bookmarked or shared.
    echo '<form class="sup-toolbar" method="get" action="'.h(url('dashboard/support')).'" data-sup-filters>';
    echo '<div class="sup-toolbar__group"><label class="sup-field sup-field--inline"><span>وضعیت</span><select name="status" class="nv-select" data-sup-autosubmit>';
    echo '<option value="">همهٔ وضعیت‌ها</option>';
    foreach (SUPPORT_TICKET_STATUSES as $code) echo '<option value="'.h($code).'"'.($status===$code?' selected':'').'>'.h(support_status_label($code,true)).'</option>';
    echo '</select></label>';
    echo '<label class="sup-field sup-field--inline"><span>مرتب‌سازی</span><select name="sort" class="nv-select" data-sup-autosubmit>';
    foreach (['activity'=>'آخرین فعالیت','created'=>'تاریخ ثبت','status'=>'وضعیت'] as $code=>$label) echo '<option value="'.h($code).'"'.($sort===$code?' selected':'').'>'.h($label).'</option>';
    echo '</select></label></div>';
    echo '<div class="sup-toolbar__meta"><span>'.fa($list['total']).' نتیجه</span>';
    if ($status!=='' || $sort!=='activity') echo '<a class="sup-reset" href="'.h(url('dashboard/support')).'">بازنشانی</a>';
    echo '<noscript><button class="btn btn-small btn-outline" type="submit">اعمال</button></noscript>';
    echo '</div></form>';

    if (!$list['items']) {
        echo '<section class="sup-state is-empty"><span class="sup-state__icon">'.panel_icon('search',22).'</span><h2>تیکتی با این وضعیت نیست</h2><p>فیلتر را تغییر دهید یا همهٔ تیکت‌ها را ببینید.</p><a class="btn btn-outline" href="'.h(url('dashboard/support')).'">دیدن همهٔ تیکت‌ها</a></section></main>';
        return;
    }

    // Desktop: a real table. Small screens: the same rows as cards, because a
    // six-column table on a phone is unreadable no matter how it is styled.
    echo '<section class="sup-list" aria-label="تیکت‌های پشتیبانی">';
    echo '<div class="sup-table"><table><caption class="sup-table__caption">فهرست تیکت‌های پشتیبانی شما</caption><thead><tr><th scope="col">شناسه</th><th scope="col">عنوان</th><th scope="col">موضوع</th><th scope="col">تاریخ ثبت</th><th scope="col">آخرین بروزرسانی</th><th scope="col">وضعیت</th><th scope="col"><span class="sup-th-action">عملیات</span></th></tr></thead><tbody>';
    foreach ($list['items'] as $ticket) {
        $href=support_url((string)$ticket['public_id']);
        echo '<tr class="sup-row" data-href="'.h($href).'">';
        echo '<td dir="ltr"><bdi class="sup-id">'.h($ticket['public_id']).'</bdi></td>';
        echo '<td><a class="sup-title" href="'.h($href).'">'.h($ticket['subject']).'</a></td>';
        echo '<td>'.support_category_chip((string)$ticket['category'],(string)$ticket['category_label']).'</td>';
        echo '<td><time datetime="'.h(support_iso((string)$ticket['created_at'])).'">'.h(support_datetime((string)$ticket['created_at'])).'</time></td>';
        echo '<td><time datetime="'.h(support_iso((string)$ticket['last_message_at'])).'">'.h(support_datetime((string)$ticket['last_message_at'])).'</time></td>';
        echo '<td>'.support_ticket_row_meta($ticket).'</td>';
        echo '<td><a class="sup-open" href="'.h($href).'" aria-label="مشاهدهٔ تیکت '.h($ticket['subject']).'">مشاهده'.panel_icon('chevron',14).'</a></td>';
        echo '</tr>';
    }
    echo '</tbody></table></div>';

    echo '<ul class="sup-cards">';
    foreach ($list['items'] as $ticket) {
        $href=support_url((string)$ticket['public_id']);
        echo '<li class="sup-card"><a class="sup-card__link" href="'.h($href).'" aria-label="مشاهدهٔ تیکت '.h($ticket['subject']).'">';
        echo '<div class="sup-card__top"><bdi class="sup-id" dir="ltr">'.h($ticket['public_id']).'</bdi>'.support_ticket_row_meta($ticket).'</div>';
        echo '<h3 class="sup-card__title">'.h($ticket['subject']).'</h3>';
        echo '<div class="sup-card__meta">'.support_category_chip((string)$ticket['category'],(string)$ticket['category_label']).
            '<span class="sup-card__time">'.panel_icon('clock',13).'آخرین فعالیت '.h(support_datetime((string)$ticket['last_message_at'])).'</span></div>';
        echo '</a></li>';
    }
    echo '</ul>';
    echo '</section>';

    if ($list['pages']>1) {
        echo '<nav class="sup-pager" aria-label="صفحه‌بندی تیکت‌ها">';
        if ($page>1) echo '<a rel="prev" href="'.h(support_filter_url($state,['page'=>$page-1])).'">'.panel_icon('chevron',15).'قبلی</a>';
        else echo '<span class="is-disabled">قبلی</span>';
        echo '<span>صفحهٔ '.fa($page).' از '.fa($list['pages']).'</span>';
        if ($page<$list['pages']) echo '<a rel="next" href="'.h(support_filter_url($state,['page'=>$page+1])).'">بعدی'.panel_icon('chevron',15).'</a>';
        else echo '<span class="is-disabled">بعدی</span>';
        echo '</nav>';
    }
    echo '</main>';
}

/* --------------------------------------------------------------------------
   New ticket
   -------------------------------------------------------------------------- */
function support_new_page(array $u): void {
    $defaults=['subject'=>'','message'=>'','category'=>'account','priority'=>'normal'];
    // A validation refusal keeps what the reader wrote; it is a redirect, so the
    // text travels back through the session rather than the URL.
    $draft=$_SESSION['support_draft'] ?? null;
    unset($_SESSION['support_draft']);
    if (is_array($draft)) $defaults=array_merge($defaults,$draft);
    $requestKey=bin2hex(random_bytes(12));

    echo '<main class="panel-content nv-sup sup-new" data-sup-new>';
    echo '<nav class="sup-crumb" aria-label="مسیر صفحه"><a href="'.h(url('dashboard/support')).'">'.panel_icon('chevron',15).'مرکز پشتیبانی</a><span aria-current="page">تیکت جدید</span></nav>';
    echo '<header class="sup-hero sup-hero--compact"><div class="sup-hero__copy"><span class="sup-eyebrow">تیکت جدید</span><h1>ثبت درخواست پشتیبانی</h1><p>هرچه دقیق‌تر بنویسید، پاسخ سریع‌تر و دقیق‌تر می‌رسد.</p></div></header>';

    echo '<div class="sup-new__layout">';
    echo '<form class="sup-form" method="post" action="'.h(url('tickets/create')).'" data-sup-ticket-form novalidate enctype="multipart/form-data">';
    echo '<input type="hidden" name="csrf" value="'.h(csrf()).'">';
    echo '<input type="hidden" name="request_key" value="'.h($requestKey).'">';

    echo '<div class="sup-field">';
    echo '<label for="sup-subject">عنوان درخواست</label>';
    echo '<input id="sup-subject" name="subject" class="sup-input" type="text" required minlength="'.SUPPORT_SUBJECT_MIN.'" maxlength="'.SUPPORT_SUBJECT_MAX.'" placeholder="موضوع درخواست خود را بنویسید" value="'.h((string)$defaults['subject']).'" autocomplete="off" aria-describedby="sup-subject-error">';
    echo '<div class="sup-field__foot"><small class="sup-count" data-sup-count-for="sup-subject"></small></div>';
    echo '<p class="sup-error" id="sup-subject-error" data-sup-error="subject" hidden></p>';
    echo '</div>';

    echo '<div class="sup-field-grid">';
    echo '<div class="sup-field"><label for="sup-category">دستهٔ درخواست</label><select id="sup-category" name="category" class="nv-select" required aria-describedby="sup-category-error">';
    foreach (SUPPORT_CATEGORIES as $code=>$label) echo '<option value="'.h($code).'"'.($defaults['category']===$code?' selected':'').'>'.h($label).'</option>';
    echo '</select><p class="sup-error" id="sup-category-error" data-sup-error="category" hidden></p></div>';
    echo '<div class="sup-field"><label for="sup-priority">اولویت</label><select id="sup-priority" name="priority" class="nv-select">';
    foreach (SUPPORT_PRIORITIES as $code=>$label) echo '<option value="'.h($code).'"'.($defaults['priority']===$code?' selected':'').'>'.h($label).'</option>';
    echo '</select></div>';
    echo '</div>';

    echo '<div class="sup-field">';
    echo '<label for="sup-message">شرح درخواست</label>';
    echo '<textarea id="sup-message" name="message" class="sup-textarea" required minlength="'.SUPPORT_OPENING_MESSAGE_MIN.'" maxlength="'.SUPPORT_MESSAGE_MAX.'" rows="8" placeholder="مشکل یا سؤال خود را با جزئیات توضیح دهید..." aria-describedby="sup-message-error">'.h((string)$defaults['message']).'</textarea>';
    echo '<div class="sup-field__foot"><small class="sup-hint">حداقل '.SUPPORT_OPENING_MESSAGE_MIN.' نویسه. اگر پیام خطا دیدید، متن آن را هم بنویسید.</small><small class="sup-count" data-sup-count-for="sup-message"></small></div>';
    echo '<p class="sup-error" id="sup-message-error" data-sup-error="message" hidden></p>';
    echo '</div>';

    // The file picker sits at the right of the action row, beside «ثبت تیکت»;
    // the chosen names appear underneath, each with a remove button.
    echo '<div class="sup-files" data-sup-files>';
    echo '<div class="sup-form__foot sup-form__foot--split">';
    echo '<label class="sup-files__pick btn btn-outline" for="sup-files-input">'.panel_icon('file',17).'<span>انتخاب فایل</span></label>';
    echo '<button class="btn btn-primary sup-submit" type="submit" data-sup-submit>'.panel_icon('send',17).'<span data-sup-submit-label>ثبت تیکت</span></button>';
    echo '</div>';
    echo '<input id="sup-files-input" class="nv-sr-only" type="file" name="files[]" multiple accept=".jpg,.jpeg,.png,.webp,.gif,.pdf,.txt,.zip" data-sup-file-input>';
    echo '<p class="sup-files__hint">حداکثر '.fa(SUPPORT_ATTACHMENT_MAX).' فایل؛ هر فایل تا ۵ مگابایت (تصویر، PDF، متن یا فایل فشرده).</p>';
    echo '<ul class="sup-files__list" data-sup-file-list></ul>';
    echo '<p class="sup-error" data-sup-error="files" hidden></p>';
    echo '</div>';

    echo '<p class="sup-form__status" data-sup-form-status role="status" aria-live="polite" hidden></p>';
    echo '</form>';

    // The rules beside the form: what support covers, what helps a request get
    // answered, and what must never be sent.
    echo '<aside class="sup-guidelines" aria-label="قوانین پشتیبانی">';
    echo '<h2>پیش از ثبت درخواست بخوانید</h2>';
    echo '<ul>';
    echo '<li><strong>دقیق بنویسید.</strong> نام درس یا پروژه، زمان بروز مشکل و متن کامل پیام خطا را ذکر کنید.</li>';
    echo '<li><strong>یک موضوع، یک تیکت.</strong> برای هر مشکل جداگانه درخواست تازه ثبت کنید تا پیگیری‌اش روشن بماند.</li>';
    echo '<li><strong>اطلاعات حساس نفرستید.</strong> رمز عبور، کد تأیید پیامک، شمارهٔ کارت و کلیدهای دسترسی را هرگز در پیام یا پیوست نگذارید.</li>';
    echo '<li><strong>سؤال آموزشی را از انجمن بپرسید.</strong> پشتیبانی برای مشکل حساب، پرداخت و سرویس است؛ پرسش‌های درس و پروژه در انجمن سریع‌تر پاسخ می‌گیرند.</li>';
    echo '<li><strong>پیوست مفید است.</strong> تصویر خطا یا فایل متنی کوتاه، تشخیص را سریع‌تر می‌کند؛ فقط فایل‌هایی را بفرستید که محرمانه نیستند.</li>';
    echo '<li><strong>زمان پاسخ‌گویی.</strong> پاسخ‌ها به ترتیب اولویت بررسی می‌شوند؛ پس از ثبت، می‌توانید در همان صفحه مکالمه را ادامه دهید.</li>';
    echo '</ul></aside>';
    echo '</div></main>';
}

/* --------------------------------------------------------------------------
   Conversation
   -------------------------------------------------------------------------- */
function support_message_bubble(array $message,int $userId): void {
    $mine=(string)$message['sender_type']==='student';
    $unread=$mine ? false : $message['read_at']===null;
    // A tick says what the two texts used to: one grey tick is still unseen,
    // two blue ticks have been read. Only the sender's own messages carry it.
    $ticks=$mine ? '<span class="sup-msg__ticks'.($message['read_at']!==null?' is-read':'').'" aria-label="'.($message['read_at']!==null?'خوانده شده':'خوانده نشده').'" title="'.($message['read_at']!==null?'خوانده شده':'خوانده نشده').'">'.panel_icon('tick',15).($message['read_at']!==null?panel_icon('tick',15):'').'</span>' : '';
    echo '<li class="sup-msg '.($mine?'is-mine':'is-support').($unread?' is-unread':'').'" data-msg-id="'.(int)$message['id'].'" data-sender="'.h((string)$message['sender_type']).'">';
    echo '<div class="sup-msg__who"><span>'.($mine ? 'شما' : 'پشتیبانی Noventix').'</span></div>';
    echo '<div class="sup-msg__bubble"><p>'.nl2br(h((string)$message['message'])).'</p></div>';
    echo '<div class="sup-msg__meta"><time datetime="'.h(support_iso((string)$message['created_at'])).'">'.h(support_datetime((string)$message['created_at'])).'</time>'.$ticks;
    if (!$mine && $unread) echo '<span class="sup-msg__read is-new">تازه</span>';
    echo '</div></li>';
}

function support_conversation_page(array $u,string $publicId): bool {
    try {
        $ticket=ticket_get($u,$publicId);
        $thread=ticket_message_list($u,$publicId,null,50);
        $attachments=ticket_attachment_list($u,$publicId);
    } catch (TicketError $e) {
        http_response_code($e->status===404 ? 404 : 503);
        echo '<main class="panel-content nv-sup"><section class="sup-state is-error" role="alert"><span class="sup-state__icon">'.panel_icon($e->status===404?'search':'alert',22).'</span><h2>'.h($e->status===404 ? 'این تیکت پیدا نشد' : 'مکالمه دریافت نشد').'</h2><p>'.h($e->status===404 ? 'ممکن است نشانی تغییر کرده باشد یا این تیکت به حساب دیگری تعلق داشته باشد.' : 'ارتباط با سرور برقرار نشد؛ دوباره تلاش کنید.').'</p><a class="btn btn-outline" href="'.h(url('dashboard/support')).'">بازگشت به فهرست تیکت‌ها</a></section></main>';
        return false;
    }

    // A message the fallback form could not store comes back here.
    $draft=$_SESSION['support_draft'] ?? null;
    unset($_SESSION['support_draft']);
    $draftMessage=is_array($draft) && isset($draft['message']) ? (string)$draft['message'] : '';

    $status=(string)$ticket['status'];
    $closed=$status==='closed';
    $canReopen=(bool)$ticket['can_reopen'];
    $unreadAdmin=0;
    foreach ($thread['items'] as $message) if ($message['sender_type']==='admin' && $message['read_at']===null) $unreadAdmin++;

    echo '<main class="panel-content nv-sup sup-conv" data-sup-conversation data-ticket="'.h($publicId).'" data-csrf="'.h(csrf()).'" data-status="'.h($status).'" data-can-reopen="'.($canReopen?'1':'0').'" data-last-id="'.(int)($thread['items'] ? $thread['items'][count($thread['items'])-1]['id'] : 0).'" data-has-more="'.($thread['has_more']?'1':'0').'">';

    echo '<nav class="sup-crumb" aria-label="مسیر صفحه"><a href="'.h(url('dashboard/support')).'" data-sup-back>'.panel_icon('chevron',15).'بازگشت به فهرست تیکت‌ها</a></nav>';

    echo '<header class="sup-conv__head">';
    echo '<div class="sup-conv__title"><span class="sup-eyebrow">'.panel_icon('lifebuoy',16).'مکالمهٔ پشتیبانی</span>';
    // The status sits beside the title, where the reader looks first.
    echo '<div class="sup-conv__heading"><h1>'.h($ticket['subject']).'</h1><span data-sup-status-slot>'.support_status_badge($status,(string)$ticket['status_label']).'</span></div>';
    echo '<div class="sup-conv__meta"><bdi class="sup-id" dir="ltr">'.h($publicId).'</bdi>'.support_category_chip((string)$ticket['category'],(string)$ticket['category_label']);
    echo '<span class="sup-conv__date">'.panel_icon('clock',14).'ثبت '.h(support_datetime((string)$ticket['created_at'])).'</span></div></div>';
    if (!$closed) {
        // The button opens a confirmation dialog; without a script the same form
        // still posts to tickets/close.
        echo '<form class="sup-close-ticket" method="post" action="'.h(url('tickets/close')).'" data-sup-close-form><input type="hidden" name="csrf" value="'.h(csrf()).'"><input type="hidden" name="ticket" value="'.h($publicId).'">';
        echo '<button class="btn btn-outline sup-close-btn" type="submit" data-sup-close>'.panel_icon('check',16).'<span>بستن تیکت</span></button></form>';
    }
    if ($unreadAdmin>0) {
        // The page's script sends this automatically; the form is the path that
        // still works when it does not run.
        echo '<form class="sup-markread" method="post" action="'.h(url('tickets/read')).'" data-sup-markread><input type="hidden" name="csrf" value="'.h(csrf()).'"><input type="hidden" name="ticket" value="'.h($publicId).'"><button class="btn btn-small btn-outline" type="submit">'.panel_icon('check',15).'<span>'.fa($unreadAdmin).' پیام خوانده‌نشده را خوانده‌شده کن</span></button></form>';
    }
    echo '</header>';

    // The confirmation popup. A native dialog is keyboard-accessible and traps
    // focus by itself; support.js opens it, and the plain form inside it is the
    // no-script path.
    if (!$closed) {
        echo '<dialog class="sup-dialog" data-sup-confirm-close aria-labelledby="sup-close-title"><form method="post" action="'.h(url('tickets/close')).'">';
        echo '<input type="hidden" name="csrf" value="'.h(csrf()).'"><input type="hidden" name="ticket" value="'.h($publicId).'">';
        echo '<h2 id="sup-close-title">بستن این تیکت؟</h2><p>آیا می‌خواهید این تیکت را ببندید؟ بعد از بستن، امکان ادامهٔ گفت‌وگو تا زمان بازگشایی وجود ندارد.</p>';
        echo '<div class="sup-dialog__actions"><button type="submit" class="btn btn-primary" data-sup-confirm-close-yes>بله، تیکت بسته شود</button><button type="button" class="btn btn-outline" data-sup-confirm-close-no>انصراف</button></div>';
        echo '</form></dialog>';
    }

    // Files attached to the ticket, each through the authorized download route.
    if ($attachments) {
        echo '<section class="sup-attachments" aria-label="فایل‌های پیوست تیکت"><h2>فایل‌های پیوست</h2><ul>';
        foreach ($attachments as $file) {
            echo '<li><a href="'.h($file['url']).'" target="_blank" rel="noopener">'.panel_icon('file',16).'<span>'.h($file['name']).'</span><small>'.h(support_attachment_size_label((int)$file['size'])).'</small>'.panel_icon('download',15).'</a></li>';
        }
        echo '</ul></section>';
    }

    // One chat box holds the whole conversation: the messages scroll inside it
    // and the composer sits at its bottom edge, beside its input.
    echo '<section class="sup-chat" aria-label="مکالمهٔ پشتیبانی">';
    echo '<div class="sup-thread" data-sup-thread>';
    echo '<div class="sup-thread__more" data-sup-thread-more'.($thread['has_more']?'':' hidden').'><button type="button" class="sup-loadmore" data-sup-load-more>بارگذاری پیام‌های قبلی</button></div>';
    echo '<ol class="sup-msgs" data-sup-msgs aria-live="polite">';
    foreach ($thread['items'] as $message) support_message_bubble($message,(int)$u['id']);
    echo '</ol>';
    echo '<p class="sup-thread__empty" data-sup-thread-empty hidden>هنوز پیامی در این مکالمه نیست.</p>';
    echo '<p class="sup-thread__status" data-sup-thread-status role="status" aria-live="polite" hidden></p>';
    echo '</div>';

    echo '<form class="sup-composer" data-sup-composer method="post" action="'.h(url('tickets/reply')).'" novalidate>';
    echo '<input type="hidden" name="csrf" value="'.h(csrf()).'">';
    echo '<input type="hidden" name="ticket" value="'.h($publicId).'">';
    echo '<input type="hidden" name="request_key" value="" data-sup-request-key>';
    echo '<div class="sup-composer__row">';
    // The label stays a real label for assistive tech; the placeholder carries
    // the visible prompt so the row can stay one line with the send button.
    echo '<label class="sup-composer__label" for="sup-composer-input">پیام جدید</label>';
    echo '<textarea id="sup-composer-input" name="body" class="sup-textarea" rows="2" maxlength="'.SUPPORT_MESSAGE_MAX.'" placeholder="پیام خود را بنویسید..." aria-describedby="sup-composer-help"'.($closed?' disabled':'').'>'.h($draftMessage).'</textarea>';
    echo '<button class="btn btn-primary sup-send" type="submit" data-sup-send'.($closed?' disabled':'').'>'.panel_icon('send',18).'<span data-sup-send-label>ارسال</span></button>';
    echo '</div>';
    echo '<div class="sup-composer__foot"><small id="sup-composer-help" class="sup-hint">ارسال با Enter · خط جدید با Shift+Enter</small><span class="sup-count" data-sup-count-for="sup-composer-input"></span></div>';
    echo '<p class="sup-error" data-sup-error="message" hidden></p>';
    echo '<div class="sup-composer__closed" data-sup-closed'.($closed?'':' hidden').'>';
    echo '<p>این تیکت بسته شده است و پیام تازه‌ای نمی‌پذیرد.</p><div class="sup-composer__actions">';
    // formaction keeps the button a real submit when the script is absent.
    if ($canReopen) echo '<button type="submit" class="btn btn-outline" formaction="'.h(url('tickets/reopen')).'" data-sup-reopen>درخواست بازگشایی</button>';
    echo '<a class="btn btn-outline" href="'.h(url('dashboard/support/new')).'">ثبت تیکت جدید</a></div>';
    if (!$canReopen) echo '<small class="sup-hint">مهلت بازگشایی این تیکت به پایان رسیده است.</small>';
    echo '</div>';
    echo '</form></section></main>';
    return true;
}
