<?php
declare(strict_types=1);

/* Acceptance checks for the learners directory («شهر برنامه‌نویس‌ها»).
 *
 * The page is rendered from the real function with a directory array, so the
 * checks cover the markup a visitor receives: the hero, the search field, the
 * cards and the pager — including what a page link carries and what it must
 * never lose (the search term) or leak (unescaped input).
 */

define('ROOT', getenv('APP_ROOT') ?: '/var/www/noventix');
putenv('DB_DSN=sqlite:'.(getenv('LEARNERS_DB') ?: '/tmp/nv-learners/db.sqlite'));
require ROOT.'/src/app.php';
require_once ROOT.'/src/views.php';
require_once ROOT.'/src/profile_views.php';

$pass=0; $fail=0;
function ok(bool $c,string $l): void { global $pass,$fail; if ($c) { $pass++; echo "  ok  $l\n"; } else { $fail++; echo "  FAIL $l\n"; } }
function render(callable $fn): string { ob_start(); $fn(); return (string)ob_get_clean(); }

function directory(int $total,int $page=1,int $pages=1): array {
    $learners=[];
    for ($i=1;$i<=3;$i++) {
        $learners[]=['id'=>100+$i,'name'=>'یادگیرندهٔ '.$i,'profile_image'=>'','joined'=>'2026-01-0'.$i.' 10:00:00','xp'=>120*$i,'completed'=>$i-1,'level'=>skill_level(120*$i)];
    }
    return ['learners'=>$learners,'total'=>$total,'page'=>$page,'pages'=>$pages];
}
function page_html(array $directory,string $query='',bool $signedIn=false): string {
    return render(static fn()=>page_learners($directory,$query,$signedIn));
}

db()->exec(file_get_contents(ROOT.'/database/schema.sqlite.sql'));

echo "the hero carries the page's identity\n";
{
    $html=page_html(directory(42));
    ok(substr_count($html,'<h1')===1,'exactly one h1');
    ok(str_contains($html,'<h1>یک پروفایل برای هر یادگیرنده</h1>'),'the heading is unchanged');
    ok(str_contains($html,'شهر برنامه‌نویس‌ها'),'the nav name for this section is shown');
    ok(str_contains($html,'class="lv-hero"'),'the hero uses its own surface');
    ok(str_contains($html,'data-three-scene'),'the home page wireframe is mounted in the hero');
    ok(str_contains($html,'aria-hidden="true"><canvas'),'the scene is decorative and hidden from assistive tech');
    ok(str_contains($html,'پیشرفت واقعی اعضای انجمن را ببین'),'the lead sentence is kept');
    ok(str_contains($html,'۴۲ عضو در جامعه'),'the member count is printed in Persian digits');
    ok(str_contains($html,'مرتب‌شده بر اساس XP'),'the ordering is still stated');
}

echo "\nthe search is one large field\n";
{
    $html=page_html(directory(42));
    ok(str_contains($html,'<form class="lv-search"'),'the form is its own component');
    ok(str_contains($html,'role="search"'),'it announces itself as a search landmark');
    ok(str_contains($html,'action="/learners"'),'it submits to the directory');
    ok(str_contains($html,'method="get"'),'a search is a GET, so a result can be linked');
    ok(str_contains($html,'<label class="sr-only" for="q">جست‌وجوی اعضا</label>'),'the field keeps its label');
    ok(str_contains($html,'id="q" name="q"'),'the field is the same query parameter');
    ok(str_contains($html,'maxlength="60"'),'the server-side limit is mirrored on the field');
    ok(str_contains($html,'class="lv-search__icon"'),'a search icon leads the field');
    ok(str_contains($html,'class="lv-search__submit"'),'the button is part of the field');
    ok(!str_contains($html,'class="profile-search"'),'the old small search block is gone');
    $css=(string)file_get_contents(ROOT.'/public/assets/learners.css');
    ok(preg_match('~\.lv-search input\s*\{[^}]*min-block-size:\s*56px~',$css)===1,'the field is 56px tall');
    ok(preg_match('~\.lv-search__submit\s*\{[^}]*min-block-size:\s*56px~',$css)===1,'the button matches it');
    ok(preg_match('~\.lv-search__submit\s*\{[^}]*font-size:\s*1\.0625rem~',$css)===1,'the button label is larger than body text');
    ok(preg_match('~\.lv-search:focus-within~',$css)===1,'the whole bar shows focus, not just the input');
}

echo "\nthe search term is echoed safely and kept while paging\n";
{
    $html=page_html(directory(3,1,1),'Python');
    ok(str_contains($html,'value="Python"'),'the term is written back into the field');
    ok(str_contains($html,'۳ نتیجه برای «Python»'),'the count describes the filtered result');
    $evil='"><script>alert(1)</script>';
    $bad=page_html(directory(0,1,1),$evil);
    ok(!str_contains($bad,'<script>alert(1)</script>'),'a term containing markup is escaped');
    ok(str_contains($bad,'&quot;&gt;&lt;script&gt;'),'it is escaped, not dropped');
    ok(!str_contains($bad,'۳ نتیجه'),'an empty result set says so instead of inventing a count');

    $paged=page_html(directory(60,3,4),'Python');
    ok(str_contains($paged,'href="/learners?q=Python&amp;page=2"'),'a page link carries the term');
    ok(str_contains($paged,'href="/learners?q=Python&amp;page=4"'),'the last page keeps it too');
    $plain=page_html(directory(60,2,4));
    ok(str_contains($plain,'href="/learners?page=3"'),'without a term the link is just the page');
    ok(str_contains($plain,'href="/learners" aria-label="صفحهٔ ۱"'),'page one is the bare URL');
}

echo "\nthe pager mirrors the rest of the site\n";
{
    $html=page_html(directory(60,2,4));
    ok(substr_count($html,'aria-current="page"')===1,'one page is current');
    ok(str_contains($html,'class="lv-pager__num is-current" aria-current="page">۲</span>'),'the current number is marked');
    ok(!str_contains($html,'صفحه '.fa(2).' از '.fa(4)),'the «page N of M» line is not printed');
    ok(str_contains($html,'rel="prev"') && str_contains($html,'rel="next"'),'both steps are real links mid-list');
    $first=page_html(directory(60,1,4));
    ok(str_contains($first,'class="lv-pager__step is-disabled" aria-disabled="true"'),'the first page disables the previous step');
    ok(!str_contains($first,'rel="prev"'),'and links nothing behind it');
    $last=page_html(directory(60,4,4));
    ok(!str_contains($last,'rel="next"'),'the last page has nothing after it');
    ok(page_html(directory(3,1,1))==='' || !str_contains(page_html(directory(3,1,1)),'lv-pager'),'a single page prints no pager');
}

echo "\nevery card is one learner and nothing else\n";
{
    $html=page_html(directory(42));
    ok(substr_count($html,'class="lv-card-item"')===3,'one card per learner in the directory');
    ok(substr_count($html,'class="lv-card"')===3,'each card is a link');
    ok(str_contains($html,'href="/member/101"') && str_contains($html,'href="/member/103"'),'each card links to that member');
    ok(substr_count($html,'class="lv-card__avatar"')===3,'each card carries an avatar');
    ok(substr_count($html,'class="lv-card__stats"')===3,'and a stats row');
    ok(str_contains($html,'<strong>۱۲۰</strong><small>XP</small>'),'XP is a labelled figure, not a bare string');
    ok(str_contains($html,'<strong>۰</strong><small>پروژهٔ تکمیل‌شده</small>'),'the completed count is labelled too');
    ok(str_contains($html,'class="skill-level is-card"'),'the level badge is the shared one');
    ok(!str_contains($html,'class="learner-card"'),'the old card markup is gone');
    ok(!str_contains($html,'class="learner-grid"'),'and the old grid with it');

    $empty=page_html(['learners'=>[],'total'=>0,'page'=>1,'pages'=>1]);
    ok(str_contains($empty,'عضوی با این مشخصات پیدا نشد'),'an empty result explains itself');
    ok(str_contains($empty,'lv-empty'),'the empty state is styled with the page');
}

echo "\nthe page brings only its own assets\n";
{
    $src=(string)file_get_contents(ROOT.'/src/views.php');
    ok(str_contains($src,"if (\$path==='learners')"),'the stylesheet and scene load only on this route');
    ok(str_contains($src,"learners.css?v='.\$assetVer('learners.css')"),'the stylesheet is versioned by its own modification time');
    ok(str_contains($src,'three.min.js?v=1'),'the scene library is the one the home page ships');
    $css=(string)file_get_contents(ROOT.'/public/assets/learners.css');
    ok(str_contains($css,'.lv-card:hover') && str_contains($css,'perspective(900px)'),'cards tilt in depth on hover');
    ok(str_contains($css,'prefers-reduced-motion'),'the tilt is switched off when motion is reduced');
    ok(preg_match('~@media \(max-width: 760px\)~',$css)===1,'the page states its narrow layout');
    ok(preg_match('~@media \(max-width: 560px\)~',$css)===1,'and its phone layout');
}

echo "\nthe page sits on the home page's surface\n";
{
    $css=(string)file_get_contents(ROOT.'/public/assets/learners.css');
    // The page paints its own background instead of inheriting the flat grey
    // body: a wash, two glows and the code-line texture, each on its own layer.
    ok(preg_match('~\.learners-page \{[^}]*linear-gradient\(180deg, #ffffff~',$css)===1,'the page has its own light wash');
    ok(preg_match('~\.learners-page \{[^}]*isolation: isolate~',$css)===1,'it forms its own stacking context for the layers');
    ok(preg_match('~\.learners-page::before \{[^}]*radial-gradient~',$css)===1,'a glow layer sits behind the content');
    ok(preg_match('~\.learners-page::after \{[^}]*background-image: url\("data:image/svg\+xml~',$css)===1,'the code-line texture is the same one the home page draws');
    ok(preg_match('~\.learners-page::after \{[^}]*mask-image: linear-gradient~',$css)===1,'the texture fades out instead of ending on a hard edge');
    // Both decorative layers must stay out of the way of the pointer and of a
    // screen reader, and the content must be above them.
    ok(substr_count($css,'pointer-events: none')>=2,'the decorative layers ignore the pointer');
    ok(preg_match('~\.learners-page > \.container \{[^}]*z-index: 1~',$css)===1,'the content is painted above the layers');
    ok(substr_count($css,'<svg')===0,'no markup was added to the page to draw the background');
    // The glow is brand purple and gold, the two accents the system allows.
    ok(str_contains($css,'rgba(106, 13, 173, 0.11)') && str_contains($css,'rgba(184, 134, 11, 0.07)'),'the glows use the brand and gold tokens');
}

printf("\n%d passed, %d failed\n",$pass,$fail);
exit($fail===0 ? 0 : 1);
