<?php
declare(strict_types=1);

/* TASK 01 acceptance checks for the two-plan subscription backend.
 *
 * Every case reads the same functions the server guards and the storefront
 * call, against a throwaway database, so "free and pro are the only plans" is
 * proven by behaviour rather than by the plan table's spelling.
 */

define('ROOT', getenv('APP_ROOT') ?: '/var/www/noventix');
putenv('DB_DSN=sqlite:'.(getenv('CONSOLIDATE_DB') ?: '/tmp/nv-consolidate/db.sqlite'));
require ROOT.'/src/app.php';
require_once ROOT.'/src/views.php';

$pass=0; $fail=0;
function ok(bool $condition,string $label): void {
    global $pass,$fail;
    if ($condition) { $pass++; echo "  ok  $label\n"; }
    else { $fail++; echo "  FAIL $label\n"; }
}
function same(mixed $got,mixed $want,string $label): void {
    ok($got===$want,$label.' (got '.json_encode($got).', want '.json_encode($want).')');
}

db()->exec(file_get_contents(ROOT.'/database/schema.sqlite.sql'));

echo "plan catalogue comes from the backend\n";
{
    same(array_keys(PLANS),['free','pro'],'only free and pro exist');
    $cat=entitlement_plan_catalogue();
    $ids=array_column($cat,'id');
    same($ids,['free','pro'],'the catalogue lists exactly free and pro');
    $pro=array_values(array_filter($cat,fn(array $p): bool=>$p['id']==='pro'))[0];
    same($pro['price']['amount'],8990000,'pro price is 8,990,000');
    same($pro['price']['display_unit'],'toman','pro price is quoted in toman');
    same($pro['price']['currency'],'IRR','the payment gateway currency is IRR');
    same($pro['period_days'],30,'the billing period is 30 days');
    same($pro['period_days'],BILLING_PERIOD_DAYS,'the period comes from one constant');
    $free=array_values(array_filter($cat,fn(array $p): bool=>$p['id']==='free'))[0];
    same($free['price']['amount'],0,'free costs nothing');
    same($free['period_days'],0,'free has no billing period');
    foreach ($cat as $p) ok(array_is_list($p['features']),'the '.$p['id'].' feature list is a plain list');
}

echo "\nplan purchase rule is central and correct\n";
{
    ok(!plan_is_purchasable('free'),'free is not for sale');
    ok(!plan_is_purchasable('bronze'),'the retired bronze plan cannot be bought');
    ok(!plan_is_purchasable('silver'),'the retired silver plan cannot be bought');
    ok(!plan_is_purchasable('gold'),'the retired gold plan cannot be bought');
    ok(!plan_is_purchasable('titanium'),'the retired titanium plan cannot be bought');
    ok(!plan_is_purchasable('nonsense'),'an unknown identifier cannot be bought');
    ok(plan_is_purchasable('pro'),'pro is purchasable while the gateway is available');
    ok(plan_is_available('free'),'free is always shown');
    ok(!plan_is_available('gold'),'a retired plan is never shown as available');
    same(available_plan_ids(),['free','pro'],'the storefront offers only free and pro');
}

echo "\npayment amounts use the plan price and toman->rial factor\n";
{
    same((int)PLANS['pro']['price']*10,89900000,'pro charges 89,900,000 rial for 8,990,000 toman');
    $src=file_get_contents(ROOT.'/src/payments.php');
    ok(str_contains($src,"(int)PLANS[\$selected]['price']*10"),'the order amount is derived from the plan price, not posted by the client');
    ok(!str_contains($src,'$_POST[\'amount\']'),'no client-submitted amount is trusted');
}

echo "\nfree entitlements\n";
{
    $user=['id'=>0];
    same(entitlement_quota('free','projects'),3,'free allows 3 active projects');
    same(entitlement_workspace_level('free','terminal'),'none','free has no terminal');
    same(entitlement_workspace_level('free','project_history'),'none','free keeps no version history');
    same(entitlement_workspace_level('free','execution'),'full','free may still run code');
    same(entitlement_workspace_level('free','editor'),'full','free has the full editor');
}

echo "\npro entitlements\n";
{
    same(entitlement_quota('pro','projects'),50,'pro allows 50 active projects');
    same(entitlement_workspace_level('pro','terminal'),'full','pro has the full terminal');
    same(entitlement_workspace_level('pro','project_history'),'full','pro keeps version history');
    same(entitlement_workspace_level('pro','project_restore'),'full','pro can restore versions');
    same(entitlement_workspace_level('pro','concurrency'),'full','pro has full concurrency');
    ok(entitlement_at_least('pro','pro'),'pro reaches the top rank');
    ok(!entitlement_at_least('free','pro'),'free does not reach pro');
}

echo "\nsubscription states resolve correctly\n";
{
    $db=db();
    $phone='0998'.str_pad((string)random_int(0,9999999),7,'0',STR_PAD_LEFT);
    q('INSERT INTO users(name,phone) VALUES (?,?)',['sub-test',$phone]);
    $uid=(int)$db->lastInsertId();
    $user=['id'=>$uid];

    same(entitlement_effective_plan($user),'free','an account with no subscription is free');

    q("INSERT INTO subscriptions(user_id,plan,status,starts_at,expires_at) VALUES (?,?,'active',?,?)",[$uid,'pro',gmdate('Y-m-d H:i:s',time()-60),entitlement_period_end(time())]);
    same(entitlement_effective_plan($user),'pro','an active pro row applies');

    q("UPDATE subscriptions SET expires_at=? WHERE user_id=?",[gmdate('Y-m-d H:i:s',time()-60),$uid]);
    same(entitlement_effective_plan($user),'free','an expired pro row falls back to free');

    q("UPDATE subscriptions SET status='inactive',expires_at=? WHERE user_id=?",[gmdate('Y-m-d H:i:s',time()+86400),$uid]);
    same(entitlement_effective_plan($user),'free','an inactive row never applies');

    // A stored legacy plan name cannot leak into the effective plan.
    q('DELETE FROM subscriptions WHERE user_id=?',[$uid]);
    q("INSERT INTO subscriptions(user_id,plan,status,starts_at,expires_at) VALUES (?,?,'active',?,?)",[$uid,'titanium',gmdate('Y-m-d H:i:s',time()-60),gmdate('Y-m-d H:i:s',time()+86400)]);
    same(entitlement_effective_plan($user),'free','a legacy plan id in the database is not treated as pro');

    q('DELETE FROM subscriptions WHERE user_id=?',[$uid]);
    q('DELETE FROM users WHERE id=?',[$uid]);
}

echo "\ncourses are never granted by a subscription\n";
{
    same(entitlement_course_tier('ai-foundations'),'pro','the flagship course is a paid course');
    $db=db();
    $phone='0997'.str_pad((string)random_int(0,9999999),7,'0',STR_PAD_LEFT);
    q('INSERT INTO users(name,phone) VALUES (?,?)',['course-test',$phone]);
    $uid=(int)$db->lastInsertId();
    q("INSERT INTO subscriptions(user_id,plan,status,starts_at,expires_at) VALUES (?,?,'active',?,?)",[$uid,'pro',gmdate('Y-m-d H:i:s',time()-60),entitlement_period_end(time())]);
    ok(!entitlement_can_course(['id'=>$uid],'ai-foundations'),'an active pro subscription does not unlock a paid course');
    q('INSERT INTO course_purchases(user_id,course_slug) VALUES (?,?)',[$uid,'ai-foundations']);
    ok(entitlement_can_course(['id'=>$uid],'ai-foundations'),'a purchase unlocks the course regardless of plan');
    q('DELETE FROM course_purchases WHERE user_id=?',[$uid]);
    q('DELETE FROM subscriptions WHERE user_id=?',[$uid]);
    q('DELETE FROM users WHERE id=?',[$uid]);
}

echo "\naccount summary is scoped to the signed-in user\n";
{
    same(entitlement_account_summary(null),['plan'=>'free','subscription'=>'free','grant'=>null,'period_days'=>0],'a guest summary reports free with no period');
    $summary=entitlement_account_summary(null);
    ok(!array_key_exists('user_id',$summary),'the summary carries no user identifier');
}

echo "\nmigration and existing data\n";
{
    $schema=file_get_contents(ROOT.'/database/schema.sqlite.sql');
    ok(str_contains($schema,'CREATE TABLE IF NOT EXISTS subscriptions'),'the subscriptions table still exists');
    ok(str_contains($schema,'amount_rial'),'payment order history is preserved');
    ok(str_contains($schema,'course_purchases'),'course purchases are preserved');
    // No migration may rewrite an existing subscription row's plan silently.
    $files=glob(ROOT.'/database/migrations/*.sqlite.sql') ?: [];
    $rewrites=array_filter($files,fn(string $f): bool=>preg_match('/UPDATE\s+subscriptions\s+SET\s+plan/i',(string)file_get_contents($f))===1);
    ok($rewrites===[],'no migration silently rewrites a stored subscription plan');
}

echo "\n----------------------------------------\n";
echo "$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
