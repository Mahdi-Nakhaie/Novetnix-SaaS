<?php
declare(strict_types=1);

/* The Courses discovery page.
 *
 * It carries the landing page's `lp` scope so landing.css supplies the same
 * surfaces, hero rhythm and type scale. Every fact printed here comes from the
 * database: the course rows, the lesson counts, the plan table. Where the
 * schema has no data for a section (instructor, topic, difficulty, discounts)
 * that section is omitted rather than filled with a plausible-looking guess.
 */

// ---- Course data ---------------------------------------------------------

/* Which optional course columns the deployed schema actually has. A facet that
 * has no real column can never render a filter, so the page cannot offer a
 * choice the data cannot answer. */
function courses_schema_columns(): array {
    static $columns=null;
    if ($columns===null) {
        $columns=[];
        foreach (q('PRAGMA table_info(courses)')->fetchAll() as $row) $columns[(string)$row['name']]=true;
    }
    return $columns;
}

function courses_index_rows(): array {
    $columns=courses_schema_columns();
    // Read the optional columns only when they exist, so this query runs on the
    // current schema and starts returning real facets the day one is added.
    $extra='';
    foreach (['topic','level','prerequisite','discount_percent','instructor'] as $name) {
        if (isset($columns[$name])) $extra.=',c.'.$name;
    }
    $rows=q("SELECT c.id,c.slug,c.title,c.description,c.created_at,c.estimated_duration_minutes".$extra.",
                    (SELECT COUNT(*) FROM lessons l WHERE l.course_id=c.id AND l.status='published') AS lesson_count,
                    (SELECT COALESCE(SUM(l.duration_minutes),0) FROM lessons l WHERE l.course_id=c.id AND l.status='published') AS lesson_minutes,
                    (SELECT COUNT(*) FROM enrollments e WHERE e.course_slug=c.slug) AS learner_count,
                    (SELECT COUNT(*) FROM course_purchases p WHERE p.course_slug=c.slug) AS purchase_count
             FROM courses c WHERE c.status='published' ORDER BY c.id ASC")->fetchAll();
    $out=[];
    foreach ($rows as $row) {
        $slug=(string)$row['slug'];
        $free=entitlement_course_tier($slug)==='free';
        $minutes=$row['estimated_duration_minutes']!==null ? (int)$row['estimated_duration_minutes'] : ((int)$row['lesson_minutes'] ?: null);
        $price=$free ? 0 : course_product_price(['slug'=>$slug,'level'=>(string)($row['level'] ?? '')]);
        // A discount only exists when the schema stores a real percentage.
        $off=isset($row['discount_percent']) ? max(0,min(90,(int)$row['discount_percent'])) : 0;
        $prerequisite=isset($row['prerequisite']) ? trim((string)$row['prerequisite']) : null;
        $out[]=[
            'id'=>(int)$row['id'],
            'slug'=>$slug,
            'title'=>(string)$row['title'],
            'description'=>(string)$row['description'],
            'lesson_count'=>(int)$row['lesson_count'],
            'minutes'=>$minutes,
            'created_at'=>(string)$row['created_at'],
            'free'=>$free,
            'price'=>$price,
            'price_before'=>$off>0 ? (int)round($price/(1-$off/100)) : null,
            'discount'=>$off,
            // Real engagement counts: these come from the enrolment and purchase
            // tables, so «popular» and «best-selling» are measurable rather than
            // an invented score.
            'learners'=>(int)$row['learner_count'],
            'sales'=>(int)$row['purchase_count'],
            'topic'=>isset($row['topic']) ? trim((string)$row['topic']) : '',
            'level'=>isset($row['level']) ? trim((string)$row['level']) : '',
            'instructor'=>isset($row['instructor']) ? trim((string)$row['instructor']) : '',
            'has_prerequisite'=>$prerequisite===null ? null : $prerequisite!=='',
        ];
    }
    return $out;
}

/* Facet values that really exist in the catalogue right now. An empty list
 * means the control is not rendered at all. */
function courses_facets(array $rows): array {
    $facets=['topic'=>[],'instructor'=>[],'level'=>[]];
    foreach ($rows as $row) {
        foreach (['topic','instructor','level'] as $key) {
            $value=(string)$row[$key];
            if ($value!=='') $facets[$key][$value]=true;
        }
    }
    foreach ($facets as $key=>$values) $facets[$key]=array_keys($values);
    return $facets;
}

// A short tagline taken from the course's own description, never invented.
function course_tagline(string $description): string {
    $text=trim((string)preg_replace('/\s+/u',' ',$description));
    $parts=preg_split('/(?<=[.!؟?])\s+/u',$text,2) ?: [$text];
    $first=trim((string)($parts[0] ?? $text));
    if (mb_strlen($first)>92) $first=rtrim(mb_substr($first,0,89)).'…';
    return $first;
}

// ---- Query state ---------------------------------------------------------

const COURSE_ACCESS_FILTERS=['all'=>'همه','free'=>'رایگان','paid'=>'پولی'];

/* The ordering menu. Each label maps to an ordering the database can actually
 * perform: «popular» and «best-selling» count real enrolments and purchases,
 * «newest» reads the creation date, and the three faceted ones order by the
 * column that describes them whenever the schema carries it. */
const COURSE_SORTS=[
    'popular'=>'محبوب‌ترین',
    'newest'=>'دوره‌های جدید',
    'discount'=>'تخفیف‌دار',
    'no-prerequisite'=>'بدون پیش‌نیاز',
    'advanced'=>'پیشرفته',
    'best-selling'=>'پرفروش‌ترین',
];

function courses_query_state(): array {
    $q=trim((string)($_GET['q'] ?? ''));
    if (mb_strlen($q)>80) $q=mb_substr($q,0,80);
    $access=(string)($_GET['access'] ?? 'all');
    if (!isset(COURSE_ACCESS_FILTERS[$access])) $access='all';
    $sort=(string)($_GET['sort'] ?? 'newest');
    if (!isset(COURSE_SORTS[$sort])) $sort='newest';
    $state=['q'=>$q,'access'=>$access,'sort'=>$sort];
    foreach (['topic','instructor','level'] as $key) {
        $value=trim((string)($_GET[$key] ?? ''));
        if ($value!=='' && mb_strlen($value)<=60) $state[$key]=$value;
    }
    return $state;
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
    foreach (['topic','instructor','level'] as $key) {
        if (($state[$key] ?? '')==='') continue;
        $want=$state[$key];
        $rows=array_values(array_filter($rows,static fn(array $r): bool=>$r[$key]===$want));
    }
    $sort=$state['sort'] ?? 'newest';
    $titleCmp=static fn(array $a,array $b): int=>strcmp((string)$a['title'],(string)$b['title']);
    if ($sort==='popular') {
        usort($rows,static fn(array $a,array $b): int=>$b['learners']<=>$a['learners'] ?: $titleCmp($a,$b));
    } elseif ($sort==='best-selling') {
        usort($rows,static fn(array $a,array $b): int=>$b['sales']<=>$a['sales'] ?: $titleCmp($a,$b));
    } elseif ($sort==='discount') {
        // Discounted courses first (largest real discount first); the rest keep
        // a stable alphabetical order rather than a made-up rank.
        usort($rows,static fn(array $a,array $b): int=>$b['discount']<=>$a['discount'] ?: $titleCmp($a,$b));
    } elseif ($sort==='no-prerequisite') {
        // Courses whose stored prerequisite is empty come first; a course with
        // no such column has no declared prerequisite and sorts with them.
        usort($rows,static fn(array $a,array $b): int=>($a['has_prerequisite']===true)<=>($b['has_prerequisite']===true) ?: $titleCmp($a,$b));
    } elseif ($sort==='advanced') {
        usort($rows,static fn(array $a,array $b): int=>course_level_rank((string)$b['level'])<=>course_level_rank((string)$a['level']) ?: $titleCmp($a,$b));
    } else {
        // Newest first; a tie keeps the catalogue order rather than shuffling.
        usort($rows,static fn(array $a,array $b): int=>strcmp((string)$b['created_at'],(string)$a['created_at']) ?: $a['id']<=>$b['id']);
    }
    return $rows;
}

// Higher means more advanced; unknown levels rank lowest so they never claim it.
function course_level_rank(string $level): int {
    return match ($level) {
        'پیشرفته' => 3,
        'متوسط' => 2,
        'مقدماتی' => 1,
        default => 0,
    };
}

function courses_url(array $state,array $override=[]): string {
    $state=array_merge($state,$override);
    $params=[];
    if (($state['q'] ?? '')!=='') $params['q']=$state['q'];
    if (($state['access'] ?? 'all')!=='all') $params['access']=$state['access'];
    if (($state['sort'] ?? 'newest')!=='newest') $params['sort']=$state['sort'];
    foreach (['topic','instructor','level'] as $key) if (($state[$key] ?? '')!=='') $params[$key]=$state[$key];
    return url('courses'.($params?'?'.http_build_query($params):''));
}

/* Live suggestions over the real catalogue. Same rows the listing uses, so a
 * suggestion can never point at a course the page would not show. */
function courses_suggestions(string $query,int $limit=6): array {
    $query=trim($query);
    if ($query==='' || mb_strlen($query)>80) return [];
    // The state is passed in directly: reading $_GET here would let a request
    // parameter decide what a suggestion is allowed to be.
    $rows=courses_filter(courses_index_rows(),['q'=>$query,'access'=>'all','sort'=>'newest']);
    $needle=mb_strtolower($query);
    $out=[];
    foreach (array_slice($rows,0,$limit) as $row) {
        $out[]=[
            'slug'=>$row['slug'],
            'title'=>$row['title'],
            'tagline'=>course_tagline($row['description']),
            'meta'=>$row['free'] ? 'رایگان' : money((int)$row['price']),
            'url'=>url('course/'.$row['slug']),
            'match'=>(bool)preg_match('/'.preg_quote($needle,'/').'/u',mb_strtolower((string)$row['title'])),
        ];
    }
    return $out;
}

function courses_enrollments(?array $me): array {
    $map=[];
    if ($me && !empty($me['id'])) {
        foreach (q('SELECT course_slug FROM enrollments WHERE user_id=?',[(int)$me['id']])->fetchAll(PDO::FETCH_COLUMN) as $slug) $map[(string)$slug]=true;
    }
    return $map;
}

// ---- Components ----------------------------------------------------------

// The decorative layer every landing section carries.
function courses_float_layer(): string {
    $chips=['import pandas as pd','model.fit(X, y)','for row in rows:','accuracy = 0.94','return result'];
    $html='<div class="lp-float" aria-hidden="true">';
    foreach ($chips as $chip) $html.='<span class="lp-float__chip">'.h($chip).'</span>';
    return $html.'</div>';
}

/* The course identity chip: one reusable component, both on the cards and in
 * the hero. Its English line is the course slug — the only canonical English
 * identifier the catalogue stores — and its numbers are the real id and the
 * real published-lesson count. It is decorative, so assistive technology reads
 * the card heading instead. */
function course_chip_html(array $row,string $size='md'): string {
    $code=strtoupper(str_replace('-',' ',(string)$row['slug']));
    $id=(int)$row['id'];
    $lessons=str_pad((string)(int)$row['lesson_count'],2,'0',STR_PAD_LEFT);
    return '<div class="chip chip--'.$size.'" aria-hidden="true">'
        .'<span class="chip__glow"></span>'
        .'<div class="chip__face">'
        .'<span class="chip__row"><span class="chip__brand" dir="ltr">NOVENTIX</span><span class="chip__dot"></span></span>'
        .'<span class="chip__code" dir="ltr">'.$code.'</span>'
        .'<span class="chip__row chip__row--foot"><span class="chip__serial" dir="ltr">C-'.str_pad((string)$id,2,'0',STR_PAD_LEFT).'</span><span class="chip__serial" dir="ltr">'.$lessons.'&nbsp;LESSONS</span></span>'
        .'</div>'
        .'</div>';
}

/* The two actions under a card. The primary one always goes to the course's
 * own page — that page owns the access decision — and the cart button appears
 * only where a purchase is actually possible. */
function course_card_actions(array $row,?array $me,bool $owned): string {
    $cart='';
    if (!$row['free'] && !$owned && (int)$row['price']>0 && COMMERCE_ENABLED) {
        $cart='<form class="cc-buy" method="post" action="'.h(url('cart/add')).'">'
            .'<input type="hidden" name="csrf" value="'.h(csrf()).'">'
            .'<input type="hidden" name="key" value="'.h('course:'.$row['slug']).'">'
            .'<button class="cc-buy__btn" type="submit" aria-label="'.h('افزودن «'.$row['title'].'» به سبد خرید').'">'
            .'<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M3 4h2.1l.7 3.2A2 2 0 0 1 7.8 9h10.9a2 2 0 0 1 1.9 2.6l-1.3 5A2 2 0 0 1 17.4 18H8.9a2 2 0 0 1-1.9-1.5L4.6 5.4" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"/><circle cx="9.5" cy="20.2" r="1.3" fill="currentColor"/><circle cx="16.6" cy="20.2" r="1.3" fill="currentColor"/></svg>'
            .'<span class="cc-buy__plus" aria-hidden="true">+</span>'
            .'</button></form>';
    }
    return '<div class="cc-actions">'
        .'<a class="cc-cta" href="'.h(url('course/'.$row['slug'])).'">'.($owned?'ادامهٔ یادگیری':'شروع یادگیری').'</a>'
        .$cart
        .'</div>';
}

function course_card_html(array $row,?array $me,bool $owned,int $index=0): string {
    $status=$row['free']
        ? '<span class="cc-tag cc-tag--free">رایگان</span>'
        : '<span class="cc-tag cc-tag--paid">خرید جداگانه</span>';
    if ($owned) $status.='<span class="cc-tag cc-tag--owned">دسترسی فعال</span>';
    $price=$row['free'] ? '<span class="cc-price__free">رایگان</span>' : '<span class="cc-price__now">'.money((int)$row['price']).'</span>';
    if ($row['price_before']!==null) $price='<span class="cc-price__old">'.money((int)$row['price_before']).'</span>'.$price;
    $meta='<span>'.($row['minutes']!==null ? fa((int)$row['minutes']).' دقیقه' : 'مدت ثبت نشده').'</span>';
    $meta.='<span>'.($row['lesson_count']>0 ? fa((int)$row['lesson_count']).' جلسه' : 'بدون جلسه').'</span>';
    return '<article class="cc lp-rise" style="--lp-i:'.(int)$index.'">'
        .'<div class="cc-stage">'.course_chip_html($row,'md').'</div>'
        .'<div class="cc-body">'
        .'<div class="cc-tags">'.$status.'</div>'
        .'<h3><a href="'.h(url('course/'.$row['slug'])).'">'.h($row['title']).'</a></h3>'
        .'<p class="cc-tagline">'.h(course_tagline($row['description'])).'</p>'
        .'<div class="cc-price">'.$price.'</div>'
        .'<div class="cc-meta">'.$meta.'</div>'
        .course_card_actions($row,$me,$owned)
        .'</div></article>';
}

function courses_grid(array $rows,?array $me,array $enrolled): string {
    if (!$rows) return '';
    $html='<div class="cc-grid">';
    $i=0;
    foreach ($rows as $row) { $html.=course_card_html($row,$me,isset($enrolled[$row['slug']]),$i); $i++; }
    return $html.'</div>';
}

function courses_empty_state(array $state): string {
    $hasFilters=$state['q']!=='' || ($state['access'] ?? 'all')!=='all' || array_intersect_key($state,array_flip(['topic','instructor','level']));
    return '<div class="courses-empty"><h3>'.($state['q']!==''?'دوره‌ای با این عبارت پیدا نشد':'با این فیلترها دوره‌ای پیدا نشد').'</h3>'
        .'<p>'.($hasFilters?'عبارت جست‌وجو یا فیلترها را تغییر بده تا دوره‌های بیشتری ببینی.':'به‌زودی دوره‌های تازه‌ای منتشر می‌شود.').'</p>'
        .($hasFilters?'<a class="lp__btn lp__btn--ghost" href="'.h(url('courses')).'">پاک‌کردن همهٔ فیلترها</a>':'')
        .'</div>';
}

// ---- Sections ------------------------------------------------------------

function courses_hero(array $all): void {
    $feature=$all[0] ?? null;
    echo '<section class="lp-hero courses-hero" aria-labelledby="courses-hero-title">'.courses_float_layer().'<div class="lp__container"><div class="lp-hero__grid courses-hero__grid">';
    echo '<div class="lp-hero__copy courses-hero__copy"><h1 class="lp-hero__title" id="courses-hero-title">دوره‌ای که به <em>توانایی ساختن</em> برسد</h1>';
    echo '<p class="lp-hero__lede">هر دوره از یک مسئلهٔ واقعی شروع می‌شود و با پروژه و تمرین به مهارتی می‌رسد که خودت می‌توانی تکرارش کنی. مسیرها را این‌جا ببین، مقایسه کن و همانی را انتخاب کن که تو را جلو می‌برد.</p>';
    echo '<div class="lp-hero__actions"><a class="lp__btn lp__btn--primary" href="#course-catalog">دیدن دوره‌ها ←</a><a class="lp__btn lp__btn--ghost" href="#plans">پلن‌ها و امکانات</a></div>';
    echo '</div>';
    echo '<div class="courses-hero__visual" aria-hidden="true">';
    echo '<div class="courses-hero__object">'.($feature ? course_chip_html($feature,'lg') : '<span class="courses-hero__mark">N</span>').'</div>';
    echo '</div>';
    echo '</div></div></section>';
}

function courses_filter_bar(array $all,array $state): void {
    $facets=courses_facets($all);
    echo '<section class="lp__section courses-tools-section" aria-labelledby="courses-filters-title"><div class="lp__container">';
    echo '<h2 class="sr-only" id="courses-filters-title">جست‌وجو و فیلتر دوره‌ها</h2>';
    echo '<form class="cf" method="get" action="'.h(url('courses')).'" role="search" aria-label="جست‌وجو و فیلتر دوره‌ها">';

    // Search field. The clear control sits at the inline-end edge, which is the
    // left side of a right-to-left field.
    echo '<div class="cf__search">'
        .'<svg class="cf__icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><circle cx="10.5" cy="10.5" r="6.4" fill="none" stroke="currentColor" stroke-width="1.9"/><path d="M15.4 15.4 20.4 20.4" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round"/></svg>'
        .'<label class="sr-only" for="course-q">جست‌وجوی دوره</label>'
        .'<input id="course-q" class="cf__input" type="search" name="q" value="'.h($state['q']).'" placeholder="دنبال چه موضوعی هستی؟ مثلاً هوش مصنوعی" autocomplete="off" '
        .'role="combobox" aria-autocomplete="list" aria-controls="course-suggest" aria-expanded="false" data-course-search>'
        .'<a class="cf__clear"'.($state['q']===''?' hidden':'').' href="'.h(courses_url($state,['q'=>''])).'" aria-label="پاک‌کردن جست‌وجو" data-course-clear>'
        .'<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M7 7l10 10M17 7 7 17" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round"/></svg>'
        .'</a>'
        .'<div class="cf__suggest" id="course-suggest" role="listbox" aria-label="پیشنهادهای جست‌وجو" data-course-suggest hidden></div>'
        .'</div>';

    // Access chips and the ordering menu share one row, so «مرتب‌سازی:» and its
    // options sit on the same line and never wrap onto a second one.
    echo '<div class="cf__row">';
    echo '<div class="cf__line">';
    echo '<div class="cf__seg" role="group" aria-label="نوع دسترسی">';
    foreach (COURSE_ACCESS_FILTERS as $key=>$label) {
        echo '<a href="'.h(courses_url($state,['access'=>$key])).'" class="cf__seg-item'.($state['access']===$key?' is-active':'').'"'.($state['access']===$key?' aria-current="page"':'').' data-course-filter data-access="'.h($key).'">'.h($label).'</a>';
    }
    echo '</div>';

    // Real facets only: a control with no value in the catalogue is not shown.
    foreach ([['topic','حوزه و تخصص'],['instructor','مدرس'],['level','سطح']] as [$key,$label]) {
        if (!$facets[$key]) continue;
        echo '<label class="cf__select"><span>'.h($label).'</span><select name="'.h($key).'" data-course-filter>';
        echo '<option value="">همه</option>';
        foreach ($facets[$key] as $value) echo '<option value="'.h($value).'"'.(($state[$key] ?? '')===$value?' selected':'').'>'.h($value).'</option>';
        echo '</select></label>';
    }

    // The ordering label lives inside the control, then the options follow it.
    echo '<label class="cf__select cf__select--sort"><span>مرتب‌سازی:</span><select name="sort" data-course-filter>';
    foreach (COURSE_SORTS as $key=>$label) echo '<option value="'.h($key).'"'.($state['sort']===$key?' selected':'').'>'.h($label).'</option>';
    echo '</select></label>';
    echo '</div>';
    if ($state['access']!=='all') echo '<input type="hidden" name="access" value="'.h($state['access']).'">';
    echo '<noscript><button class="lp__btn lp__btn--ghost lp__btn--sm" type="submit">اعمال فیلتر</button></noscript>';
    echo '</div>';
    echo '</form>';
    echo '</div></section>';
}

function courses_catalog(array $all,array $rows,array $state,?array $me): void {
    $enrolled=courses_enrollments($me);
    $searching=$state['q']!=='';
    echo '<section class="lp__section courses-catalog" id="course-catalog" aria-labelledby="course-catalog-title"><div class="lp__container" data-course-results>';
    if ($searching) {
        echo '<div class="courses-result-head"><div><h2 class="lp__title" id="course-catalog-title">نتایج برای «'.h($state['q']).'»</h2></div>'
            .'<a class="courses-result-head__clear" href="'.h(courses_url($state,['q'=>''])).'">پاک‌کردن جست‌وجو</a></div>';
    } else {
        echo '<div class="lp__head lp__head--split"><div><h2 class="lp__title" id="course-catalog-title">مسیرت را انتخاب کن</h2></div></div>';
    }
    // The count is announced, not parked as a floating line between the
    // filters and the cards.
    echo '<p class="sr-only" role="status" data-course-count>'.($rows ? fa(count($rows)).' دوره' : 'دوره‌ای پیدا نشد').'</p>';
    echo '<div class="courses-results" data-course-grid>'.($rows ? courses_grid($rows,$me,$enrolled) : courses_empty_state($state)).'</div>';
    echo '</div></section>';
}

/* The five value propositions. Their illustrations are the files the project
 * owner supplied; each card names exactly one of them and nothing here is
 * drawn, recoloured or substituted. */
const COURSES_BENEFITS=[
    ['slug'=>'learning-compass','title'=>'یادگیری هدفمند','text'=>'با یک مسیر آموزشی روشن، از سردرگمی فاصله بگیر و بدان قدم بعدی چیست.'],
    ['slug'=>'practical-coding','title'=>'یادگیری عملی','text'=>'یادگیری زمانی ارزشمندتر می‌شود که بتوانی دانسته‌هایت را در عمل به کار بگیری.'],
    ['slug'=>'project-construction','title'=>'ساخت پروژه','text'=>'مفاهیم را فقط حفظ نکن؛ آن‌ها را به تجربه و خروجی قابل مشاهده تبدیل کن.'],
    ['slug'=>'learning-execution','title'=>'پیوند یادگیری و اجرا','text'=>'مسیر یادگیری را به محیطی برای تمرین، آزمایش و پیاده‌سازی نزدیک کن.'],
    ['slug'=>'real-progress','title'=>'پیشرفت واقعی','text'=>'هر قدم باید تو را به توانایی بیشتر و مسیر حرفه‌ای روشن‌تری نزدیک کند.'],
];

function course_benefit_card(array $item,int $index,bool $featured=false): string {
    $n=str_pad((string)($index+1),2,'0',STR_PAD_LEFT);
    $base='/assets/benefits/benefit-'.$item['slug'];
    return '<article class="bc'.($featured?' bc--featured':'').' lp-rise" style="--lp-i:'.(int)$index.'">'
        .'<span class="bc__index" aria-hidden="true">'.fa($n).'</span>'
        .'<div class="bc__art"><img src="'.$base.'-960.webp" srcset="'.$base.'-480.webp 480w, '.$base.'-960.webp 960w" sizes="(max-width: 767px) 70vw, 260px" width="960" height="960" loading="lazy" decoding="async" alt=""></div>'
        .'<h3>'.h($item['title']).'</h3>'
        .'<p>'.h($item['text']).'</p>'
        .'</article>';
}

function courses_benefits(): void {
    $items=COURSES_BENEFITS;
    $featured=2; // ساخت پروژه: the promise the brand is built on.
    echo '<section class="lp__section courses-benefits" id="benefits" aria-labelledby="benefits-title">'.courses_float_layer().'<div class="lp__container">';
    echo '<div class="lp__head lp__head--center"><h2 class="lp__title" id="benefits-title">یادگیری از تماشا جدا می‌شود</h2><p class="lp__lede">این پنج اصل، معیار انتخاب هر مسیر در NOVENTIX است.</p></div>';
    echo '<div class="bc-layout">';
    echo '<div class="bc-layout__featured">'.course_benefit_card($items[$featured],$featured,true).'</div>';
    echo '<div class="bc-layout__grid">';
    foreach ($items as $i=>$item) if ($i!==$featured) echo course_benefit_card($item,$i);
    echo '</div>';
    echo '</div></div></section>';
}

/* The brand belief, kept word for word. */
function courses_philosophy(): void {
    echo '<section class="lp__section lp__section--tinted courses-philosophy" aria-labelledby="philosophy-title"><div class="lp__container">';
    echo '<div class="phil"><blockquote class="phil__quote"><p>«هر تلاشی ارزشمند نیست، تلاشی ارزشمند است که تو را جلوتر ببرد، چون هدف فقط حرکت کردن نیست، جلو رفتن است!»</p></blockquote>';
    echo '<div class="phil__body"><h2 class="lp__title" id="philosophy-title">یادگیری فقط حرکت کردن نیست؛ جلو رفتن است.</h2>';
    echo '<p class="lp__lede">در NOVENTIX باور داریم که یادگیری زمانی ارزشمند است که به توانایی واقعی تبدیل شود. هدف فقط دیدن دوره‌ها و جمع‌کردن اطلاعات نیست؛ هدف این است که بتوانی آموخته‌هایت را به کار بگیری، تجربه کسب کنی و هر بار یک قدم جلوتر بروی.</p>';
    echo '<p class="phil__slogan">ما دنبال پیشرفتیم، نه فقط بیهوده تلاش کردن.</p>';
    echo '</div></div></div></section>';
}

function courses_plans_section(): void {
    echo '<section class="lp__section lp__section--dark plans-band" id="plans" aria-labelledby="plans-title"><div class="lp__container">';
    echo '<div class="lp__head lp__head--center"><h2 class="lp__title" id="plans-title">دو پلن روشن؛ یکی برای شروع، یکی برای کار جدی</h2>'
        .'<p class="lp__lede">با پلن رایگان شروع کن و هر وقت به منابع بیشتر، ترمینال و پروژه‌های تخصصی نیاز داشتی به پرو ارتقا بده. خرید اشتراک، دوره‌های پولی را باز نمی‌کند؛ هر دوره جداگانه خریداری می‌شود.</p></div>';
    plan_cards(false,'dark');
    echo '</div></section>';
}

function comparison_cell(string $value): string {
    $value=trim($value);
    if ($value==='دارد') {
        return '<span class="cmp cmp--yes"><svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="m5 12.6 4.4 4.4L19 7.4" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"/></svg><span class="sr-only">دارد</span></span>';
    }
    if ($value==='ندارد') {
        return '<span class="cmp cmp--no"><svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M7 7l10 10M17 7 7 17" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"/></svg><span class="sr-only">ندارد</span></span>';
    }
    if ($value==='محدود') {
        return '<span class="cmp cmp--lim"><svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><circle cx="12" cy="12" r="7.4" fill="none" stroke="currentColor" stroke-width="1.9"/><path d="M8.6 12h6.8" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round"/></svg><span>محدود</span></span>';
    }
    return '<span class="cmp cmp--val">'.h($value).'</span>';
}

function courses_comparison_section(): void {
    echo '<section class="lp__section courses-compare" id="plan-features" aria-labelledby="plan-features-title"><div class="lp__container">';
    echo '<div class="lp__head lp__head--center"><h2 class="lp__title" id="plan-features-title">مقایسه پلن‌ها</h2><p class="lp__lede">هر ردیف همان سقفی است که سرور اعمال می‌کند.</p></div>';
    echo '<div class="plan-comparison-shell"><div class="plan-comparison-scroll" role="region" tabindex="0" aria-label="جدول مقایسهٔ پلن رایگان و پرو">'
        .'<table class="plan-comparison-table"><caption>مقایسهٔ امکانات پلن رایگان و پرو</caption>'
        .'<thead><tr><th scope="col">امکانات</th><th scope="col">رایگان</th><th scope="col">پرو</th></tr></thead><tbody>';
    foreach (COMPARISON_GROUPS as $group=>$rows) {
        echo '<tr class="plan-comparison-group"><th scope="rowgroup" colspan="3">'.h($group).'</th></tr>';
        foreach ($rows as $label) {
            if (!isset(COMPARISON[$label])) continue;
            echo '<tr><th scope="row">'.h($label).'</th>';
            foreach (array_slice(COMPARISON[$label],0,2) as $value) echo '<td>'.comparison_cell($value).'</td>';
            echo '</tr>';
        }
    }
    echo '</tbody></table></div></div></div></section>';
}

/* The three steps anyone takes through the catalogue. Every circle is a real
 * stage of the journey; the curved path between them is drawn once, in CSS, and
 * a highlight rides it toward the stage under the pointer. */
const COURSE_PATH_STEPS=[
    ['step'=>'انتخاب مسیر','title'=>'انتخاب هدف و دوره مناسب','text'=>'از هدفی که داری شروع کن و دوره‌ای را بردار که مسیرت را به آن نزدیک می‌کند.'],
    ['step'=>'یادگیری و تمرین','title'=>'یادگیری مفاهیم و تمرین عملی','text'=>'هر مفهوم را با تمرین همان جلسه محکم کن تا دانسته به مهارت تبدیل شود.'],
    ['step'=>'ساخت و پیشرفت','title'=>'اجرای آموخته‌ها و رشد مهارت','text'=>'آموخته‌ها را در یک پروژه اجرا کن و با هر خروجی یک قدم جلوتر برو.'],
];

function courses_learning_path(): void {
    echo '<section class="lp__section courses-path" id="learning-path" aria-labelledby="learning-path-title"><div class="lp__container">';
    echo '<div class="lp__head lp__head--center"><h2 class="lp__title" id="learning-path-title">دورهٔ درست، آن است که به کارت بیاید</h2><p class="lp__lede">هر مسیر در NOVENTIX سه مرحله دارد؛ از انتخاب تا ساختن.</p></div>';
    echo '<div class="pathway" data-pathway>'
        .'<svg class="pathway__curve" viewBox="0 0 1000 320" preserveAspectRatio="none" aria-hidden="true" focusable="false">'
        .'<path class="pathway__base" d="M120 90 C300 90 260 230 500 230 S700 90 880 90" fill="none"/>'
        .'<path class="pathway__trail" id="pathway-trail" d="M120 90 C300 90 260 230 500 230 S700 90 880 90" fill="none" pathLength="100"/>'
        .'</svg>';
    foreach (COURSE_PATH_STEPS as $i=>$item) {
        echo '<article class="pathway__step pathway__step--'.($i+1).' lp-rise" style="--lp-i:'.$i.'">'
            .'<span class="pathway__node" aria-hidden="true"><span class="pathway__num">'.fa($i+1).'</span></span>'
            .'<div class="pathway__body"><span class="pathway__label">'.$item['step'].'</span><h3>'.h($item['title']).'</h3><p>'.h($item['text']).'</p></div>'
            .'</article>';
    }
    echo '</div></div></section>';
}

/* Exclusive accordion. `name` gives the single-open behaviour natively; the
 * script mirrors it with one shared value so the animation and aria state stay
 * in step. Only one answer can ever be open. */
function courses_faq(): void {
    $items=[
        ['چطور به دوره‌ها دسترسی پیدا کنم؟','ساخت حساب رایگان است. بعد از ورود، از همین صفحه دوره را انتخاب می‌کنی؛ دوره‌های رایگان همان‌جا باز می‌شوند و دوره‌های پولی از طریق سبد خرید فعال می‌شوند.'],
        ['تفاوت پلن رایگان و پرو چیست؟','پلن رایگان برای شروع و اجرای پروژه‌های مقدماتی است. پلن پرو منابع اجرا، تعداد پروژه، ترمینال میزکار و تاریخچهٔ نسخه‌ها را بیشتر می‌کند. جدول کامل مقایسهٔ امکانات در همین صفحه آمده است.'],
        ['آیا خرید پلن پرو دوره‌های پولی را باز می‌کند؟','نه. خرید اشتراک فقط امکانات پلن را فعال می‌کند. هر دورهٔ پولی جداگانه خریداری می‌شود.'],
        ['تفاوت خرید دوره و خرید اشتراک چیست؟','خرید دوره مالکیت همان دوره را برای همیشه به حساب تو اضافه می‌کند. خرید اشتراک دسترسی به امکانات میزکار را برای مدت دورهٔ پرداختی فعال می‌کند.'],
        ['دوره‌ای که خریده‌ام چقدر در دسترس می‌ماند؟','دسترسی خریداری‌شده به محتوای همان دوره مادام‌العمر است و به پایان اشتراک وابسته نیست.'],
        ['اگر اشتراکم تمام شود چه می‌شود؟','حساب، پروژه‌ها و فایل‌های میزکار حذف نمی‌شوند و خواندنی می‌مانند. فقط امکاناتی که به پلن پرو وابسته‌اند تا زمان تمدید متوقف می‌شوند.'],
    ];
    echo '<section class="lp__section courses-faq-band" id="courses-faq" aria-labelledby="courses-faq-title"><div class="lp__container">';
    echo '<div class="lp__head lp__head--center"><h2 class="lp__title" id="courses-faq-title">سؤالات متداول</h2><p class="lp__lede">هر چه پیش از شروع لازم است بدانی، کوتاه و روشن.</p></div>';
    echo '<div class="faq" data-faq>';
    foreach ($items as $i=>[$question,$answer]) {
        $id='faq-panel-'.$i;
        echo '<details class="faq__item" name="courses-faq" data-faq-item>'
            .'<summary aria-controls="'.$id.'"><span class="faq__q">'.h($question).'</span><span class="faq__mark" aria-hidden="true"></span></summary>'
            .'<div class="faq__body" id="'.$id.'" role="region"><p>'.h($answer).'</p></div>'
            .'</details>';
    }
    echo '</div></div></section>';
}

/* Ends the page in the footer's own colour and hands over to it without the
 * grey strip that used to sit between them. */
function courses_final_cta(): void {
    echo '<section class="lp__section courses-final" aria-labelledby="courses-final-title"><div class="lp__container"><div class="courses-final__inner">';
    echo '<h2 class="lp__title" id="courses-final-title">از همین امروز شروع کن</h2>';
    echo '<p class="lp__lede">یک حساب رایگان بساز، یک مسیر را انتخاب کن و اولین قدم را امروز بردار.</p>';
    echo '<div class="lp-hero__actions"><a class="lp__btn lp__btn--primary" href="'.h(url('register')).'">ساخت حساب رایگان ←</a><a class="lp__btn lp__btn--gold" href="#course-catalog">دیدن دوره‌ها</a></div>';
    echo '</div></div></section>';
}

function page_courses(): void {
    global $me;
    $state=courses_query_state();
    $all=courses_index_rows();
    $rows=courses_filter($all,$state);
    head_page('دوره‌ها','دوره‌های Noventix؛ از پایتون و هوش مصنوعی تا علم داده، با پروژهٔ واقعی، تمرین و مسیر مشخص برای رسیدن به توانایی ساختن.',false,true);
    echo '<main class="lp courses-page">';
    courses_hero($all);
    courses_filter_bar($all,$state);
    courses_catalog($all,$rows,$state,$me);
    courses_benefits();
    courses_philosophy();
    courses_plans_section();
    courses_comparison_section();
    courses_learning_path();
    courses_faq();
    courses_final_cta();
    echo '<script src="/assets/courses.js?v=4" defer></script>';
    echo '</main>';
    foot_page();
}
