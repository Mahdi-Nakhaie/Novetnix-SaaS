<?php
declare(strict_types=1);

class PaymentError extends RuntimeException {}

// The local gateway is a self-hosted checkout page. It never charges anything
// and never grants access on its own: the learner must press the pay button and
// the order is then verified through the same server-side path as a real
// gateway callback. It is only used when no real gateway is configured.
function payment_sandbox_enabled(): bool {
    return !payment_ready() && (string)config_value('PAYMENT_SANDBOX','1')==='1';
}
// A sandbox order is only "paid" when the learner explicitly confirms it on the
// sandbox page; the amount always comes from the stored order row.
function payment_sandbox_verify(array $order): array {
    if ((int)$order['amount_rial']<=0) return ['code'=>-1];
    return ['code'=>100,'ref_id'=>(string)random_int(100000000,999999999)];
}
function payment_ready(): bool {
    $base=(string)config_value('PAYMENT_BASE_URL','');
    $url=parse_url($base);
    return (bool)config_value('ZARINPAL_MERCHANT_ID') && is_array($url) && ($url['scheme'] ?? '')==='https' && !empty($url['host']) && !isset($url['user']) && !isset($url['pass']) && !isset($url['query']) && !isset($url['fragment']) && in_array($url['path'] ?? '',['','/'],true) && function_exists('curl_init');
}
function payment_available(): bool { return payment_ready() || payment_sandbox_enabled(); }
function payment_sandbox_authority(): string { return 'S'.bin2hex(random_bytes(17)); }
function payment_api(string $operation,array $payload): array {
    if (!in_array($operation,['request','verify'],true) || !payment_ready()) throw new PaymentError('درگاه هنوز توسط مدیر تنظیم نشده است.');
    $payload['merchant_id']=(string)config_value('ZARINPAL_MERCHANT_ID');
    $curl=curl_init('https://payment.zarinpal.com/pg/v4/payment/'.$operation.'.json');
    $body='';
    curl_setopt_array($curl,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>json_encode($payload,JSON_THROW_ON_ERROR),CURLOPT_HTTPHEADER=>['Content-Type: application/json','Accept: application/json'],CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>20,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_PROXY=>'',CURLOPT_WRITEFUNCTION=>static function($handle,string $chunk) use (&$body): int { if (strlen($body)+strlen($chunk)>65536) return 0; $body.=$chunk; return strlen($chunk); }]);
    $ok=curl_exec($curl); $status=(int)curl_getinfo($curl,CURLINFO_RESPONSE_CODE); curl_close($curl);
    if ($ok===false || $status<200 || $status>=300) throw new PaymentError('ارتباط با زرین‌پال ناموفق بود؛ وضعیت پرداخت نامشخص است. از تاریخچه دوباره بررسی کنید.');
    $result=json_decode($body,true);
    if (!is_array($result)) throw new PaymentError('پاسخ درگاه معتبر نیست؛ پرداخت تأیید نشده است.');
    return $result;
}
function payment_authority(string $authority): bool { return (bool)preg_match('/^A[a-zA-Z0-9]{35}$/D',$authority); }
// The single backend answer to "can this plan be bought right now?". A plan is
// purchasable when it exists, is not Free, carries a positive price and the
// storefront can actually take money. A plan's value is its own capabilities —
// never a course, because buying Pro must not buy a paid course.
function plan_is_purchasable(string $plan): bool {
    if (!isset(PLANS[$plan]) || $plan==='free') return false;
    if ((int)PLANS[$plan]['price']<=0) return false;
    return COMMERCE_ENABLED && payment_available();
}
function plan_purchase_button(string $plan,string $class='btn btn-primary',string $label=''): void {
    form_start('payment/start');
    echo '<input type="hidden" name="plan" value="'.h($plan).'"><input type="hidden" name="request_key" value="'.bin2hex(random_bytes(16)).'"><button class="'.h($class).'" type="submit">'.h($label!=='' ? $label : 'خرید پلن · '.money((int)PLANS[$plan]['price'])).'</button></form>';
}
function payment_resume(): never {
    $u=require_user();
    $pending=$_SESSION['pending_plan_purchase'] ?? null;
    unset($_SESSION['pending_plan_purchase']);
    if (!is_array($pending) || (int)($pending['expires_at'] ?? 0)<time()) redirect('courses#plans');
    $_POST=['plan'=>$pending['plan'],'request_key'=>$pending['request_key']];
    payment_start($u);
}
function payment_start(array $u): never {
    $selected=(string)($_POST['plan'] ?? ''); $key=(string)($_POST['request_key'] ?? '');
    if (!COMMERCE_ENABLED || !payment_available()) { flash('درگاه پرداخت در دسترس نیست؛ مبلغی دریافت و اشتراکی فعال نشد.','error'); redirect('dashboard/subscription'); }
    if (!isset(PLANS[$selected]) || PLANS[$selected]['price']<=0 || !preg_match('/^[a-f0-9]{32}$/D',$key)) { http_response_code(422); exit('درخواست خرید معتبر نیست.'); }
    if (!plan_is_purchasable($selected)) { flash('این پلن فعلاً برای خرید در دسترس نیست.','error'); redirect('dashboard/subscription'); }
    $pdo=db(); $pdo->beginTransaction();
    try {
        q('UPDATE users SET name=name WHERE id=?',[$u['id']]);
        $existing=q('SELECT * FROM payment_orders WHERE user_id=? AND request_key=?',[$u['id'],$key])->fetch();
        if ($existing) { $pdo->commit(); if ($existing['authority'] && $existing['status']!=='paid') { payment_redirect((string)$existing['authority']); } flash('این درخواست قبلاً ثبت شده است؛ تاریخچه را بررسی کنید.'); redirect('dashboard/payment-history'); }
        if ((int)q('SELECT COUNT(*) FROM payment_orders WHERE user_id=? AND created_at>?',[$u['id'],gmdate('Y-m-d H:i:s',time()-60)])->fetchColumn()>=5) { $pdo->commit(); flash('یک دقیقه بعد دوباره تلاش کنید.','error'); redirect('dashboard/subscription'); }
        $amount=(int)PLANS[$selected]['price']*10;
        q('INSERT INTO payment_orders(user_id,plan,amount_rial,request_key,status) VALUES (?,?,?,?,?)',[$u['id'],$selected,$amount,$key,'requesting']);
        $id=(int)$pdo->lastInsertId(); $pdo->commit();
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
    if (payment_sandbox_enabled()) {
        $authority=payment_sandbox_authority();
        q("UPDATE payment_orders SET authority=?,status='pending' WHERE id=?",[$authority,$id]);
        payment_redirect($authority);
    }
    try {
        $result=payment_api('request',['amount'=>$amount,'currency'=>'IRR','description'=>'اشتراک '.BILLING_PERIOD_DAYS.' روزه '.PLANS[$selected]['name'].' / '.$id,'callback_url'=>rtrim((string)config_value('PAYMENT_BASE_URL'),'/').'/payment/zarinpal/callback','metadata'=>['mobile'=>$u['phone']],'order_id'=>(string)$id]);
        $data=$result['data'] ?? [];
        if (($data['code'] ?? 0)!==100 || !payment_authority((string)($data['authority'] ?? ''))) throw new PaymentError('ساخت پرداخت در زرین‌پال موفق نبود.');
        q("UPDATE payment_orders SET authority=?,status='pending' WHERE id=?",[$data['authority'],$id]);
        payment_redirect($data['authority']);
    } catch (PaymentError $e) {
        q("UPDATE payment_orders SET status='request_failed' WHERE id=? AND status='requesting'",[$id]);
        flash($e->getMessage(),'error'); redirect('dashboard/payment-history');
    }
}
// Sends the learner to the right checkout: the sandbox page for sandbox
// authorities, Zarinpal for real ones.
function payment_redirect(string $authority): never {
    if (str_starts_with($authority,'S')) { header('Location: '.url('payment/sandbox/'.$authority)); exit; }
    header('Location: https://payment.zarinpal.com/pg/StartPay/'.$authority); exit;
}
function payment_grant(int $id,array $verification): bool {
    $code=$verification['code'] ?? 0;
    $ref=(string)($verification['ref_id'] ?? '');
    if (!in_array($code,[100,101],true) || !preg_match('/^[0-9]{1,64}$/D',$ref)) return false;
    $order=q('SELECT * FROM payment_orders WHERE id=?',[$id])->fetch();
    if (!$order) return false;
    $pdo=db(); $pdo->beginTransaction();
    try {
        q('UPDATE users SET name=name WHERE id=?',[$order['user_id']]);
        $order=q('SELECT * FROM payment_orders WHERE id=?',[$id])->fetch();
        if ($order['status']==='paid') { $pdo->commit(); return true; }
        $now=gmdate('Y-m-d H:i:s');
        $fromPlan=plan_for(['id'=>$order['user_id']]);
        $end=q("SELECT MAX(expires_at) FROM subscriptions WHERE user_id=? AND plan=? AND status='active' AND expires_at>?",[$order['user_id'],$order['plan'],$now])->fetchColumn();
        $expires=entitlement_period_end(max(time(),$end?strtotime($end.' UTC'):0));
        q("UPDATE subscriptions SET status='expired' WHERE user_id=? AND status='active'",[$order['user_id']]);
        q("INSERT INTO subscriptions(user_id,plan,status,starts_at,expires_at) VALUES (?,?,'active',?,?)",[$order['user_id'],$order['plan'],$now,$expires]);
        $subscription=(int)$pdo->lastInsertId();
        ws_subscription_changed((int)$order['user_id'],$fromPlan,(string)$order['plan']);
        q("UPDATE payment_orders SET status='paid',ref_id=?,subscription_id=?,paid_at=?,verify_code=? WHERE id=?",[$ref,$subscription,$now,$code,$id]);
        $pdo->commit(); return true;
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
}
function payment_verify_order(array $order): bool {
    if ($order['status']==='paid') return true;
    if (str_starts_with((string)$order['authority'],'S')) {
        $data=payment_sandbox_verify($order);
    } else {
        $result=payment_api('verify',['amount'=>(int)$order['amount_rial'],'authority'=>$order['authority']]);
        $data=$result['data'] ?? [];
    }
    if (($order['plan'] ?? '')==='cart') return payment_grant_cart($order,$data);
    if (payment_grant((int)$order['id'],$data)) return true;
    q("UPDATE payment_orders SET verify_code=? WHERE id=? AND status<>'paid'",[(int)($data['code'] ?? 0),$order['id']]);
    return false;
}
// The sandbox checkout page. It shows the stored order (never a browser-supplied
// amount) and only the owner of the order can confirm or cancel it.
function payment_sandbox_page(string $authority): void {
    $u=require_user();
    $order=q('SELECT * FROM payment_orders WHERE authority=? AND user_id=?',[$authority,(int)$u['id']])->fetch();
    if (!$order) { http_response_code(404); exit('سفارش پیدا نشد.'); }
    if ($order['status']==='paid') { flash('این سفارش قبلاً پرداخت شده است.'); redirect('dashboard/payment-history'); }
    $items=($order['plan'] ?? '')==='cart' ? (json_decode((string)($order['cart_json'] ?? ''),true) ?: []) : [];
    $title=($order['plan'] ?? '')==='cart' ? 'سبد خرید Noventix' : 'اشتراک '.PLANS[$order['plan']]['name'];
    head_page('پرداخت سفارش','صفحهٔ پرداخت امن Noventix برای تکمیل سفارش و فعال‌سازی دسترسی.'); notice();
    echo '<main class="auth-page"><div class="auth-shell"><section class="auth-card sandbox-gateway"><span class="eyebrow">درگاه پرداخت</span><h1>'.$title.'</h1><p class="muted">مبلغ سفارش را بررسی کن و برای فعال‌سازی دسترسی، پرداخت را تأیید کن.</p><div class="sandbox-summary"><div><span>مبلغ قابل پرداخت</span><strong>'.money(intdiv((int)$order['amount_rial'],10)).'</strong></div><div><span>شمارهٔ سفارش</span><strong dir="ltr">'.h((string)$order['id']).'</strong></div><div><span>وضعیت</span><strong>در انتظار پرداخت</strong></div></div>';
    if ($items) { echo '<ul class="sandbox-items">'; foreach ($items as $item) echo '<li><span>'.h((string)($item['title'] ?? '')).'</span><strong>'.money((int)($item['price'] ?? 0)).'</strong></li>'; echo '</ul>'; }
    form_start('payment/sandbox/confirm','stack-form');
    echo '<input type="hidden" name="authority" value="'.h($authority).'"><button class="btn btn-primary">پرداخت و فعال‌سازی دسترسی</button></form>';
    form_start('payment/sandbox/cancel','stack-form');
    echo '<input type="hidden" name="authority" value="'.h($authority).'"><button class="btn btn-outline">انصراف از پرداخت</button></form>';
    echo '</section></div></main>'; foot_page();
}
function payment_sandbox_confirm(array $u): never {
    $authority=(string)($_POST['authority'] ?? '');
    $order=q('SELECT * FROM payment_orders WHERE authority=? AND user_id=?',[$authority,(int)$u['id']])->fetch();
    if (!$order || !str_starts_with($authority,'S')) { http_response_code(404); exit('سفارش پیدا نشد.'); }
    if ($order['status']==='paid') { flash('این سفارش قبلاً پرداخت شده است.'); redirect('dashboard/payment-history'); }
    $paid=payment_verify_order($order);
    flash($paid?'پرداخت تأیید شد و دسترسی فعال شد.':'پرداخت تأیید نشد.','success');
    redirect('dashboard/payment-history');
}
function payment_sandbox_cancel(array $u): never {
    $authority=(string)($_POST['authority'] ?? '');
    $order=q('SELECT * FROM payment_orders WHERE authority=? AND user_id=?',[$authority,(int)$u['id']])->fetch();
    if ($order && $order['status']!=='paid') q("UPDATE payment_orders SET status='cancelled' WHERE id=?",[$order['id']]);
    flash('پرداخت لغو شد و سفارش بسته شد.','error');
    redirect(($order['plan'] ?? '')==='cart'?'cart':'dashboard/subscription');
}
function payment_callback(): never {
    $authority=$_GET['Authority'] ?? '';
    if (!is_string($authority) || !payment_authority($authority)) { http_response_code(400); exit('شناسه پرداخت معتبر نیست.'); }
    $order=q('SELECT * FROM payment_orders WHERE authority=?',[$authority])->fetch();
    if (!$order) { http_response_code(404); exit('پرداخت پیدا نشد.'); }
    if (strtoupper((string)($_GET['Status'] ?? ''))!=='OK') { q("UPDATE payment_orders SET status='cancelled' WHERE id=? AND status<>'paid'",[$order['id']]); flash('پرداخت لغو شد و سفارش بسته شد.','error'); redirect(($order['plan'] ?? '')==='cart'?'cart':'dashboard/subscription'); }
    try { $paid=payment_verify_order($order); $message=$paid?'پرداخت تأیید شد و دسترسی خریداری‌شده فعال شد.':'پرداخت تأیید نشد. اگر مبلغی کسر شده، تاریخچه پرداخت را بررسی کنید.'; }
    catch (PaymentError $e) { $message=$e->getMessage(); }
    flash($message,isset($paid)&&$paid?'success':'error'); redirect('dashboard/payment-history');
}
function payment_checkout(): void {
    global $plan;
    $ready=payment_available();
    echo '<div class="sub-hero"><div><span class="eyebrow">اشتراک Noventix</span><h1>پلن مناسب مسیرت را انتخاب کن</h1><p>هر پلن دسترسی به بخشی از محتوای منتشرشده را باز می‌کند. اشتراک '.h(plan_period_phrase()).' است و پس از تأیید پرداخت فعال می‌شود.</p></div><div class="sub-current"><span>پلن فعلی</span><strong>'.h(PLANS[$plan]['name']).'</strong></div></div>';
    // Both plans are shown, Free first. Free is the base every account starts
    // on, so it is not for sale: its card states the plan and marks itself as
    // the current one when it is, instead of offering a purchase that does not
    // exist.
    $shown=array_values(array_filter(array_keys(PLANS),static fn(string $id): bool=>$id==='free'||plan_is_available($id)));
    echo '<div class="sub-plans sub-plans--'.h((string)count($shown)).'">';
    foreach ($shown as $key) {
        $p=PLANS[$key];
        $isFree=$key==='free';
        $purchasable=!$isFree && plan_is_purchasable($key);
        $featured=$key==='pro';
        echo '<article class="sub-plan'.($featured?' is-featured':'').($isFree?' is-free-plan':'').'" data-plan="'.h($key).'">';
        if ($featured) echo '<span class="sub-plan-flag">پیشنهاد ما</span>';
        if ($isFree && $plan==='free') echo '<span class="sub-plan-flag sub-plan-flag--current">پلن فعلی شما</span>';
        echo '<header class="sub-plan-head"><h2>'.h($p['name']).'</h2><span class="sub-plan-tag">'.h($p['tag']).'</span></header>';
        echo '<p class="sub-plan-summary">'.h($p['summary']).'</p>';
        echo '<div class="sub-plan-price">'.($isFree
            ? 'رایگان<small>برای همیشه</small>'
            : money((int)$p['price']).'<small>/ '.plan_period_label().'</small>').'</div>';
        echo '<ul class="sub-plan-features">';
        foreach (plan_features($key) as $feature) echo '<li>'.h($feature).'</li>';
        echo '</ul>';
        // A subscription buys plan capabilities; it never buys a course.
        echo '<p class="sub-plan-note">'.($isFree
            ? 'این پلن بدون پرداخت و بدون تاریخ پایان برای همهٔ حساب‌ها فعال است.'
            : 'دوره‌های پولی جدا از اشتراک خریداری می‌شوند.').'</p>';
        if ($isFree) {
            echo '<div class="sub-plan-form"><span class="pricing-cta-note btn btn-outline full" aria-disabled="true">'.($plan==='free'?'پلن فعلی شما':'همیشه در دسترس').'</span></div>';
        } else {
            form_start('payment/start','sub-plan-form');
            echo '<input type="hidden" name="plan" value="'.h($key).'"><input type="hidden" name="request_key" value="'.bin2hex(random_bytes(16)).'"><button class="btn '.($featured?'btn btn-primary':'btn btn-outline').' full"'.(!$purchasable?' disabled':'').'>'.($purchasable?'خرید پلن '.h($p['name']):'این پلن به‌زودی').'</button></form>';
        }
        echo '</article>';
    }
    echo '</div>';
    echo '<section class="sub-compare"><div class="section-header"><span class="eyebrow">مقایسهٔ پلن‌ها</span><h2>پلن پرو در برابر پلن رایگان</h2></div><div class="sub-compare-scroll" role="region" tabindex="0" aria-label="جدول مقایسهٔ امکانات پلن رایگان و پرو"><table class="sub-compare-table"><caption>مقایسهٔ کامل امکانات پلن رایگان و پرو</caption><thead><tr><th scope="col">امکانات</th>';
    // One column per plan the table compares, Free and Pro alike, so a reader
    // never sees Pro's figures under a single heading.
    foreach ($shown as $key) echo '<th scope="col">'.h(PLANS[$key]['name']).'</th>';
    $columns=count($shown)+1;
    echo '</tr></thead><tbody>';
    // Rows come from the same table the public page renders, figures included
    // from PLANS, so the panel can never show a value the backend disagrees with.
    $rows=[];
    $table=comparison_table();
    foreach (COMPARISON_GROUPS as $group=>$labels) {
        $rows[]=['__group'=>$group];
        foreach ($labels as $label) if (isset($table[$label])) $rows[]=['__row'=>[$label,$table[$label]]];
    }
    foreach ($rows as $row) {
        if (isset($row['__group'])) { echo '<tr class="plan-comparison-group"><th scope="rowgroup" colspan="'.$columns.'">'.h($row['__group']).'</th></tr>'; continue; }
        [$label,$values]=$row['__row'];
        echo '<tr><th scope="row">'.h($label).'</th>'; foreach (array_slice($values,0,count($shown)) as $value) echo '<td>'.comparison_cell($value).'</td>'; echo '</tr>';
    }
    echo '</tbody></table></div></section>';
    echo '<section class="sub-terms"><h2>شرایط پرداخت</h2><div class="sub-terms-grid">';
    foreach ([
        ['مدت اشتراک','هر پرداخت یک دورهٔ '.plan_period_phrase().' فعال می‌کند و از لحظهٔ تأیید پرداخت محاسبه می‌شود.'],
        ['تمدید','تمدید همان پلن به زمان باقی‌ماندهٔ شما اضافه می‌شود و روزی از دست نمی‌رود.'],
        ['تغییر پلن','با تغییر پلن، دورهٔ جدید از همان روز شروع می‌شود و ماندهٔ پلن قبلی منتقل نمی‌شود.'],
        ['فعال‌سازی','دسترسی فقط پس از تأیید پرداخت توسط درگاه فعال می‌شود؛ ثبت درخواست به‌تنهایی اشتراک نمی‌سازد.'],
        ['بازگشت وجه','اگر پرداخت تأیید نشود، مبلغی به حساب شما اضافه نمی‌شود. برای پیگیری از تاریخچهٔ پرداخت استفاده کنید.'],
        ['پایان دوره','با پایان دوره دسترسی به محتوای همان پلن متوقف می‌شود؛ حساب و پروژه‌های شما حذف نمی‌شوند.'],
    ] as [$title,$text]) echo '<article class="sub-term"><h3>'.h($title).'</h3><p>'.h($text).'</p></article>';
    echo '</div><div class="sub-terms-actions">'; linkto('dashboard/payment-history','تاریخچه و بررسی مجدد پرداخت‌ها','btn btn-outline'); linkto('courses#plans','مشاهدهٔ پلن‌ها','btn btn-outline'); echo '</div></section>';
}
function payment_history(array $u,bool $admin=false): void {
    $rows=q('SELECT * FROM payment_orders'.($admin?'':' WHERE user_id=?').' ORDER BY id DESC LIMIT 100',$admin?[]:[$u['id']])->fetchAll();
    echo '<section class="panel-card"><h2>تاریخچهٔ سفارش‌ها و پرداخت‌ها</h2><p>هر سفارش فقط پس از تأیید پرداخت، دسترسی خریداری‌شده را فعال می‌کند.</p>';
    if (!$rows) echo '<p>هنوز تراکنشی ثبت نشده است.</p>';
    $statusLabels=['paid'=>'پرداخت‌شده','pending'=>'در انتظار پرداخت','cancelled'=>'لغوشده','failed'=>'ناموفق','request_failed'=>'ناموفق','requesting'=>'در حال ثبت'];
    foreach ($rows as $r) { $label=($r['plan'] ?? '')==='cart' ? 'سبد خرید' : (PLANS[$r['plan']]['name'] ?? 'پرداخت'); echo '<article><h3>'.h($label).' — '.money(intdiv((int)$r['amount_rial'],10)).'</h3><p>وضعیت: '.h($statusLabels[$r['status']] ?? $r['status']).' · پیگیری: '.h($r['ref_id'] ?? '—').'</p>'; if (!$admin && $r['authority'] && $r['status']!=='paid') { form_start('payment/retry'); echo '<input type="hidden" name="id" value="'.(int)$r['id'].'"><button class="btn btn-outline">بررسی مجدد پرداخت</button></form>'; } echo '</article>'; }
    echo '</section>';
}

// The price always comes from COURSE_PRICES; the level-based fallback only
// covers courses an administrator publishes without an explicit price.
function course_product_price(array $course): int {
    if (isset(COURSE_PRICES[$course['slug'] ?? ''])) return (int)COURSE_PRICES[$course['slug']];
    return match ($course['level'] ?? '') {
        'مقدماتی' => 4900000,
        'متوسط' => 9900000,
        default => 9900000,
    };
}
/* The cart holds courses and nothing else: a plan's button opens the checkout
 * directly, so a subscription is never reviewed beside a course and never waits
 * in a basket. $withPlans exists only to re-price an order that was stored
 * before that rule, so an older pending cart can still be verified. */
function cart_catalog(bool $withPlans=false): array {
    $items=[];
    foreach (q("SELECT slug,title,description FROM courses WHERE status='published' ORDER BY id")->fetchAll() as $course) {
        $slug=(string)$course['slug'];
        $items['course:'.$slug]=['key'=>'course:'.$slug,'type'=>'course','slug'=>$slug,'title'=>$course['title'],'description'=>$course['description'],'price'=>course_product_price($course),'cover'=>COURSE_PROFILES[$slug]['cover'] ?? null];
    }
    if ($withPlans) foreach (PLANS as $key=>$plan) if ($key!=='free' && (int)$plan['price']>0) $items['plan:'.$key]=['key'=>'plan:'.$key,'type'=>'plan','slug'=>$key,'title'=>'پلن '.$plan['name'],'description'=>$plan['summary'],'price'=>(int)$plan['price'],'cover'=>null];
    return $items;
}
function cart_items(): array {
    $catalog=cart_catalog(); $items=[];
    foreach ((array)($_SESSION['cart'] ?? []) as $key=>$quantity) if (isset($catalog[$key]) && (int)$quantity===1) $items[$key]=$catalog[$key];
    return $items;
}
function cart_total(array $items): int { return array_sum(array_column($items,'price')); }
function cart_add(string $key): never {
    // A plan is bought from its own card, straight into the gateway; a request
    // that tries to put one in the basket is sent to the plan section instead.
    if (str_starts_with($key,'plan:')) { flash('پلن‌ها مستقیم از صفحهٔ اشتراک خریداری می‌شوند و به سبد خرید اضافه نمی‌شوند.','error'); redirect('courses#plans'); }
    $catalog=cart_catalog();
    if (!isset($catalog[$key])) { flash('این محصول دیگر در دسترس نیست.','error'); redirect('cart'); }
    $u=user();
    if ($u && $catalog[$key]['type']==='course' && entitlement_course_purchased($u,$catalog[$key]['slug'])) { flash('این دوره را قبلاً خریده‌اید و در مسیر یادگیری شماست.'); redirect('dashboard/learning'); }
    $_SESSION['cart']=$_SESSION['cart'] ?? [];
    if (count($_SESSION['cart'])>=20 && !isset($_SESSION['cart'][$key])) { flash('سبد خرید به سقف مجاز رسیده است.','error'); redirect('cart'); }
    $_SESSION['cart'][$key]=1; flash('محصول به سبد خرید اضافه شد.'); redirect('cart');
}
function cart_remove(string $key): never { unset($_SESSION['cart'][$key]); flash('محصول از سبد خرید حذف شد.'); redirect('cart'); }
function cart_clear(): never { unset($_SESSION['cart']); flash('سبد خرید خالی شد.'); redirect('cart'); }
function payment_cart_start(array $u): never {
    if (!COMMERCE_ENABLED || !payment_available()) { flash('درگاه پرداخت در دسترس نیست؛ مبلغی دریافت نشد.','error'); redirect('cart'); }
    $items=cart_items();
    if (!$items) { flash('سبد خرید شما خالی است.','error'); redirect('cart'); }
    $key=bin2hex(random_bytes(16)); $amount=cart_total($items); $json=json_encode(array_values($items),JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
    $pdo=db(); $pdo->beginTransaction();
    try {
        // The amount is recomputed from the catalog inside the transaction, so a
        // tampered session or a price change can never lower the charged total.
        $fresh=cart_items();
        if (!$fresh || cart_total($fresh)!==$amount) { $pdo->rollBack(); flash('سبد خرید تغییر کرده است؛ دوباره بررسی کنید.','error'); redirect('cart'); }
        q('INSERT INTO payment_orders(user_id,plan,amount_rial,amount_toman,request_key,status,cart_json) VALUES (?,?,?,?,?,?,?)',[$u['id'],'cart',$amount*10,$amount,$key,'requesting',$json]);
        $id=(int)$pdo->lastInsertId(); $pdo->commit();
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
    if (payment_sandbox_enabled()) {
        $authority=payment_sandbox_authority();
        q("UPDATE payment_orders SET authority=?,status='pending' WHERE id=?",[$authority,$id]);
        payment_redirect($authority);
    }
    try {
        $result=payment_api('request',['amount'=>$amount*10,'currency'=>'IRR','description'=>'خرید سبد Noventix / '.$id,'callback_url'=>rtrim((string)config_value('PAYMENT_BASE_URL'),'/').'/payment/zarinpal/callback','metadata'=>['mobile'=>$u['phone']],'order_id'=>(string)$id]);
        $data=$result['data'] ?? [];
        if (($data['code'] ?? 0)!==100 || !payment_authority((string)($data['authority'] ?? ''))) throw new PaymentError('ساخت پرداخت در زرین‌پال موفق نبود.');
        q("UPDATE payment_orders SET authority=?,status='pending' WHERE id=?",[$data['authority'],$id]);
        payment_redirect($data['authority']);
    } catch (PaymentError $e) { q("UPDATE payment_orders SET status='request_failed' WHERE id=? AND status='requesting'",[$id]); flash($e->getMessage(),'error'); redirect('cart'); }
}
function payment_grant_cart(array $order,array $verification): bool {
    if (!in_array($verification['code'] ?? 0,[100,101],true) || !preg_match('/^[0-9]{1,64}$/D',(string)($verification['ref_id'] ?? ''))) return false;
    $items=json_decode((string)($order['cart_json'] ?? ''),true);
    if (!is_array($items) || !$items) return false;
    $pdo=db(); $pdo->beginTransaction();
    try {
        $existing=q('SELECT status FROM payment_orders WHERE id=?',[$order['id']])->fetchColumn();
        if ($existing==='paid') { $pdo->commit(); return true; }
        // The stored cart is re-priced from the catalog; a course whose price
        // changed since checkout is refused instead of being granted for less.
        $catalog=cart_catalog(true); $plan=null;
        foreach ($items as $item) {
            $key=(string)($item['key'] ?? '');
            if (!isset($catalog[$key]) || (int)$catalog[$key]['price']!==(int)($item['price'] ?? -1)) { $pdo->rollBack(); return false; }
            if (($item['type'] ?? '')==='course') {
                if (db()->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql') q('INSERT IGNORE INTO enrollments(user_id,course_slug) VALUES (?,?)',[$order['user_id'],$item['slug']]);
                else q('INSERT OR IGNORE INTO enrollments(user_id,course_slug) VALUES (?,?)',[$order['user_id'],$item['slug']]);
                // The purchase row is the permanent course entitlement; it
                // survives a lapsed subscription and is what the admin panel reads.
                if (db()->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql') q('INSERT IGNORE INTO course_purchases(user_id,course_slug,order_id) VALUES (?,?,?)',[$order['user_id'],$item['slug'],$order['id']]);
                else q('INSERT OR IGNORE INTO course_purchases(user_id,course_slug,order_id) VALUES (?,?,?)',[$order['user_id'],$item['slug'],$order['id']]);
            }
            if (($item['type'] ?? '')==='plan') $plan=$item['slug'];
        }
        $subscriptionId=null;
        if ($plan && isset(PLANS[$plan])) {
            $now=gmdate('Y-m-d H:i:s'); $expires=entitlement_period_end(time());
            $fromPlan=plan_for(['id'=>$order['user_id']]);
            q("UPDATE subscriptions SET status='expired' WHERE user_id=? AND status='active'",[$order['user_id']]);
            q("INSERT INTO subscriptions(user_id,plan,status,starts_at,expires_at) VALUES (?,?,'active',?,?)",[$order['user_id'],$plan,$now,$expires]);
            $subscriptionId=(int)$pdo->lastInsertId();
            ws_subscription_changed((int)$order['user_id'],$fromPlan,$plan);
        }
        q("UPDATE payment_orders SET status='paid',ref_id=?,subscription_id=?,paid_at=?,verify_code=? WHERE id=?",[(string)$verification['ref_id'],$subscriptionId,gmdate('Y-m-d H:i:s'),(int)$verification['code'],$order['id']]);
        $pdo->commit(); return true;
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
}
function cart_page(): void {
    $items=cart_items(); $catalog=cart_catalog(); $total=cart_total($items); $available=array_values(array_filter($catalog,fn(array $item): bool=>!isset($items[$item['key']])));
    echo '<main class="cart-page container section"><div class="cart-heading"><div><span class="eyebrow">سبد انتخاب‌های تو</span><h1>قبل از شروع، انتخابت را مرور کن.</h1><p>دوره‌های انتخابی‌ات را یک‌جا ببین. مبلغ نهایی پیش از انتقال به درگاه پرداخت در سمت سرور محاسبه می‌شود.</p></div><div class="cart-heading-mark" aria-hidden="true"><span>۰۱</span><strong>مرور<br>و پرداخت</strong></div></div>';
    if (!$items) {
        echo '<section class="cart-empty" aria-labelledby="cart-empty-title"><div class="cart-empty-mark" aria-hidden="true">＋</div><span class="eyebrow">هنوز چیزی انتخاب نشده</span><h2 id="cart-empty-title">سبدت آمادهٔ اولین انتخاب توست.</h2><p>یک دورهٔ مناسب مسیرت را انتخاب کن و یادگیری را هدفمندتر ادامه بده.</p><div class="cart-empty-actions">'; linkto('course/'.FREE_COURSE_SLUG,'شروع با دورهٔ رایگان','btn btn-primary'); linkto('projects','دیدن پروژه‌های عملی','btn btn-outline'); echo '</div></section>';
    } else {
        echo '<div class="cart-layout"><section class="cart-items-card" aria-labelledby="cart-items-title"><div class="cart-card-heading"><div><span class="eyebrow">انتخاب‌های تو</span><h2 id="cart-items-title">دوره‌های سبد <span>('.fa(count($items)).')</span></h2></div>'; linkto('cart/clear','خالی‌کردن سبد','cart-clear-link'); echo '</div><div class="cart-course-grid">';
        // Every item is a course card: the course's own poster, its name, one
        // line about it, its price and the way out. The grid gives each card the
        // same width instead of one wide row per item.
        foreach ($items as $item) {
            $slug=(string)($item['slug'] ?? '');
            $cover=$item['cover'] ?? null;
            $href=url('course/'.$slug);
            echo '<article class="cart-course">'
                .'<a class="cart-course__cover" href="'.h($href).'" tabindex="-1" aria-hidden="true">'
                .($cover!==null
                    ? '<img src="'.h(url((string)$cover['src'])).'" alt="" width="'.(int)$cover['width'].'" height="'.(int)$cover['height'].'" loading="lazy" decoding="async">'
                    : '<span class="cart-course__glyph" aria-hidden="true">⌘</span>')
                .'</a>'
                .'<div class="cart-course__body">'
                .'<span class="pill">دورهٔ آموزشی</span>'
                .'<h3><a href="'.h($href).'">'.h($item['title']).'</a></h3>'
                .'<p>'.h($item['description']).'</p>'
                .'<div class="cart-course__foot"><strong>'.money((int)$item['price']).'</strong>'
                .'<form method="post" action="'.h(url('cart/remove')).'"><input type="hidden" name="csrf" value="'.h(csrf()).'"><input type="hidden" name="key" value="'.h($item['key']).'"><button class="cart-remove" type="submit">حذف از سبد</button></form></div>'
                .'</div></article>';
        }
        echo '</div><div class="cart-benefits"><div><span aria-hidden="true">✓</span><p><strong>پرداخت امن</strong><small>پرداخت از مسیر درگاه امن</small></p></div><div><span aria-hidden="true">↗</span><p><strong>شروع سریع</strong><small>فعال‌سازی پس از پرداخت</small></p></div><div><span aria-hidden="true">∞</span><p><strong>بدون هزینهٔ ارسال</strong><small>تمام محصولات دیجیتال‌اند</small></p></div></div></section><aside class="cart-summary" aria-labelledby="cart-summary-title"><div class="summary-kicker"><span class="eyebrow">خلاصهٔ سفارش</span><span class="summary-secure">قفل امن</span></div><h2 id="cart-summary-title">پرداخت تو</h2><div class="summary-lines"><div><span>جمع اقلام</span><strong>'.money($total).'</strong></div><div><span>تخفیف</span><strong class="summary-muted">فعلاً ندارد</strong></div><div><span>هزینهٔ ارسال</span><strong class="summary-free">رایگان</strong></div></div><div class="summary-total"><span>مبلغ نهایی</span><strong>'.money($total).'</strong></div>';
        form_start('cart/checkout','cart-checkout-form'); echo '<button class="btn btn-primary cart-checkout" type="submit">ادامه و پرداخت <span aria-hidden="true">←</span></button></form>';
        echo '<p class="summary-note">با ادامه، به درگاه امن پرداخت منتقل می‌شوی.</p></aside></div>';
    }
    if ($available) { echo '<section class="cart-recommendations" aria-labelledby="cart-recommendations-title"><div class="cart-card-heading"><div><span class="eyebrow">برای مسیر بعدی</span><h2 id="cart-recommendations-title">شاید این‌ها هم به کارت بیاید</h2></div><span class="cart-scroll-hint">برای دیدن بیشتر بکشید ←</span></div><div class="cart-recommendation-track">'; foreach (array_slice($available,0,4) as $item) { echo '<article class="cart-recommendation"><div class="cart-recommendation-art" aria-hidden="true">⌘</div><div><span class="pill">دوره</span><h3>'.h($item['title']).'</h3><strong>'.money((int)$item['price']).'</strong><form method="post" action="'.h(url('cart/add')).'"><input type="hidden" name="csrf" value="'.h(csrf()).'"><input type="hidden" name="key" value="'.h($item['key']).'"><button class="btn btn-outline" type="submit">افزودن به سبد</button></form></div></article>'; } echo '</div></section>'; }
    echo '</main>';
}
