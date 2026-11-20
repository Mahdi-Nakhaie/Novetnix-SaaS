<?php
/* Renders the design-system specimen page to stdout for the front-end tests.
   The page is administrator-only, so this harness seeds an admin account and
   renders the same function the route calls. It never touches the live data:
   it requires a throwaway database path in FIXTURE_DB. */

define('ROOT', getenv('APP_ROOT') ?: '/var/www/noventix');
$db = getenv('FIXTURE_DB') ?: '';
if ($db === '') { fwrite(STDERR, "FIXTURE_DB is required\n"); exit(2); }
putenv('DB_DSN=sqlite:' . $db);
require ROOT.'/src/app.php';
require ROOT.'/src/design_system_views.php';

$phone = getenv('FIXTURE_ADMIN_PHONE') ?: '09990000001';
q('DELETE FROM users WHERE phone=?', [$phone]);
q("INSERT INTO users(name,phone,role) VALUES (?,?,'admin')", ['specimen', $phone]);
$_SESSION['uid'] = (int)db()->lastInsertId();

ob_start();
echo '<main class="panel-content nv-ds" data-ds-page><nav class="nv-ds__outline" data-ds-outline aria-label="فهرست بخش‌ها"></nav><div class="nv-stack">';
ds_showcase();
echo '</div></main>';
echo ob_get_clean();
