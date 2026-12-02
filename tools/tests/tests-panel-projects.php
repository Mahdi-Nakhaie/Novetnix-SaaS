<?php
declare(strict_types=1);

/* Acceptance tests for the redesigned projects page in the learning panel.
 *
 * Every check reads the markup ws_index() actually renders against a throwaway
 * database, so the badges, figures and hooks the stylesheet and panel.js rely
 * on cannot drift away from the view without a failure here.
 */

define('ROOT', getenv('APP_ROOT') ?: '/var/www/noventix');
$db = getenv('PANEL_PROJECTS_DB') ?: '/tmp/nv-panel-projects/db.sqlite';
putenv('DB_DSN=sqlite:' . $db);
require ROOT.'/src/app.php';
require ROOT.'/src/views.php';
require ROOT.'/src/workspace_views.php';

$pass = 0;
$fail = 0;
function ok(bool $condition, string $label): void {
    global $pass, $fail;
    if ($condition) { $pass++; echo "  ok  $label\n"; }
    else { $fail++; echo "  FAIL $label\n"; }
}

db()->exec(file_get_contents(ROOT.'/database/schema.sqlite.sql'));

q('INSERT INTO users(name,phone) VALUES (?,?)', ['نمونه', '09991234567']);
$uid = (int)db()->lastInsertId();

// Two live workspaces (one already approved) and one in the recycle bin, so
// every state the page renders is exercised.
q("INSERT INTO courses(id,slug,title,description,status) VALUES (500,'panel-course','دوره','توضیح','published')");
q('INSERT INTO projects(id,user_id,catalog_index) VALUES (11,?,100)', [$uid]);
q('INSERT INTO projects(id,user_id,catalog_index) VALUES (12,?,101)', [$uid]);
q('INSERT INTO projects(id,user_id,catalog_index) VALUES (13,?,102)', [$uid]);
q("INSERT INTO project_workspaces(project_id,title,files_json,bytes,revision) VALUES (11,'میزکار اول','{}',3421,3)");
q("INSERT INTO project_workspaces(project_id,title,files_json,bytes,revision) VALUES (12,'میزکار دوم','{}',900,1)");
q("INSERT INTO project_workspaces(project_id,title,files_json,bytes,revision,deleted_at) VALUES (13,'حذف‌شده','{}',120,2,'2026-11-01 10:00:00')");
q('INSERT INTO workspace_runs(project_id,request_key,revision,entrypoint,snapshot_json,state) VALUES (12,?,1,?,?,?)', ['k1', 'main.py', '{}', 'succeeded']);
$run = (int)db()->lastInsertId();
q('INSERT INTO project_completions(user_id,learning_key,project_id,run_id,revision,snapshot_hash,assessment_version,xp) VALUES (?,?,12,?,1,?,?,80)', [$uid, PROJECTS[1]['key'], $run, 'h', 'v']);
$_SESSION['uid'] = $uid;

$me = q('SELECT * FROM users WHERE id=?', [$uid])->fetch();
ob_start();
ws_index($me);
$html = ob_get_clean();

echo "page structure\n";
{
    ok(str_contains($html, 'data-pn-projects'), 'the page carries the hook panel.js looks for');
    ok(str_contains($html, 'pn-projects__hero'), 'the hero is rendered');
    ok(!str_contains($html, 'pn-stage'), 'no decorative 3D object is rendered');
    ok(!str_contains($html, 'data-pn-stage'), 'nothing is exposed for a pointer tilt any more');
    ok(substr_count($html, 'pn-projects__kpi') >= 4, 'the figures are rendered');
}

echo "\nthe quick actions keep their own row\n";
{
    // The three controls: the new-project field, the create submit and the
    // catalogue link — still one form and one link, now under both columns.
    ok(substr_count($html, 'pn-projects__quick') === 1, 'the quick-action row is rendered once');
    $quickAt = strpos($html, 'pn-projects__quick');
    $formAt = strpos($html, 'action="/workspace/create"', $quickAt);
    $catalogAt = strpos($html, 'href="/projects"', $quickAt);
    ok($formAt !== false, 'the create form sits inside the quick row');
    ok($catalogAt !== false, 'the catalogue link sits in the same row');
    ok(substr_count($html, 'id="pn-new-project"') === 1, 'there is exactly one new-project field');
    ok(substr_count($html, '>ساخت پروژهٔ خالی<') === 1, 'there is exactly one create button');
    ok(substr_count($html, '>دیدن کاتالوگ پروژه‌ها<') === 1, 'there is exactly one catalogue link');
    $css = file_get_contents(ROOT.'/public/assets/panel.css');
    ok(str_contains($css, '.pn-projects__quick {'), 'the row has its own layout rule');
    ok(str_contains($css, 'grid-area: quick'), 'the row spans the hero as a second line');
}

echo "\nthe four figures are real\n";
{
    preg_match_all('/data-count="(\d+)"/', $html, $m);
    $counts = array_map('intval', $m[1] ?? []);
    // Two live workspaces, one approved, one deleted: the trash figure is real too.
    ok($counts === [2, 1, 80, 1], 'live, approved, XP and trash come from the database: ' . implode(',', $counts));
    ok(substr_count($html, 'pn-projects__kpi-icon') === 4, 'each figure carries an icon');
    $labels = ['پروژه‌های فعال', 'تمرین‌های تأییدشده', 'امتیاز تجربه', 'سطل بازیافت'];
    foreach ($labels as $label) ok(str_contains($html, '<dt>'.$label.'</dt>'), 'the figure is labelled: '.$label);
    ok(!str_contains($html, '>0 روز<'), 'no invented time-based figure is rendered');
}

echo "\ncards carry their own state\n";
{
    ok(substr_count($html, 'data-project data-state=') === 2, 'both live workspaces are rendered');
    ok(substr_count($html, 'pn-project__index') === 2, 'each card shows its catalogue number');
    ok(preg_match_all('/aria-label="شمارهٔ پروژه در کاتالوگ: [۰-۹]+"/u', $html) === 2, 'the catalogue number is described, not just coloured');
    ok(preg_match('/<article class="pn-project[^"]*" id="project-\d+" data-project data-state="[a-z]+" data-name="[^"]*" data-updated="\d+" data-search="[^"]*" style="--i:0"/', $html) === 1, 'the first card starts the stagger and carries the data the filter reads');
    ok(str_contains($html, 'pn-status pn-status--done">تأییدشده'), 'an approved project is marked as approved');
    ok(str_contains($html, 'pn-status pn-status--run">در جریان'), 'an open workspace is marked as in progress');
    ok(str_contains($html, '/dashboard/workspace/11'), 'every card links to its real workspace');
    ok(str_contains($html, '/project/100') || str_contains($html, '/project/0'), 'a catalogue project links to its guide');
}

echo "\nthe other sections still work\n";
{
    ok(str_contains($html, 'pn-projects__trash'), 'the recycle bin section is rendered');
    ok(str_contains($html, 'pn-trash__icon'), 'the bin opens with its own plate');
    ok(str_contains($html, 'pn-trash__count">۱ پروژه'), 'the bin states the real number of archived projects');
    ok(str_contains($html, 'pn-trash__note'), 'the bin explains what a permanent delete removes');
    ok(str_contains($html, 'pn-project is-trashed'), 'the archived project keeps its own card');
    ok(substr_count($html, '>حذف دائمی<') === 1, 'a permanent delete action is offered');
    ok(str_contains($html, 'pn-btn pn-btn--ghost pn-btn--danger"'), 'the delete action carries the danger style');
    ok(str_contains($html, 'data-confirm='), 'the delete action still asks before it runs');
    ok(substr_count($html, '>بازیابی پروژه<') === 1, 'restoring is offered once per archived project');
    // The catalogue picker was folded into the library section; the page must
    // still carry every catalogue card there.
    ok(substr_count($html, 'data-library-card') === count(PROJECTS), 'the catalogue library is rendered in full');
    ok(str_contains($html, '/workspace/create'), 'the create form still posts to the workspace endpoint');
    ok(str_contains($html, 'name="csrf"'), 'the create form still carries its CSRF token');
    ok(substr_count($html, 'pn-projects__grid') >= 2, 'more than one grid is rendered');
}

echo "\nnothing leaks or breaks\n";
{
    ok(!preg_match('/(Warning|Notice|Fatal error|Deprecated)/', $html), 'the render raises no PHP notice');
    ok(!str_contains($html, 'undefined'), 'no undefined value reaches the markup');
    $script = file_get_contents(ROOT.'/public/assets/panel.js');
    ok(str_contains($script, 'data-pn-projects'), 'panel.js targets the page hook');
    ok(!str_contains($script, 'data-pn-stage'), 'panel.js no longer tilts anything');
    ok(str_contains($script, 'data-count'), 'panel.js counts the figures up');
    $css = file_get_contents(ROOT.'/public/assets/panel.css');
    ok(str_contains($css, 'prefers-reduced-motion'), 'the stylesheet respects reduced motion');
    ok(str_contains($css, 'three.js') === false, 'no 3D library is referenced');
    ok(!str_contains($css, 'pn-stage'), 'the 3D styles are gone from the sheet');
    preg_match_all('/font-size:\s*(\.\d+)rem/', $css, $sizes);
    $tooSmall = array_filter($sizes[1] ?? [], fn(string $v): bool => (float)$v < 0.8125);
    ok($tooSmall === [], 'no panel text falls below 13px: ' . (implode(',', $tooSmall) ?: 'none'));
}

echo "\nthe card layout holds together\n";
{
    ok(substr_count($html, 'pn-project__tools') === 2, 'each live card draws its settings in one region');
    ok(str_contains($html, 'data-project data-state="done"'), 'the approved card keeps its state');
    $css = file_get_contents(ROOT.'/public/assets/panel.css');
    ok(preg_match('/\.pn-project__top \{[^}]*flex-wrap: nowrap/', $css) === 1, 'the card header never wraps');
    ok(preg_match('/\.pn-project__topic \{[^}]*text-overflow: ellipsis/', $css) === 1, 'a long topic shortens instead of pushing the status');
    ok(preg_match('/\.pn-project__meta \{[^}]*grid-template-columns: repeat\(2, minmax\(0, 1fr\)\)/', $css) === 1,
        'two figures share equal columns');
    ok(preg_match('/\.pn-project__meta:has\(> div:nth-child\(3\)\) \{[^}]*minmax\(0, 1\.48fr\)/', $css) === 1,
        'a three-figure card gives the date the widest column');
    ok(preg_match('/\.pn-project__foot \{[^}]*repeat\(auto-fit/', $css) === 1, 'the actions form equal columns');
    ok(preg_match('/\.pn-project h3 \{[^}]*min-height/', $css) === 1, 'the title reserves two lines');
}

echo "\nthe empty recycle bin still explains itself\n";
{
    q('UPDATE project_workspaces SET deleted_at=NULL WHERE project_id=13');
    ob_start(); ws_index($me); $emptyBin = ob_get_clean();
    ok(str_contains($emptyBin, 'pn-projects__trash is-empty'), 'the bin stays on the page when it is empty');
    ok(str_contains($emptyBin, 'pn-trash__empty'), 'an empty bin says so');
    ok(!str_contains($emptyBin, 'is-trashed'), 'an empty bin renders no archived card');
    q("UPDATE project_workspaces SET deleted_at='2026-11-01 10:00:00' WHERE project_id=13");
}

echo "\n----------------------------------------\n";
echo "$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
