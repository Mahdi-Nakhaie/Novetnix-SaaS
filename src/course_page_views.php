<?php
declare(strict_types=1);

// One course page for every course. Everything here is read from the course
// and lesson rows: there is no per-course text in this file, so a new published
// course gets the same page without a single line being copied. Sections that
// would need data the schema does not have (instructor, difficulty, audience,
// prerequisites, downloadable files) are simply not rendered — an omitted
// section is honest, an invented one is not.

// The facts a course page needs, gathered once so the template never queries
// inside a loop.
function course_page_data(array $course,?array $me): array {
    $lessons=q('SELECT id,title,content,position,duration_minutes,video_url FROM lessons WHERE course_id=? AND status=\'published\' ORDER BY position ASC',[(int)$course['id']])->fetchAll();

    $minutes=$course['estimated_duration_minutes']!==null ? (int)$course['estimated_duration_minutes'] : null;
    if ($minutes===null && $lessons) {
        $durations=array_column($lessons,'duration_minutes');
        $minutes=!in_array(null,$durations,true) ? (int)array_sum($durations) : null;
    }

    $quizCount=0; $passPercent=null;
    foreach ($lessons as $lesson) {
        $quiz=lesson_quiz_for_lesson((int)$lesson['id']);
        if ($quiz===null) continue;
        $quizCount++;
        if ($passPercent===null) $passPercent=(int)$quiz['pass_percent'];
    }

    $signedIn=$me && trim((string)$me['name'])!=='';
    $enrolled=$signedIn && (bool)q('SELECT 1 FROM enrollments WHERE user_id=? AND course_slug=?',[(int)$me['id'],$course['slug']])->fetchColumn();
    $purchased=$signedIn && entitlement_course_purchased($me,(string)$course['slug']);
    $owned=$signedIn && entitlement_can_course($me,(string)$course['slug']);
    $free=entitlement_course_tier((string)$course['slug'])==='free';
    $price=$free ? 0 : course_product_price($course);
    $inCart=isset($_SESSION['cart']['course:'.$course['slug']]);
    $lessonPreview=null;
    foreach ($lessons as $lesson) {
        $hash=lesson_aparat_hash($lesson['video_url'] ?? null);
        if ($hash!==null) { $lessonPreview=['id'=>(int)$lesson['id'],'hash'=>$hash,'title'=>$lesson['title']]; break; }
    }
    // The course introduction clip wins over the first lesson's video; when the
    // registry has none, the preview is that lesson, played without a cover of
    // its own. A course with a clip has no lesson marked as previewed, because
    // the clip is not a lesson and the outline must not promise otherwise.
    $introRow=COURSE_INTRO_VIDEOS[(string)$course['slug']] ?? null;
    $intro=$introRow!==null
        ? ['hash'=>$introRow['hash'],'title'=>$introRow['title'],'poster'=>$introRow['poster']]
        : ($lessonPreview!==null ? ['hash'=>$lessonPreview['hash'],'title'=>$lessonPreview['title'],'poster'=>null] : null);
    $preview=$introRow===null ? $lessonPreview : null;

    return [
        'lessons'=>$lessons,
        'minutes'=>$minutes,
        'quiz_count'=>$quizCount,
        'pass_percent'=>$passPercent,
        'signed_in'=>$signedIn,
        'enrolled'=>$enrolled,
        'purchased'=>$purchased,
        'owned'=>$owned,
        'free'=>$free,
        'price'=>$price,
        'in_cart'=>$inCart,
        'preview'=>$preview,
        'intro'=>$intro,
    ];
}

// The call to action, chosen from what the viewer actually holds. Buying a plan
// is never offered here as a way to get the course, because a subscription does
// not unlock a paid course.
function course_page_cta(array $course,array $d,string $class='btn btn-primary'): string {
    $slug=(string)$course['slug'];
    if (!$d['signed_in']) {
        return '<a class="'.h($class).'" href="'.h(url('login')).'">برای شروع وارد شوید ←</a>';
    }
    if ($d['owned']) {
        return '<a class="'.h($class).'" href="'.h(url('dashboard/course/'.$slug)).'">ورود به فضای یادگیری ←</a>';
    }
    if ($d['in_cart']) {
        return '<a class="'.h($class).'" href="'.h(url('cart')).'">مشاهدهٔ سبد خرید ←</a>';
    }
    ob_start();
    form_start('cart/add');
    echo '<input type="hidden" name="csrf" value="'.h(csrf()).'"><input type="hidden" name="key" value="'.h('course:'.$slug).'"><button class="'.h($class).'">افزودن به سبد خرید · '.money((int)$d['price']).'</button></form>';
    return (string)ob_get_clean();
}

// Learning outcomes are the published lesson titles themselves — the only
// truthful statement this data supports about what the course teaches.
function course_page_outcomes(array $lessons): array {
    return array_map(static fn(array $l): string=>(string)$l['title'],$lessons);
}

// Files that ship with a course, keyed by the lesson position they belong to.
// The registry is the only place a course is named; the template itself asks by
// slug, so a course with no map simply has no files section.
function course_lesson_attachments(string $slug,int $position): array {
    $maps=['ai-foundations'=>AI_FOUNDATIONS_ATTACHMENTS];
    return $maps[$slug][$position] ?? [];
}

function course_page_related(string $slug): array {
    return array_values(array_filter(
        courses_index_rows(),
        static fn(array $r): bool=>$r['slug']!==$slug
    ));
}

function course_page_faq(array $course,array $d): array {
    $items=[
        ['آیا برای دیدن این دوره باید پلن بخرم؟','نه. خرید دوره مستقل از اشتراک است و با یک پرداخت، دسترسی به دوره فعال می‌شود.'],
        ['دسترسی به دوره چقدر باقی می‌ماند؟','دسترسی خریداری‌شده مادام‌العمر است و به پایان اشتراک وابسته نیست.'],
    ];
    if ($d['quiz_count']>0) {
        $items[]=['اگر در آزمون جلسه قبول نشوم چه می‌شود؟','نمره‌ات ثبت می‌شود و می‌توانی دوباره تلاش کنی؛ جلسهٔ بعد پس از قبولی در آزمون جلسهٔ قبل باز می‌شود.'];
    }
    $items[]=['محتوای دوره چه شکلی است؟','هر جلسه یک ویدیو و متن درس دارد و در پایان آن '.($d['quiz_count']>0 ? 'آزمون کوتاه' : 'تمرین').' برگزار می‌شود.'];
    return $items;
}

// ---- The page ------------------------------------------------------------

function render_course_page(array $course,?array $me): void {
    $d=course_page_data($course,$me);
    $slug=(string)$course['slug'];
    $minutesLabel=$d['minutes']!==null ? fa($d['minutes']).' دقیقه' : 'مدت ثبت نشده';
    $lessonCount=count($d['lessons']);

    head_page($course['title'],$course['description'],false,true);
    notice();

    echo '<main class="lp course-page">';

    // Hero
    echo '<section class="lp-hero course-hero"><div class="lp__container"><div class="lp-hero__grid"><div class="lp-hero__copy">';
    echo '<nav class="course-breadcrumb" aria-label="مسیر صفحه"><a href="'.h(url('')).'">خانه</a><span aria-hidden="true">/</span><a href="'.h(url('courses')).'">دوره‌ها</a><span aria-hidden="true">/</span><span aria-current="page">'.h($course['title']).'</span></nav>';
    echo '<span class="lp__eyebrow"><span class="dot" aria-hidden="true"></span> '.($d['free'] ? 'دورهٔ رایگان' : 'دورهٔ پروژه‌محور').'</span>';
    echo '<h1 class="lp-hero__title" id="course-title">'.h($course['title']).'</h1>';
    echo '<p class="lp-hero__lede">'.h($course['description']).'</p>';
    echo '<ul class="course-facts"><li><span>'.$minutesLabel.'</span><small>مدت دوره</small></li><li><span>'.fa($lessonCount).' جلسه</span><small>محتوای منتشرشده</small></li>';
    if ($d['quiz_count']>0) echo '<li><span>'.fa($d['quiz_count']).' آزمون</span><small>ارزیابی هر جلسه</small></li>';
    echo '</ul>';
    echo '<div class="lp-hero__actions">'.course_page_cta($course,$d,'lp__btn lp__btn--primary');
    if ($d['lessons']) echo '<a class="lp__btn lp__btn--ghost" href="#course-curriculum">دیدن سرفصل‌ها</a>';
    echo '</div></div>';
    echo '<aside class="course-buy-card" aria-label="دسترسی به دوره"><div class="course-buy-card__price">'.($d['free'] ? 'رایگان' : money((int)$d['price'])).'</div>';
    echo '<ul class="course-buy-card__list">';
    echo '<li>'.fa($lessonCount).' جلسهٔ منتشرشده</li>';
    if ($d['minutes']!==null) echo '<li>'.$minutesLabel.' محتوا</li>';
    if ($d['quiz_count']>0) echo '<li>آزمون پایان هر جلسه</li>';
    echo '<li>'.($d['free'] ? 'دسترسی رایگان برای همه' : 'دسترسی مادام‌العمر پس از خرید').'</li>';
    echo '</ul><div class="course-buy-card__cta">'.course_page_cta($course,$d,'lp__btn lp__btn--primary lp__btn--block').'</div>';
    if (!$d['owned'] && !$d['free']) echo '<p class="course-buy-card__note">خرید اشتراک، این دوره را باز نمی‌کند؛ دوره جداگانه خریداری می‌شود.</p>';
    echo '</aside></div></div></section>';

    // Preview media: the course clip when there is one, otherwise the first
    // lesson that carries a video. A clip with its own cover shows that cover
    // and only builds the player after the viewer asks for it, so the player's
    // own opening frame never stands in for the course artwork.
    if ($d['intro']!==null) {
        $video=$d['intro'];
        echo '<section class="lp__section course-preview" aria-labelledby="course-preview-title"><div class="lp__container"><div class="lp__head lp__head--center"><span class="lp__eyebrow">پیش‌نمایش</span><h2 class="lp__title" id="course-preview-title">'.h($video['title']).'</h2></div>';
        if ($video['poster']!==null) {
            echo '<div class="course-preview__frame course-preview__frame--poster">'
                .'<button type="button" class="course-preview__poster" data-aparat-video="'.h(course_preview_embed($video['hash'])).'" aria-label="'.h('پخش '.$video['title']).'">'
                .'<img src="'.h(url($video['poster'])).'" alt="'.h('کاور '.$video['title'].' — '.$course['title']).'" width="1338" height="753" loading="lazy" decoding="async">'
                .'<span class="course-preview__play" aria-hidden="true"><svg viewBox="0 0 24 24" focusable="false"><path d="M8 5.5v13l11-6.5z"/></svg></span>'
                .'</button>'
                .'<noscript><a class="course-preview__fallback" href="'.h(lesson_aparat_watch($video['hash'])).'">دیدن ویدیو در آپارات</a></noscript>'
                .'</div>';
        } else {
            echo '<div class="course-preview__frame"><iframe src="'.h(lesson_aparat_frame($video['hash'])).'" title="پیش‌نمایش '.h($video['title']).'" loading="lazy" allowfullscreen></iframe></div>';
        }
        echo '</div></section>';
    }

    // Learning outcomes + description
    echo '<section class="lp__section lp__section--tinted" aria-labelledby="outcomes-title"><div class="lp__container"><div class="lp__head lp__head--center"><span class="lp__eyebrow">آنچه در این دوره می‌آموزی</span><h2 class="lp__title" id="outcomes-title">سرفصل‌های دوره</h2><p class="lp__lede">'.h($course['description']).'</p></div>';
    if ($d['lessons']) {
        echo '<ul class="course-outcomes">';
        foreach (course_page_outcomes($d['lessons']) as $title) echo '<li>'.h($title).'</li>';
        echo '</ul>';
    } else {
        echo '<p class="course-empty-line">جلسه‌ای برای این دوره منتشر نشده است.</p>';
    }
    echo '</div></section>';

    // Curriculum: one expandable row per published lesson, in backend order.
    // The lesson text is only rendered once access is real; a visitor who has
    // not bought the course sees the title and length, not the content.
    echo '<section class="lp__section" id="course-curriculum" aria-labelledby="curriculum-title"><div class="lp__container"><div class="lp__head lp__head--center"><span class="lp__eyebrow">برنامهٔ درسی</span><h2 class="lp__title" id="curriculum-title">'.fa($lessonCount).' جلسه، به ترتیب</h2>'.($d['quiz_count']>0 ? '<p class="lp__lede">هر جلسه آزمون دارد؛ جلسهٔ بعد پس از قبولی در آزمون جلسهٔ قبل باز می‌شود.</p>' : '').'</div>';
    if ($d['lessons']) {
        $canOpen=$d['owned']||$d['free'];
        $previewId=$d['preview']['id'] ?? 0;
        echo '<ol class="course-curriculum">';
        foreach ($d['lessons'] as $index=>$lesson) {
            $id=(int)$lesson['id'];
            $isPreview=$id===$previewId;
            $files=course_lesson_attachments($slug,(int)$lesson['position']);
            $summary=trim(strip_tags((string)$lesson['content']));
            if (mb_strlen($summary)>160) $summary=mb_substr($summary,0,160).'…';
            echo '<li class="course-curriculum__item"><details class="course-lesson"'.($index===0 ? ' open' : '').'>';
            echo '<summary class="course-lesson__head"><span class="course-curriculum__num" aria-hidden="true">'.fa(str_pad((string)(int)$lesson['position'],2,'0',STR_PAD_LEFT)).'</span>';
            echo '<span class="course-lesson__title">'.h($lesson['title']).'</span>';
            echo '<span class="course-lesson__tags">';
            if ($isPreview) echo '<span class="course-badge course-badge--preview">پیش‌نمایش</span>';
            if (!$canOpen) echo '<span class="course-badge course-badge--lock">قفل</span>';
            if ($files && $canOpen) echo '<span class="course-badge">'.fa(count($files)).' فایل</span>';
            echo '</span>';
            echo '<span class="course-curriculum__meta">'.($lesson['duration_minutes']!==null ? fa((int)$lesson['duration_minutes']).' دقیقه' : 'مدت ثبت نشده').'</span>';
            echo '</summary><div class="course-lesson__body">';
            if ($canOpen) {
                echo '<p>'.h($summary).'</p>';
                if ($files) {
                    echo '<ul class="course-lesson__files">';
                    foreach ($files as [$file,$label]) echo '<li><a href="'.h(url('assets/course/'.$file)).'" download><span>'.h($label).'</span><small dir="ltr">'.h($file).'</small></a></li>';
                    echo '</ul>';
                }
                echo '<a class="course-lesson__link" href="'.h(url('dashboard/course/'.$slug.'?lesson='.$id)).'">'.($index===0 ? 'شروع این جلسه' : 'دیدن این جلسه').' ←</a>';
            } else {
                echo '<p class="course-lesson__locked">'.($isPreview ? 'این جلسه را می‌توانید در پیش‌نمایش بالا ببینید؛ متن کامل و فایل‌هایش با خرید دوره باز می‌شوند.' : 'متن این جلسه و فایل‌هایش با خرید دوره باز می‌شود.').'</p>';
            }
            echo '</div></details></li>';
        }
        echo '</ol>';
    } else {
        echo '<div class="courses-empty"><h3>هنوز جلسه‌ای منتشر نشده</h3><p>به‌محض انتشار جلسه‌ها، همین‌جا و به ترتیب دیده می‌شوند.</p></div>';
    }
    echo '</div></section>';

    // Resources: the files that ship with the course, grouped by the lesson they
    // belong to. They are course material, so the list is only shown to a viewer
    // who already holds the course.
    if ($d['owned']||$d['free']) {
        $groups=[];
        foreach ($d['lessons'] as $lesson) {
            $files=course_lesson_attachments($slug,(int)$lesson['position']);
            if ($files) $groups[]=['title'=>$lesson['title'],'files'=>$files];
        }
        if ($groups) {
            echo '<section class="lp__section lp__section--tinted course-resources" aria-labelledby="course-resources-title"><div class="lp__container"><div class="lp__head lp__head--center"><span class="lp__eyebrow">فایل‌های دوره</span><h2 class="lp__title" id="course-resources-title">داده‌ها و نوت‌بوک‌های همراه</h2><p class="lp__lede">هر فایل به همان جلسه‌ای تعلق دارد که در آن به کار می‌رود.</p></div><div class="course-resources__grid">';
            foreach ($groups as $group) {
                echo '<div class="course-resources__group"><h3>'.h($group['title']).'</h3><ul>';
                foreach ($group['files'] as [$file,$label]) echo '<li><a href="'.h(url('assets/course/'.$file)).'" download><span>'.h($label).'</span><small dir="ltr">'.h($file).'</small></a></li>';
                echo '</ul></div>';
            }
            echo '</div></div></section>';
        }
    }

    // FAQ
    echo '<section class="lp__section lp__section--tinted" aria-labelledby="course-faq-title"><div class="lp__container"><div class="lp__head lp__head--center"><span class="lp__eyebrow">پرسش‌های متداول</span><h2 class="lp__title" id="course-faq-title">پیش از شروع بدان</h2></div><div class="lp-faq">';
    foreach (course_page_faq($course,$d) as $i=>[$q,$a]) {
        echo '<details class="lp-faq__item" style="--lp-i:'.$i.'"><summary>'.h($q).'</summary><div class="lp-faq__body"><p>'.h($a).'</p></div></details>';
    }
    echo '</div></div></section>';

    // Related courses — only when another published course really exists
    $related=course_page_related($slug);
    if ($related) {
        echo '<section class="lp__section" aria-labelledby="related-title"><div class="lp__container"><div class="lp__head lp__head--center"><span class="lp__eyebrow">دوره‌های دیگر</span><h2 class="lp__title" id="related-title">مسیرهای دیگر یادگیری</h2></div><div class="cc-grid">';
        foreach (array_slice($related,0,3) as $i=>$row) echo course_card_html($row,$me,false,$i);
        echo '</div></div></section>';
    }

    // Final CTA
    echo '<section class="lp__section"><div class="lp__container"><div class="lp-cta courses-final__card"><span class="lp__eyebrow">قدم بعدی</span><h2 class="lp__title">'.($d['owned'] ? 'ادامهٔ مسیرت را از همین‌جا شروع کن' : 'همین امروز شروع کن').'</h2><p class="lp__lede">'.($d['owned'] ? 'جلسه‌های دوره در فضای یادگیری منتظرند.' : 'با یک پرداخت، دسترسی به همهٔ جلسه‌ها و آزمون‌ها فعال می‌شود.').'</p><div class="lp-hero__actions">'.course_page_cta($course,$d,'lp__btn lp__btn--gold').'<a class="lp__btn lp__btn--ghost" href="'.h(url('courses')).'">دیدن همهٔ دوره‌ها</a></div></div></div></section>';

    echo '</main>';
    foot_page();
}
