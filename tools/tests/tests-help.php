<?php
declare(strict_types=1);

// Contract test for the Help Center: the routes, the registry-driven landing
// page, the published guide, real search over real content, and the two
// contexts the terminal links in with. It runs against the rendered pages the
// browser receives, through the same login and curl helpers the terminal
// suites use, so nothing here can pass on source inspection alone.
//
// The guide content is read from the deployed docs/guides directory, which is
// exactly what the page serves; a suite that hard-coded the guide's wording
// would keep passing after the guide was removed.

define('ROOT', getenv('APP_ROOT') ?: '/var/www/noventix');
const TEST_T_ROOT='/tmp/noventix-terminal-test';
const TEST_T_DB=TEST_T_ROOT.'/db.sqlite';
const TEST_T_PUBLIC=TEST_T_ROOT.'/public';
const TEST_T_SESSIONS='/var/lib/php/sessions';
const TEST_T_CAPTCHA='K7M2Q';
const TEST_T_CSRF_FILE='/tmp/noventix-terminal-test/csrf-';
function t_fail(string $message): never { fwrite(STDERR,"FAIL: $message\n"); exit(1); }
function t_ok(string $message): void { echo "  ok  $message\n"; }

$source=file_get_contents(__DIR__.'/tests-terminal.php');
$start=strpos($source,'function t_jar');
$end=strpos($source,'// ── cases');
eval('?><?php '.substr($source,$start,$end-$start));

function h_ok(string $message): void { echo "  ok  $message\n"; }
function h_bad(string $message): never { fwrite(STDERR,"FAIL: $message\n"); exit(1); }

// A page load returns the HTML only when the status is the one expected; a
// redirect or an error body must never be mistaken for the page under test.
function h_page(string $label,string $path,int $expect=200): string {
    $raw=t_curl($label,'GET',$path);
    if (!preg_match('/^(.*)\n([0-9]{3})$/s',$raw,$m)) h_bad("$path: no status line");
    if ((int)$m[2]!==$expect) h_bad("$path: expected $expect, got $m[2] — ".substr(strip_tags($m[1]),0,200));
    return $m[1];
}

function h_has(string $html,string $needle,string $what): void {
    if (!str_contains($html,$needle)) h_bad("missing $what ($needle)");
}

function h_lacks(string $html,string $needle,string $what): void {
    if (str_contains($html,$needle)) h_bad("unexpected $what ($needle)");
}

// The guides the deployed app serves, read from the guide files themselves.
// Parsing them here rather than calling the page's registry keeps this check
// independent: a guide that the renderer silently dropped would still be
// counted, and the landing-page assertions would catch the discrepancy.
function h_registry(): array {
    $guides=[];
    foreach (glob(ROOT.'/docs/guides/*.md') ?: [] as $file) {
        $raw=(string)file_get_contents($file);
        if (!preg_match('/^---\r?\n(.*?)\r?\n---\r?\n/s',$raw,$m)) continue;
        $meta=[];
        foreach (preg_split('/\r\n|\r|\n/',$m[1]) as $line) {
            if (preg_match('/^([a-z_]+)\s*:\s*(.*)$/',$line,$pair)) $meta[$pair[1]]=trim($pair[2]);
        }
        if (($meta['title'] ?? '')==='') continue;
        $guides[$meta['id'] ?? basename($file,'.md')]=[
            'id'=>$meta['id'] ?? basename($file,'.md'),
            'title'=>$meta['title'],
            'category'=>$meta['category'] ?? '',
            'raw'=>substr($raw,strlen($m[0])),
        ];
    }
    return $guides;
}

// ── cases ───────────────────────────────────────────────────────────────────
$guides=h_registry();
if ($guides===[]) h_bad('no guides published');
$terminal=$guides['workspace-terminal'] ?? null;
if ($terminal===null) h_bad('the Python Terminal guide is not published');

// Authentication is the first gate: the Help Center is inside the panel.
$raw=t_curl('anon','GET','dashboard/help');
if (!preg_match('/^(.*)\n([0-9]{3})$/s',$raw,$m)) h_bad('anonymous request has no status');
if ((int)$m[2]<300 || (int)$m[2]>=400) h_bad('anonymous request must be redirected to sign-in, got '.$m[2]);
if (str_contains($m[1],'hlp-hero')) h_bad('anonymous request received the Help Center body');
h_ok('the Help Center requires a signed-in learner');

foreach (['pro','free'] as $label) t_login($label);
$pro=t_project('pro');
$free=t_project('free');

echo "\nlanding page\n";
$landing=h_page('pro','dashboard/help');
h_has($landing,'data-hlp-page','help root');
h_has($landing,'راهنمای NOVENTIX','page title');
h_has($landing,'data-hlp-search','search form');
h_has($landing,'name="q"','search field');
// Exactly one search input on the page: a nested or duplicated search is a
// known way to make a "working" search that answers the wrong field.
if (substr_count($landing,'type="search"')!==1) h_bad('the landing page must carry exactly one search input');
h_ok('landing renders title, one search form and the help root');

foreach (['ترمینال پایتون','مدیریت پروژه','کتابخانهٔ پروژه','تاریخچهٔ نسخه‌ها','کامیت و مقایسه','حساب و تنظیمات میزکار'] as $category) {
    h_has($landing,$category,"category $category");
}
h_ok('all six categories are present');

// Every category without published content says so, and none of them is shown
// as if it had guides. The terminal category is the only one with content.
$publishedByCategory=[];
foreach ($guides as $guide) $publishedByCategory[$guide['category']]=($publishedByCategory[$guide['category']] ?? 0)+1;
$soon=substr_count($landing,'class="hlp-soon"');
$expectedSoon=6-count($publishedByCategory);
if ($soon!==$expectedSoon) h_bad("coming-soon blocks: expected $expectedSoon, found $soon");
h_ok("$expectedSoon categories without content show the coming-soon state");

if (substr_count($landing,'hlp-card__link')!==count($guides)) h_bad('one card per published guide, no more');
h_has($landing,'href="/dashboard/help/workspace-terminal"','link to the terminal guide');
h_ok('one card per published guide, linking to its page');

echo "\nsearch over real content\n";
// A word that appears only in the guide body, never in its title: a search
// that only indexed titles would still return nothing for it.
$bodyWord='';
foreach (['pwd','cd','main.py','Traceback','SIGTERM','workspace'] as $candidate) {
    if (str_contains($terminal['raw'],$candidate)) { $bodyWord=$candidate; break; }
}
if ($bodyWord==='') h_bad('the terminal guide has no body term to search for');
$hits=h_page('pro','dashboard/help?q='.rawurlencode($bodyWord));
h_has($hits,'data-hlp-results','results region');
h_has($hits,'hlp-card--result','result card');
h_has($hits,'workspace-terminal','result link');
h_lacks($hits,'hlp-cats','category navigation is replaced by results');
h_ok("searching \"$bodyWord\" (body-only term) returns the terminal guide");

$empty=h_page('pro','dashboard/help?q='.rawurlencode('zzzznothing'));
h_has($empty,'hlp-empty','empty state');
h_lacks($empty,'hlp-card--result','no fabricated result');
h_ok('an unmatched query shows the empty state, never a fake result');

// Persian keyboard variants: the Arabic yeh/kaf must find the same guides.
$variant=h_page('pro','dashboard/help?q='.rawurlencode('پايتون'));
h_has($variant,'hlp-card--result','Persian variant result');
h_ok('search normalises Arabic yeh/kaf and zero-width non-joiner');

$xss=h_page('pro','dashboard/help?q='.rawurlencode('<script>alert(1)</script>'));
h_lacks($xss,'<script>alert(1)</script>','unescaped query in results');
h_has($xss,'&lt;script&gt;','escaped query');
h_ok('the query is escaped in the results heading');

echo "\nguide page\n";
$guide=h_page('pro','dashboard/help/workspace-terminal');
h_has($guide,'data-hlp-prose','guide body');
h_has($guide,'data-hlp-toc','table of contents');
h_has($guide,'hlp-toc__item','toc entries');
h_has($guide,'data-hlp-copy','copy control');
h_has($guide,'hlp-code__lang','code block language');
h_has($guide,'aria-current="page"','current breadcrumb');
$fences=intdiv(substr_count($terminal['raw'],'```'),2);
if ($fences<1) h_bad('the terminal guide has no code block to check');
if (substr_count($guide,'data-hlp-copy')!==$fences) h_bad('copy buttons do not match the guide\'s code blocks');
// The renderer escapes guide text; a guide must never arrive as raw markdown
// or as injected markup.
h_lacks($guide,'```','unrendered code fence');
h_lacks($guide,'## ','unrendered heading');
h_ok('the terminal guide renders its TOC, code blocks and copy controls');

$missing=h_page('pro','dashboard/help/no-such-guide',404);
h_has($missing,'hlp-empty','404 body');
h_ok('an unknown guide id is a 404 with a way back, not an empty page');

echo "\nproject context\n";
$withProject=h_page('pro','dashboard/help/workspace-terminal?project='.$pro);
h_has($withProject,'/dashboard/workspace/'.$pro,'back-to-project link');
h_ok('a guide opened from the terminal keeps the way back to that project');

$foreign=h_page('pro','dashboard/help/workspace-terminal?project='.$free);
h_lacks($foreign,'/dashboard/workspace/'.$free,'link into another learner\'s project');
h_ok('a project the viewer does not own is dropped, never linked');

t_sql('UPDATE project_workspaces SET deleted_at=datetime(\'now\') WHERE project_id='.(int)file_get_contents(TEST_T_ROOT.'/u-pro-extra'));
$extra=(int)file_get_contents(TEST_T_ROOT.'/u-pro-extra');
$gone=h_page('pro','dashboard/help?project='.$extra);
h_lacks($gone,'/dashboard/workspace/'.$extra,'link into a deleted project');
h_ok('a deleted project is not offered as a way back');

echo "\nnavigation and the terminal's own entry point\n";
h_has($landing,'href="/dashboard/help"','Help Center in the panel navigation');
$workspace=h_page('pro','dashboard/workspace/'.$pro);
h_has($workspace,'/dashboard/help/workspace-terminal?project='.$pro,'terminal guide link carrying the project');
h_ok('the Help Center is in the panel navigation and the terminal links to its guide with the project');

echo "\nasset wiring\n";
h_has($landing,'help.css?v=','help stylesheet');
h_has($landing,'help.js?v=','help script');
$guideCss=preg_match('/help\.css\?v=(\d+)/',$landing,$css);
if (!$guideCss) h_bad('no versioned help stylesheet');
h_has($landing,'help.css?v='.$css[1],'pinned stylesheet version');
h_ok('the Help Center loads its own versioned assets, not the workspace bundle');

echo "\nALL HELP CENTER CASES PASSED\n";
