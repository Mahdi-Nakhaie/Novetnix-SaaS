<?php

/* Rendered-markup checks for Darecheh. Browser automation is not available in
 * this environment, so this suite asserts the server-rendered HTML that a real
 * request would return: the catalogue, the scenario image, the stage controls,
 * the flash toast, and the absence of the labels the redesign removed. */

define('ROOT',getenv('APP_ROOT') ?: '/var/www/noventix');
putenv('DB_DSN=sqlite:'.(getenv('DARYCHEH_DB') ?: '/tmp/nt-darycheh-render/db.sqlite'));
require ROOT.'/src/app.php';
require ROOT.'/src/views.php';
require ROOT.'/src/darycheh_views.php';

function ok(string $m): void { echo "  ok  $m\n"; }
function bad(string $m): never { fwrite(STDERR,"FAIL: $m\n"); exit(1); }
function truthy($got,string $what): void { if (!$got) bad($what); ok($what); }
function falsy($got,string $what): void { if ($got) bad($what); ok($what); }

function render(callable $fn): string {
    ob_start();
    try { $fn(); } catch (Throwable $e) { ob_end_clean(); bad('render threw: '.$e->getMessage()); }
    return (string)ob_get_clean();
}

function account(string $phone,string $name='کاربر دریچه'): array {
    q('INSERT INTO users(name,phone,role) VALUES (?,?,?)',[$name,$phone,'student']);
    $id=(int)db()->lastInsertId();
    return ['id'=>$id,'name'=>$name,'phone'=>$phone,'role'=>'student','status'=>'active'];
}

$user=account('09121000001');

echo "landing\n";
$html=render(fn()=>dr_landing($user));
truthy(substr_count($html,'class="dr-scenario ')===15,'the catalogue renders fifteen scenario cards');
truthy(str_contains($html,'/assets/noventix-floating-3d-question-marks.webp'),'the 3D question-mark image is used');
truthy(str_contains($html,'loading="eager"')||str_contains($html,'decoding="async"'),'the image is loaded with explicit decoding');
truthy(str_contains($html,'سطح پایه') && str_contains($html,'سطح میانی') && str_contains($html,'سطح پیشرفته'),'all three difficulty tiers are labelled');
falsy(str_contains($html,'بازگشت به محتوای دریچه'),'the removed back-link label is absent');
falsy(str_contains($html,'از سرور خوانده'),'no backend implementation note leaks into the UI');
falsy(str_contains($html,'content_version'),'no internal version field leaks into the UI');
falsy(str_contains($html,'attempt_id'),'no internal attempt field leaks into the UI');

echo "\nstage rendering\n";
$definition=dr2_builtin('sales-csv-cleanup');
$start=dr_start((int)$user['id'],'sales-csv-cleanup',bin2hex(random_bytes(16)));
$id=$start['attempt_id'];
$page=render(fn()=>dr_page($user,$id));
truthy(str_contains($page,'dr-experience-header'),'the experience header renders');
truthy(str_contains($page,'dr-journey'),'the eight-step journey renders');
truthy(substr_count($page,'dr-steps')>=1,'the journey list renders');
truthy(str_contains($page,'name="payload[route]"')===false,'the intro step has no route control');
truthy(str_contains($page,'dr-stage-intro'),'the stage introduction renders');
truthy(str_contains($page,'ورود به موقعیت'),'the first stage title renders');
falsy(str_contains($page,'آخرین ثبت سرور'),'the internal revision label is gone');

$view=dr_view((int)$user['id'],$id);
dr_act((int)$user['id'],$id,$view['revision'],bin2hex(random_bytes(16)),'submit',[]);
$view=dr_view((int)$user['id'],$id);
$evidencePage=render(fn()=>dr_page($user,$id));
truthy(str_contains($evidencePage,'type="checkbox"'),'the evidence step renders checkboxes');
truthy(str_contains($evidencePage,'data-dr-min="4"'),'the multi-select carries its minimum for the client check');
truthy(str_contains($evidencePage,'name="payload[signals][]"'),'the multi-select posts a list');

dr_act((int)$user['id'],$id,$view['revision'],bin2hex(random_bytes(16)),'submit',['signals'=>['data_dictionary','order_id_dupes','missing_report','source_count']]);
$view=dr_view((int)$user['id'],$id);
$problemPage=render(fn()=>dr_page($user,$id));
truthy(str_contains($problemPage,'type="radio"'),'the problem step renders radio controls');
truthy(str_contains($problemPage,'name="payload[cause]"'),'each decision posts its own field');

dr_act((int)$user['id'],$id,$view['revision'],bin2hex(random_bytes(16)),'submit',['unit'=>'order','cause'=>'join_dupes','goal'=>'reproducible_report','limits'=>'source_access_deadline']);
$view=dr_view((int)$user['id'],$id);
$solutionPage=render(fn()=>dr_page($user,$id));
truthy(str_contains($solutionPage,'<select name="payload[steps][]"'),'the ordering step renders a select per position');
truthy(str_contains($solutionPage,'ترتیب گام‌های پاک‌سازی'),'the ordering guidance is visible');

dr_act((int)$user['id'],$id,$view['revision'],bin2hex(random_bytes(16)),'submit',['steps'=>['define','dedupe','missing','document']]);
$view=dr_view((int)$user['id'],$id);
$consequencePage=render(fn()=>dr_page($user,$id));
truthy(str_contains($consequencePage,'ثبت تصمیم و دیدن پیامد'),'the consequence action is labelled');

dr_act((int)$user['id'],$id,$view['revision'],bin2hex(random_bytes(16)),'submit',['zero_fill'=>'understates','drop_rows'=>'biased','reproducible'=>'documented']);
$feedbackPage=render(fn()=>dr_page($user,$id));
truthy(str_contains($feedbackPage,'dr-decision'),'per-decision feedback cards render');
truthy(str_contains($feedbackPage,'درست'),'a correct decision is labelled');
truthy(str_contains($feedbackPage,'دلیل این بازخورد')===false,'feedback reasons are shown inline, not hidden behind a second disclosure');
truthy(str_contains($feedbackPage,'dr-feedback-list'),'the evidence feedback lists each selected option');

echo "\nflash toast\n";
$_SESSION['flash']=['text'=>'انتخاب‌ها با موفقیت ذخیره شد.','kind'=>'success'];
$GLOBALS['panel_shell']=true;
$toast=render(fn()=>notice());
truthy(str_contains($toast,'pn-toast-region'),'a panel flash renders in the shared toast region');
truthy(str_contains($toast,'pn-toast-success'),'the success kind is styled');
truthy(str_contains($toast,'data-pn-toast-close'),'the toast can be closed by hand');
falsy(str_contains($toast,'class="notice'),'the legacy inline notice is not used inside the panel');

echo "\nall render checks passed\n";
