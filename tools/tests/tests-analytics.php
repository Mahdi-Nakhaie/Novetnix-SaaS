<?php
declare(strict_types=1);

/*
 * Analytics and cohort suite.
 *
 * Every number is asserted against rows this file inserted, on a throwaway
 * database built by tools/tests/run.sh. The dates are relative to today so the
 * suite is stable whenever it runs, and the expectations are written as the
 * arithmetic the brief defines (active in period / cohort size).
 *
 *   APP_ROOT=/var/www/noventix ADMIN_DB=/tmp/x/db.sqlite php tools/tests/tests-analytics.php
 */

define('ROOT',getenv('APP_ROOT') ?: '/var/www/noventix');
$dbPath=getenv('ANALYTICS_DB') ?: '/tmp/nv-analytics/db.sqlite';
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

/* -------------------------------------------------------------------------
 * Time helpers
 * ---------------------------------------------------------------------- */
$tz=admin_timezone();
$today=new DateTimeImmutable('today',$tz);
function local_utc(string $localDate,string $time='12:00:00'): string {
    return (new DateTimeImmutable($localDate.' '.$time,admin_timezone()))
        ->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
}
function day_shift(DateTimeImmutable $date,int $days): string {
    return $date->modify(($days>=0?'+':'').$days.' days')->format('Y-m-d');
}
function week_start_of(DateTimeImmutable $date): DateTimeImmutable {
    $weekday=(int)$date->format('N');
    return $date->modify('-'.(($weekday-6+7)%7).' days');
}
function insert_user(string $name,string $phone,string $localDate,string $time='12:00:00'): int {
    q('INSERT INTO users(name,phone,role,created_at) VALUES (?,?,?,?)',[$name,$phone,'student',local_utc($localDate,$time)]);
    return (int)db()->lastInsertId();
}
function insert_event(int $userId,string $event,string $localDate,string $time='12:00:00'): void {
    q('INSERT INTO activities(user_id,event_name,created_at) VALUES (?,?,?)',[$userId,$event,local_utc($localDate,$time)]);
}

/* -------------------------------------------------------------------------
 * Ranges
 * ---------------------------------------------------------------------- */
echo "range — presets, comparison windows and rejection\n";
$presets=admin_range_presets();
foreach (['today','yesterday','7d','30d','90d','this_month','last_month'] as $key) {
    ok(isset($presets[$key]),'the '.$key.' preset exists');
}
$yesterday=admin_range_parse(['range'=>'yesterday']);
same($yesterday['from_date'],$today->modify('-1 day')->format('Y-m-d'),'yesterday starts yesterday');
same($yesterday['to_date'],$today->modify('-1 day')->format('Y-m-d'),'yesterday ends yesterday');
$month=admin_range_parse(['range'=>'this_month']);
same($month['from_date'],$today->modify('first day of this month')->format('Y-m-d'),'this month starts on the first');
same($month['to_date'],$today->format('Y-m-d'),'this month ends today');
$lastMonth=admin_range_parse(['range'=>'last_month']);
same($lastMonth['from_date'],$today->modify('first day of last month')->format('Y-m-d'),'last month starts on its first day');
same($lastMonth['to_date'],$today->modify('last day of last month')->format('Y-m-d'),'last month ends on its last day');

$week=admin_range_parse(['range'=>'7d']);
$previous=analytics_previous_range($week);
same($previous['to_date'],$today->modify('-7 days')->format('Y-m-d'),'the previous window ends the day before the range');
same($previous['from_date'],$today->modify('-13 days')->format('Y-m-d'),'the previous window is the same length');
$previousMonth=analytics_previous_range($lastMonth);
same($previousMonth['from_date'],$today->modify('first day of last month')->modify('-1 month')->format('Y-m-d'),'last month compares with the month before it');
$previousThisMonth=analytics_previous_range($month);
same($previousThisMonth['from_date'],$today->modify('first day of last month')->format('Y-m-d'),'this month compares with last month');

/* -------------------------------------------------------------------------
 * Percentage change
 * ---------------------------------------------------------------------- */
echo "change — percentages only where the baseline is a real number\n";
$up=analytics_change(120.0,100.0);
same($up['value'],20.0,'a rise from 100 to 120 is 20 percent');
same($up['state'],'up','the rise is labelled up');
$down=analytics_change(50.0,100.0);
same($down['value'],-50.0,'a fall from 100 to 50 is -50 percent');
same($down['state'],'down','the fall is labelled down');
$new=analytics_change(5.0,0.0);
same($new['value'],null,'a zero baseline produces no percentage');
same($new['state'],'new','a zero baseline is a state, not a number');
ok(str_contains(analytics_change_label($new),'صفر بود'),'the zero baseline is explained in words');
$zero=analytics_change(0.0,0.0);
same($zero['state'],'flat_zero','two zero periods are a flat zero');
$unknown=analytics_change(null,10.0);
same($unknown['state'],'unknown','a missing value is not comparable');
$flat=analytics_change(10.0,10.0);
same($flat['value'],0.0,'an unchanged value is zero percent');

/* -------------------------------------------------------------------------
 * Seed
 * ---------------------------------------------------------------------- */
$w0=week_start_of($today->modify('-6 weeks'));
$w2=week_start_of($today->modify('-4 weeks'));

$u1=insert_user('کاربر الف','09120000101',day_shift($w0,1));
$u2=insert_user('کاربر ب','09120000102',day_shift($w0,2));
$u3=insert_user('کاربر ج','09120000103',day_shift($w2,2));
$u4=insert_user('کاربر د','09120000104',$today->format('Y-m-d'));

insert_event($u1,'lesson_completed',day_shift($w0,8),'10:00:00');
insert_event($u1,'lesson_started',day_shift($w0,15),'11:00:00');
insert_event($u2,'user_logged_in',day_shift($w0,9),'09:00:00');
insert_event($u2,'user_registered',day_shift($w0,2),'12:30:00');
insert_event($u3,'course_started',day_shift($w2,9),'14:00:00');
insert_event($u4,'lesson_started',$today->format('Y-m-d'),'08:00:00');

/* -------------------------------------------------------------------------
 * Active definition and daily series
 * ---------------------------------------------------------------------- */
echo "daily — the active definition, buckets and rolling windows\n";
$weekRange=admin_range_parse(['range'=>'custom','from'=>day_shift($w0,8),'to'=>day_shift($w0,15)]);
$weekDaily=analytics_daily($weekRange);
same($weekDaily['active_total'],1,'the login-only user is not active');
same($weekDaily['events_total'],2,'only the two learning events count');

// WAU on the first day of a range must already see the warm-up week.
$oneDay=admin_range_parse(['range'=>'custom','from'=>day_shift($w0,15),'to'=>day_shift($w0,15)]);
$oneDayDaily=analytics_daily($oneDay);
same($oneDayDaily['dau'][0],1,'DAU on the last day is one');
same($oneDayDaily['wau'][0],1,'WAU counts the same user once across the window');
$noActivity=admin_range_parse(['range'=>'custom','from'=>day_shift($today,-90),'to'=>day_shift($today,-80)]);
$noActivityDaily=analytics_daily($noActivity);
same($noActivityDaily['events_total'],0,'a quiet range has no events');
same($noActivityDaily['dau'][0],0,'a quiet range has a real zero DAU');

echo "payload — metrics and comparison against the previous window\n";
$analyticsRange=admin_range_parse(['range'=>'custom','from'=>day_shift($w0,8),'to'=>day_shift($w0,15)]);
$payload=analytics_payload($analyticsRange);
same($payload['metrics']['new_users']['value'],0,'no registration in that week is zero, not missing');
same($payload['metrics']['active_users']['value'],1,'the active card follows the event definition');
same($payload['metrics']['dau']['value'],1.0,'the DAU card reads the last day of the range');
same($payload['metrics']['wau']['value'],1.0,'the WAU card reads the last rolling window');
same($payload['metrics']['total_users']['value'],4,'the total counts every seeded account');
same($payload['metrics']['growth_rate']['available'],true,'a non-zero baseline gives a growth rate');
ok(isset($payload['comparison']['rows'][0]['change_label']),'the comparison carries a human label');
ok(isset($payload['previous_range']['from']),'the payload names the comparison window');

/* -------------------------------------------------------------------------
 * Weekly cohort
 * ---------------------------------------------------------------------- */
echo "cohort — weekly grouping, retention and incomplete periods\n";
$cohortOptions=analytics_cohort_options(['granularity'=>'week','from'=>$w0->format('Y-m-d'),'to'=>$today->format('Y-m-d')]);
$cohort=analytics_cohort($cohortOptions);
same($cohort['granularity'],'week','the cohort is weekly');
$rowsByKey=[];
foreach ($cohort['rows'] as $row) $rowsByKey[$row['key']]=$row;
ok(isset($rowsByKey[$w0->format('Y-m-d')]),'the oldest cohort is keyed by its Saturday start');
$first=$rowsByKey[$w0->format('Y-m-d')] ?? null;
same($first['size'] ?? null,2,'both registrations in the first week share a cohort');
$cells=[];
foreach ($first['cells'] ?? [] as $cell) $cells[$cell['period']]=$cell;
same($cells[0]['percent'],100.0,'period zero is 100 percent by definition');
same($cells[1]['percent'],50.0,'one of two users returned in week one');
same($cells[1]['active'],1,'the heatmap reports the active count too');
same($cells[2]['percent'],50.0,'one of two users returned in week two');
same($cells[3]['percent'],0.0,'a completed week with no return is a real zero');
ok($cells[3]['complete']===true,'the third week is complete');

$currentKey=week_start_of($today)->format('Y-m-d');
$currentCohort=$rowsByKey[$currentKey] ?? null;
same($currentCohort['size'] ?? null,1,'the current week is its own cohort');
$currentCells=[];
foreach ($currentCohort['cells'] ?? [] as $cell) $currentCells[$cell['period']]=$cell;
ok(!array_key_exists('percent',$currentCells[1]) || $currentCells[1]['percent']===null,'the current cohort has no complete next week');
ok(($currentCells[1]['complete'] ?? true)===false,'an unfinished period is marked incomplete');
ok(!str_contains(admin_cohort_cell($currentCells[1],1),'٪'),'an unfinished cell prints a dash, not a percentage');

$w2Row=$rowsByKey[$w2->format('Y-m-d')] ?? null;
same($w2Row['size'] ?? null,1,'the later cohort holds one user');
$w2Cells=[];
foreach ($w2Row['cells'] ?? [] as $cell) $w2Cells[$cell['period']]=$cell;
same($w2Cells[1]['percent'],100.0,'that user returned in its first week');

same($cohort['summary']['week1'],66.7,'week-one retention is weighted across cohorts');
same($cohort['summary']['cohort_size'],4,'the summary counts the filtered cohorts');
same($cohort['summary']['month1'],null,'month retention is not reported in weekly mode');
ok($cohort['columns'][0]['label']==='هفتهٔ ثبت‌نام','the first column is labelled as the registration week');

echo "daily — a local day boundary is not a UTC day boundary\n";
$boundaryDay=day_shift($today,-10);
$u5=insert_user('کاربر مرزی','09120000105',day_shift($today,-12));
insert_event($u5,'lesson_started',$boundaryDay,'00:15:00');
$boundaryRange=admin_range_parse(['range'=>'custom','from'=>$boundaryDay,'to'=>$boundaryDay]);
$boundaryDaily=analytics_daily($boundaryRange);
same($boundaryDaily['events_total'],1,'the boundary event falls inside its local day');
same($boundaryDaily['active_total'],1,'the boundary event makes one user active that day');
$beforeDay=day_shift($today,-11);
$beforeRange=admin_range_parse(['range'=>'custom','from'=>$beforeDay,'to'=>$beforeDay]);
$beforeDaily=analytics_daily($beforeRange);
same($beforeDaily['events_total'],0,'the same instant is not counted on the UTC previous day');

/* -------------------------------------------------------------------------
 * Monthly cohort
 * ---------------------------------------------------------------------- */
echo "cohort — monthly grouping and retention\n";
$m0=$today->modify('first day of this month')->modify('-5 months');
$m1=$m0->modify('+1 month');
$m2=$m0->modify('+2 months');
$mu1=insert_user('ماهانه یک','09120000201',$m0->modify('+4 days')->format('Y-m-d'));
$mu2=insert_user('ماهانه دو','09120000202',$m0->modify('+6 days')->format('Y-m-d'));
insert_event($mu1,'project_completed',$m1->modify('+3 days')->format('Y-m-d'));
$monthOptions=analytics_cohort_options([
    'granularity'=>'month',
    'from'=>$m0->format('Y-m-d'),
    'to'=>$m0->modify('last day of this month')->format('Y-m-d'),
]);
$monthCohort=analytics_cohort($monthOptions);
same(count($monthCohort['rows']),1,'the month filter isolates one cohort');
$monthRow=$monthCohort['rows'][0];
same($monthRow['size'],2,'both monthly registrations are grouped together');
$monthCells=[];
foreach ($monthRow['cells'] as $cell) $monthCells[$cell['period']]=$cell;
same($monthCells[1]['percent'],50.0,'one of two monthly users returned in month one');
same($monthCells[2]['percent'],0.0,'the second month is a completed zero');
same($monthCohort['summary']['month1'],50.0,'month-one retention is reported in monthly mode');
same($monthCohort['summary']['week1'],null,'weekly retention is not reported in monthly mode');
ok($monthCohort['columns'][0]['label']==='ماه ثبت‌نام','the monthly first column is labelled as the registration month');

echo "cohort — empty and insufficient data\n";
$emptyOptions=analytics_cohort_options([
    'granularity'=>'week',
    'from'=>day_shift($today,-400),
    'to'=>day_shift($today,-390),
]);
$emptyCohort=analytics_cohort($emptyOptions);
ok($emptyCohort['empty']===true,'a filter with no registrations is empty');
same($emptyCohort['summary']['cohort_size'],0,'an empty filter has a zero cohort size');
same($emptyCohort['summary']['average_retention'],null,'an empty filter has no average retention');
same(count($emptyCohort['rows']),0,'no cohort rows are invented');

$freshOptions=analytics_cohort_options([
    'granularity'=>'week',
    'from'=>$today->format('Y-m-d'),
    'to'=>$today->format('Y-m-d'),
]);
$freshCohort=analytics_cohort($freshOptions);
ok($freshCohort['insufficient']===true,'a cohort with no finished period is insufficient');
same($freshCohort['summary']['average_retention'],null,'no completed period means no average');

$badOptions=analytics_cohort_options(['granularity'=>'week','from'=>'2026-05-10','to'=>'2026-05-01']);
ok($badOptions['error']!==null,'a reversed cohort filter is rejected');
same($badOptions['granularity'],'week','a rejected filter keeps a usable granularity');

/* -------------------------------------------------------------------------
 * Education metrics
 * ---------------------------------------------------------------------- */
echo "education — only the figures the product records\n";
$eduRange=admin_range_parse(['range'=>'custom','from'=>day_shift($today,-30),'to'=>$today->format('Y-m-d')]);
q('INSERT INTO courses(slug,title,description,status) VALUES (?,?,?,?)',['demo','دورهٔ آزمایشی','برای تست تحلیلی','published']);
$courseId=(int)db()->lastInsertId();
q('INSERT INTO lessons(course_id,title,content,position,status) VALUES (?,?,?,?,?)',[$courseId,'درس یک','محتوا',1,'published']);
$lessonId=(int)db()->lastInsertId();
q('INSERT INTO lesson_progress(user_id,lesson_id,status,completed_at) VALUES (?,?,?,?)',[$u1,$lessonId,'completed',local_utc(day_shift($today,-3))]);
q('INSERT INTO projects(user_id,catalog_index,created_at) VALUES (?,?,?)',[$u1,1,local_utc(day_shift($today,-4))]);
$projectId=(int)db()->lastInsertId();
q('INSERT INTO workspace_runs(project_id,request_key,revision,entrypoint,snapshot_json,state,created_at) VALUES (?,?,?,?,?,?,?)',[$projectId,'run-1',1,'main.py','{}','recorded',local_utc(day_shift($today,-2))]);
$runId=(int)db()->lastInsertId();
q('INSERT INTO project_completions(user_id,learning_key,project_id,run_id,revision,snapshot_hash,assessment_version,xp,completed_at) VALUES (?,?,?,?,?,?,?,?,?)',[$u1,'demo', $projectId,$runId,1,str_repeat('a',64),'v1',50,local_utc(day_shift($today,-2))]);
// The product writes the completion and its XP ledger row together; the
// analytics figure reads the ledger, so the fixture must seed both.
q('INSERT INTO xp_transactions(user_id,source,source_key,amount,label,created_at) VALUES (?,?,?,?,?,?)',[$u1,'project','demo',50,'تکمیل پروژه',local_utc(day_shift($today,-2))]);
$education=analytics_education_metrics($eduRange);
same($education['lesson_completions']['value'],1,'a completed lesson in the range is counted');
same($education['project_starts']['value'],1,'a project created in the range is counted');
same($education['project_completions']['value'],1,'an assessed project in the range is counted');
same($education['xp_earned']['value'],50,'XP is the sum the assessment stored');
same($education['course_completions']['available'],false,'course completion is unavailable, not zero');
same($education['challenge_completions']['available'],false,'challenge completion is unavailable, not zero');
same($education['course_completions']['value'],null,'an unavailable metric carries no value');

/* -------------------------------------------------------------------------
 * Rendering
 * ---------------------------------------------------------------------- */
echo "render — the analytics page and the cohort heatmap\n";
$owner=['id'=>1,'username'=>'mahdi.owner','phone'=>'09121234567','role'=>'owner','status'=>'active','created_at'=>time()-86400,'session_id'=>1,'csrf'=>str_repeat('a',64)];
ob_start(); admin_page_analytics($owner,['range'=>'30d']); $html=ob_get_clean();
ok(str_contains($html,'<title>تحلیل و آمار | پنل مدیریت Noventix</title>'),'the analytics page names itself');
ok(str_contains($html,'data-adm-metric="dau"'),'the DAU card is rendered');
ok(str_contains($html,'data-adm-metric="wau"'),'the WAU card is rendered');
ok(str_contains($html,'data-adm-metric="mau"'),'the MAU card is rendered');
ok(str_contains($html,'data-adm-metric="growth_rate"'),'the growth rate card is rendered');
ok(substr_count($html,'data-adm-chart=')===6,'six growth and activity charts are rendered',(string)substr_count($html,'data-adm-chart='));
ok(str_contains($html,'مقایسه با دورهٔ قبل'),'the comparison table is rendered');
ok(str_contains($html,'شاخص‌های آموزشی'),'the education section is rendered');
ok(str_contains($html,'data-adm-metric="course_completions"'),'the unavailable course completion metric is shown');
ok(str_contains($html,'adm-metric__na'),'an unavailable metric prints a dash');
ok(str_contains($html,'دورهٔ قبل صفر بود') || str_contains($html,'قابل مقایسه نیست'),'a zero baseline is explained');
ok(str_contains($html,'adm-sidebar') && str_contains($html,'aria-current="page"'),'the page sits inside the shell with its own menu item active');
ok(str_contains($html,'href="/admin/analytics?range=today"'),'the range control links to a filtered URL');
ok(!preg_match('~<[^>]+\sstyle="~',$html),'the analytics page has no inline style');
ok(!preg_match('~<script(?![^>]*src=)[^>]*>~',$html),'the analytics page has no inline script');
ok(!str_contains($html,'admin_accounts'),'no table name leaks into the page');

ob_start(); admin_page_cohort($owner,['granularity'=>'week','from'=>$w0->format('Y-m-d'),'to'=>$today->format('Y-m-d')]); $cohortHtml=ob_get_clean();
ok(str_contains($cohortHtml,'<title>تحلیل Cohort | پنل مدیریت Noventix</title>'),'the cohort page names itself');
ok(str_contains($cohortHtml,'نقشهٔ حرارتی ماندگاری'),'the heatmap card is rendered');
ok(str_contains($cohortHtml,'adm-heat--r5'),'a high-retention cell gets the strongest band');
ok(str_contains($cohortHtml,'adm-heat--na'),'an unfinished period gets the empty band');
ok(str_contains($cohortHtml,'data-adm-metric="week1"'),'week-one retention is summarised');
ok(str_contains($cohortHtml,'data-adm-metric="average_retention"'),'average retention is summarised');
ok(str_contains($cohortHtml,'هفتگی') && str_contains($cohortHtml,'ماهانه'),'the granularity toggle is present');
ok(str_contains($cohortHtml,'type="date"'),'the registration filter is a real date form');
ok(str_contains($cohortHtml,'روش محاسبه'),'the calculation is explained on the page');
ok(!preg_match('~<[^>]+\sstyle="~',$cohortHtml),'the cohort page has no inline style');

ob_start(); admin_page_cohort($owner,['granularity'=>'month']); $emptyHtml=ob_get_clean();
ok(str_contains($emptyHtml,'adm-heat') || str_contains($emptyHtml,'Cohortی'),'the monthly page renders its heatmap or empty state');

echo "css — the heatmap bands are fixed and readable\n";
$css=(string)file_get_contents(ROOT.'/public/assets/admin-panel.css');
foreach (['adm-heat--r1','adm-heat--r2','adm-heat--r3','adm-heat--r4','adm-heat--r5','adm-heat--na'] as $class) {
    ok(str_contains($css,'.'.$class),'the stylesheet defines '.$class);
}
ok(str_contains($css,'.adm-table--heat'),'the heatmap table has its own density');
ok(str_contains($css,'max-width:640px'),'the heatmap adapts on phones');
ok(!str_contains($css,'!important') || substr_count($css,'!important')<=4,'the analytics styles avoid !important');

finish();
