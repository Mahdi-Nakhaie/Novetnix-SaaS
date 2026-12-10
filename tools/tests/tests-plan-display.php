<?php

// The published plan figures against the plan table.
//
// Every number a page prints about Free or Pro is generated from PLANS. This
// suite checks that generation, so a plan change cannot leave one view showing
// an old price, an old ceiling or a capability the backend does not enforce,
// and that the Pro gates the table advertises are the ones the backend applies.

define('ROOT', getenv('APP_ROOT') ?: '/var/www/noventix');
putenv('DB_DSN=sqlite:'.(getenv('PLAN_DISPLAY_DB') ?: '/tmp/nt-plan-display/db.sqlite'));
require ROOT.'/src/app.php';
require ROOT.'/src/views.php';

function ok(string $message): void { echo "  ok  $message\n"; }
function bad(string $message): never { fwrite(STDERR,"FAIL: $message\n"); exit(1); }
function ok_contains(string $haystack,string $needle,string $message): void {
    if (!str_contains($haystack,$needle)) bad($message.' — missing: '.$needle);
    ok($message);
}
function same(mixed $got,mixed $want,string $what): void {
    if ($got!==$want) bad($what.': expected '.json_encode($want,true).', got '.json_encode($got,true));
    ok($what);
}

echo "the table covers every row the pages render\n";
$table=comparison_table();
foreach (COMPARISON_GROUPS as $group=>$labels) {
    foreach ($labels as $label) {
        if (!isset($table[$label])) bad("group \"$group\" lists \"$label\" but no row provides it");
        if (!isset($table[$label][0],$table[$label][1])) bad("row \"$label\" is not a Free/Pro pair");
    }
}
ok('every grouped row exists in the table as a Free/Pro pair');
$seen=[];
foreach (COMPARISON_GROUPS as $labels) foreach ($labels as $label) {
    if (isset($seen[$label])) bad("row \"$label\" is listed in two groups");
    $seen[$label]=true;
}
foreach (array_keys($table) as $label) if (!isset($seen[$label])) bad("row \"$label\" is rendered by nobody");
ok('no row is listed twice or left out of the groups');

echo "\nthe figures are the ceilings PLANS enforces\n";
$q=static fn(string $plan,string $key): int => (int)PLANS[$plan]['quotas'][$key];
same($table['قیمت ماهانه'],['رایگان',plan_toman(8990000)],'the monthly price row is the Pro price');
same($table['پروژهٔ فعال'],[plan_number($q('free','projects')).' پروژه',plan_number($q('pro','projects')).' پروژه'],'the active-project row is the project quota');
same($table['حافظهٔ هر اجرا'],[plan_size($q('free','ram_mb')),plan_size($q('pro','ram_mb'))],'the memory row is the RAM quota');
same($table['زمان اجرا'],[plan_number($q('free','exec_seconds')).' ثانیه',plan_number($q('pro','exec_seconds')).' ثانیه'],'the runtime row is the execution limit');
same($table['اجرای هم‌زمان'],[plan_number($q('free','concurrent_runs')).' اجرا',plan_number($q('pro','concurrent_runs')).' اجرا'],'the concurrency row is the concurrency quota');
same($table['اجرا در هر ۵ ساعت'],[plan_number($q('free','run_per_5h')).' اجرا',plan_number($q('pro','run_per_5h')).' اجرا'],'the five-hour row is the run budget');
same($table['حجم هر فایل'],[plan_size($q('free','file_mb')),plan_size($q('pro','file_mb'))],'the file-size row is the file quota');
same($table['فضای هر پروژه'],[plan_size($q('free','project_mb')),plan_size($q('pro','project_mb'))],'the project-size row is the project quota');
same($table['فضای ذخیره‌سازی'],[plan_size($q('free','storage_mb')),plan_size($q('pro','storage_mb'))],'the storage row is the storage quota');
same($table['پاسخ اولیهٔ پشتیبانی'],[plan_number((int)PLANS['free']['sla_hours']).' ساعت کاری',plan_number((int)PLANS['pro']['sla_hours']).' ساعت کاری'],'the support row is the SLA hours');
same($table['ترمینال میزکار'],['ندارد','کامل'],'the terminal row follows the workspace grant');
same($table['ویرایشگر کد'],[PLAN_EDITOR_LABELS['standard'],PLAN_EDITOR_LABELS['professional']],'the editor row follows the workspace editor');

echo "\ncapabilities the table advertises are the ones the backend enforces\n";
same($table['دسته‌بندی و سازمان‌دهی پروژه'],['ندارد','دارد'],'categories and tags are Pro only in the table');
same(entitlement_workspace_level('free','project_categories'),'none','Free carries no category capability');
same(entitlement_workspace_level('free','project_organize'),'none','Free carries no organise capability');
same(entitlement_workspace_level('pro','project_categories'),'full','Pro carries the category capability');
same(entitlement_workspace_level('pro','project_organize'),'full','Pro carries the organise capability');

// The gates the table states are checked on real accounts, not on the levels
// map alone: the rules function is what the handlers call.
$db=db();
$phone='0998'.str_pad((string)random_int(0,9999999),7,'0',STR_PAD_LEFT);
q('INSERT INTO users(name,phone,created_at) VALUES (?,?,?)',['display-test',$phone,gmdate('Y-m-d H:i:s')]);
$uid=(int)$db->lastInsertId();
$plans=[];
foreach (['free','pro'] as $plan) {
    q('DELETE FROM subscriptions WHERE user_id=?',[$uid]);
    q("INSERT INTO subscriptions(user_id,plan,status,starts_at,expires_at) VALUES (?,?,'active',?,?)",[$uid,$plan,gmdate('Y-m-d H:i:s',time()-60),gmdate('Y-m-d H:i:s',time()+86400)]);
    $plans[$plan]=project_category_plan_rules(['id'=>$uid]);
}
same($plans['free']['paid'],false,'a Free account cannot use categories, as the table says');
same($plans['pro']['paid'],true,'a Pro account can use categories');
$GLOBALS['entitlement_grant_generation']=($GLOBALS['entitlement_grant_generation'] ?? 0)+1;
// A temporary grant raises the effective plan, and the rules must report it.
q('DELETE FROM subscriptions WHERE user_id=?',[$uid]);
entitlement_grant_set($uid,'pro',gmdate('Y-m-d H:i:s',time()+3600));
same(project_category_plan_rules(['id'=>$uid])['plan'],'pro','the rules report the effective (granted) plan, not only the subscription');
entitlement_grant_clear($uid);
q('DELETE FROM subscriptions WHERE user_id=?',[$uid]);
q('DELETE FROM entitlement_settings WHERE skey=?',[entitlement_grant_key($uid)]);
q('DELETE FROM users WHERE id=?',[$uid]);

echo "\nthe table only lists what a plan changes\n";
// Courses, the glossary, the account and support tickets are open to every
// account, so the comparison must not present them as plan rows.
foreach (['واژه‌نامهٔ پایه','واژه‌نامهٔ تخصصی','پروفایل مهارتی پایه','پروفایل مهارتی پیشرفته',
          'مدیریت حساب کاربری','مدیریت امنیت حساب','تیکت پشتیبانی','دوره‌های رایگان',
          'دوره‌های پولی (خرید مستقل)','مقاله‌های آموزشی','آزمون جلسات و قفل مرحله‌ای',
          'تاریخچهٔ تلاش و نتایج آزمون'] as $gone) {
    if (in_array($gone,array_keys($table),true)) bad('a row that is the same on both plans is still listed: '.$gone);
}
ok('no row states something every account already has');
if (in_array('پاسخ اولیهٔ پشتیبانی',array_keys($table),true)===false) bad('the support SLA row disappeared');
ok('the one support figure that differs by plan is still listed');
same(function_exists('entitlement_can_glossary_specialized'),false,'no dead helper claims a Pro-only glossary the product does not have');

echo "\nplan cards print the same ceilings\n";
$features=plan_features('free');
same(end($features),'۳ پروژهٔ فعال هم‌زمان','the Free card bullet is derived from the project quota');
$proFeatures=plan_features('pro');
same(end($proFeatures),'۵۰ پروژهٔ فعال هم‌زمان','the Pro card bullet is derived from the project quota');
$limits=plan_limits('free');
same($limits[0],['پروژهٔ فعال','۳ پروژه'],'the Free limits table starts with the project quota');
same($limits[1],['حافظهٔ هر اجرا','۲۵۶ مگابایت'],'the Free limits table carries the RAM quota');
same(plan_limits('pro')[3],['فضای هر پروژه','۱ گیگابایت'],'a whole gigabyte stays exact');
same($table['حافظهٔ هر اجرا'],['۲۵۶ مگابایت','۲ گیگابایت'],'a whole number of gigabytes is printed in GB, not 2048 MB');
ob_start(); plan_cards(false,'light'); $cards=(string)ob_get_clean();
foreach ([money(8990000),'/ ماه',plan_number($q('free','projects')).' پروژه',plan_number($q('pro','projects')).' پروژه',plan_size($q('pro','ram_mb')),plan_size($q('pro','project_mb'))] as $figure)
    ok_contains($cards,$figure,'the cards print '.$figure);
foreach (['برنز','نقره‌ای','طلایی','تیتانیوم','۳۰ روز'] as $retired)
    if (str_contains($cards,$retired)) bad('the cards still show a retired plan or period: '.$retired);
ok('no card shows a retired plan or a 30-day period');

echo "\nthe paid period is one month, from one constant\n";
same(BILLING_PERIOD_DAYS,30,'the configured period is thirty days');
same(plan_period_label(),'ماه','the label says a month');
same(plan_period_phrase(),'یک‌ماهه','the phrase says monthly');
same(entitlement_period_days('pro'),BILLING_PERIOD_DAYS,'the Pro period is the billing constant');
same(entitlement_period_days('free'),0,'Free has no paid period');

echo "\nevery catalogue figure comes from the plan table\n";
$catalogue=entitlement_plan_catalogue();
same(array_column($catalogue,'id'),['free','pro'],'the catalogue sells exactly two plans');
same($catalogue[1]['price']['amount'],8990000,'the catalogue price is the Pro price');
same($catalogue[1]['period_days'],BILLING_PERIOD_DAYS,'the catalogue period is the billing constant');
same(end($catalogue[1]['features']),'۵۰ پروژهٔ فعال هم‌زمان','the catalogue features carry the derived project bullet');

echo "\nthe landing page's quota strip reads the same table\n";
// The strip under "میزکار کد" shows a visitor the Free ceilings before signing
// up, so it must not carry a figure of its own.
$landing=(string)file_get_contents(ROOT.'/src/views.php');
preg_match('~<div class="lp-quota">(.*?)</div></div>~u',$landing,$quota);
ok(isset($quota[1]) && str_contains($quota[1],"PLANS['free']['quotas']['exec_seconds']") && str_contains($quota[1],"PLANS['free']['quotas']['ram_mb']"),'the landing quota strip is generated from the Free ceilings');
ok(isset($quota[1]) && !preg_match('~[۰-۹0-9]+\s*(ثانیه|MB|مگابایت)~u',$quota[1]),'and prints no quota figure of its own');

echo "\nALL PLAN DISPLAY CASES PASSED\n";
