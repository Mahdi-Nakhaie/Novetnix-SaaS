<?php
declare(strict_types=1);

// The Courses discovery page, built on the same visual language as the landing
// page: it carries the `lp` scope so landing.css supplies the surfaces, the
// hero rhythm, the drifting code chips and the CSS-built 3D cover, and it
// copies nothing from another stylesheet. Every fact on a card still comes
// from the database; the 3D object is decorative and hidden from assistive
// technology, exactly as it is on the home page.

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

function courses_url(array $state,array $override=[]): string {
    $state=array_merge($state,$override);
    $params=[];
    if ($state['q']!=='') $params['q']=$state['q'];
    if ($state['access']!=='all') $params['access']=$state['access'];
    if ($state['sort']!=='default') $params['sort']=$state['sort'];
    return url('courses'.($params?'?'.http_build_query($params):''));
}

// The decorative layer every landing section carries. Hidden from assistive
// tech and from reduced-motion users by landing.css.
function courses_float_layer(): string {
    $chips=['import pandas as pd','model.fit(X, y)','for row in rows:','accuracy = 0.94','return result'];
    $html='<div class="lp-float" aria-hidden="true">';
    foreach ($chips as $chip) $html.='<span class="lp-float__chip">'.h($chip).'</span>';
    return $html.'</div>';
}

// A real CSS 3D object on the hero — the same folder the landing hero builds,
// so the two pages share one depth language. Purely decorative.
function courses_hero_cover(string $title,string $sub): string {
    return '<div class="lp-cover courses-cover" aria-hidden="true">'
        .'<div class="lp-cover__spine"></div>'
        .'<div class="lp-cover__face"><span class="lp-cover__edge" aria-hidden="true"></span>'
        .'<span class="lp-cover__panel"><svg class="lp-cover__mark" viewBox="0 0 120 120" role="presentation" focusable="false"><g fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round"><path d="M60 22v18M60 80v18M22 60h18M80 60h18"/><path d="M33 33l13 13M74 74l13 13M87 33L74 46M46 74L33 87"/></g><g fill="currentColor"><circle cx="60" cy="60" r="7"/><circle cx="60" cy="22" r="3.4"/><circle cx="60" cy="98" r="3.4"/><circle cx="22" cy="60" r="3.4"/><circle cx="98" cy="60" r="3.4"/><circle cx="33" cy="33" r="2.6"/><circle cx="87" cy="33" r="2.6"/><circle cx="33" cy="87" r="2.6"/><circle cx="87" cy="87" r="2.6"/></g><path class="lp-cover__spark" d="M60 40l3.4 16.6L80 60l-16.6 3.4L60 80l-3.4-16.6L40 60l16.6-3.4z" fill="currentColor"/></svg></span>'
        .'<span class="lp-cover__brand" dir="ltr">NOVENTIX</span><span class="lp-cover__rule" aria-hidden="true"></span>'
        .'<span class="lp-cover__title">'.h($title).'</span><span class="lp-cover__sub" dir="ltr">'.h($sub).'</span></div></div>';
}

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

function course_card_html(array $row,?array $me,bool $owned,int $index=0): string {
    $access=$row['free']
        ? '<span class="cc-badge cc-badge--free">رایگان</span>'
        : '<span class="cc-badge cc-badge--paid">پولی · '.money((int)$row['price']).'</span>';
    $stateLabel=$owned ? '<span class="cc-badge cc-badge--owned">دسترسی فعال</span>' : '';
    $meta='<span>'.($row['minutes']!==null ? fa((int)$row['minutes']).' دقیقه' : 'مدت ثبت نشده').'</span>';
    $meta.='<span>'.($row['lesson_count']>0 ? fa((int)$row['lesson_count']).' جلسه' : 'بدون جلسه').'</span>';
    $num=str_pad((string)($index+1),2,'0',STR_PAD_LEFT);
    // The cover reuses the landing's 3D object; each card gets a different
    // gradient tint from the same token set so a grid of cards is not a wall
    // of identical purple.
    $coverTint='cc-cover--'.(($index%3)+1);
    return '<article class="cc lp-rise" style="--lp-i:'.$index.'">'
        .'<div class="cc-cover '.$coverTint.'" aria-hidden="true">'
        .'<span class="cc-cover__num" dir="ltr">'.$num.'</span>'
        .'<div class="cc-cover__object">'.courses_hero_cover($row['title'],'COURSE · NOVENTIX').'</div>'
        .'<span class="cc-cover__label" dir="ltr">COURSE</span>'
        .'</div>'
        .'<div class="cc-body">'
        .'<div class="cc-badges">'.$access.$stateLabel.'</div>'
        .'<h3><a href="'.h(url('course/'.$row['slug'])).'">'.h($row['title']).'</a></h3>'
        .'<p class="cc-desc">'.h($row['description']).'</p>'
        .'<div class="cc-meta">'.$meta.'</div>'
        .'<div class="cc-foot">'.course_card_action($row,$me,$owned).'</div>'
        .'</div></article>';
}

// ---- Sections ------------------------------------------------------------

function courses_hero(array $rows,array $state): void {
    $count=count($rows);
    $total=count(courses_index_rows());
    echo '<section class="lp-hero courses-hero" aria-labelledby="courses-hero-title">'.courses_float_layer().'<div class="lp__container"><div class="lp-hero__grid">';
    echo '<div class="lp-hero__copy"><span class="lp__eyebrow"><span class="dot" aria-hidden="true"></span> مسیر یادگیری NOVENTIX</span>';
    echo '<h1 class="lp-hero__title" id="courses-hero-title">دوره‌ای که به <em>توانایی ساختن</em> برسد</h1>';
    echo '<p class="lp-hero__lede">هر دوره از یک مسئلهٔ واقعی شروع می‌شود و با پروژه، آزمون و تمرین به مهارتی می‌رسد که خودت می‌توانی تکرارش کنی. دوره‌ها را همین‌جا ببین، مقایسه کن و مسیرت را انتخاب کن.</p>';
    echo '<div class="lp-hero__actions"><a class="lp__btn lp__btn--primary" href="#course-catalog">دیدن دوره‌ها ←</a><a class="lp__btn lp__btn--ghost" href="#plans">پلن‌ها و امکانات</a></div>';
    echo '<div class="lp-hero__proof"><span>'.fa($total).' دورهٔ منتشرشده</span><span>آزمون پایان هر جلسه</span><span>دادهٔ واقعی، نه اسلاید</span></div>';
    echo '</div>';
    echo '<div class="lp-hero__visual courses-hero__visual">'.courses_hero_cover('مسیر یادگیری','COURSES · NOVENTIX').'</div>';
    echo '</div></div></section>';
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
    echo '<noscript><button class="lp__btn lp__btn--ghost lp__btn--sm" type="submit">اعمال</button></noscript>';
    echo '</div></form>';
    echo '<p class="courses-count" role="status">'.fa($count).' دوره</p>';
}

function courses_catalog(array $rows,?array $me): void {
    echo '<section class="lp__section courses-catalog" id="course-catalog" aria-labelledby="course-catalog-title">';
    echo '<div class="lp__container"><div class="lp__head lp__head--split"><div><span class="lp__eyebrow">کتابخانهٔ دوره‌ها</span><h2 class="lp__title" id="course-catalog-title">مسیرت را انتخاب کن</h2></div></div>';
    if (!$rows) {
        echo '<div class="courses-empty"><h3>دوره‌ای با این مشخصات پیدا نشد</h3><p>عبارت جست‌وجو یا نوع دسترسی را تغییر بده تا دوره‌های بیشتری ببینی.</p><a class="lp__btn lp__btn--ghost" href="'.h(url('courses')).'">پاک‌کردن همهٔ فیلترها</a></div></div></section>';
        return;
    }
    $enrolled=[];
    if ($me) {
        foreach (q('SELECT course_slug FROM enrollments WHERE user_id=?',[(int)$me['id']])->fetchAll(PDO::FETCH_COLUMN) as $slug) $enrolled[$slug]=true;
    }
    echo '<div class="cc-grid">';
    $i=0;
    foreach ($rows as $row) { echo course_card_html($row,$me,isset($enrolled[$row['slug']]),$i); $i++; }
    echo '</div></div></section>';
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
    echo '<section class="lp__section lp__section--tinted" id="courses-faq" aria-labelledby="courses-faq-title">'.courses_float_layer().'<div class="lp__container"><div class="lp__head lp__head--center"><span class="lp__eyebrow">پرسش‌های پرتکرار</span><h2 class="lp__title" id="courses-faq-title">آنچه پیش از شروع باید بدانی</h2></div><div class="lp-faq courses-faq">';
    foreach ($items as $i=>[$question,$answer]) {
        echo '<details class="lp-faq__item courses-faq__item" style="--lp-i:'.$i.'"><summary>'.h($question).'</summary><div class="lp-faq__body"><p>'.h($answer).'</p></div></details>';
    }
    echo '</div></div></section>';
}

function courses_final_cta(): void {
    echo '<section class="lp__section lp__section--cta courses-final" aria-labelledby="courses-final-title"><div class="lp__container"><div class="lp-cta courses-final__card">'.courses_float_layer().'<span class="lp__eyebrow">قدم بعدی</span><h2 class="lp__title" id="courses-final-title">از همین امروز شروع کن</h2><p class="lp__lede">یک حساب رایگان بساز، یک دوره را انتخاب کن و اولین تغییر واقعی را در کارت ببین.</p><div class="lp-hero__actions"><a class="lp__btn lp__btn--gold" href="'.h(url('register')).'">ساخت حساب رایگان ←</a><a class="lp__btn lp__btn--ghost" href="#course-catalog">دیدن دوره‌ها</a></div></div></div></section>';
}

function page_courses(): void {
    global $me;
    $state=courses_query_state();
    $all=courses_index_rows();
    $rows=courses_filter($all,$state);
    head_page('دوره‌ها','دوره‌های Noventix؛ از پایتون و هوش مصنوعی تا علم داده، با پروژهٔ واقعی، آزمون و مسیر مشخص برای رسیدن به توانایی ساختن.',false,true);
    echo '<main class="lp courses-page">';
    courses_hero($rows,$state);
    echo '<section class="lp__section courses-tools-section"><div class="lp__container">';
    courses_search_bar($state,$rows);
    echo '</div></section>';
    courses_catalog($rows,$me);
    echo '<section class="lp__section lp__section--tinted courses-plans" id="plans-host"><div class="lp__container">';
    plan_section();
    echo '</div></section>';
    courses_faq();
    courses_final_cta();
    echo '<script src="/assets/courses.js?v=2" defer></script>';
    echo '</main>';
    foot_page();
}
