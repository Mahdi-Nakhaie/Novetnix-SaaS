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
    ok(substr_count($html, 'pn-stage__plane ') === 3, 'the 3D stack has three layers');
    ok(str_contains($html, 'data-pn-stage'), 'the stack is exposed for the pointer tilt');
    ok(str_contains($html, 'aria-hidden="true"><div class="pn-stage"'), 'the 3D object is hidden from assistive technology');
}

echo "\nthe four figures are real\n";
{
    preg_match_all('/data-count="(\d+)"/', $html, $m);
    $counts = array_map('intval', $m[1] ?? []);
    // Two live workspaces, one approved, one deleted: the trash figure is real too.
    ok($counts === [2, 1, 80, 1], 'live, approved, XP and trash come from the database: ' . implode(',', $counts));
    ok(substr_count($html, 'pn-projects__kpi-icon') === 4, 'each figure carries an icon');
    $labels = ['پروژهٔ فعال', 'تمرین تأییدشده', 'امتیاز تجربه', 'در سطل بازیافت'];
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
    ok(str_contains($html, 'pn-projects__trash'), 'the recycle bin section is rendered when something is in it');
    ok(str_contains($html, 'pn-projects__picker'), 'the catalogue picker is rendered');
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
    ok(str_contains($script, 'data-pn-stage'), 'panel.js drives the 3D tilt');
    ok(str_contains($script, 'data-count'), 'panel.js counts the figures up');
    $css = file_get_contents(ROOT.'/public/assets/panel.css');
    ok(str_contains($css, 'prefers-reduced-motion'), 'the stylesheet respects reduced motion');
    ok(str_contains($css, 'perspective: 900px'), 'the 3D object uses CSS perspective, not WebGL');
    ok(str_contains($css, 'three.js') === false, 'no 3D library is referenced');
    preg_match_all('/font-size:\s*(\.\d+)rem/', $css, $sizes);
    $tooSmall = array_filter($sizes[1] ?? [], fn(string $v): bool => (float)$v < 0.8125);
    ok($tooSmall === [], 'no panel text falls below 13px: ' . (implode(',', $tooSmall) ?: 'none'));
}

echo "\n----------------------------------------\n";
echo "$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
