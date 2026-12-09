<?php
declare(strict_types=1);

/**
 * The composer's presentation: the create page, the edit page and the inline
 * edit on the post page share one set of fields, so a limit or a message can
 * never say two different things in two places.
 *
 * The author strip and every default come from the session's own account; the
 * form never asks the browser who is publishing.
 */

/** The small avatar used in the author strip, without loading another file. */
function community_compose_avatar(?array $viewer, int $size=48): string {
    $name=trim((string)($viewer['name'] ?? ''))!=='' ? (string)$viewer['name'] : 'عضو';
    $image=community_feed_avatar_url((string)($viewer['profile_image'] ?? ''));
    $style='inline-size:'.$size.'px;block-size:'.$size.'px;';
    if ($image!==null) {
        return '<span class="cq-avatar" style="'.$style.'"><img src="'.h($image).'" alt="" width="'.$size.'" height="'.$size.'" loading="lazy" decoding="async"></span>';
    }
    return '<span class="cq-avatar" style="'.$style.'" aria-hidden="true">'.h(mb_substr($name,0,1)).'</span>';
}

/**
 * The form's fields.
 *
 * `$values` is what the author typed (or the stored row when an edit opens);
 * `$errors` maps a field name to its message. The two choices are rendered
 * from the same constants the service validates, so an option cannot exist in
 * the form and be refused by the server.
 */
function community_compose_fields(array $values, array $errors, bool $edit, ?array $viewer): string {
    $title=(string)($values['title'] ?? '');
    $body=(string)($values['body'] ?? '');
    $kind=(string)($values['kind'] ?? 'discussion');
    if (!isset(COMMUNITY_POST_KINDS[$kind])) $kind='discussion';
    $category=(string)($values['category'] ?? 'general');
    if (!isset(COMMUNITY_POST_CATEGORIES[$category])) $category='general';
    $storedImage=(string)($values['image'] ?? '');
    $imageUrl=community_post_image_url($storedImage);
    $error=static fn(string $field): string => isset($errors[$field])
        ? '<span class="cq-field__error" id="cq-'.$field.'-error" role="alert">'.h($errors[$field]).'</span>'
        : '';
    $invalid=static fn(string $field): string => isset($errors[$field]) ? ' aria-invalid="true" aria-describedby="cq-'.$field.'-error"' : '';

    $html='<div class="cq-author">'.community_compose_avatar($viewer,48)
        .'<div class="cq-author__copy"><strong>'.h(trim((string)($viewer['name'] ?? ''))!=='' ? (string)$viewer['name'] : 'عضو Noventix').'</strong>'
        .'<span>'.($edit ? 'در حال ویرایش پستی که خودت نوشته‌ای' : 'در حال انتشار به عنوان همین حساب').'</span></div></div>';

    $html.='<label class="cq-field" for="cq-title"><span class="cq-field__label">عنوان پست</span>'
        .'<input class="cq-input" id="cq-title" name="title" type="text" value="'.h($title).'"'
        .' required minlength="'.COMMUNITY_POST_TITLE_MIN.'" maxlength="'.COMMUNITY_POST_TITLE_MAX.'"'
        .' placeholder="در یک جمله بگو موضوع چیست" autocomplete="off" data-cq-title'.$invalid('title').'>'
        .'<span class="cq-field__hint">بین '.fa(COMMUNITY_POST_TITLE_MIN).' تا '.fa(COMMUNITY_POST_TITLE_MAX).' نویسه · '
        .'<span data-cq-count-for="title">'.fa(mb_strlen($title)).'</span>/'.fa(COMMUNITY_POST_TITLE_MAX).'</span>'
        .$error('title').'</label>';

    $html.='<fieldset class="cq-field cq-kinds"><legend class="cq-field__label">نوع پست</legend><div class="cq-kinds__row">';
    foreach (COMMUNITY_POST_KINDS as $key=>$label) {
        $html.='<label class="cq-kind'.($kind===$key ? ' is-active' : '').'"><input type="radio" name="kind" value="'.h($key).'"'.($kind===$key ? ' checked' : '').'>'
            .'<span>'.h($label).'</span></label>';
    }
    $html.='</div>'.$error('kind').'</fieldset>';

    $html.='<label class="cq-field" for="cq-category"><span class="cq-field__label">موضوع</span>'
        .'<select class="cq-input cq-select" id="cq-category" name="category" data-cq-category'.$invalid('category').'>';
    foreach (COMMUNITY_POST_CATEGORIES as $key=>$label) {
        $html.='<option value="'.h($key).'"'.($category===$key ? ' selected' : '').'>'.h($label).'</option>';
    }
    $html.='</select><span class="cq-field__hint">موضوع را از فهرست موجود انتخاب کن تا پست در فید درست دیده شود.</span>'.$error('category').'</label>';

    $html.='<label class="cq-field" for="cq-body"><span class="cq-field__label">متن پست</span>'
        .'<textarea class="cq-input cq-textarea" id="cq-body" name="body" rows="'.($edit ? 12 : 10).'"'
        .' required minlength="'.COMMUNITY_POST_BODY_MIN.'" maxlength="'.COMMUNITY_POST_BODY_MAX.'"'
        .' placeholder="تجربه، پرسش یا توضیح خودت را کامل بنویس…" data-cq-body'.$invalid('body').'>'.h($body).'</textarea>'
        .'<span class="cq-field__hint">چندخطی نوشتن آزاد است · <span data-cq-count-for="body">'.fa(mb_strlen($body)).'</span>/'.fa(COMMUNITY_POST_BODY_MAX).'</span>'
        .$error('body').'</label>';

    $html.='<div class="cq-field cq-image"><label class="cq-field__label" for="cq-image">تصویر پست <small>(اختیاری)</small></label>';
    if ($imageUrl!==null) {
        $html.='<div class="cq-image__current"><img src="'.h($imageUrl).'" alt="تصویر فعلی پست" width="120" height="90" loading="lazy">'
            .'<label class="cq-image__remove"><input type="checkbox" name="remove_image" value="1"> حذف تصویر فعلی</label></div>';
    }
    $html.='<input class="cq-file" type="file" id="cq-image" name="image" accept="image/jpeg,image/png,image/webp" data-cq-image>'
        .'<span class="cq-field__hint">یک تصویر JPG، PNG یا WebP تا ۲ مگابایت. <span data-cq-image-name></span></span>'
        .$error('image').'</div>';

    return $html;
}

/** The composer page: create when `$post` is null, edit otherwise. */
function community_compose_view(?array $post, ?array $viewer, array $values, array $errors, string $message='', int $status=200): string {
    $edit=$post!==null;
    $postId=$edit ? (int)$post['id'] : 0;
    $action=$edit ? 'community/post-update' : 'community/create';
    $cancel=$edit ? 'community/post/'.$postId : 'community/feed';
    $errorCount=count($errors);
    $html='<main class="cq-page"><div class="container cq-shell">';
    $html.='<nav class="cq-crumb" aria-label="مسیر صفحه"><a href="'.h(url('community/feed')).'">فید انجمن</a>'
        .'<span aria-hidden="true">/</span><span aria-current="page">'.($edit ? 'ویرایش پست' : 'ایجاد پست جدید').'</span></nav>';
    $html.='<header class="cq-head"><span class="cq-eyebrow">'.($edit ? 'مدیریت پست' : 'انجمن Noventix').'</span>'
        .'<h1>'.($edit ? 'ویرایش پست' : 'ایجاد پست جدید').'</h1>'
        .'<p>'.($edit ? 'تغییرات پس از ذخیره در فید، پروفایل و صفحهٔ پست دیده می‌شوند.' : 'تجربه، پرسش یا ایده‌ات را با جامعهٔ یادگیرندگان به اشتراک بگذار.').'</p></header>';
    $html.='<div class="cq-grid"><form class="cq-form" action="'.h(url($action)).'" method="post" enctype="multipart/form-data" data-cq-form'.($status===422 || $status===429 ? ' data-cq-invalid' : '').'>'
        .'<input type="hidden" name="csrf" value="'.h(csrf()).'">'
        .($edit
            ? '<input type="hidden" name="post_id" value="'.$postId.'">'
            : '<input type="hidden" name="request_key" value="'.h(bin2hex(random_bytes(16))).'">');
    if ($message!=='') {
        $html.='<div class="cq-alert" role="alert"><strong>'.($errorCount ? 'پست منتشر نشد' : 'توجه').'</strong><span>'.h($message).'</span></div>';
    }
    $html.=community_compose_fields($values,$errors,$edit,$viewer);
    $html.='<div class="cq-actions"><button type="submit" class="cq-submit" data-cq-submit>'.($edit ? 'ذخیرهٔ تغییرات' : 'انتشار پست').'</button>'
        .'<a class="cq-cancel" href="'.h(url($cancel)).'">لغو</a></div>'
        .'<p class="cq-status" data-cq-status role="status" aria-live="polite" hidden></p></form>';
    $html.='<aside class="cq-guide" aria-labelledby="cq-guide-title"><h2 id="cq-guide-title">پیش از انتشار</h2><ul>';
    foreach ([
        'عنوان روشن و مرتبط با موضوع انتخاب کن.',
        'متن را کامل و قابل‌فهم بنویس تا پاسخ درست بگیری.',
        'از انتشار محتوای توهین‌آمیز یا آزاردهنده خودداری کن.',
        'اطلاعات شخصی خودت یا دیگران را منتشر نکن.',
        'قوانین انجمن را رعایت کن؛ محتوای عمومی برای همهٔ اعضا دیده می‌شود.',
    ] as $rule) $html.='<li>'.h($rule).'</li>';
    $html.='</ul><a class="cq-guide__link" href="'.h(url('terms').'#community').'">خواندن قوانین کامل انجمن ←</a>'
        .'<p class="cq-guide__note">محدودیت‌ها: عنوان '.fa(COMMUNITY_POST_TITLE_MIN).' تا '.fa(COMMUNITY_POST_TITLE_MAX).' نویسه، متن تا '.fa(COMMUNITY_POST_BODY_MAX).' نویسه، یک تصویر تا ۲ مگابایت.</p></aside></div>';
    return $html.'</div></main>';
}

/** The screen a refused edit or a removed post answers with. */
function community_compose_error_view(string $title, string $message, string $href, string $label): string {
    return '<main class="cq-page"><div class="container cq-narrow"><div class="cq-error">'
        .'<span class="cq-error__mark" aria-hidden="true">◇</span><h1>'.h($title).'</h1><p>'.h($message).'</p>'
        .'<a class="cq-submit" href="'.h(url($href)).'">'.h($label).' ←</a></div></div></main>';
}

/** The confirmation screen a delete link opens; the dialog reuses its copy. */
function community_post_delete_confirm_view(array $post): string {
    $id=(int)$post['id'];
    return '<main class="cq-page"><div class="container cq-narrow"><div class="cq-confirm">'
        .'<span class="cq-error__mark" aria-hidden="true">◇</span><h1>حذف پست</h1>'
        .'<p class="cq-confirm__title">«'.h($post['title']).'»</p>'
        .'<p>این پست از فید انجمن، فید دنبال‌شده‌ها و پروفایل شما حذف می‌شود. نظرات و پاسخ‌های آن برای حفظ گفت‌وگو در سامانه می‌مانند، اما پست دیگر برای اعضا نمایش داده نمی‌شود.</p>'
        .'<form class="cq-confirm__form" action="'.h(url('community/delete')).'" method="post">'
        .'<input type="hidden" name="csrf" value="'.h(csrf()).'">'
        .'<input type="hidden" name="post_id" value="'.$id.'">'
        .'<input type="hidden" name="return_to" value="community/feed">'
        .'<input type="hidden" name="confirm" value="delete">'
        .'<button type="submit" class="cq-submit cq-submit--danger">حذف پست</button>'
        .'<a class="cq-cancel" href="'.h(url('community/post/'.$id)).'">لغو و بازگشت به پست</a></form></div></div></main>';
}
