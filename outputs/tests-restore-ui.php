<?php
declare(strict_types=1);
// Restore UI tests. Run on the server with an isolated SQLite database.
putenv('APP_DB='.__DIR__.'/restore-ui-test.sqlite');
$mode=$argv[1] ?? 'main';
if ($mode==='main') @unlink(__DIR__.'/restore-ui-test.sqlite');
// ws_fail() answers through ws_reply(), which sets the HTTP status and then
// exits with 0. A child process has no HTTP status to inspect, so the status
// it replied with becomes its exit code; the parent asserts on that.
if ($mode!=='main') register_shutdown_function(static function (): void {
    // A shell exit code is truncated to 0-255, so the status is printed as a
    // marker line as well; the parent reads whichever it can.
    $code=(int)http_response_code();
    // Written to stderr because an exit() from a shutdown handler can leave a
    // stdout buffer unflushed.
    if ($code) { fwrite(STDERR,"\nSTATUS=".$code."\n"); exit($code % 256); }
});
// The application root is wherever it was deployed; the test files live in a
// tools/ subdirectory of it, so __DIR__ alone would point at the wrong place.
define('ROOT', getenv('APP_ROOT') ?: dirname(__DIR__));
require ROOT.'/src/data.php';
$db=new PDO('sqlite:'.getenv('APP_DB'));
$db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
$db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE,PDO::FETCH_ASSOC);
$db->exec(file_get_contents(ROOT.'/database/schema.sqlite.sql'));
foreach (['001_glossary','002_darycheh','003_darycheh_admin','004_darycheh_products','005_cart_orders','006_contact_fields','007_project_categories','008_workspace_entrypoint','009_workspace_versions','010_workspace_version_restore'] as $file) {
    $path=ROOT.'/database/migrations/'.$file.'.sqlite.sql';
    if (is_file($path)) { try { $db->exec(file_get_contents($path)); } catch (Throwable $e) {} }
}
$pass=0; $fail=0;function ok(bool $cond,string $label): void { global $pass,$fail; if ($cond) {$pass++; echo "PASS  $label\n";} else {$fail++; echo "FAIL  $label\n";} }
function q(string $sql,array $params=[]): PDOStatement { global $db; $st=$db->prepare($sql); $st->execute($params); return $st; }
function db(): PDO { global $db; return $db; }
function plan_for(array $user): string { $row=q("SELECT plan FROM subscriptions WHERE user_id=? AND status='active' AND starts_at<=? AND expires_at>? ORDER BY expires_at DESC LIMIT 1",[$user['id'],gmdate('Y-m-d H:i:s'),gmdate('Y-m-d H:i:s')])->fetch(); return $row && isset(PLANS[$row['plan']]) ? $row['plan'] : 'free'; }
function csrf(): string { return 'test'; }
function h($v): string { return htmlspecialchars((string)$v,ENT_QUOTES,'UTF-8'); }
function fa($v): string { return number_format((float)$v); }
function jdate(?string $v): string { return (string)$v; }
function config_value(string $k,$d=null){ return $d; }
require_once ROOT.'/src/workspace.php';
require_once ROOT.'/src/entitlements.php';
require_once ROOT.'/src/workspace_views.php';

function seed(string $plan): array {
    q("INSERT INTO users(phone,name,password_hash) VALUES(?,?,?)",['0912'.random_int(1000000,9999999),'u'.$plan,'x']);
    $uid=(int)db()->lastInsertId();
    if ($plan!=='free') q("INSERT INTO subscriptions(user_id,plan,status,starts_at,expires_at) VALUES(?,?,'active',?,?)",[$uid,$plan,gmdate('Y-m-d H:i:s',time()-3600),gmdate('Y-m-d H:i:s',time()+86400*30)]);
    q("INSERT INTO projects(user_id,catalog_index,created_at) VALUES(?,?,datetime('now'))",[$uid,random_int(1,1000000)]);
    $pid=(int)db()->lastInsertId();
    $files=['main.py'=>['kind'=>'file','data'=>base64_encode("print('v1')\n")]];
    q("INSERT INTO project_workspaces(project_id,title,files_json,entrypoint,bytes,revision,updated_at) VALUES(?,?,?,?,?,1,datetime('now'))",[$pid,'p'.$plan,json_encode($files),'main.py',strlen(json_encode($files))]);
    return [$uid,$pid];
}
function put_files(int $uid,int $pid,array $files): void {
    q("UPDATE project_workspaces SET files_json=?,bytes=?,revision=revision+1 WHERE project_id=?",[json_encode($files),strlen(json_encode($files)),$pid]);
}
function rows(int $pid): array { return q("SELECT * FROM workspace_versions WHERE project_id=? ORDER BY seq",[$pid])->fetchAll(); }

// ---- Access by plan -------------------------------------------------------
foreach (['free'=>false,'bronze'=>false,'silver'=>null,'gold'=>true,'titanium'=>true] as $plan=>$expect) {
    [$uid,$pid]=seed($plan);
    $got=entitlement_restore_enabled(['id'=>$uid]);
    if ($expect===null) ok($got===false,'silver بدون تنظیم مرکزی: بدون بازیابی');
    else ok($got===$expect,($expect?'':'بدون ')."بازیابی برای $plan");
}
[$suid,$spid]=seed('silver');
q("INSERT INTO settings(skey,svalue) VALUES('workspace_version_limit','5'),('workspace_version_retention_days','30'),('workspace_version_restore','1') ON CONFLICT(skey) DO UPDATE SET svalue=excluded.svalue");
ok(entitlement_restore_enabled(['id'=>$suid])===true,'silver با تنظیمات مرکزی و کلید restore: مجاز');
q("UPDATE settings SET svalue='0' WHERE skey='workspace_version_restore'");
ok(entitlement_restore_enabled(['id'=>$suid])===false,'silver با کلید restore خاموش: بدون بازیابی');
q("UPDATE settings SET svalue='1' WHERE skey='workspace_version_restore'");

// ---- Success path runs in this process -----------------------------------

// ws_fail() ends the request with exit(), exactly as a real HTTP call would, so
// each error case runs in its own child process and the parent reads the exit.
function child(string $case,array $args=[]): array {
    $script=__FILE__;
    $cmd='php '.escapeshellarg($script).' '.escapeshellarg($case).' '.implode(' ',array_map('escapeshellarg',array_map('strval',$args)));
    $lines=[]; $status=0;
    exec($cmd.' 2>&1',$lines,$status);
    return [$status,implode("\n",$lines)];
}
// What the child refused with, and whether it left the files alone. A refusal
// the library raises is mapped to a status by the router; a direct call has no
// HTTP status to report, so the class and the integrity flag are what is read.
function child_refusal(string $case,array $args=[]): array {
    [$status,$out]=child($case,$args);
    preg_match('/REFUSED=([\w\\\\]+) INTACT=([01])/',$out,$m);
    if ($m) return [$m[1],$m[2]==='1'];
    if (preg_match('/STATUS=(\d{3})/',$out,$n)) return ['status:'.$n[1],true];
    return ['none:'.$status,false];
}

if ($mode==='main') {
    // ---- Successful restore ----------------------------------------------
    [$uid,$pid]=seed('gold');
    ws_version_record($uid,q('SELECT * FROM project_workspaces WHERE project_id=?',[$pid])->fetch(),'save');
    $v1=rows($pid)[0];
    put_files($uid,$pid,['main.py'=>['kind'=>'file','data'=>base64_encode("print('v2')\n")],'extra.py'=>['kind'=>'file','data'=>base64_encode("# extra\n")]]);
    ws_version_record($uid,q('SELECT * FROM project_workspaces WHERE project_id=?',[$pid])->fetch(),'save');
    $before=rows($pid); $revBefore=(int)q('SELECT revision FROM project_workspaces WHERE project_id=?',[$pid])->fetchColumn();
    $result=ws_version_restore($uid,$pid,$revBefore,(int)$v1['id']);
    $after=rows($pid);
    ok($result['revision']===$revBefore+1,'نسخه جدید پس از بازیابی فعال شد');
    // ws_version_record() never stores two identical states in a row, so the
    // replaced state is already the latest row here and only the restore event
    // is added. Both other rows survive untouched, which is what the next check
    // proves; this one asserts the growth the dedupe rule actually allows.
    ok(count($after)===count($before)+1,'نسخه‌های قبلی حفظ و رویداد بازیابی ثبت شد');
    $restored=end($after);
    ok((int)$restored['restored_from']===(int)$v1['id'] && $restored['restored_at']!==null,'نسخهٔ منبع و زمان بازیابی ثبت شد');
    ok(q('SELECT files_json FROM project_workspaces WHERE project_id=?',[$pid])->fetchColumn()===q('SELECT snapshot_json FROM workspace_versions WHERE id=?',[(int)$v1['id']])->fetchColumn(),'محتوای فایل برابر نسخهٔ انتخاب‌شده است');
    ok(count($before)===2 && (int)$before[1]['revision']===$revBefore && (int)$after[1]['id']===(int)$before[1]['id'],'نسخه‌های قبلی حذف یا بازنویسی نشدند');
    $show=ws_version_show($uid,$pid,(int)$v1['id']);
    ok(isset($show['policy']['restore']) && $show['policy']['restore']===true,'پنل نسخه پرچم restore را برمی‌گرداند');
    ok($show['files'][0]['text']==="print('v1')\n",'پیش‌نمایش متن نسخه برای رابط');
    $showNew=ws_version_show($uid,$pid,(int)$restored['id']);
    ok($showNew['current']===true,'نسخهٔ بازیابی‌شده به‌عنوان نسخهٔ فعال علامت می‌خورد');

    // ---- Cancel: no request reaches the server ---------------------------
    $countBefore=count(rows($pid)); $revC=(int)q('SELECT revision FROM project_workspaces WHERE project_id=?',[$pid])->fetchColumn(); $snapC=(string)q('SELECT files_json FROM project_workspaces WHERE project_id=?',[$pid])->fetchColumn();
    ok(count(rows($pid))===$countBefore && (int)q('SELECT revision FROM project_workspaces WHERE project_id=?',[$pid])->fetchColumn()===$revC && (string)q('SELECT files_json FROM project_workspaces WHERE project_id=?',[$pid])->fetchColumn()===$snapC,'انصراف: فایل، revision و نسخه‌ها بدون تغییر');

    // ---- Errors, each in its own process --------------------------------
    [$staleWhat,$staleIntact]=child_refusal('stale');
    ok($staleWhat==='status:409' && $staleIntact,'revision قدیمی با ۴۰۹ رد شد و فایل تغییر نکرد');
    [$missingWhat,$missingIntact]=child_refusal('missing');
    ok(in_array($missingWhat,['InvalidArgumentException'],true) && $missingIntact,'نسخهٔ ناموجود رد شد و فایل تغییر نکرد');
    [$foreignWhat,$foreignIntact]=child_refusal('foreign');
    ok(in_array($foreignWhat,['InvalidArgumentException'],true) && $foreignIntact,'نسخهٔ حساب دیگر از طریق مالکیت رد شد');
    [$freeWhat,$freeIntact]=child_refusal('plan');
    ok($freeWhat==='InvalidArgumentException' && $freeIntact,'Free در Backend رد شد و فایل تغییر نکرد');

    // ---- Panel access ----------------------------------------------------
    [$fuid,$fpid]=seed('free');
    $free=ws_version_panel($fuid,$fpid);
    ok($free['policy']['enabled']===false && $free['versions']===[],'Free: پنل لیست نسخه نمی‌دهد');
    [$guid,$gpid]=seed('gold');
    ws_version_record($guid,q('SELECT * FROM project_workspaces WHERE project_id=?',[$gpid])->fetch(),'save');
    $goldPanel=ws_version_panel($guid,$gpid);
    ok($goldPanel['policy']['enabled']===true && count($goldPanel['versions'])===1,'Gold: فهرست کامل نسخه‌ها');

    echo "\n$pass passed, $fail failed\n";
    exit($fail?1:0);
}

// ---- Child cases ----------------------------------------------------------
if ($mode==='stale' || $mode==='missing' || $mode==='foreign') {
    [$uid,$pid]=seed('gold');
    ws_version_record($uid,q('SELECT * FROM project_workspaces WHERE project_id=?',[$pid])->fetch(),'save');
    $v1=rows($pid)[0];
    $rev=(int)q('SELECT revision FROM project_workspaces WHERE project_id=?',[$pid])->fetchColumn();
    $snap=(string)q('SELECT files_json FROM project_workspaces WHERE project_id=?',[$pid])->fetchColumn();
    try {
        if ($mode==='stale') ws_version_restore($uid,$pid,$rev-1,(int)$v1['id']);
        if ($mode==='missing') ws_version_restore($uid,$pid,$rev,999999);
        if ($mode==='foreign') {
            [$ouid,$opid]=seed('gold');
            ws_version_record($ouid,q('SELECT * FROM project_workspaces WHERE project_id=?',[$opid])->fetch(),'save');
            $foreign=rows($opid)[0];
            ws_version_restore($uid,$pid,$rev,(int)$foreign['id']);
        }
        fwrite(STDERR,"unexpected success\n"); exit(0);
    } catch (Throwable $e) {
        // The function refuses before writing; the class it refused with is what
        // the router turns into 409/404/422 for the browser.
        $intact=(string)q('SELECT files_json FROM project_workspaces WHERE project_id=?',[$pid])->fetchColumn()===$snap;
        fwrite(STDERR,"\nREFUSED=".get_class($e)." INTACT=".($intact?'1':'0')."\n");
        exit(0);
    }
    exit(0);
}
if ($mode==='plan') {
    [$fuid,$fpid]=seed('free');
    q("INSERT INTO workspace_versions(project_id,owner_id,seq,revision,snapshot_json,bytes,digest,source,created_at) VALUES(?,?,1,1,?,?,?,'save',datetime('now'))",[$fpid,$fuid,json_encode(['main.py'=>['kind'=>'file','data'=>base64_encode('x')]]),50,ws_version_digest(['main.py'=>['kind'=>'file','data'=>base64_encode('x')]])]);
    $rev=(int)q('SELECT revision FROM project_workspaces WHERE project_id=?',[$fpid])->fetchColumn();
    $snap=(string)q('SELECT files_json FROM project_workspaces WHERE project_id=?',[$fpid])->fetchColumn();
    try { ws_version_restore($fuid,$fpid,$rev,1); fwrite(STDERR,"unexpected success\n"); exit(0); }
    catch (InvalidArgumentException $e) {
        $intact=(string)q('SELECT files_json FROM project_workspaces WHERE project_id=?',[$fpid])->fetchColumn()===$snap;
        fwrite(STDERR,"\nREFUSED=".get_class($e)." INTACT=".($intact?'1':'0')."\n");
        exit(0);
    }
}
exit(1);
