<?php
declare(strict_types=1);
ini_set('session.use_strict_mode','1');
ini_set('session.cookie_httponly','1');
ini_set('session.cookie_samesite','Lax');
if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS']!=='off') ini_set('session.cookie_secure','1');
ini_set('display_errors','0');
ini_set('log_errors','1');
$path=trim(parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH) ?: '/','/');
// The admin panel keeps its own cookie and its own database-backed session, so
// an /admin request must never open or refresh the student session: the two
// identities cannot borrow each other's login, and a stale student cookie on
// the browser has no effect on the admin guard. admin_panel_request() names the
// paths that qualify; the older student-admin POST endpoints under admin/ are
// not among them and keep their existing session.
require_once dirname(__DIR__).'/src/admin_auth.php';
$adminRequest=admin_panel_request($path,(string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if (!$adminRequest) {
    session_start();
    if (!empty($_SESSION['uid'])) {
        $now=time();
        if ($now-(int)($_SESSION['last_seen'] ?? $now)>1800 || $now-(int)($_SESSION['authenticated_at'] ?? $now)>43200) {
            $_SESSION=[];
            session_regenerate_id(true);
        } else {
            $_SESSION['last_seen']=$now;
            $_SESSION['authenticated_at'] ??= $now;
        }
    }
}
header('Cache-Control: private, no-store');
unset($_SESSION['verify_password_hash']);
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: strict-origin-when-cross-origin');
header('X-Frame-Options: DENY');
// The player is Aparat's own embed, so every course page and every lesson in
// the workspace may frame it; no other page needs the origin.
$aparatPolicy=preg_match('~^(?:course|dashboard/course)/[a-z0-9-]+$~D',$path) ? ' https://www.aparat.com' : '';
$seoNonce=base64_encode(random_bytes(18));
// The workspace app is the only surface that builds styles at run time (MUI
// emits them through Emotion), so it is the only page that needs a style nonce.
// The value is the nonce this response already carries for its scripts — one
// generator, one value per response, nothing stored anywhere. Every other page
// keeps exactly the policy it had: `style-src 'self'`, with no inline allowance.
$styleNonce=in_array($path,['dashboard/workspace-foundation','dashboard/workspace-foundation/showcase','dashboard/workspace-shell'],true) ? " 'nonce-".$seoNonce."'" : '';
header("Content-Security-Policy: default-src 'self'; img-src 'self' data: https://trustseal.enamad.ir; style-src 'self'".$styleNonce."; script-src 'self' 'nonce-".$seoNonce."'".$aparatPolicy."; frame-src 'self'".$aparatPolicy."; font-src 'self'; form-action 'self'; base-uri 'self'; frame-ancestors 'none'");
require_once dirname(__DIR__).'/src/app.php';
require_once dirname(__DIR__).'/src/views.php';
require_once dirname(__DIR__).'/src/router.php';
// One request id and one correlation id for the whole request, before any work
// can fail. A client-supplied correlation id is accepted only in a strict shape
// and never trusted beyond that.
log_request_begin();
log_correlation_begin(isset($_SERVER['HTTP_X_REQUEST_ID']) ? (string)$_SERVER['HTTP_X_REQUEST_ID'] : null);
ob_start();
try {
    db();
    if (!$adminRequest && empty($_SESSION['uid']) && isset($_COOKIE[REMEMBER_COOKIE])) {
        $remembered=remember_restore();
        if ($remembered!==null) {
            session_regenerate_id(true);
            $_SESSION['uid']=$remembered;
            $_SESSION['authenticated_at']=time();
            $_SESSION['last_seen']=time();
        }
    }
    $me=user();
    if (!$adminRequest && $_SERVER['REQUEST_METHOD']==='GET' && !$me && (array_key_exists('source',$_GET) || array_key_exists('campaign',$_GET))) {
        $_SESSION['registration_source']=acquisition_source($_GET['source'] ?? null);
        $_SESSION['registration_campaign']=acquisition_campaign($_GET['campaign'] ?? null);
    }
    $plan=$me ? plan_for($me) : 'free';
    if ($_SERVER['REQUEST_METHOD']==='POST') handle_post($path);
    route();
    ob_end_flush();
} catch (Throwable $e) {
    ob_end_clean();
    // The exception is logged once, here, with the request and the path that
    // failed. This is the only place a request-level failure is recorded, so a
    // database outage or a fatal error leaves a trace instead of a bare 503.
    log_exception($e,'http','request',['path'=>mb_substr($path,0,120),'method'=>(string)($_SERVER['REQUEST_METHOD'] ?? 'GET')],'critical');
    http_response_code(503);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'سرویس موقتاً در دسترس نیست. کمی بعد دوباره تلاش کنید.';
}
