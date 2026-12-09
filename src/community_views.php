<?php
declare(strict_types=1);

/**
 * The community landing page.
 *
 * This page introduces the forum and sends the visitor into it; it is not a
 * feed. The conversation itself lives in the panel at /dashboard/community,
 * which is the only place a post, reply or reaction is rendered. Keeping the
 * landing free of post markup means it needs no post query at all, and a
 * broken or empty feed can never break the page that sells the community.
 *
 * The markup reuses the home page's landing components (.lp-*): the same
 * container, section rhythm, buttons, code editor and WebGL scene. Only the
 * pieces this page adds — the dark hero panel, the purpose list, the feature
 * cards and the five-step rail — live in community.css under .cm-*.
 */
function community_landing_view(int $memberCount, int $projectCount, bool $signedIn): string {
    // The feed is public, so the landing sends everyone there; a signed-in
    // member who wants to write is sent straight to the composer in the panel.
    $forumUrl = h(url('community/feed'));
    $composeUrl = h(url('dashboard/community').'#create-post');
    $termsUrl = h(url('terms').'#community');
    $learnersUrl = h(url('learners'));

    // 1 — Hero. The copy states what the community is for; the visual is the
    // home page's rotating wireframe behind a code editor, so the page reads
    // as the same product rather than a separate microsite.
    $stats = '';
    if ($memberCount > 0) $stats .= '<li><b>'.fa($memberCount).'</b> عضو تأییدشده</li>';
    if ($projectCount > 0) $stats .= '<li><b>'.fa($projectCount).'</b> تکمیل پروژه</li>';

    // The editor stays English: a Persian sentence inside a left-to-right
    // pre flips its quotes and brackets, and the block would read as broken
    // code. The Persian explanation lives in the copy around it.
    $codeLines = [
        ['cm', '# a clear question is half the answer'],
        ['', '<span class="tk-kw">def</span> <span class="tk-fn">ask</span>(title, context):'],
        ['', '    <span class="tk-kw">return</span> community.<span class="tk-fn">post</span>(title, context)'],
        ['', ''],
        ['', 'answers = <span class="tk-fn">ask</span>('],
        ['', '    title=<span class="tk-str">"model drops on new data"</span>,'],
        ['', '    context=<span class="tk-str">"train=0.98 / val=0.71"</span>,'],
        ['', ')'],
        ['', ''],
        ['', '<span class="tk-kw">for</span> answer <span class="tk-kw">in</span> answers:'],
        ['', '    <span class="tk-fn">learn</span>(answer.reason)'],
        ['', ''],
        ['', '<span class="tk-fn">print</span>(<span class="tk-str">"next: cross-validation"</span>)'],
    ];
    $code = '<div class="lp-code cm-code" aria-label="نمونهٔ یک پرسش و پاسخ در انجمن">'
        .'<div class="lp-code__bar"><span class="lp-code__dots" aria-hidden="true"><i></i><i></i><i></i></span>'
        .'<span class="lp-code__file"><span class="lp-code__lang" dir="ltr">PYTHON</span><span dir="ltr">community.py</span></span>'
        .'<button type="button" class="lp-code__copy" data-copy-code aria-label="کپی کد نمونه">کپی</button></div>'
        .'<div class="lp-code__scroll"><pre class="lp-code__body" dir="ltr" tabindex="0" data-type-code aria-label="نمونهٔ یک پرسش و پاسخ در انجمن"><code>';
    foreach ($codeLines as [$kind, $line]) {
        $code .= '<span class="lp-code__line">'.($kind === 'cm' ? '<span class="tk-cm">'.$line.'</span>' : $line).'</span>';
    }
    $code .= '</code></pre></div>'
        .'<div class="lp-code__out"><span class="lp-code__out-dot" aria-hidden="true"></span><span dir="ltr">2 answers · 1 solved</span><span class="lp-code__out-tag">پاسخ از جامعه</span></div>'
        .'</div>';

    $html = '<main class="lp cm-page">';
    $html .= '<section class="lp-hero cm-hero" aria-labelledby="cm-hero-title"><div class="lp__container"><div class="lp-hero__grid">'
        .'<div class="lp-hero__copy">'
        .'<span class="cm-eyebrow"><span class="cm-eyebrow__dot" aria-hidden="true"></span>جامعهٔ Noventix</span>'
        .'<h1 class="lp-hero__title" id="cm-hero-title">یادگیری وقتی عمیق‌تر می‌شود که <em>با دیگران ادامه پیدا کند</em></h1>'
        .'<p class="lp-hero__lede">اینجا جایی است برای پرسیدن سؤال، نشان‌دادن مسیر حل مسئله و پیدا کردن هم‌مسیرهای یادگیری؛ جایی که هر تجربه، کارِ عضو بعدی را آسان‌تر می‌کند.</p>'
        .'<div class="lp-hero__actions">'
        .'<a class="lp__btn lp__btn--primary" href="'.$forumUrl.'">ورود به انجمن ←</a>'
        .'<a class="lp__btn lp__btn--ghost" href="#community-purpose">آشنایی با انجمن</a>'
        .'</div>'
        .'<ul class="lp-hero__proof cm-proof">'.$stats.'<li>پرسش و پاسخ تخصصی</li><li>پروفایل مهارتی</li><li>گفت‌وگو با اعضا</li></ul>'
        .'</div>'
        .'<div class="lp-hero__visual cm-hero__visual">'
        .'<div class="lp-scene" aria-hidden="true"><canvas class="lp-scene__canvas" data-three-scene></canvas><span class="lp-scene__glow"></span></div>'
        .$code
        .'</div>'
        .'</div></div></section>';

    // 2 — Why the community exists. Five concrete kinds of exchange, each one
    // something the forum already supports; nothing here promises a feature.
    $purposes = [
        ['اشتراک تجربه‌های برنامه‌نویسی و هوش مصنوعی', 'آنچه در پروژه‌ها یاد گرفته‌ای، برای عضو بعدی یک میان‌بر است.'],
        ['پرسیدن سؤال و گرفتن پاسخ روشن', 'سؤال دقیق با زمینهٔ کافی، پاسخ قابل استفاده می‌گیرد.'],
        ['بحث و تبادل نظر دربارهٔ مسائل فنی', 'راه‌حل‌ها را با دلیل بسنجید، نه با حدس و تکرار.'],
        ['نمایش تجربه‌ها و دستاوردهای پروژه‌ای', 'نتیجهٔ کارت را نشان بده و از بازخورد دیگران استفاده کن.'],
        ['یادگیری از تجربهٔ سایر اعضا', 'مسیر کسی که یک قدم جلوتر است، راهنمای خوبی برای قدم بعدی توست.'],
    ];
    $html .= '<section class="lp__section cm-purpose" id="community-purpose" aria-labelledby="cm-purpose-title"><div class="lp__container"><div class="cm-purpose__grid">'
        .'<div class="cm-purpose__intro">'
        .'<span class="eyebrow">فلسفهٔ انجمن</span>'
        .'<h2 class="lp__title" id="cm-purpose-title">انجمن، ادامهٔ یادگیری <em>در کنار دیگران</em></h2>'
        .'<p class="lp__lede">هدف انجمن ساده است: تجربه‌ها از یک نفر به نفر بعد منتقل شود و هیچ سؤالی بی‌پاسخ نماند. اینجا جای نمایش نیست؛ جای گفت‌وگویی است که به نتیجه می‌رسد.</p>'
        .'<a class="cm-link" href="'.$learnersUrl.'">دیدن پروفایل‌های مهارتی ←</a>'
        .'</div><ol class="cm-purpose__list">';
    foreach ($purposes as $index => [$title, $description]) {
        $html .= '<li class="cm-purpose__item"><span class="cm-purpose__num" aria-hidden="true">'.fa($index + 1).'</span>'
            .'<div><h3>'.h($title).'</h3><p>'.h($description).'</p></div></li>';
    }
    $html .= '</ol></div></div></section>';

    // 3 — What a member can actually do today. Each card names one capability
    // of the forum; no card advertises something the panel does not offer.
    $features = [
        ['pencil', 'انتشار پست', 'تجربه، راه‌حل یا یادداشت فنی‌ات را با جامعه به اشتراک بگذار.'],
        ['lifebuoy', 'پرسیدن سؤال', 'مسئله را با زمینه و متن خطا بپرس تا پاسخ دقیق بگیری.'],
        ['send', 'پاسخ‌گویی و گفت‌وگو', 'به پرسش‌های دیگران پاسخ بده و گفت‌وگو را جلو ببر.'],
        ['users', 'دنبال کردن کاربران', 'اعضایی که تجربه‌شان برایت مفید است را دنبال کن.'],
        ['route', 'مشاهدهٔ فعالیت اعضای موردعلاقه', 'از پست‌ها و فعالیت اعضایی که دنبال می‌کنی باخبر شو.'],
        ['spark', 'تعامل با جامعهٔ تخصصی', 'در بحث‌های برنامه‌نویسی، داده و هوش مصنوعی شرکت کن.'],
    ];
    $html .= '<section class="lp__section lp__section--tinted cm-features" aria-labelledby="cm-features-title"><div class="lp__container">'
        .'<div class="lp__head lp__head--center">'
        .'<span class="eyebrow">امکانات انجمن</span>'
        .'<h2 class="lp__title" id="cm-features-title">از پرسیدن تا دنبال‌کردن؛ <em>همهٔ ابزارهای گفت‌وگو</em></h2>'
        .'<p class="lp__lede">هر آنچه برای مشارکت لازم داری، در یک حساب Noventix جمع شده است.</p>'
        .'</div><ul class="cm-features__grid">';
    foreach ($features as [$icon, $title, $description]) {
        $html .= '<li class="cm-feature"><span class="cm-feature__icon" aria-hidden="true">'.panel_icon($icon, 24).'</span>'
            .'<h3>'.h($title).'</h3><p>'.h($description).'</p></li>';
    }
    $html .= '</ul></div></section>';

    // 4 — How it works, in the order a new member meets it. The five steps
    // read as one vertical rail: a number on the line, the sentence beside it.
    // A horizontal row of five cards would squeeze Persian headings to two
    // words per line at the container width.
    $steps = [
        ['ورود به انجمن', 'با حساب Noventix وارد شوید؛ ثبت‌نام رایگان است و شمارهٔ موبایل تأیید می‌شود.'],
        ['مشاهدهٔ گفتگوها و موضوعات', 'پرسش‌ها و تجربه‌های اعضا را بخوانید و موضوع مرتبط با کار خودتان را پیدا کنید.'],
        ['انتشار سؤال یا تجربه', 'مسئله یا دستاوردتان را با زمینهٔ کافی منتشر کنید تا پاسخ قابل استفاده بگیرید.'],
        ['تعامل با سایر اعضا', 'پاسخ بدهید، دربارهٔ راه‌حل‌ها بحث کنید و نتیجهٔ نهایی را به گفت‌وگو برگردانید.'],
        ['دنبال کردن افراد و یادگیری از فعالیت آن‌ها', 'اعضای هم‌مسیر را دنبال کنید و از تجربهٔ آن‌ها برای قدم بعدی استفاده کنید.'],
    ];
    $html .= '<section class="lp__section cm-steps" aria-labelledby="cm-steps-title"><div class="lp__container cm-steps__grid">'
        .'<div class="lp__head cm-steps__intro">'
        .'<span class="eyebrow">نحوهٔ فعالیت</span>'
        .'<h2 class="lp__title" id="cm-steps-title">پنج قدم از ورود <em>تا یادگیری جمعی</em></h2>'
        .'<p class="lp__lede">لازم نیست از روز اول همه‌چیز را بدانید؛ همین ترتیب، مسیر مشارکت را روشن می‌کند.</p>'
        .'</div><ol class="cm-timeline">';
    foreach ($steps as $index => [$title, $description]) {
        $html .= '<li class="cm-timeline__item"><span class="cm-timeline__num" aria-hidden="true">'.fa($index + 1).'</span>'
            .'<div><h3>'.h($title).'</h3><p>'.h($description).'</p></div></li>';
    }
    $html .= '</ol></div></section>';

    // 5 — Final invitation. The primary action is the forum itself; a signed-in
    // member lands on the composer, a guest is sent through the existing login
    // redirect with the forum as the destination.
    $html .= '<section class="lp__section cm-cta-section"><div class="lp__container"><div class="lp-cta">'
        .'<h2>جای تو در این گفت‌وگو خالی است</h2>'
        .'<p>اولین سؤال یا تجربه‌ات را با جامعه به اشتراک بگذار؛ هر پرسشی که می‌پرسی، مسیر یک نفر دیگر را هم روشن می‌کند.</p>'
        .'<div class="lp-cta__actions">'
        .'<a class="lp__btn lp__btn--gold" href="'.($signedIn ? $composeUrl : $forumUrl).'">'.($signedIn ? 'شروع یک گفت‌وگو' : 'ورود به انجمن').' ←</a>'
        .'<a class="lp__btn lp__btn--ghost" href="'.$termsUrl.'">قوانین انجمن</a>'
        .'</div></div></div></section>';

    return $html.'</main>';
}
