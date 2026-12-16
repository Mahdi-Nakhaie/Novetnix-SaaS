<?php
declare(strict_types=1);

function csrf(): string { return $_SESSION['csrf'] ??= bin2hex(random_bytes(32)); }
function captcha_code(): string {
    if (empty($_SESSION['captcha'])) $_SESSION['captcha']=strtoupper(substr(str_shuffle('ABCDEFGHJKLMNPQRSTUVWXYZ23456789'),0,5));
    return $_SESSION['captcha'];
}
function validate_captcha(): bool {
    $given=strtoupper(trim((string)($_POST['captcha'] ?? '')));
    $expected=(string)($_SESSION['captcha'] ?? '');
    unset($_SESSION['captcha']);
    return $expected!=='' && hash_equals($expected,$given);
}
function csrf_valid(?string $given): bool { return is_string($given) && $given!=='' && hash_equals(csrf(),$given); }
// A plain form posts the token in the body. A JSON client (the support API the
// student and admin panels will use) sends the same session token in a custom
// header, which a cross-origin page cannot set without a CORS preflight.
function csrf_request_token(): ?string {
    $given=$_POST['csrf'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? null;
    return is_string($given) ? $given : null;
}
function validate_csrf(): void {
    if (csrf_valid(csrf_request_token())) return;
    http_response_code(419);
    // A JSON client must receive a JSON refusal, not the HTML page a browser
    // form gets. The token is still required; only the shape changes.
    $requestPath=(string)(parse_url($_SERVER['REQUEST_URI'] ?? '',PHP_URL_PATH) ?: '');
    if (str_starts_with($requestPath,'/api/')) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok'=>false,'error'=>['code'=>'csrf_invalid','message'=>'توکن امنیتی معتبر نیست؛ صفحه را دوباره بارگذاری کنید.']],JSON_UNESCAPED_UNICODE);
        exit;
    }
    exit('درخواست نامعتبر است. صفحه را دوباره بارگذاری کنید.');
}
function redirect(string $path): never { header('Location: '.url($path),true,303); exit; }
function flash(string $message, string $kind='success'): void { $_SESSION['flash']=['text'=>$message,'kind'=>$kind]; }
function user(): ?array {
    if (empty($_SESSION['uid'])) return null;
    $u=q('SELECT id,phone,name,role,phone_verified_at,profile_image,bio,status,suspended_until FROM users WHERE id=?',[(int)$_SESSION['uid']])->fetch();
    if (!$u || (SMS_VERIFICATION_ENABLED && $u['phone_verified_at']===null)) return null;
    // An indefinite suspension (no end date) is the owner's block: the account
    // is treated as signed out on every request. A dated moderation suspension
    // keeps the session so the member can read the notice and their own status;
    // every write path refuses new content while it is active.
    if (user_blocked_by_suspension($u)) return null;
    if ($u && $u['role']==='admin') {
        $version=(int)(q('SELECT password_version FROM admin_credentials WHERE user_id=?',[$u['id']])->fetchColumn() ?: 0);
        if (!hash_equals((string)config_value('ADMIN_PHONE'),$u['phone']) || ($_SESSION['admin_verified_uid'] ?? null)!==(int)$u['id'] || (int)($_SESSION['admin_password_version'] ?? 0)!==$version) $u['role']='student';
    }
    return $u ?: null;
}
// Members are visible to each other without an SMS round trip while verification is off.
function member_phone_condition(string $column='phone_verified_at'): string {
    return SMS_VERIFICATION_ENABLED ? $column.' IS NOT NULL' : '1=1';
}
function require_user(): array {
    $u=user();
    if (!$u && !empty($_SESSION['uid']) && user_is_suspended((int)$_SESSION['uid'])) {
        unset($_SESSION['uid'],$_SESSION['admin_verified_uid']);
        flash(user_suspension_message((int)$_SESSION['uid']),'error');
        redirect('login');
    }
    if (!$u || trim($u['name'])==='') {
        // A session that existed but no longer resolves has expired; say so
        // instead of dropping the learner on the login form without a reason.
        if (!empty($_SESSION['uid'])) flash('نشست شما منقضی شده است؛ برای ادامه دوباره وارد حساب شو.','info');
        unset($_SESSION['uid'],$_SESSION['admin_verified_uid']);
        // Only a known-safe destination is restored after login; an arbitrary
        // next= value would turn the login page into an open redirect.
        $next=trim(parse_url($_SERVER['REQUEST_URI'],PHP_URL_PATH) ?: '/','/');
        if (in_array($next,['cart/checkout','cart'],true)) $_SESSION['auth_return_to']=$next;
        redirect('login?next='.rawurlencode($next));
    }
    return $u;
}
// An account the owner blocked indefinitely cannot sign in at all. A dated
// moderation suspension does not close the session; the moderation gate does.
function user_blocked_by_suspension(array $row): bool {
    return (string)($row['status'] ?? 'active')==='suspended' && ($row['suspended_until'] ?? null)===null;
}
// The same rule as a SQL predicate, for a listing that joins users. It keeps
// a member on a dated suspension visible in the directory and follow lists —
// their profile is still readable — while an indefinite block removes them.
function user_not_blocked_sql(string $alias='u'): string {
    return '('.$alias.".status<>'suspended' OR ".$alias.'.suspended_until IS NOT NULL)';
}
// Whether the account behind a session is blocked. Read on its own so the
// guard can explain why the session stopped working instead of showing the
// generic login redirect.
function user_is_suspended(int $userId): bool {
    try {
        $row=q('SELECT status,suspended_until FROM users WHERE id=?',[$userId])->fetch();
        return $row ? user_blocked_by_suspension($row) : false;
    } catch (Throwable $e) {
        app_error_log('User status check failed',$e);
        return false;
    }
}
// The reason the owner recorded when suspending the account, so the learner is
// told why instead of meeting a generic refusal. It is only read after the
// account is already known to the caller (a verified password or a live
// session), never as a way to probe another phone number.
function user_suspension_reason(int $userId): ?string {
    try {
        $reason=(string)q('SELECT suspended_reason FROM users WHERE id=?',[$userId])->fetchColumn();
        $reason=trim($reason);
        return $reason!=='' ? $reason : null;
    } catch (Throwable $e) {
        app_error_log('User suspension reason failed',$e);
        return null;
    }
}
// One sentence, used by both the login refusal and the ended-session guard.
function user_suspension_message(int $userId): string {
    $reason=user_suspension_reason($userId);
    $base='دسترسی این حساب توسط مدیریت پلتفرم تعلیق شده است.';
    if ($reason!==null) return $base.' دلیل تعلیق: «'.$reason.'». برای پیگیری با پشتیبانی تماس بگیرید.';
    return $base.' برای پیگیری با پشتیبانی تماس بگیرید.';
}
function require_admin(): array {
    $u=require_user();
    if ($u['role']!=='admin') { http_response_code(403); exit('دسترسی مجاز نیست.'); }
    return $u;
}
function registration_input(string $key): ?string {
    $value=$_POST[$key] ?? null;
    return is_string($value) ? $value : null;
}
function acquisition_source(mixed $value): string {
    if (!is_string($value) || strlen($value)>64) return 'Unknown';
    return ['instagram'=>'Instagram','bale'=>'Bale'][strtolower(trim($value))] ?? 'Unknown';
}
function acquisition_campaign(mixed $value): ?string {
    return is_string($value) && strlen($value)<=64 && preg_match('/^[a-z0-9][a-z0-9_-]{0,63}$/D',$value) ? $value : null;
}
function registration_error(string $message, string $first, string $last, string $phone): never {
    $_SESSION['registration_form']=['first_name'=>$first,'last_name'=>$last,'phone'=>$phone];
    flash($message,'error');
    redirect('register');
}
function normalized_phone(string $raw): ?string {
    $raw=latin_digits($raw);
    $raw=preg_replace('/[\s-]+/u','',$raw);
    $raw=preg_replace('/^(\+98|98)/','0',$raw);
    return preg_match('/^09[0-9]{9}$/D',$raw) ? $raw : null;
}
function otp_ttl_seconds(): int {
    $ttl=filter_var(config_value('OTP_TTL_SECONDS'),FILTER_VALIDATE_INT,['options'=>['min_range'=>60,'max_range'=>900]]);
    return $ttl===false ? 300 : $ttl;
}
function otp_setting(string $key, int $default, int $min, int $max): int {
    $value=filter_var(config_value($key),FILTER_VALIDATE_INT,['options'=>['min_range'=>$min,'max_range'=>$max]]);
    return $value===false ? $default : $value;
}
// Capped at 5 by the otp_codes.attempts CHECK constraint.
function otp_max_attempts(): int { return otp_setting('OTP_MAX_ATTEMPTS',5,1,5); }
function otp_resend_cooldown_seconds(): int { return otp_setting('OTP_RESEND_COOLDOWN_SECONDS',90,30,3600); }
function otp_resend_limit(): int { return otp_setting('OTP_RESEND_LIMIT',5,1,20); }
function otp_resend_window_seconds(): int { return otp_setting('OTP_RESEND_WINDOW_SECONDS',3600,300,86400); }
// Records an issuance for $phone and returns null, or returns a wait message when the per-phone cooldown/limit applies.
function reserve_otp_send(string $phone, int $now): ?string {
    $cooldown=otp_resend_cooldown_seconds();
    $limit=otp_resend_limit();
    $window=otp_resend_window_seconds();
    if (db()->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql') q('INSERT IGNORE INTO otp_requests(phone,window_start,request_count,last_requested) VALUES (?,?,0,0)',[$phone,$now]);
    else q('INSERT OR IGNORE INTO otp_requests(phone,window_start,request_count,last_requested) VALUES (?,?,0,0)',[$phone,$now]);
    // The conditional row update serializes reservations for the same phone on both SQLite and MySQL.
    $reserved=q('UPDATE otp_requests SET request_count=CASE WHEN window_start<=? THEN 1 ELSE request_count+1 END, window_start=CASE WHEN window_start<=? THEN ? ELSE window_start END, last_requested=? WHERE phone=? AND last_requested<=? AND (window_start<=? OR request_count<?)',[$now-$window,$now-$window,$now,$now,$phone,$now-$cooldown,$now-$window,$limit]);
    if ($reserved->rowCount()===1) return null;
    $row=q('SELECT window_start,request_count,last_requested FROM otp_requests WHERE phone=?',[$phone])->fetch();
    if ((int)$row['window_start']>$now-$window && (int)$row['request_count']>=$limit) return 'تعداد درخواست کد برای این شماره به سقف مجاز رسیده است. حدود '.fa(max(1,(int)ceil(((int)$row['window_start']+$window-$now)/60))).' دقیقه دیگر دوباره تلاش کنید.';
    return 'برای دریافت کد جدید لطفاً '.fa(max(1,(int)$row['last_requested']+$cooldown-$now)).' ثانیه دیگر صبر کنید.';
}
function generate_otp(): string { return str_pad((string)random_int(0,999999),6,'0',STR_PAD_LEFT); }
// One row per phone: issuing a new code replaces the previous one, so only the latest code can verify.
function store_otp(string $phone, string $code, int $now, ?string $passwordHash=null, string $source='Unknown', ?string $campaign=null): string {
    $hash=password_hash($code,PASSWORD_DEFAULT);
    $db=db();
    $db->beginTransaction();
    try {
        q('DELETE FROM otp_codes WHERE phone=?',[$phone]);
        q('INSERT INTO otp_codes(phone,otp_hash,pending_password_hash,pending_source,pending_campaign,expires_at,attempts,created_at) VALUES (?,?,?,?,?,?,?,?)',[$phone,$hash,$passwordHash,$source,$campaign,$now+otp_ttl_seconds(),0,$now]);
        $db->commit();
        return $hash;
    } catch (Throwable $e) {
        $db->rollBack();
        throw $e;
    }
}
function send_verification_code(string $phone, string $code): bool {
    $apiKey=(string)config_value('SMSIR_API_KEY','');
    $templateId=filter_var(config_value('SMSIR_TEMPLATE_ID'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    $parameter=(string)(config_value('SMSIR_CODE_PARAMETER') ?: 'Code');
    if ($apiKey==='' || $templateId===false || !function_exists('curl_init')) return false;
    $ch=curl_init('https://api.sms.ir/v1/send/verify');
    curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>json_encode(['mobile'=>$phone,'templateId'=>$templateId,'parameters'=>[['name'=>$parameter,'value'=>$code]]],JSON_THROW_ON_ERROR),CURLOPT_HTTPHEADER=>['Content-Type: application/json','Accept: application/json','x-api-key: '.$apiKey],CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>10,CURLOPT_CONNECTTIMEOUT=>4,CURLOPT_FOLLOWLOCATION=>false]);
    $result=curl_exec($ch);
    $status=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE);
    curl_close($ch);
    $body=is_string($result) ? json_decode($result,true) : null;
    if ($status===200 && is_array($body) && (int)($body['status'] ?? 0)===1) return true;
    // The provider's answer, never the phone number or the code that was sent:
    // this line exists to explain a delivery failure, not to record a login.
    log_warning('auth','sms_verify','SMS.ir verify send failed',[
        'http_status'=>$status,
        'provider_status'=>is_array($body) ? (string)($body['status'] ?? 'unknown') : 'invalid-response',
        'provider_message'=>is_array($body) && isset($body['message']) && is_string($body['message']) ? $body['message'] : null,
    ]);
    return false;
}
function delete_account(int $userId): bool {
    $pdo=db(); $pdo->beginTransaction();
    try {
        q('SELECT id FROM users WHERE id=?'.($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':''),[$userId]);
        $profileImage=(string)(q('SELECT profile_image FROM users WHERE id=?',[$userId])->fetchColumn() ?: '');
        $running=q("SELECT 1 FROM workspace_runs r JOIN projects p ON p.id=r.project_id WHERE p.user_id=? AND r.state IN ('submitting','queued','running','cancelling') LIMIT 1",[$userId])->fetchColumn();
        $downloading=q("SELECT 1 FROM workspace_dataset_imports WHERE owner=? AND state='downloading' LIMIT 1",[$userId])->fetchColumn();
        if ($running || $downloading) { $pdo->rollBack(); return false; }
        q('DELETE FROM darycheh_product_requests WHERE user_id=?',[$userId]);
        q('DELETE FROM darycheh_evaluations WHERE attempt_id IN (SELECT id FROM darycheh_attempts WHERE user_id=?)',[$userId]);
        q('DELETE FROM darycheh_actions WHERE attempt_id IN (SELECT id FROM darycheh_attempts WHERE user_id=?)',[$userId]);
        q('DELETE FROM darycheh_attempts WHERE user_id=?',[$userId]);
        q('DELETE FROM project_completions WHERE user_id=?',[$userId]);
        q('DELETE FROM workspace_dataset_imports WHERE owner=?',[$userId]);
        // Spaces that hold a running job are refused above, so every open
        // reservation here belongs to an account that is leaving; it goes with
        // the runs it paid for instead of blocking the account deletion.
        q('DELETE FROM workspace_usage WHERE owner_id=?',[$userId]);
        q('DELETE FROM project_tag_links WHERE owner_id=?',[$userId]);
        q('DELETE FROM project_tags WHERE user_id=?',[$userId]);
        q('DELETE FROM project_notes WHERE owner_id=?',[$userId]);
        q('DELETE FROM project_tasks WHERE owner_id=?',[$userId]);
        q('DELETE FROM project_categories WHERE user_id=?',[$userId]);
        q('DELETE FROM workspace_versions WHERE owner_id=? OR project_id IN (SELECT id FROM projects WHERE user_id=?)',[$userId,$userId]);
        // The shared content of those versions belongs to the account alone, so
        // it leaves with the rows that named it.
        q('DELETE FROM workspace_version_blobs WHERE owner_id=?',[$userId]);
        q('DELETE FROM workspace_terminal_sessions WHERE owner_id=? OR project_id IN (SELECT id FROM projects WHERE user_id=?)',[$userId,$userId]);
        q('DELETE FROM workspace_runs WHERE project_id IN (SELECT id FROM projects WHERE user_id=?)',[$userId]);
        q('DELETE FROM project_workspaces WHERE project_id IN (SELECT id FROM projects WHERE user_id=?)',[$userId]);
        q('DELETE FROM workspace_hub_rates WHERE owner=?',[$userId]);
        q('DELETE FROM projects WHERE user_id=?',[$userId]);
        q('DELETE FROM ticket_replies WHERE user_id=? OR ticket_id IN (SELECT id FROM tickets WHERE user_id=?)',[$userId,$userId]);
        q('DELETE FROM tickets WHERE user_id=?',[$userId]);
        q('DELETE FROM post_reactions WHERE user_id=? OR post_id IN (SELECT id FROM community_posts WHERE user_id=?)',[$userId,$userId]);
        q('DELETE FROM community_replies WHERE user_id=? OR post_id IN (SELECT id FROM community_posts WHERE user_id=?)',[$userId,$userId]);
        // A post's picture is a file, not a row: collect its name before the
        // rows go and remove the file with them, so no upload outlives its post.
        foreach (q('SELECT image FROM community_posts WHERE user_id=? AND image<>\'\'',[$userId])->fetchAll(PDO::FETCH_COLUMN) as $image) {
            $image=(string)$image;
            if (preg_match('~^[a-f0-9]{32}\.(?:jpg|png|webp)$~D',$image)===1) @unlink(dirname(__DIR__).'/public/uploads/community/'.$image);
        }
        q('DELETE FROM community_posts WHERE user_id=?',[$userId]);
        // Gamification rows belong to the account alone: its XP ledger, its
        // collected achievements and the read marks it left on comments.
        foreach (['xp_transactions','user_achievements','notification_reads'] as $table) q('DELETE FROM '.$table.' WHERE user_id=?',[$userId]);
        q('DELETE FROM user_follows WHERE follower_id=? OR followed_id=?',[$userId,$userId]);
        foreach (['direct_messages','message_requests'] as $table) q('DELETE FROM '.$table.' WHERE sender_id=? OR recipient_id=?',[$userId,$userId]);
        foreach (['payment_orders','subscriptions','enrollments','lesson_progress','activities','nova_messages','nova_usage','challenge_progress','course_purchases','quiz_attempts'] as $table) q('DELETE FROM '.$table.' WHERE user_id=?',[$userId]);
        // Admin-built drafts keep their last editor only while that account
        // exists; the draft itself belongs to the curriculum, not to the editor.
        q('DELETE FROM darycheh_drafts WHERE updated_by=?',[$userId]);
        foreach (['otp_codes','otp_requests','leads'] as $table) q('DELETE FROM '.$table.' WHERE phone=(SELECT phone FROM users WHERE id=?)',[$userId]);
        q('UPDATE glossary_revisions SET editor_id=NULL WHERE editor_id=?',[$userId]);
        q('DELETE FROM users WHERE id=?',[$userId]);
        $pdo->commit();
        if ($profileImage!=='' && preg_match('/^[a-f0-9]{32}\\.(?:jpg|jpeg|png|webp)$/',$profileImage)) @unlink(dirname(__DIR__).'/public/uploads/profiles/'.$profileImage);
        return true;
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
}

const REMEMBER_COOKIE='noventix_remember';
function remember_ttl_seconds(): int { return 60*60*24*30; }
function remember_cookie_options(int $expires): array {
    $params=session_get_cookie_params();
    return ['expires'=>$expires,'path'=>$params['path'] ?: '/','domain'=>$params['domain'],'secure'=>(bool)$params['secure'],'httponly'=>true,'samesite'=>'Lax'];
}
function remember_clear_cookie(): void {
    if (isset($_COOKIE[REMEMBER_COOKIE])) setcookie(REMEMBER_COOKIE,'',remember_cookie_options(time()-42000));
    unset($_COOKIE[REMEMBER_COOKIE]);
}
// The cookie carries a public selector plus a secret validator; only the validator's hash is stored,
// so a database leak cannot be replayed as a login.
function remember_issue(int $userId): void {
    $selector=bin2hex(random_bytes(16));
    $validator=bin2hex(random_bytes(32));
    $now=time();
    q('DELETE FROM auth_tokens WHERE expires_at<=?',[$now]);
    q('INSERT INTO auth_tokens(user_id,selector,validator_hash,expires_at,created_at,last_used_at) VALUES (?,?,?,?,?,?)',[$userId,$selector,hash('sha256',$validator),$now+remember_ttl_seconds(),$now,$now]);
    setcookie(REMEMBER_COOKIE,$selector.':'.$validator,remember_cookie_options($now+remember_ttl_seconds()));
}
function remember_revoke_all(int $userId): void {
    q('DELETE FROM auth_tokens WHERE user_id=?',[$userId]);
    remember_clear_cookie();
}
function remember_restore(): ?int {
    $raw=$_COOKIE[REMEMBER_COOKIE] ?? null;
    if (!is_string($raw) || !preg_match('/^([a-f0-9]{32}):([a-f0-9]{64})$/D',$raw,$parts)) { remember_clear_cookie(); return null; }
    $row=q('SELECT id,user_id,validator_hash,expires_at FROM auth_tokens WHERE selector=?',[$parts[1]])->fetch();
    if (!$row) { remember_clear_cookie(); return null; }
    if (time()>(int)$row['expires_at']) { q('DELETE FROM auth_tokens WHERE id=?',[(int)$row['id']]); remember_clear_cookie(); return null; }
    if (!hash_equals((string)$row['validator_hash'],hash('sha256',$parts[2]))) {
        // A mismatched validator means the cookie was copied or forged: drop every token for the account.
        q('DELETE FROM auth_tokens WHERE user_id=?',[(int)$row['user_id']]);
        remember_clear_cookie();
        return null;
    }
    $userId=(int)$row['user_id'];
    $account=q('SELECT role,status,suspended_until FROM users WHERE id=?',[$userId])->fetch();
    $role=(string)($account['role'] ?? '');
    // A blocked account keeps its row but loses its remember-me token, so a
    // browser that was signed in before the block cannot slide back in. A
    // dated moderation suspension keeps the token: the member may still read.
    if ($role==='' || $role==='admin' || user_blocked_by_suspension((array)$account)) { remember_revoke_all($userId); return null; }
    $now=time();
    $validator=bin2hex(random_bytes(32));
    q('UPDATE auth_tokens SET validator_hash=?,last_used_at=?,expires_at=? WHERE id=?',[hash('sha256',$validator),$now,$now+remember_ttl_seconds(),(int)$row['id']]);
    setcookie(REMEMBER_COOKIE,$parts[1].':'.$validator,remember_cookie_options($now+remember_ttl_seconds()));
    return $userId;
}
function logout_user(): void {
    if (!empty($_SESSION['uid'])) remember_revoke_all((int)$_SESSION['uid']);
    remember_clear_cookie();
    $_SESSION=[];
    if (ini_get('session.use_cookies')) {
        $params=session_get_cookie_params();
        setcookie(session_name(),'',['expires'=>time()-42000,'path'=>$params['path'],'domain'=>$params['domain'],'secure'=>$params['secure'],'httponly'=>$params['httponly'],'samesite'=>$params['samesite'] ?? 'Lax']);
    }
    session_destroy();
    session_start();
    session_regenerate_id(true);
    $_SESSION['authenticated_at']=time();
    $_SESSION['last_seen']=time();
}
// Phone verification is skipped while SMS is off: the account is created and signed in at once,
// and phone_verified_at stays NULL so a later verification pass can find it.
function sms_free_registration(string $phone, string $first, string $last, string $password): never {
    $destination=$_SESSION['auth_return_to'] ?? 'dashboard';
    unset($_SESSION['auth_return_to']);
    $db=db();
    $db->beginTransaction();
    try {
        q('INSERT INTO users(phone,name,password_hash,phone_verified_at,acquisition_source,acquisition_campaign) VALUES (?,?,?,NULL,?,?)',[$phone,$first.' '.$last,password_hash($password,PASSWORD_DEFAULT),acquisition_source($_SESSION['registration_source'] ?? null),acquisition_campaign($_SESSION['registration_campaign'] ?? null)]);
        $userId=(int)$db->lastInsertId();
        record_activity_event($userId,'user_registered');
        // The initial Copper rank is written in the same transaction as the
        // account, so a registered user never exists without a medal. An
        // existing higher rank is never touched by this call.
        if (function_exists('medal_initialize_user')) medal_initialize_user($userId);
        $db->commit();
    } catch (PDOException $e) {
        if ($db->inTransaction()) $db->rollBack();
        if ($e->getCode()!=='23000') throw $e;
        registration_error('این شماره موبایل قبلاً ثبت شده است. برای ورود از فرم ورود استفاده کنید.',$first,$last,$phone);
    }
    unset($_SESSION['registration_source'],$_SESSION['registration_campaign']);
    session_regenerate_id(true); $_SESSION['authenticated_at']=time(); $_SESSION['last_seen']=time(); $_SESSION['uid']=$userId; unset($_SESSION['admin_verified_uid']);
    if ($phone===(config_value('ADMIN_PHONE') ?: '')) redirect('admin-login');
    remember_issue($userId);
    flash('خوش آمدی! حسابت ساخته شد.');
    redirect($destination);
}
function admin_password_setup_available(array $u): bool {
    if ($u['phone']!==(string)config_value('ADMIN_PHONE')) return false;
    return (bool)q("SELECT 1 FROM admin_credentials a JOIN users u ON u.id=a.user_id WHERE a.user_id=? AND u.role='admin' AND a.reset_authorized_until>? AND a.reset_attempts<5",[$u['id'],time()])->fetchColumn();
}
function handle_auth_post(string $path): bool {
    if (!in_array($path,['auth/request','auth/resend','auth/login','auth/verify','auth/admin','auth/admin-password','logout'],true)) return false;
    validate_csrf();
    if ($path==='auth/request') {
        $firstRaw=registration_input('first_name');
        $lastRaw=registration_input('last_name');
        $phoneRaw=registration_input('phone');
        $password=registration_input('password');
        $passwordConfirmation=registration_input('password_confirmation');
        $first=$firstRaw===null ? '' : trim($firstRaw);
        $last=$lastRaw===null ? '' : trim($lastRaw);
        $phone=$phoneRaw===null ? null : normalized_phone($phoneRaw);
        $preservedPhone=$phone ?? ($phoneRaw===null ? '' : trim($phoneRaw));
        if ($firstRaw===null || $lastRaw===null || mb_strlen($first)<2 || mb_strlen($first)>50 || mb_strlen($last)<2 || mb_strlen($last)>50) registration_error('نام و نام خانوادگی معتبر وارد کنید.',$first,$last,$preservedPhone);
        if ($phoneRaw===null || !$phone) registration_error('شماره موبایل معتبر وارد کنید.',$first,$last,$preservedPhone);
        if ($password===null || strlen($password)<8 || strlen($password)>72) registration_error('رمز عبور باید بین ۸ تا ۷۲ نویسه باشد.',$first,$last,$phone);
        if ($passwordConfirmation===null || !hash_equals($password,$passwordConfirmation)) registration_error('تکرار رمز عبور با رمز واردشده یکسان نیست.',$first,$last,$phone);
        if (!preg_match('/[A-Za-z]/',$password) || !preg_match('/[0-9]/',$password)) registration_error('رمز عبور باید دست‌کم یک حرف انگلیسی و یک عدد داشته باشد.',$first,$last,$phone);
        if (q('SELECT 1 FROM users WHERE phone=?',[$phone])->fetchColumn()) registration_error('این شماره موبایل قبلاً ثبت شده است. برای ورود از فرم ورود استفاده کنید.',$first,$last,$phone);
        if (!SMS_VERIFICATION_ENABLED) sms_free_registration($phone,$first,$last,$password);
        $wait=reserve_otp_send($phone,time());
        if ($wait!==null) registration_error($wait,$first,$last,$phone);
        $code=generate_otp();
        $source=acquisition_source($_SESSION['registration_source'] ?? null);
        $campaign=acquisition_campaign($_SESSION['registration_campaign'] ?? null);
        $hash=store_otp($phone,$code,time(),password_hash($password,PASSWORD_DEFAULT),$source,$campaign);
        if (!send_verification_code($phone,$code)) { q('DELETE FROM otp_codes WHERE phone=? AND otp_hash=?',[$phone,$hash]); registration_error('ارسال پیامک فعلاً امکان‌پذیر نیست. کمی بعد دوباره تلاش کنید.',$first,$last,$phone); }
        $_SESSION['verify_phone']=$phone;
        $_SESSION['verify_name']=$first.' '.$last;
        unset($_SESSION['registration_source'],$_SESSION['registration_campaign']);
        flash('کد تأیید ارسال شد. کد تا '.fa((int)ceil(otp_ttl_seconds()/60)).' دقیقه معتبر است.'); redirect('verify');
    }
    if ($path==='auth/resend') {
        $phone=(string)($_SESSION['verify_phone'] ?? '');
        if ($phone==='') { flash('درخواست تأییدی در جریان نیست؛ ابتدا ثبت‌نام کنید.','error'); redirect('login'); }
        $pending=q('SELECT pending_password_hash,pending_source,pending_campaign FROM otp_codes WHERE phone=?',[$phone])->fetch();
        if (!$pending || !$pending['pending_password_hash']) { flash('درخواست تأییدی در جریان نیست؛ ابتدا ثبت‌نام کنید.','error'); redirect('login'); }
        $wait=reserve_otp_send($phone,time());
        if ($wait!==null) { flash($wait,'error'); redirect('verify'); }
        $code=generate_otp();
        $hash=store_otp($phone,$code,time(),(string)$pending['pending_password_hash'],acquisition_source($pending['pending_source']),acquisition_campaign($pending['pending_campaign']));
        if (!send_verification_code($phone,$code)) { q('UPDATE otp_codes SET attempts=5 WHERE phone=? AND otp_hash=? AND used_at IS NULL', [$phone,$hash]); flash('ارسال پیامک فعلاً امکان‌پذیر نیست. کمی بعد دوباره تلاش کنید.','error'); redirect('verify'); }
        flash('کد جدید ارسال شد و کد قبلی باطل شد. کد تا '.fa((int)ceil(otp_ttl_seconds()/60)).' دقیقه معتبر است.'); redirect('verify');
    }
    if ($path==='auth/login') {
        if (!validate_captcha()) { flash('کد کپچا صحیح نیست.','error'); redirect('login'); }
        $phoneRaw=registration_input('phone');
        $phone=$phoneRaw===null ? null : normalized_phone($phoneRaw);
        $password=registration_input('password') ?? '';
        $u=$phone ? q('SELECT id,password_hash,phone_verified_at,status,suspended_until FROM users WHERE phone=?',[$phone])->fetch() : false;
        $dummyHash=password_hash('invalid-account',PASSWORD_DEFAULT);
        $hash=$u && $u['password_hash']!=='' ? (string)$u['password_hash'] : $dummyHash;
        $passwordValid=password_verify($password,$hash);
        if (!$u || (SMS_VERIFICATION_ENABLED && $u['phone_verified_at']===null) || !$passwordValid) { flash('شماره موبایل یا رمز عبور صحیح نیست.','error'); redirect('login'); }
        // The block is only revealed after the password checks out, so the
        // login form cannot be used to discover which numbers are blocked. A
        // dated suspension is allowed through: the member must be able to see
        // their own status and end date.
        if (user_blocked_by_suspension($u)) { flash(user_suspension_message((int)$u['id']),'error'); redirect('login'); }
        if (!session_regenerate_id(true)) throw new RuntimeException('Session renewal failed.');
        $_SESSION['uid']=(int)$u['id']; unset($_SESSION['admin_verified_uid']);
        record_activity_event((int)$u['id'],'user_logged_in');
        if ($phone===(config_value('ADMIN_PHONE') ?: '')) { remember_clear_cookie(); redirect('admin-login'); }
        remember_issue((int)$u['id']);
        $destination=$_SESSION['auth_return_to'] ?? 'dashboard';
        unset($_SESSION['auth_return_to']);
        flash('خوش آمدید!'); redirect($destination);
    }
    if ($path==='auth/verify') {
        $phone=(string)($_SESSION['verify_phone'] ?? '');
        $code=latin_digits((string)($_POST['code'] ?? ''));
        if ($phone==='') { flash('درخواست تأییدی در جریان نیست؛ ابتدا ثبت‌نام کنید.','error'); redirect('login'); }
        $entry=q('SELECT * FROM otp_codes WHERE phone=?',[$phone])->fetch();
        if (!$entry) { flash('کد تأییدی برای این شماره وجود ندارد؛ دوباره درخواست دهید.','error'); redirect('login'); }
        if ($entry['used_at']!==null) { flash('این کد قبلاً استفاده شده است؛ دوباره درخواست دهید.','error'); redirect('login'); }
        if (time()>(int)$entry['expires_at']) { flash('کد منقضی شده است؛ دوباره درخواست دهید.','error'); redirect('login'); }
        if (empty($entry['pending_password_hash'])) { flash('درخواست ثبت‌نام معتبر نیست؛ دوباره درخواست دهید.','error'); redirect('login'); }
        $maxAttempts=otp_max_attempts();
        $blocked='تعداد تلاش‌های ناموفق بیش از حد مجاز است و این کد غیرفعال شد. با «ارسال دوباره کد» کد جدید دریافت کنید.';
        if ((int)$entry['attempts']>=$maxAttempts) { flash($blocked,'error'); redirect('verify'); }
        $attempt=q('UPDATE otp_codes SET attempts=attempts+1 WHERE phone=? AND otp_hash=? AND used_at IS NULL AND expires_at>=? AND attempts<?',[$phone,$entry['otp_hash'],time(),$maxAttempts]);
        if ($attempt->rowCount()!==1) { flash('این کد دیگر معتبر نیست؛ دوباره درخواست دهید.','error'); redirect('login'); }
        if (!preg_match('/^[0-9]{6}$/D',$code) || !password_verify($code,$entry['otp_hash'])) {
            $left=$maxAttempts-(int)q('SELECT attempts FROM otp_codes WHERE phone=? AND otp_hash=?',[$phone,$entry['otp_hash']])->fetchColumn();
            flash($left>0 ? 'کد واردشده صحیح نیست. '.fa($left).' تلاش دیگر باقی مانده است.' : $blocked,'error');
            redirect('verify');
        }
        // Consuming the code and creating the account commit together; the guarded UPDATE lets only one concurrent request win.
        $db=db();
        $db->beginTransaction();
        try {
            $now=time();
            $used=q('UPDATE otp_codes SET used_at=?, pending_password_hash=NULL WHERE phone=? AND otp_hash=? AND used_at IS NULL AND expires_at>=? AND attempts<=?', [$now,$phone,$entry['otp_hash'],$now,$maxAttempts]);
            if ($used->rowCount()!==1) { $db->rollBack(); flash('این کد قبلاً استفاده شده یا منقضی شده است؛ دوباره درخواست دهید.','error'); redirect('login'); }
            q('INSERT INTO users(phone,name,password_hash,phone_verified_at,acquisition_source,acquisition_campaign) VALUES (?,?,?,?,?,?)',[$phone,(string)($_SESSION['verify_name'] ?? ''),(string)$entry['pending_password_hash'],$now,acquisition_source($entry['pending_source']),acquisition_campaign($entry['pending_campaign'])]);
            $userId=(int)$db->lastInsertId();
            record_activity_event($userId,'user_registered');
            record_activity_event($userId,'user_verified');
            // Initial Copper inside the verification transaction, identical to
            // the SMS-free path; an already-higher rank is preserved.
            if (function_exists('medal_initialize_user')) medal_initialize_user($userId);
            $db->commit();
        } catch (PDOException $e) {
            if ($db->inTransaction()) $db->rollBack();
            if ($e->getCode()!=='23000') throw $e;
            unset($_SESSION['verify_phone'],$_SESSION['verify_name']);
            flash('این شماره موبایل قبلاً ثبت شده است. برای ورود از فرم ورود استفاده کنید.','error');
            redirect('login');
        }
        session_regenerate_id(true); $_SESSION['authenticated_at']=time(); $_SESSION['last_seen']=time(); $_SESSION['uid']=$userId; unset($_SESSION['verify_phone'],$_SESSION['verify_name'],$_SESSION['admin_verified_uid']);
        if ($phone!=='' && $phone===(config_value('ADMIN_PHONE') ?: '')) redirect('admin-login');
        remember_issue($userId);
        $destination=$_SESSION['auth_return_to'] ?? 'dashboard';
        unset($_SESSION['auth_return_to']);
        flash('خوش آمدید!'); redirect($destination);
    }
    if ($path==='auth/admin-password') {
        $u=require_user();
        if (!admin_password_setup_available($u)) { http_response_code(403); exit('مجوز تعیین رمز مدیریت معتبر نیست یا منقضی شده است.'); }
        if (!validate_captcha()) { flash('کد کپچا صحیح نیست.','error'); redirect('admin-login'); }
        $current=registration_input('account_password');
        $password=registration_input('new_password');
        $confirmation=registration_input('password_confirmation');
        if ($password===null || mb_strlen($password)<12 || strlen($password)>72 || !preg_match('/[A-Za-z]/',$password) || !preg_match('/[0-9]/',$password)) { flash('رمز جدید مدیریت باید ۱۲ تا ۷۲ نویسه و شامل حرف انگلیسی و عدد باشد.','error'); redirect('admin-login'); }
        if ($confirmation!==$password) { flash('تکرار رمز جدید با رمز واردشده یکسان نیست.','error'); redirect('admin-login'); }
        $attempt=q('UPDATE admin_credentials SET reset_attempts=reset_attempts+1 WHERE user_id=? AND reset_authorized_until>? AND reset_attempts<5',[$u['id'],time()]);
        if ($attempt->rowCount()!==1) { http_response_code(429); exit('مجوز تعیین رمز منقضی شده یا تعداد تلاش‌ها به پایان رسیده است.'); }
        $accountHash=(string)q('SELECT password_hash FROM users WHERE id=?',[$u['id']])->fetchColumn();
        if ($current===null || !password_verify($current,$accountHash)) { flash('رمز فعلی حساب شما صحیح نیست.','error'); redirect('admin-login'); }
        $saved=q("UPDATE admin_credentials SET password_hash=?,password_version=password_version+1,reset_authorized_until=0,reset_attempts=0 WHERE user_id=? AND reset_authorized_until>? AND reset_attempts<=5 AND EXISTS (SELECT 1 FROM users WHERE id=? AND phone=? AND role='admin')",[password_hash($password,PASSWORD_DEFAULT),$u['id'],time(),$u['id'],(string)config_value('ADMIN_PHONE')]);
        if ($saved->rowCount()!==1) { http_response_code(409); exit('این مجوز دیگر معتبر نیست؛ ممکن است رمز در درخواست دیگری تعیین شده باشد.'); }
        session_regenerate_id(true);
        $_SESSION['authenticated_at']=time(); $_SESSION['last_seen']=time(); $_SESSION['admin_verified_uid']=(int)$u['id'];
        $_SESSION['admin_password_version']=(int)q('SELECT password_version FROM admin_credentials WHERE user_id=?',[$u['id']])->fetchColumn();
        unset($_SESSION['admin_attempts']);
        flash('رمز جدید مدیریت ذخیره شد. به پنل مدیریت خوش آمدید.'); redirect('dashboard');
    }
    if ($path==='auth/admin') {
        $u=user();
        if (!$u || $u['phone']!==config_value('ADMIN_PHONE')) { http_response_code(403); exit('دسترسی مجاز نیست.'); }
        if (!validate_captcha()) { flash('کد کپچا صحیح نیست.','error'); redirect('admin-login'); }
        $attempts=(int)($_SESSION['admin_attempts'] ?? 0);
        $credentials=q('SELECT password_hash,password_version FROM admin_credentials WHERE user_id=?',[$u['id']])->fetch();
        $hash=$credentials && $credentials['password_hash']!==null ? (string)$credentials['password_hash'] : (config_value('ADMIN_PASSWORD_HASH') ?: '');
        if ($attempts>=5) { http_response_code(429); exit('تعداد تلاش‌ها بیش از حد مجاز است. دوباره وارد شوید.'); }
        $_SESSION['admin_attempts']=$attempts+1;
        if ($hash==='' || !password_verify((string)($_POST['password'] ?? ''),$hash)) { flash('رمز مدیریت صحیح نیست.','error'); redirect('admin-login'); }
        q("UPDATE users SET role='admin' WHERE id=?",[$u['id']]);
        session_regenerate_id(true); $_SESSION['authenticated_at']=time(); $_SESSION['last_seen']=time(); $_SESSION['admin_verified_uid']=(int)$u['id']; $_SESSION['admin_password_version']=(int)($credentials['password_version'] ?? 0); unset($_SESSION['admin_attempts']);
        redirect('dashboard');
    }
    if ($path==='logout') { logout_user(); flash('از حساب خود خارج شدید.'); redirect(''); }
    return true;
}
