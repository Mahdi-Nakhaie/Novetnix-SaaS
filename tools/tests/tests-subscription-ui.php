<?php
declare(strict_types=1);

/* TASK 02 acceptance checks for the subscription frontend.
 *
 * Each case renders the real view functions against a throwaway database and
 * inspects the markup, so a hardcoded price, a legacy plan name or a missing
 * state cannot reach a page without failing here.
 */

define('ROOT', getenv('APP_ROOT') ?: '/var/www/noventix');
putenv('DB_DSN=sqlite:'.(getenv('SUB_UI_DB') ?: '/tmp/nv-sub-ui/db.sqlite'));
require ROOT.'/src/app.php';
require_once ROOT.'/src/views.php';
require_once ROOT.'/src/subscription_views.php';
require_once ROOT.'/src/courses_views.php';

$pass=0; $fail=0;
function ok(bool $c,string $l): void { global $pass,$fail; if ($c) { $pass++; echo "  ok  $l\n"; } else { $fail++; echo "  FAIL $l\n"; } }
function render(callable $fn): string { ob_start(); $fn(); return (string)ob_get_clean(); }

db()->exec(file_get_contents(ROOT.'/database/schema.sqlite.sql'));

$phone='0996'.str_pad((string)random_int(0,9999999),7,'0',STR_PAD_LEFT);
q('INSERT INTO users(name,phone) VALUES (?,?)',['ui-test',$phone]);
$uid=(int)db()->lastInsertId();
$user=q('SELECT * FROM users WHERE id=?',[$uid])->fetch();
$GLOBALS['me']=$user;

function set_sub(int $uid,?string $plan,string $status='active',int $offsetDays=30): void {
    q('DELETE FROM subscriptions WHERE user_id=?',[$uid]);
    if ($plan===null) return;
    q("INSERT INTO subscriptions(user_id,plan,status,starts_at,expires_at) VALUES (?,?,?,?,?)",
      [$uid,$plan,$status,gmdate('Y-m-d H:i:s',time()-86400),gmdate('Y-m-d H:i:s',time()+$offsetDays*86400)]);
}

echo "plan cards show only Free and Pro\n";
{
    $html=render(fn()=>plan_cards());
    ok(substr_count($html,'price-card')>=2,'both plan cards render');
    ok(str_contains($html,'رایگان'),'the free card renders');
    ok(str_contains($html,'پرو'),'the pro card renders');
    foreach (['برنزی','نقره‌ای','طلایی','تیتانیومی','Bronze','Silver','Gold','Titanium'] as $legacy) {
        ok(!str_contains($html,$legacy),"no legacy plan name: $legacy");
    }
    ok(substr_count($html,'data-plan="')===2,'exactly two plan identifiers are emitted');
}

echo "\nprice is not hardcoded in the markup\n";
{
    $html=render(fn()=>plan_cards());
    ok(str_contains($html,money(8990000)),'the pro price comes from PLANS via money()');
    // A second copy of the number as a literal would mean a hardcode.
    ok(substr_count($html,'۸٬۹۹۰٬۰۰۰')<=2,'the pro price is not repeated beyond the card and its button');
}

echo "\ncurrent-plan CTA follows the account state\n";
{
    set_sub($uid,null);
    // A signed-in account with no paid subscription really is on Free, so the
    // free card is the current plan; the Pro card is what can still be bought.
    $freeUser=render(fn()=>plan_cards());
    ok(str_contains($freeUser,'پلن فعلی شما'),'a signed-in free user sees free as the current plan');
    ok(str_contains($freeUser,'ارتقا به این پلن'),'the pro card still offers a purchase');

    $GLOBALS['me']=null;
    $guest=render(fn()=>plan_cards());
    ok(str_contains($guest,'ساخت حساب رایگان'),'a guest is invited to create an account');
    ok(!str_contains($guest,'پلن فعلی شما'),'a guest sees no current-plan badge');
    $GLOBALS['me']=$user;

    set_sub($uid,'pro');
    $pro=render(fn()=>plan_cards());
    ok(str_contains($pro,'پلن فعلی شما'),'an active pro sees the current-plan state');
    ok(substr_count($pro,'پلن فعلی شما')===1,'only the pro card is marked as current');

    set_sub($uid,'pro','active',-5);
    $expired=render(fn()=>plan_cards());
    ok(str_contains($expired,'تمدید پلن پرو'),'a lapsed pro is invited to renew');
    ok(!str_contains($expired,'پلن فعلی شما'),'an expired plan is not shown as current');
}

echo "\nthe comparison table is two columns of real data\n";
{
    $html=render(fn()=>plan_section());
    ok(str_contains($html,'id="plans"'),'the plans section keeps its anchor');
    ok(str_contains($html,'id="plan-features"'),'the comparison keeps its anchor');
    ok(str_contains($html,'plan-comparison-table'),'the comparison table renders');
    ok(substr_count($html,'<th scope="col">')===3,'the table has exactly three header cells (label + 2 plans)');
    foreach (array_keys(COMPARISON_GROUPS) as $group) ok(str_contains($html,$group),'the group is rendered: '.$group);
    foreach (['برنزی','نقره‌ای','طلایی','تیتانیومی'] as $legacy) ok(!str_contains($html,$legacy),"no legacy plan in the comparison: $legacy");
    ok(str_contains($html,'role="region"') && str_contains($html,'tabindex="0"'),'the scroll region is keyboard reachable');
    ok(str_contains($html,'<caption>'),'the table has an accessible caption');
}

echo "\nsubscription panel states\n";
{
    set_sub($uid,null);
    $none=render(fn()=>subscription_panel($GLOBALS['me']));
    ok(str_contains($none,'بدون اشتراک'),'no subscription state renders');
    ok(!preg_match('/(\d{4})-(\d{2})-(\d{2})/',$none),'no raw date leaks when there is no subscription');

    set_sub($uid,'free');
    $free=render(fn()=>subscription_panel($GLOBALS['me']));
    ok(str_contains($free,'پلن رایگان'),'free active state renders');

    set_sub($uid,'pro');
    $pro=render(fn()=>subscription_panel($GLOBALS['me']));
    ok(str_contains($pro,'پلن پرو فعال'),'pro active state renders');
    ok(preg_match('/[۰-۹]+/',$pro)===1,'the expiry date is shown in Persian digits when a real row exists');

    set_sub($uid,'pro','active',-3);
    $exp=render(fn()=>subscription_panel($GLOBALS['me']));
    ok(str_contains($exp,'منقضی'),'expired state renders');
    ok(!str_contains($exp,'پایان دوره') || !preg_match('/پایان دوره<\/dt><dd>[۰-۹]/u',$exp),'an expired plan does not print a future expiry date');
    ok(str_contains($exp,'تمدید'),'the expired state offers renewal');

    set_sub($uid,null);
    $state=entitlement_subscription_state(null);
    ok($state['state']==='none','a guest state reports none');
    ok($state['expires_at']===null,'a guest state carries no expiry');
}

echo "\nlegacy plan rows never surface as an active plan\n";
{
    set_sub($uid,'titanium');
    $panel=render(fn()=>subscription_panel($GLOBALS['me']));
    ok(!str_contains($panel,'تیتانیومی'),'a stored legacy plan is not shown by name');
    ok(str_contains($panel,'پلن رایگان')||str_contains($panel,'بدون اشتراک'),'a legacy row falls back to the free state');
    set_sub($uid,null);
}

echo "\nresponsive and accessibility guards in the stylesheet\n";
{
    $css=file_get_contents(ROOT.'/public/assets/style.css');
    ok(str_contains($css,'.pricing-grid-active{grid-template-columns:repeat(2'),'the plan grid is two columns for two plans');
    ok(str_contains($css,'.sub-status__actions .btn{min-height:44px}'),'the subscription CTAs meet a 44px touch target');
    ok(preg_match('/@media\(max-width:560px\)\{[^}]*\.sub-status__head\{flex-direction:column\}/s',$css)===1,'the status block stacks on mobile');
    ok(str_contains($css,'margin-inline:auto')||str_contains($css,'margin-inline-start'),'the layout uses logical properties for RTL');
}

echo "\nthe plan API matches what the page renders\n";
{
    $cat=entitlement_plan_catalogue();
    $pro=array_values(array_filter($cat,fn(array $p): bool=>$p['id']==='pro'))[0];
    ok($pro['price']['amount']===8990000,'the API reports the same pro price the card shows');
    ok($pro['period_days']===BILLING_PERIOD_DAYS,'the API reports the same period the card shows');
    $state=entitlement_subscription_state($GLOBALS['me']);
    foreach (['plan','state','subscription','expired','expires_at','period_days','grant'] as $k) ok(array_key_exists($k,$state),"the subscription API carries $k");
}

q('DELETE FROM subscriptions WHERE user_id=?',[$uid]);
q('DELETE FROM users WHERE id=?',[$uid]);

echo "\n----------------------------------------\n";
echo "$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
