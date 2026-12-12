<?php
declare(strict_types=1);

/* The workspace foundation page: the one place the new frontend is mounted.
 *
 * These cases boot the application on a throwaway database and render the page
 * the router renders, then read what PHP actually emitted — the mount node, the
 * bootstrap JSON, the CSRF token it carries, and the ownership check that
 * decides whether a project id is even accepted. No browser is involved: this is
 * the server's half of the contract, which is the half a later task must not
 * break.
 *
 * Run through tools/tests/run.sh, which supplies a fresh SQLite database.
 */

define('ROOT', getenv('APP_ROOT') ?: '/var/www/noventix');
putenv('DB_DSN=sqlite:'.(getenv('FOUNDATION_DB') ?: '/tmp/nv-foundation/db.sqlite'));
require ROOT.'/src/app.php';
require ROOT.'/src/workspace_assets.php';
require ROOT.'/src/workspace_foundation.php';

$pass = 0; $fail = 0;
function ok(bool $condition, string $label): void {
    global $pass, $fail;
    if ($condition) { $pass++; echo "  ok  $label\n"; }
    else { $fail++; echo "  FAIL $label\n"; }
}

function foundation_user(string $phone, string $plan='pro'): array {
    q('INSERT INTO users(name,phone) VALUES (?,?)', ['fixture', $phone]);
    $id = (int)db()->lastInsertId();
    q("INSERT INTO subscriptions(user_id,plan,status,starts_at,expires_at) VALUES (?,?,'active',?,?)",
        [$id, $plan, gmdate('Y-m-d H:i:s', time() - 60), gmdate('Y-m-d H:i:s', time() + 86400)]);
    return q('SELECT * FROM users WHERE id=?', [$id])->fetch();
}

/** Renders the page the way the route does, with a fixed nonce. */
function render_foundation(array $user, int $projectId, string $view = 'foundation'): string {
    $GLOBALS['seoNonce'] = 'test-nonce-value';
    ob_start();
    ws_foundation_page($user, $projectId, $view);
    return (string)ob_get_clean();
}

/** Reads the bootstrap back out of the attribute, as the browser would. */
function read_bootstrap(string $html): ?array {
    if (preg_match('~<div id="ws-root" data-ws-bootstrap="([^"]*)"~', $html, $m) !== 1) return null;
    $decoded = html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $parsed = json_decode($decoded, true, 32);
    return is_array($parsed) ? $parsed : null;
}

$owner = foundation_user('09990000101');
$other = foundation_user('09990000102');
$ownerId = (int)$owner['id'];

// --- The mount node -------------------------------------------------------
$html = render_foundation($owner, 0);
ok(str_contains($html, 'id="ws-root"'), 'the page renders the mount node the entry looks for');
ok(str_contains($html, 'data-ws-bootstrap="'), 'the mount node carries its bootstrap');
ok(!str_contains($html, '<script'), 'the page body carries no script: the bundle comes from the head');
ok(str_contains($html, 'wsf-fallback'), 'a reader sees something before the bundle runs');

$bootstrap = read_bootstrap($html);
ok(is_array($bootstrap), 'the bootstrap is valid JSON once the attribute is decoded');

if (is_array($bootstrap)) {
    $expected = ['view','projectId','csrf','nonce','plan','capabilities','editor','limits','assetBase'];
    ok(array_keys($bootstrap) === $expected, 'the bootstrap carries exactly the agreed keys');
    ok($bootstrap['view'] === 'foundation', 'the infrastructure page asks for the foundation view');
    ok($bootstrap['projectId'] === null, 'without a project the id is null, not zero');
    ok($bootstrap['nonce'] === 'test-nonce-value', 'the request nonce is handed to the client');
    ok($bootstrap['csrf'] === csrf(), 'the CSRF token is the session token, not a copy');
    ok($bootstrap['assetBase'] === WS_APP_PUBLIC_DIR.'/', 'the asset base is the one directory the build uses');
    ok(is_string($bootstrap['plan']) && $bootstrap['plan'] !== '', 'the plan is reported');
    // `editor` is a plan level, not a flag; the rest are booleans.
    ok(is_string($bootstrap['capabilities']['editor'] ?? null), 'capability editor is a level string');
    foreach (['terminal','execution','history','multi_file','versions'] as $capability) {
        ok(is_bool($bootstrap['capabilities'][$capability] ?? null), 'capability '.$capability.' is a boolean');
    }
    ok(in_array('tier', array_keys($bootstrap['editor']), true), 'the editor tier travels with the bootstrap');
    ok(isset($bootstrap['limits']['file'], $bootstrap['limits']['project']), 'the file ceilings travel with the bootstrap');
    // Nothing that would be a leak if the page were cached, logged or shared.
    $serialised = json_encode($bootstrap, JSON_THROW_ON_ERROR);
    ok(!str_contains($serialised, 'password'), 'the bootstrap carries no password field');
    ok(!str_contains($serialised, 'session_id'), 'the bootstrap carries no session id');
    ok(!str_contains($serialised, 'PHPSESSID'), 'the bootstrap names no session cookie');
}

// --- Ownership ------------------------------------------------------------
$ownedId = ws_create($ownerId, 0, 'foundation fixture');
ok(ws_foundation_owned_project($ownerId, $ownedId) === $ownedId, 'the owner reaches their own project');
ok(ws_foundation_owned_project((int)$other['id'], $ownedId) === 0, "another account's project is refused");
ok(ws_foundation_owned_project($ownerId, 0) === 0, 'no id means no project');
ok(ws_foundation_owned_project($ownerId, 999999) === 0, 'an id that does not exist is refused');

$htmlWithProject = render_foundation($owner, $ownedId);
$withProject = read_bootstrap($htmlWithProject);
ok(is_array($withProject) && $withProject['projectId'] === $ownedId, 'an owned project id reaches the client');
ok(str_contains($htmlWithProject, 'id="ws-root"'), 'the page still renders with a project');

// --- The design sheet -----------------------------------------------------
$showcaseHtml = render_foundation($owner, 0, 'showcase');
$showcase = read_bootstrap($showcaseHtml);
ok(is_array($showcase) && $showcase['view'] === 'showcase', 'the design sheet asks for the showcase view');
ok(str_contains($showcaseHtml, 'id="ws-root"'), 'the design sheet mounts on the same node');
ok(str_contains($showcaseHtml, 'data-ws-bootstrap='), 'and carries the same bootstrap shape');
if (is_array($showcase)) {
    ok(array_keys($showcase) === $expected, 'both views share one payload shape');
}

// --- The workspace shell --------------------------------------------------
$shellHtml = render_foundation($owner, $ownedId, 'shell');
$shell = read_bootstrap($shellHtml);
ok(is_array($shell) && $shell['view'] === 'shell', 'the shell asks for the shell view');
ok(is_array($shell) && $shell['projectId'] === $ownedId, 'the shell carries the owned project');
ok(str_contains($shellHtml, 'id="ws-root"'), 'the shell mounts on the same node as the other surfaces');
if (is_array($shell)) {
    ok(array_keys($shell) === $expected, 'the shell uses the same bootstrap contract');
    ok($shell['csrf'] === csrf(), 'the shell carries the session CSRF token');
}

// An archived project is not a live project, so it must not be accepted here
// even though the row still exists.
ws_archive($ownerId, $ownedId, (int)q('SELECT revision FROM project_workspaces WHERE project_id=?', [$ownedId])->fetchColumn());
ok(ws_foundation_owned_project($ownerId, $ownedId) === 0, 'an archived project is not accepted');

// --- What the page must never do -----------------------------------------
$views = (string)file_get_contents(ROOT.'/src/views.php');
$router = (string)file_get_contents(ROOT.'/src/router.php');
$index = (string)file_get_contents(ROOT.'/public/index.php');
// The three surfaces share one bundle, attached by an explicit list rather than
// by a prefix, so no other page can pick it up.
ok(str_contains($views, "in_array(\$path,['dashboard/workspace-foundation','dashboard/workspace-foundation/showcase','dashboard/workspace-shell'],true) ? ws_app_head_tags()"),
    'the app assets are attached to the three app routes and nothing else');
ok(str_contains($router, "dashboard/workspace-foundation"), 'the route is registered');
ok(str_contains($router, "dashboard/workspace-foundation/showcase"), 'the design sheet has its own path under the same route');
ok(str_contains($router, "\$view==='showcase' ? require_admin() : require_user()"), 'the design sheet uses the existing admin guard, not a new one');
ok(str_contains($router, "dashboard/workspace-shell"), 'the shell has its own route under the same guard block');
ok(str_contains($router, "in_array(\$path,['dashboard/workspace-foundation','dashboard/workspace-foundation/showcase','dashboard/workspace-shell'],true)"),
    'all three surfaces are resolved by one guard block');
// The legacy editor route is still registered and untouched by this block.
ok(str_contains($router, "\$path==='dashboard/workspace' || preg_match"), 'the legacy workspace route is still served');
ok(str_contains($router, 'page_not_found()'), 'an unknown project answers with the site 404, not JSON');
ok(!str_contains($index, "style-src 'self' 'unsafe-inline'"), 'no inline style allowance was introduced');
ok(!str_contains($index, 'unsafe-eval'), 'no eval allowance was introduced');
// The policy is one expression with one scoped addition. The behaviour itself is
// proved over HTTP after deploy; what is checked here is that the source has not
// grown a second policy or a second nonce generator.
ok(substr_count($index, 'Content-Security-Policy') === 1, 'the policy is emitted once, not duplicated per route');
// The nonce is scoped to the two test routes and to nothing else.
ok(preg_match("~\\$styleNonce=.*dashboard/workspace-foundation.*dashboard/workspace-foundation/showcase.*\\?~", $index) === 1,
    'the style nonce is scoped to the app routes only');
ok(str_contains($index, "style-src 'self'\".\$styleNonce"), 'the scoped nonce is interpolated into style-src, not bolted on');
ok(substr_count($index, 'random_bytes(18)') === 1, 'the nonce is still generated once per response');

echo "\n".($fail === 0 ? 'workspace-foundation: '.$pass." passed, 0 failed\n" : 'workspace-foundation: '.$pass." passed, ".$fail." failed\n");
exit($fail === 0 ? 0 : 1);
