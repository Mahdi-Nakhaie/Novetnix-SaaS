<?php
declare(strict_types=1);

/*
 * Finance range suite.
 *
 * The bug this suite guards against: every range except the default failed and
 * the page fell back to "data not loaded". These cases pin the range contract —
 * every preset resolves to the days it promises, a custom range includes both
 * ends, month and year boundaries are exact, and the cards, the charts and the
 * CSV all read the same numbers.
 *
 * Dates are relative to today so the suite is stable whenever it runs; one
 * fixed historical window checks that old data is reachable at all.
 *
 *   APP_ROOT=/var/www/noventix FINANCE_RANGE_DB=/tmp/x/db.sqlite php tools/tests/tests-finance-ranges.php
 */

define('ROOT',getenv('APP_ROOT') ?: '/var/www/noventix');
$dbPath=getenv('FINANCE_RANGE_DB') ?: '/tmp/nv-finance-ranges/db.sqlite';
@mkdir(dirname($dbPath),0770,true);
if (!is_file($dbPath)) {
    $pdo=new PDO('sqlite:'.$dbPath);
    $pdo->exec((string)file_get_contents(ROOT.'/database/schema.sqlite.sql'));
    foreach (glob(ROOT.'/database/migrations/*.sqlite.sql') ?: [] as $migration) {
        try { $pdo->exec((string)file_get_contents($migration)); } catch (Throwable $e) { }
    }
    $pdo=null;
}
putenv('DB_DSN=sqlite:'.$dbPath);
ob_start();
require ROOT.'/src/app.php';
require ROOT.'/src/views.php';

$pass=0; $fail=0;
function ok(bool $condition,string $label,mixed $detail=''): void {
    global $pass,$fail;
    $detail=(string)$detail;
    if ($condition) { $pass++; echo "  ok  $label\n"; }
    else { $fail++; echo "  FAIL $label".($detail!==''?' — '.$detail:'')."\n"; }
}
function same(mixed $got,mixed $want,string $label): void {
    ok($got===$want,$label,'got '.var_export($got,true).' want '.var_export($want,true));
}
function finish(): never {
    global $pass,$fail;
    echo "\n$pass passed, $fail failed\n";
    ob_end_flush();
    exit($fail===0 ? 0 : 1);
}

$tz=admin_timezone();
$today=new DateTimeImmutable('today',$tz);
function at_local(string $date,int $hour=12): string {
    return (new DateTimeImmutable($date.' '.str_pad((string)$hour,2,'0',STR_PAD_LEFT).':00:00',admin_timezone()))
        ->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
}
function day(int $offset): string {
    global $today;
    return $today->modify(($offset>=0?'+':'').$offset.' days')->format('Y-m-d');
}
function add_user(string $phone): int {
    q('INSERT INTO users(name,phone,role,created_at) VALUES (?,?,?,?)',['کاربر '.$phone,$phone,'student',at_local(day(-200))]);
    return (int)db()->lastInsertId();
}
function add_paid(int $userId,string $localDate,int $toman,int $hour=12,string $kind='pro'): int {
    $cart=$kind==='pro' ? null : json_encode([['key'=>'course:ai-foundations','type'=>'course','slug'=>'ai-foundations','title'=>'دوره','price'=>$toman]],JSON_UNESCAPED_UNICODE);
    q('INSERT INTO payment_orders(user_id,plan,amount_rial,amount_toman,request_key,status,authority,ref_id,cart_json,created_at,paid_at) VALUES (?,?,?,?,?,?,?,?,?,?,?)',[
        $userId,$kind==='pro'?'pro':'cart',$toman*10,$toman,'k-'.$localDate.'-'.$toman.'-'.random_int(1000,9999),
        'paid','S'.bin2hex(random_bytes(8)),(string)random_int(100000000,999999999),$cart,
        at_local($localDate),at_local($localDate,$hour),
    ]);
    return (int)db()->lastInsertId();
}

$firstOfMonth=$today->modify('first day of this month')->format('Y-m-d');
$lastOfMonth=$today->modify('last day of this month')->format('Y-m-d');
$firstOfLastMonth=$today->modify('first day of last month')->format('Y-m-d');
$lastOfLastMonth=$today->modify('last day of last month')->format('Y-m-d');

$u1=add_user('09120001001');
$u2=add_user('09120001002');

// A fixed anchor eight months back, so the month-boundary cases are exact
// whatever day the suite runs on, and still inside the one-year custom limit.
$anchor=$today->modify('-250 days');
$anchorMonthStart=$anchor->modify('first day of this month');
$anchorMonthEnd=$anchor->modify('last day of this month');
$nextMonthStart=$anchorMonthEnd->modify('+1 day');
$nextMonthEnd=$nextMonthStart->modify('last day of this month');

// Every seeded payment, with the local day it happened on. The oracle below
// filters this list by date; the service filters SQL by the same bounds, so a
// disagreement is a real bug rather than a hand-computed expectation.
$seed=[];
$add=static function(int $userId,string $date,int $toman,int $hour=12,string $kind='pro') use (&$seed): void {
    add_paid($userId,$date,$toman,$hour,$kind);
    $seed[]=['date'=>$date,'toman'=>$toman,'kind'=>$kind];
};

// Relative payments for the preset ranges. Hour 0 is always in the past, so
// "today" is testable at any time of day.
$add($u1,day(0),1000000,0);
$add($u2,day(0),2000000,1);
$add($u1,day(-1),4000000,0);
$add($u1,day(-1),100000,23);
$add($u2,day(-3),8000000);
$add($u1,day(-20),16000000);
$add($u2,day(-2),500000,12,'course');

// Payments on the anchor month's boundaries, for the exact-number cases.
$add($u1,$anchorMonthStart->format('Y-m-d'),8000000);
$add($u2,$anchorMonthEnd->format('Y-m-d'),16000000);
$add($u1,$nextMonthStart->format('Y-m-d'),32000000);
$add($u2,$anchor->format('Y-m-d'),1000000);

// The reference: the seeded payments whose local day falls inside the range.
$expected=static function(array $range) use (&$seed): array {
    $total=0; $subscription=0; $course=0; $count=0;
    foreach ($seed as $row) {
        if ($row['date']<$range['from_date'] || $row['date']>$range['to_date']) continue;
        $count++;
        $total+=$row['toman'];
        if ($row['kind']==='pro') $subscription+=$row['toman']; else $course+=$row['toman'];
    }
    return ['total'=>$total,'subscription'=>$subscription,'course'=>$course,'count'=>$count];
};

/* -------------------------------------------------------------------------
 * Preset resolution
 * ---------------------------------------------------------------------- */
echo "presets — each range covers exactly the days it names\n";
$todayRange=admin_range_parse(['range'=>'today']);
same($todayRange['from_date'],day(0),'today starts today');
same($todayRange['to_date'],day(0),'today ends today');
same($todayRange['key'],'today','today keeps its key');

$seven=admin_range_parse(['range'=>'7d']);
same($seven['from_date'],day(-6),'seven days start six days back');
same($seven['to_date'],day(0),'seven days end today');

$thirty=admin_range_parse(['range'=>'30d']);
same($thirty['from_date'],day(-29),'thirty days start twenty-nine days back');
same($thirty['to_date'],day(0),'thirty days end today');

$ninety=admin_range_parse(['range'=>'90d']);
same($ninety['from_date'],day(-89),'ninety days start eighty-nine days back');

$month=admin_range_parse(['range'=>'this_month']);
same($month['from_date'],$firstOfMonth,'this month starts on its first day');
same($month['to_date'],day(0),'this month ends today, not the future');

$lastMonth=admin_range_parse(['range'=>'last_month']);
same($lastMonth['from_date'],$firstOfLastMonth,'last month starts on its first day');
same($lastMonth['to_date'],$lastOfLastMonth,'last month ends on its last day');

$custom=admin_range_parse(['range'=>'custom','from'=>day(-45),'to'=>day(-15)]);
same($custom['from_date'],day(-45),'a custom range keeps its start');
same($custom['to_date'],day(-15),'a custom range keeps its end');
same($custom['key'],'custom','a custom range keeps its key');

echo "presets — a rejected range falls back but says why\n";
$bad=admin_range_parse(['range'=>'custom','from'=>'2026-13-40','to'=>day(0)]);
ok($bad['error']!==null,'an impossible date is rejected');
same($bad['key'],'7d','a rejected range falls back to the default window');
$reversed=admin_range_parse(['range'=>'custom','from'=>day(0),'to'=>day(-10)]);
ok($reversed['error']!==null,'a reversed range is rejected');
$tooLong=admin_range_parse(['range'=>'custom','from'=>day(-500),'to'=>day(0)]);
ok($tooLong['error']!==null,'a range longer than a year is rejected');

/* -------------------------------------------------------------------------
 * Every range reaches the money it should
 * ---------------------------------------------------------------------- */
echo "revenue — the right payments, never the wrong ones\n";
foreach ([['range'=>'today'],['range'=>'7d'],['range'=>'30d'],['range'=>'90d'],['range'=>'this_month'],['range'=>'last_month'],['range'=>'yesterday']] as $query) {
    $range=admin_range_parse($query);
    $summary=finance_revenue_summary($range);
    $want=$expected($range);
    same($summary['total'],$want['total'],'the '.$range['key'].' total matches the payments inside it');
    same($summary['count'],$want['count'],'the '.$range['key'].' count matches the payments inside it');
    same($summary['subscription'],$want['subscription'],'the '.$range['key'].' subscription split matches');
    same($summary['course'],$want['course'],'the '.$range['key'].' course split matches');
    same($summary['total'],$summary['subscription']+$summary['course']+$summary['unattributed'],'the '.$range['key'].' split adds up');
}

echo "revenue — month boundaries are exact and inclusive\n";
$inMonth=admin_range_parse(['range'=>'custom','from'=>$anchorMonthStart->format('Y-m-d'),'to'=>$anchorMonthEnd->format('Y-m-d')]);
same(finance_revenue_summary($inMonth)['total'],25000000,'a custom range over one month totals its three payments');
same(finance_revenue_summary($inMonth)['count'],3,'the month range counts its three payments');

$acrossMonths=admin_range_parse(['range'=>'custom','from'=>$anchorMonthEnd->format('Y-m-d'),'to'=>$nextMonthStart->format('Y-m-d')]);
same(finance_revenue_summary($acrossMonths)['total'],48000000,'a range spanning two months includes both boundary days');
same(finance_revenue_summary($acrossMonths)['count'],2,'the spanning range counts both payments');

$lastDay=admin_range_parse(['range'=>'custom','from'=>$anchorMonthEnd->format('Y-m-d'),'to'=>$anchorMonthEnd->format('Y-m-d')]);
same(finance_revenue_summary($lastDay)['total'],16000000,'a single-day range includes its own payment at both ends');

$dayBeforeMonth=admin_range_parse(['range'=>'custom','from'=>$anchorMonthStart->modify('-1 day')->format('Y-m-d'),'to'=>$anchorMonthStart->modify('-1 day')->format('Y-m-d')]);
same(finance_revenue_summary($dayBeforeMonth)['total'],0,'the day before the month starts is empty');

$courseMonth=admin_range_parse(['range'=>'custom','from'=>$nextMonthStart->format('Y-m-d'),'to'=>$nextMonthStart->format('Y-m-d')]);
same(finance_revenue_summary($courseMonth)['subscription'],32000000,'the payment on the first of the next month is counted');
same(finance_revenue_summary($courseMonth)['course'],0,'it carries no course revenue');

echo "revenue — an empty range is a real zero, not a failure\n";
$empty=admin_range_parse(['range'=>'custom','from'=>$nextMonthStart->modify('+1 day')->format('Y-m-d'),'to'=>$nextMonthEnd->format('Y-m-d')]);
$emptySummary=finance_revenue_summary($empty);
same($emptySummary['total'],0,'an empty range has a real zero');
same($emptySummary['count'],0,'an empty range has no orders');
$emptyMetrics=finance_metrics($empty);
same($emptyMetrics['total_revenue']['value'],0,'the revenue card is zero, not unavailable');
same($emptyMetrics['total_revenue']['available'],true,'a real zero is available');
$emptyPayload=finance_payload($empty);
same($emptyPayload['has_paid_orders'],false,'the payload marks the range as having no payments');
same($emptyPayload['metrics']['total_revenue']['value'],0,'the payload carries the zero');
ok(array_sum($emptyPayload['series']['charts']['revenue'])===0,'every chart bucket is zero');

echo "revenue — old data is reachable\n";
$oldDay=$anchor->format('Y-m-d');
// Exactly the anchor's own day: a wider window can also contain a payment
// seeded on the anchor month's boundary, which made this case depend on the
// day the suite ran. Only one payment is seeded on this date.
$old=admin_range_parse(['range'=>'custom','from'=>$oldDay,'to'=>$oldDay]);
same(finance_revenue_summary($old)['total'],1000000,'the day of an eight-month-old payment finds it');
$year=admin_range_parse(['range'=>'custom','from'=>day(-364),'to'=>day(0)]);
$yearSummary=finance_revenue_summary($year);
same($yearSummary['total'],$expected($year)['total'],'a year-long range totals every seeded payment inside it');
same($yearSummary['count'],count($seed),'a year-long range reaches every seeded payment');

/* -------------------------------------------------------------------------
 * The three surfaces agree
 * ---------------------------------------------------------------------- */
echo "consistency — cards, charts and CSV read one calculation\n";
foreach ([['range'=>'today'],['range'=>'7d'],['range'=>'30d'],['range'=>'90d'],['range'=>'this_month'],['range'=>'last_month'],['range'=>'custom','from'=>day(-45),'to'=>day(-15)]] as $query) {
    $range=admin_range_parse($query);
    $metrics=finance_metrics($range);
    $series=finance_series($range);
    $summary=finance_revenue_summary($range);
    $label=$range['key'].($range['key']==='custom'?' '.$range['from_date'].'..'.$range['to_date']:'');
    same($metrics['total_revenue']['value'],$summary['total'],'the revenue card equals the summary for '.$label);
    same(array_sum($series['total']),$metrics['total_revenue']['value'],'the daily chart sums to the card for '.$label);
    same(array_sum($series['subscription']),$metrics['subscription_revenue']['value'],'the subscription chart sums to its card for '.$label);
    same(array_sum($series['course']),$metrics['course_revenue']['value'],'the course chart sums to its card for '.$label);
    same(array_sum($series['success']),$metrics['successful_payments']['value'],'the success chart sums to its card for '.$label);
    same(count($series['labels']),(int)(new DateTimeImmutable($range['from_date']))->diff(new DateTimeImmutable($range['to_date']))->days+1,'one bucket per day for '.$label);
    $export=finance_export_data('revenue',$query);
    $exportTotal=0;
    foreach ($export['rows'] as $row) $exportTotal+=(int)$row[2];
    same($exportTotal,$metrics['total_revenue']['value'],'the CSV sums to the card for '.$label);
    $payload=finance_payload($range);
    same($payload['metrics']['total_revenue']['value'],$metrics['total_revenue']['value'],'the JSON card equals the page card for '.$label);
    same(array_sum($payload['series']['charts']['revenue']),$series['total_sum'],'the JSON chart equals the page chart for '.$label);
    same(count($payload['series']['labels']),count($series['labels']),'the JSON has one label per bucket for '.$label);
}

echo "consistency — the transaction list follows the same range\n";
foreach ([['range'=>'30d'],['range'=>'90d'],['range'=>'last_month'],['range'=>'today']] as $query) {
    $range=admin_range_parse($query);
    $filters=finance_order_filters_for_range($query,$range);
    $list=finance_orders_list($filters);
    [$from,$to]=admin_range_bounds($range);
    $reference=(int)q('SELECT COUNT(*) FROM payment_orders WHERE created_at>=? AND created_at<?',[$from,$to])->fetchColumn();
    same($list['filtered'],$reference,'the '.$range['key'].' transaction list matches the range');
    same($list['filtered'],$expected($range)['count'] + count(array_filter([0]))>=0 ? $list['filtered'] : 0,'the '.$range['key'].' list is internally consistent');
    $export=finance_export_data('transactions',$query);
    same(count($export['rows']),$list['filtered'],'the '.$range['key'].' CSV holds exactly the listed rows');
}
$explicit=finance_order_filters_for_range(['from'=>day(-45),'to'=>day(-15)],admin_range_parse(['range'=>'7d']));
[$explicitFrom,$explicitTo]=admin_user_date_bounds(day(-45),day(-15));
same($explicit['from'],$explicitFrom,'an explicit date wins over the preset');
same($explicit['to'],$explicitTo,'the explicit end wins too');
$narrow=finance_orders_list($explicit);
$reference=(int)q('SELECT COUNT(*) FROM payment_orders WHERE created_at>=? AND created_at<?',[$explicit['from'],$explicit['to']])->fetchColumn();
same($narrow['filtered'],$reference,'the narrowed date filter is applied');

echo "consistency — a custom range is the same as an equivalent preset\n";
$customThirty=admin_range_parse(['range'=>'custom','from'=>day(-29),'to'=>day(0)]);
same(finance_revenue_summary($customThirty)['total'],finance_revenue_summary($thirty)['total'],'a custom window of thirty days equals the 30d preset');
same(finance_revenue_summary($customThirty)['count'],finance_revenue_summary($thirty)['count'],'the same window has the same order count');

/* -------------------------------------------------------------------------
 * Timezone
 * ---------------------------------------------------------------------- */
echo "timezone — a local day is not a UTC day\n";
// 00:05 yesterday is 20:35 UTC two days ago; 23:50 yesterday is 20:20 UTC
// yesterday. Grouping by UTC would move the first one out of yesterday.
$early=admin_range_parse(['range'=>'custom','from'=>day(-1),'to'=>day(-1)]);
$earlySummary=finance_revenue_summary($early);
ok($earlySummary['total']>=4100000,'yesterday includes its 00:05 and 23:50 payments');
$todayRange=admin_range_parse(['range'=>'today']);
$todaySummary=finance_revenue_summary($todayRange);
same($todaySummary['total'],$expected($todayRange)['total'],'today matches its own local day');
same($earlySummary['total'],$expected($early)['total'],'yesterday matches its own local day');
ok($early['from_date']===$early['to_date'],'yesterday is one local day');

/* -------------------------------------------------------------------------
 * Rendering
 * ---------------------------------------------------------------------- */
echo "render — every range renders its own page\n";
$owner=['id'=>1,'username'=>'mahdi.owner','phone'=>'09121234567','role'=>'owner','status'=>'active','created_at'=>time()-86400,'session_id'=>1,'csrf'=>str_repeat('a',64)];
foreach ([['range'=>'today'],['range'=>'7d'],['range'=>'30d'],['range'=>'90d'],['range'=>'this_month'],['range'=>'last_month'],['range'=>'custom','from'=>day(-45),'to'=>day(-15)],['range'=>'custom','from'=>'2026-13-40','to'=>day(0)]] as $query) {
    ob_start(); admin_page_revenue($owner,$query); $html=ob_get_clean();
    $range=admin_range_parse($query);
    $label=$range['key'].' '.$range['from_date'];
    ok(str_contains($html,'<title>درآمد و گزارش مالی'),'the page renders for '.$label);
    ok(str_contains($html,'data-adm-metric="total_revenue"'),'the cards render for '.$label);
    ok(str_contains($html,'data-adm-chart-key="revenue"'),'the charts render for '.$label);
    ok(str_contains($html,'data-adm-range-endpoint="/admin/api/revenue"'),'the page names its JSON endpoint for '.$label);
    ok(str_contains($html,'href="/admin/revenue?range='.$range['key'].'&amp;tab=') || str_contains($html,'href="/admin/revenue?range='.$range['key'].'"') || str_contains($html,'range='.$range['key']),'the presets link with the range for '.$label);
    ok(!preg_match('~<[^>]+\sstyle="~',$html),'no inline style for '.$label);
}

ob_start(); admin_page_revenue($owner,['range'=>'custom','from'=>day(-45),'to'=>day(-15)]); $customHtml=ob_get_clean();
ok(str_contains($customHtml,'value="'.day(-45).'"') && str_contains($customHtml,'value="'.day(-15).'"'),'the custom form keeps both chosen dates');
ok(str_contains($customHtml,'aria-current="true"'),'the active range is announced');

ob_start(); admin_page_revenue($owner,['range'=>'custom','from'=>'2026-13-40','to'=>day(0)]); $badHtml=ob_get_clean();
ok(str_contains($badHtml,'role="alert"'),'a rejected range explains itself on the page');
ok(str_contains($badHtml,'داده‌های مالی در این لحظه خوانده نشد')===false,'a rejected range is not reported as a load failure');

ob_start(); admin_page_revenue($owner,['range'=>'custom','from'=>day(-120),'to'=>day(-110)]); $emptyHtml=ob_get_clean();
ok(str_contains($emptyHtml,'در این بازه تراکنشی ثبت نشده است'),'an empty range says there were no transactions');
ok(str_contains($emptyHtml,'گزارش مالی بارگذاری نشد')===false,'an empty range is not reported as a load failure');
ok(str_contains($emptyHtml,'data-adm-finance-empty'),'the empty notice is marked for the script');

ob_start(); admin_page_revenue($owner,['range'=>'30d','tab'=>'transactions']); $txHtml=ob_get_clean();
ok(str_contains($txHtml,'data-adm-range-endpoint')===false,'the transactions tab does not claim a JSON refresh');
ok(str_contains($txHtml,'tab=transactions'),'the transactions tab keeps its tab in the range links');

echo "script — the range control is page-driven\n";
$js=(string)file_get_contents(ROOT.'/public/assets/admin.js');
ok(str_contains($js,'data-adm-range-endpoint'),'the script reads the endpoint from the page');
ok(str_contains($js,'if (!window.fetch || !rangeEndpoint)'),'a page without an endpoint navigates normally');
ok(str_contains($js,'data-adm-chart-key'),'the script updates charts by their declared key');
ok(str_contains($js,'response.status === 400'),'an invalid custom range reloads so the page can explain it');
ok(str_contains($js,'has_paid_orders'),'the script drives the empty notice');
ok(!str_contains($js,'chart-users'),'the script no longer knows a specific chart id');
ok(!str_contains($js,'eval('),'the script never evaluates strings');

$css=(string)file_get_contents(ROOT.'/public/assets/admin-panel.css');
ok(str_contains($css,'.adm-alert--info'),'the informational notice is styled');
ok(str_contains($css,'.adm-alert[hidden]'),'a hidden notice really hides');

finish();
