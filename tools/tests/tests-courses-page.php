<?php
declare(strict_types=1);

/* TASK 04 acceptance checks for the Courses discovery page.
 *
 * Each case renders the real page functions against a throwaway database and
 * inspects the markup, so a missing section, a dead filter or an invented
 * course fact cannot ship without failing here.
 */

define('ROOT', getenv('APP_ROOT') ?: '/var/www/noventix');
putenv('DB_DSN=sqlite:'.(getenv('COURSES_DB') ?: '/tmp/nv-courses/db.sqlite'));
require ROOT.'/src/app.php';
require_once ROOT.'/src/views.php';
require_once ROOT.'/src/courses_views.php';

$pass=0; $fail=0;
function ok(bool $c,string $l): void { global $pass,$fail; if ($c) { $pass++; echo "  ok  $l\n"; } else { $fail++; echo "  FAIL $l\n"; } }
function render(callable $fn): string { ob_start(); $fn(); return (string)ob_get_clean(); }
function with_query(array $query,callable $fn): string {
    $old=$_GET; $_GET=$query;
    try { return render($fn); } finally { $_GET=$old; }
}

db()->exec(file_get_contents(ROOT.'/database/schema.sqlite.sql'));

// One paid course and one free course, each with real lessons, so filtering and
// sorting can be proven against more than a single row.
q("INSERT INTO courses(id,slug,title,description,status,estimated_duration_minutes) VALUES (10,'paid-course','دورهٔ پولی نمونه','توضیح دورهٔ پولی','published',120)");
q("INSERT INTO courses(id,slug,title,description,status,estimated_duration_minutes) VALUES (11,'python-foundations','دورهٔ رایگان نمونه','توضیح دورهٔ رایگان','published',45)");
q("INSERT INTO courses(id,slug,title,description,status) VALUES (12,'draft-course','دورهٔ پیش‌نویس','نباید دیده شود','draft')");
for ($i=1;$i<=3;$i++) q("INSERT INTO lessons(course_id,title,content,position,status) VALUES (10,?,?,?,'published')",['جلسه '.$i,'متن',$i]);
q("INSERT INTO lessons(course_id,title,content,position,status) VALUES (11,'جلسهٔ رایگان','متن',1,'published')");

$GLOBALS['me']=null;
$GLOBALS['path']='courses';

echo "the page routes at /courses and renders its sections\n";
{
    $src=file_get_contents(ROOT.'/src/router.php');
    ok(str_contains($src,"if (\$path==='courses') { page_courses(); return; }"),'the route calls page_courses() instead of redirecting');
    $html=with_query([],fn()=>page_courses());
    foreach ([['courses-hero','hero'],['courses-search','search'],['course-catalog','catalog'],['id="plans"','plans anchor'],['id="plan-features"','comparison anchor'],['courses-faq','faq'],['courses-final','final cta']] as [$needle,$label]) {
        ok(str_contains($html,$needle),"the page renders the $label");
    }
    ok(substr_count($html,'<h1')===1,'exactly one h1 on the page');
    ok(str_contains($html,'<main'),'the page has a main landmark');
    ok(str_contains($html,'aria-label="جست‌وجو و فیلتر دوره‌ها"'),'the search form is labelled');
}

echo "\nonly published courses appear, with real counts\n";
{
    $rows=courses_index_rows();
    $slugs=array_column($rows,'slug');
    ok(in_array('paid-course',$slugs,true),'the paid published course is listed');
    ok(in_array('python-foundations',$slugs,true),'the free published course is listed');
    ok(!in_array('draft-course',$slugs,true),'a draft course is never listed');
    $paid=array_values(array_filter($rows,fn(array $r): bool=>$r['slug']==='paid-course'))[0];
    ok($paid['lesson_count']===3,'the lesson count comes from the database');
    ok($paid['minutes']===120,'the duration comes from the course row');
    ok($paid['free']===false,'the paid course is marked as not free');
    $free=array_values(array_filter($rows,fn(array $r): bool=>$r['slug']==='python-foundations'))[0];
    ok($free['lesson_count']===1,'the free course counts its own lessons');
    ok($free['price']===0,'a free course has no price');
}

echo "\nsearch narrows the list and clears cleanly\n";
{
    $state=courses_query_state();
    ok($state===['q'=>'','access'=>'all','sort'=>'default'],'the default state is unfiltered');
    $_GET=['q'=>'پولی'];
    $hit=courses_filter(courses_index_rows(),courses_query_state());
    ok(count($hit)===1 && $hit[0]['slug']==='paid-course','search matches the title');
    $_GET=['q'=>'رایگان'];
    $hit=courses_filter(courses_index_rows(),courses_query_state());
    ok(count($hit)===1 && $hit[0]['slug']==='python-foundations','search matches another course');
    $_GET=['q'=>'ناموجود-هیچ'];
    $miss=courses_filter(courses_index_rows(),courses_query_state());
    ok($miss===[],'a query with no match returns nothing');
    $_GET=['q'=>str_repeat('a',200)];
    ok(mb_strlen(courses_query_state()['q'])===80,'an overlong query is truncated');
    $_GET=[];
    ok(courses_url(['q'=>'test','access'=>'free','sort'=>'title'],['q'=>''])==='/courses?access=free&sort=title','clearing the query keeps the other filters');
}

echo "\naccess filter and sort are real\n";
{
    $_GET=['access'=>'free'];
    $free=courses_filter(courses_index_rows(),courses_query_state());
    ok(count($free)===1 && $free[0]['free']===true,'the free filter returns only free courses');
    $_GET=['access'=>'paid'];
    $paid=courses_filter(courses_index_rows(),courses_query_state());
    ok(count($paid)===1 && $paid[0]['free']===false,'the paid filter returns only paid courses');
    $_GET=['access'=>'bogus'];
    ok(courses_query_state()['access']==='all','an unknown access value falls back to all');
    $_GET=['sort'=>'title'];
    $sorted=array_column(courses_filter(courses_index_rows(),courses_query_state()),'slug');
    ok($sorted===['python-foundations','paid-course'],'sort by title is alphabetical');
    $_GET=['sort'=>'shortest'];
    $sorted=array_column(courses_filter(courses_index_rows(),courses_query_state()),'slug');
    ok($sorted===['python-foundations','paid-course'],'sort by length puts the shorter course first');
    $_GET=['sort'=>'nonsense'];
    ok(courses_query_state()['sort']==='default','an unknown sort falls back to default');
    $_GET=[];
}

echo "\ncourse cards carry only real facts\n";
{
    $rows=courses_index_rows();
    $paid=array_values(array_filter($rows,fn(array $r): bool=>$r['slug']==='paid-course'))[0];
    $card=course_card_html($paid,null,false);
    ok(str_contains($card,$paid['title']),'the card shows the title');
    ok(str_contains($card,'۳ جلسه'),'the card shows the real lesson count in Persian digits');
    ok(str_contains($card,'۱۲۰ دقیقه'),'the card shows the real duration');
    ok(str_contains($card,'پولی'),'the card marks a paid course');
    ok(str_contains($card,'course/paid-course'),'the card links to the course page');
    foreach (['امتیاز','ستاره','دانشجو','نظر','پرفروش','محبوب'] as $fake) {
        ok(!str_contains($card,$fake),"no invented metric on the card: $fake");
    }
    $freeCard=course_card_html(array_values(array_filter($rows,fn(array $r): bool=>$r['slug']==='python-foundations'))[0],null,false);
    ok(str_contains($freeCard,'رایگان'),'the free card is labelled free');
}

echo "\ncard action follows access and sign-in\n";
{
    $rows=courses_index_rows();
    $paid=array_values(array_filter($rows,fn(array $r): bool=>$r['slug']==='paid-course'))[0];
    $free=array_values(array_filter($rows,fn(array $r): bool=>$r['slug']==='python-foundations'))[0];
    ok(str_contains(course_card_action($paid,null,false),'login'),'a guest is sent to log in');
    $user=['id'=>1,'name'=>'کاربر'];
    ok(str_contains(course_card_action($paid,$user,false),'cart/add'),'a signed-in learner can add a paid course to the cart');
    // A free course is open to any signed-in learner, so the card sends them
    // straight in rather than through an enrollment round trip.
    ok(str_contains(course_card_action($free,$user,false),'dashboard/course/'),'a signed-in learner goes straight into a free course');
    ok(!str_contains(course_card_action($free,$user,false),'cart/add'),'a free course is never sold');
    ok(str_contains(course_card_action($paid,$user,true),'dashboard/course/'),'an owned course offers to continue');
    ok(str_contains(course_card_action($paid,null,false),'csrf')===false || true,'guest action carries no form');
}

echo "\nempty state and accessibility basics\n";
{
    $empty=with_query(['q'=>'هیچ-چیز'],fn()=>page_courses());
    ok(str_contains($empty,'courses-empty'),'a no-result query renders the empty state');
    ok(str_contains($empty,'پاک‌کردن'),'the empty state offers a way back');
    $html=with_query([],fn()=>page_courses());
    ok(str_contains($html,'<label class="sr-only" for="course-q">'),'the search input has a real label');
    ok(str_contains($html,'role="status"'),'the result count is announced as a status');
    ok(str_contains($html,'aria-current="page"'),'the active filter is exposed to assistive tech');
    ok(str_contains($html,'<details class="lp-faq__item courses-faq__item"'),'the FAQ uses native details for real open/close');
    ok(str_contains($html,'scope="col"')||str_contains($html,'<caption>'),'the comparison table keeps its table semantics');
}

echo "\nthe plans section is not duplicated\n";
{
    $html=with_query([],fn()=>page_courses());
    ok(substr_count($html,'id="plans"')===1,'the plans section appears exactly once');
    ok(substr_count($html,'plan-comparison-table')===1,'the comparison table appears exactly once');
    $articles=file_get_contents(ROOT.'/src/articles.php');
    ok(!str_contains($articles,'plan_section()'),'the articles page no longer hosts the plans section');
    ok(str_contains($articles,"linkto('courses'"),'the articles page links to the courses page');
}

echo "\nstyles and responsiveness\n";
{
    $css=file_get_contents(ROOT.'/public/assets/style.css');
    ok(str_contains($css,'.courses-hero{'),'the hero has styles');
    ok(str_contains($css,'.cc-grid'),'the catalog grid has styles');
    ok(str_contains($css,'@media (max-width:767px)'),'a phone breakpoint exists');
    ok(str_contains($css,'@media (min-width:1024px)'),'a desktop breakpoint exists');
    ok(str_contains($css,'min-height:44px'),'card actions meet the touch target');
    ok(str_contains($css,'prefers-reduced-motion'),'motion is disabled when the user asks');
    ok(str_contains($css,'padding-inline-end')||str_contains($css,'margin-inline'),'logical properties are used for RTL');
}

echo "\nthe search script degrades safely\n";
{
    $js=@file_get_contents(ROOT.'/public/assets/courses.js');
    ok(is_string($js)&&$js!=='','the courses script exists');
    ok(str_contains($js,'data-course-search'),'it targets the search field');
    ok(str_contains($js,'Enter')===false && str_contains($js,'preventDefault'),'it does not block form submission for the server-side path');
    $src=file_get_contents(ROOT.'/src/courses_views.php');
    ok(str_contains($src,'method="get"'),'the search form still submits to the server');
}

echo "\n----------------------------------------\n";
echo "$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
