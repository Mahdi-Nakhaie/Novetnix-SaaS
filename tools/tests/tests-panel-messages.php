<?php
declare(strict_types=1);

/* Acceptance tests for the messages section inside the learning panel.
 *
 * The inbox and a thread are panel pages. Two failures are guarded here,
 * because both were real: the route closed the panel with the public footer
 * (which left the panel wrapper open and dropped the page under the panel
 * background), and the page rendered its own <main class="profile-page">
 * outside the panel's content region. The suite renders the views against a
 * throwaway database and checks the shell, the markup and the stylesheet.
 */

define('ROOT', getenv('APP_ROOT') ?: '/var/www/noventix');
$db = getenv('PANEL_MESSAGES_DB') ?: '/tmp/nv-panel-messages/db.sqlite';
putenv('DB_DSN=sqlite:' . $db);
require ROOT.'/src/app.php';
require ROOT.'/src/views.php';
require_once ROOT.'/src/message_views.php';

$pass = 0;
$fail = 0;
function ok(bool $condition, string $label): void {
    global $pass, $fail;
    if ($condition) { $pass++; echo "  ok  $label\n"; }
    else { $fail++; echo "  FAIL $label\n"; }
}
function render(callable $fn): string {
    ob_start();
    $fn();
    return (string) ob_get_clean();
}

db()->exec(file_get_contents(ROOT.'/database/schema.sqlite.sql'));

q('INSERT INTO users(name,phone) VALUES (?,?)', ['مهدی', '09991234567']);
$me = (int) db()->lastInsertId();
q('INSERT INTO users(name,phone) VALUES (?,?)', ['سارا', '09991234568']);
$peer = (int) db()->lastInsertId();
q('INSERT INTO direct_messages(sender_id,recipient_id,entity_hash,body,created_at) VALUES (?,?,?,?,?)',
  [$peer, $me, hash('sha256', 'probe-1'), 'سلام، وقت بخیر', gmdate('Y-m-d H:i:s', time() - 3600)]);

// The thread's compose form asks who is signed in; the suite plays that part.
$_SESSION['uid'] = $me;

$inbox = render(fn() => page_messages($me));
$thread = render(fn() => page_message_thread($me, $peer));

/* ---------------------------------------------------------------- shell */

$router = (string) file_get_contents(ROOT.'/src/router.php');
ok(str_contains($router, "page_messages((int)\$u['id']); foot_page(true);"),
    'the inbox route closes the panel with foot_page(true)');
ok(!str_contains($router, "page_messages((int)\$u['id']); foot_page();"),
    'the inbox route never writes the public footer into the panel');

/* --------------------------------------------------------------- markup */

ok(str_starts_with($inbox, '<main class="panel-content messages-page">'),
    'the inbox is the panel content region');
ok(str_contains($thread, '<main class="panel-content messages-page">'),
    'a thread is the panel content region');
ok(!str_contains($inbox, 'class="profile-page"'), 'the inbox drops the public page wrapper');
ok(!str_contains($thread, 'class="profile-page"'), 'a thread drops the public page wrapper');
ok(!str_contains($inbox, '<div class="container">'), 'the inbox no longer nests a public container');
ok(substr_count($inbox, '<main') === substr_count($inbox, '</main>'),
    'the inbox opens and closes exactly one main region');
ok(substr_count($thread, '<main') === substr_count($thread, '</main>'),
    'a thread opens and closes exactly one main region');
ok(str_contains($inbox, 'گفت‌وگوهای من'), 'the inbox keeps its heading');
ok(str_contains($thread, 'message-thread'), 'a thread keeps its message list');
ok(str_contains($thread, 'message-compose'), 'a thread keeps its compose form');

/* ------------------------------------------------------------ stylesheet */

$css = (string) file_get_contents(ROOT.'/public/assets/panel.css');
ok(str_contains($css, 'body.is-panel:not(.is-admin) .messages-page'),
    'the stylesheet styles the messages page inside the panel');
$block = $css;
$start = strpos($block, 'Messages inside the panel');
ok($start !== false, 'the messages block is present');
$block = $start === false ? '' : substr($block, $start);
foreach (['.messages-page .profile-hero', '.messages-page .profile-card', '.messages-page .thread-item', '.messages-page .message-bubble'] as $selector) {
    ok(str_contains($block, $selector), "the panel restyles {$selector}");
}
ok(str_contains($block, 'var(--pn-text-body)'), 'the messages type follows the panel scale');
ok(str_contains($block, 'var(--pn-surface)'), 'the messages cards use the panel surface');

printf("\n%d passed, %d failed\n", $pass, $fail);
exit($fail === 0 ? 0 : 1);
