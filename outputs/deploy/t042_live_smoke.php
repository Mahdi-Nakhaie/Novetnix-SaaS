<?php
declare(strict_types=1);

/* Live check of the T04.2 workspace redesign over the real web server.
 *
 * This is the strongest verification available here: no browser is used, so
 * nothing below claims a pixel was seen. What it does prove, against the
 * deployed site:
 *   · the served HTML carries the new structure (full-width filter row, the
 *     shared section head, one searchable string per challenge card, the
 *     plan-limit dialog with no baked-in figure);
 *   · the served CSS and JS are the redesigned ones and parse as such;
 *   · the server's own quota refusal is the payload the dialog is filled from.
 *
 * The throwaway account is deleted at the end.
 */

const BASE='https://noventix.ir';
$jar=tempnam(sys_get_temp_dir(),'t042jar');
$fail=0;
function ok(bool $condition,string $label,string $detail=''): void {
    global $fail;
    if ($condition) { echo "  ok  $label\n"; }
    else { $fail++; echo "  FAIL $label".($detail!==''?' — '.$detail:'')."\n"; }
}
function http(string $method,string $path,array $post=[]): array {
    global $jar;
    $ch=curl_init(BASE.$path);
    curl_setopt_array($ch,[
        CURLOPT_RETURNTRANSFER=>true, CURLOPT_HEADER=>true, CURLOPT_FOLLOWLOCATION=>false,
        CURLOPT_RESOLVE=>['noventix.ir:443:127.0.0.1'], CURLOPT_SSL_VERIFYPEER=>false, CURLOPT_SSL_VERIFYHOST=>0,
        CURLOPT_COOKIEJAR=>$jar, CURLOPT_COOKIEFILE=>$jar, CURLOPT_TIMEOUT=>25,
    ]);
    if ($method==='POST') { curl_setopt($ch,CURLOPT_POST,true); curl_setopt($ch,CURLOPT_POSTFIELDS,http_build_query($post)); }
    $raw=(string)curl_exec($ch); $status=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE); curl_close($ch);
    $split=strpos($raw,"\r\n\r\n");
    $head=$split===false?'':substr($raw,0,$split);
    $body=$split===false?$raw:substr($raw,$split+4);
    preg_match('/^Location:\s*(.+)$/mi',$head,$location);
    return ['status'=>$status,'body'=>$body,'location'=>isset($location[1])?trim($location[1]):''];
}
function csrf_of(string $html): string {
    preg_match('/name="csrf" value="([a-f0-9]{16,})"/',$html,$m);
    return $m[1] ?? '';
}

$phone='0999'.str_pad((string)random_int(0,9999999),7,'0',STR_PAD_LEFT);
$password='Redesign123';

echo "live — the pages the browser receives\n";
$register=http('GET','/register');
http('POST','/auth/request',['csrf'=>csrf_of($register['body']),'first_name'=>'آزمون','last_name'=>'طراحی','phone'=>$phone,'password'=>$password,'password_confirmation'=>$password]);
$projects=http('GET','/dashboard/projects');
ok($projects['status']===200,'the projects page answers 200 for a new account');
$challenges=http('GET','/dashboard/challenges');
ok($challenges['status']===200,'the challenges page answers 200');

echo "live — redesigned assets are the ones served\n";
$css=http('GET','/assets/panel.css?v=27');
ok($css['status']===200 && str_contains($css['body'],'.pn-limit__fill'),'the stylesheet carries the plan-limit dialog');
ok(str_contains($css['body'],'.pn-challenge-filters') && str_contains($css['body'],'.pn-filter-reset'),'the filter toolbar and its reset control are styled');
ok(str_contains($css['body'],'.pn-empty') && str_contains($css['body'],'pn-section-note'),'the shared empty state and section note are styled');
ok(str_contains($css['body'],'.pn-command__search') && str_contains($css['body'],'.pn-canvas-head'),'the new command bar and section head are in the served stylesheet');
ok(str_contains($css['body'],'.pn-project::after') && str_contains($css['body'],'.pn-filter-sheet'),'the card spine and the filter sheet are styled');
ok(substr_count($css['body'],'prefers-reduced-motion')>=3,'the motion rules respect a reduced-motion preference');
$js=http('GET','/assets/workspace.js?v=27');
ok($js['status']===200 && str_contains($js['body'],'showLimit'),'the workspace script carries the quota dialog handler');
ok(str_contains($js['body'],'(card.dataset.search')&&!str_contains($js['body'],"termNum(shown)"),'the challenge filter searches card text and no longer calls an out-of-scope helper');
ok(str_contains($js['body'],'mountSheet') && str_contains($js['body'],'[data-sheet-apply]'),'the served script mounts the filter sheet');
ok(str_contains($js['body'],'if (typeof sheet.close === \'function\') sheet.close();'),'the sheet closes the real dialog instead of only clearing its class');
$lib=http('GET','/assets/library.js?v=5');
ok($lib['status']===200 && str_contains($lib['body'],'pn:project-limit'),'the library script reports the same refusal to the dialog');

echo "live — projects page structure\n";
$p=$projects['body'];
ok(str_contains($p,'name="csrf"'),'the page still exposes its CSRF token');
ok(str_contains($p,'data-limit-dialog') && str_contains($p,'data-limit-fill') && str_contains($p,'data-limit-close'),'the page ships the plan-limit dialog with an indicator and a close control');
ok(str_contains($p,'data-limit-count>—<'),'the dialog carries no quota figure until the server refuses');
ok(str_contains($p,'panel.css?v=27'),'the page pins the redesigned stylesheet');
ok(str_contains($p,'workspace.js?v=27'),'the page pins the redesigned workspace script');
ok(str_contains($p,'library.js?v=5'),'the page pins the updated library script');
ok(str_contains($p,'pn-projects__head') && str_contains($p,'data-library-count'),'the library keeps its shared section head');
ok(str_contains($p,'class="pn-command"') && str_contains($p,'data-project-search'),'the workbench list now renders the search command bar');
ok(str_contains($p,'data-project-filter="state"') && str_contains($p,'data-project-sort'),'the workbench list offers a state filter and a sort');
ok(str_contains($p,'pn-projects__empty'),'an account with no workbench gets the onboarding state instead of an empty grid');
ok(str_contains($p,'data-open-sheet="project-sheet"') && str_contains($p,'data-filter-sheet') && str_contains($p,'id="project-sheet"'),'the phone filter sheet and its trigger are rendered');

echo "live — challenges page structure\n";
$c=$challenges['body'];
ok(substr_count($c,'data-challenge ')>0,'the challenges page renders its cards');
$cards=substr_count($c,'data-challenge ');
ok(substr_count($c,'data-search=')>=$cards && $cards>0,"every challenge card carries a searchable string ($cards cards)");
ok(str_contains($c,'data-challenge-reset'),'the filter row offers a reset control');
ok(str_contains($c,'</div><div class="pn-challenge-filters"'),'the filter row is a sibling of the intro, so it takes the full width');
ok(str_contains($c,'data-limit-dialog') && str_contains($c,'data-limit-count>—<'),'the challenges page ships the same dialog, empty of figures');
ok(str_contains($c,'class="pn-canvas-head"') && str_contains($c,'data-challenge-count'),'the list head is the shared head and reports the catalogue size');
ok(substr_count($c,'data-challenge-filter=')===3,'the three filters are intact');
ok(str_contains($c,'data-challenge-sort'),'the catalogue now offers a sort control');
ok(str_contains($c,'data-open-sheet="challenge-sheet"') && str_contains($c,'id="challenge-sheet"'),'the catalogue renders the phone filter sheet and its trigger');
ok(str_contains($c,'class="pn-canvas-head"') && !str_contains($c,'pn-challenges__head'),'the old challenge head is gone and the shared head renders instead');
ok(!str_contains($c,'pn-challenges__note') && !str_contains($c,'pn-challenges__empty'),'no old challenge wrapper markup survives in the served page');

echo "live — the quota refusal is the dialog's only source of figures\n";
$body=$projects['body'];
$ids=[];
for ($i=1;$i<=3;$i++) {
    $ids[]=(int)(json_decode(http('POST','/workspace/create',['csrf'=>csrf_of($body),'title'=>'پروژهٔ آزاد '.$i])['body'],true)['id'] ?? 0);
}
ok(count(array_filter($ids))===3,'a Free account can hold its three projects');
$refused=http('POST','/workspace/create',['csrf'=>csrf_of($body),'title'=>'پروژهٔ چهارم']);
$refusal=json_decode($refused['body'],true) ?: [];
ok($refused['status']===403 && ($refusal['code'] ?? '')==='project_limit','the fourth project is refused with the project_limit code');
ok(($refusal['limit'] ?? 0)===3 && ($refusal['active'] ?? 0)===3,'the refusal reports the real capacity (3 of 3)');
ok(($refusal['upgrade'] ?? '')!=='' ,'the refusal names the plan the dialog should offer');
ok(is_string($refusal['error'] ?? null) && $refusal['error']!=='','the refusal carries a readable message');
$full=http('GET','/dashboard/projects');
ok(str_contains($full['body'],'data-limit-count>—<'),'a full account still ships the dialog without a baked figure');
ok(str_contains($full['body'],'data-project-count>۳ میزکار<'),'the section head reports the three workbenches the server holds',substr($full['body'],strpos($full['body'],'data-project-count')?:0,40));
ok(substr_count($full['body'],'data-project data-state=')===3,'the grid renders one card per live workbench');
ok(str_contains($full['body'],'data-project-empty hidden'),'the filter empty state ships hidden beside the grid');
ok(str_contains($full['body'],'data-project-search') && str_contains($full['body'],'data-project-sort'),'the populated page keeps the search and sort controls');

echo "live — cleanup\n";
define('ROOT','/var/www/noventix');
putenv('DB_DSN=sqlite:/var/www/noventix/storage/noventix.sqlite');
require ROOT.'/src/app.php';
$account=q('SELECT id FROM users WHERE phone=?',[$phone])->fetchColumn();
$removed=$account ? delete_account((int)$account) : false;
ok($removed!==false && (int)q('SELECT COUNT(*) FROM users WHERE phone=?',[$phone])->fetchColumn()===0,'the throwaway account and its rows are removed');

@unlink($jar);
echo $fail===0 ? "\nLIVE REDESIGN CHECKS PASSED\n" : "\nLIVE REDESIGN CHECKS FAILED ($fail)\n";
exit($fail===0?0:1);
