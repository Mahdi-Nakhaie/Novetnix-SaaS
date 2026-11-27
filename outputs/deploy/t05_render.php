<?php
declare(strict_types=1);

// Renders the T05 hub page into fixtures the JavaScript suite can read, using
// the same views the site serves. Run on the server, where PHP lives:
//
//   php outputs/deploy/t05_render.php /var/www/noventix/tools/tests
//
// Two files are written: one for a Pro account (tag and category forms, notes
// and tasks) and one for a Free account (the locked organisation panel). The
// data is fixed so the fixtures are stable and the assertions can name it.

define('ROOT', getenv('APP_ROOT') ?: '/var/www/noventix');
$out = $argv[1] ?? '/tmp';
$db = tempnam(sys_get_temp_dir(), 't05').'.sqlite';
putenv('DB_DSN=sqlite:'.$db);
require ROOT.'/src/app.php';
require ROOT.'/src/views.php';
require ROOT.'/src/workspace_views.php';
require_once ROOT.'/src/project_productivity_views.php';

$schema = file_get_contents(ROOT.'/database/schema.sqlite.sql');
db()->exec($schema);
foreach (glob(ROOT.'/database/migrations/*.sqlite.sql') as $migration) {
    try { db()->exec(file_get_contents($migration)); }
    catch (PDOException $e) { if (!str_contains($e->getMessage(), 'duplicate column name')) throw $e; }
}

function seed_account(string $phone, bool $pro): array {
    q('INSERT INTO users(name,phone) VALUES (?,?)', ['نمونه', $phone]);
    $id = (int)db()->lastInsertId();
    if ($pro) q("INSERT INTO subscriptions(user_id,plan,status,starts_at,expires_at) VALUES (?,'pro','active',?,?)", [$id, gmdate('Y-m-d H:i:s', time()-60), gmdate('Y-m-d H:i:s', time()+86400)]);
    return q('SELECT * FROM users WHERE id=?', [$id])->fetch();
}

function build(array $user, bool $pro): int {
    $uid = (int)$user['id'];
    $rules = pp_organize_rules($user);
    $pid = ws_create($uid, 0, 'تحلیل فروش سه‌ماهه');
    if ($pro) {
        $category = project_category_create($uid, project_category_plan_rules($user), 'پروژه‌های آزاد', 'کارهای بیرون از دوره');
        q('UPDATE projects SET category_id=? WHERE id=? AND user_id=?', [$category, $pid, $uid]);
        $tag = pp_tag_create($uid, $rules, 'تحلیل داده', 'purple');
        pp_tag_set($uid, $rules, $pid, $tag, true);
        pp_tag_create($uid, $rules, 'داشبورد', 'gold');
    }
    pp_note_create($uid, $pid, 'تصمیم‌ها', 'داده‌ها را از CSV می‌خوانیم و ستون‌های خالی را حذف می‌کنیم.');
    pp_task_create($uid, $pid, ['title' => 'پاک‌سازی داده', 'description' => 'ستون‌های خالی حذف شوند', 'priority' => 'high', 'status' => 'open', 'due_at' => gmdate('Y-m-d', time() - 86400)]);
    pp_task_create($uid, $pid, ['title' => 'نمودار فروش', 'priority' => 'normal', 'status' => 'in_progress', 'due_at' => gmdate('Y-m-d', time() + 5 * 86400)]);
    $done = pp_task_create($uid, $pid, ['title' => 'دریافت داده', 'priority' => 'low', 'status' => 'done']);
    pp_task_update($uid, $done['id'], 1, ['title' => 'دریافت داده', 'description' => '', 'status' => 'done', 'priority' => 'low', 'due_at' => '']);
    return $pid;
}

$pro = seed_account('09996000001', true);
$free = seed_account('09996000002', false);
$proProject = build($pro, true);
$freeProject = build($free, false);

$_SESSION['uid'] = (int)$pro['id'];
ob_start(); pp_project_page($pro, pp_project_row((int)$pro['id'], $proProject)); $proHtml = ob_get_clean();
file_put_contents($out.'/productivity-fixture.html', $proHtml);

$_SESSION['uid'] = (int)$free['id'];
ob_start(); pp_project_page($free, pp_project_row((int)$free['id'], $freeProject)); $freeHtml = ob_get_clean();
file_put_contents($out.'/productivity-fixture-free.html', $freeHtml);

// The all-notes page, with the popup that edits them.
$_SESSION['uid'] = (int)$pro['id'];
ob_start(); pp_notes_page($pro, pp_project_row((int)$pro['id'], $proProject)); $notesHtml = ob_get_clean();
file_put_contents($out.'/productivity-notes.html', $notesHtml);

@unlink($db);
echo 'wrote '.strlen($proHtml).' bytes (pro), '.strlen($freeHtml).' bytes (free) and '.strlen($notesHtml).' bytes (notes) to '.$out."\n";
