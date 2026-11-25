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
    // The subject-specific questions come from the course's own registry entry,
    // so they describe what this curriculum teaches and nothing else.
    $profile=COURSE_PROFILES[(string)$course['slug']] ?? [];
    $items=$profile['faq'] ?? [];
    // These two are about the purchase rules every course shares, so they are
    // built from the access flags rather than copied per course.
    $items[]=['آیا برای دیدن این دوره باید پلن بخرم؟','نه. خرید دوره مستقل از اشتراک است و با یک پرداخت، دسترسی به دوره فعال می‌شود.'];
    $items[]=['دسترسی به دوره چقدر باقی می‌ماند؟','دسترسی خریداری‌شده مادام‌العمر است و به پایان اشتراک وابسته نیست.'];
    if ($d['quiz_count']>0) {
        $items[]=['اگر در آزمون جلسه قبول نشوم چه می‌شود؟','نمره‌ات ثبت می‌شود و می‌توانی دوباره تلاش کنی؛ جلسهٔ بعد پس از قبولی در آزمون جلسهٔ قبل باز می‌شود.'];
    }
    return $items;
}

// ---- Presentation helpers -------------------------------------------------

// The brand pin: a page-level marker used only next to the price and the score,
// never everywhere. It is its own element so the value beside it stays real,
// selectable HTML rather than part of an image.
function course_pin(string $class=''): string {
    return '<img class="cp-pin'.($class!=='' ? ' '.h($class) : '').'" src="/assets/icons/noventix-pin-marker.svg" alt="" width="14" height="14" aria-hidden="true">';
}

// The course score display. It reads the rating table only when that table
// exists; with no rating backend in this schema it states that honestly instead
// of printing a number nobody entered.
function course_page_score(array $course): array {
    static $hasTable=null;
    if ($hasTable===null) {
        $hasTable=(bool)q("SELECT 1 FROM sqlite_master WHERE type='table' AND name='course_ratings'")->fetchColumn();
    }
    if (!$hasTable) return ['supported'=>false];
    $row=q('SELECT COUNT(*) AS total,AVG(score) AS avg FROM course_ratings WHERE course_id=? AND status=?',[(int)$course['id'],'approved'])->fetch();
    $total=(int)($row['total'] ?? 0);
    if ($total===0) return ['supported'=>true,'total'=>0,'average'=>null];
    return ['supported'=>true,'total'=>$total,'average'=>round((float)$row['avg'],1)];
}

function course_score_display(array $score): string {
    $hasValue=$score['supported'] && $score['total']>0;
    $value=$hasValue ? fa(number_format((float)$score['average'],1,'.','')) : '—';
    $count=$hasValue ? fa($score['total']).' امتیاز' : 'هنوز امتیازی ثبت نشده';
    $html='<div class="cp-score" role="group" aria-label="'.h($hasValue ? 'میانگین امتیاز دوره' : 'امتیاز دوره').'">'
        .'<span class="cp-score__frame" aria-hidden="true"><span class="cp-score__screen">'
        .'<span class="cp-score__value">'.$value.'</span><span class="cp-score__of">/ ۵٫۰</span>'
        .'</span></span>'
        .'<span class="cp-score__meta"><span class="cp-score__label">'.course_pin().'امتیاز دوره</span>'
        .'<span class="cp-score__count">'.h($count).'</span></span></div>';
    return $html;
}

// The access state as one sentence, from the same flags the CTA uses. The
// purchase card is not the place for access-policy explanations, so each line
// only says where the reader stands and what happens next.
function course_page_access_note(array $course,array $d): string {
    if ($d['in_cart'] && !$d['owned']) return 'این دوره در سبد خرید شماست؛ برای تکمیل خرید به سبد بروید.';
    if ($d['free']) return $d['signed_in'] ? 'این دوره رایگان است و می‌توانید همین حالا شروع کنید.' : 'این دوره رایگان است؛ با ثبت‌نام همین حالا شروع می‌کنید.';
    if ($d['owned']) return 'این دوره را خریده‌اید و همهٔ جلسه‌ها برایتان باز است.';
    if (!$d['signed_in']) return 'برای خرید، ابتدا وارد حساب خود شوید.';
    return 'با یک پرداخت، همهٔ جلسه‌ها و آزمون‌های دوره برایتان باز می‌شود.';
}

// The CTA labels per state. The action itself stays in course_page_cta(), so the
// label and the destination can never drift apart. $withPrice is off inside the
// purchase card, where the amount already sits above the button.
function course_page_cta_main(array $course,array $d,string $class,bool $withPrice=true): string {
    $slug=(string)$course['slug'];
    if ($d['owned']) {
        $label=$d['purchased'] ? 'ادامهٔ یادگیری' : 'ورود به فضای یادگیری';
        return '<a class="'.h($class).'" href="'.h(url('dashboard/course/'.$slug)).'">'.$label.' ←</a>';
    }
    if ($d['in_cart']) {
        return '<a class="'.h($class).'" href="'.h(url('cart')).'">مشاهدهٔ سبد خرید ←</a>';
    }
    if ($d['free'] && $d['signed_in']) {
        return '<a class="'.h($class).'" href="'.h(url('dashboard/course/'.$slug)).'">شروع دورهٔ رایگان ←</a>';
    }
    if (!$d['signed_in']) {
        return '<a class="'.h($class).'" href="'.h(url('login')).'">'.($d['free'] ? 'ورود و شروع رایگان' : 'برای خرید وارد شوید').'</a>';
    }
    if ($d['free']) {
        return '<a class="'.h($class).'" href="'.h(url('register')).'">ثبت‌نام رایگان و شروع ←</a>';
    }
    ob_start();
    form_start('cart/add');
    echo '<input type="hidden" name="csrf" value="'.h(csrf()).'"><input type="hidden" name="key" value="'.h('course:'.$slug).'">'
        .'<button class="'.h($class).'">افزودن به سبد خرید'.($withPrice ? ' · '.money((int)$d['price']) : '').'</button></form>';
    return (string)ob_get_clean();
}

// One inline mark per account. They are drawn here rather than loaded as files
// so the profile card has no extra requests and the icons stay one weight.
function course_social_icon(string $name): string {
    $paths=[
        'instagram'=>'<rect x="4" y="4" width="16" height="16" rx="4.6" fill="none" stroke="currentColor" stroke-width="1.7"/><circle cx="12" cy="12" r="3.5" fill="none" stroke="currentColor" stroke-width="1.7"/><circle cx="16.9" cy="7.1" r="1.05" fill="currentColor"/>',
        'telegram'=>'<path d="M20.4 5.1 3.9 11.4c-.9.3-.9 1.1-.1 1.35l4.1 1.3 1.6 4.9c.2.6.5.75 1 .3l2.4-2.3 4.1 3c.7.4 1.2.2 1.4-.7l2.6-12c.2-.9-.4-1.3-1.1-1.05Z" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linejoin="round"/><path d="M8.1 12.9 17 7.2l-6.6 6.2-.3 3.2" fill="none" stroke="currentColor" stroke-width="1.4" stroke-linejoin="round"/>',
        'bale'=>'<path d="M12 4.2c-4.3 0-7.8 3.2-7.8 7.2 0 2.3 1.1 4.3 2.9 5.6v3.1l2.7-1.6c.7.15 1.45.23 2.2.23 4.3 0 7.8-3.2 7.8-7.2S16.3 4.2 12 4.2Z" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linejoin="round"/><path d="m8.9 12.1 2.2 2.1 3.9-4.1" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/>',
    ];
    $body=$paths[$name] ?? '<circle cx="12" cy="12" r="4" fill="currentColor"/>';
    return '<svg class="cp-social__icon" viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" focusable="false">'.$body.'</svg>';
}

// The bottom bar's mark: a course tile rather than the cover in miniature, so
// the bar reads as one control at a glance and costs no extra request.
function course_bar_icon(): string {
    return '<svg viewBox="0 0 32 32" width="30" height="30" focusable="false">'
        .'<rect x="3.5" y="6.5" width="25" height="19" rx="4" fill="currentColor" fill-opacity=".1" stroke="currentColor" stroke-width="1.8"/>'
        .'<path d="M3.5 12.5h25" stroke="currentColor" stroke-width="1.6" stroke-opacity=".55"/>'
        .'<circle cx="7.6" cy="9.5" r="1" fill="currentColor"/>'
        .'<path d="M12 17.2h8M12 21h5.5" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/>'
        .'</svg>';
}

// ---- The page ------------------------------------------------------------

function render_course_page(array $course,?array $me): void {
    $d=course_page_data($course,$me);
    $slug=(string)$course['slug'];
    $profile=COURSE_PROFILES[$slug] ?? [];
    $score=course_page_score($course);
    $minutesLabel=$d['minutes']!==null ? fa($d['minutes']).' دقیقه' : 'مدت ثبت نشده';
    $lessonCount=count($d['lessons']);

    head_page($course['title'],$course['description'],false,true);
    notice();

    echo '<main class="lp course-page"><div class="lp__container cp">';

    // -------- Main column -------------------------------------------------
    // Four children in one grid: the opening block (breadcrumb, title,
    // video) spans the reading column and the purchase panel sits beside
    // it; everything after the video is the reading column again. On one
    // column the DOM order puts the price and its action right under the
    // video, so the buy panel never ends up below the whole page.
    echo '<div class="cp__intro">';

    echo '<nav class="course-breadcrumb" aria-label="مسیر صفحه"><a href="'.h(url('')).'">خانه</a><span aria-hidden="true">/</span><a href="'.h(url('courses')).'">دوره‌ها</a><span aria-hidden="true">/</span><span aria-current="page">'.h($course['title']).'</span></nav>';

    echo '<header class="cp-hero">';
    echo '<ul class="cp-chips" aria-label="مشخصات کوتاه دوره">';
    echo '<li class="cp-chip cp-chip--brand">'.($d['free'] ? 'دورهٔ رایگان' : 'دورهٔ پروژه‌محور').'</li>';
    if (!empty($profile['level'])) echo '<li class="cp-chip">سطح: '.h($profile['level']).'</li>';
    echo '<li class="cp-chip">'.fa($lessonCount).' جلسه</li>';
    if ($d['minutes']!==null) echo '<li class="cp-chip">'.$minutesLabel.'</li>';
    echo '</ul>';
    echo '<h1 class="cp-hero__title" id="course-title">'.h($course['title']).'</h1>';
    echo '<p class="cp-hero__lede">'.h($course['description']).'</p>';
    // A score with no records says nothing useful here; the reviews section
    // further down states the empty case once, so the page never repeats it.
    if ($score['supported'] && $score['total']>0) echo course_score_display($score);
    echo '</header>';

    // Media: the course clip behind its own cover, or the first lesson video.
    if ($d['intro']!==null) {
        $video=$d['intro'];
        echo '<section class="cp-media" aria-labelledby="course-preview-title"><h2 class="cp-sr" id="course-preview-title">'.h($video['title']).'</h2>';
        if ($video['poster']!==null) {
            echo '<div class="course-preview__frame course-preview__frame--poster">'
                .'<button type="button" class="course-preview__poster" data-aparat-video="'.h(course_preview_embed($video['hash'])).'" aria-label="'.h('پخش '.$video['title']).'">'
                .'<img src="'.h(url($video['poster'])).'" alt="'.h('کاور '.$video['title'].' — '.$course['title']).'" width="1338" height="753" loading="eager" decoding="async">'
                .'<span class="course-preview__play" aria-hidden="true"><svg viewBox="0 0 24 24" focusable="false"><path d="M8 5.5v13l11-6.5z"/></svg></span>'
                .'</button>'
                .'<noscript><a class="course-preview__fallback" href="'.h(lesson_aparat_watch($video['hash'])).'">دیدن ویدیو در آپارات</a></noscript>'
                .'</div>';
        } else {
            echo '<div class="course-preview__frame"><iframe src="'.h(lesson_aparat_frame($video['hash'])).'" title="پیش‌نمایش '.h($video['title']).'" loading="lazy" allowfullscreen></iframe></div>';
        }
        echo '</section>';
    }
    echo '</div>';

    $ctaClass='lp__btn lp__btn--primary lp__btn--block';
    echo '<aside class="cp__aside" aria-label="خرید و دسترسی">';
    echo '<div class="cp-buy">';
    if (!empty($profile['cover'])) {
        $cover=$profile['cover'];
        echo '<div class="cp-buy__cover"><img src="'.h(url($cover['src'])).'" alt="'.h($cover['alt']).'" width="'.(int)$cover['width'].'" height="'.(int)$cover['height'].'" loading="eager" decoding="async"></div>';
    }
    echo '<h2 class="cp-buy__title">'.h($course['title']).'</h2>';

    if ($d['owned']) {
        echo '<p class="cp-buy__price cp-buy__price--owned">'.course_pin().'دسترسی فعال</p>';
    } elseif ($d['free']) {
        echo '<p class="cp-buy__price">'.course_pin().'رایگان</p>';
    } else {
        // The price is the loudest type in the card: it is what the reader is
        // deciding about, so the amount is set apart from the surrounding copy.
        echo '<p class="cp-buy__price">'.course_pin().'<span class="cp-buy__amount">'.money((int)$d['price']).'</span></p>';
    }

    echo '<p class="cp-buy__note">'.h(course_page_access_note($course,$d)).'</p>';
    echo '<div class="cp-buy__cta">'.course_page_cta_main($course,$d,$ctaClass,false).'</div>';

    echo '<ul class="cp-buy__list">';
    echo '<li>'.fa($lessonCount).' جلسهٔ منتشرشده</li>';
    if ($d['minutes']!==null) echo '<li>'.$minutesLabel.' محتوا</li>';
    if ($d['quiz_count']>0) echo '<li>آزمون پایان هر جلسه</li>';
    if (!empty($profile['format'])) echo '<li>'.h($profile['format']).'</li>';
    echo '</ul>';

    echo '</div>';

    if (!empty($profile['instructor'])) {
        $ins=$profile['instructor'];
        echo '<div class="cp-aside-card">';
        echo '<img class="cp-aside-card__photo" src="'.h(url($ins['photo'])).'" alt="'.h($ins['name']).'" width="64" height="64" loading="lazy" decoding="async">';
        echo '<span class="cp-aside-card__label">مدرس</span><span class="cp-aside-card__name">'.h($ins['name']).'</span>';
        echo '<a class="cp-aside-card__link" href="#cp-instructor-title">معرفی مدرس ←</a>';
        echo '</div>';
    }
    echo '</aside>';

    echo '<div class="cp__body">';

    // Introduction: a scannable summary first, the full text behind a control.
    // The long paragraphs come from the course's own registry entry; without
    // one the section keeps the short description and offers nothing to expand.
    echo '<section class="cp-section" aria-labelledby="cp-intro-title">';
    echo '<h2 class="cp-section__title" id="cp-intro-title">این دوره چه چیزی به تو می‌دهد؟</h2>';
    $long=$profile['intro_long'] ?? [];
    echo '<p class="cp-section__body">'.h($long[0] ?? $course['description']).'</p>';
    if (count($long)>1) {
        $id='cp-intro-more';
        echo '<div class="cp-reveal" id="'.$id.'" hidden>';
        foreach (array_slice($long,1) as $paragraph) echo '<p class="cp-section__body">'.h($paragraph).'</p>';
        echo '</div>';
        echo '<button type="button" class="cp-reveal__toggle" aria-expanded="false" aria-controls="'.$id.'">مشاهده بیشتر</button>';
    }
    echo '</section>';

    // Learning outcomes: the published lessons with the summary their author
    // wrote for each one.
    echo '<section class="cp-section" aria-labelledby="cp-outcomes-title">';
    echo '<h2 class="cp-section__title" id="cp-outcomes-title">در پایان دوره چه کارهایی انجام می‌دهی</h2>';
    if ($d['lessons']) {
        echo '<ul class="cp-outcomes">';
        foreach ($d['lessons'] as $lesson) {
            $summary=trim(strip_tags((string)$lesson['content']));
            $short=preg_split('/\R/u',$summary)[0] ?? $summary;
            echo '<li><span class="cp-outcomes__title">'.h($lesson['title']).'</span>';
            if ($short!=='') echo '<span class="cp-outcomes__desc">'.h($short).'</span>';
            echo '</li>';
        }
        echo '</ul>';
    } else {
        echo '<p class="cp-empty">جلسه‌ای برای این دوره منتشر نشده است.</p>';
    }
    echo '</section>';

    // Curriculum
    echo '<section class="cp-section cp-curriculum" id="course-curriculum" aria-labelledby="curriculum-title">';
    echo '<div class="cp-section__head"><h2 class="cp-section__title" id="curriculum-title">سرفصل‌ها</h2><p class="cp-section__meta">'.fa($lessonCount).' جلسه · '.$minutesLabel.'</p></div>';
    if ($d['lessons']) {
        $canOpen=$d['owned']||$d['free'];
        $previewId=$d['preview']['id'] ?? 0;
        echo '<ol class="course-curriculum">';
        foreach ($d['lessons'] as $index=>$lesson) {
            $id=(int)$lesson['id'];
            $isPreview=$id===$previewId;
            $files=course_lesson_attachments($slug,(int)$lesson['position']);
            $summary=trim(strip_tags((string)$lesson['content']));
            if (mb_strlen($summary)>180) $summary=mb_substr($summary,0,180).'…';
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
    echo '</section>';

    // Course details — only the fields that hold a real value.
    $details=[];
    if (!empty($profile['level'])) $details[]=['سطح',$profile['level']];
    if (!empty($profile['language'])) $details[]=['زبان',$profile['language']];
    if (!empty($profile['format'])) $details[]=['شکل آموزش',$profile['format']];
    $details[]=['تعداد جلسه',fa($lessonCount).' جلسه'];
    if ($d['minutes']!==null) $details[]=['مدت دوره',$minutesLabel];
    if ($d['quiz_count']>0) $details[]=['آزمون',fa($d['quiz_count']).' آزمون پایان جلسه'];
    $details[]=['دسترسی',$d['free'] ? 'رایگان برای همه' : 'مادام‌العمر پس از خرید'];
    echo '<section class="cp-section" aria-labelledby="cp-details-title"><h2 class="cp-section__title" id="cp-details-title">جزئیات دوره</h2><dl class="cp-details">';
    foreach ($details as [$label,$value]) echo '<div class="cp-details__row"><dt>'.h($label).'</dt><dd>'.h($value).'</dd></div>';
    echo '</dl></section>';

    // Audience + prerequisites + tools
    if (!empty($profile['audience'])) {
        echo '<section class="cp-section" aria-labelledby="cp-audience-title"><h2 class="cp-section__title" id="cp-audience-title">این دوره برای چه کسی است؟</h2><ul class="cp-bullets">';
        foreach ($profile['audience'] as $line) echo '<li>'.h($line).'</li>';
        echo '</ul>';
        if (!empty($profile['prerequisites'])) {
            echo '<h3 class="cp-subtitle">پیش‌نیازها</h3><ul class="cp-bullets cp-bullets--muted">';
            foreach ($profile['prerequisites'] as $line) echo '<li>'.h($line).'</li>';
            echo '</ul>';
        }
        if (!empty($profile['tools'])) {
            echo '<h3 class="cp-subtitle">ابزارهایی که لازم داری</h3><ul class="cp-tools">';
            foreach ($profile['tools'] as $line) echo '<li>'.h($line).'</li>';
            echo '</ul>';
        }
        echo '</section>';
    }

    // Instructor: portrait centred above the name, the introduction under it,
    // then the accounts the brand actually runs. Nothing is claimed about
    // qualifications the project does not record.
    if (!empty($profile['instructor'])) {
        $ins=$profile['instructor'];
        echo '<section class="cp-section cp-instructor" aria-labelledby="cp-instructor-title">';
        echo '<div class="cp-instructor__card">';
        echo '<div class="cp-instructor__photo"><img src="'.h(url($ins['photo'])).'" alt="'.h('پرترهٔ '.$ins['name'].'، مدرس دوره').'" width="'.(int)$ins['width'].'" height="'.(int)$ins['height'].'" loading="lazy" decoding="async"></div>';
        echo '<span class="cp-eyebrow">مدرس دوره</span>';
        echo '<h2 class="cp-section__title" id="cp-instructor-title">'.h($ins['name']).'</h2>';
        echo '<p class="cp-instructor__meta">'.h($ins['role']).' · Noventix</p>';
        echo '<p class="cp-section__body">'.h($ins['intro']).'</p>';
        if (!empty($ins['social'])) {
            echo '<ul class="cp-social" aria-label="شبکه‌های اجتماعی Noventix">';
            foreach ($ins['social'] as $link) {
                echo '<li><a href="'.h($link['href']).'" target="_blank" rel="noopener noreferrer" aria-label="'.h($link['label'].'، '.$link['handle']).'">'
                    .course_social_icon((string)$link['icon'])
                    .'<span class="cp-social__label">'.h($link['label']).'</span>'
                    .'<span class="cp-social__handle" dir="ltr">'.h($link['handle']).'</span>'
                    .'</a></li>';
            }
            echo '</ul>';
        }
        echo '</div></section>';
    }

    // Files hold the course material itself, so the list is access-gated.
    if ($d['owned']||$d['free']) {
        $groups=[];
        foreach ($d['lessons'] as $lesson) {
            $files=course_lesson_attachments($slug,(int)$lesson['position']);
            if ($files) $groups[]=['title'=>$lesson['title'],'files'=>$files];
        }
        if ($groups) {
            echo '<section class="cp-section" aria-labelledby="course-resources-title"><h2 class="cp-section__title" id="course-resources-title">فایل‌های همراه دوره</h2><p class="cp-section__meta">هر فایل به همان جلسه‌ای تعلق دارد که در آن به کار می‌رود.</p><div class="course-resources__grid">';
            foreach ($groups as $group) {
                echo '<div class="course-resources__group"><h3>'.h($group['title']).'</h3><ul>';
                foreach ($group['files'] as [$file,$label]) echo '<li><a href="'.h(url('assets/course/'.$file)).'" download><span>'.h($label).'</span><small dir="ltr">'.h($file).'</small></a></li>';
                echo '</ul></div>';
            }
            echo '</div></section>';
        }
    }

    // FAQ: a button-driven accordion rather than <details>, because a closing
    // <details> cannot animate its height and the panel would snap shut. The
    // button keeps aria-expanded and aria-controls, so keyboard and screen
    // readers get the same state the animation shows.
    echo '<section class="cp-section" aria-labelledby="course-faq-title"><h2 class="cp-section__title" id="course-faq-title">پرسش‌های متداول</h2><div class="cp-faq">';
    foreach (course_page_faq($course,$d) as $i=>[$q,$a]) {
        $panelId='cp-faq-panel-'.$i;
        echo '<div class="cp-faq__item" style="--lp-i:'.$i.'">'
            .'<h3 class="cp-faq__heading"><button type="button" class="cp-faq__trigger" aria-expanded="false" aria-controls="'.$panelId.'">'
            .'<span class="cp-faq__question">'.h($q).'</span>'
            .'<span class="cp-faq__mark" aria-hidden="true"></span>'
            .'</button></h3>'
            .'<div class="cp-faq__body" id="'.$panelId.'" role="region" hidden><p>'.h($a).'</p></div>'
            .'</div>';
    }
    echo '</div></section>';

    // Rating & reviews: the backend has neither, so the page says so in the
    // score display and does not dress up an empty section as social proof.
    echo '<section class="cp-section cp-reviews" aria-labelledby="cp-reviews-title">';
    echo '<h2 class="cp-section__title" id="cp-reviews-title">تجربه و نظرات شما</h2>';
    echo '<div class="cp-reviews__panel">'.course_score_display($score);
    echo '<p class="cp-reviews__note">'.($score['supported'] && $score['total']>0
        ? 'میانگین از '.fa($score['total']).' امتیاز ثبت‌شدهٔ تأییدشده محاسبه شده است.'
        : 'سامانهٔ امتیازدهی دوره هنوز راه‌اندازی نشده است؛ به‌جای نمایش عدد ساختگی، اینجا خالی می‌ماند.').'</p></div>';
    echo '</section>';

    echo '</div>';

    echo '</div></main>';

    // The bottom bar carries the same decision as the sidebar, for a reader who
    // has scrolled past it. It is the only bar of its kind on the page, and it
    // is hidden until the sidebar is out of view, so the two never compete.
    echo '<div class="cp-bar" hidden>'
        .'<div class="cp-bar__inner">'
        .'<div class="cp-bar__lead">'
        .'<span class="cp-bar__icon" aria-hidden="true">'.course_bar_icon().'</span>'
        .'<span class="cp-bar__text"><span class="cp-bar__title">'.h($course['title']).'</span><span class="cp-bar__sub">'.h($profile['level'] ?? 'دوره‌ای از Noventix').' · '.fa($lessonCount).' جلسه</span></span>'
        .'</div>'
        .'<div class="cp-bar__action">'
        .'<span class="cp-bar__price">'.($d['owned'] ? 'دسترسی فعال' : ($d['free'] ? 'رایگان' : money((int)$d['price']))).'</span>'
        .course_page_cta_main($course,$d,'lp__btn lp__btn--primary cp-bar__cta',false)
        .'</div></div></div>';

    foot_page();
}
