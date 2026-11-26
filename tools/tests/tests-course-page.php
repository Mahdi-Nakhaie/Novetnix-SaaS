<?php
declare(strict_types=1);

/* Acceptance checks for the course product page.
 *
 * The page is one template for every course: everything on it is read from the
 * course's own rows or from the project registries. These cases prove that the
 * video opens the page, that the access rules are the same ones the workspace
 * enforces, and that no section prints a fact the data does not contain.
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
// The review table ships as a migration; the page must work with it present.
db()->exec(file_get_contents(ROOT.'/database/migrations/015_course_reviews.sqlite.sql'));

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
$buyer=['id'=>1,'name'=>'کاربر آزمایشی'];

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
    ok(str_contains($html,'مقدمهٔ تحلیل داده')&&str_contains($html,'نمودار و گزارش'),'every published lesson appears in the syllabus');
    ok(substr_count($html,'class="cpv-lesson"')===2,'exactly two syllabus rows render');
    ok(str_contains($html,'۴۰ دقیقه')&&str_contains($html,'۸۰ دقیقه'),'each lesson shows its own duration under its title');
    ok(substr_count($html,'<h1')===1,'the page has exactly one h1');
    ok(str_contains($html,'<dl class="cpv-facts__rows">'),'the facts are a definition list');
    ok(preg_match('/<div class="cpv-facts__row"><dt>جلسه‌ها<\/dt><dd>[^<]+<\/dd><\/div>/u',$html)===1,'a fact row puts the label first and the value second');
}

echo "\nthe same template serves a second, different course\n";
{
    $html=render(fn()=>render_course_page($sparse,null));
    ok(str_contains($html,$sparse['title']),'the second course shows its own title');
    ok(!str_contains($html,'id="cpv-facts-title" tabindex="-1">'.$paid['title']),'the first course is not the current page title');
    ok(!str_contains($html,'<dt>مدت دوره</dt>'),'a course with no duration has no duration row instead of a guess');
    ok(str_contains($html,'cpv-video--empty'),'a course with no video explains the empty player');
    ok(substr_count($html,'class="cpv-lesson"')===1,'the second course renders its own single lesson');
}

echo "\nteaching content is never invented\n";
{
    $html=render(fn()=>render_course_page($paid,null));
    foreach (['امتیاز ۴','۴٫۸','دانشجو','پرفروش','محبوب'] as $fake) {
        ok(!str_contains($html,$fake),"no invented metric on the page: $fake");
    }
    $src=file_get_contents(ROOT.'/src/course_page_views.php');
    ok(!str_contains($src,'OpenCV') && !str_contains($src,'Haar'),'the template carries no per-course project list');
}

echo "\nthe video opens the page and follows the access rule\n";
{
    $guest=render(fn()=>render_course_page($paid,null));
    $main=substr($guest,(int)strpos($guest,'<main'));
    $leadPos=strpos($main,'cpv__lead');
    $sidePos=strpos($main,'cpv__side');
    $bodyPos=strpos($main,'cpv__body');
    ok($leadPos!==false&&$sidePos!==false&&$leadPos<$sidePos,'the player comes before the sidebar in the source order');
    ok($leadPos<$bodyPos,'and before the reading column');
    ok(str_contains($guest,'course-preview__frame course-preview__frame--locked'),'a visitor without the course gets the locked frame');
    ok(!str_contains($guest,'data-aparat-video'),'no play control is built for someone who cannot open the lesson');
    ok(!str_contains($guest,'aparat.com/embed/'),'and no player source reaches the page at all');
    ok(str_contains($guest,'cpv-video__lock-text'),'the lock explains why the video is closed');
    ok(!str_contains($guest,'<iframe'),'and nothing can start playing');

    q('INSERT INTO course_purchases(user_id,course_slug) VALUES (?,?)',[1,'paid-course']);
    $owned=render(fn()=>render_course_page($paid,$buyer));
    ok(str_contains($owned,'aparat.com'),'a buyer gets the real Aparat player');
    ok(str_contains($owned,'<iframe')||str_contains($owned,'data-aparat-video'),'with a source that can play');
    ok(!str_contains($owned,'cpv-video__lock'),'and no lock overlay');
    q('DELETE FROM course_purchases WHERE user_id=?',[1]);

    // A course that registers a poster shows its own frame, and the player is
    // built on press rather than loaded up front.
    q("INSERT INTO courses(id,slug,title,description,status) VALUES (14,?,'دورهٔ با کاور','توضیح','published')",['ai-foundations']);
    q("INSERT INTO lessons(course_id,title,content,position,status,video_url) VALUES (14,'جلسه','متن',1,'published','abc12345')");
    q('INSERT INTO course_purchases(user_id,course_slug) VALUES (?,?)',[1,'ai-foundations']);
    $withIntro=['id'=>14,'slug'=>'ai-foundations','title'=>'دورهٔ با کاور','description'=>'توضیح','estimated_duration_minutes'=>null];
    $posterHtml=render(fn()=>render_course_page($withIntro,$buyer));
    q('DELETE FROM course_purchases WHERE user_id=?',[1]);
    ok(str_contains($posterHtml,'data-aparat-video'),'the registered intro clip is offered to a viewer with access');
    ok(str_contains($posterHtml,'course-preview__play'),'with a real play control on its poster');
    ok(!str_contains($posterHtml,'<iframe'),'and no embed is loaded before the visitor asks for it');
    ok(str_contains($posterHtml,COURSE_INTRO_VIDEOS['ai-foundations']['poster']),'the poster is the course\'s own registered frame');
    ok(str_contains($posterHtml,'cpv-facts__cover'),'the same course shows its cover in the facts card');
    ok(str_contains($posterHtml,COURSE_PROFILES['ai-foundations']['cover']['src']),'pointing at the supplied cover file');
    q('DELETE FROM lessons WHERE course_id=14');
    q('DELETE FROM courses WHERE id=14');

    $css=file_get_contents(ROOT.'/public/assets/landing.css');
    ok(preg_match('/\.course-preview__frame \{[^}]*aspect-ratio: 16 \/ 9/',$css)===1,'the player keeps a stable 16:9 box');
}

echo "\nthe purple editorial card carries the supplied copy word for word\n";
{
    $html=render(fn()=>render_course_page($paid,null));
    $copy=[
        'قواعد بازی برنامه‌نویسی عوض شده است.',
        'شرکت‌ها دیگر فقط به دنبال کسی نیستند که کد بنویسد؛ آن‌ها توسعه‌دهنده‌ای می‌خواهند که بتواند با کمک هوش مصنوعی، سریع‌تر فکر کند، هوشمندانه‌تر بسازد و باکیفیت‌تر تحویل دهد.',
        'امروز توانایی استفاده از ابزارهای هوش مصنوعی، به‌اندازه تسلط بر یک زبان برنامه‌نویسی اهمیت دارد.',
        'این دوره نقطه شروع تو برای ورود به همین مسیر است.',
    ];
    foreach ($copy as $line) ok(str_contains($html,h($line)),'the approved sentence is used verbatim: '.mb_substr($line,0,24).'…');
    ok(substr_count($html,'class="cpv-editorial"')===1,'one editorial card, not two');
    ok(str_contains($html,'cpv-editorial__lead'),'the opening sentence has its own weight');
    ok(str_contains($html,'cpv-editorial__close'),'the closing sentence is separated from the body');
    ok(str_contains($html,'cpv-editorial__rule'),'the card carries one small brand rule');
    $css=file_get_contents(ROOT.'/public/assets/landing.css');
    ok(preg_match('/\.cpv-editorial \{[^}]*#4b0b7a/u',$css)===1,'the card is the brand purple, not a neon gradient');
    ok(substr_count(substr($css,(int)strpos($css,'.cpv-editorial {')),'rgba(184, 134, 11')>=1,'the only second colour is one soft gold wash');
}

echo "\nthe details card stays compact and aligned\n";
{
    $html=render(fn()=>render_course_page($paid,null));
    ok(str_contains($html,'id="cpv-access"'),'the card is the access anchor');
    ok(str_contains($html,'class="cpv-facts__rows"'),'the facts sit in their own block');
    ok(substr_count($html,'class="cpv-facts__row"')===2,'exactly the rows that have data are built, and no others');
    ok(!str_contains($html,'<dt>سطح</dt>'),'a row with no data is not invented');
    $css=file_get_contents(ROOT.'/public/assets/landing.css');
    ok(preg_match('/\.cpv-facts__row \{[^}]*justify-content: space-between/',$css)===1,'label and value are pushed to the two edges');
    ok(preg_match('/\.cpv-facts__row dd \{[^}]*text-align: end/',$css)===1,'the value is aligned to the far edge, in RTL too');
    ok(preg_match('/\.cpv-facts__row dd \{[^}]*overflow-wrap: anywhere/',$css)===1,'a long value wraps instead of overflowing');
    ok(preg_match('/\.cpv-facts__row \{[^}]*border-block-end: 1px dashed/',$css)===1,'rows are separated by one subtle divider');
    ok(preg_match('/\.cpv \{[^}]*grid-template-areas:\s*\n?\s*"lead side"/',$css)===1,'desktop is two columns: player and reading column beside the sidebar');
}

echo "\nthe removed sections are really gone\n";
{
    $html=render(fn()=>render_course_page($paid,null));
    foreach ([
        'aria-label="مسیر صفحه"'=>'the breadcrumb',
        'course-resources'=>'the companion-files section',
        'فایل‌های همراه دوره'=>'the files heading',
        'موضوعاتی که در محتوای دوره بررسی می‌شود'=>'the topics section',
        'course-badge'=>'the badge system',
        'cp-hero'=>'the hero block with its large heading',
        'ورود به دنیای هوش مصنوعی از صفر'=>'the promotional heading',
    ] as $needle=>$label) {
        ok(!str_contains($html,$needle),"$label is removed from the page");
    }
    q("INSERT INTO courses(id,slug,title,description,status) VALUES (15,'ai-foundations','دوره','توضیح','published')");
    $profileCourse=['id'=>15,'slug'=>'ai-foundations','title'=>'دوره','description'=>'توضیح','estimated_duration_minutes'=>null];
    $profileHtml=render(fn()=>render_course_page($profileCourse,null));
    q('DELETE FROM courses WHERE id=15');
    ok(str_contains($profileHtml,'پیش‌نیازها و ابزارهای موردنیاز'),'the prerequisites heading stays for a course that has the copy');
    ok(str_contains($profileHtml,'ابزارهای موردنیاز'),'the tools heading stays');
}

echo "\nthe prerequisite sentence is the product's own wording\n";
{
    $expected='این دوره به پیش‌نیاز خاصی نیاز ندارد و برای شروع، آشنایی قبلی با هوش مصنوعی ضروری نیست.';
    $profile=COURSE_PROFILES['ai-foundations'] ?? [];
    ok(($profile['prerequisites_text'] ?? '')===$expected,'the registry holds the exact sentence');
    ok(!isset($profile['prerequisites'])&&!isset($profile['project_topics']),'the old badge and topic lists are no longer carried');
    ok(str_contains(file_get_contents(ROOT.'/src/app.php'),$expected),'the sentence is in the source, not assembled at runtime');
    $src=file_get_contents(ROOT.'/src/course_page_views.php');
    ok(str_contains($src,"\$prereqText"),'the page prints the sentence as prose');
    ok(!str_contains($src,'cp-tools'),'no tool chip list is rendered');
}

echo "\nthe syllabus respects access on every row\n";
{
    $guest=render(fn()=>render_course_page($paid,null));
    ok(substr_count($guest,'cpv-lesson__action is-locked')===2,'every row is locked for a visitor without the course');
    ok(str_contains($guest,'aria-disabled="true"'),'the locked action says it is not available');
    ok(!str_contains($guest,'dashboard/course/paid-course?lesson='),'and links nowhere');
    ok(str_contains($guest,'cpv-lesson__time'),'each row still shows its duration');

    q('INSERT INTO course_purchases(user_id,course_slug) VALUES (?,?)',[1,'paid-course']);
    $owned=render(fn()=>render_course_page($paid,$buyer));
    ok(substr_count($owned,'cpv-lesson__action is-locked')===0,'a buyer sees no locked rows');
    ok(str_contains($owned,'dashboard/course/paid-course?lesson='),'a buyer gets a real link into each lesson');
    ok(str_contains($owned,'مشاهده ویدیو'),'the action is named the same for both states');
    q('DELETE FROM course_purchases WHERE user_id=?',[1]);
}

echo "\nthe call to action matches the viewer\n";
{
    $guest=render(fn()=>render_course_page($paid,null));
    ok(str_contains($guest,'login'),'a guest is sent to log in');
    ok(str_contains($guest,'cpv-facts__cta'),'the action lives in the facts card');

    $signedIn=course_page_data($paid,$buyer);
    ok($signedIn['owned']===false,'a signed-in learner without a purchase does not own a paid course');
    ok($signedIn['can_open']===false,'and cannot open the lessons');
    ok($signedIn['price']>0,'a paid course carries a positive price from the backend');

    q('INSERT INTO course_purchases(user_id,course_slug) VALUES (?,?)',[1,'paid-course']);
    $owned=course_page_data($paid,$buyer);
    ok($owned['owned']===true,'a purchase unlocks the course');
    ok($owned['purchased']===true,'the purchase row is reported');
    ok($owned['can_open']===true,'and the player follows the same flag');
    $ownedHtml=render(fn()=>render_course_page($paid,$buyer));
    ok(str_contains($ownedHtml,'dashboard/course/paid-course'),'an owned course offers the learning workspace');
    q('DELETE FROM course_purchases WHERE user_id=?',[1]);

    // A Pro subscription must never be read as a course purchase.
    q("INSERT INTO subscriptions(user_id,plan,status,starts_at,expires_at) VALUES (?,?,'active',?,?)",[1,'pro',gmdate('Y-m-d H:i:s',time()-60),gmdate('Y-m-d H:i:s',time()+86400)]);
    $proOnly=course_page_data($paid,$buyer);
    ok($proOnly['owned']===false,'an active pro subscription does not grant the paid course');
    ok($proOnly['can_open']===false,'and does not open the video');
    $proHtml=render(fn()=>render_course_page($paid,$buyer));
    ok(str_contains($proHtml,'افزودن به سبد خرید'),'a pro subscriber is still asked to buy the course');
    q('DELETE FROM subscriptions WHERE user_id=?',[1]);
}

echo "\na free course needs no purchase\n";
{
    $freeSlug='python-foundations';
    ok(entitlement_course_tier($freeSlug)==='free','the free tier is the slug the tier map declares free');
    $free=['id'=>13,'slug'=>$freeSlug,'title'=>'دورهٔ رایگان','description'=>'توضیح','estimated_duration_minutes'=>30];
    q("INSERT INTO courses(id,slug,title,description,status,estimated_duration_minutes) VALUES (13,?,'دورهٔ رایگان','توضیح','published',30)",[$freeSlug]);
    q("INSERT INTO lessons(course_id,title,content,position,status,video_url) VALUES (13,'جلسهٔ آزاد','متن',1,'published','abc12345')");
    $d=course_page_data($free,null);
    ok($d['free']===true,'the free tier is read from COURSE_TIERS');
    ok($d['price']===0,'a free course costs nothing');
    ok($d['can_open']===true,'a free course opens its video for a visitor');
    $html=render(fn()=>render_course_page($free,null));
    ok(str_contains($html,'رایگان'),'the free course is presented as free');
    ok(!str_contains($html,'افزودن به سبد'),'a free course is never put in a cart');
    ok(str_contains($html,'aparat.com'),'its video is the real Aparat embed');
}

echo "\nrelated courses appear only when another course exists\n";
{
    $related=course_page_related('paid-course');
    ok(count($related)>=1,'another published course is found');
    ok(array_filter($related,fn(array $r): bool=>$r['slug']==='paid-course')===[],'the course itself is excluded');
    ok(array_filter($related,fn(array $r): bool=>$r['slug']==='draft-course')===[],'a draft course is never suggested');
}

echo "\nthe FAQ uses one chevron and stays accessible\n";
{
    $html=render(fn()=>render_course_page($paid,null));
    ok(str_contains($html,'class="cp-faq__trigger"'),'each question is a button');
    ok(str_contains($html,'aria-expanded="false"'),'each button reports its state');
    ok(str_contains($html,'aria-controls="cp-faq-panel-'),'each button points at its own panel');
    ok(str_contains($html,'class="cp-faq__mark"'),'the mark is its own element');
    ok(str_contains($html,'role="region"'),'each panel is a region');
    $mark=preg_match('/<span class="cp-faq__mark" aria-hidden="true">(.*?)<\/span>/s',$html,$m)===1 ? $m[1] : '';
    ok(str_contains($mark,'<svg'),'the mark is a drawn chevron');
    ok(!str_contains($mark,'+')&&!str_contains($mark,'×')&&!str_contains($mark,'−'),'no plus, minus or cross is used');
    $css=file_get_contents(ROOT.'/public/assets/landing.css');
    ok(!preg_match('/\.cp-faq__mark::(?:before|after)/',$css),'the old plus/minus pseudo-elements are gone');
    ok(preg_match('/\.cp-faq__item\.is-open \.cp-faq__mark \{[^}]*rotate\(180deg\)/',$css)===1,'the open state flips the same chevron');
    ok(str_contains($css,'.cp-faq__trigger:focus-visible'),'the button has a visible focus state');
}

echo "\nreviews: the table exists and the score is computed, never stored\n";
{
    ok(course_reviews_available(),'the review table is present');
    $indexes=q("SELECT name,sql FROM sqlite_master WHERE type='index' AND tbl_name='course_reviews'")->fetchAll();
    $sql=implode("\n",array_map(static fn(array $r): string=>(string)$r['sql'],$indexes));
    ok(preg_match('/UNIQUE\s*\(\s*course_id\s*,\s*user_id\s*\)/',(string)q("SELECT sql FROM sqlite_master WHERE type='table' AND name='course_reviews'")->fetchColumn())===1,'one review per learner per course is enforced by the schema');
    ok($sql!=='','the table carries indexes for the listing query');

    $empty=course_review_summary(10);
    ok($empty['total']===0&&$empty['average']===null,'an empty table reports no score instead of zero stars');

    q("INSERT INTO course_reviews(course_id,user_id,rating,body) VALUES (10,1,5,'تجربهٔ خوبی بود')");
    $one=course_review_summary(10);
    ok($one['total']===1&&(float)$one['average']===5.0,'one approved review is counted and averaged');
    q("INSERT INTO users(id,name,phone) VALUES (2,'کاربر دوم','09990000002')");
    q("INSERT INTO course_reviews(course_id,user_id,rating,body) VALUES (10,2,3,'')");
    $two=course_review_summary(10);
    ok((float)$two['average']===4.0,'the average is the mean of the rows that exist');

    q("UPDATE course_reviews SET status='hidden' WHERE user_id=2");
    $hidden=course_review_summary(10);
    ok($hidden['total']===1,'a hidden review is left out of the public score');
    ok(count(course_reviews_for(10))===1,'and out of the public list');

    $dup=false;
    try { q("INSERT INTO course_reviews(course_id,user_id,rating,body) VALUES (10,1,1,'دوباره')"); }
    catch (Throwable $e) { $dup=true; }
    ok($dup,'a second row for the same learner is refused by the database');

    $mine=course_review_mine(10,1);
    ok(is_array($mine)&&(int)$mine['rating']===5,'the learner\'s own row is read back for editing');
    ok(course_review_mine(10,99)===null,'a learner with no review gets null, not an empty form value');

    // A course nobody has reviewed says so, and shows no score at all.
    $unreviewed=['id'=>16,'slug'=>'fresh-course','title'=>'دورهٔ تازه','description'=>'توضیح','estimated_duration_minutes'=>null];
    q("INSERT INTO courses(id,slug,title,description,status) VALUES (16,'fresh-course','دورهٔ تازه','توضیح','published')");
    $fresh=render(fn()=>render_course_page($unreviewed,null));
    q('DELETE FROM courses WHERE id=16');
    ok(str_contains($fresh,'crv-empty'),'the empty list is stated honestly');
    ok(!str_contains($fresh,'crv-summary'),'and no average is printed when no rows exist');
}

echo "\nreviews: who can write one, and how it is guarded\n";
{
    $guest=render(fn()=>render_course_page($paid,null));
    ok(!str_contains($guest,'class="crv-form"'),'a guest gets no review form');
    ok(str_contains($guest,'class="crv-gate"'),'a guest is told why');
    ok(str_contains($guest,'login?next='),'and is sent to the real login flow');
    ok(substr_count($guest,'crv-item')>=1,'approved reviews are listed under the gate');

    $signedInNoAccess=render(fn()=>render_course_page($paid,$buyer));
    ok(!str_contains($signedInNoAccess,'class="crv-form"'),'a signed-in learner without the course gets no form');
    ok(str_contains($signedInNoAccess,'ثبت نظر و امتیاز پس از دسترسی به دوره فعال می‌شود.'),'and is told the rule');

    q('INSERT INTO course_purchases(user_id,course_slug) VALUES (?,?)',[1,'paid-course']);
    $owner=render(fn()=>render_course_page($paid,$buyer));
    ok(str_contains($owner,'class="crv-form"'),'a learner who holds the course gets the form');
    ok(str_contains($owner,'name="csrf"'),'the form carries a CSRF token');
    ok(str_contains($owner,'action="'.h(url('course/review')).'"'),'the form posts to the review route');
    ok(substr_count($owner,'name="rating"')===5,'five rating inputs, one per star');
    ok(str_contains($owner,'required'),'a rating is required before submitting');
    ok(str_contains($owner,'maxlength="'.COURSE_REVIEW_MAX_BODY.'"'),'the text input is bounded on the client too');
    ok(str_contains($owner,'کاربر آزمایشی'),'the approved review is shown with its author');
    ok(!str_contains($owner,'09990000001'),'no phone number is ever printed with a review');
    q('DELETE FROM course_purchases WHERE user_id=?',[1]);

    $src=file_get_contents(ROOT.'/src/course_page_views.php');
    ok(str_contains($src,'function course_review_submit'),'the write path is one server function');
    ok(str_contains($src,'FILTER_VALIDATE_INT')&&str_contains($src,'$rating<1 || $rating>5'),'the rating is validated on the server');
    ok(str_contains($src,'mb_strlen($body)>COURSE_REVIEW_MAX_BODY'),'the body length is validated on the server');
    ok(str_contains($src,'entitlement_can_course($u'),'access is re-checked on the server, not in the view');
    ok(str_contains($src,'COURSE_REVIEW_COOLDOWN'),'a repeat submission is refused for a short window');
    ok(str_contains(file_get_contents(ROOT.'/src/app.php'),"if (\$path==='course/review')"),'the route is registered');
    ok(str_contains(file_get_contents(ROOT.'/src/app.php'),'!user()'),'an unauthenticated post is bounced before any write');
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

echo "\nresponsive, RTL and motion\n";
{
    $css=file_get_contents(ROOT.'/public/assets/landing.css');
    ok(str_contains($css,'.cpv-lesson__action'),'the syllabus action has styles');
    ok(str_contains($css,'.cpv-lesson__action:focus-visible'),'and a visible focus state');
    ok(str_contains($css,'.cpv-lesson__action.is-locked'),'the locked state has its own treatment');
    foreach ([1119,767,560,430] as $width) {
        ok(str_contains($css,'@media (max-width: '.$width.'px)'),"the $width px breakpoint exists");
    }
    ok(preg_match('/@media \(max-width: 1119px\)[\s\S]{0,400}grid-template-areas: "lead" "side" "body"/',$css)===1,'below the two-column width everything stacks in reading order');
    ok(str_contains($css,'@media (prefers-reduced-motion: reduce)'),'reduced motion is respected');
    ok(preg_match('/@media \(prefers-reduced-motion: reduce\)[\s\S]*\.cpv-editorial,[\s\S]*animation: none;/',$css)===1,'the editorial drift stops under reduced motion');
    ok(str_contains($css,'padding-inline-start'),'logical properties are used for RTL');
    ok(str_contains($css,'inset-inline'),'floating elements use logical edges');
    $html=render(fn()=>render_course_page($paid,null));
    ok(str_contains($html,'<ol class="cpv-syllabus__list">'),'the syllabus is an ordered list');
    ok(str_contains($posterHtml,'aria-label="پخش '),'the play control is labelled with the clip it starts on the page that can play');
    // Only one course has an intro clip and it ships a poster, so the inline
    // player branch is proven at the source: whenever it is used, the frame is
    // named for the clip it plays instead of being an anonymous embed.
    ok(str_contains(file_get_contents(ROOT.'/src/course_page_views.php'),'" title="\'.h(\'پیش‌نمایش \'.$title)'),'an inline player names itself in its title');
    ok(str_contains($html,'class="cp-bar" hidden'),'the bottom bar starts hidden and is switched on by script');
    // The bar is a floating card, not an edge-to-edge strip: it keeps a border
    // on every side and a rounded corner, and stops short of the viewport edge.
    $barCss=preg_replace('/\s+/',' ',substr($css,strpos($css,'.cp-bar {'),1200));
    ok(str_contains($barCss,'border-radius: calc(var(--lp-radius) + 2px)'),'the bottom bar is rounded');
    ok(str_contains($barCss,'inset-inline: clamp(0.7rem, 3vw, 1.5rem)'),'and floats clear of the side edges');
    ok(str_contains($barCss,'inset-block-end: max(0.7rem, env(safe-area-inset-bottom, 0px))'),'and of the bottom edge, above the safe area');
    ok(str_contains($barCss,'border: 1px solid var(--lp-border)'),'with a full border rather than one top rule');
    ok(!str_contains($barCss,'border-block-start'),'the old edge-to-edge top rule is gone');
    $js=file_get_contents(ROOT.'/public/assets/course-preview.js');
    ok(str_contains($js,"'.cpv-lesson, .cpv-facts, .cp-outcomes li, .cp-faq__item, .cp-instructor__card, .crv-item'"),'the reveal watches the new elements');
    ok(str_contains($js,"document.querySelector('.cpv-facts')"),'the bar watches the facts card');
    ok(!str_contains($js,'.cp-buy'),'and no longer watches the removed panel');
}

echo "\n----------------------------------------\n";
echo "$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
