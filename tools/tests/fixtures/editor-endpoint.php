<?php
declare(strict_types=1);

/* A single editor request, run in its own process.
 *
 * Every workspace endpoint answers with ws_reply(), which echoes JSON and calls
 * exit, so an HTTP status or body cannot be observed in-process. This child is
 * invoked by tests-editor-capabilities.php with a base64 JSON spec and goes
 * through ws_get()/ws_post() — the same dispatch a web request uses, including
 * the mapping from a refused capability to its 403 answer — with the fixture
 * account signed in through $_SESSION.
 *
 * Spec: {"uid":int, "method":"GET"|"POST", "path":"workspace/…",
 *        "get":{…}, "post":{…}}
 * method "RENDER" prints the editor page markup for "uid" and "id" instead of
 * dispatching a request: the same ws_editor() the browser gets, so the suite
 * can check what each plan is actually served.
 * The handler's own reply is printed unchanged; anything this file prints is
 * only a harness failure, so a malformed spec can never look like a reply.
 */

define('ROOT', getenv('APP_ROOT') ?: '/var/www/noventix');
require ROOT.'/src/app.php';

$spec = json_decode(base64_decode((string)($argv[1] ?? '')), true);
if (!is_array($spec)) { echo json_encode(['harness' => 'bad-spec']); exit(3); }
$_SESSION = ['uid' => (int)$spec['uid'], 'csrf' => 'test-token'];
$_GET = is_array($spec['get'] ?? null) ? $spec['get'] : [];
$_POST = is_array($spec['post'] ?? null) ? $spec['post'] : [];
try {
    if (($spec['method'] ?? 'GET') === 'RENDER') {
        require_once ROOT.'/src/workspace_views.php';
        $user = q('SELECT * FROM users WHERE id=?', [(int)$spec['uid']])->fetch();
        if (!$user) { echo json_encode(['harness' => 'missing-user']); exit(0); }
        ws_editor($user, (int)$spec['id']);
        exit(0);
    }
    if (($spec['method'] ?? 'GET') === 'POST') ws_post((string)$spec['path']);
    else ws_get((string)$spec['path']);
    echo json_encode(['harness' => 'handler returned without replying']);
} catch (Throwable $e) {
    echo json_encode(['harness' => get_class($e), 'message' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
}
