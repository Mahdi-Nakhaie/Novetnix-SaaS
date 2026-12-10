<?php
declare(strict_types=1);

/* Acceptance checks for the home page's two card sections: the recommended
 * courses row and the plan cards.
 *
 * The catalogue switches its course list to a compact row on a phone (the
 * poster shrunk beside the copy). The home page must not inherit that: a
 * recommended course is the same poster card it is everywhere else, with its
 * parts in the order the card defines — poster, name, summary, price, action.
 * The desktop measure of both sections is checked here as data, too.
 */

define('ROOT', getenv('APP_ROOT') ?: '/var/www/noventix');
putenv('DB_DSN=sqlite:'.(getenv('LANDING_DB') ?: '/tmp/nv-landing/db.sqlite'));
require ROOT.'/src/app.php';
require_once ROOT.'/src/views.php';
require_once ROOT.'/src/courses_views.php';

$pass=0; $fail=0;
function ok(bool $c,string $l): void { global $pass,$fail; if ($c) { $pass++; echo "  ok  $l\n"; } else { $fail++; echo "  FAIL $l\n"; } }
function render(callable $fn): string { ob_start(); $fn(); return (string)ob_get_clean(); }

db()->exec(file_get_contents(ROOT.'/database/schema.sqlite.sql'));

// Three published courses, so the recommended row is full and the ordering
// inside each card can be read from real markup. The first one carries the
// slug the cover registry knows, so a poster is part of what is checked.
$seeded=['ai-foundations','landing-course-2','landing-course-3'];
foreach ($seeded as $i=>$slug) {
    q("INSERT INTO courses(id,slug,title,description,status,estimated_duration_minutes,created_at) VALUES (?,?,?,?,'published',90,?)",
        [$i+1,$slug,'دورهٔ آزمایشی '.($i+1),'یک خط توضیح برای دورهٔ شمارهٔ '.($i+1),sprintf('2026-0%d-01 10:00:00',$i+1)]);
}
$GLOBALS['me']=null;
$GLOBALS['path']='';

$html=render(static fn()=>page_landing());
$css=(string)file_get_contents(ROOT.'/public/assets/landing.css');
$views=(string)file_get_contents(ROOT.'/src/views.php');

echo "the recommended courses are the standard card\n";
{
    $start=strpos($html,'مسیرهای پیشنهادی این ماه');
    ok($start!==false,'the section is on the page');
    $section=substr($html,$start,6000);
    ok(str_contains($section,'class="cc-grid cc-grid--home"'),'the row keeps its own centred grid');
    ok(substr_count($section,'class="cc lp-rise"')===3,'three courses are shown as cards');

    // Each card's parts, in the order the card is built in.
    preg_match('~<article class="cc lp-rise".*?</article>~s',$section,$card);
    $one=$card[0] ?? '';
    ok($one!=='','a card was rendered');
    $coverAt=strpos($one,'class="cc-cover"');
    $bodyAt=strpos($one,'class="cc-body"');
    $titleAt=strpos($one,'<h3>');
    $taglineAt=strpos($one,'class="cc-tagline"');
    $footAt=strpos($one,'class="cc-foot"');
    ok($coverAt!==false && $bodyAt!==false && $coverAt<$bodyAt,'the poster comes before the copy');
    ok($titleAt!==false && $taglineAt!==false && $footAt!==false && $titleAt<$taglineAt && $taglineAt<$footAt,'inside the copy: name, then summary, then price and action');
    ok(substr_count($one,'class="cc-cover"')===1,'one poster per card');
    ok(str_contains($one,'/assets/images/courses/intro-to-ai/'),'the poster is the course\'s own artwork');
}

echo "\nthe phone layout of the catalogue does not reach the home page\n";
{
    // The catalogue's compact phone row is still there for its own list.
    ok(preg_match('~@media \(max-width: 767px\)[^{]*\{(?:[^{}]|\{(?:[^{}]|\{[^{}]*\})*\})*?\.cc \{ display: grid~s',$css)===1,'the catalogue keeps its compact phone row');
    // The home page overrides it with a rule that carries the section class,
    // so it wins on specificity without depending on source order.
    ok(preg_match('~\.lp-home-courses \.cc \{[^}]*display: flex~',$css)===1,'the home row forces the stacked card back on');
    ok(preg_match('~\.lp-home-courses \.cc \{[^}]*flex-direction: column~',$css)===1,'and keeps it a column');
    ok(preg_match('~\.lp-home-courses \.cc-cover \{[^}]*aspect-ratio: 4 / 5~',$css)===1,'the poster gets its portrait frame back');
    ok(preg_match('~\.lp-home-courses \.cc-cover \{[^}]*border-inline-end: 0~',$css)===1,'and loses the divider the side-by-side row needed');
    // A phone no longer gets a half-screen poster.
    ok(preg_match('~@media \(max-width: 560px\)\s*\{\s*\.lp-home-courses \.cc-cover \{ aspect-ratio: 1 / 1~',$css)===1,'a phone caps the poster to a square');
    // Nothing in the override may touch the catalogue's own cards.
    $scoped=substr_count($css,'.lp-home-courses .cc');
    ok($scoped>=3,'every override is scoped to the home section ('.$scoped.' rules)');
}

echo "\nthe desktop measure is a little wider\n";
{
    ok(preg_match('~\.cc-grid--home \{[^}]*max-width: 1180px~',$css)===1,'the courses row spans 1180px');
    ok(preg_match('~\.cc-grid--home \{[^}]*minmax\(280px, 420px\)~',$css)===1,'and each card may grow to 420px');
    ok(preg_match('~\.lp-pricing__grid \{[^}]*max-width: 1100px~',$css)===1,'the plan cards span 1100px');
    ok(preg_match('~\.lp-pricing__grid \{[^}]*grid-template-columns: repeat\(2, minmax\(0, 1fr\)\)~',$css)===1,'and stay two across');
    ok(str_contains($views,'landing.css?v=28'),'the stylesheet version was bumped for the home page');
}

printf("\n%d passed, %d failed\n",$pass,$fail);
exit($fail===0 ? 0 : 1);
