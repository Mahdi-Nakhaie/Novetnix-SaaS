<?php
declare(strict_types=1);

// The report control and the suspension notice are shared by every community
// surface; requiring them here keeps a view file usable on its own.
require_once __DIR__.'/community_rules.php';
require_once __DIR__.'/community_moderation.php';
require_once __DIR__.'/community_report_views.php';
// The follow control under the author's name is the same component the profile
// and the feed render, so this file loads its definition rather than copying it.
require_once __DIR__.'/community_profile_views.php';

/**
 * The post page's presentation: the post itself in its bubble, the comment
 * thread under it, every form the thread accepts, and the controls that open
 * and close the extra comments and replies.
 *
 * Nothing here writes SQL or decides a permission. The data comes from
 * community_post.php, which has already applied the visibility rule and the
 * viewer's own rights, so a template can only show what the viewer may do.
 */

/** One avatar: the stored picture, or the first letter of the display name. */
function community_thread_avatar(string $name, string $image, int $size, string $class): string {
    $url=community_feed_avatar_url($image);
    return $url!==null
        ? '<img class="'.$class.'__img" src="'.h($url).'" alt="" width="'.$size.'" height="'.$size.'" loading="lazy" decoding="async">'
        : '<span class="'.$class.'__initial" aria-hidden="true">'.h(mb_substr($name,0,1)).'</span>';
}

/** The small action row under a comment or reply: report, edit, delete. */
function community_thread_actions(array $comment, int $postId): string {
    $id=(int)$comment['id'];
    $report=!empty($comment['can_report'])
        ? community_report_control('comment',$id,$postId,'community/post/'.$postId,'cr-report--inline')
        : '';
    if (!$comment['can_edit'] && !$comment['can_delete']) return $report;
    $html=$report.'<div class="cp-actions">';
    if ($comment['can_edit']) {
        $html.='<button type="button" class="cp-action" data-cp-edit-toggle="'.$id.'" aria-expanded="false" aria-controls="cp-edit-'.$id.'">ویرایش</button>';
    }
    if ($comment['can_delete']) {
        // One click opens the confirmation dialog the whole page shares; the
        // no-script fallback posts the same form directly.
        $html.='<button type="button" class="cp-action cp-action--danger" data-cp-delete-comment="'.$id.'">حذف</button>'
            .'<noscript><form class="cp-delete__noscript" action="'.h(url('community/comment-delete')).'" method="post">'
            .'<input type="hidden" name="csrf" value="'.h(csrf()).'">'
            .'<input type="hidden" name="comment_id" value="'.$id.'">'
            .'<input type="hidden" name="post_id" value="'.$postId.'">'
            .'<button type="submit" name="confirm" value="delete" class="cp-action cp-action--danger">حذف</button></form></noscript>';
    }
    return $html.'</div>';
}

/** The edit form, hidden until the author opens it. */
function community_thread_edit_form(array $comment, int $postId): string {
    if (!$comment['can_edit']) return '';
    $id=(int)$comment['id'];
    return '<form class="cp-edit" id="cp-edit-'.$id.'" action="'.h(url('community/comment-edit')).'" method="post" data-cp-form="edit" hidden>'
        .'<input type="hidden" name="csrf" value="'.h(csrf()).'">'
        .'<input type="hidden" name="comment_id" value="'.$id.'">'
        .'<input type="hidden" name="post_id" value="'.$postId.'">'
        .'<label class="sr-only" for="cp-edit-body-'.$id.'">متن ویرایش‌شده</label>'
        .'<textarea id="cp-edit-body-'.$id.'" name="body" rows="3" required minlength="'.COMMUNITY_COMMENT_MIN.'" maxlength="'.COMMUNITY_COMMENT_MAX.'">'.h($comment['body']).'</textarea>'
        .'<div class="cp-edit__buttons"><button type="submit" class="cp-btn cp-btn--primary cp-btn--sm">ذخیره</button>'
        .'<button type="button" class="cp-btn cp-btn--ghost cp-btn--sm" data-cp-edit-cancel="'.$id.'">لغو</button></div>'
        .'<p class="cp-field-error" data-cp-error role="alert"></p></form>';
}

/**
 * One reply bubble. It is smaller than its parent's bubble and carries no
 * reply form of its own: answering a reply folds into the same branch, so the
 * thread stays two levels deep.
 */
function community_thread_reply(array $reply, int $postId): string {
    $id=(int)$reply['id'];
    $isAdmin=!empty($reply['author_is_admin']);
    $profile=$isAdmin ? '' : url('member/'.(int)$reply['user_id']);
    $avatar=community_thread_avatar($reply['author_name'],$reply['author_image'],40,'cp-reply__avatar');
    $author=$isAdmin
        ? '<span class="cp-reply__author">'.h($reply['author_name']).'</span><span class="cp-admin-badge">مدیریت</span>'
        : '<a class="cp-reply__author" href="'.h($profile).'">'.h($reply['author_name']).'</a>';
    return '<li class="cp-reply'.($isAdmin ? ' is-admin' : '').'" id="cp-reply-'.$id.'" data-cp-reply="'.$id.'">'
        .($isAdmin
            ? '<span class="cp-reply__avatar cp-reply__avatar--admin">'.$avatar.'</span>'
            : '<a class="cp-reply__avatar" href="'.h($profile).'" aria-label="پروفایل مهارتی '.h($reply['author_name']).'">'.$avatar.'</a>')
        .'<div class="cp-reply__bubble">'
        .'<header class="cp-reply__meta">'.$author
        .'<time datetime="'.h(str_replace(' ','T',$reply['created_at']).'Z').'">'.h(community_feed_relative_time($reply['created_at'])).'</time>'
        .($reply['updated_at']!==null ? '<span class="cp-edited" title="'.h(jdate($reply['updated_at'])).'">ویرایش‌شده</span>' : '')
        .'</header>'
        .'<p class="cp-reply__body">'.nl2br(h($reply['body'])).'</p>'
        .'<div data-cp-body="'.$id.'">'.community_thread_actions($reply,$postId).'</div>'
        .community_thread_edit_form($reply,$postId)
        .'</div></li>';
}

/**
 * One top-level comment: its bubble, its first replies, the controls that open
 * and close the rest of that branch, and the reply form under it.
 */
function community_thread_comment(array $comment, int $postId, ?array $viewer, string $returnTo): string {
    $id=(int)$comment['id'];
    $isAdmin=!empty($comment['author_is_admin']);
    $profile=$isAdmin ? '' : url('member/'.(int)$comment['user_id']);
    $deleted=$comment['deleted'];
    $avatar=community_thread_avatar($comment['author_name'],$comment['author_image'],52,'cp-comment__avatar');
    $html='<li class="cp-comment'.($deleted ? ' is-deleted' : '').($isAdmin ? ' is-admin' : '').'" id="cp-comment-'.$id.'" data-cp-comment="'.$id.'">'
        .($isAdmin
            ? '<span class="cp-comment__avatar cp-comment__avatar--admin">'.$avatar.'</span>'
            : '<a class="cp-comment__avatar" href="'.h($profile).'" aria-label="پروفایل مهارتی '.h($comment['author_name']).'">'.$avatar.'</a>')
        .'<div class="cp-comment__bubble">';

    if ($deleted) {
        // The text is gone; the branch is not. The marker takes the place the
        // comment had so the replies below it still read in order.
        $html.='<p class="cp-comment__deleted">این نظر حذف شده است.</p>';
    } else {
        $html.='<header class="cp-comment__meta">'
            .($isAdmin
                ? '<span class="cp-comment__author">'.h($comment['author_name']).'</span><span class="cp-admin-badge">مدیریت</span>'
                : '<a class="cp-comment__author" href="'.h($profile).'">'.h($comment['author_name']).'</a>')
            .'<time datetime="'.h(str_replace(' ','T',$comment['created_at']).'Z').'">'.h(community_feed_relative_time($comment['created_at'])).'</time>'
            .($comment['updated_at']!==null ? '<span class="cp-edited" title="'.h(jdate($comment['updated_at'])).'">ویرایش‌شده</span>' : '')
            .'</header>'
            .'<p class="cp-comment__body" data-cp-body-text="'.$id.'">'.nl2br(h($comment['body'])).'</p>'
            .community_thread_actions($comment,$postId)
            .community_thread_edit_form($comment,$postId);
    }

    // Replies, their own open/close control, and the reply form.
    $replyCount=(int)$comment['reply_count'];
    $shown=count($comment['replies']);
    $html.='<ul class="cp-replies" data-cp-replies="'.$id.'" data-cp-reply-total="'.$replyCount.'"'.($shown ? '' : ' hidden').'>';
    foreach ($comment['replies'] as $reply) $html.=community_thread_reply($reply,$postId);
    $html.='</ul>';

    $html.='<div class="cp-replies__controls" data-cp-reply-controls="'.$id.'">';
    if ($replyCount>$shown) {
        $html.='<button type="button" class="cp-more" data-cp-more-replies="'.$id.'" data-post="'.$postId.'"'
            .($shown ? ' data-after="'.(int)end($comment['replies'])['id'].'"' : '')
            .' aria-controls="cp-replies-'.$id.'">مشاهدهٔ پاسخ‌های بیشتر ('.fa($replyCount-$shown).')</button>';
    } elseif ($shown) {
        $html.='<button type="button" class="cp-more" data-cp-close-replies="'.$id.'">بستن پاسخ‌های اضافی</button>';
    }
    $html.='</div>';

    if ($viewer!==null) {
        $html.='<details class="cp-reply-form" data-cp-reply-form="'.$id.'">'
            .'<summary class="cp-reply-form__toggle">پاسخ دادن</summary>'
            .'<form action="'.h(url('community/comment-add')).'" method="post" data-cp-form="comment">'
            .'<input type="hidden" name="csrf" value="'.h(csrf()).'">'
            .'<input type="hidden" name="post_id" value="'.$postId.'">'
            .'<input type="hidden" name="parent_id" value="'.$id.'">'
            .'<input type="hidden" name="return_to" value="'.h($returnTo).'">'
            .'<label class="sr-only" for="cp-reply-body-'.$id.'">پاسخ به '.h($comment['author_name']).'</label>'
            .'<textarea id="cp-reply-body-'.$id.'" name="body" rows="2" required minlength="'.COMMUNITY_COMMENT_MIN.'" maxlength="'.COMMUNITY_COMMENT_MAX.'" placeholder="پاسخ خود را برای '.h($comment['author_name']).' بنویسید…"></textarea>'
            .'<div class="cp-reply-form__foot"><span class="cp-hint" data-cp-counter></span>'
            .'<div class="cp-reply-form__buttons"><button type="submit" class="cp-btn cp-btn--primary cp-btn--sm">ارسال پاسخ</button>'
            .'<button type="button" class="cp-btn cp-btn--ghost cp-btn--sm" data-cp-reply-cancel="'.$id.'">لغو</button></div></div>'
            .'<p class="cp-field-error" data-cp-error role="alert"></p></form></details>';
    }

    return $html.'</div></li>';
}

/** The form that writes a new top-level comment. */
function community_thread_compose(array $post, ?array $viewer, string $returnTo): string {
    if ($viewer===null) {
        return '<div class="cp-compose cp-compose--guest"><p>برای نوشتن نظر وارد حساب خود شوید.</p>'
            .'<a class="cp-btn cp-btn--primary" href="'.h(url('login?next='.rawurlencode('community/post/'.(int)$post['id']))).'">ورود به حساب ←</a></div>';
    }
    $name=trim((string)($viewer['name'] ?? ''))!=='' ? (string)$viewer['name'] : 'شما';
    return '<form class="cp-compose" action="'.h(url('community/comment-add')).'" method="post" data-cp-form="comment">'
        .'<input type="hidden" name="csrf" value="'.h(csrf()).'">'
        .'<input type="hidden" name="post_id" value="'.(int)$post['id'].'">'
        .'<input type="hidden" name="parent_id" value="">'
        .'<input type="hidden" name="return_to" value="'.h($returnTo).'">'
        .'<span class="cp-compose__avatar">'.community_thread_avatar($name,(string)($viewer['profile_image'] ?? ''),44,'cp-compose__avatar').'</span>'
        .'<div class="cp-compose__field">'
        .'<label class="sr-only" for="cp-compose-body">نظر شما</label>'
        .'<textarea id="cp-compose-body" name="body" rows="3" required minlength="'.COMMUNITY_COMMENT_MIN.'" maxlength="'.COMMUNITY_COMMENT_MAX.'" placeholder="نظر خود را بنویسید..."></textarea>'
        .'<div class="cp-compose__foot"><span class="cp-hint" data-cp-counter>۰ / '.fa(COMMUNITY_COMMENT_MAX).'</span>'
        .'<button type="submit" class="cp-btn cp-btn--primary" data-cp-submit>ارسال نظر</button></div>'
        .'<p class="cp-field-error" data-cp-error role="alert"></p>'
        .'</div></form>';
}

/**
 * The whole page.
 *
 * `$thread` is one page of comments (with their first replies); `$total` is
 * the number of visible comments under the post, so the header's counter and
 * the "more" control describe the same number.
 */
function community_post_view(array $post, array $thread, ?array $viewer, int $total): string {
    $postId=(int)$post['id'];
    $postIsAdmin=!empty($post['author_is_admin']);
    $profile=$postIsAdmin ? '' : url('member/'.(int)$post['user_id']);
    $returnTo='community/post/'.$postId;
    $level=$post['author_level'] ?? skill_level((int)$post['author_xp']);
    $kindLabel=COMMUNITY_POST_KINDS[$post['kind']] ?? COMMUNITY_POST_KINDS['discussion'];
    $categoryLabel=COMMUNITY_POST_CATEGORIES[$post['category']] ?? COMMUNITY_POST_CATEGORIES['general'];
    $ownPost=$viewer!==null && !$postIsAdmin && (int)$viewer['id']===(int)$post['user_id'];
    $canDeletePost=$viewer!==null && ($ownPost || ($viewer['role'] ?? '')==='admin');
    $imageUrl=community_post_image_url((string)($post['image'] ?? ''));
    $editedAt=trim((string)($post['updated_at'] ?? ''));
    $shown=count($thread['comments']);
    $remaining=max(0,$total-$shown);

    $heart='<svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M20.8 4.6a5.5 5.5 0 0 0-7.8 0L12 5.7l-1.1-1.1a5.5 5.5 0 0 0-7.8 7.8L12 21l8.8-8.6a5.5 5.5 0 0 0 0-7.8Z"/></svg>';
    $commentIcon='<svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M20.5 12a8.5 8.5 0 0 1-12.3 7.6L3.5 20.5l1-4.4A8.5 8.5 0 1 1 20.5 12Z"/></svg>';
    $eyeIcon='<svg viewBox="0 0 24 24" width="20" height="20" fill="none" stroke="currentColor" stroke-width="1.8" aria-hidden="true"><path d="M2.5 12S6 5.8 12 5.8 21.5 12 21.5 12 18 18.2 12 18.2 2.5 12 2.5 12Z"/><circle cx="12" cy="12" r="3"/></svg>';

    $html='<main class="cp-page"><div class="container">'.community_suspension_banner($viewer);
    $html.='<nav class="cp-crumb" aria-label="مسیر صفحه"><a href="'.h(url('community/feed')).'">فید انجمن</a>'
        .'<span aria-hidden="true">/</span><span aria-current="page">'.h($post['title']).'</span></nav>';

    // The post, in its own bubble, with the author beside it.
    $html.='<article class="cp-post'.($postIsAdmin ? ' is-admin' : '').'" aria-labelledby="cp-post-title">'
        .($postIsAdmin
            ? '<span class="cp-post__avatar cp-post__avatar--admin">'.community_thread_avatar($post['author_name'],$post['author_image'],64,'cp-post__avatar').'</span>'
            : '<a class="cp-post__avatar" href="'.h($profile).'" aria-label="پروفایل مهارتی '.h($post['author_name']).'">'
                .community_thread_avatar($post['author_name'],$post['author_image'],64,'cp-post__avatar')
                .'</a>')
        .'<div class="cp-post__bubble">'
        .'<header class="cp-post__meta">'
        .'<div class="cp-post__identity">'
        .($postIsAdmin
            ? '<span class="cp-post__author">'.h($post['author_name']).'</span><span class="cp-admin-badge">مدیریت</span>'
            : '<a class="cp-post__author" href="'.h($profile).'">'.h($post['author_name']).'</a><span class="cp-post__level">سطح '.fa($level['level']).'</span>'
                .(($viewer!==null && !$ownPost)
                    ? '<span class="cp-post__follow">'.follow_button(['id'=>(int)$post['user_id'],'name'=>$post['author_name'],'following'=>!empty($post['following'])],$viewer,$returnTo,'sm').'</span>'
                    : ''))
        .'</div>'
        .'<div class="cp-post__facts"><time datetime="'.h(str_replace(' ','T',$post['created_at']).'Z').'">'.h(jdate($post['created_at'])).'</time>'
        .($editedAt!=='' ? '<span class="cp-post__edited" title="'.h(jdate($editedAt)).'">ویرایش‌شده</span>' : '')
        .'<span class="cp-post__kind'.($post['kind']==='question' ? ' is-question' : '').'">'.h($kindLabel).'</span>'
        .'<span class="cp-post__category">'.h($categoryLabel).'</span></div>'
        .'</header>'
        .'<h1 class="cp-post__title" id="cp-post-title">'.h($post['title']).'</h1>'
        .'<div class="cp-post__body">'.nl2br(h($post['body'])).'</div>'
        .($imageUrl!==null ? '<figure class="cp-post__figure"><img src="'.h($imageUrl).'" alt="تصویر پست" loading="lazy" decoding="async"></figure>' : '')
        .'<footer class="cp-post__actions">';

    if ($viewer!==null) {
        $html.='<form class="cp-like" action="'.h(url('community/react')).'" method="post" data-cp-form="like">'
            .'<input type="hidden" name="csrf" value="'.h(csrf()).'">'
            .'<input type="hidden" name="post_id" value="'.$postId.'">'
            .'<input type="hidden" name="kind" value="like">'
            .'<input type="hidden" name="active" value="'.($post['liked'] ? '0' : '1').'">'
            .'<input type="hidden" name="return_to" value="'.h($returnTo).'">'
            .'<button type="submit" class="cp-action cp-action--like'.($post['liked'] ? ' is-liked' : '').'" aria-pressed="'.($post['liked'] ? 'true' : 'false').'">'
            .$heart.'<span data-cp-like-count>'.fa($post['likes']).'</span></button></form>';
    } else {
        $html.='<a class="cp-action cp-action--like" href="'.h(url('login')).'">'.$heart.'<span>'.fa($post['likes']).'</span></a>';
    }
    $html.='<a class="cp-action cp-action--comment" href="#cp-comments" aria-label="رفتن به بخش نظرات">'.$commentIcon.'<span data-cp-comment-count>'.fa($total).'</span></a>'
        .($post['views']>0 ? '<span class="cp-action cp-action--views">'.$eyeIcon.'<span>'.fa($post['views']).'</span></span>' : '')
        .'<a class="cp-action cp-action--jump" href="#cp-comments">رفتن به نظرات ←</a>';

    if ($ownPost) {
        $html.='<a class="cp-action cp-action--edit" href="'.h(url('community/post/'.$postId.'/edit')).'" data-cp-edit-toggle>ویرایش</a>';
    }
    if ($canDeletePost) {
        // The link is the no-script path: it opens a real confirmation page.
        // The script turns the same click into the dialog below.
        $html.='<a class="cp-action cp-action--danger" href="'.h(url('community/post/'.$postId.'/delete')).'" data-cp-delete-open>حذف پست</a>';
    }
    // Reporting is offered to a signed-in reader on somebody else's post, and
    // never on a post written by the management account.
    if ($viewer!==null && !$ownPost && !$postIsAdmin) {
        $html.='<div class="cp-post__report">'.community_report_control('post',$postId,$postId,$returnTo).'</div>';
    }
    $html.='</footer></div></article>';

    // The author's edit form, in place: the post page never needs a reload to
    // save an edit. It posts to the same service as the full edit page.
    if ($ownPost) {
        $html.='<form class="cp-post-edit" action="'.h(url('community/post-update')).'" method="post" enctype="multipart/form-data" data-cp-form="post-edit" hidden>'
            .'<input type="hidden" name="csrf" value="'.h(csrf()).'">'
            .'<input type="hidden" name="post_id" value="'.$postId.'">'
            .'<input type="hidden" name="return_to" value="community/post/'.$postId.'">'
            .'<div class="cp-post-edit__head"><h2>ویرایش پست</h2><a class="cp-post-edit__page" href="'.h(url('community/post/'.$postId.'/edit')).'">باز کردن صفحهٔ کامل ویرایش ←</a></div>'
            .community_compose_fields($post,[],true,$viewer)
            .'<div class="cp-post-edit__actions"><button type="submit" class="cp-btn cp-btn--primary" data-cp-submit>ذخیرهٔ تغییرات</button>'
            .'<button type="button" class="cp-btn cp-btn--ghost" data-cp-edit-cancel>لغو</button></div>'
            .'<p class="cp-field-error" data-cp-error role="alert"></p></form>';
    }

    if ($canDeletePost) {
        $html.='<dialog class="cp-dialog" data-cp-delete-dialog aria-labelledby="cp-delete-title">'
            .'<div class="cp-dialog__body"><h2 id="cp-delete-title">حذف محتوا</h2>'
            .'<p class="cp-dialog__question">از حذف این محتوا مطمئن هستید؟</p>'
            .'<p class="cp-dialog__name">«'.h($post['title']).'»</p>'
            .'<form action="'.h(url('community/delete')).'" method="post">'
            .'<input type="hidden" name="csrf" value="'.h(csrf()).'">'
            .'<input type="hidden" name="post_id" value="'.$postId.'">'
            .'<input type="hidden" name="return_to" value="community/feed">'
            .'<input type="hidden" name="confirm" value="delete">'
            .'<div class="cp-dialog__actions"><button type="submit" class="cp-btn cp-btn--danger cp-btn--block">حذف محتوا</button>'
            .'<button type="button" class="cp-btn cp-btn--ghost cp-btn--block" data-cp-delete-cancel>لغو</button></div></form></div></dialog>';
    }

    // One confirmation dialog for every comment on the page: the delete button
    // names the comment, the dialog posts the same form the server already
    // validates.
    if ($viewer!==null) {
        $html.='<dialog class="cp-dialog" data-cp-comment-dialog aria-labelledby="cp-comment-delete-title">'
            .'<div class="cp-dialog__body"><h2 id="cp-comment-delete-title">حذف محتوا</h2>'
            .'<p class="cp-dialog__question">از حذف این محتوا مطمئن هستید؟</p>'
            .'<form action="'.h(url('community/comment-delete')).'" method="post" data-cp-form="delete">'
            .'<input type="hidden" name="csrf" value="'.h(csrf()).'">'
            .'<input type="hidden" name="comment_id" value="">'
            .'<input type="hidden" name="post_id" value="'.$postId.'">'
            .'<input type="hidden" name="confirm" value="delete">'
            .'<div class="cp-dialog__actions"><button type="submit" class="cp-btn cp-btn--danger cp-btn--block">حذف محتوا</button>'
            .'<button type="button" class="cp-btn cp-btn--ghost cp-btn--block" data-cp-comment-cancel>لغو</button></div>'
            .'<p class="cp-field-error" data-cp-error role="alert"></p></form></div></dialog>';
    }

    // The comment section.
    $html.='<section class="cp-comments" id="cp-comments" aria-labelledby="cp-comments-title">'
        .'<header class="cp-comments__head"><h2 id="cp-comments-title">نظرات و پاسخ‌ها</h2>'
        .'<span class="cp-comments__count" data-cp-total>'.fa($total).' نظر</span></header>'
        .community_thread_compose($post,$viewer,$returnTo)
        .'<div class="cp-toast" data-cp-toast role="status" aria-live="polite" hidden></div>';

    $html.='<ol class="cp-thread" data-cp-thread data-cp-post="'.$postId.'" data-cp-total-count="'.$total.'" data-cp-initial-count="'.COMMUNITY_COMMENTS_INITIAL.'">';

    // Initial comments are already server-rendered: the page never opens on a
    // skeleton, and a reader without JavaScript sees the same conversation.
    foreach ($thread['comments'] as $comment) $html.=community_thread_comment($comment,$postId,$viewer,$returnTo);

    $html.='</ol>';

    if (!$total) {
        $html.='<div class="cp-empty" data-cp-empty><span class="cp-empty__mark" aria-hidden="true">◇</span>'
            .'<h3>هنوز گفت‌وگویی برای این پست ثبت نشده است</h3>'
            .'<p>اولین نفر باش و نظرت را بنویس.</p></div>';
    } elseif ($remaining>0) {
        $html.='<div class="cp-more-wrap" data-cp-more-wrap>'
            .'<button type="button" class="cp-more cp-more--block" data-cp-more-comments data-post="'.$postId.'"'
            .($shown ? ' data-after="'.(int)end($thread['comments'])['id'].'"' : '')
            .' data-remaining="'.$remaining.'" aria-controls="cp-thread">مشاهدهٔ بقیهٔ کامنت‌ها ('.fa($remaining).')</button></div>';
    } elseif ($shown>COMMUNITY_COMMENTS_INITIAL) {
        $html.='<div class="cp-more-wrap" data-cp-more-wrap>'
            .'<button type="button" class="cp-more cp-more--block" data-cp-close-comments>بستن کامنت‌های اضافی</button></div>';
    }

    $html.='<p class="cp-loading" data-cp-loading hidden>در حال دریافت…</p>'
        .'<p class="cp-thread-error" data-cp-thread-error role="alert" hidden></p>'
        .'</section></div></main>';
    return $html;
}

/** The screen a missing or hidden post answers with: a 404, never a blank page. */
function community_post_missing_view(): string {
    return '<main class="cp-page"><div class="container"><div class="cp-missing">'
        .'<span class="cp-missing__mark" aria-hidden="true">◇</span>'
        .'<h1>این پست پیدا نشد</h1>'
        .'<p>ممکن است حذف شده باشد یا نشانی آن درست نباشد.</p>'
        .'<a class="cp-btn cp-btn--primary" href="'.h(url('community/feed')).'">بازگشت به فید انجمن ←</a>'
        .'</div></div></main>';
}
