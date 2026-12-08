<?php
declare(strict_types=1);

/* Acceptance checks for the rebuilt Courses discovery page.
 *
 * Every case renders the real page functions against a throwaway database and
 * inspects the markup. The point is to prove two things at once: that the new
 * sections exist, and that none of them prints a fact the database does not
 * contain.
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

// One paid and one free course, each with real lessons, so filtering and
// sorting can be proven against more than a single row.
q("INSERT INTO courses(id,slug,title,description,status,estimated_duration_minutes,created_at) VALUES (10,'paid-course','دورهٔ پولی نمونه','توضیح دورهٔ پولی. این جمله دوم نباید در کارت بیاید.','published',120,'2026-11-01 10:00:00')");
q("INSERT INTO courses(id,slug,title,description,status,estimated_duration_minutes,created_at) VALUES (11,'python-foundations','دورهٔ رایگان نمونه','توضیح دورهٔ رایگان.','published',45,'2026-11-20 10:00:00')");
q("INSERT INTO courses(id,slug,title,description,status) VALUES (12,'draft-course','دورهٔ پیش‌نویس','نباید دیده شود','draft')");
for ($i=1;$i<=3;$i++) q("INSERT INTO lessons(course_id,title,content,position,status) VALUES (10,?,?,?,'published')",['جلسه '.$i,'متن',$i]);
q("INSERT INTO lessons(course_id,title,content,position,status) VALUES (11,'جلسهٔ رایگان','متن',1,'published')");
// Real engagement for the two engagement-driven sort orders.
q("INSERT INTO users(id,phone) VALUES (90,'09000000001')");
q("INSERT INTO enrollments(user_id,course_slug) VALUES (90,'paid-course')");
q("INSERT INTO course_purchases(user_id,course_slug) VALUES (90,'paid-course')");

$GLOBALS['me']=null;
$GLOBALS['path']='courses';

echo "the route renders the page itself\n";
{
    $src=file_get_contents(ROOT.'/src/router.php');
    ok(str_contains($src,"if (\$path==='courses') {") && str_contains($src,'page_courses(); return;'),'the route calls page_courses() instead of redirecting');
    ok(str_contains($src,"if (\$path==='courses/all') { page_courses_catalog(); return; }"),'the full catalogue is a separate route');
    $html=with_query([],fn()=>page_courses());
    foreach ([['courses-hero','hero'],['data-course-search','search'],['featured-courses','featured courses'],['id="plans"','plans anchor'],['id="plan-features"','comparison anchor'],['courses-faq','faq'],['courses-final','final cta'],['courses-benefits','benefits'],['courses-philosophy','philosophy'],['id="learning-path"','learning path']] as [$needle,$label]) {
        ok(str_contains($html,$needle),"the page renders the $label section");
    }
    ok(!str_contains($html,'data-course-grid'),'the discovery page no longer renders the whole catalogue');
    ok(str_contains($html,'href="'.h(url('courses/all')).'"'),'the way to the full catalogue is a real route');
    ok(str_contains($html,'data-featured-track'),'the featured courses sit in a horizontal track');
    ok(substr_count($html,'<h1')===1,'exactly one h1 on the page');
    ok(str_contains($html,'<main'),'the page has a main landmark');
}

echo "\nhero carries no unverified claim\n";
{
    $html=with_query([],fn()=>page_courses());
    foreach (['۱ دوره منتشر شده','دورهٔ منتشرشده','آزمون پایان هر جلسه','دادهٔ واقعی'] as $gone) {
        ok(!str_contains($html,$gone),"the unsupported claim is gone: $gone");
    }
    ok(str_contains($html,'courses-hero__object'),'the hero has a visual composition');
    ok(str_contains($html,'chip'),'the hero visual is the course chip');
    ok(!str_contains($html,'cc-cover-float'),'the old drifting card visual is gone');
    ok(!str_contains($html,'courses-hero__facts'),'the over-full fact list is gone from the hero');
    foreach (['<dt>جلسه</dt>','<dt>دقیقه</dt>','<dt>سطح دسترسی</dt>'] as $fact) {
        ok(!str_contains($html,$fact),"the hero no longer repeats the section facts: $fact");
    }
    $css=file_get_contents(ROOT.'/public/assets/landing.css');
    ok(str_contains($css,'.courses-hero__copy .lp-hero__title { margin-block-end: 1.15rem; }'),'the hero spacing is set per element, not uniformly');
    ok(str_contains($css,'.courses-hero__copy .lp-hero__lede { margin-block-end: 2rem;'),'the description-to-CTA step is its own value');
}

echo "\nno decorative badge sits above a section title\n";
{
    $html=with_query([],fn()=>page_courses());
    ok(!str_contains($html,'lp__eyebrow'),'no section carries a small badge above its heading');
    foreach (['کتابخانهٔ دوره‌ها','مسیر یادگیری NOVENTIX','آنچه NOVENTIX را متفاوت می‌کند','باور برند','نتیجهٔ جست‌وجو'] as $badge) {
        ok(!str_contains($html,$badge),"the decorative label is gone: $badge");
    }
    foreach (['مسیرت رو انتخاب کن','یادگیری از تماشا جدا می‌شود','مقایسه پلن‌ها','سؤالات متداول','از همین امروز شروع کن'] as $title) {
        ok(str_contains($html,$title),"the real section heading remains: $title");
    }
    ok(str_contains($html,'cc-price__free">رایگان'),'the free state is still readable, as a price rather than a badge');
    ok(preg_match('/class="[^"]*\bcc-tag\b/',$html)===0,'no card carries a badge any more');
}

echo "\nthe section head is one row: heading and the enlarged catalogue button\n";
{
    $html=with_query([],fn()=>page_courses());
    ok(preg_match('/<div class="lp__head-row"><h2 class="lp__title" id="featured-title">مسیرت رو انتخاب کن<\/h2>/u',$html)===1,'the heading opens the row, with no description under it');
    ok(!str_contains($html,'lp__head-copy'),'the descriptive block under the heading is gone');
    ok(str_contains($html,'courses-featured__all'),'the catalogue button carries its own class');
    ok(preg_match('/<a class="lp__btn lp__btn--primary courses-featured__all" href="[^"]*courses\/all"/u',$html)===1,'the button sits in the same row as the heading');
    $css=file_get_contents(ROOT.'/public/assets/landing.css');
    ok(preg_match('/\.courses-featured__all\.lp__btn \{[^}]*min-height: 52px/',$css)===1,'the button is enlarged over the default');
    ok(preg_match('/\.courses-featured__all\.lp__btn \{[^}]*font-size: 1rem/',$css)===1,'and its label is enlarged with it');
    ok(preg_match('/\.courses-featured \.lp__head-row \{[^}]*align-items: center/',$css)===1,'heading and button are aligned on one line in RTL');
}

echo "\nsearch is a real, labelled control\n";
{
    $html=with_query([],fn()=>page_courses());
    ok(str_contains($html,'role="search"'),'the search form keeps its search role');
    ok(str_contains($html,'aria-label="جست‌وجوی دوره"'),'the form is labelled');
    ok(str_contains($html,'<label class="sr-only" for="course-q">'),'the input has a real label');
    ok(str_contains($html,'role="combobox"') && str_contains($html,'aria-controls="course-suggest"'),'the field is wired to the suggestion listbox');
    ok(str_contains($html,'role="listbox"'),'a suggestion listbox exists');
    ok(str_contains($html,'data-course-search'),'the script hook is present');
    ok(str_contains($html,'class="cf__submit"')&&str_contains($html,'<span>جست‌وجو</span>'),'a visible search action submits the form');
    ok(str_contains($html,'class="cf__clear" hidden'),'the clear control is hidden while the field is empty');
    $q=with_query(['q'=>'رایگان'],fn()=>page_courses());
    ok(!str_contains($q,'class="cf__clear" hidden'),'the clear control appears once there is a query');
    ok(str_contains($q,'aria-label="پاک‌کردن جست‌وجو"'),'the clear control is labelled');
    ok(str_contains($q,'href="/courses"')||str_contains($q,'href="'.url('courses').'"'),'clearing keeps a working server link');
    $css=file_get_contents(ROOT.'/public/assets/landing.css');
    ok(str_contains($css,'.cf__clear {'),'the clear control has styles');
    ok(preg_match('/\.cf__clear \{[^}]*inset-inline-end/',$css)===1,'the clear control sits at the inline-end edge (left in RTL)');
    ok(preg_match('/\.cf__clear \{[^}]*color: var\(--brand\)/',$css)===1,'the clear control is brand purple, not blue');
    ok(str_contains($css,'backdrop-filter: blur(14px)'),'the search surface uses controlled glassmorphism');
}

echo "\nlive suggestions come from the same rows as the listing\n";
{
    $rows=courses_index_rows();
    $hit=courses_suggestions('پولی');
    ok(count($hit)===1 && $hit[0]['slug']==='paid-course','a suggestion is a real matching course');
    ok($hit[0]['url']===url('course/paid-course'),'a suggestion links to the course page');
    ok($hit[0]['meta']===money(9900000),'a paid suggestion quotes the real price exactly once');
    ok(courses_suggestions('')===[],'an empty query returns nothing');
    ok(courses_suggestions('هیچ-چیز')===[],'a query with no match returns nothing');
    $freeHit=courses_suggestions('رایگان');
    ok(count($freeHit)===1 && $freeHit[0]['meta']==='رایگان','a free suggestion says free');
    $src=file_get_contents(ROOT.'/src/router.php');
    ok(str_contains($src,"if (\$path==='api/courses/suggest')"),'the suggestion endpoint exists');
    ok(str_contains($src,"if (\$path==='api/courses/results')"),'the results endpoint exists');
    $js=file_get_contents(ROOT.'/public/assets/courses.js');
    ok(str_contains($js,'const DEBOUNCE = 180'),'suggestions are debounced');
    ok(str_contains($js,'AbortController'),'a stale request is cancelled instead of racing');
    ok(str_contains($js,'ArrowDown')&&str_contains($js,'ArrowUp'),'the listbox supports arrow keys');
    ok(str_contains($js,'Escape'),'Escape closes the list and clears the field');
    ok(str_contains($js,'cf__suggest-state'),'a loading/error line exists');
}

echo "\nsearch results are a real, shareable view\n";
{
    $GLOBALS['path']='courses/all';
    $html=with_query(['q'=>'پولی'],fn()=>page_courses_catalog());
    ok(str_contains($html,'نتایج برای «پولی»'),'the current query is displayed');
    ok(str_contains($html,'paid-course'),'a matching course is listed');
    ok(!str_contains($html,'python-foundations'),'a non-matching course is not listed');
    ok(str_contains($html,'۱ دوره'),'the result count is real');
    ok(str_contains($html,'role="status" data-catalog-count'),'the count is announced');
    $none=with_query(['q'=>'ناموجود-هیچ'],fn()=>page_courses_catalog());
    ok(str_contains($none,'دوره‌ای با این عبارت پیدا نشد'),'the empty state is specific to the query');
    ok(str_contains($none,'پاک‌کردن همهٔ فیلترها'),'the empty state offers a way back');
    $GLOBALS['path']='courses';
}

echo "\nfilters and sorting are one row of real operations\n";
{
    ok(array_keys(COURSE_SORTS)===['popular','no-prerequisite','newest','advanced','discount','best-selling'],'the six requested options are offered in the required order');
    ok(array_values(COURSE_SORTS)===['محبوب‌ترین','بدون پیش‌نیاز','دوره‌های جدید','پیشرفته','تخفیف‌دار','پرفروش‌ترین'],'their labels are exactly the requested ones');
    ok(COURSE_CRITERIA===['no-prerequisite','advanced','discount'],'the three criteria are declared as filters, not orderings');
    $GLOBALS['path']='courses/all';
    $html=with_query([],fn()=>page_courses_catalog());
    ok(str_contains($html,'<span class="cct__label" id="catalog-sort-label">مرتب‌سازی:</span>'),'the sort control carries its label inline');
    ok(substr_count($html,'data-facet="sort"')===6,'all six options are visible inline controls');
    ok(!str_contains($html,'<select name="sort"'),'the options are never hidden in a select');
    ok(substr_count($html,'data-facet="access"')===3,'the price filter offers three single-choice options');
    ok(str_contains($html,'class="cct__bar"'),'both groups share one toolbar');
    ok(str_contains($html,'data-catalog-link'),'the controls are hooked for in-place updates');
    ok(!str_contains($html,'name="instructor"'),'no instructor filter is rendered while the schema has no instructor to filter');
    ok(!str_contains($html,'name="topic"'),'no topic filter is rendered while the schema has no topic to filter');
    ok(str_contains($html,'<noscript>'),'a no-script submit path exists');
    $GLOBALS['path']='courses';

    $_GET=['sort'=>'newest'];
    ok(array_column(courses_filter(courses_index_rows(),courses_query_state()),'slug')===['python-foundations','paid-course'],'newest first uses the real creation date');
    $_GET=['sort'=>'popular'];
    ok(array_column(courses_filter(courses_index_rows(),courses_query_state()),'slug')[0]==='paid-course','popular first puts the course with real enrolments on top');
    $_GET=['sort'=>'best-selling'];
    ok(array_column(courses_filter(courses_index_rows(),courses_query_state()),'slug')[0]==='paid-course','best-selling first uses the real purchase count');
    $_GET=['access'=>'free'];
    $free=courses_filter(courses_index_rows(),courses_query_state());
    ok(count($free)===1 && $free[0]['free']===true,'the free filter returns only free courses');
    $_GET=['sort'=>'no-prerequisite'];
    ok(count(courses_filter(courses_index_rows(),courses_query_state()))===2,'the no-prerequisite criterion keeps courses without a declared prerequisite');
    $_GET=['sort'=>'advanced'];
    ok(courses_filter(courses_index_rows(),courses_query_state())===[],'the advanced criterion returns nothing while no course declares that level');
    $_GET=['sort'=>'discount'];
    ok(courses_filter(courses_index_rows(),courses_query_state())===[],'the discount criterion returns nothing while no course carries a discount');
    $_GET=['sort'=>'nonsense'];
    ok(courses_query_state()['sort']==='newest','an unknown sort falls back to the default');
    $_GET=[];
    $css=file_get_contents(ROOT.'/public/assets/landing.css');
    ok(preg_match('/\.cct__bar \{[^}]*flex-wrap: wrap/',$css)===1,'the toolbar wraps instead of hiding an option');
    ok(str_contains($css,'.cct__chip.is-active'),'the active option has a visible state');
}

echo "\ncourse cards are the reusable component\n";
{
    $rows=courses_index_rows();
    $paid=array_values(array_filter($rows,fn(array $r): bool=>$r['slug']==='paid-course'))[0];
    $free=array_values(array_filter($rows,fn(array $r): bool=>$r['slug']==='python-foundations'))[0];
    $card=course_card_html($paid,null,false);
    ok(str_contains($card,$paid['title']),'the card shows the real title');
    ok(!str_contains($card,'chip__face'),'the decorative identity chip is no longer on a card');
    ok(preg_match('/class="[^"]*\bcc-tag\b/',$card)===0,'no badge sits on a card');
    ok(str_contains($card,'توضیح دورهٔ پولی.'),'the tagline comes from the description');
    ok(!str_contains($card,'این جمله دوم'),'the tagline is one sentence, not the whole paragraph');
    ok(str_contains($card,'مشاهده و خرید دوره'),'the primary CTA names the next step for a visitor without the course');
    ok(str_contains($card,'course/paid-course'),'the CTA navigates to the course page');
    ok(str_contains($card,'cart/add'),'a paid course offers the cart action');
    ok(str_contains($card,'cc-buy__plus'),'the cart action carries the plus indicator');
    ok(str_contains($card,money(9900000)),'the real price is shown');
    ok(!str_contains($card,'تومان تومان'),'the currency is printed once, not twice');
    ok(str_contains($card,'cc-price__now'),'the price is presented as a price, not a badge');
    ok(str_contains($card,'lp-course__foot'),'the price and the action share one footer block');
    ok(substr_count($card,'<div class="lp-course__price">')===1,'the price appears once, in one block');
    foreach (['امتیاز','ستاره','دانشجو','نظر','پرفروش','محبوب'] as $fake) {
        ok(!str_contains($card,$fake),"no invented metric on the card: $fake");
    }
    $freeCard=course_card_html($free,null,false);
    ok(str_contains($freeCard,'شروع رایگان'),'a free course invites a start, not a purchase');
    ok(str_contains($freeCard,'رایگان'),'a free course says free');
    ok(!str_contains($freeCard,'پولی'),'a free course is never labelled paid');
    ok(!str_contains($freeCard,'cart/add'),'a free course is never put in a cart');
    $ownedHtml=course_card_html($paid,null,true);
    ok(!str_contains($ownedHtml,'cart/add'),'an owned course is not sold again');
    ok(str_contains($ownedHtml,'ادامه یادگیری'),'an owned course offers to continue');
    ok(str_contains($ownedHtml,'dashboard/course/paid-course'),'the continue action goes into the workspace');

    $user=['id'=>1,'name'=>'کاربر'];
    ok(str_contains(course_card_html($paid,$user,false),'cart/add'),'a signed-in learner can still add a paid course');
}

echo "\nthe supplied cover artwork is the card image\n";
{
    // The cover the project owner supplied is registered once, and the card
    // takes it from there: no second path, no generated substitute.
    $cover=COURSE_PROFILES['ai-foundations']['cover'] ?? null;
    ok(is_array($cover),'the intro-to-AI course registers a cover');
    $file=ROOT.'/public/'.ltrim((string)($cover['src'] ?? ''),'/');
    ok(is_file($file),'the cover file exists at the registered path');
    $size=is_file($file) ? @getimagesize($file) : false;
    ok(is_array($size)&&$size[0]===(int)$cover['width']&&$size[1]===(int)$cover['height'],'the registered width and height are the file\'s own');
    ok(str_contains(file_get_contents(ROOT.'/src/courses_views.php'),"\$cover=COURSE_PROFILES[\$slug]['cover'] ?? null"),'the listing rows carry the registered cover');
    ok(str_contains(file_get_contents(ROOT.'/src/course_page_views.php'),"\$profile['cover']['src']") || str_contains(file_get_contents(ROOT.'/src/course_page_views.php'),"\$cover['src']"),'the product page draws the same cover');

    $withCover=$paid;
    $withCover['cover']=$cover;
    $coverCard=course_card_html($withCover,null,false);
    ok(str_contains($coverCard,'class="lp-course__cover"'),'the card renders a cover frame');
    ok(str_contains($coverCard,h(url($cover['src']))),'the card points at the real file');
    ok(str_contains($coverCard,'width="'.(int)$cover['width'].'" height="'.(int)$cover['height'].'"'),'the image carries its real dimensions');
    ok(str_contains($coverCard,'alt=""'),'the decorative copy of the cover has an empty alt, the heading names the course');
    ok(str_contains($coverCard,'aria-hidden="true"'),'and is hidden from assistive technology rather than read twice');
    $css=file_get_contents(ROOT.'/public/assets/landing.css');
    ok(preg_match('/\.lp-course__img \{[^}]*max-width: 100%/',$css)===1,'the cover is contained, never cropped');
    ok(preg_match('/\.lp-course__img \{[^}]*max-height: 20rem/',$css)===1,'the artwork keeps its own proportion inside the frame');
}

echo "\nthe five benefit cards use exactly the supplied artwork\n";
{
    ok(count(COURSES_BENEFITS)===5,'there are exactly five benefits');
    $html=with_query([],fn()=>page_courses());
    ok(substr_count($html,'<article class="bc')===5,'all five cards render');
    $expected=[
        'learning-compass'=>'یادگیری هدفمند',
        'practical-coding'=>'یادگیری عملی',
        'project-construction'=>'ساخت پروژه',
        'learning-execution'=>'پیوند یادگیری و اجرا',
        'real-progress'=>'پیشرفت واقعی',
    ];
    $used=[];
    foreach (COURSES_BENEFITS as $item) {
        $slug=$item['slug'];
        ok(isset($expected[$slug]),"the benefit uses a supplied asset: $slug");
        $used[]=$slug;
        $src=ROOT.'/public/assets/benefits/benefit-'.$slug.'-960.webp';
        $small=ROOT.'/public/assets/benefits/benefit-'.$slug.'-480.webp';
        ok(is_file($src)&&is_file($small),"both sizes exist for $slug");
        ok(str_contains($html,'/assets/benefits/benefit-'.$slug.'-960.webp'),"the card points at its own file: $slug");
        ok(str_contains($html,$expected[$slug]),"the card carries the approved title: $slug");
        $size=@getimagesize($src);
        ok(is_array($size)&&$size[0]===960,"the image opens and is 960px wide: $slug");
    }
    ok(count(array_unique($used))===5,'no illustration is used twice');
    foreach (["با یک مسیر آموزشی روشن، از سردرگمی فاصله بگیر و بدان قدم بعدی چیست.",
              "یادگیری زمانی ارزشمندتر می‌شود که بتوانی دانسته‌هایت را در عمل به کار بگیری.",
              "مفاهیم را فقط حفظ نکن؛ آن‌ها را به تجربه و خروجی قابل مشاهده تبدیل کن.",
              "مسیر یادگیری را به محیطی برای تمرین، آزمایش و پیاده‌سازی نزدیک کن.",
              "هر قدم باید تو را به توانایی بیشتر و مسیر حرفه‌ای روشن‌تری نزدیک کند."] as $text) {
        ok(str_contains($html,h($text)),'the approved benefit sentence is used verbatim');
    }
    ok(str_contains($html,'loading="lazy"'),'non-critical illustrations are lazy-loaded');
    ok(str_contains($html,'srcset='),'the illustrations ship their two sizes');
    ok(str_contains($html,'width="960" height="960"'),'the illustrations declare their ratio, so nothing shifts');
    ok(str_contains($html,'alt=""'),'the illustrations are marked decorative because the text carries the meaning');
    foreach (['تضمین استخدام','تحلیل خودکار مهارت','بررسی پروژه توسط متخصص'] as $claim) {
        ok(!str_contains($html,$claim),"no unimplemented capability is implied: $claim");
    }
    $css=file_get_contents(ROOT.'/public/assets/landing.css');
    ok(str_contains($css,'object-fit: contain'),'the illustrations keep their aspect ratio');
    ok(preg_match('/\.bc:hover \{[^}]*transform: translateY\(-6px\)/',$css)===1,'the benefit hover is a restrained lift');
    ok(str_contains($css,'.bc:hover .bc__art img { transform: scale(1.06) rotateX(4deg) rotateY(-5deg); }'),'the illustration grows and tilts slightly on hover');
    ok(str_contains($css,'.bc:hover .bc__art { overflow: hidden'),'the growing art is clipped so it cannot reach a neighbour');
    ok(preg_match('/\.bc \{[^}]*transition: transform/',$css)===1,'the lift is transitioned, not a layout change');
    ok(str_contains($css,'@media (hover: none)')&&str_contains($css,'.bc:hover .bc__art img { transform: none; }'),'touch devices never depend on the hover effect');
    ok(preg_match('/@media \(prefers-reduced-motion: reduce\) \{.*?\n  \.bc__art img,/s',$css)===1,'reduced motion disables the illustration transition');
    ok(preg_match('/\.bc:hover \{[^}]*inline-size:/',$css)===0,'hover never changes the card box');
}

echo "\nbrand philosophy uses the approved wording\n";
{
    $html=with_query([],fn()=>page_courses());
    ok(str_contains($html,'هر تلاشی ارزشمند نیست، تلاشی ارزشمند است که تو را جلوتر ببرد، چون هدف فقط حرکت کردن نیست، جلو رفتن است!'),'the brand belief is quoted in full');
    ok(str_contains($html,'یادگیری فقط حرکت کردن نیست؛ جلو رفتن است.'),'the suggested heading is used');
    ok(str_contains($html,'ما دنبال پیشرفتیم، نه فقط بیهوده تلاش کردن.'),'the closing statement is used');
    ok(str_contains($html,'در NOVENTIX باور داریم که یادگیری زمانی ارزشمند است'),'the supporting copy is used');
}

echo "\nplans are exactly Free and Pro\n";
{
    $html=with_query([],fn()=>page_courses());
    ok(substr_count($html,'data-plan="')===2,'exactly two plan cards render');
    ok(str_contains($html,'class="planx__name">رایگان'),'the free plan is named رایگان');
    ok(str_contains($html,'class="planx__name">پرو'),'the pro plan is named پرو');
    foreach (['برنزی','نقره‌ای','طلایی','تیتانیومی','Bronze','Silver','Gold','Titanium'] as $legacy) {
        ok(!str_contains($html,$legacy),"no legacy plan name: $legacy");
    }
    ok(!str_contains($html,'<span class="lp__eyebrow">پلن‌های NOVENTIX</span>'),'the small plans label is gone');
    ok(str_contains($html,money(8990000)),'the pro price comes from PLANS');
    ok(str_contains($html,'ساخت حساب رایگان'),'the free CTA is the registration flow');
    ok(str_contains($html,'ارتقا به این پلن'),'the pro CTA is the upgrade flow');
    ok(str_contains($html,'payment/start'),'the pro CTA posts to the real checkout');
    ok(str_contains($html,'تومان / هر '.plan_period_label()),'the billing period is the one-month label derived from BILLING_PERIOD_DAYS');
    ok(!str_contains($html,'<span class="pill">برای شروع</span>'),'the unnecessary plan badges are gone');
    ok(str_contains($html,'خرید اشتراک، دوره‌های پولی را باز نمی‌کند'),'the page states that Pro does not include paid courses');
}

echo "\nthe comparison table shows real entitlements\n";
{
    $html=with_query([],fn()=>page_courses());
    ok(substr_count($html,'id="plans"')===1,'the plans section appears once');
    ok(substr_count($html,'plan-comparison-table')===1,'the comparison table appears once');
    ok(str_contains($html,'مقایسه پلن‌ها'),'the heading is the required one');
    ok(substr_count($html,'<th scope="col">')===3,'the table has three header cells');
    ok(str_contains($html,'<caption>'),'the table has an accessible caption');
    ok(str_contains($html,'role="region"')&&str_contains($html,'tabindex="0"'),'the scroll region is keyboard reachable');
    $firstRow=strpos($html,'<tbody>');
    $body=substr($html,(int)$firstRow);
    ok(!preg_match('/<td>\s*دارد\s*<\/td>/u',$body),'no bare «دارد» cell remains');
    ok(!preg_match('/<td>\s*ندارد\s*<\/td>/u',$body),'no bare «ندارد» cell remains');
    ok(str_contains($body,'cmp--yes'),'an available feature renders the check icon');
    ok(str_contains($body,'cmp--no'),'an unavailable feature renders the cross icon');
    ok(str_contains($body,'cmp--lim'),'a limited feature renders the limited state');
    ok(str_contains($body,'<span class="sr-only">دارد</span>'),'the check carries a text label for assistive tech');
    ok(str_contains($body,'<span class="sr-only">ندارد</span>'),'the cross carries a text label for assistive tech');
    ok(str_contains($body,'مدیریت امنیت حساب'),'security rows are still listed');
    ok(COMPARISON['مدیریت امنیت حساب'][0]===COMPARISON['مدیریت امنیت حساب'][1],'security is identical across both plans');
    ok(COMPARISON['مدیریت حساب کاربری'][0]===COMPARISON['مدیریت حساب کاربری'][1],'account management is identical across both plans');
    // Every figure the table prints is the one PLANS enforces; these strings are
    // the values of the live plan table, so a stale number fails the page test.
    foreach ([money(8990000),'۳ پروژه','۵۰ پروژه','۲۵۶ مگابایت','۲ گیگابایت','۱۰۰ مگابایت','۵۰۰۰ مگابایت','۱۰ ثانیه','۶۰ ثانیه','۶۰ اجرا','۲۰۰۰ اجرا','۷۲ ساعت کاری','۸ ساعت کاری'] as $figure)
        ok(str_contains($body,$figure),'the table prints the live plan figure: '.$figure);
    ok(str_contains($body,'۱ گیگابایت'),'the Pro project size stays an exact 1 GB');
    ok(preg_match('/دسته‌بندی و سازمان‌دهی پروژه<\/th>\s*<td><span class="cmp cmp--no"/u',$body)===1,'categories and tags are marked Pro-only for Free, as the backend enforces');
    foreach (['برنز','نقره‌ای','طلایی','تیتانیوم','Bronze','Silver','Gold','Titanium'] as $retired)
        ok(!str_contains($html,$retired),'no retired plan is shown: '.$retired);
    foreach (['گواهی تکمیل دوره','نشان‌های دستاورد'] as $absent) {
        ok(!isset(COMPARISON[$absent]),"a feature the product does not deliver is not promised: $absent");
    }
    $src=file_get_contents(ROOT.'/src/views.php');
    ok(!str_contains($src,'پیش از خرید بدان'),'the old pre-purchase block is gone');
}

echo "\nthe featured-course advert becomes a three-step learning path\n";
{
    $html=with_query([],fn()=>page_courses());
    ok(str_contains($html,'courses-path'),'the learning-path section renders');
    ok(str_contains($html,'دورهٔ درست، آن است که به کارت بیاید'),'it keeps the section heading');
    ok(!str_contains($html,'edu__steps')&&!str_contains($html,'edu__card'),'the course advert panel is gone');
    ok(!str_contains($html,'ورود به دنیای هوش مصنوعی از صفر'),'the promoted course copy is gone');
    ok(substr_count($html,'class="pathway__step')===3,'exactly three stages render');
    foreach (['انتخاب هدف و دوره مناسب','یادگیری مفاهیم و تمرین عملی','اجرای آموخته‌ها و رشد مهارت'] as $step) {
        ok(str_contains($html,h($step)),"the required stage text is present: $step");
    }
    ok(!str_contains($html,'pathway__curve'),'the old curve that crossed the copy is gone');
    ok(str_contains($html,'pathway__node'),'each stage sits inside a circular element');
    ok(substr_count($html,'pathway__step--start')===2&&substr_count($html,'pathway__step--end')===1,'the copy alternates side to side');
    ok(!str_contains($html,'تضمین استخدام')&&!str_contains($html,'تضمین درآمد'),'the section promises no outcome');
    $js=file_get_contents(ROOT.'/public/assets/courses.js');
    ok(str_contains($js,'pointermove')&&str_contains($js,'--pw-fill'),'the highlight follows the pointer down the rail');
    $css=file_get_contents(ROOT.'/public/assets/landing.css');
    ok(str_contains($css,'.pathway__step:not(:last-child)::before'),'the rail is attached to each circle');
    ok(str_contains($css,'.pathway__step--start .pathway__body')&&str_contains($css,'.pathway__step--end .pathway__body'),'the copy sits on alternating sides of the rail');
    ok(preg_match('/\.pathway__step:not\(:last-child\)::after \{[^}]*scaleY\(var\(--pw-fill/',$css)===1,'the lit part of the rail grows as it moves down');
    ok(str_contains($css,'.pathway__step:not(:last-child)::after { transform: scaleY(1); }'),'touch and reduced-motion users see the full rail');
    ok(!str_contains($html,'پیش از خرید بدان'),'the old section is not on the page');
}

echo "\nthe FAQ is an exclusive single-open accordion\n";
{
    $html=with_query([],fn()=>page_courses());
    $html_ok=preg_match_all('/<details class="lp-faq__item" name="courses-faq"/',$html);
    ok($html_ok>=6,'every FAQ item shares one accordion name');
    ok(substr_count($html,'name="courses-faq"')>=6,'the native exclusive group is applied to all items');
    ok(substr_count($html,'aria-controls="faq-panel-')>=6,'each header points at its own panel');
    ok(str_contains($html,'role="region"'),'each panel is a region');
    ok(!preg_match('/<details[^>]*\sopen\b/',$html),'no question starts open');
    $js=file_get_contents(ROOT.'/public/assets/courses.js');
    ok(str_contains($js,'let openItem'),'the accordion keeps one shared open value');
    ok(str_contains($js,'openItem.open = false'),'opening a question closes the previous one');
    ok(str_contains($js,'aria-expanded'),'the expanded state is exposed');
    ok(substr_count($js,'addEventListener("toggle"')===1,'there is one shared listener, not per-item state');
    $css=file_get_contents(ROOT.'/public/assets/style.css');
    ok(str_contains($css,'.lp-faq__item summary:focus-visible'),'the FAQ header has a visible focus state');
    ok(str_contains($css,'@media (prefers-reduced-motion: reduce)'),'the FAQ animation respects reduced motion');
}

echo "\nthe final call to action is readable and real\n";
{
    $html=with_query([],fn()=>page_courses());
    ok(str_contains($html,'courses-final__inner')||str_contains($html,'courses-final'),'the final section renders');
    ok(str_contains($html,'از همین امروز شروع کن'),'the heading is kept');
    ok(str_contains($html,'href="'.h(url('register')).'"'),'the primary CTA opens the real registration flow');
    ok(str_contains($html,'href="'.h(url('courses/all')).'"'),'the secondary CTA opens the full catalogue');
    $css=file_get_contents(ROOT.'/public/assets/landing.css');
    ok(str_contains($css,'.courses-final__inner .lp__title { color: #fff; }'),'the heading is white on the dark band');
    ok(str_contains($css,'.courses-final .lp__btn--gold { color: #231134; }'),'gold buttons use a dark label so the text stays readable');
}

echo "\nthe gap before the footer is removed at its source\n";
{
    $css=file_get_contents(ROOT.'/public/assets/landing.css');
    ok(str_contains($css,'body:has(.courses-page) .footer { margin-top: 0; }'),'the footer margin is removed for this page, not hidden');
    ok(str_contains($css,'.courses-final {')&&str_contains($css,'#191022'),'the page ends in the footer colour');
    ok(!preg_match('/\.courses-final\s*\{[^}]*margin-block-end:\s*-/',$css),'no negative margin is used to hide the gap');
}

echo "\nresponsive and accessibility guards\n";
{
    $css=file_get_contents(ROOT.'/public/assets/landing.css');
    ok(str_contains($css,'.ccp { padding-block:'),'the catalogue spacing is set deliberately');
    ok(str_contains($css,'@media (max-width: 1023px)'),'a tablet breakpoint exists');
    ok(str_contains($css,'@media (max-width: 767px)'),'a phone breakpoint exists');
    ok(str_contains($css,'@media (max-width: 560px)'),'the narrow phone layout is its own case');
    ok(str_contains($css,'@media (hover: none)'),'touch devices never depend on hover');
    ok(str_contains($css,'min-block-size: 44px'),'interactive controls meet the touch target');
    ok(str_contains($css,'padding-inline-start'),'logical properties are used for RTL');
    ok(str_contains($css,'.cmp svg')||str_contains($css,'.cmp--yes'),'status indicators are not colour-only');
    $html=with_query([],fn()=>page_courses());
    ok(str_contains($html,'dir="ltr"'),'technical identifiers carry their own direction');
}

echo "\nthe page does not touch other routes\n";
{
    $articles=file_get_contents(ROOT.'/src/articles.php');
    ok(!str_contains($articles,'plan_section()'),'the articles page no longer hosts the plans section');
    $router=file_get_contents(ROOT.'/src/router.php');
    ok(str_contains($router,"if (\$path==='pricing')"),'the pricing redirect is still in place');
}

echo "\nthe header keeps its learning links and leaves the community to the footer\n";
{
    $html=with_query([],fn()=>page_courses());
    ok(!str_contains($html,'>پلن‌ها<'),'the Plans item is gone from the Courses header');
    foreach (['>دوره‌ها<','>مقاله‌ها<','>پروژه‌ها<','>لغت‌نامه<','>درباره ما<','>تماس با ما<'] as $item) {
        ok(str_contains($html,$item),"the other header items are intact: $item");
    }
    $nav=preg_match('/<nav class="main-nav".*?<\/nav>/s',$html,$m)===1 ? $m[0] : '';
    ok($nav!==''&&!str_contains($nav,'>جامعه<')&&!str_contains($nav,'>انجمن<'),'community and forum are not in the header');
    ok(str_contains($html,'شهر برنامه‌نویس‌ها'),'the community is named in the footer');
    ok(str_contains($html,'>انجمن یادگیری<'),'the forum still lives in the footer');
    ok(str_contains($html,'id="plans"'),'the plans section itself stays on the page');
    // The entry is gone from the shared header on every page, not only here.
    // The plans content, its route and the subscriptions behind it stay.
    $src=file_get_contents(ROOT.'/src/views.php');
    ok(!str_contains($src,"'courses#plans'=>'پلن‌ها'"),'the Plans item is not in the shared header arrays at all');
    ok(str_contains($src,"'دربارهٔ ما'"),'the header arrays still carry the other items');
    ok(str_contains(file_get_contents(ROOT.'/src/router.php'),"if (\$path==='courses')"),'the courses route, and the plans section on it, still exist');
    ok(str_contains(file_get_contents(ROOT.'/src/courses_views.php'),'function courses_plans_section'),'the plans component is untouched');
}

echo "\nheadings are never hidden behind the scroll observer\n";
{
    $css=file_get_contents(ROOT.'/public/assets/landing.css');
    ok(str_contains($css,'.lp--motion.courses-page .lp__head,
.lp--motion.courses-page .ccp__head { opacity: 1; transform: none; transition: none; }'),'the courses page overrides the shared heading-hiding rule');
    ok(preg_match('/\.courses-page \.lp-hero__copy > \*,\n\.courses-page \.lp-hero__visual \{ animation-duration: 380ms; \}/',$css)===1,'the hero entrance is short');
    ok(str_contains($css,'.courses-page .lp-hero__lede { animation-delay: 40ms; }'),'the hero title is not delayed');
    $js=file_get_contents(ROOT.'/public/assets/courses.js');
    ok(!str_contains($js,'.lp__head'),'the script does not wait to reveal headings');
    ok(str_contains($js,'"IntersectionObserver" in window'),'the reveal still degrades when unsupported');
}

echo "\nthe flagship course is priced at 3,490,000 toman\n";
{
    ok((COURSE_PRICES[FREE_COURSE_SLUG] ?? null)===3490000,'the one source of truth carries the new price');
    ok(str_contains(money(3490000),'۳٬۴۹۰٬۰۰۰'),'the price prints with the toman suffix once');
}

echo "\n----------------------------------------\n";
echo "$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
