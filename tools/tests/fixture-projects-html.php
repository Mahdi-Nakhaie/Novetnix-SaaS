<?php
// Renders the whole Projects page exactly as ws_index() ships it, so the
// front-end tests (panel.js filtering, the plan-limit dialog) run against the
// real markup instead of a hand-built copy.
//
//   APP_ROOT=/var/www/noventix PHP_FIXTURE_DB=/tmp/nt-projects/db.sqlite \
//     php tools/tests/fixture-projects-html.php > tools/tests/projects-fixture.html
//
// The database is a throwaway built from database/schema.sqlite.sql; the rows
// below cover every card state the page can render.

define('ROOT', getenv('APP_ROOT') ?: '/var/www/noventix');
$db = getenv('PHP_FIXTURE_DB') ?: '/tmp/nt-projects/db.sqlite';
putenv('DB_DSN=sqlite:' . $db);
if (!is_file($db)) { fwrite(STDERR, "fixture db missing: $db\n"); exit(2); }
require ROOT.'/src/app.php';
require ROOT.'/src/views.php';
require ROOT.'/src/workspace_views.php';

$user = q('SELECT * FROM users ORDER BY id LIMIT 1')->fetch();
if (!$user) {
    // One pro account with four workspaces: two open, one approved and one in
    // the recycle bin, so the fixture carries every card state.
    q('INSERT INTO users(name,phone) VALUES (?,?)', ['fixture', '09991110003']);
    $uid = (int)db()->lastInsertId();
    q("INSERT INTO subscriptions(user_id,plan,status,starts_at,expires_at) VALUES (?,?,'active',?,?)",
        [$uid, 'pro', gmdate('Y-m-d H:i:s', time() - 60), gmdate('Y-m-d H:i:s', time() + 86400)]);
    q("INSERT INTO projects(id,user_id,catalog_index) VALUES (101,?,100)", [$uid]);
    q("INSERT INTO projects(id,user_id,catalog_index) VALUES (102,?,101)", [$uid]);
    q("INSERT INTO projects(id,user_id,catalog_index) VALUES (103,?,102)", [$uid]);
    q("INSERT INTO projects(id,user_id,catalog_index) VALUES (104,?,103)", [$uid]);
    q("INSERT INTO project_workspaces(project_id,title,files_json,bytes,revision) VALUES (101,'تحلیل فروش با پایتون','{}',3421,3)");
    q("INSERT INTO project_workspaces(project_id,title,files_json,bytes,revision) VALUES (102,'پیش‌بینی قیمت خانه','{}',900,1)");
    q("INSERT INTO project_workspaces(project_id,title,files_json,bytes,revision) VALUES (103,'دسته‌بندی تصاویر','{}',1500,2)");
    q("INSERT INTO project_workspaces(project_id,title,files_json,bytes,revision,deleted_at) VALUES (104,'پروژهٔ قدیمی','{}',120,4,'2026-11-01 10:00:00')");
    q('INSERT INTO workspace_runs(project_id,request_key,revision,entrypoint,snapshot_json,state) VALUES (103,?,2,?,?,?)', ['fx', 'main.py', '{}', 'succeeded']);
    $run = (int)db()->lastInsertId();
    q('INSERT INTO project_completions(user_id,learning_key,project_id,run_id,revision,snapshot_hash,assessment_version,xp) VALUES (?,?,103,?,2,?,?,80)', [$uid, PROJECTS[2]['key'], $run, 'h', 'v']);
    $user = q('SELECT * FROM users WHERE id=?', [$uid])->fetch();
}
$_SESSION['uid'] = (int)$user['id'];
ob_start();
ws_index($user);
echo (string)ob_get_clean(), "\n";
