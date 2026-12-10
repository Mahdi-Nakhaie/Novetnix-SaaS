<?php
declare(strict_types=1);

/* ‏سبد خرید و مسیر پرداخت: پلن مستقیم به درگاه، دوره به‌صورت کارت.
 *
 * The storefront has two different purchase paths and this suite keeps them
 * apart: a plan button opens the checkout itself, while a course goes into a
 * basket that shows every course as its own card. It also holds the copy the
 * owner asked to remove: no page calls the gateway experimental any more.
 */

define('ROOT', getenv('APP_ROOT') ?: '/var/www/noventix');
putenv('DB_DSN=sqlite:'.(getenv('CART_DB') ?: '/tmp/nv-cart/db.sqlite'));
require ROOT.'/src/app.php';
require_once ROOT.'/src/views.php';
require_once ROOT.'/src/courses_views.php';
require_once ROOT.'/src/payments.php';

$pass=0; $fail=0;
function ok(bool $c,string $l): void { global $pass,$fail; if ($c) { $pass++; echo "  ok  $l\n"; } else { $fail++; echo "  FAIL $l\n"; } }
function render(callable $fn): string { ob_start(); $fn(); return (string)ob_get_clean(); }

db()->exec(file_get_contents(ROOT.'/database/schema.sqlite.sql'));
q("INSERT INTO courses(id,slug,title,description,status,estimated_duration_minutes) VALUES (1,'ai-foundations','ورود به دنیای هوش مصنوعی','دورهٔ رایگان شروع مسیر هوش مصنوعی','published',100)");
q("INSERT INTO courses(id,slug,title,description,status,estimated_duration_minutes) VALUES (2,'data-analysis','تحلیل داده با پایتون','دورهٔ پولی تحلیل داده برای پروژه‌های واقعی','published',120)");
q("INSERT INTO courses(id,slug,title,description,status) VALUES (3,'draft-course','پیش‌نویس','نباید در سبد دیده شود','draft')");

$GLOBALS['me']=null;
$GLOBALS['plan']='free';
$GLOBALS['path']='cart';

echo "the cart sells courses, never a plan\n";
{
    $catalog=cart_catalog();
    ok(!array_filter(array_keys($catalog),static fn(string $key): bool=>str_starts_with($key,'plan:')),'no plan is a cart product');
    ok(isset($catalog['course:ai-foundations']) && isset($catalog['course:data-analysis']),'both published courses are');
    ok(!isset($catalog['course:draft-course']),'a draft course is not for sale');
    $legacy=cart_catalog(true);
    ok(isset($legacy['plan:pro']),'an order stored before the rule can still be re-priced with its plan');
    ok(isset($legacy['course:ai-foundations']),'and with its course');

    $src=(string)file_get_contents(ROOT.'/src/payments.php');
    ok(str_contains($src,"str_starts_with(\$key,'plan:')"),'a plan key posted to the cart is recognised');
    ok(str_contains($src,"redirect('courses#plans')"),'and sent to the plan section instead');
    ok(str_contains($src,'cart_catalog(true)'),'the stored cart is re-priced with the plan catalogue');
}

echo "\nthe cart shows every course as its own card\n";
{
    $_SESSION['cart']=['course:ai-foundations'=>1,'course:data-analysis'=>1,'plan:pro'=>1];
    $html=render(static fn()=>cart_page());
    ok(substr_count($html,'class="cart-course"')===2,'two course cards render');
    ok(!str_contains($html,'plan:pro'),'the plan left in an old session is not shown');
    ok(!str_contains($html,'پلن یادگیری'),'no card calls itself a plan');
    ok(str_contains($html,'class="cart-course-grid"'),'the cards sit in a grid, not one wide row');
    ok(substr_count($html,'class="cart-course__cover"')===2,'every card carries a cover frame');
    ok(str_contains($html,'intro-to-ai-course-cover.webp'),'a card uses the course\'s own poster');
    ok(str_contains($html,'class="cart-course__glyph"'),'a course without a poster keeps a drawn glyph');
    ok(str_contains($html,'حذف از سبد'),'each card can leave the cart');
    ok(str_contains($html,'action="/cart/checkout"'),'the cart still offers the checkout');
    ok(!str_contains($html,'class="cart-product"'),'the old one-row product markup is gone');
    ok(str_contains($html,'دوره‌های سبد'),'the heading counts courses');
    unset($_SESSION['cart']);
}

echo "\nthe cart CSS gives the cards one width\n";
{
    $css=(string)file_get_contents(ROOT.'/public/assets/style.css');
    ok(preg_match('~\.cart-course-grid\{[^}]*display:grid~',$css)===1,'the cards are a grid');
    ok(preg_match('~\.cart-course-grid\{[^}]*repeat\(auto-fill,minmax\(240px,1fr\)\)~',$css)===1,'every card may grow to the same measure');
    ok(preg_match('~\.cart-course__cover\{[^}]*aspect-ratio:4/3~',$css)===1,'the poster keeps one frame');
    ok(preg_match('~\.cart-course__cover img\{[^}]*object-fit:contain~',$css)===1,'and is shown whole, never cropped');
    ok(preg_match('~\.cart-course h3\{[^}]*overflow-wrap:anywhere~',$css)===1,'a long title wraps inside its card');
    ok(!str_contains($css,'.cart-product{'),'the old product row is no longer styled');
    ok(preg_match('~@media\(max-width:560px\)\{(?:[^{}]|\{[^{}]*\})*?\.cart-course-grid\{grid-template-columns:minmax\(0,1fr\)\}~s',$css)===1,'a phone gets one card a row');
    $views=(string)file_get_contents(ROOT.'/src/views.php');
    ok(preg_match('~style\.css\?v=(\d+)~',$views,$version)===1 && (int)$version[1]>=55,'the stylesheet version was bumped for the cards');
}

echo "\na plan is bought from its card, straight into the checkout\n";
{
    $checkout=render(static fn()=>payment_checkout());
    ok(!str_contains($checkout,'آزمایشی'),'the checkout no longer calls the gateway experimental');
    ok(!str_contains($checkout,'sub-notice'),'and prints no experimental notice');
    ok(str_contains($checkout,'action="/payment/start"'),'the paid plan posts to the checkout');
    ok(!str_contains($checkout,'value="plan:pro"'),'no plan is offered as a cart key');
    ok(str_contains($checkout,'data-plan="free"') && str_contains($checkout,'data-plan="pro"'),'both plans stay on the page');

    $cards=render(static fn()=>plan_cards(false,'light'));
    ok(str_contains($cards,'action="/payment/start"'),'the shared plan card opens the checkout');
    ok(!str_contains($cards,'cart/add'),'and never adds a plan to the cart');

    $landing=(string)file_get_contents(ROOT.'/src/views.php');
    ok(!preg_match('~plan_purchase_button[^;]*cart~',$landing),'the landing plan card has no cart path');
}

echo "\nthe checkout page is written as a gateway, not a test\n";
{
    $src=(string)file_get_contents(ROOT.'/src/payments.php');
    ok(!str_contains($src,"'درگاه پرداخت آزمایشی'"),'the sandbox page title is gone');
    ok(!str_contains($src,'پرداخت آزمایشی'),'no button or flash says the payment is experimental');
    ok(str_contains($src,"head_page('پرداخت سفارش'"),'the page is titled as a checkout');
    ok(str_contains($src,'پرداخت و فعال‌سازی دسترسی'),'and its button states the outcome');
    $finance=(string)file_get_contents(ROOT.'/src/admin_finance.php');
    ok(str_contains($finance,'درگاه داخلی'),'the admin panel names the local gateway plainly');
}

echo "\nthe two new sessions state their real length\n";
{
    ok(AI_FOUNDATIONS_LESSONS[6][2]===48,'session seven is forty-eight minutes');
    ok(AI_FOUNDATIONS_LESSONS[7][2]===34,'session eight is thirty-four minutes');
    seed_ai_foundations();
    $minutes=q("SELECT duration_minutes FROM lessons l JOIN courses c ON c.id=l.course_id WHERE c.slug='ai-foundations' AND l.position IN (7,8) ORDER BY l.position")->fetchAll(PDO::FETCH_COLUMN);
    ok(array_map('intval',$minutes)===[48,34],'the seeded lessons carry the same lengths');
    $total=(int)q("SELECT estimated_duration_minutes FROM courses WHERE slug='ai-foundations'")->fetchColumn();
    ok($total===sum_curriculum_minutes(),'the course duration is the sum of the eight sessions ('.$total.' min)');
}

printf("\n%d passed, %d failed\n",$pass,$fail);
exit($fail===0 ? 0 : 1);
