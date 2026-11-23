<?php
declare(strict_types=1);

// The learner's own subscription panel. Every value here comes from
// entitlement_subscription_state(), which reads the backend, so the panel can
// never disagree with what the server enforces. The eight UI states the task
// asks for map onto the four the data can actually be in: no subscription,
// free active, pro active and expired; loading, error and unauthorized are
// handled by the surrounding page (this view only renders a loaded or empty
// state) and the expiry date is printed only when a real row carries one.

function subscription_state_label(string $state): array {
    return match ($state) {
        'pro_active'  => ['پلن حرفه‌ای فعال', 'is-pro', 'پلن حرفه‌ای شما فعال است و همهٔ امکانات این پلن در دسترس است.'],
        'free_active' => ['پلن رایگان', 'is-free', 'روی پلن رایگان هستید؛ با ارتقا به حرفه‌ای، ترمینال و پروژه‌های تخصصی باز می‌شوند.'],
        'expired'     => ['اشتراک منقضی شده', 'is-expired', 'اشتراک پلن حرفه‌ای شما به پایان رسیده است. پروژه‌ها و اطلاعات شما حفظ شده‌اند؛ برای استفادهٔ دوباره از امکانات حرفه‌ای، پلن را تمدید کنید.'],
        default       => ['بدون اشتراک', 'is-none', 'هنوز اشتراکی ندارید و از امکانات پلن رایگان استفاده می‌کنید.'],
    };
}

function subscription_panel(array $u): void {
    $state=entitlement_subscription_state($u);
    [$label,$class,$description]=subscription_state_label((string)$state['state']);
    $planName=PLANS[$state['plan']]['name'] ?? PLANS['free']['name'];

    echo '<section class="sub-status '.h($class).'" aria-labelledby="sub-status-title">';
    echo '<div class="sub-status__head"><div><span class="eyebrow">وضعیت اشتراک</span><h2 id="sub-status-title">'.h($label).'</h2><p>'.h($description).'</p></div><span class="sub-status__badge">'.h($planName).'</span></div>';
    echo '<dl class="sub-status__facts">';
    echo '<div><dt>پلن فعلی</dt><dd>'.h($planName).'</dd></div>';
    if ($state['expires_at']!==null) {
        echo '<div><dt>پایان دوره</dt><dd>'.h(jdate((string)$state['expires_at'])).'</dd></div>';
    } else {
        echo '<div><dt>پایان دوره</dt><dd>ثبت نشده</dd></div>';
    }
    if ($state['grant']!==null) {
        echo '<div><dt>دسترسی موقت</dt><dd>'.h(PLANS[$state['grant']['plan']]['name'] ?? $state['grant']['plan']).' تا '.h(jdate((string)$state['grant']['expires_at'])).'</dd></div>';
    }
    echo '</dl>';
    echo '<div class="sub-status__actions">';
    if ($state['state']==='pro_active') {
        linkto('dashboard/payment-history','تاریخچهٔ پرداخت‌ها','btn btn-outline');
    } elseif ($state['state']==='expired') {
        linkto('articles#plans','تمدید پلن حرفه‌ای ←','btn btn-primary');
        linkto('dashboard/payment-history','تاریخچهٔ پرداخت‌ها','btn btn-outline');
    } else {
        linkto('articles#plans','مشاهدهٔ پلن‌ها و ارتقا ←','btn btn-primary');
    }
    echo '</div></section>';
}
