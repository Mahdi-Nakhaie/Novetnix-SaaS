<?php
declare(strict_types=1);

/* Dumps the live bytes of the two workspace pages so the rendered markup can be
 * compared with what the stylesheet actually targets. A throwaway account is
 * created and removed; nothing else is touched. */

const BASE='https://noventix.ir';
$jar=tempnam(sys_get_temp_dir(),'t042dumpjar');

function http(string $method,string $path,array $post=[]): string {
    global $jar;
    $ch=curl_init(BASE.$path);
    curl_setopt_array($ch,[
        CURLOPT_RETURNTRANSFER=>true, CURLOPT_HEADER=>true,
        CURLOPT_RESOLVE=>['noventix.ir:443:127.0.0.1'],
        CURLOPT_SSL_VERIFYPEER=>false, CURLOPT_SSL_VERIFYHOST=>0,
        CURLOPT_COOKIEJAR=>$jar, CURLOPT_COOKIEFILE=>$jar, CURLOPT_TIMEOUT=>25,
    ]);
    if ($method==='POST') { curl_setopt($ch,CURLOPT_POST,true); curl_setopt($ch,CURLOPT_POSTFIELDS,http_build_query($post)); }
    $raw=(string)curl_exec($ch); curl_close($ch);
    $split=strpos($raw,"\r\n\r\n");
    return $split===false?$raw:substr($raw,$split+4);
}

$phone='0999'.str_pad((string)random_int(0,9999999),7,'0',STR_PAD_LEFT);
$register=http('GET','/register');
preg_match('/name="csrf" value="([a-f0-9]{16,})"/',$register,$m);
http('POST','/auth/request',[
    'csrf'=>$m[1] ?? '', 'first_name'=>'آزمون', 'last_name'=>'کاربر',
    'phone'=>$phone, 'password'=>'Redesign123', 'password_confirmation'=>'Redesign123',
]);
$out=getenv('DUMP_DIR') ?: '/tmp';
// The empty account would only dump the onboarding state, so the pages are
// captured in the shape a real reader sees: three live workbenches.
$page=http('GET','/dashboard/projects');
preg_match('/name="csrf" value="([a-f0-9]{16,})"/',$page,$c);
for ($i=1;$i<=3;$i++) http('POST','/workspace/create',['csrf'=>$c[1] ?? '','title'=>'پروژهٔ نمونهٔ '.$i]);
file_put_contents($out.'/live-projects.html',http('GET','/dashboard/projects'));
file_put_contents($out.'/live-challenges.html',http('GET','/dashboard/challenges'));

define('ROOT','/var/www/noventix');
putenv('DB_DSN=sqlite:/var/www/noventix/storage/noventix.sqlite');
require ROOT.'/src/app.php';
$id=q('SELECT id FROM users WHERE phone=?',[$phone])->fetchColumn();
if ($id) { delete_account((int)$id); }
echo "dumped to $out\n";
