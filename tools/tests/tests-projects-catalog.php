<?php
declare(strict_types=1);

/* Acceptance checks for the public Projects catalogue: nine cards a page,
 * server-side pagination, and the artwork each project shows.
 *
 * Every case renders the real page function against a throwaway database. The
 * key-to-artwork mapping is checked here as data: the covers that shipped before
 * the page was paginated must still point at the files they always pointed at,
 * and every project must show its own image or none — never another project's.
 */

define('ROOT', getenv('APP_ROOT') ?: '/var/www/noventix');
putenv('DB_DSN=sqlite:'.(getenv('PROJECTS_CATALOG_DB') ?: '/tmp/nv-projects-catalog/db.sqlite'));
// The same order public/index.php loads them in: the shared views first, then
// the routes that render them.
require_once ROOT.'/src/views.php';
require ROOT.'/src/router.php';

$pass=0; $fail=0;
function ok(bool $c,string $l): void { global $pass,$fail; if ($c) { $pass++; echo "  ok  $l\n"; } else { $fail++; echo "  FAIL $l\n"; } }
function render(callable $fn): string { ob_start(); $fn(); return (string)ob_get_clean(); }
function with_query(array $query,callable $fn): string {
    $old=$_GET; $_GET=$query;
    try { return render($fn); } finally { $_GET=$old; }
}
// The page as a visitor asks for it: page one is the bare URL, the rest carry
// ?page=N exactly as the pager links them.
function catalogue_page(int $page): string {
    return with_query($page>1 ? ['page'=>(string)$page] : [],'page_projects');
}
function cards(string $html): array {
    preg_match_all('~<article class="project-card">(.*?)</article>~s',$html,$rows);
    $out=[];
    foreach ($rows[1] as $body) {
        preg_match('~<h3>(.*?)</h3>~su',$body,$title);
        preg_match('~<img src="/assets/([^"]+)"~',$body,$image);
        preg_match('~href="/project/(\d+)"~',$body,$link);
        preg_match('~class="visual-number">(.*?)<~su',$body,$number);
        $out[]=['title'=>$title[1] ?? '','cover'=>$image[1] ?? null,'index'=>(int)($link[1] ?? -1),'number'=>$number[1] ?? ''];
    }
    return $out;
}
// The current page number the pager marks, read from the markup rather than
// from a separate line of text.
function current_page(string $html): string {
    return preg_match('~class="project-pager__num is-current" aria-current="page">(.*?)<~su',$html,$m) ? $m[1] : '';
}

db()->exec(file_get_contents(ROOT.'/database/schema.sqlite.sql'));

$GLOBALS['me']=null;
$GLOBALS['path']='projects';

$total=count(PROJECTS);
$pages=(int)ceil($total/PROJECTS_PER_PAGE);

// The first 36 covers, by catalogue index: the file each project shows. They
// were replaced once with a new artwork set, so this list pins the replacement
// as tightly as it pinned the originals: a cover may not drift to another file.
// The two projects that share a topic with an earlier one keep their own older
// file instead of borrowing the neighbour's picture.
$original=[
    'house-price-prediction-regression.webp',
    'multi-class-flower-classification.webp',
    'diabetes-risk-prediction.webp',
    'text-sentiment-analysis.webp',
    'flight_delay_prediction.webp',
    'future_temperature_prediction.webp',
    'house_price_prediction.webp',
    'iris_flower_classification.webp',
    'diabetes_prediction_using_training_data.webp',
    'flight-delay-analysis.jpg',
    'sentiment-classification.jpg',
    'machine_learning_pipeline.webp',
    'personalized_welcome_card.webp',
    'shopping_cost_calculator.webp',
    'celsius_to_fahrenheit_converter.webp',
    'student_pass_fail_prediction.webp',
    'even_numbers_filtering_and_summation.webp',
    'measurement_summary_statistics.webp',
    'text_word_counter.webp',
    'book_title_search.webp',
    'inventory_management_system.webp',
    'shopping_cart_with_discount.webp',
    'exam_track_rules_validation.webp',
    'unique_participants_list.webp',
    'class_summary_report.webp',
    'clean_numeric_ids.webp',
    'csv_sales_report.webp',
    'upload_app_settings.webp',
    'file_extension_catalog.webp',
    'secure_text_to_integer.webp',
    'deadline_countdown.webp',
    'study_time_report.webp',
    'decimal_invoice_calculator.webp',
    'prime_number_boundary_test.webp',
    'numpy_numeric_report.webp',
    'pandas_expense_category_report.webp',
];

// The artwork added with this page: one file per catalogue key, named after the
// project it belongs to. A key that is not here has no artwork and must keep the
// generated visual instead of borrowing someone else's picture.
$added=[
    'py-password-audit'=>'password-strenght-checker',
    'py-sales-tax'=>'shopping-cart-tax-calculater',
    'py-text-cleaner'=>'name-list-cleaner',
    'py-scoreboard'=>'score-ranking',
    'py-frequency-table'=>'tag_frequency_table',
    'py-api-payload'=>'signup_payload_validator',
    'py-report-builder'=>'performance_report_generator',
    'py-task-report'=>'task_status_report',
    'py-text-insights'=>'text_statistics_analyzer',
    'py-gradebook'=>'weighted_class_grade_report',
    'py-csv-pivot'=>'pure_python_pivot_table',
    'py-text-adventure'=>'text_based_state_machine_game',
    'py-modular-toolkit'=>'multi_module_utility',
    'ml-score-regression'=>'student_final_grade_prediction',
    'ml-spam-detection'=>'spam_message_detection',
    'ml-product-quality'=>'product_quality_classification',
    'ml-product-clusters'=>'product_clustering',
    'ml-pca-housing'=>'pca_dimensionality_reduction',
    'ml-anomaly-machines'=>'sensor_anomaly_detection',
    'ml-unlabeled-structure'=>'unsupervised_data_discovery',
    'ml-semi-supervised'=>'semi_supervised_classification',
    'da-sales-report'=>'store_sales_analysis',
    'da-budget-review'=>'revenue_expense_analysis',
    'da-product-performance'=>'product_performance_analysis',
    'da-time-trends'=>'time_series_trend_analysis',
    'da-outlier-audit'=>'outlier_detection',
    'da-correlation-map'=>'variable_correlation_analysis',
    'da-joined-revenue'=>'multi_table_data_analysis',
    'da-transport-ops'=>'transportation_data_analysis',
    'da-public-health'=>'public_health_data_analysis',
    'da-demographics'=>'population_data_analysis',
    'da-finance-risk'=>'small_financial_data_analysis',
    'py-budget-ledger'=>'income_expense_tracker',
    'py-inventory-alerts'=>'inventory_expiry_alert',
    'py-library-oop'=>'library_late_fee',
    'py-expression-engine'=>'math_expression_evaluator',
    'py-local-index'=>'local_search_index',
    'py-budget-check'=>'monthly-budget-tracker',
    'py-expenses'=>'monthly-expence-summery',
    'py-contacts-dedupe'=>'contact_book_cleaner',
    'py-date-range'=>'date-range-day-counter',
    'ml-churn-classification'=>'customer_churn_prediction',
    'ml-loan-default'=>'loan_default_risk_prediction',
    'ml-health-classification'=>'health_risk_classification',
    'ml-salary-regression'=>'employee_salary_prediction',
    'ml-customer-segments'=>'customer_segmentation_kmeans',
    'ml-demand-forecast'=>'daily_energy_consumption_prediction',
    'ml-cluster-compare'=>'clustering_methods_comparison',
    'ml-ensemble'=>'ensemble_learning',
    'ml-feature-selection'=>'feature_selection',
    'ml-full-pipeline'=>'end_to_end_machine_learning_pipeline',
    'da-customer-behavior'=>'customer_behavior_analysis',
    'da-study-outcomes'=>'educational_data_analysis',
    'da-missing-data'=>'missing_data_cleaning',
    'da-duplicate-rows'=>'duplicate_data_management',
    'da-descriptive-stats'=>'descriptive_statistical_analysis',
    'da-business-kpis'=>'business_performance_analysis',
    'da-analysis-report'=>'analytical_report_creation',
    'da-end-to-end'=>'comprehensive_data_analysis',
    'py-log-parser'=>'report_level_counter',
    'ml-doc-clusters'=>'text_document_clustering',
    'ml-basket-rules'=>'market-basket-analysis',
];

echo "the catalogue is nine cards a page\n";
{
    ok($total===100,'the catalogue still holds '.$total.' projects');
    ok($pages===12,'that is '.$pages.' pages of nine');
    $seen=[]; $numbers=[];
    for ($page=1;$page<=$pages;$page++) {
        $rows=cards(catalogue_page($page));
        $expected=$page<$pages ? PROJECTS_PER_PAGE : $total-($pages-1)*PROJECTS_PER_PAGE;
        ok(count($rows)===$expected,"page {$page} renders exactly {$expected} card(s)");
        foreach ($rows as $row) { $seen[$row['index']]=($seen[$row['index']] ?? 0)+1; $numbers[]=$row['number']; }
    }
    ok(count($seen)===$total,'the twelve pages cover all '.$total.' projects');
    ok(array_sum($seen)===$total,'no project appears twice and none is skipped');
    ok(!array_filter($seen,static fn(int $hits): bool=>$hits>1),'no project link is repeated');
    ok(count(array_unique($numbers))===$total,'each card keeps its own catalogue number');
}

echo "\nthe pager states where you are\n";
{
    $first=catalogue_page(1);
    ok(current_page($first)==='۱','page one marks itself as the current page');
    ok(!str_contains($first,'project-pager__summary'),'the separate «صفحهٔ ۱ از ۱۲» line is gone');
    ok(str_contains($first,'<span class="project-pager__step is-disabled" aria-disabled="true"><span aria-hidden="true">→</span><span>صفحهٔ قبل</span></span>'),'page one disables the previous step instead of linking it');
    ok(str_contains($first,'href="/projects?page=2" rel="next"'),'page one links forward');
    ok(substr_count($first,'aria-current="page"')===1,'exactly one page number is current');
    ok(str_contains($first,'class="project-pager__num is-current" aria-current="page">۱</span>'),'the current number is page one');
    ok(str_contains($first,'<span class="project-pager__gap" aria-hidden="true">…</span>'),'the far numbers collapse into a gap');
    ok(str_contains($first,'href="/projects?page=12" aria-label="صفحهٔ ۱۲"'),'the last page stays reachable');

    $last=catalogue_page($pages);
    ok(current_page($last)==='۱۲','the last page marks itself as the current page');
    ok(str_contains($last,'<span class="project-pager__step is-disabled" aria-disabled="true"><span>صفحهٔ بعد</span><span aria-hidden="true">←</span></span>'),'the last page disables the next step');
    ok(str_contains($last,'href="/projects?page=11" rel="prev"'),'the last page links back');
    ok(str_contains($last,'href="/projects" aria-label="صفحهٔ ۱"'),'page one is linked without a query string');
    ok(!str_contains($last,'rel="next"'),'there is nothing after the last page');

    $middle=catalogue_page(6);
    ok(current_page($middle)==='۶','a middle page marks where it is');
    ok(str_contains($middle,'aria-label="صفحهٔ ۵"') && str_contains($middle,'aria-label="صفحهٔ ۷"'),'its neighbours are one click away');
    ok(str_contains($middle,'href="/projects" aria-label="صفحهٔ ۱"') && str_contains($middle,'aria-label="صفحهٔ ۱۲"'),'the first and last pages stay one click away');
}

echo "\nan out-of-range page is clamped, never a dead end\n";
{
    ok(catalogue_page(99)===catalogue_page($pages),'page 99 shows the last page');
    ok(catalogue_page(0)===catalogue_page(1),'page 0 shows page one');
    ok(catalogue_page(-3)===catalogue_page(1),'a negative page shows page one');
    ok(with_query(['page'=>'abc'],'page_projects')===catalogue_page(1),'a non-numeric page shows page one');
    ok(with_query(['page'=>['2']],'page_projects')===catalogue_page(1),'an array page shows page one');
    ok(substr_count(catalogue_page(99),'<article class="project-card">')===1,'the clamped page still renders its own cards');
}

echo "\nevery project keeps its own artwork\n";
{
    $all=[]; $withCover=0; $withoutCover=0;
    for ($page=1;$page<=$pages;$page++) foreach (cards(catalogue_page($page)) as $row) $all[$row['index']]=$row;
    ksort($all);
    ok(count($all)===$total,'every catalogue index rendered once');

    $moved=[];
    foreach ($original as $index=>$file) if (($all[$index]['cover'] ?? null)!==$file) $moved[]=$index.'→'.($all[$index]['cover'] ?? 'none');
    ok($moved===[],'the first 36 covers still point at their own files'.($moved?' ('.implode(', ',$moved).')':''));

    $wrong=[];
    foreach ($added as $key=>$slug) {
        $index=null;
        foreach (PROJECTS as $i=>$project) if ($project['key']===$key) { $index=$i; break; }
        if ($index===null) { $wrong[]=$key.' is not in the catalogue'; continue; }
        if (($all[$index]['cover'] ?? null)!==$slug.'.webp') $wrong[]=$key.'→'.($all[$index]['cover'] ?? 'none');
    }
    ok($wrong===[],'all '.count($added).' new covers are on the projects they name'.($wrong?' ('.implode(', ',$wrong).')':''));

    $files=[]; $missing=[];
    foreach ($all as $row) {
        if ($row['cover']===null) { $withoutCover++; continue; }
        $withCover++; $files[$row['cover']]=($files[$row['cover']] ?? 0)+1;
        if (!is_file(ROOT.'/public/assets/'.$row['cover'])) $missing[]=$row['cover'];
    }
    ok($missing===[],'every referenced image exists on disk'.($missing?' ('.implode(', ',$missing).')':''));
    ok($withCover===count($original)+count($added),'exactly '.$withCover.' projects show artwork');
    ok($withoutCover===$total-$withCover,'the other '.$withoutCover.' keep the generated visual');
    ok(!array_filter($files,static fn(int $uses): bool=>$uses>1),'no two projects share one image file');

    // A project without artwork is still a complete card: number, glyph, label.
    $bare=array_values(array_filter($all,static fn(array $row): bool=>$row['cover']===null));
    ok($bare!==[],'there is at least one card without artwork to check');
    $barePage=(int)floor($bare[0]['index']/PROJECTS_PER_PAGE)+1;
    $html=catalogue_page($barePage);
    ok(str_contains($html,'<span class="visual-glyph">'),'a card without artwork keeps its glyph');
    ok(str_contains($html,'<span class="visual-label">'),'and its topic label');
}

echo "\nthe page names itself and stays inside the catalogue\n";
{
    $html=catalogue_page(1);
    ok(substr_count($html,'<h1')===1,'the page has exactly one h1');
    ok(str_contains($html,'<h1>پروژه‌ها</h1>'),'the heading is «پروژه‌ها»');
    ok(!str_contains($html,'یادگیری با ساختن، نه فقط خواندن'),'the old slogan is no longer the heading');
    // The catalogue is its title and then the cards: no eyebrow label, no lead
    // sentence and no beginner shortcut above the first row.
    ok(!str_contains($html,'class="eyebrow"'),'no small label sits above the title');
    ok(!str_contains($html,'کاتالوگ پروژه‌ها</span>'),'the purple «کاتالوگ پروژه‌ها» label is gone');
    ok(!str_contains($html,'اولین بار است پایتون می‌نویسید؟'),'the beginner button is gone');
    ok(!str_contains($html,'پروژهٔ عملی پایتون، علم داده و هوش مصنوعی'),'the lead sentence is gone');
    $heroEnd=strpos($html,'</section>');
    ok(substr_count(substr($html,0,$heroEnd),'<p')===0,'the title block holds no paragraph of its own');
    ok(substr_count(substr($html,0,$heroEnd),'<a ')==0,'and no link either');
    $links=array_keys(cards($html));
    ok($links===range(0,PROJECTS_PER_PAGE-1),'page one is the first nine projects, in order');
    ok(!str_contains($html,'href="/project/99"'),'a later page\'s project is not shipped on page one');
}

echo "\none frame for every cover\n";
{
    $css=(string)file_get_contents(ROOT.'/public/assets/style.css');
    ok(preg_match('~\.project-visual\.has-project-image\{[^}]*aspect-ratio:16/9~',$css)===1,'covers share one 16:9 frame');
    ok(!str_contains($css,'project-nine'),'the old per-card ratio override is gone');
    ok(preg_match('~\.project-visual\.has-project-image img\{[^}]*object-fit:cover~',$css)===1,'covers are cropped, never stretched');
    ok(preg_match('~\.project-pager\{[^}]*justify-content:center~',$css)===1,'the pager is centred under the grid');
    ok(preg_match('~\.page-hero\.projects-hero\{[^}]*padding-block:clamp\(2rem,4vw,3rem\) 0~',$css)===1,'the title block keeps a short, stated padding');
    // The shared .page-hero rules come later in the file, so the project page's
    // own spacing only wins because it is scoped with both classes.
    $heroBase=strpos($css,'.page-hero{padding-block');
    $heroOwn=strpos($css,'.page-hero.projects-hero{');
    ok($heroBase!==false && $heroOwn!==false && $heroOwn<$heroBase,'the scoped rule is written to beat the later base rule');
    ok(preg_match('~\.projects-hero\+section\{[^}]*padding-block-start~',$css)===1,'the grid follows the title closely');
    ok(!str_contains($css,'project-pager__summary'),'no summary line rule survives in the stylesheet');
    ok(preg_match('~\.project-pager__num,\.project-pager__step\{[^}]*min-height:52px~',$css)===1,'the pager controls are larger than a plain link');
    ok(preg_match('~\.project-pager__num\.is-current\{[^}]*background:var\(--brand\)~',$css)===1,'the current page is marked by style, not only colour of text');
    ok(preg_match('~\.project-pager__step\.is-disabled\{[^}]*pointer-events:none~',$css)===1,'a disabled step is inert');
    // The cover rules shipped with v=51; the version may move on, never back.
    $views=(string)file_get_contents(ROOT.'/src/views.php');
    ok(preg_match('~style\.css\?v=(\d+)~',$views,$version)===1 && (int)$version[1]>=51,'the stylesheet version stays at or past the cover release');
}

printf("\n%d passed, %d failed\n",$pass,$fail);
exit($fail===0 ? 0 : 1);
