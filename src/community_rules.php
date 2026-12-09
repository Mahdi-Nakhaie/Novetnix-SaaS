<?php
declare(strict_types=1);

/**
 * The community's rules, in one place.
 *
 * The panel shows them, and the list is the only copy of the wording: a page
 * that needs to state a rule reads it from here instead of repeating a
 * sentence that can drift from this one. The order is the order a reader
 * meets them, so the numbering the admin page prints is this array's order.
 *
 * A rule is a title and the sentence under it. Editing the wording is editing
 * this file; there is no second source and no per-page override.
 */

const COMMUNITY_RULES = [
    'احترام به سایر اعضا الزامی است.',
    'توهین، ناسزا، تهدید و آزار کاربران ممنوع است.',
    'انتشار محتوای نامرتبط و Spam ممنوع است.',
    'انتشار اطلاعات شخصی خود یا دیگران بدون رضایت ممنوع است.',
    'محتوای غیرقانونی یا آسیب‌زا ممنوع است.',
    'سرقت محتوا و جعل هویت ممنوع است.',
    'نقد و مخالفت باید محترمانه و سازنده باشد.',
    'کاربران باید از انتشار محتوای گمراه‌کننده و تبلیغات نامرتبط خودداری کنند.',
];

function community_rules(): array {
    return COMMUNITY_RULES;
}
