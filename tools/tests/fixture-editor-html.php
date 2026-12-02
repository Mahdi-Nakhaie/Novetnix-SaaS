<?php
// Renders the real editor page markup to stdout so the front-end tests run
// against the shipped HTML instead of a hand-built copy of it.

define('ROOT', getenv('APP_ROOT') ?: '/var/www/noventix');
$db = getenv('FIXTURE_DB') ?: '/tmp/nt-fixture/db.sqlite';
putenv('DB_DSN=sqlite:' . $db);
if (!is_file($db)) { fwrite(STDERR,"fixture db missing: $db\n"); exit(2); }
require ROOT.'/src/app.php';
require ROOT.'/src/workspace_views.php';

$phone = getenv('FIXTURE_PHONE') ?: '09991110001';
$user = q('SELECT * FROM users WHERE phone=?',[$phone])->fetch();
if (!$user) {
    q('INSERT INTO users(name,phone) VALUES (?,?)',['fixture',$phone]);
    $uid=(int)db()->lastInsertId();
    q("INSERT INTO subscriptions(user_id,plan,status,starts_at,expires_at) VALUES (?,?,'active',?,?)",[$uid,'pro',gmdate('Y-m-d H:i:s',time()-60),gmdate('Y-m-d H:i:s',time()+86400)]);
    $user = q('SELECT * FROM users WHERE id=?',[$uid])->fetch();
}
$uid = (int)$user['id'];
// A challenge project renders the evaluation surface (the criteria, the runbar
// assessment button); a plain project renders the same page without it. The
// evaluation suite asks for the challenge shape explicitly rather than making
// every other suite carry it.
$challenge = getenv('FIXTURE_CHALLENGE') === '1';
$pid = 0;
if ($challenge) {
    // A Python challenge project, not a notebook one: this page is the code
    // editor's evaluation surface, and py-hello is the project whose criteria
    // the evaluation suite reads.
    $pid = (int)q('SELECT w.project_id FROM project_workspaces w JOIN projects p ON p.id=w.project_id WHERE p.user_id=? AND p.catalog_index>=112 AND w.deleted_at IS NULL LIMIT 1',[$uid])->fetchColumn();
    if (!$pid) $pid = ws_create($uid,0,PROJECTS[12]['title'],112,lp_starter(PROJECTS[12]));
} else {
    $pid = (int)q('SELECT w.project_id FROM project_workspaces w JOIN projects p ON p.id=w.project_id WHERE p.user_id=? AND p.catalog_index<100 AND w.deleted_at IS NULL LIMIT 1',[$uid])->fetchColumn();
    if (!$pid) $pid = ws_create($uid,0,'fixture project');
}

ob_start();
ws_editor($user,$pid);
$html = ob_get_clean();
echo $html;
