<?php
declare(strict_types=1);

// One course page for every course. Everything here is read from the course
// and lesson rows: there is no per-course text in this file, so a new published
// course gets the same page without a single line being copied. Sections that
// would need data the schema does not have are simply not rendered — an omitted
// section is honest, an invented one is not.

// ---- Data ---------------------------------------------------------------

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
    $owned=$signedIn && entitlement_holds_course($me,(string)$course['slug']);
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

    // Access is the same rule the lessons follow: a free course is open to
    // everyone, a paid one only to its buyer. Video and syllabus both read it,
    // so the page can never show a play control that the workspace refuses.
    $canOpen=$owned||$free;
    $score=course_review_summary((int)$course['id']);
    $mine=$signedIn ? course_review_mine((int)$course['id'],(int)$me['id']) : null;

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
        'can_open'=>$canOpen,
        'review_count'=>$score['total'],
        'review_average'=>$score['average'],
        'review_mine'=>$mine,
        'viewer_id'=>$signedIn ? (int)$me['id'] : 0,
        'is_admin'=>$signedIn && ($me['role'] ?? '')==='admin',
    ];
}

// Learning outcomes are the published lesson titles themselves — the only
// truthful statement this data supports about what the course teaches.
function course_page_outcomes(array $lessons): array {
    return array_map(static fn(array $l): string=>(string)$l['title'],$lessons);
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

// ---- Reviews and ratings -------------------------------------------------
// The table holds one row per learner per course. The unique key is the whole
// duplicate guard: a second submission updates the learner's own row instead of
// adding a second voice, so no one can inflate a score by resubmitting, and the
// average is always computed from rows that exist rather than a stored number.

const COURSE_REVIEW_MAX_BODY=2000;
const COURSE_REVIEW_COOLDOWN=20;

// The migration runs on every request, but a database that predates it must
// still render a course page. Asking once keeps the section honest instead of
// throwing on a missing table.
function course_reviews_available(): bool {
    static $ok=null;
    if ($ok===null) {
        $driver=db()->getAttribute(PDO::ATTR_DRIVER_NAME);
        $ok=$driver==='mysql'
            ? (bool)q("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='course_reviews'")->fetchColumn()
            : (bool)q("SELECT 1 FROM sqlite_master WHERE type='table' AND name='course_reviews'")->fetchColumn();
    }
    return $ok;
}

function course_review_summary(int $courseId): array {
    if (!course_reviews_available()) return ['total'=>0,'average'=>null];
    $row=q('SELECT COUNT(*) AS total,AVG(rating) AS avg FROM course_reviews WHERE course_id=? AND status=?',[$courseId,'approved'])->fetch();
    $total=(int)($row['total'] ?? 0);
    return ['total'=>$total,'average'=>$total>0 ? round((float)$row['avg'],1) : null];
}

function course_review_mine(int $courseId,int $userId): ?array {
    if (!course_reviews_available()) return null;
    $row=q('SELECT id,rating,body FROM course_reviews WHERE course_id=? AND user_id=?',[$courseId,$userId])->fetch();
    return $row ?: null;
}

// Public reviews, newest first. Only the display name and the initial are
// selected: a review never carries a phone number or any other private field.
function course_review_distribution(int $courseId): array {
    $out=[5=>0,4=>0,3=>0,2=>0,1=>0];
    if (!course_reviews_available()) return $out;
    foreach (q('SELECT rating,COUNT(*) AS total FROM course_reviews WHERE course_id=? AND status=? GROUP BY rating',[$courseId,'approved'])->fetchAll() as $row) {
        $star=(int)$row['rating'];
        if (isset($out[$star])) $out[$star]=(int)$row['total'];
    }
    return $out;
}

function course_reviews_for(int $courseId,int $limit=12): array {
    if (!course_reviews_available()) return [];
    $limit=max(1,min(50,$limit));
    return q('SELECT r.id,r.user_id,r.rating,r.body,r.created_at,u.name
              FROM course_reviews r JOIN users u ON u.id=r.user_id
              WHERE r.course_id=? AND r.status=?
              ORDER BY r.created_at DESC, r.id DESC LIMIT '.$limit,[$courseId,'approved'])->fetchAll();
}

/* A review is written by someone who holds the course: that is the same rule
 * that opens the lessons, so a review always describes the course as taught and
 * an account cannot be created only to move a score. Every field is validated
 * here; the browser's own checks are a convenience, not the guard. */
function course_review_submit(array $u): never {
    $slug=trim((string)($_POST['course'] ?? ''));
    $course=q("SELECT id,slug FROM courses WHERE slug=? AND status='published'",[$slug])->fetch();
    if (!$course) { http_response_code(404); exit; }
    $target='course/'.$course['slug'].'#reviews';

    if (!course_reviews_available()) {
        flash('ثبت نظر هنوز روی این سامانه فعال نیست.','error');
        redirect($target);
    }
    $rating=filter_var($_POST['rating'] ?? '',FILTER_VALIDATE_INT);
    if ($rating===false || $rating<1 || $rating>5) {
        flash('برای ثبت نظر، یک امتیاز از ۱ تا ۵ ستاره انتخاب کن.','error');
        redirect($target);
    }
    $body=trim((string)($_POST['body'] ?? ''));
    if (mb_strlen($body)>COURSE_REVIEW_MAX_BODY) {
        flash('متن نظر باید حداکثر ۲۰۰۰ نویسه باشد.','error');
        redirect($target);
    }
    if (!entitlement_holds_course($u,(string)$course['slug'])) {
        flash('ثبت نظر و امتیاز پس از دسترسی به دوره فعال می‌شود.','error');
        redirect($target);
    }
    // A double click or an impatient refresh must not become a write storm; the
    // ceiling is per session and per course, and expires on its own.
    $key='review_last_'.(int)$course['id'];
    $last=(int)($_SESSION[$key] ?? 0);
    if ($last>0 && time()-$last<COURSE_REVIEW_COOLDOWN) {
        flash('نظرت همین حالا ثبت شده است؛ برای تغییر آن چند لحظه صبر کن.','error');
        redirect($target);
    }

    if (db()->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql') {
        q('INSERT INTO course_reviews(course_id,user_id,rating,body,status) VALUES (?,?,?,?,?)
           ON DUPLICATE KEY UPDATE rating=VALUES(rating),body=VALUES(body),status=\'approved\',updated_at=CURRENT_TIMESTAMP',
            [(int)$course['id'],(int)$u['id'],(int)$rating,$body,'approved']);
    } else {
        q('INSERT INTO course_reviews(course_id,user_id,rating,body,status) VALUES (?,?,?,?,?)
           ON CONFLICT(course_id,user_id) DO UPDATE SET rating=excluded.rating,body=excluded.body,status=\'approved\',updated_at=CURRENT_TIMESTAMP',
            [(int)$course['id'],(int)$u['id'],(int)$rating,$body,'approved']);
    }
    $_SESSION[$key]=time();
    flash('نظر و امتیازت ثبت شد. ممنون که تجربه‌ات را نوشتی.');
    redirect($target);
}

// ---- Presentation helpers -------------------------------------------------

// The brand pin: a page-level marker used only next to the price, never
// everywhere. It is its own element so the value beside it stays real,
// selectable HTML rather than part of an image.
/* Removing a review. The author may remove their own; an admin may remove any,
 * which is the moderation path the desk uses. Both go through the same server
 * check, so a hand-crafted POST cannot remove someone else's words. */
function course_review_delete(array $u): never {
    $id=filter_var($_POST['review'] ?? '',FILTER_VALIDATE_INT);
    $review=($id!==false && $id>0 && course_reviews_available())
        ? q('SELECT r.id,r.user_id,c.slug FROM course_reviews r JOIN courses c ON c.id=r.course_id WHERE r.id=?',[(int)$id])->fetch()
        : null;
    if (!$review) { flash('این نظر پیدا نشد یا پیش‌تر حذف شده است.','error'); redirect('courses'); }
    $isOwner=(int)$review['user_id']===(int)$u['id'];
    if (!$isOwner && ($u['role'] ?? '')!=='admin') { http_response_code(403); exit('دسترسی مجاز نیست.'); }
    q('DELETE FROM course_reviews WHERE id=?',[(int)$review['id']]);
    flash($isOwner ? 'نظرت حذف شد.' : 'نظر انتخاب‌شده حذف شد.');
    redirect('course/'.$review['slug'].'#reviews');
}

function course_pin(string $class=''): string {
    return '<img class="cp-pin'.($class!=='' ? ' '.h($class) : '').'" src="/assets/icons/noventix-pin-marker.svg" alt="" width="14" height="14" aria-hidden="true">';
}

// The access state as one sentence, from the same flags the CTA uses.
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

// One mark per benefit card. They share a 24-unit grid and a 1.7 stroke so the
// four cards read as one family rather than four borrowed icons.
function course_benefit_icon(string $name): string {
    $paths=[
        'context'=>'<path d="M5 4.5h9.5L19 9v10.5H5z" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"/><path d="M14.5 4.5V9H19" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"/><path d="M8.5 12.5h7M8.5 16h4.5" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"/>',
        'agents'=>'<rect x="4" y="4" width="7" height="7" rx="2" fill="none" stroke="currentColor" stroke-width="1.7"/><rect x="13" y="13" width="7" height="7" rx="2" fill="none" stroke="currentColor" stroke-width="1.7"/><path d="M11 7.5h3.5A2.5 2.5 0 0 1 17 10v3" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"/><path d="M13 16.5H9.5A2.5 2.5 0 0 1 7 14v-3" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" opacity=".45"/>',
        'build'=>'<path d="M12 3.5 20 8v8l-8 4.5L4 16V8z" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linejoin="round"/><path d="M12 3.5V12m0 0 8-4m-8 4-8-4" fill="none" stroke="currentColor" stroke-width="1.4" stroke-linejoin="round" opacity=".5"/>',
        'features'=>'<circle cx="12" cy="12" r="8.2" fill="none" stroke="currentColor" stroke-width="1.7"/><path d="M12 7.8v4.6l3.2 2" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"/>',
    ];
    $body=$paths[$name] ?? '<circle cx="12" cy="12" r="7" fill="none" stroke="currentColor" stroke-width="1.7"/>';
    return '<svg viewBox="0 0 24 24" width="22" height="22" aria-hidden="true" focusable="false">'.$body.'</svg>';
}

function course_lock_icon(int $size=18): string {
    return '<svg viewBox="0 0 24 24" width="'.$size.'" height="'.$size.'" aria-hidden="true" focusable="false">'
        .'<rect x="4.6" y="10.2" width="14.8" height="10.3" rx="2.6" fill="none" stroke="currentColor" stroke-width="1.7"/>'
        .'<path d="M8.2 10.2V8a3.8 3.8 0 0 1 7.6 0v2.2" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"/>'
        .'<circle cx="12" cy="15.4" r="1.35" fill="currentColor"/>'
        .'</svg>';
}

function course_chevron(): string {
    return '<svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" focusable="false">'
        .'<path d="m6.5 9.5 5.5 5.5 5.5-5.5" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round"/>'
        .'</svg>';
}

function course_star_svg(bool $filled): string {
    return '<svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" focusable="false">'
        .'<path d="M12 3.6l2.55 5.35 5.85.78-4.3 4.03 1.1 5.8L12 16.75 6.8 19.56l1.1-5.8-4.3-4.03 5.85-.78z" '
        .($filled ? 'fill="currentColor"' : 'fill="none" stroke="currentColor" stroke-width="1.5"')
        .'/></svg>';
}

// Five stars with the filled ones standing for the value. The number is always
// printed beside them, so a screen reader never has to interpret the drawing.
function course_stars(float $value,string $class=''): string {
    $html='<span class="'.($class!=='' ? h($class).' ' : '').'crv-stars-icon" aria-hidden="true">';
    for ($i=1;$i<=5;$i++) $html.=course_star_svg($i<=(int)round($value));
    return $html.'</span>';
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

// ---- Blocks --------------------------------------------------------------

/* The video is the first thing on the page. A course that can be opened gets
 * the real player; a course the visitor does not hold shows its own cover with
 * the lock in front of it and no source at all, so nothing plays by accident. */
function course_video_block(array $course,array $d): string {
    $video=$d['intro'];
    if ($video===null) {
        return '<div class="cpv-video cpv-video--empty"><p>برای این دوره ویدیوی معرفی منتشر نشده است؛ جلسه‌ها را از سرفصل‌ها ببین.</p></div>';
    }
    $title=(string)$video['title'];
    $poster=$video['poster'];
    $open=$d['can_open'];

    $html='<div class="cpv-video">';
    if ($open && $poster!==null) {
        $html.='<div class="course-preview__frame course-preview__frame--poster">'
            .'<button type="button" class="course-preview__poster" data-aparat-video="'.h(course_preview_embed($video['hash'])).'" aria-label="'.h('پخش '.$title).'">'
            .'<img src="'.h(url($poster)).'" alt="'.h('کاور '.$title.' — '.$course['title']).'" width="1338" height="753" loading="eager" decoding="async">'
            .'<span class="course-preview__play" aria-hidden="true"><svg viewBox="0 0 24 24" focusable="false"><path d="M8 5.5v13l11-6.5z"/></svg></span>'
            .'</button>'
            .'<noscript><a class="course-preview__fallback" href="'.h(lesson_aparat_watch($video['hash'])).'">دیدن ویدیو در آپارات</a></noscript>'
            .'</div>';
    } elseif ($open) {
        $html.='<div class="course-preview__frame"><iframe src="'.h(lesson_aparat_frame($video['hash'])).'" title="'.h('پیش‌نمایش '.$title).'" loading="lazy" allowfullscreen></iframe></div>';
    } else {
        // The cover is the real course frame, not a stand-in: it shows what the
        // course looks like and the lock says exactly why it is not playing.
        $html.='<div class="course-preview__frame course-preview__frame--locked">';
        if ($poster!==null) $html.='<img class="cpv-video__poster" src="'.h(url($poster)).'" alt="'.h('کاور '.$title.' — '.$course['title']).'" width="1338" height="753" loading="eager" decoding="async">';
        $html.='<div class="cpv-video__lock">'
            .'<span class="cpv-video__lock-icon" aria-hidden="true">'.course_lock_icon(22).'</span>'
            .'<p class="cpv-video__lock-title">'.h($title).'</p>'
            .'<p class="cpv-video__lock-text">این ویدیو با خرید دوره باز می‌شود؛ همان پرداختی که همهٔ جلسه‌ها را باز می‌کند.</p>'
            .'<a class="cpv-video__lock-link" href="#cpv-access">دیدن شرایط دسترسی ←</a>'
            .'</div></div>';
    }
    return $html.'</div>';
}

/* The purple editorial card. The copy is the product owner's own text, kept
 * word for word; the card only gives it a surface, a rhythm and one small mark
 * so it reads as an editorial column rather than a promotion. */
function course_editorial_card(): string {
    return '<article class="cpv-editorial">'
        .'<span class="cpv-editorial__rule" aria-hidden="true"></span>'
        .'<p class="cpv-editorial__lead">قواعد بازی برنامه‌نویسی عوض شده است.</p>'
        .'<p>شرکت‌ها دیگر فقط به دنبال کسی نیستند که کد بنویسد؛ آن‌ها توسعه‌دهنده‌ای می‌خواهند که بتواند با کمک هوش مصنوعی، سریع‌تر فکر کند، هوشمندانه‌تر بسازد و باکیفیت‌تر تحویل دهد.</p>'
        .'<p>امروز توانایی استفاده از ابزارهای هوش مصنوعی، به‌اندازه تسلط بر یک زبان برنامه‌نویسی اهمیت دارد.</p>'
        .'<p class="cpv-editorial__close">این دوره نقطه شروع تو برای ورود به همین مسیر است.</p>'
        .'</article>';
}

/* A run time the way a learner reads it: hours first, and the leftover minutes
 * only when there are some. 120 minutes is «۲ ساعت», 145 is «۲ ساعت و ۲۵ دقیقه»,
 * and anything under an hour stays in minutes rather than becoming «۰ ساعت». */
function course_duration_hours(?int $minutes): string {
    if ($minutes===null || $minutes<=0) return 'مدت ثبت نشده';
    if ($minutes<60) return fa($minutes).' دقیقه';
    $hours=intdiv($minutes,60);
    $rest=$minutes%60;
    return $rest===0 ? fa($hours).' ساعت' : fa($hours).' ساعت و '.fa($rest).' دقیقه';
}

/* The facts card: what the course is, what it costs, and how to get in. Rows
 * keep one shape — the label on the right, the value on the left — and only
 * rows backed by real data are built. */
function course_facts_card(array $course,array $d,string $minutesLabel,int $lessonCount): string {
    $profile=COURSE_PROFILES[(string)$course['slug']] ?? [];
    $ctaClass='lp__btn lp__btn--primary lp__btn--block';

    $html='<section class="cpv-facts" id="cpv-access" aria-labelledby="cpv-facts-title">';
    $html.='<div class="cpv-facts__head">';
    if (!empty($profile['cover'])) {
        $cover=$profile['cover'];
        $html.='<div class="cpv-facts__cover"><img src="'.h(url($cover['src'])).'" alt="'.h($cover['alt']).'" width="'.(int)$cover['width'].'" height="'.(int)$cover['height'].'" loading="eager" decoding="async"></div>';
    }
    $html.='<div class="cpv-facts__intro"><h1 class="cpv-facts__title" id="cpv-facts-title" tabindex="-1">'.h($course['title']).'</h1>';
    if ($d['owned']) {
        $html.='<div class="cpv-facts__price cpv-facts__price--owned">'.course_pin().'<span class="cpv-facts__price-label">وضعیت</span><span class="cpv-facts__price-value">دسترسی فعال</span></div>';
    } elseif ($d['free']) {
        $html.='<div class="cpv-facts__price cpv-facts__price--free">'.course_pin().'<span class="cpv-facts__price-label">قیمت دوره</span><span class="cpv-facts__price-value">رایگان</span></div>';
    } else {
        // The amount stands alone at full size; the unit is a quiet suffix, so
        // the number is what the eye lands on rather than a run-on sentence.
        $html.='<div class="cpv-facts__price">'.course_pin().'<span class="cpv-facts__price-label">قیمت دوره</span>'
            .'<span class="cpv-facts__price-value"><span class="cpv-facts__amount">'.fa(number_format((int)$d['price'],0,'.','٬')).'</span>'
            .'<small class="cpv-facts__unit">تومان</small></span></div>';
    }
    $html.='</div></div>';
    $html.='<p class="cpv-facts__note">'.h(course_page_access_note($course,$d)).'</p>';
    $html.='<div class="cpv-facts__cta">'.course_page_cta_main($course,$d,$ctaClass,false).'</div>';

    $rows=[];
    if (!empty($profile['level'])) $rows[]=['سطح',$profile['level']];
    if (!empty($profile['format'])) $rows[]=['نوع آموزش',$profile['format']];
    $rows[]=['جلسه‌ها',$lessonCount>0 ? fa($lessonCount).' جلسه' : 'در حال انتشار'];
    if ($d['minutes']!==null) $rows[]=['مدت دوره',$minutesLabel];
    if ($d['quiz_count']>0) $rows[]=['ارزیابی',fa($d['quiz_count']).' آزمون پایان جلسه'];
    if (!empty($profile['instructor']['name'])) $rows[]=['مدرس',$profile['instructor']['name']];

    if ($rows) {
        $html.='<dl class="cpv-facts__rows">';
        foreach ($rows as [$label,$value]) {
            $html.='<div class="cpv-facts__row"><dt>'.h($label).'</dt><dd>'.h($value).'</dd></div>';
        }
        $html.='</dl>';
    }
    return $html.'</section>';
}

/* The syllabus: one row per lesson with its own duration under the title and
 * one action on the left. The action is a real link only for a viewer who can
 * open the lesson; otherwise it is inert text with the lock beside it. The
 * workspace still decides, so hiding the link is a courtesy, not the guard. */
function course_syllabus(array $course,array $d,string $minutesLabel): string {
    $slug=(string)$course['slug'];
    $lessons=$d['lessons'];
    $html='<section class="cpv-section cpv-syllabus" id="syllabus" aria-labelledby="syllabus-title">';
    $html.='<div class="cpv-section__head"><h2 class="cpv-section__title" id="syllabus-title">سرفصل‌ها</h2>';
    $html.='<p class="cpv-section__meta">'.fa(count($lessons)).' جلسه'.($d['minutes']!==null ? ' · '.$minutesLabel : '').'</p></div>';
    if (!$lessons) {
        return $html.'<p class="cpv-empty">جلسه‌ای برای این دوره منتشر نشده است.</p></section>';
    }
    $html.='<ol class="cpv-syllabus__list">';
    foreach ($lessons as $lesson) {
        $id=(int)$lesson['id'];
        $duration=$lesson['duration_minutes']!==null ? fa((int)$lesson['duration_minutes']).' دقیقه' : 'مدت ثبت نشده';
        $html.='<li class="cpv-lesson">'
            .'<span class="cpv-lesson__text"><span class="cpv-lesson__title">'.h($lesson['title']).'</span>'
            .'<span class="cpv-lesson__time">'.$duration.'</span></span>';
        if ($d['can_open']) {
            $html.='<a class="cpv-lesson__action" href="'.h(url('dashboard/course/'.$slug.'?lesson='.$id)).'">'
                .'<svg viewBox="0 0 24 24" width="16" height="16" aria-hidden="true" focusable="false"><path d="M8.5 5.6v12.8l9.5-6.4z" fill="currentColor"/></svg>'
                .'<span>مشاهده ویدیو</span></a>';
        } else {
            $html.='<span class="cpv-lesson__action is-locked" aria-disabled="true">'
                .course_lock_icon(15).'<span>مشاهده ویدیو</span></span>';
        }
        $html.='</li>';
    }
    return $html.'</ol></section>';
}

/* The reviews section. The average is computed from rows that exist; with no
 * rows the section says so instead of printing a score nobody entered. */
function course_reviews_section(array $course,array $d): string {
    $slug=(string)$course['slug'];
    $average=$d['review_average'];
    $count=$d['review_count'];
    $reviews=course_reviews_for((int)$course['id']);
    $mine=$d['review_mine'];
    $viewerId=(int)($d['viewer_id'] ?? 0);
    $isAdmin=(bool)($d['is_admin'] ?? false);

    $html='<section class="cpv-section cp-reviews" id="reviews" aria-labelledby="cp-reviews-title">';
    $html.='<div class="cpv-section__head"><h2 class="cpv-section__title" id="cp-reviews-title">نظرات و امتیازها</h2></div>';

    // The score: one large figure, its stars and the count, beside the spread of
    // the five ratings. Only real rows feed it, so an empty course shows nothing.
    if ($count>0) {
        $dist=course_review_distribution((int)$course['id']);
        $html.='<div class="crv-score">'
            .'<div class="crv-score__lead"><span class="crv-score__figure"><span class="crv-score__value">'.fa(number_format((float)$average,1,'.','')).'</span>'
            .'<span class="crv-score__of">از ۵</span></span>'
            .'<span class="crv-score__stars">'.course_stars((float)$average).'</span>'
            .'<span class="crv-score__count">'.fa($count).' نظر ثبت‌شده</span></div>'
            .'<ul class="crv-score__bars" aria-label="پراکندگی امتیازها">';
        foreach ([5,4,3,2,1] as $star) {
            $number=$dist[$star] ?? 0;
            $percent=$count>0 ? (int)round($number*100/$count) : 0;
            $html.='<li><span class="crv-score__star">'.fa($star).' ستاره</span>'
                .'<span class="crv-score__track"><span class="crv-score__fill" style="width:'.$percent.'%"></span></span>'
                .'<span class="crv-score__num">'.fa($number).'</span></li>';
        }
        $html.='</ul></div>';
    }

    if ($d['signed_in'] && $d['can_open'] && course_reviews_available()) {
        $rating=(int)($mine['rating'] ?? 0);
        $body=(string)($mine['body'] ?? '');
        $form='<form class="crv-form" method="post" action="'.h(url('course/review')).'">'
            .'<input type="hidden" name="csrf" value="'.h(csrf()).'">'
            .'<input type="hidden" name="course" value="'.h($slug).'">'
            .'<fieldset class="crv-form__stars"><legend>امتیاز تو به این دوره</legend><div class="crv-stars" dir="ltr">';
        for ($i=1;$i<=5;$i++) {
            $form.='<label class="crv-star"><input type="radio" name="rating" value="'.$i.'"'.($rating===$i ? ' checked' : '').($i===1 ? ' required' : '').'>'
                .'<span class="crv-star__graphic">'.course_star_svg(true).'</span>'
                .'<span class="sr-only">'.fa($i).' ستاره</span></label>';
        }
        $form.='</div></fieldset>'
            .'<label class="crv-form__label" for="crv-body">نظرت دربارهٔ این دوره</label>'
            .'<textarea class="crv-form__input" id="crv-body" name="body" rows="4" maxlength="'.COURSE_REVIEW_MAX_BODY.'" placeholder="چه چیزی یاد گرفتی و چه چیزی می‌توانست بهتر باشد؟">'.h($body).'</textarea>'
            .'<div class="crv-form__foot"><button class="lp__btn lp__btn--primary" type="submit">'.($mine ? 'به‌روزرسانی نظر' : 'ثبت نظر').'</button>'
            .'<span class="crv-form__hint">نظرت بلافاصله زیر همین بخش منتشر می‌شود.</span></div>'
            .'</form>';

        if ($mine) {
            // Once a review exists the input stays closed. The button below is
            // the way back in: it opens the same form, prefilled, for a new
            // review or an edit.
            $html.='<details class="crv-compose"><summary class="crv-compose__toggle">'
                .'<span class="crv-compose__label">ثبت نظر جدید</span>'
                .'<span class="crv-compose__meta">نظر فعلی تو: '.fa((int)$mine['rating']).' ستاره</span>'
                .'</summary>'.$form
                .'<form class="crv-compose__delete" method="post" action="'.h(url('course/review/delete')).'">'
                .'<input type="hidden" name="csrf" value="'.h(csrf()).'">'
                .'<input type="hidden" name="review" value="'.(int)$mine['id'].'">'
                .'<button type="submit" class="crv-del">حذف نظر من</button></form>'
                .'</details>';
        } else {
            $html.=$form;
        }
    } elseif (!$d['signed_in']) {
        $html.='<div class="crv-gate"><p class="crv-gate__text">برای ثبت نظر و امتیاز وارد حساب خود شو. ثبت‌نام رایگان است.</p>'
            .'<a class="lp__btn lp__btn--primary" href="'.h(url('login?next='.rawurlencode('course/'.$slug))).'">ورود و ثبت نظر ←</a></div>';
    } elseif (!course_reviews_available()) {
        $html.='<div class="crv-gate"><p class="crv-gate__text">سامانهٔ ثبت نظر روی این نسخه فعال نیست؛ به‌جای نمایش عدد ساختگی، این بخش خالی می‌ماند.</p></div>';
    } else {
        $html.='<div class="crv-gate"><p class="crv-gate__text">ثبت نظر و امتیاز پس از دسترسی به دوره فعال می‌شود.</p></div>';
    }

    if ($reviews) {
        $html.='<ul class="crv-list">';
        foreach ($reviews as $review) {
            $name=trim((string)$review['name']);
            $initial=$name!=='' ? mb_substr($name,0,1) : 'ک';
            $rating=(int)$review['rating'];
            $isOwn=$viewerId>0 && (int)$review['user_id']===$viewerId;
            $html.='<li class="crv-item"><div class="crv-item__head">'
                .'<span class="crv-item__avatar" aria-hidden="true">'.h($initial).'</span>'
                .'<span class="crv-item__who"><span class="crv-item__name">'.h($name!=='' ? $name : 'کاربر Noventix').($isOwn ? ' <span class="crv-item__badge">نظر تو</span>' : '').'</span>'
                .'<span class="crv-item__date">'.h(jdate((string)$review['created_at'])).'</span></span>'
                .course_stars((float)$rating,'crv-item__stars')
                .'<span class="sr-only">'.fa($rating).' از ۵</span>';
            if ($isOwn || $isAdmin) {
                $html.='<form class="crv-item__delete" method="post" action="'.h(url('course/review/delete')).'">'
                    .'<input type="hidden" name="csrf" value="'.h(csrf()).'">'
                    .'<input type="hidden" name="review" value="'.(int)$review['id'].'">'
                    .'<button type="submit" class="crv-del crv-del--icon" aria-label="'.h('حذف نظر '.($name!=='' ? $name : 'کاربر')).'" title="حذف نظر">'
                    .'<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M4 7h16M9 7V4.5h6V7M6.5 7l.8 12.2A1.8 1.8 0 0 0 9.1 21h5.8a1.8 1.8 0 0 0 1.8-1.8L17.5 7M10 11v6M14 11v6" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"/></svg>'
                    .'</button></form>';
            }
            $html.='</div>';
            if (trim((string)$review['body'])!=='') $html.='<p class="crv-item__body">'.nl2br(h((string)$review['body'])).'</p>';
            $html.='</li>';
        }
        $html.='</ul>';
    } else {
        $html.='<p class="crv-empty">هنوز نظری ثبت نشده است؛ اولین نفری باش که تجربه‌اش را می‌نویسد.</p>';
    }
    return $html.'</section>';
}

// ---- The page ------------------------------------------------------------

function render_course_page(array $course,?array $me): void {
    $d=course_page_data($course,$me);
    $slug=(string)$course['slug'];
    $profile=COURSE_PROFILES[$slug] ?? [];
    $minutesLabel=course_duration_hours($d['minutes']);
    $lessonCount=count($d['lessons']);

    head_page($course['title'],$course['description'],false,true);
    notice();

    /* Three areas on one grid: the player, the sidebar (editorial card then
       facts card) and the reading column. On one column the DOM order is the
       order the page is read — video, editorial, facts, content — so the mobile
       page never starts with a wall of text. */
    echo '<main class="lp course-page"><div class="lp__container cpv">';

    echo '<div class="cpv__lead">'.course_video_block($course,$d).'</div>';

    echo '<aside class="cpv__side" aria-label="دربارهٔ دوره و دسترسی">';
    echo course_editorial_card();
    echo course_facts_card($course,$d,$minutesLabel,$lessonCount);
    echo '</aside>';

    echo '<div class="cpv__body">';

    echo course_syllabus($course,$d,$minutesLabel);

    // Introduction: a scannable summary first, the full text behind a control.
    echo '<section class="cpv-section" aria-labelledby="cp-intro-title">';
    echo '<h2 class="cpv-section__title" id="cp-intro-title">در این دوره چه یاد می‌گیری؟</h2>';
    $long=$profile['intro_long'] ?? [];
    echo '<p class="cpv-section__body">'.h($long[0] ?? $course['description']).'</p>';
    if (count($long)>1) {
        $id='cp-intro-more';
        echo '<div class="cp-reveal" id="'.$id.'" hidden>';
        foreach (array_slice($long,1) as $paragraph) echo '<p class="cpv-section__body">'.h($paragraph).'</p>';
        echo '</div>';
        echo '<button type="button" class="cp-reveal__toggle" aria-expanded="false" aria-controls="'.$id.'">مشاهده بیشتر</button>';
    }
    echo '</section>';

    // Benefits: four cards, each with its own mark and a description drawn from
    // this curriculum.
    if (!empty($profile['benefits'])) {
        echo '<section class="cpv-section" aria-labelledby="cp-benefits-title">';
        echo '<h2 class="cpv-section__title" id="cp-benefits-title">بعد از این دوره چه چیزهایی یاد می‌گیری؟</h2>';
        echo '<ul class="cp-benefits">';
        foreach ($profile['benefits'] as $card) {
            echo '<li class="cp-benefit">'
                .'<span class="cp-benefit__icon" aria-hidden="true">'.course_benefit_icon((string)$card['icon']).'</span>'
                .'<span class="cp-benefit__title">'.h($card['title']).'</span>'
                .'<span class="cp-benefit__text">'.h($card['text']).'</span>'
                .'</li>';
        }
        echo '</ul></section>';
    }

    // Session by session: the summaries their author wrote, which the syllabus
    // rows deliberately do not repeat.
    if ($d['lessons']) {
        echo '<section class="cpv-section" aria-labelledby="cp-outcomes-title">';
        echo '<h2 class="cpv-section__title" id="cp-outcomes-title">جلسه‌به‌جلسه چه می‌سازی</h2>';
        echo '<ul class="cp-outcomes">';
        foreach ($d['lessons'] as $lesson) {
            $summary=trim(strip_tags((string)$lesson['content']));
            $short=preg_split('/\R/u',$summary)[0] ?? $summary;
            echo '<li><span class="cp-outcomes__title">'.h($lesson['title']).'</span>';
            if ($short!=='') echo '<span class="cp-outcomes__desc">'.h($short).'</span>';
            echo '</li>';
        }
        echo '</ul></section>';
    }

    // Prerequisites and tools: one panel each, in prose. The prerequisite line
    // is the product's own wording, shown without badges or decoration.
    $prereqText=$profile['prerequisites_text'] ?? '';
    $toolsText=$profile['tools_text'] ?? '';
    if ($prereqText!=='' || $toolsText!=='') {
        echo '<section class="cpv-section" aria-labelledby="cp-prereq-title">';
        echo '<h2 class="cpv-section__title" id="cp-prereq-title">پیش‌نیازها و ابزارهای موردنیاز</h2>';
        echo '<div class="cp-pair">';
        if ($prereqText!=='') {
            echo '<div class="cp-pair__card"><h3 class="cp-pair__title">پیش‌نیازها</h3><p>'.h($prereqText).'</p></div>';
        }
        if ($toolsText!=='') {
            echo '<div class="cp-pair__card"><h3 class="cp-pair__title">ابزارهای موردنیاز</h3><p>'.h($toolsText).'</p>';
            if (!empty($profile['tools_note'])) echo '<p class="cp-pair__note">'.h($profile['tools_note']).'</p>';
            echo '</div>';
        }
        echo '</div>';
        if (!empty($profile['audience'])) {
            echo '<h3 class="cp-subtitle">این دوره برای چه کسی است؟</h3><ul class="cp-bullets">';
            foreach ($profile['audience'] as $line) echo '<li>'.h($line).'</li>';
            echo '</ul>';
        }
        echo '</section>';
    }

    // Practical projects: what the curriculum actually builds.
    if (!empty($profile['projects'])) {
        echo '<section class="cpv-section cp-projects" aria-labelledby="cp-projects-title">';
        echo '<h2 class="cpv-section__title" id="cp-projects-title">پروژه‌ها و سناریوهای عملی</h2>';
        echo '<p class="cpv-section__body">در کنار بررسی مفاهیم و ابزارها، با چند پروژه و سناریوی کاربردی نیز کار می‌کنیم تا نحوهٔ استفاده از آن‌ها را در مسیر واقعی توسعه ببینی.</p>';
        echo '<ol class="cp-projects__list">';
        foreach ($profile['projects'] as $i=>$project) {
            echo '<li><span class="cp-projects__num" aria-hidden="true">'.fa($i+1).'</span><span class="cp-projects__text">'.h($project).'</span></li>';
        }
        echo '</ol></section>';
    }

    // Instructor: portrait above the name, the introduction under it, then the
    // accounts the brand actually runs.
    if (!empty($profile['instructor'])) {
        $ins=$profile['instructor'];
        echo '<section class="cpv-section cp-instructor" aria-labelledby="cp-instructor-title">';
        echo '<div class="cp-instructor__card">';
        echo '<div class="cp-instructor__photo"><img src="'.h(url($ins['photo'])).'" alt="'.h('پرترهٔ '.$ins['name'].'، مدرس دوره').'" width="'.(int)$ins['width'].'" height="'.(int)$ins['height'].'" loading="lazy" decoding="async"></div>';
        echo '<span class="cp-eyebrow">مدرس دوره</span>';
        echo '<h2 class="cpv-section__title" id="cp-instructor-title">'.h($ins['name']).'</h2>';
        echo '<p class="cp-instructor__meta">'.h($ins['role']).' · Noventix</p>';
        echo '<p class="cpv-section__body">'.h($ins['intro']).'</p>';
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

    // FAQ: the site-wide disclosure, so the course page reads like every other
    // page that answers questions.
    echo '<section class="cpv-section" aria-labelledby="course-faq-title"><h2 class="cpv-section__title" id="course-faq-title">سؤالات متداول</h2><div class="lp-faq">';
    foreach (course_page_faq($course,$d) as $i=>[$q,$a]) {
        $panelId='cp-faq-panel-'.$i;
        echo '<details class="lp-faq__item lp-rise" name="course-faq" style="--lp-i:'.$i.'">'
            .'<summary aria-controls="'.$panelId.'">'.h($q).'</summary>'
            .'<div class="lp-faq__body" id="'.$panelId.'" role="region"><p>'.h($a).'</p></div>'
            .'</details>';
    }
    echo '</div></section>';

    echo course_reviews_section($course,$d);

    echo '</div>';

    echo '</div></main>';

    // The bottom bar carries the same decision as the facts card, for a reader
    // who has scrolled past it. It is hidden until the card is out of view, so
    // the two never compete.
    echo '<div class="cp-bar" hidden>'
        .'<div class="cp-bar__inner">'
        .'<div class="cp-bar__lead">'
        .'<span class="cp-bar__icon" aria-hidden="true">'.course_bar_icon().'</span>'
        .'<span class="cp-bar__text"><span class="cp-bar__title">'.h($course['title']).'</span><span class="cp-bar__sub">یادگیری پروژه‌محور</span></span>'
        .'</div>'
        .'<div class="cp-bar__action">'
        .'<span class="cp-bar__price">'.($d['owned'] ? 'دسترسی فعال' : ($d['free'] ? 'رایگان' : money((int)$d['price']))).'</span>'
        .course_page_cta_main($course,$d,'lp__btn lp__btn--primary cp-bar__cta',false)
        .'</div></div></div>';

    foot_page();
}
