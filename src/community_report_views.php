<?php
declare(strict_types=1);

// The report control and the suspension notice are shared by every community
// surface; requiring them here keeps a view file usable on its own.
require_once __DIR__.'/community_rules.php';
require_once __DIR__.'/community_moderation.php';

/*
 * The member-facing moderation surfaces: the report control every post and
 * comment carries, the public rules page, and the notice a suspended member
 * reads. Presentation only — the categories come from community_moderation.php
 * and the writes go through the same service the panel uses.
 */

/**
 * One report control: a button that opens the report dialog.
 *
 * The dialog is the normal path — one large, centred card with the reason, a
 * short note and the privacy line. The same form is repeated inside
 * <noscript>, so a reader without script still reports through the same
 * endpoint; the script never owns a rule the server does not also apply.
 */
function community_report_control(string $contentType,int $contentId,int $postId,string $returnTo,string $class=''): string {
    $formId='cr-report-'.$contentType.'-'.$contentId;
    $options='<option value="">دلیل گزارش را انتخاب کنید</option>';
    foreach (community_report_reasons() as $code=>$reason) {
        $options.='<option value="'.h($code).'">'.h($reason['label']).'</option>';
    }
    $fields='<input type="hidden" name="csrf" value="'.h(csrf()).'">'
        .'<input type="hidden" name="content_type" value="'.h($contentType).'">'
        .'<input type="hidden" name="content_id" value="'.$contentId.'">'
        .'<input type="hidden" name="post_id" value="'.$postId.'">'
        .'<input type="hidden" name="return_to" value="'.h($returnTo).'">'
        .'<label class="cr-report__field"><span>دلیل گزارش</span>'
        .'<select name="reason" required>'.$options.'</select></label>'
        .'<label class="cr-report__field"><span>توضیحات تکمیلی (اختیاری)</span>'
        .'<textarea name="note" rows="3" maxlength="'.COMMUNITY_REPORT_NOTE_MAX.'" placeholder="اگر جزئیات بیشتری به بررسی کمک می‌کند، اینجا بنویسید."></textarea></label>'
        .'<p class="cr-report__privacy">هویت شما برای نویسندهٔ محتوا نمایش داده نمی‌شود. '
        .'<a href="'.h(url('community/rules')).'" target="_blank" rel="noopener">قوانین انجمن</a></p>';

    $flagIcon='<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 21V4"/><path d="M4 4h11l-1.2 3.6L20 11H4"/></svg>';
    $html='<button type="button" class="cr-report__toggle'.($class!==''?' '.h($class):'').'" data-cr-open="'.h($formId).'">'
        .$flagIcon.'<span>گزارش محتوا</span></button>';
    $html.='<dialog class="cr-dialog" id="'.h($formId).'-dialog" data-cr-dialog="'.h($formId).'" aria-labelledby="'.h($formId).'-title">'
        .'<div class="cr-dialog__body"><h2 id="'.h($formId).'-title">گزارش محتوا</h2>'
        .'<p class="cr-dialog__lead">چرا این محتوا را گزارش می‌کنید؟ گزارش شما محرمانه بررسی می‌شود.</p>'
        .'<form class="cr-report__form" id="'.h($formId).'" action="'.h(url('community/report')).'" method="post">'
        .$fields
        .'<div class="cr-report__actions"><button type="submit" class="cp-btn cp-btn--primary">ثبت گزارش</button>'
        .'<button type="button" class="cp-btn cp-btn--ghost" data-cr-cancel>لغو</button></div>'
        .'</form></div></dialog>';
    $html.='<noscript><details class="cr-report"><summary class="cr-report__toggle">گزارش محتوا</summary>'
        .'<form class="cr-report__form" action="'.h(url('community/report')).'" method="post">'.$fields
        .'<div class="cr-report__actions"><button type="submit" class="cp-btn cp-btn--primary cp-btn--sm">ثبت گزارش</button></div>'
        .'</form></details></noscript>';
    return $html;
}

/** The public rules page. It reads the same single source the panel does. */
function community_rules_view(): string {
    $items='';
    foreach (community_rules() as $index=>$rule) {
        $items.='<li class="cp-rule"><span class="cp-rule__num" aria-hidden="true">'.fa($index+1).'</span>'
            .'<p class="cp-rule__text">'.h($rule).'</p></li>';
    }
    return '<main class="cp-page"><div class="container">'
        .'<nav class="cp-crumb" aria-label="مسیر صفحه"><a href="'.h(url('community/feed')).'">فید انجمن</a>'
        .'<span aria-hidden="true">/</span><span aria-current="page">قوانین انجمن</span></nav>'
        .'<section class="cp-rules-card" aria-labelledby="cp-rules-title">'
        .'<header class="cp-rules-card__head"><span class="eyebrow">مشارکت محترمانه</span>'
        .'<h1 id="cp-rules-title">قوانین انجمن Noventix</h1>'
        .'<p>این قوانین برای همهٔ اعضا یکسان است. محتوایی که یکی از این بندها را نقض کند، پس از بررسی تیم مدیریت مخفی یا حذف می‌شود و ممکن است به اخطار یا تعلیق موقت حساب منجر شود.</p></header>'
        .'<ol class="cp-rules">'.$items.'</ol>'
        .'<p class="cp-rules-card__foot">برای گزارش محتوای نامناسب، از دکمهٔ «گزارش محتوا» در همان پست یا نظر استفاده کنید. '
        .'<a class="cp-btn cp-btn--ghost cp-btn--sm" href="'.h(url('community/feed')).'">بازگشت به فید انجمن</a></p>'
        .'</section></div></main>';
}

/**
 * The notice a suspended member sees in their own account. It states the public
 * reason and the dates and nothing about who reported what.
 */
function community_suspension_banner(?array $viewer): string {
    if ($viewer===null) return '';
    $notice=community_suspension_notice((int)$viewer['id']);
    if ($notice===null) return '';
    $until=$notice['ends_at']!==null ? h(jdate($notice['ends_at'])) : 'نامشخص';
    return '<div class="cr-suspension" role="status">'
        .'<span class="cr-suspension__icon" aria-hidden="true">!</span>'
        .'<div><strong>حساب شما تعلیق شده است.</strong>'
        .'<p>دلیل: '.h($notice['reason']).'</p>'
        .'<p>زمان پایان تعلیق: '.$until.' — تا آن زمان امکان انتشار پست، ارسال نظر، دنبال کردن و پسندیدن محتوا را ندارید. '
        .'اطلاعات و محتوای قبلی شما حذف نشده است.</p>'
        .'<p><a href="'.h(url('community/rules')).'">قوانین انجمن</a></p></div></div>';
}

/**
 * The member's own moderation history: every warning and every suspension,
 * with the public reason and the dates. It is read from the same rows the panel
 * writes, and it never names the reporter or carries an internal note.
 */
function community_notices_view(array $viewer): string {
    $userId=(int)$viewer['id'];
    $warnings=q('SELECT id,category,reason,created_at,read_at FROM community_warnings WHERE user_id=? ORDER BY id DESC LIMIT 50',[$userId])->fetchAll();
    $suspensions=q('SELECT id,category,reason,starts_at,ends_at,lifted_at,lift_reason FROM community_suspensions WHERE user_id=? ORDER BY id DESC LIMIT 50',[$userId])->fetchAll();

    $html='<main class="cp-page"><div class="container">'
        .'<nav class="cp-crumb" aria-label="مسیر صفحه"><a href="'.h(url('dashboard')).'">پنل</a>'
        .'<span aria-hidden="true">/</span><span aria-current="page">اعلان‌های مدیریتی</span></nav>'
        .'<header class="cp-rules-card__head"><span class="eyebrow">حساب من</span>'
        .'<h1>اعلان‌های مدیریتی</h1>'
        .'<p>اخطارها و سابقهٔ تعلیق حساب شما، همراه با دلیل و زمان. برای آشنایی با قواعد، <a href="'.h(url('community/rules')).'">قوانین انجمن</a> را ببینید.</p></header>';

    $html.='<section class="cr-notices" aria-labelledby="cr-notices-susp"><h2 id="cr-notices-susp">تعلیق حساب</h2>';
    if (!$suspensions) {
        $html.='<p class="cr-notices__empty">هیچ سابقهٔ تعلیقی برای حساب شما ثبت نشده است.</p>';
    } else {
        $html.='<ul class="cr-notices__list">';
        foreach ($suspensions as $row) {
            $state=community_suspension_state($row);
            $label=community_suspension_state_label($state);
            $html.='<li class="cr-notice"><header class="cr-notice__head">'
                .community_badge($label['label'],$label['tone'])
                .'<time datetime="'.h(str_replace(' ','T',(string)$row['starts_at']).'Z').'">'.h(jdate((string)$row['starts_at'])).'</time></header>'
                .'<p class="cr-notice__reason">دلیل: '.h((string)$row['reason']).'</p>'
                .'<p class="cr-notice__meta">پایان تعلیق: '.h($row['ends_at']!==null ? jdate((string)$row['ends_at']) : 'نامشخص').'</p>';
            if ($row['lifted_at']!==null) {
                $html.='<p class="cr-notice__meta">رفع تعلیق: '.h(jdate((string)$row['lifted_at']))
                    .($row['lift_reason']!==null && trim((string)$row['lift_reason'])!=='' ? ' — '.h((string)$row['lift_reason']) : '').'</p>';
            }
            $html.='</li>';
        }
        $html.='</ul>';
    }
    $html.='</section>';

    $html.='<section class="cr-notices" aria-labelledby="cr-notices-warn"><h2 id="cr-notices-warn">اخطارها</h2>';
    if (!$warnings) {
        $html.='<p class="cr-notices__empty">اخطاری برای حساب شما صادر نشده است.</p>';
    } else {
        $html.='<ul class="cr-notices__list">';
        foreach ($warnings as $row) {
            $html.='<li class="cr-notice'.($row['read_at']===null ? ' is-unread' : '').'">'
                .'<header class="cr-notice__head">'
                .'<span class="cr-notice__cat">'.h(community_report_reason_label((string)$row['category'])).'</span>'
                .'<time datetime="'.h(str_replace(' ','T',(string)$row['created_at']).'Z').'">'.h(jdate((string)$row['created_at'])).'</time></header>'
                .'<p class="cr-notice__reason">'.h((string)$row['reason']).'</p></li>';
        }
        $html.='</ul>';
    }
    $html.='</section></div></main>';
    return $html;
}

/** A badge for the public pages; the panel's badge helper is panel-only. */
function community_badge(string $label,string $tone='neutral'): string {
    return '<span class="cr-badge cr-badge--'.h($tone).'">'.h($label).'</span>';
}
