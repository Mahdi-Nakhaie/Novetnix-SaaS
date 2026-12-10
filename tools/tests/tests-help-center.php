<?php
declare(strict_types=1);

/* ‏مرکز راهنما: پوشش کامل قابلیت‌های پنل و ساختار صفحهٔ بازطراحی‌شده.
 *
 * The landing page and a guide page are rendered here from the real view
 * functions, against the real docs/guides directory, so the checks describe
 * what a reader receives: every declared category has a guide, every guide has
 * one card, the rail is a scrollable strip, and the guide page keeps its table
 * of contents and copy controls.
 */

define('ROOT', getenv('APP_ROOT') ?: '/var/www/noventix');
putenv('DB_DSN=sqlite:'.(getenv('HELP_DB') ?: '/tmp/nv-help/db.sqlite'));
require ROOT.'/src/app.php';
require_once ROOT.'/src/views.php';
require_once ROOT.'/src/help.php';
require_once ROOT.'/src/help_views.php';

$pass=0; $fail=0;
function ok(bool $c,string $l): void { global $pass,$fail; if ($c) { $pass++; echo "  ok  $l\n"; } else { $fail++; echo "  FAIL $l\n"; } }
function render(callable $fn): string { ob_start(); $fn(); return (string)ob_get_clean(); }

db()->exec(file_get_contents(ROOT.'/database/schema.sqlite.sql'));

$guides=help_guides();
$counts=help_category_counts();
$landing=render(static fn()=>help_page(0));
$css=(string)file_get_contents(ROOT.'/public/assets/help.css');
$js=(string)file_get_contents(ROOT.'/public/assets/help.js');

echo "the panel is covered end to end\n";
{
    ok(count(HELP_CATEGORIES)>=23,'the registry declares '.count(HELP_CATEGORIES).' categories');
    $empty=[];
    foreach (HELP_CATEGORIES as $key=>$category) if (($counts[$key] ?? 0)===0) $empty[]=$category['title'];
    ok($empty===[],'every declared category has at least one guide'.($empty?' ('.implode('، ',$empty).')':''));
    ok(count($guides)>=40,'the centre publishes '.count($guides).' guides');

    // The sections a learner can reach in the panel each have their own guide.
    $required=[
        'panel'=>'the panel overview','learning-path'=>'the learning path',
        'challenges'=>'challenges','community'=>'the community',
        'progress'=>'achievements and progress','billing'=>'billing and support',
        'site'=>'the public site',
    ];
    $missing=[];
    foreach ($required as $key=>$label) if (!in_array($key,array_keys(HELP_CATEGORIES),true)) $missing[]=$label;
    ok($missing===[],'every panel area has a category'.($missing?' (missing '.implode(', ',$missing).')':''));
}

echo "\nthe categories are grouped, not stacked\n";
{
    $grouped=[];
    foreach (HELP_GROUPS as $title=>$keys) foreach ($keys as $key) $grouped[]=$key;
    $ungrouped=array_diff(array_keys(HELP_CATEGORIES),$grouped);
    ok($ungrouped===[],'every category belongs to a named group'.($ungrouped?' ('.implode(', ',$ungrouped).')':''));
    ok(count(HELP_GROUPS)===5,'the page has '.count(HELP_GROUPS).' group headings');
    ok(substr_count($landing,'class="hlp-group__title"')===count(HELP_GROUPS),'each group heading is printed once');
    // Every category's own section, numbered, in the page.
    foreach (array_keys(HELP_CATEGORIES) as $key) ok(str_contains($landing,'id="hlp-cat-'.$key.'"'),'the '.$key.' section is on the page');
    ok(substr_count($landing,'class="hlp-section__num"')===count(HELP_CATEGORIES),'each section carries its chapter number');
}

echo "\nthe landing is complete\n";
{
    ok(substr_count($landing,'<h1')===1,'exactly one h1');
    ok(str_contains($landing,'<h1 class="hlp-title">راهنمای NOVENTIX</h1>'),'the title is unchanged');
    ok(substr_count($landing,'class="hlp-card__link"')===count($guides),'one card per published guide, no more');
    ok(!str_contains($landing,'class="hlp-soon"'),'no category claims to be coming soon while it has guides');
    ok(str_contains($landing,'data-hlp-search'),'the search field is in the hero');
    ok(str_contains($landing,'name="q"'),'it keeps the query parameter');
    ok(substr_count($landing,'type="search"')===1,'there is exactly one search input');
    ok(str_contains($landing,'hlp-hero__aurora'),'the hero carries the animated aurora layer');
    ok(str_contains($landing,'hlp-hero__grid'),'and the line lattice');
    ok(str_contains($landing,'aria-hidden="true"'),'both decorative layers are hidden from assistive tech');
    ok(str_contains($landing,'راهنمای منتشرشده'),'the hero states how many guides are published');
}

echo "\nthe category rail scrolls on a phone\n";
{
    ok(str_contains($landing,'data-hlp-rail-track'),'the rail is a single track');
    ok(str_contains($landing,'data-hlp-rail-prev') && str_contains($landing,'data-hlp-rail-next'),'it has two step controls');
    ok(str_contains($landing,'aria-label="دسته‌بندی راهنماها"'),'the rail is a labelled navigation');
    // The strip, not the page, is the thing that scrolls.
    ok(preg_match('~\.hlp-cats\s*\{[^}]*overflow-x:\s*auto~',$css)===1,'the strip scrolls sideways');
    ok(preg_match('~\.hlp-cats\s*\{[^}]*scroll-snap-type:\s*x proximity~',$css)===1,'it snaps to a category');
    ok(preg_match('~\.hlp-cats\s*\{[^}]*scrollbar-width:\s*none~',$css)===1,'its scrollbar is hidden like the panel rows');
    ok(preg_match('~\.hlp-cat\s*\{[^}]*scroll-snap-align:\s*start~',$css)===1,'each category is a snap point');
    // On a phone the arrows step aside; the row itself is the control.
    ok(preg_match('~@media \(max-width:760px\)[^{]*\{(?:[^{}]|\{(?:[^{}]|\{[^{}]*\})*\})*?\.hlp-rail__arrow\{display:none\}~s',$css)===1,'the arrows are hidden on a phone');
    ok(preg_match('~\.hlp-cat\s*\{[^}]*min-height:56px~',$css)===1,'a category is a real touch target');
}

echo "\nmotion is decoration, never a requirement\n";
{
    ok(str_contains($css,'@keyframes hlp-drift'),'the hero aurora drifts');
    ok(str_contains($css,'@keyframes hlp-sheen'),'the title carries a light sweep');
    ok(str_contains($css,'@keyframes hlp-pulse'),'the eyebrow dot pulses');
    ok(str_contains($css,'.hlp-reveal'),'sections have a reveal state');
    ok(preg_match('~@media \(prefers-reduced-motion:reduce\)~',$css)===1,'the page respects reduced motion');
    $reduced=substr($css,strrpos($css,'@media (prefers-reduced-motion:reduce)'));
    ok(str_contains($reduced,'animation:none'),'the reduced-motion branch stops the animations');
    ok(str_contains($reduced,'.hlp-reveal{opacity:1'),'and shows every section');
    // The script only ever adds the class; nothing requires it to be present.
    ok(str_contains($js,"classList.add('is-in')"),'the script reveals a section when it arrives');
    ok(!str_contains($js,"classList.remove('is-in')"),'and never hides it again');
    ok(str_contains($js,"window.addEventListener('beforeprint'"),'printing reveals every section first');
}

echo "\ncards carry a hierarchy\n";
{
    ok(preg_match('~\.hlp-card__kicker~',$css)===1,'the card names its category');
    ok(preg_match('~\.hlp-card__title\{[^}]*font-size:17\.5px~',$css)===1,'the title leads the card');
    ok(preg_match('~\.hlp-card__desc\{[^}]*font-size:14\.5px~',$css)===1,'the description supports it');
    ok(preg_match('~\.hlp-card::after~',$css)===1,'a sheen sweeps the card on hover');
    ok(preg_match('~\.hlp-card:hover[^{]*\{[^}]*translateY\(-3px\)~',$css)===1,'the card lifts on hover');
    ok(substr_count($landing,'class="hlp-card__title"')===count($guides),'every card has a title');
    ok(substr_count($landing,'class="hlp-card__meta"')>=count($guides)-2,'almost every card states its size and date');
}

echo "\nsearch still answers over real content\n";
{
    $hits=render(static fn()=>help_page(0,'پایتون'));
    ok(str_contains($hits,'data-hlp-results'),'a query switches to the results view');
    ok(str_contains($hits,'hlp-card--result'),'results are cards');
    ok(!str_contains($hits,'hlp-cats'),'the rail is replaced, not stacked on top');
    $none=render(static fn()=>help_page(0,'zzzznotaword'));
    ok(str_contains($none,'hlp-empty'),'an empty query explains itself');
}

echo "\na guide page keeps its reading aids\n";
{
    $guide=help_guide('challenges');
    ok($guide!==null,'the challenges guide is published');
    $page=render(static fn()=>help_guide_page($guide,0));
    ok(substr_count($page,'<h1')===1,'the guide page has one h1');
    ok(str_contains($page,'data-hlp-prose'),'the prose is marked for the observer');
    ok(str_contains($page,'data-hlp-toc'),'the table of contents is present');
    ok(str_contains($page,'href="/dashboard/help/workspace-overview"')||str_contains($page,'hlp-card__link'),'related guides are offered');
    ok(str_contains($page,'hlp-crumbs'),'the breadcrumb is kept');
}

printf("\n%d passed, %d failed\n",$pass,$fail);
exit($fail===0 ? 0 : 1);
