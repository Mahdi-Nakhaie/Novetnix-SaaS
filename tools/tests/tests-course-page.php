<?php
declare(strict_types=1);

/* TASK 05 acceptance checks for the reusable course product page.
 *
 * The point of these cases is reusability: the same template must render two
 * different courses from their own rows, and must drop a section rather than
 * invent its content when the data does not support it.
 */

define('ROOT', getenv('APP_ROOT') ?: '/var/www/noventix');
putenv('DB_DSN=sqlite:'.(getenv('COURSE_PAGE_DB') ?: '/tmp/nv-course-page/db.sqlite'));
require ROOT.'/src/app.php';
require_once ROOT.'/src/views.php';
require_once ROOT.'/src/courses_views.php';
require_once ROOT.'/src/course_page_views.php';

$pass=0; $fail=0;
function ok(bool $c,string $l): void { global $pass,$fail; if ($c) { $pass++; echo "  ok  $l\n"; } else { $fail++; echo "  FAIL $l\n"; } }
function render(callable $fn): string { ob_start(); $fn(); return (string)ob_get_clean(); }

db()->exec(file_get_contents(ROOT.'/database/schema.sqlite.sql'));

q("INSERT INTO courses(id,slug,title,description,status,estimated_duration_minutes) VALUES (10,'paid-course','دورهٔ پولی نمونه','توضیح این دوره درباره تحلیل داده است','published',120)");
q("INSERT INTO courses(id,slug,title,description,status) VALUES (11,'sparse-course','دورهٔ کم‌داده','دوره‌ای که مدت ثبت‌شده ندارد','published')");
q("INSERT INTO courses(id,slug,title,description,status) VALUES (12,'draft-course','پیش‌نویس','نباید دیده شود','draft')");
q("INSERT INTO lessons(course_id,title,content,position,status,duration_minutes,video_url) VALUES (10,?,?,1,'published',40,'abc12345')",['مقدمهٔ تحلیل داده','این جلسه مفهوم داده را توضیح می‌دهد.']);
q("INSERT INTO lessons(course_id,title,content,position,status,duration_minutes) VALUES (10,?,?,2,'published',80)",['نمودار و گزارش','در این جلسه نمودار و گزارش ساخته می‌شود.']);
q("INSERT INTO lessons(course_id,title,content,position,status) VALUES (11,?,?,1,'published')",['یک جلسه','متن درس بدون مدت.']);
q('INSERT INTO lesson_quizzes(lesson_id,pass_percent,questions_json) VALUES (1,70,\'{"questions":[]}\')');

q("INSERT INTO users(id,name,phone) VALUES (1,'کاربر آزمایشی','09990000001')");
$GLOBALS['path']='course/paid-course';
$GLOBALS['me']=null;

$paid=['id'=>10,'slug'=>'paid-course','title'=>'دورهٔ پولی نمونه','description'=>'توضیح این دوره درباره تحلیل داده است','estimated_duration_minutes'=>120];
$sparse=['id'=>11,'slug'=>'sparse-course','title'=>'دورهٔ کم‌داده','description'=>'دوره‌ای که مدت ثبت‌شده ندارد','estimated_duration_minutes'=>null];

echo "the route uses one template for every course\n";
{
    $src=file_get_contents(ROOT.'/src/router.php');
    ok(str_contains($src,'render_course_page($course,$me)'),'page_course hands the course to the shared template');
    ok(!str_contains($src,'page_free_course'),'the old single-course page is gone');
    ok(!str_contains(file_get_contents(ROOT.'/src/views.php'),'page_free_course'),'and its hardcoded content is removed');
}

echo "\nthe template renders one course from its own rows\n";
{
    $html=render(fn()=>render_course_page($paid,null));
    ok(str_contains($html,$paid['title']),'the title comes from the row');
    ok(str_contains($html,$paid['description']),'the description comes from the row');
    ok(str_contains($html,'۱۲۰ دقیقه'),'the duration comes from the row');
    ok(str_contains($html,'۲ جلسه'),'the lesson count is counted from lessons');
    ok(str_contains($html,'مقدمهٔ تحلیل داده')&&str_contains($html,'نمودار و گزارش'),'every published lesson appears in the curriculum');
    ok(substr_count($html,'course-curriculum__item')===2,'exactly two curriculum rows render');
    ok(str_contains($html,'۴۰ دقیقه')&&str_contains($html,'۸۰ دقیقه'),'each lesson shows its own duration');
    ok(str_contains($html,'course-preview__frame'),'a lesson with a video yields the preview block');
    ok(str_contains($html,'aparat.com'),'the preview points at the Aparat embed');
    ok(substr_count($html,'<h1')===1,'the page has exactly one h1');
}

echo "\nthe same template serves a second, different course\n";
{
    $html=render(fn()=>render_course_page($sparse,null));
    ok(str_contains($html,$sparse['title']),'the second course shows its own title');
    ok(!str_contains($html,'id="course-title">'.$paid['title']),'the first course is not the current page title');
    ok(str_contains($html,'مدت ثبت نشده'),'a course without a duration says so instead of guessing');
    ok(!str_contains($html,'course-preview__frame'),'no preview block when no lesson carries a video');
    ok(substr_count($html,'course-curriculum__item')===1,'the second course renders its own single lesson');
}

echo "\nteaching content is never invented\n";
{
    $html=render(fn()=>render_course_page($paid,null));
    foreach (['مدرس','استاد','سرگروه','امتیاز','ستاره','دانشجو','نظرات','پرفروش'] as $fake) {
        ok(!str_contains($html,$fake),"no invented fact on the page: $fake");
    }
    $src=file_get_contents(ROOT.'/src/course_page_views.php');
    ok(!str_contains($src,'OpenCV') && !str_contains($src,'Haar'),'the template carries no per-course project list');
}

echo "\nthe call to action matches the viewer\n";
{
    $guest=render(fn()=>render_course_page($paid,null));
    ok(str_contains($guest,'login'),'a guest is sent to log in');

    $GLOBALS['me']=['id'=>1,'name'=>'کاربر'];
    $signedIn=course_page_data($paid,['id'=>1,'name'=>'کاربر']);
    ok($signedIn['owned']===false,'a signed-in learner without a purchase does not own a paid course');
    ok($signedIn['price']>0,'a paid course carries a positive price from the backend');

    q('INSERT INTO course_purchases(user_id,course_slug) VALUES (?,?)',[1,'paid-course']);
    $owned=course_page_data($paid,['id'=>1,'name'=>'کاربر']);
    ok($owned['owned']===true,'a purchase unlocks the course');
    ok($owned['purchased']===true,'the purchase row is reported');
    $ownedHtml=render(fn()=>render_course_page($paid,['id'=>1,'name'=>'کاربر']));
    ok(str_contains($ownedHtml,'dashboard/course/paid-course'),'an owned course offers the learning workspace');
    q('DELETE FROM course_purchases WHERE user_id=?',[1]);

    // A Pro subscription must never be read as a course purchase.
    q("INSERT INTO subscriptions(user_id,plan,status,starts_at,expires_at) VALUES (?,?,'active',?,?)",[1,'pro',gmdate('Y-m-d H:i:s',time()-60),gmdate('Y-m-d H:i:s',time()+86400)]);
    $proOnly=course_page_data($paid,['id'=>1,'name'=>'کاربر']);
    ok($proOnly['owned']===false,'an active pro subscription does not grant the paid course');
    $proHtml=render(fn()=>render_course_page($paid,['id'=>1,'name'=>'کاربر']));
    ok(str_contains($proHtml,'افزودن به سبد خرید'),'a pro subscriber is still asked to buy the course');
    q('DELETE FROM subscriptions WHERE user_id=?',[1]);
    $GLOBALS['me']=null;
}

echo "\na free course needs no purchase\n";
{
    $free=['id'=>13,'slug'=>'python-foundations','title'=>'دورهٔ رایگان','description'=>'توضیح','estimated_duration_minutes'=>30];
    q("INSERT INTO courses(id,slug,title,description,status,estimated_duration_minutes) VALUES (13,'python-foundations','دورهٔ رایگان','توضیح','published',30)");
    $d=course_page_data($free,null);
    ok($d['free']===true,'the free tier is read from COURSE_TIERS');
    ok($d['price']===0,'a free course costs nothing');
    $html=render(fn()=>render_course_page($free,null));
    ok(str_contains($html,'رایگان'),'the free course is presented as free');
    ok(!str_contains($html,'افزودن به سبد'),'a free course is never put in a cart');
}

echo "\nrelated courses appear only when another course exists\n";
{
    $related=course_page_related('paid-course');
    ok(count($related)>=1,'another published course is found');
    ok(array_filter($related,fn(array $r): bool=>$r['slug']==='paid-course')===[],'the course itself is excluded');
    ok(array_filter($related,fn(array $r): bool=>$r['slug']==='draft-course')===[],'a draft course is never suggested');
    $only=course_page_related('sparse-course');
    ok(!array_filter($only,fn(array $r): bool=>$r['slug']==='sparse-course'),'a lone course has no self-link');
}

echo "\nthe curriculum is an accordion that respects access\n";
{
    $guest=render(fn()=>render_course_page($paid,null));
    ok(substr_count($guest,'<details class="course-lesson"')===2,'every lesson is an expandable row');
    ok(str_contains($guest,'course-badge--lock'),'a visitor without the course sees the locked state');
    ok(!str_contains($guest,'این جلسه مفهوم داده را توضیح می‌دهد'),'lesson text is not sent to a visitor without access');
    ok(str_contains($guest,'course-badge--preview'),'the lesson whose video is public is marked as a preview');

    q('INSERT INTO course_purchases(user_id,course_slug) VALUES (?,?)',[1,'paid-course']);
    $owned=render(fn()=>render_course_page($paid,['id'=>1,'name'=>'کاربر']));
    ok(!str_contains($owned,'course-badge--lock'),'a buyer sees no lock badges');
    ok(str_contains($owned,'این جلسه مفهوم داده را توضیح می‌دهد'),'a buyer sees the lesson text');
    ok(str_contains($owned,'course-lesson__link'),'a buyer gets a link into each lesson');
    q('DELETE FROM course_purchases WHERE user_id=?',[1]);
}

echo "\ncourse files are listed only for a viewer who holds the course\n";
{
    q("INSERT INTO courses(id,slug,title,description,status) VALUES (14,'ai-foundations','دورهٔ همراه فایل','توضیح','published')");
    foreach ([1,2,3] as $position) q("INSERT INTO lessons(course_id,title,content,position,status,duration_minutes) VALUES (14,?,?,?,'published',10)",['جلسه '.$position,'متن جلسه '.$position,$position]);
    $withFiles=['id'=>14,'slug'=>'ai-foundations','title'=>'دورهٔ همراه فایل','description'=>'توضیح','estimated_duration_minutes'=>null];

    $guest=render(fn()=>render_course_page($withFiles,null));
    ok(!str_contains($guest,'course-resources'),'a visitor without the course gets no file list');
    ok(!str_contains($guest,'haarcascade_frontalface_default.xml'),'a locked course file is not linked');

    q('INSERT INTO course_purchases(user_id,course_slug) VALUES (?,?)',[1,'ai-foundations']);
    $owned=render(fn()=>render_course_page($withFiles,['id'=>1,'name'=>'کاربر']));
    ok(str_contains($owned,'course-resources'),'the buyer sees the files section');
    ok(str_contains($owned,'haarcascade_frontalface_default.xml'),'the real file is linked for the buyer');
    ok(str_contains($owned,'session3_b69258c4.ipynb'),'and so is the second file of that lesson');
    q('DELETE FROM course_purchases WHERE user_id=?',[1]);
}

echo "\nwrong slugs fall through to a 404, not a blank page\n";
{
    $src=file_get_contents(ROOT.'/src/router.php');
    ok(str_contains($src,"if (!\$course) { page_not_found(); return; }"),'an unknown slug calls page_not_found');
}

echo "\nSEO hooks stay in place\n";
{
    $seo=file_get_contents(ROOT.'/src/seo.php');
    ok(str_contains($seo,"course/[a-z0-9-]+"),'course pages are public paths');
    ok(str_contains($seo,'canonical'),'a canonical link is emitted');
}

echo "\nresponsive and accessible structure\n";
{
    $css=file_get_contents(ROOT.'/public/assets/landing.css');
    ok(str_contains($css,'.course-curriculum__item'),'the curriculum has styles');
    ok(str_contains($css,'.course-lesson > summary'),'the accordion rows have styles');
    ok(str_contains($css,'summary:focus-visible'),'the accordion row has a visible focus state');
    ok(str_contains($css,'aspect-ratio: 16 / 9'),'the preview keeps a stable 16:9 box');
    ok(str_contains($css,'@media (max-width: 767px)'),'a phone breakpoint exists');
    ok(str_contains($css,'padding-inline-start'),'logical properties are used for RTL');
    $html=render(fn()=>render_course_page($paid,null));
    ok(str_contains($html,'aria-label="مسیر صفحه"'),'the breadcrumb is labelled');
    ok(str_contains($html,'<ol class="course-curriculum">'),'the curriculum is an ordered list');
    ok(str_contains($html,'title="پیش‌نمایش'),'the preview iframe has a title');
}

echo "\n----------------------------------------\n";
echo "$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
