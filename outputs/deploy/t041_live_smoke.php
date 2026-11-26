<?php
declare(strict_types=1);

/* Live check of the T04.1 lifecycle over the real web server: a browser-free
 * HTTP session against noventix.ir for a throwaway account. It registers,
 * creates projects, renames, archives, hits the plan ceiling on restore, and
 * erases one project — asserting status codes, redirects and the flashed
 * messages the page actually renders. The account is removed at the end.
 */

const BASE='https://noventix.ir';
$jar=tempnam(sys_get_temp_dir(),'t041jar');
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
// The card carries the revision it was rendered with; the transition sends
// that same number back, exactly as the browser form does.
function revision_for(string $html,int $projectId,string $action): int {
    preg_match('/action="\/workspace\/'.$action.'" method="post">.*?name="id" value="'.$projectId.'".*?name="revision" value="(\d+)"/s',$html,$m);
    return (int)($m[1] ?? 0);
}

$phone='0999'.str_pad((string)random_int(0,9999999),7,'0',STR_PAD_LEFT);
$password='Lifecycle123';

echo "live — registration and first render\n";
$page=http('GET','/register');
ok($page['status']===200 && csrf_of($page['body'])!=='','the registration page answers with a form token');
http('POST','/auth/request',['csrf'=>csrf_of($page['body']),'first_name'=>'آزمون','last_name'=>'چرخه','phone'=>$phone,'password'=>$password,'password_confirmation'=>$password]);
$projects=http('GET','/dashboard/projects');
ok($projects['status']===200 && str_contains($projects['body'],'پروژه‌های من'),'the throwaway account reaches the projects page');

echo "live — create, rename, archive, restore, erase\n";
$created=http('POST','/workspace/create',['csrf'=>csrf_of($projects['body']),'title'=>'پروژهٔ زنده']);
$id=(int)(json_decode($created['body'],true)['id'] ?? 0);
ok($created['status']===201 && $id>0,'creating a project answers 201 with its identifier');
$page=http('GET','/dashboard/projects');
ok(str_contains($page['body'],'action="/workspace/rename"'),'the active card offers the rename form');
$rev=revision_for($page['body'],$id,'rename');
$renamed=http('POST','/workspace/rename',['csrf'=>csrf_of($page['body']),'id'=>$id,'revision'=>$rev,'title'=>'  نامِ   زنده  ']);
ok($renamed['status']===303 && str_ends_with($renamed['location'],'/dashboard/projects'),'a rename redirects back to the project list');
$page=http('GET','/dashboard/projects');
ok(str_contains($page['body'],'نام پروژه ذخیره شد') && str_contains($page['body'],'نامِ زنده'),'the page confirms the rename and shows the new name');
$rev=revision_for($page['body'],$id,'rename');
$archived=http('POST','/workspace/delete',['csrf'=>csrf_of($page['body']),'id'=>$id,'revision'=>$rev]);
ok($archived['status']===200 && (json_decode($archived['body'],true)['saved'] ?? false)===true,'archiving answers with the saved contract');
$page=http('GET','/dashboard/projects');
ok(str_contains($page['body'],'action="/workspace/purge"') && str_contains($page['body'],'حذف دائمی'),'the recycle bin offers the permanent delete');
$rev=revision_for($page['body'],$id,'purge');
$restored=http('POST','/workspace/restore',['csrf'=>csrf_of($page['body']),'id'=>$id,'revision'=>$rev]);
ok($restored['status']===200 && (json_decode($restored['body'],true)['saved'] ?? false)===true,'a recycled project can be restored');
$page=http('GET','/dashboard/projects');
$rev=revision_for($page['body'],$id,'rename');
http('POST','/workspace/delete',['csrf'=>csrf_of($page['body']),'id'=>$id,'revision'=>$rev]);
$page=http('GET','/dashboard/projects');
$rev=revision_for($page['body'],$id,'purge');
$purged=http('POST','/workspace/purge',['csrf'=>csrf_of($page['body']),'id'=>$id,'revision'=>$rev,'confirm'=>'delete']);
ok($purged['status']===303,'erasing a recycled project redirects back to the list');
$page=http('GET','/dashboard/projects');
ok(str_contains($page['body'],'پروژه برای همیشه حذف شد') && !str_contains($page['body'],'نامِ زنده'),'the page confirms the erasure and the project is gone');

echo "live — the plan ceiling applies to restoring, not only to creating\n";
$ids=[]; $names=[];
for ($i=1;$i<=3;$i++) {
    $names[]='پروژه '.$i;
    $ids[]=(int)(json_decode(http('POST','/workspace/create',['csrf'=>csrf_of($page['body']),'title'=>$names[$i-1]])['body'],true)['id'] ?? 0);
}
$page=http('GET','/dashboard/projects');
http('POST','/workspace/delete',['csrf'=>csrf_of($page['body']),'id'=>$ids[2],'revision'=>revision_for($page['body'],$ids[2],'rename')]);
$page=http('GET','/dashboard/projects');
$fourth=(int)(json_decode(http('POST','/workspace/create',['csrf'=>csrf_of($page['body']),'title'=>'پروژه ۴'])['body'],true)['id'] ?? 0);
$page=http('GET','/dashboard/projects');
$limit=http('POST','/workspace/restore',['csrf'=>csrf_of($page['body']),'id'=>$ids[2],'revision'=>revision_for($page['body'],$ids[2],'purge')]);
$limitBody=json_decode($limit['body'],true);
ok($fourth>0 && $limit['status']===403 && ($limitBody['code'] ?? '')==='project_limit','restoring into a full Free plan is refused with the limit code');
ok(($limitBody['limit'] ?? 0)===3 && ($limitBody['active'] ?? 0)===3 && ($limitBody['upgrade'] ?? '')==='پرو','the refusal carries the limit, the count and the upgrade offer');
$page=http('GET','/dashboard/projects');
ok(str_contains($page['body'],'سطل بازیافت') && str_contains($page['body'],$names[2]),'the refused project stays in the recycle bin');

echo "live — cleanup\n";
define('ROOT','/var/www/noventix');
putenv('DB_DSN=sqlite:/var/www/noventix/storage/noventix.sqlite');
require ROOT.'/src/app.php';
$account=q('SELECT id FROM users WHERE phone=?',[$phone])->fetchColumn();
$removed=$account ? delete_account((int)$account) : false;
ok($removed!==false && (int)q('SELECT COUNT(*) FROM users WHERE phone=?',[$phone])->fetchColumn()===0,'the throwaway account and its rows are removed');

@unlink($jar);
echo $fail===0 ? "\nLIVE LIFECYCLE CHECKS PASSED\n" : "\nLIVE LIFECYCLE CHECKS FAILED ($fail)\n";
exit($fail===0?0:1);
