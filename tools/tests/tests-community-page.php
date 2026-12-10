<?php
declare(strict_types=1);

/* Acceptance checks for the community landing page.
 *
 * The page is rendered from the real view function, so the checks cover the
 * markup a visitor receives: the hero and its two actions, the five purpose
 * rows, the six capability cards, the five-step rail and the closing
 * invitation. The most important rule — the landing is not a feed — is
 * checked by looking for the feed's own classes, not by trusting a comment.
 */

define('ROOT', getenv('APP_ROOT') ?: '/var/www/noventix');
putenv('DB_DSN=sqlite:'.(getenv('COMMUNITY_DB') ?: '/tmp/nv-community/db.sqlite'));
require ROOT.'/src/app.php';
require_once ROOT.'/src/views.php';
require_once ROOT.'/src/community_shared.php';
require_once ROOT.'/src/community_views.php';

$pass=0; $fail=0;
function ok(bool $c,string $l): void { global $pass,$fail; if ($c) { $pass++; echo "  ok  $l\n"; } else { $fail++; echo "  FAIL $l\n"; } }
function landing(bool $signedIn=false): string {
    return community_landing_view($signedIn);
}

db()->exec(file_get_contents(ROOT.'/database/schema.sqlite.sql'));

echo "the hero introduces the community and offers two ways in\n";
{
    $html=landing();
    ok(substr_count($html,'<h1')===1,'exactly one h1');
    ok(str_contains($html,'یادگیری وقتی عمیق‌تر می‌شود که'),'the hero states the promise');
    ok(str_contains($html,'<main class="lp cm-page">'),'the page is built on the landing surface');
    ok(str_contains($html,'class="lp-hero cm-hero"'),'the hero is the page\'s own section');
    ok(str_contains($html,'data-three-scene'),'the home page wireframe is mounted in the hero');
    ok(str_contains($html,'aria-hidden="true"><canvas'),'the scene is decorative and hidden from assistive tech');
    ok(str_contains($html,'class="lp-code cm-code"'),'the hero carries the code editor');
    ok(str_contains($html,'data-copy-code'),'the editor copy button has a real handler');
    ok(str_contains($html,'href="/community/feed">ورود به انجمن'),'the primary action opens the public feed');
    ok(str_contains($html,'href="#community-purpose">آشنایی با انجمن'),'the secondary action leads to the purpose section');
    ok(str_contains($html,'id="community-purpose"'),'the anchor target exists');
}

echo "\nthe landing renders no post, reply or feed\n";
{
    $html=landing(true);
    foreach (['class="post-card"','class="community-list"','class="community-feed-section"','heart-button','reply-form','community-compose','community/delete','community/react'] as $needle) {
        ok(!str_contains($html,$needle),'no feed markup: '.$needle);
    }
    ok(!str_contains($html,'community_posts'),'no post data is printed');
}

echo "\nnothing sits under the two hero buttons\n";
{
    $html=landing();
    ok(!str_contains($html,'cm-proof'),'the hero carries no badge list');
    ok(!str_contains($html,'lp-hero__proof'),'and no proof chips from the home page');
    foreach (['عضو تأییدشده','تکمیل پروژه','پرسش و پاسخ تخصصی','پروفایل مهارتی','گفت‌وگو با اعضا'] as $badge) {
        ok(!str_contains($html,$badge),'the badge is gone: '.$badge);
    }
    $css=(string)file_get_contents(ROOT.'/public/assets/community.css');
    ok(!str_contains($css,'.cm-proof'),'the stylesheet no longer styles a badge');
    $src=(string)file_get_contents(ROOT.'/src/community_views.php');
    ok(!str_contains($src,'$memberCount') && !str_contains($src,'$projectCount'),'the view takes no counters any more');
}

echo "\nthe purpose section names five kinds of exchange\n";
{
    $html=landing();
    ok(substr_count($html,'class="cm-purpose__item"')===5,'five purpose rows');
    foreach (['اشتراک تجربه‌های برنامه‌نویسی و هوش مصنوعی','پرسیدن سؤال و گرفتن پاسخ روشن','بحث و تبادل نظر دربارهٔ مسائل فنی','نمایش تجربه‌ها و دستاوردهای پروژه‌ای','یادگیری از تجربهٔ سایر اعضا'] as $topic) {
        ok(str_contains($html,$topic),'the topic is present: '.$topic);
    }
    ok(str_contains($html,'href="/learners"'),'the skill profiles page is linked');
}

echo "\nthe capability cards only name what the forum does\n";
{
    $html=landing();
    ok(substr_count($html,'class="cm-feature"')===6,'six capability cards');
    foreach (['انتشار پست','پرسیدن سؤال','پاسخ‌گویی و گفت‌وگو','دنبال کردن کاربران','مشاهدهٔ فعالیت اعضای موردعلاقه','تعامل با جامعهٔ تخصصی'] as $capability) {
        ok(str_contains($html,$capability),'the capability is present: '.$capability);
    }
    ok(substr_count($html,'class="cm-feature__icon"')===6,'each card carries an icon');
    ok(substr_count($html,'<svg viewBox="0 0 24 24"')===6,'the icons are inline SVG, not decorative glyphs');
}

echo "\nthe five steps read in order\n";
{
    $html=landing();
    ok(substr_count($html,'class="cm-timeline__item"')===5,'five steps');
    ok(str_contains($html,'<span class="cm-timeline__num" aria-hidden="true">۱</span>'),'the first step is numbered in Persian digits');
    ok(str_contains($html,'<span class="cm-timeline__num" aria-hidden="true">۵</span>'),'the last step is numbered in Persian digits');
    foreach (['ورود به انجمن','مشاهدهٔ گفتگوها و موضوعات','انتشار سؤال یا تجربه','تعامل با سایر اعضا','دنبال کردن افراد و یادگیری از فعالیت آن‌ها'] as $step) {
        ok(str_contains($html,$step),'the step is present: '.$step);
    }
}

echo "\nthe closing invitation routes to real destinations\n";
{
    $guest=landing(false);
    $member=landing(true);
    ok(str_contains($guest,'>ورود به انجمن ←</a>'),'a guest is invited into the forum');
    ok(str_contains($member,'>شروع یک گفت‌وگو ←</a>'),'a member is invited to start the conversation');
    ok(str_contains($member,'href="/dashboard/community/new"'),'and lands on the real composer');
    ok(str_contains($guest,'href="/community/feed"'),'a guest\'s invitation opens the public feed');
    ok(str_contains($guest,'href="/terms#community"'),'the rules link points at the community section of the terms');
}

echo "\nthe stylesheet keeps the motion and the responsive rules\n";
{
    $css=(string)file_get_contents(ROOT.'/public/assets/community.css');
    ok(str_contains($css,'.cm-hero > .lp__container'),'the hero keeps its own layout hook');
    ok(preg_match('~\.cm-hero > \.lp__container\{[^}]*background~',$css)!==1,'the hero paints no panel behind its content');
    ok(preg_match('~\.cm-hero > \.lp__container\{[^}]*box-shadow~',$css)!==1,'and casts no card shadow');
    ok(preg_match('~\.cm-hero > \.lp__container\{[^}]*border-radius~',$css)!==1,'and has no card frame');
    ok(preg_match('~\.cm-feature:hover,[^{]*\{[^}]*transform:\s*perspective~',$css)===1,'the cards tilt on hover');
    ok(str_contains($css,'@media (max-width: 980px)'),'the layout collapses for tablets');
    ok(str_contains($css,'@media (max-width: 640px)'),'the layout collapses for phones');
    ok(str_contains($css,'prefers-reduced-motion: reduce'),'motion can be turned off');
    ok(str_contains($css,'overflow-x: clip'),'the page cannot scroll sideways');
}

echo "\n".($fail===0 ? 'ALL PASS' : 'FAILURES: '.$fail)." ($pass passed)\n";
exit($fail===0 ? 0 : 1);
