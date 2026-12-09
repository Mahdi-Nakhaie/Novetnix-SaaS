<?php
declare(strict_types=1);

/*
 * The community administration pages.
 *
 * Presentation only: filtering, counting, sorting, every write and every audit
 * row live in admin_community.php, so the numbers the table shows are the
 * numbers a test can assert without reading HTML.
 *
 * The module follows the panel's own shell and components (adm_card, adm_table,
 * adm_filter_toolbar, adm_metric_card, adm_pagination, adm_dialog), so it looks
 * and behaves like the rest of the panel and every control still works without
 * scripting: the filters are a GET form, the destructive actions are real POST
 * forms behind a native dialog, and the pages render on the server.
 */

/* -------------------------------------------------------------------------
 * The list
 * ---------------------------------------------------------------------- */

function admin_page_community_posts(array $owner,array $query): void {
    $filters=admin_community_post_filters($query);
    admin_panel_head('admin/community',$owner,'مدیریت پست‌های منتشرشده در انجمن Noventix.');

    try {
        $stats=admin_community_stats($filters);
        $list=admin_community_posts_list($filters);
    } catch (Throwable $e) {
        error_log('Admin community list failed: '.get_class($e));
        echo adm_error_state('فهرست پست‌های انجمن بارگذاری نشد','داده‌های انجمن در این لحظه خوانده نشد. چند لحظه بعد دوباره تلاش کنید.',adm_url('admin/community'));
        admin_panel_foot();
        return;
    }

    admin_community_notice($query);

    echo '<section class="adm-welcome adm-welcome--compact">';
    echo '<div class="adm-welcome__text"><p class="adm-welcome__date">'.h(admin_datetime_fa(time())).'</p>'
        .'<h2 class="adm-welcome__title">مدیریت پست‌های انجمن</h2>'
        .'<p class="adm-welcome__lead">مشاهده، بررسی و مدیریت محتوای منتشرشده توسط کاربران انجمن. جست‌وجو، فیلتر و مرتب‌سازی در سرور اعمال می‌شوند، پس آنچه می‌بینید دقیقاً همان چیزی است که در بازه و وضعیت انتخابی وجود دارد.</p></div>'
        .'<div class="adm-welcome__actions">'
        .adm_btn('ایجاد پست جدید',['variant'=>'primary','href'=>url('admin/community/posts/create'),'icon'=>'plus'])
        .adm_btn('قوانین انجمن',['variant'=>'ghost','href'=>url('admin/community/rules'),'icon'=>'note'])
        .'</div>';
    echo '</section>';

    if ($filters['error']!==null) {
        echo '<div class="adm-alert" role="alert">'.adm_icon('alert',18).'<span>'.h((string)$filters['error']).'</span></div>';
    }

    echo '<div class="adm-metrics">';
    echo adm_metric_card('community-total',['label'=>'کل پست‌ها','value'=>$stats['total'],'format'=>'number','hint'=>'همهٔ وضعیت‌ها، شامل حذف‌شده','detail'=>'پست ثبت‌شده در انجمن','icon'=>'note','tone'=>'brand']);
    echo adm_metric_card('community-published',['label'=>'منتشرشده','value'=>$stats['published'],'format'=>'number','hint'=>'قابل مشاهده در فید عمومی','detail'=>'وضعیت انتشار','icon'=>'check','tone'=>'ok']);
    echo adm_metric_card('community-hidden',['label'=>'مخفی یا حذف‌شده','value'=>$stats['hidden'],'format'=>'number','hint'=>'از دید عمومی خارج شده','detail'=>'در پنل همچنان قابل مدیریت','icon'=>'lock','tone'=>'warn']);
    echo adm_metric_card('community-new',['label'=>'پست‌های جدید','value'=>$stats['new'],'format'=>'number','hint'=>$stats['new_window'],'detail'=>'بر پایهٔ تاریخ انتشار','icon'=>'spark','tone'=>'slate']);
    echo adm_metric_card('community-comments',['label'=>'کل کامنت‌ها','value'=>$stats['comments'],'format'=>'number','hint'=>'نظرات و پاسخ‌های فعال','detail'=>'همهٔ پست‌ها','icon'=>'users','tone'=>'gold']);
    echo '</div>';

    echo admin_community_filters_bar($filters);

    $rows=[];
    foreach ($list['rows'] as $row) {
        $id=(int)$row['id'];
        $status=admin_community_status_label($row);
        $author=community_author_fields($row);
        $authorCell='<div class="adm-user-cell"><span class="adm-user-cell__avatar" aria-hidden="true">'.h(mb_substr($author['author_name'],0,1)).'</span>'
            .'<span class="adm-user-cell__text"><span class="adm-user-cell__name">'.h($author['author_name']).'</span>'
            .'<span class="adm-user-cell__meta" dir="ltr">'.($author['author_is_admin'] ? 'admin' : '#'.(int)$author['user_id']).'</span></span></div>';
        $rows[]=[
            'id'=>'<span class="adm-table__code" dir="ltr">#'.fa($id).'</span>',
            'title'=>'<a class="adm-table__strong adm-community-title" href="'.h(adm_url('admin/community/posts/'.$id)).'">'.h((string)$row['title']).'</a>'
                .'<span class="adm-table__muted">'.h(COMMUNITY_POST_KINDS[(string)$row['kind']] ?? 'گفت‌وگو').'</span>',
            'author'=>$authorCell,
            'category'=>'<span class="adm-badge adm-badge--neutral">'.h(COMMUNITY_POST_CATEGORIES[(string)$row['category']] ?? 'عمومی').'</span>',
            'created'=>'<span class="adm-table__muted">'.h(admin_user_date((string)$row['created_at'])).'</span>',
            'likes'=>'<span class="adm-table__muted">'.fa((int)$row['likes']).'</span>',
            'comments'=>'<span class="adm-table__muted">'.fa((int)$row['comments']).'</span>',
            'status'=>adm_status($status['label'],$status['tone']),
            'actions'=>'<div class="adm-community-actions">'
                .'<a class="adm-icon-btn adm-icon-btn--ghost adm-icon-btn--sm" href="'.h(adm_url('admin/community/posts/'.$id)).'" aria-label="مشاهدهٔ پست" data-tip="مشاهده و مدیریت">'.adm_icon('search',17).'</a>'
                .'<a class="adm-icon-btn adm-icon-btn--ghost adm-icon-btn--sm" href="'.h(adm_url('admin/community/posts/'.$id.'/edit')).'" aria-label="ویرایش پست" data-tip="ویرایش">'.adm_icon('pencil',17).'</a>'
                .($row['deleted_at']!==null ? '' : '<a class="adm-icon-btn adm-icon-btn--ghost adm-icon-btn--sm" href="'.h(adm_url('admin/community/posts/'.$id).'#adm-community-danger').'" aria-label="حذف یا مخفی‌کردن پست" data-tip="حذف یا مخفی‌کردن">'.adm_icon('trash',17).'</a>')
                .'</div>',
        ];
    }

    $keep=admin_community_query_state($filters);
    $sortUrl=static function(string $key,string $direction) use ($keep): string {
        if ($key==='newest') {
            $keep['csort']=$direction==='asc' ? 'oldest' : 'newest';
            unset($keep['cdir']);
        } else {
            $keep['csort']=$key;
            $keep['cdir']=$direction;
        }
        unset($keep['page']);
        return adm_url('admin/community',$keep);
    };
    $sortDir=$filters['sort']==='oldest' ? 'asc' : ($filters['sort']==='newest' ? 'desc' : $filters['dir']);

    echo '<div data-adm-live-results aria-live="polite" aria-busy="false">';
    adm_card_open([
        'title'=>'پست‌های انجمن',
        'subtitle'=>'نمایش '.fa(count($list['rows'])).' پست از '.fa($list['filtered']).' نتیجهٔ فیلترشده',
        'actions'=>'<span class="adm-card__count">'.fa($list['total']).' پست</span>',
        'body_class'=>'adm-card__body adm-card__body--flush',
    ]);
    echo adm_table([
        'columns'=>[
            'id'=>['label'=>'شناسه'],
            'title'=>['label'=>'عنوان'],
            'author'=>['label'=>'نویسنده'],
            'category'=>['label'=>'دسته‌بندی'],
            'created'=>['label'=>'تاریخ انتشار','sort'=>'newest'],
            'likes'=>['label'=>'لایک','numeric'=>true,'sort'=>'likes'],
            'comments'=>['label'=>'کامنت','numeric'=>true,'sort'=>'comments'],
            'status'=>['label'=>'وضعیت'],
            'actions'=>['label'=>'عملیات','class'=>'is-actions'],
        ],
        'rows'=>$rows,
        'sort'=>['key'=>$filters['sort']==='oldest' ? 'newest' : $filters['sort'],'dir'=>$sortDir],
        'sort_url'=>$sortUrl,
        'empty'=>[
            'title'=>'پستی با این فیلترها پیدا نشد',
            'message'=>'عبارت جست‌وجو، وضعیت یا بازهٔ زمانی را تغییر دهید.',
            'icon'=>'note',
        ],
        'pagination'=>$list['pages']>1
            ? adm_pagination($list['page'],$list['pages'],'admin/community',$keep)
            : '',
    ]);
    adm_card_close();
    echo '</div>';

    admin_panel_foot();
}

function admin_community_filters_bar(array $filters): string {
    $fields=adm_search_input('q',$filters['q'],'عنوان، متن، نام نویسنده یا شناسهٔ پست')
        .adm_select('status',$filters['status'],[''=>'همهٔ وضعیت‌ها']+admin_community_statuses()+['deleted'=>'حذف‌شده'],'وضعیت پست')
        .adm_select('category',$filters['category'],[''=>'همهٔ دسته‌بندی‌ها']+COMMUNITY_POST_CATEGORIES,'دسته‌بندی')
        .adm_select('kind',$filters['kind'],[''=>'همهٔ انواع']+COMMUNITY_POST_KINDS,'نوع پست')
        .adm_select('comments',$filters['comments'],[''=>'همهٔ پست‌ها','yes'=>'دارای کامنت','no'=>'بدون کامنت'],'وضعیت کامنت')
        .adm_select('engaged',$filters['engaged'],[''=>'همهٔ پست‌ها','yes'=>'دارای تعامل','no'=>'بدون تعامل'],'تعامل')
        .adm_select('csort',$filters['sort'],admin_community_sorts(),'مرتب‌سازی')
        .adm_field(['name'=>'author','label'=>'شناسهٔ نویسنده','type'=>'text','value'=>$filters['author'],'dir'=>'ltr','placeholder'=>'مثلاً 12','attrs'=>['inputmode'=>'numeric','maxlength'=>'18']])
        .adm_date_range('from','to',$filters['from']!==null?admin_local_day($filters['from']):'',$filters['to']!==null?admin_local_day(gmdate('Y-m-d H:i:s',strtotime($filters['to'].' UTC')-86400)):'');

    return adm_filter_toolbar([
        'action'=>url('admin/community'),
        'extra'=>['cdir'=>$filters['dir']],
        'fields'=>$fields,
        'reset_url'=>url('admin/community'),
        'live'=>true,
        'live_target'=>'[data-adm-live-results]',
    ]);
}

// The query state a page link carries so filters survive pagination and
// sorting. Empty values are dropped, which keeps the URL readable.
function admin_community_query_state(array $filters): array {
    $state=[];
    if ($filters['q']!=='') $state['q']=$filters['q'];
    if ($filters['status']!=='') $state['status']=$filters['status'];
    if ($filters['category']!=='') $state['category']=$filters['category'];
    if ($filters['kind']!=='') $state['kind']=$filters['kind'];
    if ($filters['author']!=='') $state['author']=$filters['author'];
    if ($filters['comments']!=='') $state['comments']=$filters['comments'];
    if ($filters['engaged']!=='') $state['engaged']=$filters['engaged'];
    if ($filters['from']!==null) $state['from']=admin_local_day($filters['from']);
    if ($filters['to']!==null) $state['to']=admin_local_day(gmdate('Y-m-d H:i:s',strtotime($filters['to'].' UTC')-86400));
    $state['csort']=$filters['sort'];
    $state['cdir']=$filters['dir'];
    return $state;
}

/* -------------------------------------------------------------------------
 * One post
 * ---------------------------------------------------------------------- */

function admin_page_community_post(array $owner,int $postId,array $query): void {
    try {
        $detail=admin_community_post_detail($postId);
        $thread=admin_community_thread($postId,max(1,(int)($query['cpage'] ?? 1)));
    } catch (Throwable $e) {
        error_log('Admin community post failed: '.get_class($e));
        admin_panel_head('admin/community',$owner,'جزئیات پست انجمن.');
        echo adm_error_state('اطلاعات پست بارگذاری نشد','داده‌های این پست در این لحظه خوانده نشد. چند لحظه بعد دوباره تلاش کنید.',adm_url('admin/community'));
        admin_panel_foot();
        return;
    }
    if ($detail===null) {
        admin_page_not_found($owner,'admin/community/posts/'.$postId);
        return;
    }

    $post=$detail['post'];
    $author=$detail['author'];
    $status=admin_community_status_label($post);
    admin_panel_head('admin/community',$owner,'بررسی و مدیریت پست انجمن.',null,[
        ['label'=>'مدیریت پست‌های انجمن','path'=>'admin/community'],
        ['label'=>'پست #'.fa($postId),'path'=>null],
    ]);    admin_community_notice($query);

    echo '<section class="adm-page-head adm-community-head">';
    echo '<div><div class="adm-community-head__meta">'.adm_status($status['label'],$status['tone'])
        .'<span class="adm-badge adm-badge--neutral">'.h(COMMUNITY_POST_CATEGORIES[(string)$post['category']] ?? 'عمومی').'</span>'
        .'<span class="adm-badge adm-badge--neutral">'.h(COMMUNITY_POST_KINDS[(string)$post['kind']] ?? 'گفت‌وگو').'</span>'
        .'<span class="adm-table__code" dir="ltr">#'.fa($postId).'</span></div>'
        .'<h2 class="adm-page-head__title">'.h((string)$post['title']).'</h2>'
        .'<p class="adm-page-head__lead">'.h($author['author_name']).' · '.h(admin_user_date((string)$post['created_at'])).'</p></div>';
    echo '<div class="adm-page-head__actions">'
        .adm_btn('بازگشت به فهرست',['variant'=>'ghost','size'=>'sm','href'=>url('admin/community'),'icon'=>'chevron-right'])
        .adm_btn('ویرایش پست',['variant'=>'outline','size'=>'sm','href'=>url('admin/community/posts/'.$postId.'/edit'),'icon'=>'pencil'])
        .'</div></section>';

    if ($post['deleted_at']!==null) {
        echo '<div class="adm-alert adm-alert--warn" role="status">'.adm_icon('trash',18)
            .'<span><strong>این پست حذف شده است.</strong> از فید، پروفایل نویسنده و لینک مستقیم خارج شده و در پنل قابل بازگردانی است. نظرات آن حفظ شده‌اند.</span></div>';
    } elseif ((string)$post['status']==='hidden') {
        echo '<div class="adm-alert adm-alert--warn" role="status">'.adm_icon('lock',18)
            .'<span><strong>این پست مخفی است.</strong> در فید عمومی، فید دنبال‌شده‌ها و پروفایل نویسنده نمایش داده نمی‌شود و لینک مستقیم آن در دسترس نیست.</span></div>';
    }

    admin_community_post_content_card($post,$author);
    admin_community_post_facts_card($post,$author);

    echo '<div id="adm-community-danger" class="adm-community-danger">';
    admin_community_post_actions($post,$owner);
    echo '</div>';

    admin_community_thread_section($postId,$thread);
    admin_community_audit_section($detail['audit']);

    admin_community_post_dialogs($post);
    admin_panel_foot();
}

function admin_community_post_content_card(array $post,array $author): void {
    $image=community_post_image_url((string)($post['image'] ?? ''));
    $editedAt=trim((string)($post['updated_at'] ?? ''));
    adm_card_open([
        'title'=>'محتوای پست',
        'subtitle'=>'همان متنی که کاربران در انجمن می‌بینند',
        'body_class'=>'adm-card__body',
    ]);
    echo '<article class="adm-community-post">';
    echo '<div class="adm-community-post__author"><span class="adm-user-cell__avatar" aria-hidden="true">'.h(mb_substr($author['author_name'],0,1)).'</span>'
        .'<span class="adm-user-cell__text"><span class="adm-user-cell__name">'.h($author['author_name']).($author['author_is_admin'] ? ' <span class="adm-badge adm-badge--brand">مدیریت</span>' : '').'</span>'
        .'<span class="adm-user-cell__meta">'.h(admin_user_date((string)$post['created_at'])).($editedAt!=='' ? ' · ویرایش‌شده در '.h(admin_user_date($editedAt)) : '').'</span></span></div>';
    echo '<div class="adm-community-post__body">'.nl2br(h((string)$post['body'])).'</div>';
    if ($image!==null) echo '<figure class="adm-community-post__figure"><img src="'.h($image).'" alt="تصویر پست" loading="lazy" decoding="async"></figure>';
    echo '<dl class="adm-community-post__counters">'
        .'<div><dt>لایک</dt><dd>'.fa((int)$post['likes']).'</dd></div>'
        .'<div><dt>کامنت</dt><dd>'.fa((int)$post['comments']).'</dd></div>'
        .'<div><dt>بازدید یکتا</dt><dd>'.fa((int)$post['views']).'</dd></div>'
        .'</dl>';
    echo '</article>';
    adm_card_close();
}

function admin_community_post_facts_card(array $post,array $author): void {
    $facts=[
        'شناسهٔ پست'=>'<span class="adm-facts__mono" dir="ltr">#'.fa((int)$post['id']).'</span>',
        'نویسنده'=>h($author['author_name']).($author['author_is_admin'] ? ' '.adm_badge('مدیریت','brand') : ''),
        'شناسهٔ نویسنده'=>$author['author_is_admin']
            ? '<span class="adm-table__muted">حساب مدیریت: <span dir="ltr">'.h((string)($post['admin_username'] ?? '—')).'</span></span>'
            : '<span dir="ltr">#'.(int)$post['user_id'].'</span>',
        'زمان ایجاد'=>h(admin_user_date((string)$post['created_at'])),
        'آخرین تغییر'=>$post['updated_at']!==null ? h(admin_user_date((string)$post['updated_at'])) : '<span class="adm-table__muted">بدون ویرایش</span>',
        'وضعیت انتشار'=>adm_status(...array_values(admin_community_status_label($post))),
        'حذف'=> $post['deleted_at']!==null ? h(admin_user_date((string)$post['deleted_at'])) : '<span class="adm-table__muted">حذف نشده</span>',
    ];
    adm_card_open([
        'title'=>'اطلاعات مدیریتی',
        'subtitle'=>'شناسه‌ها و زمان‌های ثبت‌شده در دیتابیس',
        'body_class'=>'adm-card__body adm-card__body--flush',
    ]);
    echo adm_facts_table($facts);
    adm_card_close(['body_class'=>'adm-card__body adm-card__body--flush']);
}

function admin_community_post_actions(array $post,array $owner): void {
    $postId=(int)$post['id'];
    $deleted=$post['deleted_at']!==null;
    $hidden=(string)$post['status']==='hidden';
    adm_card_open(['title'=>'عملیات پست','subtitle'=>'هر عملیات در گزارش پنل ثبت می‌شود','tone'=>'quiet']);
    echo '<div class="adm-community-actions-row">';
    if ($deleted) {
        echo '<button class="adm-btn adm-btn--primary" type="button" data-adm-dialog-open="adm-community-restore">'.adm_icon('refresh',18).'<span>بازگردانی پست</span></button>';
    } else {
        echo '<button class="adm-btn '.($hidden ? 'adm-btn--primary' : 'adm-btn--outline').'" type="button" data-adm-dialog-open="'.($hidden ? 'adm-community-publish' : 'adm-community-hide').'">'
            .adm_icon($hidden ? 'check' : 'lock',18).'<span>'.($hidden ? 'انتشار دوباره' : 'مخفی‌کردن پست').'</span></button>';
        echo '<button class="adm-btn adm-btn--danger" type="button" data-adm-dialog-open="adm-community-delete">'.adm_icon('trash',18).'<span>حذف پست</span></button>';
    }
    // The public page only exists while the post is published and not removed,
    // so the link is offered only in that state instead of leading to a 404.
    if (!$deleted && !$hidden) {
        echo '<a class="adm-btn adm-btn--ghost" href="'.h(url('community/post/'.$postId)).'" target="_blank" rel="noopener" data-adm-no-spa>'.adm_icon('external',18).'<span>دیدن در انجمن</span></a>';
    }
    echo '</div>';
    adm_card_close();
}

function admin_community_thread_section(int $postId,array $thread): void {
    adm_card_open([
        'title'=>'نظرات و پاسخ‌ها',
        'subtitle'=>'هر نظر با پاسخ‌هایش؛ پاسخ مدیر به همان نظر متصل می‌شود',
        'actions'=>'<span class="adm-card__count">'.fa($thread['total']).' نظر</span>',
        'body_class'=>'adm-card__body',
    ]);
    if (!$thread['comments']) {
        echo adm_empty_state('هنوز نظری ثبت نشده','برای این پست هیچ نظر یا پاسخی نوشته نشده است.','note');
    } else {
        echo '<ol class="adm-cmt-list">';
        foreach ($thread['comments'] as $comment) echo admin_community_comment_html($comment,$postId);
        echo '</ol>';
        if ($thread['pages']>1) {
            echo adm_pagination($thread['page'],$thread['pages'],'admin/community/posts/'.$postId,['cpage'=>$thread['page']]);
        }
    }
    adm_card_close();
}

// One comment with its replies. A deleted comment keeps its place so the branch
// under it still reads in order; a reply is shown under the comment it belongs
// to, which is the parent the panel writes to when the owner answers.
function admin_community_comment_html(array $comment,int $postId): string {
    $id=(int)$comment['id'];
    $edited=$comment['updated_at']!==null ? ' · ویرایش‌شده در '.admin_user_date((string)$comment['updated_at']) : '';
    $html='<li class="adm-cmt'.($comment['deleted'] ? ' is-deleted' : '').'" id="adm-cmt-'.$id.'">'
        .'<div class="adm-cmt__head"><span class="adm-user-cell__avatar adm-user-cell__avatar--sm" aria-hidden="true">'.h(mb_substr($comment['author_name'],0,1)).'</span>'
        .'<div class="adm-cmt__meta"><span class="adm-cmt__author">'.h($comment['author_name']).($comment['author_is_admin'] ? ' <span class="adm-badge adm-badge--brand">مدیریت</span>' : '').'</span>'
        .'<span class="adm-cmt__facts">'.h(admin_user_date((string)$comment['created_at'])).h($edited)
        .' · شناسهٔ نظر: <span dir="ltr">#'.fa($id).'</span>'
        .($comment['author_is_admin'] ? '' : ' · نویسنده: <span dir="ltr">#'.(int)$comment['user_id'].'</span>')
        .'</span></div></div>';
    if ($comment['deleted']) {
        $html.='<p class="adm-cmt__deleted">این نظر حذف شده است؛ پاسخ‌های آن برای حفظ گفت‌وگو باقی مانده‌اند.</p>';
    } else {
        $html.='<div class="adm-cmt__body">'.nl2br(h($comment['body'])).'</div>';
    }
    $html.='<div class="adm-cmt__actions">';
    if (!$comment['deleted']) {
        $html.='<details class="adm-cmt__form"><summary class="adm-btn adm-btn--ghost adm-btn--sm">'.adm_icon('send',16).'<span>پاسخ مدیریت</span></summary>'
            .'<form action="'.h(url('admin/community/posts/'.$postId.'/comments/'.$id.'/reply')).'" method="post" class="adm-form adm-cmt__reply">'
            .'<input type="hidden" name="csrf" value="'.h(admin_csrf_token()).'">'
            .adm_field(['id'=>'adm-reply-'.$id,'name'=>'body','label'=>'متن پاسخ','type'=>'textarea','required'=>true,'rows'=>3,'placeholder'=>'پاسخ رسمی مدیریت انجمن'])
            .'<div class="adm-cmt__form-actions"><button class="adm-btn adm-btn--primary adm-btn--sm" type="submit">ارسال پاسخ</button>'
            .'<span class="adm-table__muted">پاسخ با هویت «'.h(community_admin_author_name()).'» ثبت و در صفحهٔ عمومی پست نمایش داده می‌شود.</span></div>'
            .'</form></details>';
        $html.='<details class="adm-cmt__form adm-cmt__form--danger"><summary class="adm-btn adm-btn--ghost adm-btn--sm">'.adm_icon('trash',16).'<span>حذف نظر</span></summary>'
            .'<form action="'.h(url('admin/community/posts/'.$postId.'/comments/'.$id.'/delete')).'" method="post" class="adm-form adm-cmt__reply">'
            .'<input type="hidden" name="csrf" value="'.h(admin_csrf_token()).'">'
            .'<p class="adm-table__muted">'.(($comment['reply_count'] ?? 0)>0
                ? 'این نظر پاسخ دارد؛ متن آن پاک می‌شود و ساختار گفت‌وگو حفظ می‌ماند.'
                : 'این نظر و متن آن حذف می‌شود. این کار برگشت‌پذیر نیست.').'</p>'
            .'<div class="adm-cmt__form-actions"><button class="adm-btn adm-btn--danger adm-btn--sm" type="submit">تأیید حذف</button></div>'
            .'</form></details>';
    }
    $html.='</div>';
    if ($comment['replies'] ?? []) {
        $html.='<ul class="adm-cmt-list__replies">';
        foreach ($comment['replies'] as $reply) $html.=admin_community_comment_html($reply,$postId);
        $html.='</ul>';
    }
    return $html.'</li>';
}

function admin_community_audit_section(array $rows): void {
    adm_card_open([
        'title'=>'تاریخچهٔ تغییرات مدیریتی',
        'subtitle'=>'رویدادهای همین پست در گزارش داخلی پنل',
        'body_class'=>'adm-card__body adm-card__body--flush',
    ]);
    $table=[];
    foreach ($rows as $row) {
        $table[]=[
            'when'=>'<span class="adm-table__muted">'.h((string)$row['when']).'</span>',
            'event'=>'<span class="adm-table__strong">'.h((string)$row['label']).'</span>',
            'account'=>'<span dir="ltr" class="adm-facts__mono">'.h((string)$row['account']).'</span>',
            'outcome'=>adm_status((string)$row['outcome']==='success' ? 'موفق' : 'ناموفق',(string)$row['outcome']==='success' ? 'ok' : 'err'),
        ];
    }
    echo adm_table([
        'columns'=>['when'=>['label'=>'زمان'],'event'=>['label'=>'عملیات'],'account'=>['label'=>'ادمین'],'outcome'=>['label'=>'نتیجه']],
        'rows'=>$table,
        'empty'=>['title'=>'تغییری ثبت نشده','message'=>'تا حالا عملیات مدیریتی روی این پست انجام نشده است.','icon'=>'clock'],
    ]);
    adm_card_close(['body_class'=>'adm-card__body adm-card__body--flush']);
}

// One dialog per destructive action. The forms are real POSTs with the session
// CSRF token; the dialog only asks first, so every action also works when the
// script is off (the button is a submit that opens the same dialog).
function admin_community_post_dialogs(array $post): void {
    $postId=(int)$post['id'];
    $csrf=admin_csrf_token();
    $title=mb_substr((string)$post['title'],0,90);
    $subject='<div class="adm-dialog__subject"><span class="adm-dialog__subject-text"><span class="adm-dialog__subject-name">'.h($title).'</span>'
        .'<span class="adm-dialog__subject-meta" dir="ltr">#'.$postId.'</span></span></div>';

    if ($post['deleted_at']!==null) {
        echo adm_dialog([
            'id'=>'adm-community-restore',
            'title'=>'بازگردانی پست',
            'description'=>'پست دوباره در فهرست پنل و با وضعیت قبلی خود نمایش داده می‌شود. اگر مخفی بوده، همچنان مخفی می‌ماند.',
            'body'=>$subject,
            'form_action'=>url('admin/community/posts/'.$postId.'/restore'),
            'csrf'=>$csrf,
            'confirm_label'=>'بازگردانی',
            'tone'=>'primary',
        ]);
        return;
    }

    $hidden=(string)$post['status']==='hidden';
    echo adm_dialog([
        'id'=>$hidden ? 'adm-community-publish' : 'adm-community-hide',
        'title'=>$hidden ? 'انتشار دوبارهٔ پست' : 'مخفی‌کردن پست',
        'description'=>$hidden
            ? 'پست دوباره در فید عمومی، فید دنبال‌شده‌ها و پروفایل نویسنده نمایش داده می‌شود.'
            : 'پست از فید عمومی، فید دنبال‌شده‌ها و پروفایل نویسنده خارج می‌شود. محتوا و نظرات حذف نمی‌شوند و در پنل قابل مشاهده می‌مانند.',
        'body'=>$subject,
        'form_action'=>url('admin/community/posts/'.$postId.'/'.($hidden ? 'publish' : 'hide')),
        'csrf'=>$csrf,
        'confirm_label'=>$hidden ? 'انتشار دوباره' : 'مخفی‌کردن',
        'tone'=>$hidden ? 'primary' : 'danger',
    ]);
    echo adm_dialog([
        'id'=>'adm-community-delete',
        'title'=>'حذف پست',
        'description'=>'پست از همهٔ بخش‌های عمومی خارج می‌شود. ردیف آن و نظراتش حفظ می‌شوند تا گفت‌وگو از بین نرود، و هر زمان می‌توانید آن را بازگردانید.',
        'body'=>$subject,
        'form_action'=>url('admin/community/posts/'.$postId.'/delete'),
        'csrf'=>$csrf,
        'confirm_label'=>'حذف پست',
        'tone'=>'danger',
    ]);
}

/* -------------------------------------------------------------------------
 * Create and edit
 * ---------------------------------------------------------------------- */

function admin_page_community_post_create(array $owner,array $query): void {
    admin_panel_head('admin/community/posts/create',$owner,'ایجاد و انتشار پست از طرف مدیریت انجمن.',null,[
        ['label'=>'مدیریت پست‌های انجمن','path'=>'admin/community'],
        ['label'=>'پست جدید','path'=>null],
    ]);
    admin_community_compose_form(null,[]);
    admin_panel_foot();
}

function admin_page_community_post_edit(array $owner,int $postId,array $query): void {
    try {
        $post=community_post_row($postId);
    } catch (Throwable $e) {
        error_log('Admin community edit load failed: '.get_class($e));
        $post=null;
    }
    if ($post===null) {
        admin_page_not_found($owner,'admin/community/posts/'.$postId.'/edit');
        return;
    }
    admin_panel_head('admin/community',$owner,'ویرایش پست انجمن.',null,[
        ['label'=>'مدیریت پست‌های انجمن','path'=>'admin/community'],
        ['label'=>'پست #'.fa($postId),'path'=>'admin/community/posts/'.$postId],
        ['label'=>'ویرایش','path'=>null],
    ]);
    if ($post['deleted_at']!==null) {
        echo '<div class="adm-alert adm-alert--warn" role="alert">'.adm_icon('trash',18).'<span>این پست حذف شده است و ویرایش نمی‌شود. ابتدا آن را از صفحهٔ پست بازگردانید.</span></div>';
        echo adm_empty_state('ویرایش ممکن نیست','پست حذف‌شده باید اول بازگردانده شود.','lock',
            adm_btn('بازگشت به پست',['variant'=>'primary','href'=>url('admin/community/posts/'.$postId),'icon'=>'chevron-right']));
        admin_panel_foot();
        return;
    }
    admin_community_compose_form($post,[]);
    admin_panel_foot();
}

// The one form both pages use, so the fields, the limits and the help text
// cannot differ between creating and editing.
function admin_community_compose_form(?array $post,array $errors,array $old=[]): void {
    $isEdit=$post!==null;
    $value=static function(string $field,string $fallback='') use ($post,$old): string {
        if (array_key_exists($field,$old)) return (string)$old[$field];
        if ($post!==null) return (string)($post[$field] ?? $fallback);
        return $fallback;
    };
    $action=$isEdit ? url('admin/community/posts/'.(int)$post['id']) : url('admin/community/posts/create');

    echo '<section class="adm-page-head"><div><h2 class="adm-page-head__title">'.($isEdit ? 'ویرایش پست' : 'ایجاد پست جدید').'</h2>'
        .'<p class="adm-page-head__lead">'.($isEdit
            ? 'تغییرات روی همان پست واقعی ذخیره می‌شود؛ نویسنده و تاریخ انتشار اولیه حفظ می‌شوند و ویرایش مدیریتی در تاریخچه ثبت می‌شود.'
            : 'این پست با هویت «'.h(community_admin_author_name()).'» منتشر می‌شود و در فید عمومی انجمن کنار سایر پست‌ها نمایش داده می‌شود.').'</p></div>'
        .adm_btn('بازگشت',['variant'=>'ghost','size'=>'sm','href'=>$isEdit ? url('admin/community/posts/'.(int)$post['id']) : url('admin/community'),'icon'=>'chevron-right'])
        .'</section>';

    if ($errors) {
        echo '<div class="adm-alert adm-alert--warn" role="alert">'.adm_icon('alert',18).'<span>فرم کامل نشد: '.h(implode(' ',array_values($errors))).'</span></div>';
    }

    adm_card_open(['title'=>$isEdit ? 'محتوای پست' : 'محتوای پست جدید','subtitle'=>'عنوان، متن، نوع و دسته‌بندی همان قواعد پست‌های کاربران را دارند']);
    echo '<form class="adm-form adm-community-form" action="'.h($action).'" method="post" enctype="multipart/form-data">';
    echo '<input type="hidden" name="csrf" value="'.h(admin_csrf_token()).'">';
    echo adm_field(['name'=>'title','label'=>'عنوان','required'=>true,'value'=>$value('title'),
        'attrs'=>['maxlength'=>(string)COMMUNITY_POST_TITLE_MAX],
        'help'=>'حداقل '.fa(COMMUNITY_POST_TITLE_MIN).' و حداکثر '.fa(COMMUNITY_POST_TITLE_MAX).' نویسه.','error'=>$errors['title'] ?? '']);
    echo adm_field(['name'=>'body','label'=>'متن پست','type'=>'textarea','required'=>true,'rows'=>10,'value'=>$value('body'),
        'attrs'=>['maxlength'=>(string)COMMUNITY_POST_BODY_MAX],
        'help'=>'حداقل '.fa(COMMUNITY_POST_BODY_MIN).' و حداکثر '.fa(COMMUNITY_POST_BODY_MAX).' نویسه.','error'=>$errors['body'] ?? '']);
    echo '<div class="adm-form__row">';
    echo '<label class="adm-field"><span class="adm-field__label">نوع پست</span>'.adm_select('kind',$value('kind','discussion'),COMMUNITY_POST_KINDS,'نوع پست').'</label>';
    echo '<label class="adm-field"><span class="adm-field__label">دسته‌بندی</span>'.adm_select('category',$value('category','general'),COMMUNITY_POST_CATEGORIES,'دسته‌بندی').'</label>';
    if (!$isEdit) {
        echo '<label class="adm-field"><span class="adm-field__label">وضعیت انتشار</span>'.adm_select('status',$value('status','published'),admin_community_statuses(),'وضعیت انتشار').'</label>';
    }
    echo '</div>';
    $image=community_post_image_url((string)($post['image'] ?? ''));
    echo '<label class="adm-field"><span class="adm-field__label">تصویر پست (اختیاری)</span>'
        .'<input class="adm-field__input" type="file" name="image" accept="image/jpeg,image/png,image/webp">'
        .'</label><p class="adm-field__help">JPG، PNG یا WebP تا ۱ مگابایت.'.($image!==null ? ' تصویر فعلی حفظ می‌شود مگر تصویر تازه انتخاب کنید.' : '').'</p>';
    if ($image!==null) {
        echo '<figure class="adm-community-form__figure"><img src="'.h($image).'" alt="تصویر فعلی پست" loading="lazy" decoding="async">'
            .'<label class="adm-field adm-field--check"><input type="checkbox" name="remove_image" value="1"> حذف تصویر فعلی</label></figure>';
    }
    echo '<div class="adm-form__actions">'
        .'<button class="adm-btn adm-btn--primary" type="submit">'.adm_icon('save',18).'<span>'.($isEdit ? 'ذخیرهٔ تغییرات' : 'انتشار پست').'</span></button>'
        .adm_btn('انصراف',['variant'=>'ghost','href'=>$isEdit ? url('admin/community/posts/'.(int)$post['id']) : url('admin/community')])
        .'</div>';
    echo '</form>';
    adm_card_close();
}

/* -------------------------------------------------------------------------
 * Rules
 * ---------------------------------------------------------------------- */

function admin_page_community_rules(array $owner,array $query): void {
    admin_panel_head('admin/community/rules',$owner,'قوانین رسمی انجمن Noventix.');
    echo '<section class="adm-page-head"><div><h2 class="adm-page-head__title">قوانین انجمن</h2>'
        .'<p class="adm-page-head__lead">این متن از یک منبع واحد خوانده می‌شود و همان چیزی است که در مدیریت انجمن مبنا قرار می‌گیرد. رسیدگی به گزارش تخلف و اعمال محدودیت در مرحلهٔ بعد اضافه می‌شود.</p></div>'
        .adm_btn('بازگشت به فهرست پست‌ها',['variant'=>'ghost','size'=>'sm','href'=>url('admin/community'),'icon'=>'chevron-right'])
        .'</section>';
    adm_card_open(['title'=>'قوانین رسمی انجمن','subtitle'=>'برای همهٔ اعضا، از جمله پست‌ها و نظرات مدیریتی']);
    echo '<ol class="adm-rules">';
    foreach (community_rules() as $index=>$rule) {
        echo '<li class="adm-rules__item"><span class="adm-rules__num" aria-hidden="true">'.fa($index+1).'</span><p>'.h($rule).'</p></li>';
    }
    echo '</ol>';
    adm_card_close();
    admin_panel_foot();
}

/* -------------------------------------------------------------------------
 * Notices
 * ---------------------------------------------------------------------- */

// The outcome of a management action, driven by the redirect's own query
// string so it survives a reload and needs no session storage.
function admin_community_notice(array $query): void {
    $done=(string)($query['done'] ?? '');
    if ($done==='') return;
    $messages=[
        'created'=>['ok','پست مدیریتی منتشر شد و در فید عمومی انجمن نمایش داده می‌شود.'],
        'updated'=>['ok','تغییرات پست ذخیره شد و در گزارش پنل ثبت شد.'],
        'unchanged'=>['warn','تغییری برای ذخیره وجود نداشت.'],
        'hidden'=>['ok','پست از دید عمومی خارج شد. محتوا و نظرات آن حفظ شده‌اند.'],
        'published'=>['ok','پست دوباره منتشر شد و در فید عمومی نمایش داده می‌شود.'],
        'deleted'=>['ok','پست حذف شد؛ نظرات آن برای حفظ گفت‌وگو باقی مانده‌اند.'],
        'restored'=>['ok','پست بازگردانی شد و وضعیت انتشار قبلی خود را دارد.'],
        'replied'=>['ok','پاسخ مدیریت ثبت شد و در صفحهٔ عمومی پست نمایش داده می‌شود.'],
        'removed'=>['ok','نظر حذف شد.'],
        'invalid'=>['warn','ورودی معتبر نبود؛ عملیات انجام نشد.'],
        'not_found'=>['warn','مورد درخواستی پیدا نشد.'],
        'state'=>['warn','وضعیت فعلی با این عملیات سازگار نبود؛ صفحه را دوباره بارگذاری کنید.'],
        'failed'=>['warn','عملیات انجام نشد. چند لحظه بعد دوباره تلاش کنید.'],
    ];
    if (!isset($messages[$done])) return;
    [$tone,$text]=$messages[$done];
    adm_notice($text,$tone);
}

/* -------------------------------------------------------------------------
 * POST
 * ---------------------------------------------------------------------- */

// Claims every POST under admin/community, so an unknown path there is the
// panel's own 404 instead of falling through to another module's handler.
function admin_community_handle_post(string $path): bool {
    if ($path!=='admin/community' && !str_starts_with($path,'admin/community/')) return false;
    $owner=admin_current();
    if ($owner===null) admin_require();
    if (!admin_csrf_valid()) admin_csrf_refuse();
    $adminId=(int)$owner['id'];

    if ($path==='admin/community/posts/create') {
        $upload=admin_community_upload();
        if ($upload['error']!==null) { admin_community_compose_failure($owner,null,['image'=>$upload['error']],$_POST); return true; }
        $result=admin_community_post_create($adminId,$_POST,$upload['image']);
        if ($result['ok']) admin_redirect('admin/community/posts/'.$result['id'].'?done=created');
        admin_community_compose_failure($owner,null,admin_community_result_fields($result),$_POST);
        return true;
    }

    if (preg_match('~^admin/community/posts/([1-9][0-9]{0,18})$~D',$path,$matches)) {
        $postId=(int)$matches[1];
        $post=community_post_row($postId);
        if ($post===null) { admin_page_not_found($owner,$path); exit; }
        $upload=admin_community_upload();
        if ($upload['error']!==null) { admin_community_compose_failure($owner,$post,['image'=>$upload['error']],$_POST); return true; }
        $result=admin_community_post_update($adminId,$postId,$_POST,$upload['image'],!empty($_POST['remove_image']));
        if ($result['ok']) admin_redirect('admin/community/posts/'.$postId.'?done='.$result['code']);
        if ($result['code']==='state') admin_redirect('admin/community/posts/'.$postId.'?done=state');
        admin_community_compose_failure($owner,$post,admin_community_result_fields($result),$_POST);
        return true;
    }

    if (preg_match('~^admin/community/posts/([1-9][0-9]{0,18})/(hide|publish|delete|restore)$~D',$path,$matches)) {
        $postId=(int)$matches[1];
        $action=$matches[2];
        $result=$action==='hide' || $action==='publish'
            ? admin_community_post_set_status($adminId,$postId,$action==='hide' ? 'hidden' : 'published')
            : ($action==='delete' ? admin_community_post_delete($adminId,$postId) : admin_community_post_restore($adminId,$postId));
        admin_community_finish($owner,$path,$postId,$result);
        return true;
    }

    if (preg_match('~^admin/community/posts/([1-9][0-9]{0,18})/comments/([1-9][0-9]{0,18})/(reply|delete)$~D',$path,$matches)) {
        $postId=(int)$matches[1];
        $commentId=(int)$matches[2];
        $result=$matches[3]==='reply'
            ? admin_community_reply($adminId,$postId,$commentId,(string)($_POST['body'] ?? ''))
            : admin_community_comment_delete($adminId,$postId,$commentId);
        admin_community_finish($owner,$path,$postId,$result);
        return true;
    }

    admin_page_not_found($owner,$path);
    exit;
}

// The upload is validated by the community's own checker, which proves the file
// came through PHP's upload path and that its bytes are a real image. A rejected
// file is reported as a field error; it is never silently dropped.
function admin_community_upload(): array {
    try {
        return ['image'=>community_post_image_upload($_FILES['image'] ?? null),'error'=>null];
    } catch (CommunityPostError $e) {
        return ['image'=>null,'error'=>$e->fields['image'] ?? $e->getMessage()];
    }
}

// The per-field messages a failed service call produced, or its single sentence
// attached to the first field so the form still explains itself.
function admin_community_result_fields(array $result): array {
    $fields=(array)($result['fields'] ?? []);
    if (!$fields && isset($result['error'])) $fields=['title'=>(string)$result['error']];
    return $fields;
}

function admin_community_compose_failure(array $owner,?array $post,array $fields,array $old): void {
    http_response_code(200);
    if ($post===null) {
        admin_panel_head('admin/community/posts/create',$owner,'ایجاد پست مدیریتی.');
        admin_community_compose_form(null,$fields,$old);
    } else {
        admin_panel_head('admin/community',$owner,'ویرایش پست انجمن.',null,[
            ['label'=>'مدیریت پست‌های انجمن','path'=>'admin/community'],
            ['label'=>'پست #'.fa((int)$post['id']),'path'=>'admin/community/posts/'.(int)$post['id']],
            ['label'=>'ویرایش','path'=>null],
        ]);
        admin_community_compose_form($post,$fields,$old);
    }
    admin_panel_foot();
    exit;
}

function admin_community_finish(array $owner,string $path,int $postId,array $result): void {
    if (!$result['ok'] && $result['code']==='not_found') { admin_page_not_found($owner,$path); exit; }
    admin_redirect('admin/community/posts/'.$postId.'?done='.$result['code']);
}
