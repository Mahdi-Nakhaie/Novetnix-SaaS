<?php
declare(strict_types=1);

/* Acceptance checks for the All Courses catalogue and the discovery page's
 * featured track.
 *
 * Every case renders the real page functions against a throwaway database. The
 * point is to prove the catalogue is a real, paginated, filterable view of the
 * same rows the rest of the product uses — and that nothing is invented to fill
 * a page, a filter or a card.
 */

define('ROOT', getenv('APP_ROOT') ?: '/var/www/noventix');
putenv('DB_DSN=sqlite:'.(getenv('COURSES_CATALOG_DB') ?: '/tmp/nv-courses-catalog/db.sqlite'));
require ROOT.'/src/app.php';
require_once ROOT.'/src/views.php';
require_once ROOT.'/src/courses_views.php';
require_once ROOT.'/src/courses_catalog_views.php';

$pass=0; $fail=0;
function ok(bool $c,string $l): void { global $pass,$fail; if ($c) { $pass++; echo "  ok  $l\n"; } else { $fail++; echo "  FAIL $l\n"; } }
function render(callable $fn): string { ob_start(); $fn(); return (string)ob_get_clean(); }
function with_query(array $query,callable $fn): string {
    $old=$_GET; $_GET=$query;
    try { return render($fn); } finally { $_GET=$old; }
}

db()->exec(file_get_contents(ROOT.'/database/schema.sqlite.sql'));

// Twelve published courses: one free, eleven paid. Real creation dates and real
// engagement rows give the ordering options something honest to order by.
q("INSERT INTO courses(id,slug,title,description,status,estimated_duration_minutes,created_at) VALUES (1,'python-foundations','دورهٔ رایگان','توضیح دورهٔ رایگان','published',45,'2026-01-05 10:00:00')");
for ($i=2;$i<=12;$i++) {
    q("INSERT INTO courses(id,slug,title,description,status,estimated_duration_minutes,created_at) VALUES (?,?,?,?,'published',60,?)",[
        $i,'course-'.$i,'دورهٔ شماره '.$i,'توضیح دورهٔ شماره '.$i,sprintf('2026-%02d-01 10:00:00',$i),
    ]);
}
q("INSERT INTO courses(id,slug,title,description,status) VALUES (99,'draft-course','پیش‌نویس','نباید دیده شود','draft')");
q("INSERT INTO users(id,phone) VALUES (90,'09000000001')");
q("INSERT INTO users(id,phone) VALUES (91,'09000000002')");
foreach ([90,91] as $user) {
    foreach ([3,3,3,3,3,5,5,5] as $index=>$course) {
        if ($index%2===0) q('INSERT OR IGNORE INTO enrollments(user_id,course_slug) VALUES (?,?)',[$user,'course-'.$course]);
    }
}
q("INSERT INTO course_purchases(user_id,course_slug) VALUES (90,'course-7')");
q("INSERT INTO course_purchases(user_id,course_slug) VALUES (91,'course-7')");

$GLOBALS['me']=null;
$GLOBALS['path']='courses/all';

echo "the catalogue is its own route and page\n";
{
    $src=file_get_contents(ROOT.'/src/router.php');
    ok(str_contains($src,"if (\$path==='courses/all') { page_courses_catalog(); return; }"),'the catalogue route is registered before the discovery route');
    ok(str_contains($src,'redirect(\'courses/all?\'.http_build_query($keep))'),'an old filtered discovery link is forwarded to the catalogue');
    $html=with_query([],fn()=>page_courses_catalog());
    ok(substr_count($html,'<h1')===1,'the catalogue has exactly one h1');
    ok(str_contains($html,'>همه دوره‌ها</h1>'),'the page title names the full catalogue');
    ok(str_contains($html,'id="catalog-title"'),'the title is the page heading anchor');
    // The page opens straight into its tools: no breadcrumb, lead paragraph or
    // total sits above the search field.
    ok(!str_contains($html,'aria-label="مسیر صفحه"'),'no breadcrumb is printed above the tools');
    ok(!str_contains($html,'class="ccp__intro"'),'the header block above the tools is gone');
    ok(!str_contains($html,'ccp__total'),'the separate total line is gone; the count lives in the results status');
    $mainAt=strpos($html,'<main class="lp courses-page courses-catalog-page">');
    $h1At=strpos($html,'id="catalog-title"');
    $formAt=strpos($html,'data-catalog-form');
    $resultsAt=strpos($html,'data-catalog-results');
    ok($mainAt!==false&&$h1At!==false&&$h1At>$mainAt,'the heading is inside the page body');
    ok($formAt!==false&&$formAt>$h1At&&$formAt<$resultsAt,'the search and filter form is the first block after it');
    $between=substr($html,$h1At,$formAt-$h1At);
    ok(!preg_match('/<p\b|<nav\b/u',$between),'nothing but the hidden heading sits between the page frame and the tools');
}

echo "\nthe grid shows nine courses per page\n";
{
    $html=with_query([],fn()=>page_courses_catalog());
    ok(substr_count($html,'class="lp-course lp-rise"')===9,'page one renders exactly nine cards');
    ok(substr_count($html,'href="/course/course-')>=9,'every card links to a real course page');
    ok(!str_contains($html,'draft-course'),'a draft course never reaches the grid');

    $page=with_query(['page'=>2],fn()=>page_courses_catalog());
    ok(substr_count($page,'class="lp-course lp-rise"')===3,'the last page renders the remaining three cards');
    ok(str_contains($page,'صفحه ۲ از ۲'),'the page indicator names the current and total page');
    ok(str_contains($page,'aria-current="page">۲</span>'),'the current page number is marked');
    ok(str_contains($page,'rel="prev"'),'page two offers a previous control');
    ok(!str_contains($page,'rel="next"'),'page two has no next control');
    $first=with_query([],fn()=>page_courses_catalog());
    ok(str_contains($first,'rel="next"'),'page one offers a next control');
    ok(!str_contains($first,'rel="prev"'),'page one has no previous control');
    ok(substr_count($first,'cpg__nav is-disabled')===1,'the unavailable control is disabled, not removed');

    // Three cards still share a row, but on a wider measure than the rest of
    // the site, so each card keeps a readable title, price and action.
    $css=file_get_contents(ROOT.'/public/assets/landing.css');
    ok(str_contains($css,'--lp-container: 1180px'),'the site default container is unchanged');
    ok(str_contains($css,'.courses-page .lp__container,'),'the courses pages share one wider container');
    ok(str_contains($css,'.courses-catalog-page .lp__container { max-width: 1340px; }'),'the catalogue card measure is wider than the default');
    ok(str_contains($css,'grid-template-columns: repeat(3, minmax(0, 1fr));'),'three cards still share a desktop row');
}

echo "\npagination follows the filtered result set\n";
{
    $p=courses_paginate(courses_index_rows(),1);
    ok($p['total']===12,'the catalogue total is the real published count');
    ok($p['pages']===2,'the page count is calculated from the total');
    ok($p['from']===1 && $p['to']===9,'page one covers courses one to nine');
    $p2=courses_paginate(courses_index_rows(),2);
    ok($p2['from']===10 && $p2['to']===12,'page two covers courses ten to twelve');
    $beyond=courses_paginate(courses_index_rows(),99);
    ok($beyond['page']===1,'an out-of-range page falls back to the first page');

    $free=with_query(['access'=>'free'],fn()=>page_courses_catalog());
    ok(str_contains($free,'۱ دوره'),'the free filter reduces the count');
    ok(!str_contains($free,'class="cpg"'),'a single page needs no pager');
    ok(substr_count($free,'class="lp-course lp-rise"')===1,'the free filter leaves one card');

    // A page that becomes invalid after filtering is pulled back to page one.
    $shrunk=with_query(['access'=>'free','page'=>2],fn()=>page_courses_catalog());
    ok(substr_count($shrunk,'class="lp-course lp-rise"')===1,'a stale page number still shows the first page of the filtered set');
    ok(!str_contains($shrunk,'صفحه ۲ از ۲'),'a stale page number is not announced');
}

echo "\nthe price filter and the six options are real controls\n";
{
    $html=with_query([],fn()=>page_courses_catalog());
    ok(substr_count($html,'data-facet="access"')===3,'three price options are offered');
    ok(str_contains($html,'data-value="all"')&&str_contains($html,'data-value="free"')&&str_contains($html,'data-value="paid"'),'the options are همه، رایگان and پولی');
    ok(substr_count($html,'data-facet="sort"')===6,'all six ordering options are inline');
    ok(!str_contains($html,'<select name="sort"'),'no option is hidden in a dropdown');
    ok(str_contains($html,'<span class="cct__label" id="catalog-sort-label">مرتب‌سازی:</span>'),'the ordering group is labelled');
    ok(str_contains($html,'data-facet="sort" data-value="popular"'),'the default option is marked active');
    ok(str_contains($html,'data-facet="access" data-value="all"'),'the default price filter is marked active');

    $paid=with_query(['access'=>'paid'],fn()=>page_courses_catalog());
    ok(str_contains($paid,'۱۱ دوره'),'the paid filter keeps the eleven paid courses');
    ok(!str_contains($paid,'href="/course/python-foundations"'),'the free course is filtered out');
    ok(str_contains($paid,'class="cf__seg-item is-active" aria-current="page" data-catalog-link data-facet="access" data-value="paid"'),'the chosen filter keeps its selected state');

    $newest=with_query(['sort'=>'newest'],fn()=>page_courses_catalog());
    ok(strpos($newest,'course-12')<strpos($newest,'course-11'),'newest orders by the real creation date');
    $popular=with_query(['sort'=>'popular'],fn()=>page_courses_catalog());
    ok(strpos($popular,'course-3')<strpos($popular,'course-2'),'popular orders by the real enrolment count');
    $best=with_query(['sort'=>'best-selling'],fn()=>page_courses_catalog());
    ok(strpos($best,'course-7')<strpos($best,'course-2'),'best-selling orders by the real purchase count');
    $advanced=with_query(['sort'=>'advanced'],fn()=>page_courses_catalog());
    ok(str_contains($advanced,'class="courses-empty"'),'the advanced criterion explains its empty result');
    ok(!str_contains($advanced,'class="lp-course lp-rise"'),'the advanced criterion does not pad the page with unrelated courses');
    $discount=with_query(['sort'=>'discount'],fn()=>page_courses_catalog());
    ok(str_contains($discount,'class="courses-empty"'),'the discount criterion explains its empty result');
    $noPrereq=with_query(['sort'=>'no-prerequisite'],fn()=>page_courses_catalog());
    ok(str_contains($noPrereq,'class="lp-course lp-rise"'),'the no-prerequisite criterion keeps courses that declare none');

    $combined=with_query(['q'=>'شماره','access'=>'paid','sort'=>'popular'],fn()=>page_courses_catalog());
    ok(str_contains($combined,'دورهٔ شماره 5'),'search, filter and order work together');
    ok(!str_contains($combined,'دورهٔ رایگان'),'the combined view excludes what does not match');
}

echo "\nthe URL carries the whole catalogue state\n";
{
    ok(courses_url(['q'=>'','access'=>'all','sort'=>'newest','page'=>1])===url('courses/all'),'a default state has a clean URL');
    ok(courses_url(['q'=>'هوش','access'=>'free','sort'=>'popular','page'=>2])===url('courses/all?q=%D9%87%D9%88%D8%B4&access=free&sort=popular&page=2'),'every non-default control is preserved in the URL');
    ok(courses_url(['q'=>'','access'=>'all','sort'=>'newest','page'=>1],['page'=>3])===url('courses/all?page=3'),'a page link keeps the rest of the state');
    ok(courses_url(['q'=>'','access'=>'all','sort'=>'newest','page'=>1],['sort'=>'advanced'])===url('courses/all?sort=advanced'),'choosing a criterion is shareable');
    $html=with_query(['q'=>'شماره','access'=>'paid','sort'=>'popular'],fn()=>page_courses_catalog());
    ok(str_contains($html,'name="q" value="شماره"'),'the search field keeps its value');
    ok(str_contains($html,'<input type="hidden" name="access" value="paid">'),'a no-script submit keeps the price filter');
    ok(str_contains($html,'<input type="hidden" name="sort" value="popular">'),'a no-script submit keeps the order');
}

echo "\nthe discovery page features a curated, real selection\n";
{
    $rows=courses_index_rows();
    $featured=courses_featured($rows);
    ok(count($featured)===6,'the featured track holds six courses');
    ok(count(array_unique(array_column($featured,'slug')))===6,'no course is repeated in the track');
    $slugs=array_column($featured,'slug');
    ok(in_array('course-3',$slugs,true),'the most-enrolled course is featured');
    ok(in_array('course-12',$slugs,true),'the newest course is featured');
    ok(count(courses_featured(array_slice($rows,0,1)))===1,'a one-course catalogue shows the one course');

    $GLOBALS['path']='courses';
    $html=with_query([],fn()=>page_courses());
    ok(substr_count($html,'class="lp-course lp-rise"')===6,'the discovery page renders exactly the six featured cards');
    ok(!str_contains($html,'course-4'),'a course outside the selection is not on the discovery page');
    ok(str_contains($html,'>مسیرت رو انتخاب کن</h2>'),'the section carries the required title');
    ok(str_contains($html,'data-featured-track'),'the cards live in a horizontal track');
    ok(str_contains($html,'data-featured-prev')&&str_contains($html,'data-featured-next'),'desktop navigation controls exist');
    ok(str_contains($html,'data-featured-track tabindex="0" role="region"'),'the track is keyboard reachable and labelled as a region');
    ok(str_contains($html,'>همه دوره‌ها <span aria-hidden="true">←</span></a>'),'the full catalogue button sits in the heading row');
    $GLOBALS['path']='courses/all';
}

echo "\nthe track and the toolbar are styled and wired\n";
{
    $css=file_get_contents(ROOT.'/public/assets/landing.css');
    ok(preg_match('/\.courses-featured__track \{[^}]*overflow-x: auto/',$css)===1,'the track scrolls horizontally inside its section');
    ok(preg_match('/\.courses-featured__track \{[^}]*scroll-snap-type: x mandatory/',$css)===1,'the track snaps card by card');
    ok(preg_match('/\.courses-featured__track \{[^}]*grid-auto-columns: minmax\(0, 100%\)/',$css)===1,'each card is seen whole in the same card style used elsewhere');
    ok(str_contains($css,'.cf-nav__btn:disabled'),'the navigation controls show their disabled state');
    ok(str_contains($css,'.cpg__item.is-active'),'the current page has a visible state');
    ok(str_contains($css,'.cct__chip.is-active'),'the chosen option has a visible state');
    ok(str_contains($css,'@media (max-width: 767px)'),'the phone breakpoint is declared');
    ok(preg_match('/\.cct__chip \{[^}]*white-space: nowrap/',$css)===1,'an option label never breaks across lines');
    ok(str_contains($css,'[data-catalog-results].is-loading'),'the in-place update has a loading indicator');

    $js=file_get_contents(ROOT.'/public/assets/courses.js');
    ok(str_contains($js,'[data-featured-track]'),'the script drives the featured track');
    ok(str_contains($js,'scrollIntoView'),'navigation moves to a real card');
    ok(str_contains($js,'[data-catalog-results]'),'the script swaps the catalogue in place');
    ok(str_contains($js,'pushState'),'the URL is kept in step with the view');
    ok(str_contains($js,'popstate'),'back and forward restore the view');
    ok(str_contains($js,'aria-busy'),'the results region announces its busy state');
    ok(str_contains($js,'window.location.assign(url)'),'a failed update falls back to a normal navigation');
}

echo "\nempty and error states are honest\n";
{
    $none=with_query(['q'=>'ناموجود-هیچ'],fn()=>page_courses_catalog());
    ok(str_contains($none,'class="courses-empty"'),'an empty search shows a message');
    ok(!str_contains($none,'class="lp-course lp-rise"'),'an empty search shows no fabricated cards');
    ok(str_contains($none,'پاک‌کردن همهٔ فیلترها'),'the empty state offers a way back');
    ok(str_contains($none,'href="'.h(url('courses/all')).'"'),'the way back is the clean catalogue');
    $error=render(fn()=>courses_catalog_error());
    ok(str_contains($error,'role="alert"'),'the error state is announced');
    ok(str_contains($error,'تلاش دوباره'),'the error state offers a retry');
    ok(!str_contains($error,'class="cc'),'the error state invents no cards');
}

echo "\nSEO and sitemap know the new route\n";
{
    ok(seo_public_path('courses/all'),'the catalogue is a public path');
    ok(in_array('courses/all',seo_routes(),true),'the catalogue is in the sitemap');
}

echo "\nnothing on the catalogue is invented\n";
{
    $html=with_query([],fn()=>page_courses_catalog());
    foreach (['امتیاز','ستاره','نظرات','دانشجو'] as $fake) {
        ok(!str_contains($html,$fake),"no invented metric on the page: $fake");
    }
    ok(str_contains($html,'خرید جداگانه')||str_contains($html,'رایگان'),'the cards state the real access type');
}

echo "\n----------------------------------------\n";
echo "$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
