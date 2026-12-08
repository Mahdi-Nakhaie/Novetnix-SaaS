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
        // The cover the project owner supplied, taken from the course's own
        // registry entry. A course without one renders no image rather than a
        // stand-in, so a card can never show artwork for a course it is not.
        $cover=COURSE_PROFILES[$slug]['cover'] ?? null;
        $out[]=[
            'id'=>(int)$row['id'],
            'slug'=>$slug,
            'title'=>(string)$row['title'],
            'description'=>(string)$row['description'],
            'cover'=>$cover,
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

/* The six options of the catalogue toolbar, in the order the product asks for.
 * Three of them reorder the catalogue; the other three are criteria and narrow
 * it. Both behaviours read the same real rows, so no option can produce a
 * course the database does not describe. */
const COURSE_SORTS=[
    'popular'=>'محبوب‌ترین',
    'no-prerequisite'=>'بدون پیش‌نیاز',
    'newest'=>'دوره‌های جدید',
    'advanced'=>'پیشرفته',
    'discount'=>'تخفیف‌دار',
    'best-selling'=>'پرفروش‌ترین',
];

// The options that filter rather than reorder. Declared once so the toolbar and
// the query can never disagree about which option does what.
const COURSE_CRITERIA=['no-prerequisite','advanced','discount'];

// The catalogue never renders more than this many cards in one page.
const COURSE_PAGE_SIZE=9;

function courses_query_state(): array {
    $q=trim((string)($_GET['q'] ?? ''));
    if (mb_strlen($q)>80) $q=mb_substr($q,0,80);
    $access=(string)($_GET['access'] ?? 'all');
    if (!isset(COURSE_ACCESS_FILTERS[$access])) $access='all';
    $sort=(string)($_GET['sort'] ?? 'newest');
    if (!isset(COURSE_SORTS[$sort])) $sort='newest';
    // A page number is a small positive integer or it is page one. It is never
    // taken from a string that could carry anything else.
    $page=(int)($_GET['page'] ?? 1);
    if ($page<1 || $page>9999) $page=1;
    $state=['q'=>$q,'access'=>$access,'sort'=>$sort,'page'=>$page];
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
    // The three criteria narrow the catalogue instead of reordering it. A
    // course whose schema has no such column cannot claim the criterion, so
    // «پیشرفته» and «تخفیف‌دار» honestly return nothing until the data exists.
    if ($sort==='discount') {
        $rows=array_values(array_filter($rows,static fn(array $r): bool=>(int)$r['discount']>0));
        $sort='newest';
    } elseif ($sort==='no-prerequisite') {
        $rows=array_values(array_filter($rows,static fn(array $r): bool=>$r['has_prerequisite']!==true));
        $sort='newest';
    } elseif ($sort==='advanced') {
        $rows=array_values(array_filter($rows,static fn(array $r): bool=>course_level_rank((string)$r['level'])===3));
        $sort='newest';
    }
    $titleCmp=static fn(array $a,array $b): int=>strcmp((string)$a['title'],(string)$b['title']);
    if ($sort==='popular') {
        usort($rows,static fn(array $a,array $b): int=>$b['learners']<=>$a['learners'] ?: $titleCmp($a,$b));
    } elseif ($sort==='best-selling') {
        usort($rows,static fn(array $a,array $b): int=>$b['sales']<=>$a['sales'] ?: $titleCmp($a,$b));
    } else {
        // Newest first; a tie keeps the catalogue order rather than shuffling.
        usort($rows,static fn(array $a,array $b): int=>strcmp((string)$b['created_at'],(string)$a['created_at']) ?: $a['id']<=>$b['id']);
    }
    return $rows;
}

/* One page of the already-filtered catalogue. A page number outside the real
 * range falls back to the first page, so a filter that shrinks the result set
 * can never leave the visitor on an empty page 4. */
function courses_paginate(array $rows,int $page,int $perPage=COURSE_PAGE_SIZE): array {
    $total=count($rows);
    $pages=max(1,(int)ceil($total/$perPage));
    if ($page<1 || $page>$pages) $page=1;
    $offset=($page-1)*$perPage;
    return [
        'page'=>$page,
        'pages'=>$pages,
        'total'=>$total,
        'per_page'=>$perPage,
        'from'=>$total>0 ? $offset+1 : 0,
        'to'=>min($total,$offset+$perPage),
        'rows'=>array_slice($rows,$offset,$perPage),
    ];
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

function courses_url(array $state,array $override=[],string $base='courses/all'): string {
    $state=array_merge($state,$override);
    $params=[];
    if (($state['q'] ?? '')!=='') $params['q']=$state['q'];
    if (($state['access'] ?? 'all')!=='all') $params['access']=$state['access'];
    if (($state['sort'] ?? 'newest')!=='newest') $params['sort']=$state['sort'];
    foreach (['topic','instructor','level'] as $key) if (($state[$key] ?? '')!=='') $params[$key]=$state[$key];
    if ((int)($state['page'] ?? 1)>1) $params['page']=(int)$state['page'];
    return url($base.($params?'?'.http_build_query($params):''));
}

/* The curated slice the discovery page shows. Half the slots go to the courses
 * with the most real enrolments, the other half to the most recently created
 * ones; duplicates collapse and any leftover slot is filled in catalogue order.
 * Nothing is ranked by an invented score, and a catalogue smaller than the
 * slice simply shows every course it has. */
function courses_featured(array $rows,int $limit=6): array {
    if (count($rows)<=$limit) return $rows;
    $byPopular=$rows;
    usort($byPopular,static fn(array $a,array $b): int=>$b['learners']<=>$a['learners'] ?: $b['sales']<=>$a['sales'] ?: $a['id']<=>$b['id']);
    $byNewest=$rows;
    usort($byNewest,static fn(array $a,array $b): int=>strcmp((string)$b['created_at'],(string)$a['created_at']) ?: $a['id']<=>$b['id']);
    $picked=[]; $seen=[];
    $take=static function(array $list,int $slots) use (&$picked,&$seen): void {
        foreach ($list as $row) {
            if ($slots<=0) break;
            if (isset($seen[$row['slug']])) continue;
            $seen[$row['slug']]=true; $picked[]=$row; $slots--;
        }
    };
    $half=(int)ceil($limit/2);
    $take($byPopular,$half);
    $take($byNewest,$limit-count($picked));
    $take($rows,$limit-count($picked));
    return $picked;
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

/* The action under a card. A learner who already holds the course (an
 * enrolment or a purchase row) gets the way back into it; everyone else gets
 * the course's own page, which owns the access decision, with a label that says
 * what waits there. The cart button appears only where a purchase is actually
 * possible, so no card offers a path the server would refuse. */
function course_card_actions(array $row,?array $me,bool $holds): string {
    $slug=(string)$row['slug'];
    if ($holds) {
        $label='ادامه یادگیری';
        $href=url('dashboard/course/'.$slug);
    } else {
        $label=$row['free'] ? 'شروع رایگان' : 'مشاهده و خرید دوره';
        $href=url('course/'.$slug);
    }
    $cart='';
    if (!$row['free'] && !$holds && (int)$row['price']>0 && COMMERCE_ENABLED) {
        $cart='<form class="cc-buy" method="post" action="'.h(url('cart/add')).'">'
            .'<input type="hidden" name="csrf" value="'.h(csrf()).'">'
            .'<input type="hidden" name="key" value="'.h('course:'.$slug).'">'
            .'<button class="cc-buy__btn" type="submit" aria-label="'.h('افزودن «'.$row['title'].'» به سبد خرید').'">'
            .'<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M3 4h2.1l.7 3.2A2 2 0 0 1 7.8 9h10.9a2 2 0 0 1 1.9 2.6l-1.3 5A2 2 0 0 1 17.4 18H8.9a2 2 0 0 1-1.9-1.5L4.6 5.4" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"/><circle cx="9.5" cy="20.2" r="1.3" fill="currentColor"/><circle cx="16.6" cy="20.2" r="1.3" fill="currentColor"/></svg>'
            .'<span class="cc-buy__plus" aria-hidden="true">+</span>'
            .'</button></form>';
    }
    return '<div class="cc-actions">'
        .'<a class="cc-cta" href="'.h($href).'">'.h($label).'</a>'
        .$cart
        .'</div>';
}

/* The site has one course card: the home page's wide product card. Every list
 * renders this markup, so spacing, padding, artwork frame and foot are the same
 * whether a course is seen on the home page, the catalogue or a collection.
 * The cover is the artwork the project owner supplied, shown whole inside the
 * card's own frame rather than cropped. */
function course_card_html(array $row,?array $me,bool $holds,int $index=0): string {
    $slug=(string)$row['slug'];
    $price=$row['free'] ? '<span class="cc-price__free">رایگان</span>' : '<span class="cc-price__now">'.money((int)$row['price']).'</span>';
    if ($row['price_before']!==null) $price='<span class="cc-price__old">'.money((int)$row['price_before']).'</span>'.$price;
    $facts=[];
    if ((int)$row['lesson_count']>0) $facts[]='<li><strong>'.fa((int)$row['lesson_count']).'</strong><span>جلسه</span></li>';
    if ($row['minutes']!==null) $facts[]='<li><strong>'.fa((int)$row['minutes']).'</strong><span>دقیقه ویدیو</span></li>';
    $level=trim((string)($row['level'] ?? ''));
    if ($level!=='') $facts[]='<li><strong>'.h($level).'</strong><span>سطح</span></li>';

    $artwork='';
    if (!empty($row['cover'])) {
        $image=$row['cover'];
        $artwork='<img class="lp-course__img" src="'.h(url($image['src'])).'" alt="" width="'.(int)$image['width'].'" height="'.(int)$image['height'].'" loading="lazy" decoding="async">';
    } else {
        $artwork='<span class="lp-course__monogram" aria-hidden="true">'.h(mb_substr((string)$row['title'],0,1)).'</span>';
    }
    $kicker=trim((string)($row['topic'] ?? '')) ?: 'مسیر یادگیری پروژه‌محور';
    return '<article class="lp-course lp-rise" style="--lp-i:'.(int)$index.'">'
        .'<a class="lp-course__link" href="'.h(url('course/'.$slug)).'" aria-label="'.h('مشاهدهٔ دورهٔ '.$row['title']).'"></a>'
        .'<div class="lp-course__cover" aria-hidden="true"><div class="lp-course__art">'.$artwork.'</div><span class="lp-course__cover-meta" dir="ltr">NOVENTIX</span></div>'
        .'<div class="lp-course__body">'
        .'<div class="lp-course__kicker">'.h($kicker).'</div>'
        .'<h3 class="lp-course__title"><a href="'.h(url('course/'.$slug)).'">'.h($row['title']).'</a></h3>'
        .'<p class="lp-course__desc">'.h(course_tagline($row['description'])).'</p>'
        .($facts ? '<ul class="lp-course__facts">'.implode('',$facts).'</ul>' : '')
        .'<div class="lp-course__foot">'
        .'<div class="lp-course__price">'.$price.'</div>'
        .'<div class="lp-course__links">'.course_card_actions($row,$me,$holds).'</div>'
        .'</div>'
        .'</div></article>';
}

function courses_grid(array $rows,?array $me,array $enrolled): string {
    if (!$rows) return '';
    $html='<div class="lp-course-grid">';
    $i=0;
    foreach ($rows as $row) { $html.=course_card_html($row,$me,course_card_holds($row,$me,$enrolled),$i); $i++; }
    return $html.'</div>';
}

// Holding a course means an enrolment or a purchase row. The free tier alone is
// not an enrolment, so a free course still offers "start" until the learner
// actually starts it.
function course_card_holds(array $row,?array $me,array $enrolled): bool {
    if (isset($enrolled[$row['slug']])) return true;
    return $me && entitlement_course_purchased($me,(string)$row['slug']);
}

function courses_empty_state(array $state,?string $resetUrl=null): string {
    $criteria=in_array((string)($state['sort'] ?? ''),COURSE_CRITERIA,true);
    $hasFilters=$state['q']!=='' || ($state['access'] ?? 'all')!=='all' || $criteria || (bool)array_intersect_key($state,array_flip(['topic','instructor','level']));
    if ($state['q']!=='') {
        $title='دوره‌ای با این عبارت پیدا نشد';
        $text='عبارت جست‌وجو را کوتاه‌تر کن یا املای آن را بررسی کن.';
    } elseif ($criteria) {
        $title='دوره‌ای با این معیار در فهرست نیست';
        $text='هیچ دورهٔ منتشرشده‌ای این معیار را ندارد؛ یکی از گزینه‌های دیگر مرتب‌سازی را انتخاب کن.';
    } elseif ($hasFilters) {
        $title='با این فیلترها دوره‌ای پیدا نشد';
        $text='فیلتر قیمت را تغییر بده تا دوره‌های بیشتری ببینی.';
    } else {
        $title='هنوز دوره‌ای منتشر نشده';
        $text='به‌زودی دوره‌های تازه‌ای منتشر می‌شود.';
    }
    return '<div class="courses-empty" role="status"><h3>'.h($title).'</h3>'
        .'<p>'.h($text).'</p>'
        .($hasFilters?'<a class="lp__btn lp__btn--ghost" href="'.h($resetUrl ?? url('courses/all')).'">پاک‌کردن همهٔ فیلترها</a>':'')
        .'</div>';
}

/* The page controls under the catalogue. Every control is a real link that
 * carries the current search, filter and sort state, so it works with the
 * browser alone and stays shareable; the script only makes it swap in place. */
function courses_pager(array $state,int $page,int $pages): string {
    if ($pages<2) return '';
    $item=static function(int $number,string $label,bool $current=false) use ($state): string {
        if ($current) return '<span class="cpg__item is-active" aria-current="page">'.h($label).'</span>';
        return '<a class="cpg__item" href="'.h(courses_url($state,['page'=>$number])).'" data-catalog-link data-page="'.$number.'" aria-label="'.h('صفحهٔ '.fa($number)).'">'.h($label).'</a>';
    };
    $html='<nav class="cpg" aria-label="صفحه‌بندی دوره‌ها">';
    if ($page>1) $html.='<a class="cpg__nav" href="'.h(courses_url($state,['page'=>$page-1])).'" rel="prev" data-catalog-link data-page="'.($page-1).'" aria-label="صفحهٔ قبل"><span aria-hidden="true">→</span><span class="sr-only">صفحهٔ قبل</span></a>';
    else $html.='<span class="cpg__nav is-disabled" aria-disabled="true" aria-label="صفحهٔ قبل"><span aria-hidden="true">→</span></span>';
    // With few pages every number is shown; with many, the first, the last and
    // the neighbourhood of the current page are, with a gap in between.
    $numbers=[];
    if ($pages<=7) { $numbers=range(1,$pages); }
    else {
        $numbers=[1];
        if ($page>3) $numbers[]=0;
        for ($n=max(2,$page-1);$n<=min($pages-1,$page+1);$n++) $numbers[]=$n;
        if ($page<$pages-2) $numbers[]=0;
        $numbers[]=$pages;
    }
    foreach ($numbers as $number) {
        if ($number===0) { $html.='<span class="cpg__gap" aria-hidden="true">…</span>'; continue; }
        $html.=$item($number,fa($number),$number===$page);
    }
    if ($page<$pages) $html.='<a class="cpg__nav" href="'.h(courses_url($state,['page'=>$page+1])).'" rel="next" data-catalog-link data-page="'.($page+1).'" aria-label="صفحهٔ بعد"><span aria-hidden="true">←</span><span class="sr-only">صفحهٔ بعد</span></a>';
    else $html.='<span class="cpg__nav is-disabled" aria-disabled="true" aria-label="صفحهٔ بعد"><span aria-hidden="true">←</span></span>';
    return $html.'</nav>';
}

// ---- Sections ------------------------------------------------------------

function courses_hero(array $all): void {
    $feature=$all[0] ?? null;
    echo '<section class="lp-hero courses-hero" aria-labelledby="courses-hero-title">'.courses_float_layer().'<div class="lp__container"><div class="lp-hero__grid courses-hero__grid">';
    echo '<div class="lp-hero__copy courses-hero__copy"><h1 class="lp-hero__title" id="courses-hero-title">دوره‌ای که به <em>توانایی ساختن</em> برسد</h1>';
    echo '<p class="lp-hero__lede">هر دوره از یک مسئلهٔ واقعی شروع می‌شود و با پروژه و تمرین به مهارتی می‌رسد که خودت می‌توانی تکرارش کنی. مسیرها را این‌جا ببین، مقایسه کن و همانی را انتخاب کن که تو را جلو می‌برد.</p>';
    echo '<div class="lp-hero__actions"><a class="lp__btn lp__btn--primary" href="'.h(url('courses/all')).'">دیدن همهٔ دوره‌ها ←</a><a class="lp__btn lp__btn--ghost" href="#plans">پلن‌ها و امکانات</a></div>';
    echo '</div>';
    echo '<div class="courses-hero__visual" aria-hidden="true">';
    echo '<div class="courses-hero__object">'.($feature ? course_chip_html($feature,'lg') : '<span class="courses-hero__mark">N</span>').'</div>';
    echo '</div>';
    echo '</div></div></section>';
}

/* The search field. Both pages render the same control so the visitor never
 * meets two different search boxes; only where a submit leads changes. On the
 * catalogue it is embedded in the toolbar's own form, because a form inside a
 * form is invalid HTML. */
function courses_search_field(array $state,string $action,?string $clearUrl=null,bool $asForm=true): string {
    $clearUrl=$clearUrl ?? url($action);
    $field='<div class="cf__search">'
        .'<svg class="cf__icon" viewBox="0 0 24 24" aria-hidden="true" focusable="false"><circle cx="10.5" cy="10.5" r="6.4" fill="none" stroke="currentColor" stroke-width="1.9"/><path d="M15.4 15.4 20.4 20.4" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round"/></svg>'
        .'<label class="sr-only" for="course-q">جست‌وجوی دوره</label>'
        .'<input id="course-q" class="cf__input" type="search" name="q" value="'.h($state['q']).'" placeholder="دنبال چه موضوعی هستی؟ مثلاً هوش مصنوعی" autocomplete="off" '
        .'role="combobox" aria-autocomplete="list" aria-controls="course-suggest" aria-expanded="false" data-course-search>'
        .'<a class="cf__clear"'.($state['q']===''?' hidden':'').' href="'.h($clearUrl).'" aria-label="پاک‌کردن جست‌وجو" data-course-clear>'
        .'<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M7 7l10 10M17 7 7 17" fill="none" stroke="currentColor" stroke-width="2.1" stroke-linecap="round"/></svg>'
        .'</a>'
        .'<div class="cf__suggest" id="course-suggest" role="listbox" aria-label="پیشنهادهای جست‌وجو" data-course-suggest hidden></div>'
        .'</div>'
        .'<button class="cf__submit" type="submit"><svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><circle cx="10.5" cy="10.5" r="6.4" fill="none" stroke="currentColor" stroke-width="1.9"/><path d="M15.4 15.4 20.4 20.4" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round"/></svg><span>جست‌وجو</span></button>';
    if (!$asForm) return '<div class="cf--search">'.$field.'</div>';
    return '<form class="cf cf--search" method="get" action="'.h(url($action)).'" role="search" aria-label="جست‌وجوی دوره">'.$field.'</form>';
}

function courses_discovery_search(): void {
    $state=['q'=>trim((string)($_GET['q'] ?? '')),'access'=>'all','sort'=>'newest','page'=>1];
    echo '<section class="lp__section courses-search-section" aria-labelledby="courses-search-title"><div class="lp__container">';
    echo '<h2 class="sr-only" id="courses-search-title">جست‌وجوی دوره‌ها</h2>';
    echo courses_search_field($state,'courses/all',url('courses'));
    echo '</div></section>';
}

/* The discovery page shows a curated slice, not the whole catalogue. The title
 * and the way to the full catalogue share one heading row: the title on the
 * right, the «همه دوره‌ها» button on the left, both on the title's own baseline.
 * The cards live in a horizontal track, so adding courses lengthens the track
 * instead of the page. */
function courses_featured_section(array $all,?array $me): void {
    $featured=courses_featured($all);
    $enrolled=courses_enrollments($me);
    echo '<section class="lp__section courses-featured" id="featured-courses" aria-labelledby="featured-title"><div class="lp__container">';
    echo '<div class="lp__head lp__head--split"><div class="lp__head-row">';
    echo '<h2 class="lp__title" id="featured-title">مسیرت رو انتخاب کن</h2>';
    echo '<div class="courses-featured__actions">';
    echo '<div class="cf-nav" role="group" aria-label="پیمایش دوره‌های منتخب" data-featured-nav'.(count($featured)<2?' hidden':'').'>';
    echo '<button class="cf-nav__btn" type="button" data-featured-prev aria-label="دوره‌های قبلی" disabled><span aria-hidden="true">→</span></button>';
    echo '<button class="cf-nav__btn" type="button" data-featured-next aria-label="دوره‌های بعدی"><span aria-hidden="true">←</span></button>';
    echo '</div>';
    echo '<a class="lp__btn lp__btn--primary courses-featured__all" href="'.h(url('courses/all')).'">همه دوره‌ها <span aria-hidden="true">←</span></a>';
    echo '</div>';
    echo '</div></div>';
    if ($featured) {
        echo '<div class="courses-featured__track" data-featured-track tabindex="0" role="region" aria-label="دوره‌های منتخب">';
        foreach ($featured as $i=>$row) echo course_card_html($row,$me,course_card_holds($row,$me,$enrolled),$i);
        echo '</div>';
    } else {
        echo courses_empty_state(['q'=>'','access'=>'all','sort'=>'newest']);
    }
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
    $table=comparison_table();
    foreach (COMPARISON_GROUPS as $group=>$rows) {
        echo '<tr class="plan-comparison-group"><th scope="rowgroup" colspan="3">'.h($group).'</th></tr>';
        foreach ($rows as $label) {
            if (!isset($table[$label])) continue;
            echo '<tr><th scope="row">'.h($label).'</th>';
            foreach (array_slice($table[$label],0,2) as $value) echo '<td>'.comparison_cell($value).'</td>';
            echo '</tr>';
        }
    }
    echo '</tbody></table></div></div>';
    // The editor's own split, written straight from the catalogue the editor
    // page and every editor endpoint gate on. A capability added there appears
    // here without a second edit, and nothing the product cannot do is listed.
    echo '<div class="plan-editor-split" id="editor-capabilities">'
        .'<article class="plan-editor-split__card"><h3>ویرایشگر استاندارد پایتون</h3><p>برای هر دو پلن رایگان و پرو</p><ul>';
    foreach (editor_capability_labels(EDITOR_TIER_STANDARD) as $label) echo '<li>'.h($label).'</li>';
    echo '</ul></article><article class="plan-editor-split__card plan-editor-split__card--pro"><h3>ویرایشگر حرفه‌ای پایتون</h3><p>فقط با پلن پرو</p><ul>';
    foreach (editor_capability_labels(EDITOR_TIER_PROFESSIONAL) as $label) echo '<li>'.h($label).'</li>';
    echo '</ul></article></div></div></section>';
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
    // The route runs vertically through the circles; each stage's text sits to
    // one side of it, alternating, so the line never crosses a word.
    echo '<div class="pathway" data-pathway>';
    foreach (COURSE_PATH_STEPS as $i=>$item) {
        $side=$i%2===0?'start':'end';
        echo '<article class="pathway__step pathway__step--'.($i+1).' pathway__step--'.$side.' lp-rise" style="--lp-i:'.$i.'">'
            .'<div class="pathway__body"><span class="pathway__label">'.$item['step'].'</span><h3>'.h($item['title']).'</h3><p>'.h($item['text']).'</p></div>'
            .'<span class="pathway__node" aria-hidden="true"><span class="pathway__num">'.fa($i+1).'</span></span>'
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
    echo '<div class="lp-faq" data-faq>';
    foreach ($items as $i=>[$question,$answer]) {
        $id='faq-panel-'.$i;
        echo '<details class="lp-faq__item" name="courses-faq" data-faq-item>'
            .'<summary aria-controls="'.$id.'">'.h($question).'</summary>'
            .'<div class="lp-faq__body" id="'.$id.'" role="region"><p>'.h($answer).'</p></div>'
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
    echo '<div class="lp-hero__actions"><a class="lp__btn lp__btn--primary" href="'.h(url('register')).'">ساخت حساب رایگان ←</a><a class="lp__btn lp__btn--gold" href="'.h(url('courses/all')).'">دیدن همهٔ دوره‌ها</a></div>';
    echo '</div></div></section>';
}

function page_courses(): void {
    global $me;
    $all=courses_index_rows();
    head_page('دوره‌ها','دوره‌های Noventix؛ از پایتون و هوش مصنوعی تا علم داده، با پروژهٔ واقعی، تمرین و مسیر مشخص برای رسیدن به توانایی ساختن.',false,true);
    echo '<main class="lp courses-page">';
    courses_hero($all);
    courses_discovery_search();
    courses_featured_section($all,$me);
    courses_benefits();
    courses_philosophy();
    courses_plans_section();
    courses_comparison_section();
    courses_learning_path();
    courses_faq();
    courses_final_cta();
    echo '<script src="/assets/courses.js?v=6" defer></script>';
    echo '</main>';
    foot_page();
}
