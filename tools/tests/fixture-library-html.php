<?php
// Renders the library section exactly as the Projects page does, so the
// front-end test can run the shipped library.js against the real markup rather
// than a hand-built copy of it.

define('ROOT', getenv('APP_ROOT') ?: '/var/www/noventix');
$db = getenv('FIXTURE_DB') ?: '/tmp/nt-fixture/db.sqlite';
putenv('DB_DSN=sqlite:' . $db);
if (!is_file($db)) { fwrite(STDERR, "fixture db missing: $db\n"); exit(2); }
require ROOT.'/src/app.php';
require ROOT.'/src/views.php';
require ROOT.'/src/workspace_views.php';

$phone = getenv('FIXTURE_PHONE') ?: '09991110002';
$user = q('SELECT * FROM users WHERE phone=?', [$phone])->fetch();
if (!$user) {
    q('INSERT INTO users(name,phone) VALUES (?,?)', ['fixture', $phone]);
    $uid = (int)db()->lastInsertId();
    q("INSERT INTO subscriptions(user_id,plan,status,starts_at,expires_at) VALUES (?,?,'active',?,?)",
        [$uid, 'pro', gmdate('Y-m-d H:i:s', time() - 60), gmdate('Y-m-d H:i:s', time() + 86400)]);
    $user = q('SELECT * FROM users WHERE id=?', [$uid])->fetch();
}
// One saved project, so the fixture contains both card states: the save form on
// the catalogue entries and the open link plus remove form on the held one.
if (getenv('FIXTURE_SAVE') !== '0') ws_create((int)$user['id'], 0, PROJECTS[2]['title'], 102, lp_starter(PROJECTS[2]));

ob_start();
ws_library($user);
$html = (string)ob_get_clean();
echo $html, "\n";
