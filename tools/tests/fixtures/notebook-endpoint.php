<?php
declare(strict_types=1);

/* A single notebook request, run in its own process.
 *
 * Every workspace endpoint answers with ws_reply(), which echoes JSON and calls
 * exit, so a status or a body cannot be observed in-process. This child is
 * invoked by tests-notebook.php with a base64 JSON spec and goes through
 * ws_get()/ws_post() — the same dispatch a web request uses — with the fixture
 * account signed in through $_SESSION.
 *
 * Spec: {"uid":int, "method":"GET"|"POST", "path":"workspace/…",
 *        "get":{…}, "post":{…}}
 * method "RENDER" prints the editor page markup for "uid" and "id": the same
 * ws_editor() the browser is served, so the suite can check the notebook
 * controls are rendered and wired.
 * The handler's own reply is printed unchanged; anything this file prints is
 * only a harness failure, so a malformed spec can never look like a reply.
 */

define('ROOT', getenv('APP_ROOT') ?: '/var/www/noventix');
require ROOT.'/src/app.php';

$spec = json_decode(base64_decode((string)($argv[1] ?? '')), true);
if (!is_array($spec)) { echo json_encode(['harness' => 'bad-spec']); exit(3); }
$_SESSION = ['uid' => (int)$spec['uid'], 'csrf' => 'test-token'];
// A reply carries a status as well as a body, and the handler exits before
// either can be read — so the body is buffered and handed back with the code
// http_response_code() holds, in one JSON envelope. The body itself is exactly
// what ws_reply() wrote; the envelope only carries the status next to it.
if (($spec['method'] ?? 'GET') !== 'RENDER') {
    ob_start();
    register_shutdown_function(static function (): void {
        $body = '';
        while (ob_get_level() > 0) $body = (string)ob_get_clean().$body;
        $status = http_response_code();
        fwrite(STDOUT, json_encode(['status' => is_int($status) ? $status : 0, 'body' => $body], JSON_INVALID_UTF8_SUBSTITUTE));
    });
}
// A request is text on the wire: query values and form fields both arrive as
// strings, which is what the handlers check. Decoding JSON would hand a number
// straight to them and fail a check no real request can fail, so the values are
// stringified here, exactly as PHP parses a request. A nested value is left as
// it is, so a deliberately malformed body still reaches the handler malformed.
function wire_fields(array $fields): array {
    $clean = [];
    foreach ($fields as $key => $value) $clean[$key] = is_scalar($value) ? (string)$value : $value;
    return $clean;
}
$_GET = wire_fields(is_array($spec['get'] ?? null) ? $spec['get'] : []);
$_POST = wire_fields(is_array($spec['post'] ?? null) ? $spec['post'] : []);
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
