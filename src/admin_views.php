<?php
declare(strict_types=1);

/*
 * Admin panel pages and their routes.
 *
 * Every page here is rendered by the admin shell, not by the student panel:
 * the shell has no site navigation, no "register" entry and no links into the
 * learner area, and it is only reached through the routes at the bottom of this
 * file. Rendering never decides access on its own — admin_route() and
 * admin_handle_post() resolve the owner first and only then choose a page.
 */

function admin_asset_version(string $file): string {
    $stamp=@filemtime(__DIR__.'/../public/assets/'.$file);
    return $stamp===false ? '1' : (string)$stamp;
}

function admin_page_head(string $title,string $description=''): void {
    // Cache-Control, nosniff and the referrer policy are already set by
    // public/index.php for every request; only the admin-specific header is
    // added here so the response never carries duplicates.
    header('X-Robots-Tag: noindex, nofollow');
    echo '<!doctype html><html lang="fa" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="theme-color" content="#201a35">'
        .'<title>'.h($title).' | Noventix</title>'
        .'<meta name="description" content="'.h($description ?: 'پنل مدیریت Noventix').'">'
        .'<meta name="robots" content="noindex,nofollow">'
        .'<link rel="icon" href="/assets/favicon.webp?v=2" type="image/webp">'
        .'<link rel="stylesheet" href="/assets/style.css?v=46">'
        .'<link rel="stylesheet" href="/assets/admin-auth.css?v='.admin_asset_version('admin-auth.css').'">'
        .'</head><body class="nv-admin">';
}

function admin_page_foot(): void {
    echo '<script src="/assets/admin-auth.js?v='.admin_asset_version('admin-auth.js').'" defer></script></body></html>';
}

function admin_brand(): void {
    echo '<header class="nv-admin__brand"><a href="/" class="nv-admin__logo" aria-label="Noventix، صفحه اصلی"><img src="/assets/noventix-logo.webp?v=2" alt="" width="44" height="44"><span lang="en" dir="ltr">Noventix</span></a><span class="nv-admin__brand-tag">پنل مدیریت</span></header>';
}

function admin_gate_open(string $eyebrow,string $heading,string $lead,string $cardClass=''): void {
    echo '<main class="auth-page nv-admin__page"><div class="auth-shell nv-admin__shell">';
    admin_brand();
    echo '<section class="auth-card nv-admin__card '.h($cardClass).'"><span class="nv-admin__eyebrow">'.h($eyebrow).'</span><h1 class="nv-admin__title">'.h($heading).'</h1><p class="nv-admin__lead">'.h($lead).'</p>';
}

function admin_gate_close(string $foot='دسترسی ویژهٔ مالک پلتفرم'): void {
    echo '</section><p class="nv-admin__foot">'.h($foot).'</p></div></main>';
    admin_page_foot();
}

function admin_error_box(array $errors): void {
    $errors=array_values(array_filter(array_map(static fn($e): string => trim((string)$e),$errors)));
    if (!$errors) return;
    echo '<div class="nv-admin__alert" role="alert" tabindex="-1" data-admin-alert>';
    if (count($errors)===1) {
        echo '<p>'.h($errors[0]).'</p>';
    } else {
        echo '<p>فرم کامل نشد؛ موارد زیر را بررسی کنید:</p><ul>';
        foreach ($errors as $error) echo '<li>'.h($error).'</li>';
        echo '</ul>';
    }
    echo '</div>';
}

function admin_password_field(string $id,string $name,string $label,string $autocomplete,string $help='',int $minlength=0): void {
    echo '<label for="'.h($id).'">'.h($label).'<span class="password-field"><input id="'.h($id).'" type="password" name="'.h($name).'" required'.($minlength>0?' minlength="'.$minlength.'"':'').' maxlength="72" autocomplete="'.h($autocomplete).'"'.($help!==''?' aria-describedby="'.h($id).'-help"':'').'><button type="button" class="password-toggle" data-password-toggle="'.h($id).'" aria-controls="'.h($id).'" aria-pressed="false" aria-label="نمایش رمز" title="نمایش رمز"><svg class="password-icon password-icon-show" viewBox="0 0 24 24" aria-hidden="true"><path d="M2 12s3.5-6 10-6 10 6 10 6-3.5 6-10 6S2 12 2 12Z"/><circle cx="12" cy="12" r="2.5"/></svg><svg class="password-icon password-icon-hide" viewBox="0 0 24 24" aria-hidden="true"><path d="m3 3 18 18M10.6 6.2A10.6 10.6 0 0 1 12 6c6.5 0 10 6 10 6a17.5 17.5 0 0 1-3.2 3.7M6.1 6.1C3.4 8 2 12 2 12s3.5 6 10 6a10.6 10.6 0 0 0 3.4-.5"/></svg></button></span></label>';
    if ($help!=='') echo '<p class="fine-print" id="'.h($id).'-help">'.h($help).'</p>';
}

function admin_login_page(array $errors=[],array $old=[],int $status=200): void {
    http_response_code($status);
    // The token (and its cookie) is resolved before anything is echoed, so the
    // form always carries the value the browser was given.
    $csrf=admin_preauth_csrf();
    admin_page_head('ورود به پنل مدیریت','ورود مالک پلتفرم Noventix به پنل مدیریت.');
    admin_gate_open('پنل مدیریت','ورود به پنل مدیریت','برای ادامه، نام کاربری، شماره موبایل و رمز عبور حساب مالک را وارد کنید.');
    admin_error_box($errors);
    echo '<form action="'.h(url('admin/login')).'" method="post" class="stack-form nv-admin__form" data-admin-form>';
    echo '<input type="hidden" name="csrf" value="'.h($csrf).'">';
    echo '<label for="admin-username">نام کاربری<input id="admin-username" name="username" type="text" dir="ltr" required minlength="4" maxlength="32" pattern="[A-Za-z0-9][A-Za-z0-9._-]{3,31}" autocomplete="username" autocapitalize="none" spellcheck="false" value="'.h((string)($old['username'] ?? '')).'"></label>';
    echo '<label for="admin-phone">شماره موبایل<input id="admin-phone" name="phone" type="tel" dir="ltr" required maxlength="15" inputmode="tel" autocomplete="tel" placeholder="09123456789" value="'.h((string)($old['phone'] ?? '')).'"></label>';
    admin_password_field('admin-password','password','رمز عبور','current-password');
    echo '<button class="btn btn-primary nv-admin__submit" type="submit" data-admin-submit><span data-admin-submit-label>ورود به پنل</span></button>';
    echo '</form>';
    echo '<p class="nv-admin__help">دسترسی به این بخش فقط برای مالک پلتفرم است.</p>';
    admin_gate_close();
}

function admin_setup_page(array $errors=[],array $old=[],int $status=200): void {
    http_response_code($status);
    $csrf=admin_preauth_csrf();
    admin_page_head('راه‌اندازی اولیهٔ پنل مدیریت','ساخت حساب مالک Noventix برای نخستین بار.');
    admin_gate_open('راه‌اندازی اولیه','ساخت حساب مالک','این فرم فقط یک بار در دسترس است. نام کاربری، شماره موبایل و رمز عبور خود را انتخاب کنید؛ بعد از ساخت حساب، با همین سه مورد وارد می‌شوید.');
    admin_error_box($errors);
    echo '<form action="'.h(url('admin/setup')).'" method="post" class="stack-form nv-admin__form" data-admin-form>';
    echo '<input type="hidden" name="csrf" value="'.h($csrf).'">';
    echo '<label for="setup-username">نام کاربری<input id="setup-username" name="username" type="text" dir="ltr" required minlength="4" maxlength="32" pattern="[A-Za-z0-9][A-Za-z0-9._-]{3,31}" autocomplete="username" autocapitalize="none" spellcheck="false" aria-describedby="setup-username-help" value="'.h((string)($old['username'] ?? '')).'"></label>';
    echo '<p class="fine-print" id="setup-username-help">۴ تا ۳۲ نویسهٔ انگلیسی؛ حروف، رقم، نقطه، خط تیره یا زیرخط. حروف کوچک و بزرگ یکسان در نظر گرفته می‌شوند.</p>';
    echo '<label for="setup-phone">شماره موبایل<input id="setup-phone" name="phone" type="tel" dir="ltr" required maxlength="15" inputmode="tel" autocomplete="tel" placeholder="09123456789" value="'.h((string)($old['phone'] ?? '')).'"></label>';
    admin_password_field('setup-password','password','رمز عبور','new-password','۱۲ تا ۷۲ نویسه، شامل دست‌کم یک حرف انگلیسی و یک عدد.',12);
    admin_password_field('setup-password-confirmation','password_confirmation','تکرار رمز عبور','new-password');
    admin_password_field('setup-bootstrap-key','bootstrap_key','کلید راه‌اندازی','off','کلید یک‌بارمصرفی که مدیر سرور برای این مرحله تنظیم کرده است.');
    echo '<button class="btn btn-primary nv-admin__submit" type="submit" data-admin-submit><span data-admin-submit-label>ساخت حساب مالک</span></button>';
    echo '</form>';
    echo '<p class="nv-admin__help">این صفحه پس از ساخت حساب مالک به‌طور کامل غیرفعال می‌شود.</p>';
    admin_gate_close();
}

function admin_not_found(): void {
    http_response_code(404);
    admin_page_head('صفحه پیدا نشد','این نشانی در دسترس نیست.');
    admin_gate_open('پنل مدیریت','این صفحه در دسترس نیست','نشانی واردشده معتبر نیست یا دسترسی به آن برای شما باز نیست.');
    echo '<p class="nv-admin__help"><a href="'.h(url('admin')).'">بازگشت به صفحهٔ ورود پنل</a></p>';
    admin_gate_close();
}

// GET dispatch. Nothing here changes state: logout and setup only act on POST.
//
// The panel's own pages are resolved from admin_routes.php: a path that is
// registered and enabled goes to its handler; any other path an authenticated
// owner reaches is answered by the panel's own 404 inside the shell. An
// anonymous request is sent to the entry point before anything about which
// paths exist is said.
function admin_route(string $path): void {
    $owner=admin_current();
    if ($path==='admin/logout') { admin_redirect('admin'); }
    if ($path==='admin/api/dashboard') { admin_api_dashboard(); return; }
    if ($path==='admin/api/analytics') { admin_api_analytics(); return; }
    if ($path==='admin/api/revenue') { admin_api_revenue(); return; }
    if ($path==='admin/api/cohort') { admin_api_cohort(); return; }
    if ($path==='admin') {
        if ($owner!==null) { admin_page_dashboard($owner,$_GET); return; }
        if (admin_bootstrap_available()) { admin_setup_page(); return; }
        if (admin_owner_exists()) { admin_login_page(); return; }
        admin_not_found();
        return;
    }
    if ($path==='admin/setup') {
        if ($owner!==null) admin_redirect('admin');
        if (!admin_bootstrap_available()) { admin_not_found(); return; }
        admin_setup_page();
        return;
    }
    if ($owner===null) admin_require();   // audits the refusal and redirects
    // A user's detail page is the users route plus an id. The id is validated
    // here and the page loads it by primary key, so changing the number in the
    // URL can only reach another user the owner is already allowed to see.
    if (preg_match('~^admin/users/([1-9][0-9]{0,18})$~D',$path,$matches)) {
        admin_page_user_detail($owner,(int)$matches[1],$_GET);
        return;
    }
    // The finance module's detail pages and its CSV export. The export path is
    // checked before the id pattern so "export" is never read as an order id.
    if ($path==='admin/revenue/export') {
        $what=(string)($_GET['what'] ?? '');
        if (!in_array($what,['transactions','subscriptions','revenue'],true)) { admin_page_not_found($owner,$path); return; }
        finance_export($what,$_GET);
        return;
    }
    // Every other table's CSV download. The kind is a closed list, so an unknown
    // value is a panel 404 rather than an error page.
    if ($path==='admin/export') {
        $what=(string)($_GET['what'] ?? '');
        if (!array_key_exists($what,admin_export_kinds())) { admin_page_not_found($owner,$path); return; }
        try {
            admin_export_dispatch($what,$_GET,$owner);
        } catch (Throwable $e) {
            error_log('Admin export failed: '.get_class($e));
            http_response_code(503);
            header('Content-Type: text/plain; charset=utf-8');
            echo 'خروجی در این لحظه ساخته نشد. چند لحظه بعد دوباره تلاش کنید.';
        }
        return;
    }
    if (preg_match('~^admin/revenue/([1-9][0-9]{0,18})$~D',$path,$matches)) {
        admin_page_transaction_detail($owner,(int)$matches[1],$_GET);
        return;
    }
    if (preg_match('~^admin/subscriptions/([1-9][0-9]{0,18})$~D',$path,$matches)) {
        admin_page_subscription_detail($owner,(int)$matches[1],$_GET);
        return;
    }
    // Support: a ticket by its public number, and an attachment by its row id.
    // Both resolve the owner's identity before anything is read or sent.
    if (preg_match('~^admin/support/attachment/([1-9][0-9]{0,18})$~D',$path,$matches)) {
        admin_support_send_attachment($owner,(int)$matches[1]);
        return;
    }
    if (preg_match('~^admin/support/(NV-[A-F0-9]{12})$~D',$path,$matches)) {
        admin_page_support_ticket($owner,$matches[1],$_GET);
        return;
    }
    // One conversation between two accounts. Both ids are validated before the
    // page reads anything, so a guessed number can only reach a real pair.
    if (preg_match('~^admin/messages/([1-9][0-9]{0,18})/([1-9][0-9]{0,18})$~D',$path,$matches)) {
        admin_page_message_thread($owner,(int)$matches[1],(int)$matches[2],$_GET);
        return;
    }
    // Community: the edit and detail pages hang off the list route. Both ids
    // are validated before the page reads anything, so a guessed number can
    // only reach a post the owner is already allowed to manage.
    if (preg_match('~^admin/community/posts/([1-9][0-9]{0,18})/edit$~D',$path,$matches)) {
        admin_page_community_post_edit($owner,(int)$matches[1],$_GET);
        return;
    }
    if (preg_match('~^admin/community/posts/([1-9][0-9]{0,18})$~D',$path,$matches)) {
        admin_page_community_post($owner,(int)$matches[1],$_GET);
        return;
    }
    // Supervision: one report and one suspension, both validated before any
    // row is read, so a guessed number can only reach a real record.
    if (preg_match('~^admin/community/reports/([1-9][0-9]{0,18})$~D',$path,$matches)) {
        admin_page_moderation_report($owner,(int)$matches[1],$_GET);
        return;
    }
    if (preg_match('~^admin/community/suspended-users/([1-9][0-9]{0,18})$~D',$path,$matches)) {
        admin_page_moderation_suspension($owner,(int)$matches[1],$_GET);
        return;
    }
    $route=admin_route_definition($path);
    if ($route!==null && $route['enabled']===true && is_string($route['handler'])) {
        ($route['handler'])($owner,$_GET);
        return;
    }
    admin_audit('admin.route.unknown','denied',$owner['id'],['path'=>$path]);
    admin_page_not_found($owner,$path);
}

// POST dispatch, called from handle_post() before the student CSRF check. It
// claims only its own three paths and returns false for everything else, so the
// existing admin/* form endpoints keep their current handler.
function admin_handle_post(string $path): bool {
    // The users module owns its own two write endpoints; every other panel POST
    // path keeps the behaviour it had.
    if (admin_users_handle_post($path)) return true;
    if (admin_finance_handle_post($path)) return true;
    if (admin_support_handle_post($path)) return true;
    // Supervision first: it claims only its own paths, and the community
    // handler below claims the whole admin/community/ prefix, so the order is
    // what keeps the five supervision endpoints out of that broader claim.
    if (admin_moderation_handle_post($path)) return true;
    if (admin_community_handle_post($path)) return true;
    if (!in_array($path,['admin/login','admin/setup','admin/logout'],true)) return false;

    if ($path==='admin/logout') {
        if (admin_current(false)===null) admin_redirect('admin');
        if (!admin_csrf_valid()) admin_csrf_refuse();
        admin_logout();
        admin_redirect('admin?out=1');
    }

    if ($path==='admin/login') {
        if (admin_current(false)!==null) admin_redirect('admin');
        if (!admin_owner_exists()) { admin_redirect(admin_bootstrap_available() ? 'admin/setup' : 'admin'); }
        if (!admin_preauth_csrf_valid()) admin_csrf_refuse();
        $username=(string)($_POST['username'] ?? '');
        $phone=(string)($_POST['phone'] ?? '');
        $password=(string)($_POST['password'] ?? '');
        $result=admin_login($username,$phone,$password);
        if ($result['ok']) { admin_rotate_preauth_csrf(); admin_redirect('admin'); }
        $status=((int)$result['throttled'])>0 ? 429 : 200;
        // The page is the whole response: without the exit, the router would
        // run afterwards and redirect away from the message just rendered.
        admin_login_page([(string)$result['error']],['username'=>$username,'phone'=>$phone],$status);
        exit;
    }

    // admin/setup
    if (admin_current(false)!==null) admin_redirect('admin');
    if (!admin_bootstrap_available()) { admin_not_found(); return true; }
    if (!admin_preauth_csrf_valid()) admin_csrf_refuse();
    $result=admin_bootstrap_create(
        (string)($_POST['username'] ?? ''),
        (string)($_POST['phone'] ?? ''),
        (string)($_POST['password'] ?? ''),
        (string)($_POST['password_confirmation'] ?? ''),
        (string)($_POST['bootstrap_key'] ?? '')
    );
    if ($result['ok']) { admin_rotate_preauth_csrf(); admin_redirect('admin'); }
    // A request that lost the race finds setup closed; the endpoint is gone for
    // everyone from that moment, so it answers exactly like an unknown path.
    if ($result['code']==='denied' && !admin_bootstrap_available()) { admin_not_found(); exit; }
    $status=$result['code']==='busy' ? 429 : 200;
    admin_setup_page([(string)$result['error']],['username'=>(string)($_POST['username'] ?? ''),'phone'=>(string)($_POST['phone'] ?? '')],$status);
    exit;
}
