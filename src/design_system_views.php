<?php
declare(strict_types=1);

/* A live specimen sheet for the design system.
   It is reachable only by an administrator, and it renders every primitive in
   its states so a change to a token can be checked against real markup rather
   than trusted from the stylesheet. Nothing here is wired to product data. */

function ds_swatch(string $name, string $token, string $hex): void {
    echo '<div class="nv-metric"><span class="nv-metric__label">'.h($name).'</span>'
        .'<span class="nv-metric__value" style="font-size:.9rem" dir="ltr">'.h($hex).'</span>'
        .'<span class="nv-metric__note" dir="ltr">var('.h($token).')</span></div>';
}

function ds_section(string $id, string $title, string $lead): void {
    echo '<section class="nv-card" id="'.h($id).'" aria-labelledby="'.h($id).'-title">'
        .'<div class="nv-card__head"><h2 class="nv-card__title" id="'.h($id).'-title">'.h($title).'</h2></div>'
        .'<p class="nv-card__body">'.h($lead).'</p>';
}

function ds_showcase(): void {
    echo '<section class="nv-card" aria-labelledby="ds-intro-title">'
        .'<div class="nv-card__head"><h2 class="nv-card__title" id="ds-intro-title">سیستم طراحی NOVENTIX</h2>'
        .'<span class="nv-badge nv-badge--brand">نسخهٔ ۱</span></div>'
        .'<p class="nv-card__body">این صفحه فقط برای بازبینی است: هر جزء طراحی در همهٔ حالت‌هایش اینجاست تا تغییر یک توکن در همین صفحه سنجیده شود. هیچ دادهٔ محصولی در آن استفاده نشده و برای کاربران عادی باز نیست.</p>'
        .'<div class="nv-row"><button type="button" class="nv-btn nv-btn--secondary nv-btn--sm" data-ds-theme data-theme-value="light">تم روشن</button>'
        .'<button type="button" class="nv-btn nv-btn--secondary nv-btn--sm" data-ds-theme data-theme-value="dark">تم تیره</button>'
        .'<span class="nv-badge">تم انتخابی فقط روی همین صفحه اعمال می‌شود</span></div></section>';

    ds_section('ds-color', 'رنگ‌ها', 'چهار رنگ برند ثابت‌اند؛ بقیه نقش‌های معنایی از آن‌ها ساخته شده‌اند و مستقیم در هیچ جزئی نوشته نمی‌شوند.');
    echo '<div class="nv-grid-auto">';
    ds_swatch('بنفش برند', '--nv-purple', '#6A0DAD');
    ds_swatch('خاکستری آبی', '--nv-slate', '#708090');
    ds_swatch('طلایی', '--nv-gold', '#B8860B');
    ds_swatch('زمینهٔ روشن', '--nv-bg', '#F5F5F5');
    echo '</div><div class="nv-row" style="margin-block-start:var(--nv-s4)">'
        .'<span class="nv-badge nv-badge--success"><span class="nv-badge__dot"></span>موفق</span>'
        .'<span class="nv-badge nv-badge--warning"><span class="nv-badge__dot"></span>هشدار</span>'
        .'<span class="nv-badge nv-badge--danger"><span class="nv-badge__dot"></span>خطا</span>'
        .'<span class="nv-badge nv-badge--info"><span class="nv-badge__dot"></span>اطلاع</span>'
        .'<span class="nv-badge nv-badge--gold">ویژه</span>'
        .'<span class="nv-badge">خنثی</span></div></section>';

    ds_section('ds-type', 'تایپوگرافی', 'متن فارسی با Vazirmatn، متن لاتین و اعداد با Inter و کد با JetBrains Mono. اندازه‌ها از توکن می‌آیند.');
    echo '<div class="nv-stack">'
        .'<p class="nv-type-h1" style="margin:0">عنوان صفحهٔ نمونه</p>'
        .'<p class="nv-type-h2" style="margin:0">عنوان بخش</p>'
        .'<p class="nv-type-h3" style="margin:0">عنوان کارت</p>'
        .'<p class="nv-type-body nv-measure" style="margin:0">متن بدنهٔ فارسی با اندازهٔ خوانا و فاصلهٔ خط مناسب؛ جمله‌ای که نقش متن توضیحی را نشان می‌دهد و در عرض کنترل‌شده می‌ماند.</p>'
        .'<p class="nv-type-caption" style="margin:0">توضیح کوچک یا فراداده</p>'
        .'<p class="nv-type-code" style="margin:0">python -c "print(21 * 2)"</p>'
        .'<p class="nv-type-body" style="margin:0" dir="ltr"><code>noventix.ir/dashboard/workspace</code> یک شناسهٔ LTR در متن فارسی است.</p>'
        .'</div></section>';

    ds_section('ds-buttons', 'دکمه‌ها', 'پنج گونه، سه اندازه، و حالت‌های تعاملی؛ در هر ناحیه فقط یک دکمهٔ اصلی.');
    echo '<div class="nv-row">'
        .'<button type="button" class="nv-btn nv-btn--primary">اقدام اصلی</button>'
        .'<button type="button" class="nv-btn nv-btn--secondary">اقدام دوم</button>'
        .'<button type="button" class="nv-btn nv-btn--ghost">کم‌رنگ</button>'
        .'<button type="button" class="nv-btn nv-btn--danger">خطرناک</button>'
        .'<button type="button" class="nv-btn nv-btn--gold">ویژه</button>'
        .'<button type="button" class="nv-btn nv-btn--secondary nv-btn--icon" aria-label="تنظیمات">⚙</button>'
        .'</div><div class="nv-row" style="margin-block-start:var(--nv-s3)">'
        .'<button type="button" class="nv-btn nv-btn--primary nv-btn--sm">کوچک</button>'
        .'<button type="button" class="nv-btn nv-btn--primary">متوسط</button>'
        .'<button type="button" class="nv-btn nv-btn--primary nv-btn--lg">بزرگ</button>'
        .'<button type="button" class="nv-btn nv-btn--primary" disabled>غیرفعال</button>'
        .'<button type="button" class="nv-btn nv-btn--primary" aria-busy="true">در حال ارسال…</button>'
        .'</div></section>';

    ds_section('ds-forms', 'فرم‌ها', 'برچسب همیشه دیده می‌شود؛ placeholder جای آن را نمی‌گیرد. خطا کنار همان فیلد می‌آید.');
    echo '<div class="nv-grid-auto">'
        .'<div class="nv-field"><label class="nv-field__label" for="ds-name">نام نمایشی</label>'
        .'<input class="nv-input" id="ds-name" value="کاربر نمونه"><span class="nv-field__hint">در پروفایل و کنار پاسخ‌های شما دیده می‌شود.</span></div>'
        .'<div class="nv-field"><label class="nv-field__label" for="ds-email">ایمیل</label>'
        .'<input class="nv-input nv-input--ltr" id="ds-email" dir="ltr" value="user@noventix.ir" aria-invalid="true" aria-describedby="ds-email-error">'
        .'<span class="nv-field__error" id="ds-email-error">این نشانی معتبر نیست.</span></div>'
        .'<div class="nv-field"><label class="nv-field__label" for="ds-plan">پلن</label>'
        .'<select class="nv-select" id="ds-plan"><option>رایگان</option><option selected>نقره‌ای</option><option>طلایی</option></select></div>'
        .'<div class="nv-field"><label class="nv-field__label" for="ds-note">یادداشت</label>'
        .'<textarea class="nv-textarea" id="ds-note" rows="3" placeholder="اختیاری"></textarea></div>'
        .'</div><div class="nv-row" style="margin-block-start:var(--nv-s4)">'
        .'<label class="nv-choice"><input type="checkbox" checked> گزینهٔ انتخاب‌شده</label>'
        .'<label class="nv-switch"><input type="checkbox" checked><span class="nv-switch__track" aria-hidden="true"></span><span>اعلان ایمیلی</span></label>'
        .'<div class="nv-field"><input class="nv-input" value="فقط خواندنی" readonly style="max-width:14rem"></div>'
        .'<div class="nv-field"><input class="nv-input" value="غیرفعال" disabled style="max-width:14rem"></div>'
        .'</div></section>';

    ds_section('ds-feedback', 'بازخورد و وضعیت‌ها', 'هر وضعیت هم رنگ دارد هم متن، تا معنی فقط با رنگ منتقل نشود.');
    echo '<div class="nv-stack">'
        .'<div class="nv-alert nv-alert--success" role="status">تغییرات ذخیره شد.</div>'
        .'<div class="nv-alert nv-alert--warning" role="status">سهمیهٔ اجرا نزدیک پایان است.</div>'
        .'<div class="nv-alert nv-alert--danger" role="alert">ذخیره انجام نشد؛ دوباره تلاش کنید.</div>'
        .'<div class="nv-alert nv-alert--info" role="status">نشست ترمینال پس از ۱۰ دقیقه بسته می‌شود.</div>'
        .'<div class="nv-empty"><p class="nv-empty__title">هنوز پروژه‌ای نساخته‌اید</p><p class="nv-empty__body">از کاتالوگ یک چالش انتخاب کنید تا اولین میزکار ساخته شود.</p><a class="nv-btn nv-btn--primary nv-btn--sm" href="/dashboard/challenges">انتخاب چالش</a></div>'
        .'<div class="nv-card nv-card--locked"><p class="nv-card__body">این بخش در پلن فعلی شما فعال نیست؛ با ارتقا در دسترس می‌شود.</p></div>'
        .'<div><span class="nv-skeleton nv-skeleton--title"></span><span class="nv-skeleton nv-skeleton--text"></span><span class="nv-skeleton nv-skeleton--text" style="width:70%"></span><span class="nv-skeleton nv-skeleton--block"></span></div>'
        .'</div></section>';

    ds_section('ds-data', 'داده و پیشرفت', 'کارت شاخص، نوار پیشرفت و حلقه، با مقدار واقعی که والد تعیین می‌کند.');
    echo '<div class="nv-grid-auto">'
        .'<div class="nv-metric"><span class="nv-metric__label">جلسهٔ تکمیل‌شده</span><span class="nv-metric__value">۱۲</span><span class="nv-metric__note">از ۴۰ جلسه</span></div>'
        .'<div class="nv-metric"><span class="nv-metric__label">امتیاز تجربه</span><span class="nv-metric__value">۳۴۰</span><span class="nv-metric__note">فقط از ارزیابی موفق</span></div>'
        .'<div class="nv-card nv-card--tight"><div class="nv-progress" role="progressbar" aria-label="پیشرفت" aria-valuemin="0" aria-valuemax="100" aria-valuenow="35"><span class="nv-progress__bar" style="width:35%"></span></div>'
        .'<div class="nv-progress__label"><span>۳۵٪</span><span>۱۴ جلسه باقی مانده</span></div></div>'
        .'<div class="nv-ring" style="--value:35" role="img" aria-label="پیشرفت ۳۵ درصد"><span class="nv-ring__inner"><span class="nv-ring__value">۳۵٪</span><span class="nv-ring__label">پیشرفت</span></span></div>'
        .'</div></section>';

    ds_section('ds-nav', 'ناوبری و چیدمان', 'زبانه، مسیر صفحه، صفحه‌بندی، جدول و ابزارهای کمکی.');
    echo '<div class="nv-tabs" role="tablist"><button class="nv-tab" role="tab" aria-selected="true">خلاصه</button><button class="nv-tab" role="tab" aria-selected="false">جزئیات</button><button class="nv-tab" role="tab" aria-selected="false">تاریخچه</button></div>'
        .'<nav class="nv-crumbs" aria-label="مسیر" style="margin-block:var(--nv-s3)"><a href="/dashboard">پنل</a><span aria-hidden="true">/</span><a href="/dashboard/workspace">میزکار</a><span aria-hidden="true">/</span><span aria-current="page">پروژهٔ نمونه</span></nav>'
        .'<div class="nv-table-wrap"><table class="nv-table"><caption class="nv-sr-only">نمونهٔ جدول</caption><thead><tr><th scope="col">نام</th><th scope="col">وضعیت</th><th scope="col">تاریخ</th></tr></thead><tbody>'
        .'<tr><td>پروژهٔ اول</td><td><span class="nv-badge nv-badge--success">تأییدشده</span></td><td class="nv-num">۱۴۰۵/۰۶/۰۲</td></tr>'
        .'<tr><td>پروژهٔ دوم</td><td><span class="nv-badge">در جریان</span></td><td class="nv-num">۱۴۰۵/۰۶/۰۱</td></tr>'
        .'</tbody></table></div>'
        .'<nav class="nv-pagination" aria-label="صفحه‌بندی" style="margin-block-start:var(--nv-s4)"><span aria-current="page">۱</span><a href="#ds-nav">۲</a><a href="#ds-nav">۳</a></nav>'
        .'<div class="nv-row" style="margin-block-start:var(--nv-s4)"><span class="nv-tooltip"><button type="button" class="nv-btn nv-btn--ghost nv-btn--sm" aria-describedby="ds-tip">توضیح</button><span role="tooltip" id="ds-tip">عنوان دکمه را ساده و کوتاه نگه دارید.</span></span>'
        .'<span class="nv-badge">متن پنهان برای صفحه‌خوان: <span class="nv-sr-only">نمونه</span>دیده نمی‌شود</span></div></section>';

    ds_section('ds-modal', 'گفت‌وگو', 'تأیید پیش از اقدام برگشت‌ناپذیر، با دو دکمهٔ روشن.');
    echo '<button type="button" class="nv-btn nv-btn--secondary" data-ds-modal-open>نمایش نمونهٔ گفت‌وگو</button>'
        .'<dialog class="nv-modal" data-ds-modal aria-labelledby="ds-modal-title"><div class="nv-modal__head"><h2 class="nv-modal__title" id="ds-modal-title">پروژه حذف شود؟</h2></div>'
        .'<div class="nv-modal__body"><p>پروژه به سطل بازیافت می‌رود و داده‌ها حذف نمی‌شوند. بازیابی از فهرست پروژه‌ها ممکن است.</p></div>'
        .'<div class="nv-modal__foot"><button type="button" class="nv-btn nv-btn--ghost" data-ds-modal-close>انصراف</button><button type="button" class="nv-btn nv-btn--danger" data-ds-modal-close>حذف پروژه</button></div></dialog></section>';

    echo '<p class="nv-type-caption">این صفحه دادهٔ واقعی نشان نمی‌دهد و فقط برای بازبینی طراحی است.</p>';
}
