<?php
declare(strict_types=1);

/* ‏صفحهٔ اشتراک در پنل: کارت پلن رایگان، مقایسهٔ کامل رایگان و پرو، و اینکه
 * صفحهٔ Nova دیگر بخشی از پنل نیست.
 *
 * Each case renders the real view functions against a throwaway database, so
 * the panel can be checked without a browser. The point is that the panel shows
 * the same two plans and the same rows the public page does, and that nothing
 * advertises a section the panel no longer has.
 */

define('ROOT', getenv('APP_ROOT') ?: '/var/www/noventix');
putenv('DB_DSN=sqlite:'.(getenv('PANEL_SUB_DB') ?: '/tmp/nv-panel-sub/db.sqlite'));
require ROOT.'/src/app.php';
require_once ROOT.'/src/views.php';
require_once ROOT.'/src/courses_views.php';
require_once ROOT.'/src/subscription_views.php';

$pass=0; $fail=0;
function ok(bool $c,string $l): void { global $pass,$fail; if ($c) { $pass++; echo "  ok  $l\n"; } else { $fail++; echo "  FAIL $l\n"; } }
function render(callable $fn): string { ob_start(); $fn(); return (string)ob_get_clean(); }

db()->exec(file_get_contents(ROOT.'/database/schema.sqlite.sql'));

$phone='0995'.str_pad((string)random_int(0,9999999),7,'0',STR_PAD_LEFT);
q('INSERT INTO users(name,phone) VALUES (?,?)',['panel-sub',$phone]);
$uid=(int)db()->lastInsertId();
$user=q('SELECT * FROM users WHERE id=?',[$uid])->fetch();
$GLOBALS['me']=$user;
$GLOBALS['plan']='free';

function set_sub(int $uid,?string $plan,int $offsetDays=30): void {
    q('DELETE FROM subscriptions WHERE user_id=?',[$uid]);
    if ($plan===null) return;
    q("INSERT INTO subscriptions(user_id,plan,status,starts_at,expires_at) VALUES (?,?,'active',?,?)",
      [$uid,$plan,gmdate('Y-m-d H:i:s',time()-86400),gmdate('Y-m-d H:i:s',time()+$offsetDays*86400)]);
}

set_sub($uid,null);
$html=render(static fn()=>payment_checkout());

echo "the panel shows both plans, Free first\n";
{
    ok(substr_count($html,'<article class="sub-plan')===2,'exactly two plan cards render');
    ok(str_contains($html,'sub-plans--2'),'the two cards share one row');
    $freeAt=strpos($html,'data-plan="free"');
    $proAt=strpos($html,'data-plan="pro"');
    ok($freeAt!==false,'the free plan has its own card');
    ok($proAt!==false,'the pro plan has its own card');
    ok($freeAt<$proAt,'free is read before pro');
    ok(str_contains($html,'رایگان<small>برای همیشه</small>'),'the free card states its price and that it never ends');
    ok(!str_contains($html,'name="plan" value="free"'),'the free plan is not offered as a purchase');
    ok(str_contains($html,'این پلن بدون پرداخت و بدون تاریخ پایان'),'the free card says why it is not for sale');
    ok(str_contains($html,'همیشه در دسترس')||str_contains($html,'پلن فعلی شما'),'the free card carries an inert state, not a dead button');
    ok(str_contains($html,'name="plan" value="pro"'),'the pro plan is still purchasable');
    ok(substr_count($html,'class="sub-plan-flag">پیشنهاد ما')===1,'only pro carries the featured flag');
}

echo "\nthe free plan is marked current when it is the current plan\n";
{
    set_sub($uid,null);
    $onFree=render(static fn()=>payment_checkout());
    ok(str_contains($onFree,'پلن فعلی شما'),'a free account sees free marked as current');
    set_sub($uid,'pro');
    $GLOBALS['plan']='pro';
    $onPro=render(static fn()=>payment_checkout());
    ok(!str_contains($onPro,'sub-plan-flag--current'),'a pro account does not see free marked as current');
    ok(str_contains($onPro,'همیشه در دسترس'),'free stays described as the base plan');
    $GLOBALS['plan']='free';
    set_sub($uid,null);
}

echo "\nthe table compares free and pro column by column\n";
{
    ok(str_contains($html,'پلن پرو در برابر پلن رایگان'),'the table states what it compares');
    ok(substr_count($html,'<th scope="col">')===3,'the header is the label plus two plans');
    ok(str_contains($html,'<th scope="col">'.h(PLANS['free']['name']).'</th>'),'free has its own column');
    ok(str_contains($html,'<th scope="col">'.h(PLANS['pro']['name']).'</th>'),'pro has its own column');
    // Every row the public page shows is in the panel too, and both cells of
    // each row are printed: a Pro figure can never sit alone under one heading.
    $table=comparison_table();
    $rows=0;
    $missing=[];
    foreach (COMPARISON_GROUPS as $labels) foreach ($labels as $label) {
        if (!isset($table[$label])) continue;
        $rows++;
        if (!str_contains($html,'<th scope="row">'.h($label).'</th>')) $missing[]=$label;
    }
    ok($missing===[],'every grouped row is in the panel table'.($missing?' (missing '.implode('، ',$missing).')':''));
    ok(substr_count($html,'<tbody>')===1 && $rows>=10,'the table carries '.$rows.' rows');
    ok(substr_count($html,'class="plan-comparison-group"')===count(COMPARISON_GROUPS),'every group heading is printed once');
}

echo "\nremoved rows are gone from both tables\n";
{
    $courses=render(static fn()=>courses_comparison_section());
    // Only the tables are checked: a plan card's bullet list may still describe
    // what a plan includes, but the comparison must not claim these as gates.
    $panelTable=substr($html,strpos($html,'<table class="sub-compare-table"'));
    $panelTable=substr($panelTable,0,strpos($panelTable,'</table>')+8);
    foreach (['دوره‌های رایگان','دوره‌های پولی (خرید مستقل)','مقاله‌های آموزشی','واژه‌نامهٔ پایه','واژه‌نامهٔ تخصصی',
              'پروفایل مهارتی پایه','پروفایل مهارتی پیشرفته','مدیریت حساب کاربری','مدیریت امنیت حساب','تیکت پشتیبانی',
              'یادگیری و دوره‌ها'] as $gone) {
        ok(!str_contains($panelTable,$gone),'the panel table no longer lists: '.$gone);
        ok(!str_contains($courses,$gone),'the courses table no longer lists: '.$gone);
    }
    ok(str_contains($courses,'پاسخ اولیهٔ پشتیبانی'),'the support SLA stays in the public table');
    ok(str_contains($panelTable,'پاسخ اولیهٔ پشتیبانی'),'and in the panel table');
}

echo "\nNova is not a panel section any more\n";
{
    $groups=panel_nav_groups($user);
    $links=[];
    foreach ($groups as $group) foreach ($group as $href=>$label) $links[$href]=$label;
    ok(!isset($links['dashboard/nova']),'the navigation has no Nova entry');
    ok(!in_array('Nova AI',array_values($links),true),'no navigation label says Nova AI');
    $router=(string)file_get_contents(ROOT.'/src/router.php');
    ok(!str_contains($router,"'nova',"),'the panel route list no longer accepts nova');
    $views=(string)file_get_contents(ROOT.'/src/views.php');
    ok(!str_contains($views,"\$sub==='nova'"),'no Nova page is rendered by the panel');
    ok(!str_contains($views,"'nova'"),'Nova is not listed as a section that swaps in place');
    $app=(string)file_get_contents(ROOT.'/src/app.php');
    ok(!str_contains($app,"nova/ask"),'the dead Nova form handler is gone');
}

echo "\nthe panel headings read as page titles\n";
{
    $css=(string)file_get_contents(ROOT.'/public/assets/panel.css');
    ok(preg_match('~\.panel-heading::before~',$css)===1,'the page title carries a brand rule');
    ok(preg_match('~\.panel-heading h1 \{[^}]*font-size: clamp\(1\.6rem~',$css)===1,'the title is set at page scale');
    ok(str_contains($css,'linear-gradient(180deg, var(--pn-brand'),'the rule uses the panel brand token');
    $heading=render(static fn()=>panel_head('پشتیبانی','مرکز پشتیبانی حساب.'));
    ok(str_contains($heading,'class="panel-heading"'),'a section title renders through one helper');
    ok(str_contains($heading,'<h1>پشتیبانی</h1>'),'the heading keeps its exact wording');
}

printf("\n%d passed, %d failed\n",$pass,$fail);
exit($fail===0 ? 0 : 1);
