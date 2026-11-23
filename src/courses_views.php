<?php
declare(strict_types=1);

// The Courses discovery page. Every value on it comes from the database or the
// plan table: a course card never shows a rating, a student count or a price
// that the backend cannot produce. Search, access filter and sort all run on
// the server again from the query string, so the page works without JavaScript
// and a pasted URL always reproduces the same list.

// One row per published course with the facts a card needs: how long it is,
// how many lessons it has, whether it is free or paid and what it costs.
function courses_index_rows(): array {
    $rows=q("SELECT c.id,c.slug,c.title,c.description,c.estimated_duration_minutes,
                    (SELECT COUNT(*) FROM lessons l WHERE l.course_id=c.id AND l.status='published') AS lesson_count,
                    (SELECT COALESCE(SUM(l.duration_minutes),0) FROM lessons l WHERE l.course_id=c.id AND l.status='published') AS lesson_minutes
             FROM courses c WHERE c.status='published' ORDER BY c.id ASC")->fetchAll();
    $out=[];
    foreach ($rows as $row) {
        $slug=(string)$row['slug'];
        $free=entitlement_course_tier($slug)==='free';
        $minutes=$row['estimated_duration_minutes']!==null ? (int)$row['estimated_duration_minutes'] : ((int)$row['lesson_minutes'] ?: null);
        $out[]=[
            'slug'=>$slug,
            'title'=>$row['title'],
            'description'=>$row['description'],
            'lesson_count'=>(int)$row['lesson_count'],
            'minutes'=>$minutes,
            'free'=>$free,
            'price'=>$free ? 0 : course_product_price(['slug'=>$slug,'level'=>'']),
        ];
    }
    return $out;
}

// The access filter a learner can pick and the sort they can apply. Only the
// two access states the backend really distinguishes are offered, and only
// sorts the stored columns can answer.
const COURSE_ACCESS_FILTERS=['all'=>'همه','free'=>'رایگان','paid'=>'پولی'];
const COURSE_SORTS=['default'=>'پیشنهادی','shortest'=>'کوتاه‌ترین','title'=>'الفبا'];

function courses_query_state(): array {
    $q=trim((string)($_GET['q'] ?? ''));
    if (mb_strlen($q)>80) $q=mb_substr($q,0,80);
    $access=(string)($_GET['access'] ?? 'all');
    if (!isset(COURSE_ACCESS_FILTERS[$access])) $access='all';
    $sort=(string)($_GET['sort'] ?? 'default');
    if (!isset(COURSE_SORTS[$sort])) $sort='default';
    return ['q'=>$q,'access'=>$access,'sort'=>$sort];
}

function courses_filter(array $rows,array $state): array {
    if ($state['q']!=='') {
        $needle=mb_strtolower($state['q']);
        $rows=array_values(array_filter($rows,static fn(array $r): bool=>
            str_contains(mb_strtolower((string)$r['title']),$needle)
            || str_contains(mb_strtolower((string)$r['description']),$needle)));
    }
    if ($state['access']==='free') $rows=array_values(array_filter($rows,static fn(array $r): bool=>$r['free']));
    elseif ($state['access']==='paid') $rows=array_values(array_filter($rows,static fn(array $r): bool=>!$r['free']));
    if ($state['sort']==='shortest') {
        usort($rows,static fn(array $a,array $b): int=>($a['minutes'] ?? PHP_INT_MAX)<=>($b['minutes'] ?? PHP_INT_MAX) ?: strcmp((string)$a['title'],(string)$b['title']));
    } elseif ($state['sort']==='title') {
        usort($rows,static fn(array $a,array $b): int=>strcmp((string)$a['title'],(string)$b['title']));
    }
    return $rows;
}

// A link to this page with one query parameter changed and the rest kept, so
// filters compose instead of resetting each other.
function courses_url(array $state,array $override=[]): string {
    $state=array_merge($state,$override);
    $params=[];
    if ($state['q']!=='') $params['q']=$state['q'];
    if ($state['access']!=='all') $params['access']=$state['access'];
    if ($state['sort']!=='default') $params['sort']=$state['sort'];
    return url('courses'.($params?'?'.http_build_query($params):''));
}

// The card's own action: continue when the learner already has access, buy a
// paid course, or start a free one. Guests are sent to log in first.
function course_card_action(array $row,?array $me,bool $enrolled): string {
    $has=$enrolled || ($me && entitlement_can_course($me,(string)$row['slug']));
    if ($has) {
        return '<a class="cc-action cc-action--go" href="'.h(url('dashboard/course/'.$row['slug'])).'">ادامهٔ یادگیری ←</a>';
    }
    if ($me && trim((string)$me['name'])!=='') {
        if ($row['free']) {
            return '<form method="post" action="'.h(url('courses/enroll')).'"><input type="hidden" name="csrf" value="'.h(csrf()).'"><input type="hidden" name="slug" value="'.h($row['slug']).'"><button class="cc-action cc-action--go" type="submit">شروع یادگیری ←</button></form>';
        }
        return '<form method="post" action="'.h(url('cart/add')).'"><input type="hidden" name="csrf" value="'.h(csrf()).'"><input type="hidden" name="key" value="'.h('course:'.$row['slug']).'"><button class="cc-action cc-action--buy" type="submit">افزودن به سبد · '.money((int)$row['price']).'</button></form>';
    }
    return '<a class="cc-action cc-action--go" href="'.h(url('login')).'">برای شروع وارد شوید ←</a>';
}

function course_card_html(array $row,?array $me,bool $owned): string {
    $access=$row['free']
        ? '<span class="cc-badge cc-badge--free">رایگان</span>'
        : '<span class="cc-badge cc-badge--paid">پولی · '.money((int)$row['price']).'</span>';
    $meta='<span>'.($row['minutes']!==null ? fa((int)$row['minutes']).' دقیقه' : 'مدت ثبت نشده').'</span>';
    $meta.='<span>'.($row['lesson_count']>0 ? fa($row['lesson_count']).' جلسه' : 'بدون جلسه').'</span>';
    $stateLabel=$owned ? '<span class="cc-state">دسترسی فعال</span>' : '';
    return '<article class="course-card cc">'
        .'<div class="cc-top"><div class="cc-mark" aria-hidden="true">'.h(mb_substr((string)$row['title'],0,1)).'</div><div class="cc-badges">'.$access.$stateLabel.'</div></div>'
        .'<h3><a href="'.h(url('course/'.$row['slug'])).'">'.h($row['title']).'</a></h3>'
        .'<p class="cc-desc">'.h($row['description']).'</p>'
        .'<div class="cc-meta">'.$meta.'</div>'
        .'<div class="cc-foot">'.course_card_action($row,$me,$owned).'</div>'
        .'</article>';
}

// ---- Page sections -------------------------------------------------------

function courses_hero(): void {
    echo '<section class="courses-hero"><div class="container courses-hero__inner"><div class="courses-hero__copy"><span class="eyebrow">مسیر یادگیری NOVENTIX</span><h1>دوره‌ای که به توانایی ساختن برسد</h1><p>هر دوره از یک مسئلهٔ واقعی شروع می‌شود و با پروژه، آزمون و تمرین به مهارتی می‌رسد که خودت می‌توانی تکرارش کنی. دوره‌ها را همین‌جا ببین، مقایسه کن و مسیرت را انتخاب کن.</p><div class="courses-hero__actions"><a class="btn btn-primary" href="#course-catalog">دیدن دوره‌ها ←</a><a class="btn btn-outline" href="#plans">پلن‌ها و امکانات</a></div></div>';
    echo '</div></section>';
}

function courses_search_bar(array $state,array $rows): void {
    $count=count($rows);
    echo '<form class="courses-tools" method="get" action="'.h(url('courses')).'" role="search" aria-label="جست‌وجو و فیلتر دوره‌ها">';
    echo '<div class="courses-search"><label class="sr-only" for="course-q">جست‌وجوی دوره</label><input id="course-q" type="search" name="q" value="'.h($state['q']).'" placeholder="نام یا موضوع دوره را بنویس…" autocomplete="off" data-course-search>';
    if ($state['q']!=='') echo '<a class="courses-search__clear" href="'.h(courses_url($state,['q'=>''])).'" aria-label="پاک‌کردن جست‌وجو">پاک‌کردن</a>';
    echo '</div>';
    echo '<div class="courses-controls"><div class="courses-seg" role="group" aria-label="نوع دسترسی">';
    foreach (COURSE_ACCESS_FILTERS as $key=>$label) {
        echo '<a href="'.h(courses_url($state,['access'=>$key])).'" class="courses-seg__item'.($state['access']===$key?' is-active':'').'"'.($state['access']===$key?' aria-current="page"':'').'>'.h($label).'</a>';
    }
    echo '</div><label class="courses-sort"><span>مرتب‌سازی</span><select name="sort" data-course-sort>';
    foreach (COURSE_SORTS as $key=>$label) echo '<option value="'.h($key).'"'.($state['sort']===$key?' selected':'').'>'.h($label).'</option>';
    echo '</select></label>';
    if ($state['access']!=='all') echo '<input type="hidden" name="access" value="'.h($state['access']).'">';
    echo '<noscript><button class="btn btn-outline" type="submit">اعمال</button></noscript>';
    echo '</div></form>';
    echo '<p class="courses-count" role="status">'.fa($count).' دوره</p>';
}

function courses_catalog(array $rows,?array $me): void {
    echo '<section class="section container" id="course-catalog" aria-labelledby="course-catalog-title"><h2 id="course-catalog-title" class="sr-only">فهرست دوره‌ها</h2>';
    if (!$rows) {
        echo '<div class="courses-empty"><h3>دوره‌ای با این مشخصات پیدا نشد</h3><p>عبارت جست‌وجو یا نوع دسترسی را تغییر بده تا دوره‌های بیشتری ببینی.</p><a class="btn btn-outline" href="'.h(url('courses')).'">پاک‌کردن همهٔ فیلترها</a></div>';
        echo '</section>';
        return;
    }
    $enrolled=[];
    if ($me) {
        foreach (q('SELECT course_slug FROM enrollments WHERE user_id=?',[(int)$me['id']])->fetchAll(PDO::FETCH_COLUMN) as $slug) $enrolled[$slug]=true;
    }
    echo '<div class="course-grid cc-grid">';
    foreach ($rows as $row) echo course_card_html($row,$me,isset($enrolled[$row['slug']]));
    echo '</div></section>';
}

function courses_faq(): void {
    $items=[
        ['چطور به دوره‌ها دسترسی پیدا کنم؟','ساخت حساب رایگان است. بعد از ورود، از همین صفحه دوره را انتخاب می‌کنی؛ دوره‌های رایگان همان‌جا باز می‌شوند و دوره‌های پولی از طریق سبد خرید فعال می‌شوند.'],
        ['تفاوت پلن رایگان و حرفه‌ای چیست؟','پلن رایگان برای شروع و اجرای پروژه‌های مقدماتی است. پلن حرفه‌ای منابع اجرا، تعداد پروژه، ترمینال میزکار و تاریخچهٔ نسخه‌ها را بیشتر می‌کند. جدول کامل مقایسهٔ امکانات در همین صفحه آمده است.'],
        ['آیا خرید پلن حرفه‌ای دوره‌های پولی را باز می‌کند؟','نه. خرید اشتراک فقط امکانات پلن را فعال می‌کند. هر دورهٔ پولی جداگانه خریداری می‌شود.'],
        ['تفاوت خرید دوره و خرید اشتراک چیست؟','خرید دوره مالکیت همان دوره را برای همیشه به حساب تو اضافه می‌کند. خرید اشتراک دسترسی به امکانات میزکار را برای مدت دورهٔ پرداختی فعال می‌کند.'],
        ['دوره‌ای که خریده‌ام چقدر در دسترس می‌ماند؟','دسترسی خریداری‌شده به محتوای همان دوره مادام‌العمر است و به پایان اشتراک وابسته نیست.'],
        ['اگر اشتراکم تمام شود چه می‌شود؟','حساب، پروژه‌ها و فایل‌های میزکار حذف نمی‌شوند و خواندنی می‌مانند. فقط امکاناتی که به پلن حرفه‌ای وابسته‌اند تا زمان تمدید متوقف می‌شوند.'],
    ];
    echo '<section class="section section--tinted" id="courses-faq" aria-labelledby="courses-faq-title"><div class="container"><div class="section-header"><span class="eyebrow">پرسش‌های پرتکرار</span><h2 id="courses-faq-title">آنچه پیش از شروع باید بدانی</h2></div><div class="courses-faq">';
    foreach ($items as $i=>[$question,$answer]) {
        echo '<details class="courses-faq__item"><summary>'.h($question).'</summary><p>'.h($answer).'</p></details>';
    }
    echo '</div></div></section>';
}

function courses_final_cta(): void {
    echo '<section class="section container"><div class="cta-panel"><span class="eyebrow">قدم بعدی</span><h2>از همین امروز شروع کن</h2><p>یک حساب رایگان بساز، یک دوره را انتخاب کن و اولین تغییر واقعی را در کارت ببین.</p><div class="hero-actions"><a class="btn btn-light" href="'.h(url('register')).'">ساخت حساب رایگان ←</a><a class="btn btn-outline" href="#course-catalog">دیدن دوره‌ها</a></div></div></section>';
}

function page_courses(): void {
    global $me;
    $state=courses_query_state();
    $all=courses_index_rows();
    $rows=courses_filter($all,$state);
    head_page('دوره‌ها','دوره‌های Noventix؛ از پایتون و هوش مصنوعی تا علم داده، با پروژهٔ واقعی، آزمون و مسیر مشخص برای رسیدن به توانایی ساختن.',false,true);
    echo '<main class="courses-page">';
    courses_hero();
    echo '<div class="container">';
    courses_search_bar($state,$rows);
    echo '</div>';
    courses_catalog($rows,$me);
    plan_section();
    courses_faq();
    courses_final_cta();
    echo '<script src="/assets/courses.js?v=1" defer></script>';
    echo '</main>';
    foot_page();
}
