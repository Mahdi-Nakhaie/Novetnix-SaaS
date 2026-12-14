<?php
declare(strict_types=1);

// Loaded on its own by several tests, so the logger is loaded here too: a
// failed dataset erase must not become a fatal "undefined function".
require_once __DIR__.'/logger.php';

const WS_FILE_COUNT = 100;
// Fixed ceiling for ingested dataset files, which are capped independently of
// the account's plan because the Hub importer validates them before any owner
// is known. Normal project files use the plan quota via ws_limits().
const WS_FILE_BYTES = 1048576;
// The largest wall clock any plan may buy. The runner enforces the same number
// as its own infrastructure ceiling (MAX_SECONDS in server.py), so a plan value
// above it is clamped here instead of being advertised and then cut short.
const WS_EXEC_MAX_SECONDS = 60;

require_once __DIR__.'/datasets.php';
require_once __DIR__.'/entitlements.php';
require_once __DIR__.'/workspace_versions.php';
require_once __DIR__.'/workspace_diff.php';
require_once __DIR__.'/workspace_terminal.php';
require_once __DIR__.'/workspace_usage.php';
require_once __DIR__.'/workspace_plan.php';
require_once __DIR__.'/notebook.php';

// Storage ceilings follow the account's plan (quotas in src/data.php) so the
// limits advertised on the pricing page are the ones enforced here. They are
// computed per request because two accounts on the same page may differ.
// Raised when a save would make the plan hold more active projects than it
// allows. It carries the figures the panel needs to explain the upgrade, so
// the refusal is a structured response rather than a bare message.
final class WsProjectLimit extends InvalidArgumentException {
    public function __construct(public readonly int $limit, public readonly int $active) {
        parent::__construct('سقف پروژه‌های فعال پلن شما ('.$limit.' پروژه) تکمیل است؛ یک پروژه را آرشیو یا حذف کنید یا پلن را ارتقا دهید.');
    }
}
function ws_limits(?array $user): array {
    // A request that has not resolved an account yet still needs a safe floor;
    // callers that know the owner pass it explicitly.
    $plan=entitlement_effective_plan($user);
    return [
        'file'=>max(1,entitlement_quota($plan,'file_mb'))*1048576,
        'project'=>max(1,entitlement_quota($plan,'project_mb'))*1048576,
        'storage'=>max(1,entitlement_quota($plan,'storage_mb'))*1048576,
        'projects'=>max(1,entitlement_quota($plan,'projects')),
        'run_history'=>max(1,entitlement_quota($plan,'run_history')),
        'run_history_bytes'=>max(1,entitlement_quota($plan,'run_history_mb'))*1048576,
    ];
}

function ws_reply(int $status,array $body): never {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($body,JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}
// `code` is a stable, machine-readable reason the panel can branch on without
// parsing Persian text: it distinguishes "try again later" from "this request
// will never succeed". It never carries infrastructure detail.
function ws_fail(string $message,int $status=422,?string $code=null): never { ws_reply($status,$code!==null?['error'=>$message,'code'=>$code]:['error'=>$message]); }
// A conflict carries the revision the server actually holds, so the panel can
// say which version won instead of only that an older write was refused.
function ws_conflict(string $message,int $projectId): never {
    $current=(int)q('SELECT revision FROM project_workspaces WHERE project_id=?',[$projectId])->fetchColumn();
    ws_reply(409,['error'=>$message,'conflict'=>true,'revision'=>$current]);
}
function ws_path(string $path): bool {
    if (strlen($path)>160 || !preg_match('~^[A-Za-z0-9_][A-Za-z0-9_. /-]*$~D',$path) || str_contains($path,'//')) return false;
    foreach (explode('/',$path) as $part) if ($part==='' || $part==='.' || $part==='..' || $part[0]==='.' || trim($part)!==$part) return false;
    return true;
}
function ws_manifest(mixed $files,?int $fileLimit=null,?int $projectLimit=null): array {
    $limits=ws_limits(null);
    $fileLimit ??= $limits['file']; $projectLimit ??= $limits['project'];
    if (!is_array($files) || count($files)>WS_FILE_COUNT) throw new InvalidArgumentException('حداکثر ۱۰۰ فایل یا پوشه مجاز است.');
    $bytes=0; $clean=[];
    foreach ($files as $path=>$file) {
        if (!is_string($path) || !ws_path($path) || !is_array($file)) throw new InvalidArgumentException('مسیر فایل معتبر نیست.');
        $directory=($file['kind'] ?? '')==='directory';
        if (!$directory && !in_array(strtolower(pathinfo($path,PATHINFO_EXTENSION)),['py','ipynb','txt','csv','json','md','png','joblib','pkl','npy','npz'],true)) throw new InvalidArgumentException('نوع فایل پشتیبانی نمی‌شود.');
        $encoded=$directory ? '' : ($file['data'] ?? null);
        if (!is_string($encoded) || strlen($encoded)>4*intdiv($fileLimit,3)+4) throw new InvalidArgumentException('حجم فایل از سقف پلن شما بیشتر است؛ حداکثر '.number_format(intdiv($fileLimit,1048576)).' مگابایت.');
        $raw=base64_decode($encoded,true);
        if ($raw===false || strlen($raw)>$fileLimit) throw new InvalidArgumentException('محتوا یا حجم فایل معتبر نیست.');
        $bytes+=strlen($raw);
        $clean[$path]=['kind'=>$directory?'directory':'file','data'=>base64_encode($raw)];
    }
    foreach ($clean as $path=>$file) {
        $parts=explode('/',$path); array_pop($parts); $parent='';
        foreach ($parts as $part) {
            $parent=$parent===''?$part:$parent.'/'.$part;
            if (isset($clean[$parent]) && $clean[$parent]['kind']!=='directory') throw new InvalidArgumentException('فایل نمی‌تواند پوشه والد باشد.');
        }
    }
    if ($bytes>$projectLimit) throw new InvalidArgumentException('حجم پروژه از سقف پلن شما بیشتر است؛ حداکثر '.number_format(intdiv($projectLimit,1048576)).' مگابایت.');
    ksort($clean);
    return ['files'=>$clean,'json'=>json_encode((object)$clean,JSON_THROW_ON_ERROR),'bytes'=>$bytes];
}
function ws_owned(int $userId,int $projectId,bool $includeDeleted=false): array {
    $row=q('SELECT w.*,p.user_id,p.catalog_index,p.created_at AS project_created_at FROM project_workspaces w JOIN projects p ON p.id=w.project_id WHERE p.id=? AND p.user_id=?',[$projectId,$userId])->fetch();
    if (!$row || (!$includeDeleted && $row['deleted_at']!==null)) ws_fail('پروژه پیدا نشد.',404);
    return $row;
}
function ws_lock_user(int $userId): void {
    if (db()->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql') q('SELECT id FROM users WHERE id=? FOR UPDATE',[$userId]);
    else q('UPDATE users SET name=name WHERE id=?',[$userId]);
}
// The plan comes from the same subscriptions query the rest of the site uses,
// so a downgraded or expired account keeps its files but not its former ceiling.
function ws_user_limits(int $userId): array {
    $user=['id'=>$userId];
    return ['id'=>$userId,'plan'=>entitlement_effective_plan($user)];
}
function ws_quota_limit(int $userId): int { return ws_limits(ws_user_limits($userId))['storage']; }
function ws_project_limit(int $userId): int { return ws_limits(ws_user_limits($userId))['project']; }
function ws_file_limit(int $userId): int { return ws_limits(ws_user_limits($userId))['file']; }
// Message shown by the editor; kept next to the limits it describes.
function ws_limits_label(int $bytes,string $scope): string {
    return number_format(intdiv($bytes,1048576)).' مگابایت برای هر '.$scope;
}
function ws_limits_notice(int $userId): string {
    $l=ws_limits(ws_user_limits($userId));
    return ws_limits_label($l['file'],'فایل').'، '.ws_limits_label($l['project'],'پروژه').' و '.ws_limits_label($l['storage'],'حساب');
}
// $exclude is the project being saved: its stored bytes are replaced by $bytes,
// not removed, so only its own figure is left out of the total — everything
// else, including deleted and archived projects, still counts against the cap.
function ws_quota(int $userId,int $bytes,int $exclude=0): void {
    $used=(int)q('SELECT COALESCE(SUM(w.bytes),0) FROM project_workspaces w JOIN projects p ON p.id=w.project_id WHERE p.user_id=? AND p.id<>?',[$userId,$exclude])->fetchColumn();
    $limit=ws_quota_limit($userId);
    if ($used+$bytes+hf_reservations($userId)>$limit) throw new InvalidArgumentException('سهمیه ذخیره‌سازی حساب شما تکمیل است؛ پروژه‌های حذف‌شده نیز در سهمیه‌اند.');
}
function ws_template_allowed(array $template,int $userId): bool {
    if ($template['status']!=='published') return false;
    if ($template['course_id']!==null) {
        $course=q("SELECT c.slug FROM courses c JOIN enrollments e ON e.course_slug=c.slug AND e.user_id=? WHERE c.id=? AND c.status='published'",[$userId,$template['course_id']])->fetchColumn();
        if (!$course || !user_can_course(['id'=>$userId],$course)) return false;
    }
    if ($template['lesson_id']===null) return true;
    if (!authorized_progress_lesson($userId,(int)$template['lesson_id'])) return false;
    return $template['course_id']===null || (bool)q('SELECT id FROM lessons WHERE id=? AND course_id=?',[$template['lesson_id'],$template['course_id']])->fetchColumn();
}
function ws_create(int $userId,int $templateId,string $title,?int $catalogIndex=null,?array $initial=null): int {
    $pdo=db(); $ownsTransaction=!$pdo->inTransaction();
    if ($ownsTransaction) $pdo->beginTransaction();
    try {
        ws_lock_user($userId);
        $template=$templateId ? q('SELECT * FROM workspace_templates WHERE id=?',[$templateId])->fetch() : false;
        if ($templateId && (!$template || !ws_template_allowed($template,$userId))) throw new InvalidArgumentException('تمرین منتشر نشده یا دسترسی آن را ندارید.');
        $limits=ws_limits(ws_user_limits($userId));
        if ($template) {
            $existing=q('SELECT p.id FROM projects p JOIN project_workspaces w ON w.project_id=p.id WHERE p.user_id=? AND w.template_id=?',[$userId,$templateId])->fetchColumn();
            if ($existing) { if ($ownsTransaction) $pdo->commit(); return (int)$existing; }
            $title=$template['title']; $manifest=ws_manifest(json_decode($template['files_json'],true,512,JSON_THROW_ON_ERROR),$limits['file'],$limits['project']);
            $catalogIndex=$template['catalog_index']===null ? null : (int)$template['catalog_index'];
        } else $manifest=ws_manifest($initial ?? ['main.py'=>['kind'=>'file','data'=>base64_encode("print('Hello, Noventix!')\n")]],$limits['file'],$limits['project']);
        if ($catalogIndex!==null) {
            $workspace=q('SELECT p.id,w.deleted_at FROM projects p JOIN project_workspaces w ON w.project_id=p.id WHERE p.user_id=? AND p.catalog_index=?',[$userId,$catalogIndex])->fetch();
            if ($workspace && $workspace['deleted_at']===null) { if ($ownsTransaction) $pdo->commit(); return (int)$workspace['id']; }
            // The plan counts active projects, so an archived one can be brought
            // back only when the account still has room for it.
            if ($workspace) {
                $live=(int)q('SELECT COUNT(*) FROM project_workspaces w JOIN projects p ON p.id=w.project_id WHERE p.user_id=? AND w.deleted_at IS NULL',[$userId])->fetchColumn();
                if ($live>=$limits['projects']) throw new WsProjectLimit($limits['projects'],$live);
                q('UPDATE project_workspaces SET deleted_at=NULL,revision=revision+1,updated_at=CURRENT_TIMESTAMP WHERE project_id=?',[(int)$workspace['id']]);
                if ($ownsTransaction) $pdo->commit();
                return (int)$workspace['id'];
            }
        }
        // The same validation a rename gets, so a name is stored identically
        // whichever path created the project.
        $title=ws_title($title);
        $liveWork=(int)q('SELECT COUNT(*) FROM project_workspaces w JOIN projects p ON p.id=w.project_id WHERE p.user_id=? AND w.deleted_at IS NULL',[$userId])->fetchColumn();
        if ($liveWork>=$limits['projects']) throw new WsProjectLimit($limits['projects'],$liveWork);
        ws_quota($userId,$manifest['bytes']);
        if ($catalogIndex===null) $catalogIndex=min(0,(int)q('SELECT MIN(catalog_index) FROM projects WHERE user_id=?',[$userId])->fetchColumn())-1;
        $existing=q('SELECT id FROM projects WHERE user_id=? AND catalog_index=?',[$userId,$catalogIndex])->fetchColumn();
        if ($existing) $projectId=(int)$existing;
        else { q('INSERT INTO projects(user_id,catalog_index) VALUES (?,?)',[$userId,$catalogIndex]); $projectId=(int)$pdo->lastInsertId(); }
        // The entry file follows the project's own subject, so a notebook
        // project opens on its notebook the first time it is opened.
        $entrypoint=$catalogIndex!==null && isset(PROJECTS[$catalogIndex-100]) ? lp_entry(PROJECTS[$catalogIndex-100],$manifest['files']) : '';
        q('INSERT INTO project_workspaces(project_id,template_id,title,files_json,bytes,entrypoint) VALUES (?,?,?,?,?,?)',[$projectId,$templateId?:null,$title,$manifest['json'],$manifest['bytes'],$entrypoint!=='' ? $entrypoint : 'main.py']);
        if ($ownsTransaction) $pdo->commit();
        return $projectId;
    } catch (Throwable $e) { if ($ownsTransaction && $pdo->inTransaction()) $pdo->rollBack(); throw $e; }
}
function ws_save(int $userId,int $projectId,int $revision,array $manifest): void {
    $pdo=db(); $pdo->beginTransaction();
    try {
        ws_lock_user($userId); $row=ws_owned($userId,$projectId);
        $refs=hf_refs($projectId);
        foreach ($manifest['files'] as $path=>$file) if ($refs && ($path==='datasets' || str_starts_with($path,'datasets/'))) {
            if (!isset($refs[$path]) || $file['kind']!=='file' || !hash_equals($refs[$path]['sha256'],hash('sha256',base64_decode($file['data'],true)))) throw new InvalidArgumentException('فایل‌های دیتاست فقط‌خواندنی‌اند؛ برای تغییر، کپی را با مسیر دیگری ذخیره کنید.');
        }
        $limits=ws_limits(ws_user_limits($userId));
        $manifest=ws_manifest(hf_local($manifest['files'],$projectId),$limits['file'],$limits['project']);
        $bytes=$manifest['bytes']+hf_dataset_bytes($projectId);
        if ($bytes+hf_reservations($userId,$projectId)>ws_project_limit($userId) || count($manifest['files'])+count($refs)>WS_FILE_COUNT) throw new InvalidArgumentException('سهمیه پروژه با دیتاست‌ها و دریافت فعال تکمیل است.');
        // The version keeps the state being replaced, so it is written before
        // the update and inside the same transaction as it.
        $version=ws_version_record($userId,$row,'save');
        // Version storage is charged to the account quota like project files.
        if ($version!==null) {
            $versionBytes=(int)q('SELECT bytes FROM workspace_versions WHERE project_id=? AND seq=?',[$projectId,$version])->fetchColumn();
            ws_quota($userId,$bytes+ws_version_bytes($userId,$projectId)+$versionBytes,$projectId);
        } else ws_quota($userId,$bytes,$projectId);
        $saved=q('UPDATE project_workspaces SET files_json=?,bytes=?,revision=revision+1,updated_at=CURRENT_TIMESTAMP WHERE project_id=? AND revision=? AND deleted_at IS NULL',[$manifest['json'],$bytes,$projectId,$revision]);
        if ($saved->rowCount()!==1) { $pdo->rollBack(); ws_conflict('پروژه در تب دیگری تغییر کرده؛ پیش از ذخیره دوباره باز کنید.',$projectId); }
        if ($version!==null) ws_version_trim($userId,$projectId);
        $pdo->commit();
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
}
function ws_uploads(array $existing=[],?int $fileLimit=null,?int $projectLimit=null): array {
    $limits=ws_limits(null);
    $fileLimit ??= $limits['file']; $projectLimit ??= $limits['project'];
    if (isset($_FILES['archive']) && $_FILES['archive']['error']!==UPLOAD_ERR_NO_FILE) {
        $upload=$_FILES['archive'];
        if ($upload['error']!==UPLOAD_ERR_OK || $upload['size']>$projectLimit || !is_uploaded_file($upload['tmp_name'])) throw new InvalidArgumentException('ZIP معتبر و در محدودهٔ سقف پلن بارگذاری کنید.');
        if (!class_exists('ZipArchive')) throw new InvalidArgumentException('افزونه ZIP روی سرور فعال نیست؛ فایل‌ها را جدا بارگذاری کنید.');
        $zip=new ZipArchive();
        if ($zip->open($upload['tmp_name'])!==true) throw new InvalidArgumentException('ZIP قابل خواندن نیست.');
        try {
            if ($zip->numFiles>WS_FILE_COUNT) throw new InvalidArgumentException('تعداد ورودی ZIP بیش از حد مجاز است.');
            $total=0; $seen=[];
            for ($i=0;$i<$zip->numFiles;$i++) {
                $stat=$zip->statIndex($i); if (!$stat) throw new InvalidArgumentException('ورودی ZIP نامعتبر است.');
                $path=rtrim($stat['name'],'/'); $dir=str_ends_with($stat['name'],'/');
                $opsys=0; $attr=0; $zip->getExternalAttributesIndex($i,$opsys,$attr);
                $type=($attr>>16)&0170000;
                if (!ws_path($path) || isset($seen[$path]) || ($type!==0 && $type!==0100000 && $type!==0040000) || ($stat['encryption_method'] ?? 0)!==0 || $stat['size']>$fileLimit || (!$dir && $type===0040000)) throw new InvalidArgumentException('مسیر، نوع یا حجم ورودی ZIP غیرمجاز است.');
                $seen[$path]=true; $total+=$stat['size'];
                if ($total>$projectLimit) throw new InvalidArgumentException('حجم بازشده ZIP بیش از حد مجاز است.');
                $raw=$dir?'':$zip->getFromIndex($i,$fileLimit+1);
                if ($raw===false || strlen($raw)!==($dir?0:$stat['size'])) throw new InvalidArgumentException('محتوای ZIP معتبر نیست.');
                $existing[$path]=['kind'=>$dir?'directory':'file','data'=>base64_encode($raw)];
            }
        } finally { $zip->close(); }
    }
    $uploads=$_FILES['files'] ?? null;
    if ($uploads && (!is_array($uploads['name']) || count($uploads['name'])>WS_FILE_COUNT || array_sum($uploads['size'])>$projectLimit)) throw new InvalidArgumentException('حجم یا تعداد فایل‌های بارگذاری‌شده بیش از حد مجاز است.');
    if ($uploads && is_array($uploads['name'])) foreach ($uploads['name'] as $i=>$path) {
        if ($uploads['error'][$i]===UPLOAD_ERR_NO_FILE) continue;
        if ($uploads['error'][$i]!==UPLOAD_ERR_OK || $uploads['size'][$i]>$fileLimit || !is_uploaded_file($uploads['tmp_name'][$i]) || !ws_path($path)) throw new InvalidArgumentException('بارگذاری فایل معتبر نیست.');
        $raw=file_get_contents($uploads['tmp_name'][$i]);
        if ($raw===false) throw new InvalidArgumentException('خواندن فایل بارگذاری‌شده ممکن نشد.');
        $existing[$path]=['kind'=>'file','data'=>base64_encode($raw)];
    }
    return ws_manifest($existing,$fileLimit,$projectLimit);
}
// --- Files and folders ---------------------------------------------------
// Every operation reloads the stored manifest under the account lock, edits it
// server-side, and only then commits, so a rename or move cannot be defeated by
// a stale copy held in the browser tab.
function ws_under(string $path,string $prefix): bool {
    return $path===$prefix || str_starts_with($path,$prefix.'/');
}
function ws_folder_children(array $files,string $folder): array {
    $children=[]; $depth=substr_count($folder,'/')+1;
    foreach ($files as $path=>$file) {
        if (!ws_under($path,$folder) || $path===$folder) continue;
        $relative=substr($path,strlen($folder)+1);
        if ($depth>=0 && str_contains($relative,'/')) continue;
        $children[$relative]=$file;
    }
    return $children;
}
function ws_op_apply(array &$files,string $operation,string $path,string $parent,string $dest,bool $recursive,bool $readonly): void {
    if (!ws_path($path) || ($dest!=='' && !ws_path($dest))) throw new InvalidArgumentException('مسیر وارد‌شده معتبر نیست؛ حروف لاتین، رقم، خط تیره و اسلش مجاز است.');
    $exists=isset($files[$path]);
    if (in_array($operation,['file','folder'],true)) {
        if ($exists) throw new InvalidArgumentException('مسیری با این نام از قبل وجود دارد.');
        if ($operation==='file' && $readonly) throw new InvalidArgumentException('این پوشه فقط‌خواندنی است؛ فایل دیتاست را نمی‌توان تغییر داد.');
        if ($operation==='file' && !in_array(strtolower(pathinfo($path,PATHINFO_EXTENSION)),['py','ipynb','txt','csv','json','md','png','joblib','pkl','npy','npz'],true)) throw new InvalidArgumentException('نوع فایل پشتیبانی نمی‌شود.');
        if ($parent!=='') {
            if (!isset($files[$parent])) { if ($operation==='file') throw new InvalidArgumentException('پوشهٔ مقصد وجود ندارد.'); }
            elseif ($files[$parent]['kind']!=='directory') throw new InvalidArgumentException('مسیر والد یک فایل است، نه پوشه.');
            $path=$parent.'/'.$path;
        }
        // A notebook is a real nbformat-4 document from the moment it exists,
        // so opening it in Jupyter elsewhere works and our own reader never has
        // to guess. Every other file starts empty.
        $data='';
        if ($operation==='file' && strtolower(pathinfo($path,PATHINFO_EXTENSION))==='ipynb') {
            $data=base64_encode(json_encode([
                'cells'=>[['cell_type'=>'code','execution_count'=>null,'metadata'=>[],
                    'outputs'=>[],'source'=>["print(\"Hello NOVENTIX\")\n"]]],
                'metadata'=>['kernelspec'=>['display_name'=>'Python 3','language'=>'python','name'=>'python3'],
                    'language_info'=>['name'=>'python']],
                'nbformat'=>4,'nbformat_minor'=>5,
            ],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR)."\n");
        }
        $files[$path]=['kind'=>$operation==='folder'?'directory':'file','data'=>$data];
        // Creating a/b/c also needs a/b to exist as a folder.
        $parts=explode('/',$path); array_pop($parts); $prefix='';
        foreach ($parts as $part) {
            $prefix=$prefix===''?$part:$prefix.'/'.$part;
            if (isset($files[$prefix]) && $files[$prefix]['kind']!=='directory') throw new InvalidArgumentException('یکی از مسیرهای والد یک فایل است، نه پوشه.');
            if (!isset($files[$prefix])) $files[$prefix]=['kind'=>'directory','data'=>''];
        }
        return;
    }
    if (!$exists) throw new InvalidArgumentException('فایل یا پوشه انتخاب‌شده پیدا نشد.');
    if ($operation==='delete') {
        $descendants=array_filter(array_keys($files),static fn(string $key): bool => ws_under($key,$path) && $key!==$path);
        if ($descendants && !$recursive) throw new InvalidArgumentException('این پوشه خالی نیست؛ برای حذف، حذف محتوای آن را تأیید کنید.');
        $files=array_filter($files,static fn(string $key): bool => !ws_under($key,$path),ARRAY_FILTER_USE_KEY);
        return;
    }
    if ($operation!=='rename') throw new InvalidArgumentException('عملیات پشتیبانی نمی‌شود.');
    $target=$dest;
    if ($target===$path) return;
    if (isset($files[$target])) throw new InvalidArgumentException('مقصد از قبل وجود دارد.');
    if (ws_under($target,$path)) throw new InvalidArgumentException('پوشه را نمی‌توان داخل خودش منتقل کرد.');
    if (isset($files[$target]) && $files[$target]['kind']!=='directory') throw new InvalidArgumentException('مقصد یک فایل است، نه پوشه.');
    $affected=array_keys(array_filter($files,static fn(string $key): bool => ws_under($key,$path),ARRAY_FILTER_USE_KEY));
    $moved=[];
    foreach ($affected as $key) {
        $next=$target.substr($key,strlen($path));
        if (isset($files[$next]) && !in_array($next,$affected,true)) throw new InvalidArgumentException('بخشی از مسیر مقصد از قبل موجود است: '.$next);
        $moved[$next]=$files[$key];
    }
    ksort($moved);
    $files=array_diff_key($files,array_flip($affected))+$moved;
}
function ws_op(int $userId,int $projectId,int $revision,string $operation,string $parent,string $path,string $target,bool $recursive): array {
    if (array_diff(array_keys($_POST),['csrf','id','revision','operation','parent','path','target','recursive'])) throw new InvalidArgumentException('فیلد ناشناخته در درخواست وجود دارد.');
    if (!in_array($operation,['file','folder','rename','move','delete'],true)) throw new InvalidArgumentException('عملیات معتبر نیست.');
    foreach ([$parent,$path,$target] as $value) if (strlen($value)>160) throw new InvalidArgumentException('مسیر حداکثر ۱۶۰ نویسه است.');
    $pdo=db(); $ownsTransaction=!$pdo->inTransaction();
    if ($ownsTransaction) $pdo->beginTransaction();
    try {
        ws_lock_user($userId); $row=ws_owned($userId,$projectId);
        if ((int)$row['revision']!==$revision) { if ($ownsTransaction) $pdo->rollBack(); ws_conflict('پروژه در تب دیگری تغییر کرده؛ پیش از تغییر دوباره باز کنید.',$projectId); }
        $refs=hf_refs($projectId);
        $files=json_decode($row['files_json'],true,512,JSON_THROW_ON_ERROR);
        $readonly=static fn(string $name): bool => (bool)array_filter(array_keys($refs),static fn(string $ref): bool => ws_under($name,$ref));
        if ($operation==='move') {
            // The target folder travels in parent; the destination path is
            // that folder joined with the item's current name.
            $name=basename($path); $target=$parent===''?$name:rtrim($parent,'/').'/'.$name;
            $parent='';
            $operation='rename';
        }
        // Read-only dataset paths may not be renamed, moved or deleted, and
        // nothing may be created or moved onto them.
        if (in_array($operation,['delete','rename'],true) && $readonly($path)) throw new InvalidArgumentException('فایل‌های دیتاست فقط‌خواندنی‌اند.');
        if ($operation==='rename' && ($readonly($path) || $readonly($target))) throw new InvalidArgumentException('مقصد با فایل‌های فقط‌خواندنی دیتاست تداخل دارد.');
        ws_op_apply($files,$operation,$path,$parent,$target,$recursive,$readonly($path));
        ksort($files);
        $limits=ws_limits(ws_user_limits($userId));
        $manifest=ws_manifest($files,$limits['file'],$limits['project']);
        // An operation is a new state, so the previous state is kept as a version.
        $version=ws_version_record($userId,$row,'files');
        if ($version!==null) {
            $versionBytes=(int)q('SELECT bytes FROM workspace_versions WHERE project_id=? AND seq=?',[$projectId,$version])->fetchColumn();
            ws_quota($userId,$manifest['bytes']+ws_version_bytes($userId,$projectId)+$versionBytes,$projectId);
        }
        $saved=q('UPDATE project_workspaces SET files_json=?,bytes=?,revision=revision+1,updated_at=CURRENT_TIMESTAMP WHERE project_id=? AND revision=? AND deleted_at IS NULL',[$manifest['json'],$manifest['bytes'],$projectId,$revision]);
        if ($saved->rowCount()!==1) { if ($ownsTransaction) $pdo->rollBack(); ws_conflict('پروژه هم‌زمان تغییر کرده؛ دوباره باز کنید.',$projectId); }
        if ($version!==null) ws_version_trim($userId,$projectId);
        if ($ownsTransaction) $pdo->commit();
        return ['revision'=>$revision+1,'files'=>(object)hf_materialize($projectId,$manifest['files']+$refs)];
    } catch (Throwable $e) { if ($ownsTransaction && $pdo->inTransaction()) $pdo->rollBack(); throw $e; }
}
// The runner keeps a job for a day; once it no longer has one, no poll can ever
// return its state. That is a missing job, not a transport outage.
final class WsRunnerMissing extends RuntimeException {}
// A runner refusal is thrown instead of answered on the spot, because the
// caller may still hold state that has to be released first — a run row, its
// reservation and a session slot. The router turns it back into the HTTP answer.
final class WsRunnerRejected extends RuntimeException {
    public function __construct(string $message,public readonly int $httpStatus,public readonly ?string $reason=null) { parent::__construct($message); }
}

function ws_runner_ready(): bool {
    return extension_loaded('curl') && (bool)config_value('PYTHON_RUNNER_URL') && (bool)config_value('PYTHON_RUNNER_TOKEN');
}
// `$timeout` and `$scope` exist for the kernel API: starting a sandbox is
// slower than a job submission, and a kernel's refusals mean something
// different from a run's, so they are translated where the caller can act on
// them instead of being reported as a run failure.
function ws_runner(string $method,string $path,?array $payload=null,int $timeout=5,string $scope='job'): array {
    if (!ws_runner_ready()) throw new WsRunnerRejected('سرویس اجرای ایزوله راه‌اندازی نشده؛ ذخیره فایل‌ها در دسترس است.',503);
    $base=rtrim((string)config_value('PYTHON_RUNNER_URL'),'/');
    $url=parse_url($base);
    if (!$url || ($url['scheme'] ?? '')!=='https' || isset($url['user']) || isset($url['query']) || isset($url['fragment'])) throw new WsRunnerRejected('پیکربندی سرویس اجرا معتبر نیست.',503);
    $curl=curl_init($base.$path);
    curl_setopt_array($curl,[CURLOPT_CUSTOMREQUEST=>$method,CURLOPT_RETURNTRANSFER=>true,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS,CURLOPT_CONNECTTIMEOUT=>2,CURLOPT_TIMEOUT=>$timeout,CURLOPT_HTTPHEADER=>['Authorization: Bearer '.config_value('PYTHON_RUNNER_TOKEN'),'Content-Type: application/json'],CURLOPT_WRITEFUNCTION=>static function($ch,string $chunk) use (&$response): int { $response=($response ?? '').$chunk; return strlen($response)>8388608?0:strlen($chunk); }]);
    if ($payload!==null) curl_setopt($curl,CURLOPT_POSTFIELDS,json_encode($payload,JSON_THROW_ON_ERROR));
    $response=''; $ok=curl_exec($curl); $status=(int)curl_getinfo($curl,CURLINFO_RESPONSE_CODE); curl_close($curl);
    if ($status===404) throw new WsRunnerMissing($scope==='kernel'?'The runner no longer holds this kernel.':'The runner no longer holds this job.');
    // 422 is the runner refusing the payload itself (path, entrypoint, limits
    // or the project size the sandbox accepts), which is the caller's input,
    // not an outage; reporting it as 503 would hide a fixable problem.
    if ($status===422) throw new WsRunnerRejected('سرویس اجرا این درخواست را نپذیرفت؛ فایل‌های پروژه یا مشخصات اجرا با محدودیت‌های محیط ایزوله سازگار نیستند.',422,'invalid_request');
    // A 429 is admission, not failure: the runner is healthy but full. Its own
    // code separates "this account already has a job running" from "the whole
    // server is at capacity", because only the first is fixed by waiting for
    // your own run instead of retrying blindly.
    if ($status===429) {
        $decoded=json_decode($response,true,16);
        $reason=is_array($decoded) && is_string($decoded['code'] ?? null) ? $decoded['code'] : null;
        if ($scope==='kernel') {
            if ($reason==='kernel_busy') throw new WsRunnerRejected('یک سلول در این نوتبوک هنوز در حال اجراست؛ تا پایان یا توقف آن صبر کنید.',429,'kernel_busy');
            throw new WsRunnerRejected('هستهٔ اجرای نوتبوک در این لحظه در دسترس نیست؛ ظرفیت اجرای هم‌زمان سرور تکمیل است.',429,'capacity');
        }
        if ($reason==='owner_capacity') throw new WsRunnerRejected('یک اجرا از این حساب هنوز در حال انجام است؛ تا پایان یا توقف آن صبر کنید.',429,'owner_capacity');
        throw new WsRunnerRejected('ظرفیت اجرای سرور در این لحظه تکمیل است؛ چند لحظه بعد دوباره تلاش کنید.',429,'capacity');
    }
    if ($scope==='kernel' && $status===503) throw new WsRunnerRejected('هستهٔ اجرای نوتبوک پاسخ نداد؛ با راه‌اندازی دوبارهٔ هسته ادامه دهید.',503,'kernel_unavailable');
    if ($ok===false || $status<200 || $status>=300) throw new WsRunnerRejected('ارتباط با سرویس اجرا ناموفق بود؛ درخواست یکسان را دوباره بررسی کنید.',503,'runner_unavailable');
    $result=json_decode($response,true,512,JSON_THROW_ON_ERROR);
    if (!is_array($result)) throw new RuntimeException('Invalid runner response.');
    return $result;
}
function ws_run_owned(int $userId,int $runId): array {
    $run=q('SELECT r.* FROM workspace_runs r JOIN projects p ON p.id=r.project_id WHERE r.id=? AND p.user_id=?',[$runId,$userId])->fetch();
    if (!$run) ws_fail('اجرا پیدا نشد.',404);
    ws_owned($userId,(int)$run['project_id']); return $run;
}
// The runner keeps a job for a day. Once it no longer holds one, no poll can
// ever return a state for it, so the local run is closed instead of being
// polled forever, and its reservation is settled like any other failed run.
function ws_run_abandon(array $run,int $userId): array {
    $result=['state'=>'infrastructure_error','stdout'=>'','stderr'=>'','files'=>[]];
    q('UPDATE workspace_runs SET state=?,result_json=? WHERE id=?',[$result['state'],json_encode($result,JSON_THROW_ON_ERROR),$run['id']]);
    $reserved=ws_usage_row($userId,'run',(string)$run['request_key']);
    $reserve=$reserved!==null?(int)$reserved['reserved_seconds']:0;
    ws_usage_settle($userId,'run',(string)$run['request_key'],USAGE_STATE_FAILED,$reserve,$reserve);
    return $result;
}
// A run the runner never accepted executed nothing, so it is released instead
// of being recorded as a failed one: no history entry, no command budget spent,
// no concurrency slot held, no processing time charged, and its session slot
// handed back. That is what makes the answer "try again in a moment" true —
// a capacity rejection leaves the account exactly where it was.
function ws_run_release(array $run,int $userId,string $sessionId): void {
    q('DELETE FROM workspace_runs WHERE id=?',[$run['id']]);
    ws_usage_settle($userId,'run',(string)$run['request_key'],USAGE_STATE_FAILED,0);
    if ($sessionId!=='') q('UPDATE workspace_terminal_sessions SET commands=CASE WHEN commands>0 THEN commands-1 ELSE 0 END WHERE id=? AND owner_id=?',[$sessionId,$userId]);
}
function ws_run_sync(array $run,int $userId): array {
    if (!$run['remote_id']) ws_fail('ارسال اجرا کامل نشده؛ با همان شناسه درخواست دوباره تلاش کنید.',409);
    try { $result=ws_runner('GET','/jobs/'.$run['remote_id'].'?owner='.$userId); }
    catch (WsRunnerMissing $e) {
        return array_replace(ws_run_abandon($run,$userId),['local_id'=>(int)$run['id'],'revision'=>(int)$run['revision'],'xp_awarded'=>false]);
    }
    $states=['queued','running','cancelling','cancelled','succeeded','program_error','timeout','output_limit','artifact_limit','dependency_error','memory_limit','cpu_limit','infrastructure_error'];
    if (!in_array($result['state'] ?? '',$states,true)) throw new RuntimeException('Invalid run state.');
    if ($run['entrypoint']==='noventix_terminal.py' && isset($result['files'])) unset($result['files']['noventix_terminal.py']);
    // A terminal command always reports an exit code. A program that ended on
    // its own carries the code the sandbox observed, including a non-zero one;
    // a run the sandbox stopped (timeout, cancel, limit) never ended on its own,
    // so it is reported as a failure and the state names the reason.
    if ($run['entrypoint']==='noventix_terminal.py') {
        $code=$result['exit_code'] ?? null;
        // A negative code is a signal, not an exit status; reporting it as 0
        // would show a program the sandbox killed as a clean success.
        $result['exit_code']=$result['state']==='succeeded' || $result['state']==='program_error'
            ? (is_int($code) && $code!==0 ? ($code>0?$code:1) : 0) : 1;
    }
    if (isset($result['files'])) $result['files']=ws_manifest(hf_local($result['files'],(int)$run['project_id']))['files'];
    // The directory a `cd` left behind is part of the session, not of the
    // response. It is stored on the session row named by this run, validated
    // against the project's own files, and never applied out of order, so a
    // late poll cannot move the session backwards.
    if ($run['entrypoint']==='noventix_terminal.py' && !empty($run['terminal_session']) && is_string($result['cwd'] ?? null)) {
        ws_terminal_cwd_apply($userId,(int)$run['project_id'],(string)$run['terminal_session'],$result['cwd'],(int)$run['id']);
    }
    q('UPDATE workspace_runs SET state=?,result_json=? WHERE id=?',[$result['state'],json_encode($result,JSON_THROW_ON_ERROR),$run['id']]);
    // Every run reaches a final state through this one call, so it is also the
    // one place the processing time is charged. Settling is guarded by the
    // reservation's own state, so polling the same finished run repeatedly
    // charges it exactly once.
    if (in_array($result['state'],['succeeded','program_error',...USAGE_FAILED_STATES],true)) {
        $elapsed=(int)($result['usage']['elapsed_seconds'] ?? 0);
        $reserved=ws_usage_row($userId,'run',(string)$run['request_key']);
        $reserve=$reserved!==null ? (int)$reserved['reserved_seconds'] : 0;
        $state=($result['state']==='succeeded'||$result['state']==='program_error')?USAGE_STATE_RECORDED:USAGE_STATE_FAILED;
        // A sandbox that reports no elapsed time is charged its whole ceiling:
        // assuming zero would silently make unpaid runs.
        ws_usage_settle($userId,'run',(string)$run['request_key'],$state,$elapsed>0?$elapsed:$reserve,$reserve);
    }
    // Evaluation only reports. The reward is collected by an explicit request
    // of its own, so the panel can show the criteria verdict before anything is
    // written and the same run can never be paid twice.
    if (isset($result['assessment']) && is_array($result['assessment']) && $run['assessment_key']!==null) {
        $definition=lp_definition((int)q('SELECT catalog_index FROM projects WHERE id=?',[$run['project_id']])->fetchColumn());
        $completion=$definition ? lp_completion($userId,(string)$definition['key']) : false;
        $result['assessment']['xp']=$definition ? (int)$definition['xp'] : 0;
        $result['assessment']['claimed']=$completion!==false;
        $result['assessment']['claimable']=($result['assessment']['passed'] ?? false) && $completion===false;
    }
    return array_replace($result,['local_id'=>(int)$run['id'],'revision'=>(int)$run['revision'],'xp_awarded'=>isset($result['assessment']['claimed']) && $result['assessment']['claimed']]);
}
function ws_get(string $path): never {
    foreach ($_GET as $value) if (!is_string($value)) ws_fail('پارامتر درخواست معتبر نیست.');
    $u=require_user(); $userId=(int)$u['id'];
    try {
        if (str_starts_with($path,'workspace/datasets-')) hf_get($path,$userId);
        if ($path==='workspace/runtime') ws_reply(200,ws_runner('GET','/health'));
        if ($path==='workspace/run-state') ws_reply(200,ws_run_sync(ws_run_owned($userId,(int)($_GET['id'] ?? 0)),$userId));
        // The notebook document and its kernel state. Ownership is proved by
        // ws_owned() inside the service, before any row is read.
        if ($path==='workspace/notebook') {
            $projectId=(int)($_GET['id'] ?? 0);
            // The document is the .ipynb the reader opened, named by its path
            // in the project; the empty path is the project-wide notebook.
            $document=nb_path((string)($_GET['document'] ?? ''));
            ws_owned($userId,$projectId);
            ws_reply(200,nb_get($userId,$u,$projectId,$document));
        }
        if ($path==='workspace/notebook-cell') {
            $projectId=(int)($_GET['id'] ?? 0);
            $token=(string)($_GET['token'] ?? '');
            if (!preg_match('/^[a-f0-9-]{36}$/D',$token)) throw new InvalidArgumentException('نشانگر سلول معتبر نیست.');
            $document=nb_path((string)($_GET['document'] ?? ''));
            ws_owned($userId,$projectId);
            ws_reply(200,nb_cell_poll($userId,$projectId,$token,$document));
        }
        // A cross-file search and the two-version comparison are Pro editor
        // capabilities; the gate runs before any project row is read, so a Free
        // request learns nothing about another account's request either way.
        if ($path==='workspace/search') ws_editor_search($userId,$u);
        $row=ws_owned($userId,(int)($_GET['id'] ?? 0));
        if ($path==='workspace/versions') {
            // ws_owned() already proved this account owns the project; the list
            // is filtered by the same owner id again inside the query.
            $projectId=(int)$row['project_id'];
            ws_reply(200,ws_version_panel($userId,(int)$row['project_id']));
        }
        if ($path==='workspace/version') {
            ws_reply(200,ws_version_show($userId,(int)$row['project_id'],(int)($_GET['version'] ?? 0)));
        }
        // The history list is commits only, one page at a time. The cursor is
        // validated here so a hand-made request cannot ask for a page the
        // service would have to guess at.
        if ($path==='workspace/commits') {
            $before=null;
            if (isset($_GET['before']) && $_GET['before']!=='') {
                $before=filter_var($_GET['before'],FILTER_VALIDATE_INT);
                if ($before===false || $before<1) throw new InvalidArgumentException('نشانگر صفحهٔ تاریخچه معتبر نیست.');
            }
            $limit=WS_COMMITS_PAGE_DEFAULT;
            if (isset($_GET['limit']) && $_GET['limit']!=='') {
                $limit=filter_var($_GET['limit'],FILTER_VALIDATE_INT);
                if ($limit===false) throw new InvalidArgumentException('تعداد کامیت‌های هر صفحه معتبر نیست.');
            }
            ws_reply(200,ws_version_commits($userId,(int)$row['project_id'],$before,$limit));
        }
        if ($path==='workspace/commit-detail') {
            $commit=filter_var($_GET['commit'] ?? '',FILTER_VALIDATE_INT);
            if ($commit===false || $commit<1) throw new InvalidArgumentException('شناسهٔ کامیت معتبر نیست.');
            ws_reply(200,ws_version_commit_detail($userId,(int)$row['project_id'],$commit));
        }
        // What a restore would change, read before the confirmation is shown.
        // The service verifies the snapshot and validates every path, so a plan
        // that is offered is one the restore can carry out.
        if ($path==='workspace/restore-plan') {
            $commit=filter_var($_GET['commit'] ?? '',FILTER_VALIDATE_INT);
            if ($commit===false || $commit<1) throw new InvalidArgumentException('شناسهٔ کامیت معتبر نیست.');
            ws_reply(200,ws_restore_plan($userId,$row,(int)$commit));
        }
        if ($path==='workspace/version-compare') {
            // to=0 compares against the live state; both sides are resolved by
            // ws_version_get(), so no id from another account can be reached.
            editor_require($u,'editor.diff_view');
            ws_reply(200,ws_version_compare($userId,(int)$row['project_id'],(int)($_GET['version'] ?? 0),(int)($_GET['to'] ?? 0)));
        }
        // Two commits of this project. The ids are parsed here so a hand-made
        // request cannot reach the service with a value it would have to guess
        // at; everything else — ownership, plan, snapshot integrity — is
        // decided inside the comparison service.
        if ($path==='workspace/compare' || $path==='workspace/compare-diff') {
            editor_require($u,'editor.diff_view');
            $from=filter_var($_GET['from'] ?? '',FILTER_VALIDATE_INT);
            $to=filter_var($_GET['to'] ?? '',FILTER_VALIDATE_INT);
            if ($from===false || $to===false || $from<1 || $to<1) throw new InvalidArgumentException('شناسهٔ کامیت‌های مقایسه معتبر نیست.');
            $projectId=(int)$row['project_id'];
            if ($path==='workspace/compare') {
                ws_reply(200,ws_compare_public(ws_compare_commits($userId,$projectId,$from,$to)));
            }
            $file=(string)($_GET['path'] ?? '');
            if ($file==='') throw new InvalidArgumentException('فایلی برای نمایش تفاوت انتخاب نشده است.');
            ws_reply(200,ws_compare_file_diff($userId,$projectId,$from,$to,$file));
        }
        if ($path==='workspace/project-solution') {
            $definition=lp_definition((int)$row['catalog_index']);
            if (!$definition) ws_fail('پروژه آموزشی پیدا نشد.',404);
            $attempt=q("SELECT id FROM workspace_runs WHERE project_id=? AND remote_id IS NOT NULL AND state IN ('succeeded','program_error','timeout','output_limit','cpu_limit','memory_limit','artifact_limit') LIMIT 1",[$row['project_id']])->fetchColumn();
            if (!$attempt) ws_fail('ابتدا یک تلاش اجرایی واقعی انجام دهید.',403);
            ws_reply(200,['solution'=>file_get_contents(dirname(__DIR__).'/curriculum/solutions/'.$definition['key'].'.py')]);
        }
        if ($path==='workspace/download') {
            $name=(string)($_GET['file'] ?? ''); $files=hf_materialize((int)$row['project_id'],json_decode($row['files_json'],true,512,JSON_THROW_ON_ERROR)+hf_refs((int)$row['project_id']));
            if (!ws_path($name) || !isset($files[$name]) || $files[$name]['kind']!=='file') ws_fail('فایل پیدا نشد.',404);
            header('Content-Type: application/octet-stream'); header('Content-Disposition: attachment; filename="'.basename($name).'"'); header('Cache-Control: no-store'); header('X-Content-Type-Options: nosniff');
            echo base64_decode($files[$name]['data'],true); exit;
        }
        // Opening a project is the moment a project made before its subject
        // moved to a notebook is repaired, before the file list is built from
        // the row. The response then carries the notebook as the entry, exactly
        // like a project created today.
        $row=lp_upgrade_workspace($userId,$row);
        $pending=q("SELECT id,request_key,entrypoint,remote_id,terminal_session FROM workspace_runs WHERE project_id=? AND state IN ('submitting','queued','running','cancelling') ORDER BY id DESC LIMIT 1",[$row['project_id']])->fetch();
        $material=hf_materialize((int)$row['project_id'],json_decode($row['files_json'],true,512,JSON_THROW_ON_ERROR)+hf_refs((int)$row['project_id']));
        $sources=0; foreach ($material as $name=>$file) if ($file['kind']==='file' && str_ends_with($name,'.py')) $sources++;
        // Everything the editor shows about the plan comes from the same
        // functions that enforce it, so the UI cannot offer what the server
        // would refuse or hide what it would allow.
        $liveProjects=(int)q('SELECT COUNT(*) FROM project_workspaces w JOIN projects p ON p.id=w.project_id WHERE p.user_id=? AND w.deleted_at IS NULL',[$userId])->fetchColumn();
        $usage=ws_usage_snapshot($u,$userId);
        // The settings panel reads the project's own identity from here rather
        // than from the URL: the type is the catalogue's, the entry is the file
        // the project really opens on, and the dates are the rows' own.
        $notebookPath=$row['catalog_index']!==null && isset(PROJECTS[(int)$row['catalog_index']-100]) ? lp_notebook_path(PROJECTS[(int)$row['catalog_index']-100]) : '';
        ws_reply(200,['id'=>(int)$row['project_id'],'pending_run'=>$pending?:null,'revision'=>(int)$row['revision'],'title'=>$row['title'],'files'=>(object)$material,'dataset_paths'=>array_keys(hf_refs((int)$row['project_id'])),'entrypoint'=>$row['entrypoint'] ?? 'main.py','project_type'=>$notebookPath!==''?'notebook':'python','notebook_path'=>$notebookPath,'created_at'=>$row['project_created_at'],'updated_at'=>$row['updated_at'],'challenge'=>lp_challenge(lp_definition((int)$row['catalog_index']),$userId),'multi_file'=>entitlement_multi_file_detail($u,$sources),'runner_ready'=>ws_runner_ready(),'plan'=>entitlement_current($u),'capabilities'=>entitlement_workspace_capabilities($u),'editor'=>editor_bundle($u)+['formatter_ready'=>editor_formatter_ready()],'budget'=>entitlement_run_budget($u,$userId),'plan_status'=>ws_plan_status($u,$userId),'versions'=>entitlement_versions_detail($u),'terminal'=>entitlement_terminal_detail($u),'usage'=>$usage,'projects'=>['open'=>$liveProjects,'limit'=>ws_limits($u)['projects']]]);
    } catch (WsRestoreRefused $e) { ws_reply($e->status,['error'=>$e->getMessage(),'code'=>$e->reason]); }
    catch (EditorCapabilityRefused $e) { ws_reply(403,['error'=>$e->getMessage(),'code'=>'editor_capability']); }
    catch (WsHistoryRefused $e) { ws_fail($e->getMessage(),$e->status); }
    catch (WsRunnerRejected $e) { ws_fail($e->getMessage(),$e->httpStatus,$e->reason); }
    catch (InvalidArgumentException $e) { ws_fail($e->getMessage()); } catch (HfError $e) { ws_fail($e->getMessage(),503); } catch (Throwable $e) { ws_fail('خواندن پروژه یا سرویس اجرا ممکن نشد.',503); }
}
function ws_template_save(): never {
    require_admin();
    $id=(int)($_POST['id'] ?? 0); $old=$id?q('SELECT * FROM workspace_templates WHERE id=?',[$id])->fetch():false;
    if ($id && !$old) ws_fail('تمرین پیدا نشد.',404);
    $title=trim((string)($_POST['title'] ?? '')); $instructions=trim((string)($_POST['instructions'] ?? '')); $status=(string)($_POST['status'] ?? 'draft');
    $course=(int)($_POST['course_id'] ?? 0); $lesson=(int)($_POST['lesson_id'] ?? 0);
    $catalog=($_POST['catalog_index'] ?? '')===''?null:filter_var($_POST['catalog_index'],FILTER_VALIDATE_INT);
    if (mb_strlen($title)<1 || mb_strlen($title)>180 || mb_strlen($instructions)>20000 || !in_array($status,['draft','published'],true) || ($catalog!==null && ($catalog===false || !isset(PROJECTS[$catalog])))) throw new InvalidArgumentException('مشخصات تمرین معتبر نیست.');
    if ($course && !q('SELECT id FROM courses WHERE id=?',[$course])->fetchColumn()) throw new InvalidArgumentException('دوره موجود نیست.');
    if ($lesson && (!$course || !q('SELECT id FROM lessons WHERE id=? AND course_id=?',[$lesson,$course])->fetchColumn())) throw new InvalidArgumentException('درس باید متعلق به دوره انتخاب‌شده باشد.');
    $manifest=ws_uploads($old?json_decode($old['files_json'],true,512,JSON_THROW_ON_ERROR):[]);
    $requirements=trim((string)($_POST['requirements'] ?? ''));
    if ($requirements!=='') { $files=$manifest['files']; $files['requirements.txt']=['kind'=>'file','data'=>base64_encode($requirements."\n")]; $manifest=ws_manifest($files); }
    if ($status==='published' && !isset($manifest['files']['main.py'])) throw new InvalidArgumentException('تمرین منتشرشده باید main.py داشته باشد.');
    $params=[$title,$instructions,$course?:null,$lesson?:null,$catalog,$status,$manifest['json'],$manifest['bytes']];
    if ($old) {
        $params[]=$id; $params[]=(int)($_POST['revision'] ?? 0);
        if (q('UPDATE workspace_templates SET title=?,instructions=?,course_id=?,lesson_id=?,catalog_index=?,status=?,files_json=?,bytes=?,revision=revision+1,updated_at=CURRENT_TIMESTAMP WHERE id=? AND revision=?',$params)->rowCount()!==1) ws_fail('تمرین هم‌زمان تغییر کرده است؛ صفحه را تازه کنید.',409);
    } else { q('INSERT INTO workspace_templates(title,instructions,course_id,lesson_id,catalog_index,status,files_json,bytes) VALUES (?,?,?,?,?,?,?,?)',$params); $id=(int)db()->lastInsertId(); }
    ws_reply(200,['id'=>$id,'saved'=>true]);
}
// --- Lifecycle transitions -------------------------------------------------
// A personal project is either active or in the recycle bin (deleted_at), and
// only these transitions exist: archive, restore, rename, erase for good. Each
// one takes the account lock and asserts the state it starts from, so a
// repeated request lands on the state it asked for instead of a second change,
// and a request that skips a step is refused rather than silently accepted.
function ws_table_exists(string $table): bool {
    $sql=db()->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'
        ? 'SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=?'
        : "SELECT 1 FROM sqlite_master WHERE type='table' AND name=?";
    return (bool)q($sql,[$table])->fetchColumn();
}
// The only user-editable metadata in the project model is its title. It is
// validated here rather than trusted from the form: whitespace is collapsed so
// a name cannot be padded into something that looks blank on a card, and
// control characters are refused instead of stored.
function ws_title(mixed $raw): string {
    if (!is_string($raw) || str_contains($raw,"\0")) throw new InvalidArgumentException('نام پروژه معتبر نیست.');
    $collapsed=preg_replace('/\s+/u',' ',trim($raw));
    if ($collapsed===null || preg_match('/[\x01-\x08\x0B\x0C\x0E-\x1F\x7F]/',$collapsed)) throw new InvalidArgumentException('نام پروژه معتبر نیست.');
    $title=trim($collapsed); $length=mb_strlen($title);
    if ($length<1) throw new InvalidArgumentException('نام پروژه را کامل وارد کنید.');
    if ($length>180) throw new InvalidArgumentException('نام پروژه باید حداکثر ۱۸۰ نویسه باشد.');
    return $title;
}
// Counting active projects and taking the slot happen under one account lock,
// so a second request cannot slip into a slot the first one just filled.
function ws_active_projects(int $userId): int {
    return (int)q('SELECT COUNT(*) FROM project_workspaces w JOIN projects p ON p.id=w.project_id WHERE p.user_id=? AND w.deleted_at IS NULL',[$userId])->fetchColumn();
}
// Moving to the recycle bin keeps every file, run and version: only the state
// and the revision change, so nothing has to be rebuilt on the way back.
function ws_archive(int $userId,int $projectId,int $revision): array {
    $row=ws_owned($userId,$projectId,true);
    if ($row['deleted_at']!==null) return ['saved'=>true,'archived'=>true,'revision'=>(int)$row['revision']];
    $pdo=db(); $pdo->beginTransaction();
    try {
        ws_lock_user($userId);
        $moved=q('UPDATE project_workspaces SET deleted_at=?,revision=revision+1,updated_at=CURRENT_TIMESTAMP WHERE project_id=? AND revision=? AND deleted_at IS NULL',[gmdate('Y-m-d H:i:s'),$projectId,$revision]);
        if ($moved->rowCount()!==1) { $pdo->rollBack(); ws_conflict('نسخه پروژه تغییر کرده است؛ صفحه را تازه کنید.',$projectId); }
        $pdo->commit();
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
    // An archived notebook is not being edited; its interpreter is released
    // rather than held until the idle policy notices. The cells stay saved.
    nb_archive_stop($userId,$projectId);
    return ['saved'=>true,'archived'=>true,'revision'=>$revision+1];
}
// Restoring counts against the plan's active-project ceiling exactly the way
// creation does. A refusal happens before the row is touched, so a full account
// never loses the project it tried to bring back.
function ws_restore(int $userId,int $projectId,int $revision): array {
    $row=ws_owned($userId,$projectId,true);
    if ($row['deleted_at']===null) return ['saved'=>true,'restored'=>true,'revision'=>(int)$row['revision']];
    $pdo=db(); $pdo->beginTransaction();
    try {
        ws_lock_user($userId);
        $limits=ws_limits(ws_user_limits($userId));
        $active=ws_active_projects($userId);
        if ($active>=$limits['projects']) throw new WsProjectLimit($limits['projects'],$active);
        $moved=q('UPDATE project_workspaces SET deleted_at=NULL,revision=revision+1,updated_at=CURRENT_TIMESTAMP WHERE project_id=? AND revision=? AND deleted_at IS NOT NULL',[$projectId,$revision]);
        if ($moved->rowCount()!==1) { $pdo->rollBack(); ws_conflict('نسخه پروژه تغییر کرده است؛ صفحه را تازه کنید.',$projectId); }
        $pdo->commit();
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
    return ['saved'=>true,'restored'=>true,'revision'=>$revision+1];
}
// Form-driven actions answer with a redirect and a flash, the way the rest of
// the panel does, so they never need a script to read a JSON reply.
function ws_lifecycle_reply(string $message,string $kind): never {
    flash($message,$kind); redirect('dashboard/projects');
}
function ws_rename(int $userId): never {
    $message='نام پروژه ذخیره شد.'; $kind='success'; $status=200; $stale=false; $newRevision=null;
    try {
        if (array_diff(array_keys($_POST),['csrf','id','revision','title','async'])) throw new InvalidArgumentException('فیلد ناشناخته در درخواست وجود دارد.');
        $projectId=(int)($_POST['id'] ?? 0); $revision=(int)($_POST['revision'] ?? 0);
        $title=ws_title($_POST['title'] ?? null);
        $pdo=db(); $pdo->beginTransaction();
        try {
            ws_lock_user($userId);
            // The files, revision history and runs are untouched: a rename
            // writes the title and nothing else.
            $row=q('SELECT w.title FROM project_workspaces w JOIN projects p ON p.id=w.project_id WHERE p.id=? AND p.user_id=? AND w.deleted_at IS NULL',[$projectId,$userId])->fetch();
            if (!$row) throw new InvalidArgumentException('پروژه پیدا نشد یا در سطل بازیافت است؛ ابتدا آن را بازیابی کنید.');
            if ($row['title']!==$title) {
                if (q('UPDATE project_workspaces SET title=?,revision=revision+1,updated_at=CURRENT_TIMESTAMP WHERE project_id=? AND revision=? AND deleted_at IS NULL',[$title,$projectId,$revision])->rowCount()!==1) { $stale=true; throw new InvalidArgumentException('پروژه در جای دیگری تغییر کرده؛ صفحه را تازه کنید و دوباره تلاش کنید.'); }
            }
            $pdo->commit();
        } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
        // A rename that changes nothing does not move the revision, so the
        // figure is read back instead of being assumed to be $revision+1.
        $newRevision=(int)q('SELECT revision FROM project_workspaces WHERE project_id=?',[$projectId])->fetchColumn();
    } catch (InvalidArgumentException $e) { $message=$e->getMessage(); $kind='error'; $status=$stale?409:422; }
    catch (Throwable $e) { $message='تغییر نام انجام نشد؛ نام قبلی حفظ شد.'; $kind='error'; $status=500; }
    // A JSON client cannot read a redirect-plus-flash, so it asks for the same
    // validated operation as JSON with `async=1` — the convention this codebase
    // already uses for exactly this case (pp_wants_json() in
    // project_productivity.php). A browser form that does not send the field
    // keeps the redirect it has always had, unchanged.
    if (($_POST['async'] ?? '')==='1') {
        if ($status===200) ws_reply(200,['saved'=>true,'title'=>$title,'revision'=>$newRevision]);
        // A lost compare-and-swap answers with the revision the server holds,
        // like every other revision-guarded endpoint, so the client can tell
        // "someone else changed this" from "this request was wrong".
        if ($stale) ws_conflict($message,$projectId);
        ws_reply($status,['error'=>$message]);
    }
    ws_lifecycle_reply($message,$kind);
}
// Erasing is the one irreversible transition, so it starts only from the
// recycle bin, only after an explicit confirmation, and only when nothing is
// still writing to the project. Every row that names the project goes with it;
// account-level rows (usage, hub rates) and shared catalogue rows stay.
function ws_purge(int $userId): never {
    $message='پروژه برای همیشه حذف شد.'; $kind='success';
    $imports=[];
    try {
        if (array_diff(array_keys($_POST),['csrf','id','revision','confirm'])) throw new InvalidArgumentException('فیلد ناشناخته در درخواست وجود دارد.');
        if (($_POST['confirm'] ?? '')!=='delete') throw new InvalidArgumentException('حذف دائمی به تأیید صریح نیاز دارد.');
        $projectId=(int)($_POST['id'] ?? 0); $revision=(int)($_POST['revision'] ?? 0);
        $pdo=db(); $pdo->beginTransaction();
        try {
            ws_lock_user($userId);
            $row=q('SELECT w.* FROM project_workspaces w JOIN projects p ON p.id=w.project_id WHERE p.id=? AND p.user_id=?',[$projectId,$userId])->fetch();
            if (!$row) throw new InvalidArgumentException('پروژه پیدا نشد.');
            if ($row['deleted_at']===null) throw new InvalidArgumentException('پروژه ابتدا باید به سطل بازیافت منتقل شود.');
            if ((int)$row['revision']!==$revision) throw new InvalidArgumentException('پروژه تغییر کرده؛ صفحه را تازه کنید و دوباره تلاش کنید.');
            if (q("SELECT 1 FROM workspace_runs WHERE project_id=? AND state IN ('submitting','queued','running','cancelling') LIMIT 1",[$projectId])->fetchColumn()) throw new InvalidArgumentException('یک اجرا برای این پروژه در جریان است؛ پس از پایان یا توقف آن دوباره تلاش کنید.');
            $imports=q('SELECT * FROM workspace_dataset_imports WHERE project_id=? AND owner=?',[$projectId,$userId])->fetchAll();
            foreach ($imports as $job) if ($job['state']==='downloading') throw new InvalidArgumentException('دریافت دیتاست این پروژه در جریان است؛ پس از پایان آن دوباره تلاش کنید.');
            // Order follows the foreign keys: a confirmed completion names the
            // run that proved it, and every other row names the project.
            q('DELETE FROM project_completions WHERE project_id=? AND user_id=?',[$projectId,$userId]);
            q('DELETE FROM workspace_dataset_imports WHERE project_id=? AND owner=?',[$projectId,$userId]);
            // Versions and their shared content go together: ws_version_purge()
            // gives each blob back before the rows naming it disappear.
            ws_version_purge($userId,$projectId);
            // The terminal cleanup lives in one place, so erasing a project and
            // the lazy session expiry cannot drift apart.
            ws_terminal_purge($userId,$projectId);
            q('DELETE FROM workspace_runs WHERE project_id=?',[$projectId]);
            // The notebook row goes with the project; its sandbox is stopped
            // once this transaction commits, so a slow runner cannot block it.
            $notebookKernels=nb_purge_row($userId,$projectId);
            foreach (['project_tag_links','project_notes','project_tasks'] as $table) if (ws_table_exists($table)) q('DELETE FROM '.$table.' WHERE project_id=? AND owner_id=?',[$projectId,$userId]);
            if (q('DELETE FROM project_workspaces WHERE project_id=? AND deleted_at IS NOT NULL',[$projectId])->rowCount()!==1) throw new RuntimeException('Workspace delete refused.');
            if (q('DELETE FROM projects WHERE id=? AND user_id=?',[$projectId,$userId])->rowCount()!==1) throw new RuntimeException('Project delete refused.');
            $pdo->commit();
        } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
    } catch (InvalidArgumentException $e) { $message=$e->getMessage(); $kind='error'; }
    catch (Throwable $e) { $message='حذف دائمی انجام نشد؛ پروژه و فایل‌های آن حفظ شدند.'; $kind='error'; }
    nb_kernels_stop($userId,$notebookKernels ?? []);
    // The private dataset files belong to the project too. They are removed
    // only once the rows are committed, so a rollback never loses them.
    foreach ($imports as $job) { try { hf_erase($job); } catch (Throwable $e) { app_error_log('dataset erase failed',$e); } }
    ws_lifecycle_reply($message,$kind);
}
function ws_post(string $path): never {
    foreach ($_POST as $value) if (!is_string($value)) ws_fail('فیلدهای فرم باید متنی باشند.');
    if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0)>8388608 || strlen((string)($_POST['files'] ?? ''))>7500000) ws_fail('درخواست بیش از حد مجاز است.',413);
    $u=require_user(); $userId=(int)$u['id'];
    try {
        if (str_starts_with($path,'workspace/datasets-')) hf_post($path,$userId);
        // Editor services that answer JSON and touch no project row directly.
        // Each one runs its own capability gate before doing any work.
        if ($path==='workspace/format') ws_editor_format($userId,$u);
        if ($path==='workspace/editor-settings') ws_editor_settings_post($userId,$u);
        if ($path==='workspace/admin-template-save') ws_template_save();
        if ($path==='workspace/create') {
            if (isset($_POST['challenge_index'])) {
                $index=filter_var($_POST['challenge_index'],FILTER_VALIDATE_INT);
                if ($index===false || $index<0 || !isset(PROJECTS[$index])) throw new InvalidArgumentException('چالش معتبر نیست.');
                if (!entitlement_can_project($u,(int)$index)) throw new InvalidArgumentException('این پروژه برای حساب رایگان باز نیست؛ با پلن پرو در دسترس است.');
                ws_reply(201,['id'=>ws_create($userId,0,PROJECTS[$index]['title'],100+$index,lp_starter(PROJECTS[$index]))]);
            }
            ws_reply(201,['id'=>ws_create($userId,(int)($_POST['template_id'] ?? 0),trim((string)($_POST['title'] ?? 'پروژه پایتون')))]);
        }
        if ($path==='workspace/legacy') {
            $project=q('SELECT * FROM projects WHERE id=? AND user_id=?',[(int)($_POST['id'] ?? 0),$userId])->fetch();
            if (!$project || !isset(LEGACY_PROJECTS[$project['catalog_index']])) ws_fail('پروژه پیدا نشد.',404);
            $existing=q('SELECT project_id FROM project_workspaces WHERE project_id=?',[$project['id']])->fetchColumn();
            $id=$existing?(int)$existing:ws_create($userId,0,LEGACY_PROJECTS[$project['catalog_index']]['title'],(int)$project['catalog_index']);
            ws_reply(200,['id'=>$id]);
        }
        if ($path==='workspace/library/save' || $path==='workspace/library/remove') {
            if (array_diff(array_keys($_POST),['csrf','index'])) throw new InvalidArgumentException('فیلد ناشناخته در درخواست وجود دارد.');
            $index=filter_var($_POST['index'] ?? '',FILTER_VALIDATE_INT);
            if ($index===false || $index<0 || !isset(PROJECTS[$index])) throw new InvalidArgumentException('پروژه پیدا نشد.');
            // Adding a project to the personal list creates its workspace, so it
            // is the same gate as starting it from the project page.
            if (!entitlement_can_project($u,(int)$index)) throw new InvalidArgumentException('این پروژه برای حساب رایگان باز نیست؛ با پلن پرو در دسترس است.');
            $catalog=100+$index;
            if ($path==='workspace/library/save') {
                $created=ws_create($userId,0,PROJECTS[$index]['title'],$catalog,lp_starter(PROJECTS[$index]));
                $state=ws_owned($userId,$created);
                ws_reply(200,['id'=>$created,'index'=>$index,'saved'=>true,'revision'=>(int)$state['revision']]);
            }
            $row=q('SELECT p.id,w.revision,w.deleted_at FROM projects p JOIN project_workspaces w ON w.project_id=p.id WHERE p.user_id=? AND p.catalog_index=?',[$userId,$catalog]);
            $state=$row->fetch();
            if (!$state || $state['deleted_at']!==null) ws_reply(200,['index'=>$index,'saved'=>false]);
            $pdo=db(); $pdo->beginTransaction();
            try {
                ws_lock_user($userId);
                // The file manifest and revision are left untouched: removing a
                // project from the list only takes it out of the active set.
                if (q('UPDATE project_workspaces SET deleted_at=?,revision=revision+1 WHERE project_id=? AND deleted_at IS NULL',[gmdate('Y-m-d H:i:s'),(int)$state['id']])->rowCount()!==1) throw new InvalidArgumentException('پروژه هم‌زمان تغییر کرده است؛ صفحه را تازه کنید.');
                $pdo->commit();
            } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
            ws_reply(200,['id'=>(int)$state['id'],'index'=>$index,'saved'=>false]);
        }
        // A notebook names its project the same way the editor does and proves
        // ownership before touching a cell or a kernel.
        if (str_starts_with($path,'workspace/notebook-')) nb_post($path,$userId,$u);
        // Lifecycle transitions answer from the state they find, so they run
        // before the generic ownership read below (which 404s an archived row).
        if ($path==='workspace/rename') ws_rename($userId);
        if ($path==='workspace/purge') ws_purge($userId);
        if ($path==='workspace/delete') ws_reply(200,ws_archive($userId,(int)($_POST['id'] ?? 0),(int)($_POST['revision'] ?? 0)));
        if ($path==='workspace/restore') ws_reply(200,ws_restore($userId,(int)($_POST['id'] ?? 0),(int)($_POST['revision'] ?? 0)));
        $id=(int)($_POST['id'] ?? 0); $row=ws_owned($userId,$id); $revision=(int)($_POST['revision'] ?? 0);
        // Collecting a challenge reward. The client sends only the run it wants
        // paid; the amount, the ownership and the verdict are all re-read on the
        // server, so a forged amount or a replayed request changes nothing.
        if ($path==='workspace/claim-xp') {
            if (array_diff(array_keys($_POST),['csrf','id','revision','run_id'])) throw new InvalidArgumentException('فیلد ناشناخته در درخواست وجود دارد.');
            $runId=filter_var($_POST['run_id'] ?? '',FILTER_VALIDATE_INT);
            if ($runId===false || $runId<1) throw new InvalidArgumentException('شناسهٔ اجرا معتبر نیست.');
            ws_reply(200,lp_claim($userId,$id,(int)$runId));
        }
        if ($path==='workspace/version-restore') {
            if (array_diff(array_keys($_POST),['csrf','id','revision','version'])) throw new InvalidArgumentException('فیلد ناشناخته در درخواست وجود دارد.');
            ws_reply(200,ws_version_restore($userId,$id,$revision,(int)($_POST['version'] ?? 0)));
        }
        // Restoring a commit. The commit id is the only state reference the
        // client sends; ownership, the plan, the snapshot and the current
        // revision are all decided on the server.
        if ($path==='workspace/commit-restore') {
            if (array_diff(array_keys($_POST),['csrf','id','revision','commit'])) throw new InvalidArgumentException('فیلد ناشناخته در درخواست وجود دارد.');
            $commit=filter_var($_POST['commit'] ?? '',FILTER_VALIDATE_INT);
            if ($commit===false || $commit<1) throw new InvalidArgumentException('شناسهٔ کامیت معتبر نیست.');
            ws_reply(200,ws_restore_commit($userId,$id,$revision,(int)$commit));
        }
        // An explicit commit: the one path that labels a state. A save above
        // records its own version and never reaches here.
        if ($path==='workspace/commit') {
            if (array_diff(array_keys($_POST),['csrf','id','revision','message','commit_key'])) throw new InvalidArgumentException('فیلد ناشناخته در درخواست وجود دارد.');
            ws_reply(200,ws_version_commit($userId,$id,$revision,(string)($_POST['message'] ?? ''),(string)($_POST['commit_key'] ?? '')));
        }
        if ($path==='workspace/files') {
            $id=(int)($_POST['id'] ?? 0);
            ws_reply(200,ws_op($userId,$id,(int)($_POST['revision'] ?? -1),(string)($_POST['operation'] ?? ''),(string)($_POST['parent'] ?? ''),(string)($_POST['path'] ?? ''),(string)($_POST['target'] ?? ''),($_POST['recursive'] ?? '')==='1'));
        }
        if ($path==='workspace/save' || $path==='workspace/upload') {
            $limits=ws_limits($u);
            $manifest=$path==='workspace/upload'?ws_uploads(json_decode($row['files_json'],true,512,JSON_THROW_ON_ERROR),$limits['file'],$limits['project']):ws_manifest(json_decode((string)($_POST['files'] ?? ''),true,512,JSON_THROW_ON_ERROR),$limits['file'],$limits['project']);
            ws_save($userId,$id,$revision,$manifest); ws_reply(200,['revision'=>$revision+1]);
        }
        if ($path==='workspace/run') {
            if (!ws_runner_ready()) ws_fail('موتور اجرای ایزوله هنوز راه‌اندازی نشده است؛ خروجی ساختگی نمایش داده نمی‌شود.',503);
            $key=(string)($_POST['request_key'] ?? ''); $entry=(string)($_POST['entrypoint'] ?? 'main.py');
            $terminal=trim((string)($_POST['terminal_command'] ?? ''));
            if (strlen($terminal)>2000 || str_contains($terminal,"\0")) throw new InvalidArgumentException('فرمان حداکثر ۲۰۰۰ نویسه و بدون کاراکتر تهی باشد.');
            $sessionId=trim((string)($_POST['terminal_session'] ?? ''));
            if ($terminal!=='' && $sessionId==='') throw new InvalidArgumentException('برای اجرای فرمان ترمینال ابتدا یک نشست بسازید.');
            if ($sessionId!=='' && !preg_match('/^[a-f0-9-]{36}$/D',$sessionId)) throw new InvalidArgumentException('شناسه نشست ترمینال معتبر نیست.');
            if ($sessionId!=='' && $terminal==='') throw new InvalidArgumentException('فرمان ترمینال خالی است.');
            if ($terminal!=='') $entry='noventix_terminal.py';
            $definition=lp_definition((int)$row['catalog_index']);
            $assessment=($_POST['assess'] ?? '')==='1';
            // The catalogue decides which file a project is graded on: a Python
            // project on main.py, the three data subjects on their notebook. A
            // request may only name that file, never choose another one. The
            // workspace's own files decide the fallback, so a project created
            // before its subject moved to a notebook still grades its main.py.
            $workspaceFiles=json_decode((string)($row['files_json'] ?? ''),true);
            $gradedEntry=$definition!==null && is_array($workspaceFiles) ? lp_entry($definition,$workspaceFiles) : '';
            $notebookRun=str_ends_with($entry,'.ipynb');
            if (!preg_match('/^[a-f0-9-]{36}$/D',$key) || !ws_path($entry) || ($notebookRun ? $entry!==$gradedEntry : !str_ends_with($entry,'.py'))) throw new InvalidArgumentException('شناسه اجرا یا فایل ورودی معتبر نیست.');
            // A notebook is executed cell by cell in its kernel; the runner
            // starts one script, so only the assessment may hand it a notebook.
            if ($notebookRun && !$assessment) throw new InvalidArgumentException('نوتبوک با دکمهٔ اجرای سلول اجرا می‌شود؛ برای نتیجهٔ نهایی از «ارزیابی چالش» استفاده کن.');
            if ($assessment && (!$definition || $entry!==$gradedEntry || hf_refs($id))) throw new InvalidArgumentException('ارزیابی فقط برای پروژهٔ آموزشی و روی فایل اصلی همان پروژه فعال است.');
            // Execution is a plan capability: Bronze and above run code, Free
            // only edits files. Checked before any run row is written.
            if ($terminal==='' && !entitlement_has($u,'execution')) ws_fail('اجرای کد پایتون در پلن شما فعال نیست؛ با ارتقای پلن فعال می‌شود.',403);
            $pdo=db(); $pdo->beginTransaction();
            // Whether this request is the one that wrote the run row. A retry
            // with the same request key answers with the run it already made, so
            // only the first attempt may spend a session command slot.
            $created=false;
            try {
                ws_lock_user($userId);
                $stale=gmdate('Y-m-d H:i:s',time()-max(60,entitlement_quota(entitlement_effective_plan($u),'exec_seconds')+60));
                // Attempts abandoned before reaching the runner would hold a
                // concurrency slot forever. They are closed under the account
                // lock, so a parallel request's fresh row is never touched.
                // A job in 'queued' is not swept by age: it already reached the
                // runner, and the runner's single execution slot can leave it
                // waiting far longer than one run's ceiling — closing it here
                // would report a waiting job as failed while it still runs.
                q("UPDATE workspace_runs SET state='infrastructure_error' WHERE project_id=? AND state='submitting' AND created_at<?",[$id,$stale]);
                $run=q('SELECT * FROM workspace_runs WHERE project_id=? AND request_key=?',[$id,$key])->fetch();
                if ($run && (($run['assessment_key']!==null)!==$assessment || ($run['assessment_key']!==null && $run['assessment_key']!==$definition['key']))) throw new InvalidArgumentException('شناسه درخواست قبلاً برای اجرای متفاوت استفاده شده است.');
                if (!$run) {
                    // Checked before the run row exists, in the same transaction
                    // that takes the slot, so two parallel requests cannot both
                    // pass on the last one. A repeated request finds its row
                    // above and is never blocked by its own slot.
                    $concurrent=ws_usage_concurrent($userId);
                    $ceiling=entitlement_quota(entitlement_effective_plan($u),'concurrent_runs');
                    if ($concurrent>=$ceiling) {
                        // Its own code, not a generic refusal: the panel can say
                        // "wait for your running job" instead of "this will never
                        // work", and the message carries no infrastructure detail.
                        if ($pdo->inTransaction()) $pdo->rollBack();
                        ws_fail('سقف اجرای هم‌زمان پلن شما ('.$ceiling.' اجرا) تکمیل است؛ اجرای جاری را صبر کنید یا آن را متوقف کنید.',429,'owner_capacity');
                    }
                    $row=ws_owned($userId,$id);
                    // The five-hour command budget is spent in the same
                    // transaction that records the run, so parallel requests
                    // cannot both pass on the last slot.
                    $budget=entitlement_run_budget($u,$userId);
                    if ($budget['limit']>0 && $budget['used']>=$budget['limit']) throw new InvalidArgumentException('سهمیهٔ اجرای کد پلن شما در پنج ساعت اخیر ('.$budget['limit'].' اجرا) تکمیل است؛ پس از پایان این بازه دوباره می‌توانید اجرا کنید.');
                    // The session budget is spent inside the same transaction that
                    // creates the run, so a rejected command never costs a slot.
                    if ($sessionId!=='') $admit=ws_terminal_admit($userId,$id,$sessionId);
                    if ((int)$row['revision']!==$revision) { $pdo->rollBack(); ws_fail('ابتدا آخرین نسخه فایل‌ها را ذخیره کنید.',409); }
                    if ($entry==='noventix_terminal.py' && $terminal==='') throw new InvalidArgumentException('این نام فایل برای اجرای ترمینال رزرو شده است.');
                    $files=json_decode($row['files_json'],true,512,JSON_THROW_ON_ERROR);
                    if ($terminal!=='') {
                        if (isset($files[$entry])) throw new InvalidArgumentException('نام noventix_terminal.py برای ترمینال رزرو شده است.');
                        $program=file_get_contents(dirname(__DIR__).'/services/python-runner/terminal.py');
                        if ($program===false) throw new RuntimeException('Terminal program unavailable.');
                        // The session's directory is validated against the files
                        // this run is about to receive; a folder that no longer
                        // exists falls back to the project root instead of
                        // failing the command.
                        $cwd=trim((string)($admit['session']['cwd'] ?? ''));
                        if (!ws_terminal_directory($files+hf_refs($id),$cwd)) $cwd='';
                        $program.="\nimport base64,json,os\n";
                        // Slashes are left as they are: PHP's default JSON
                        // escaping would turn a path into an invalid Python
                        // escape sequence inside the generated program.
                        if ($cwd!=='') $program.='os.chdir(os.path.join(\'/workspace\','.json_encode($cwd,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES)."))\n";
                        $program.="_noventix_dir=terminal(base64.b64decode('".base64_encode($terminal)."').decode('utf-8'))\n"
                            ."if _noventix_dir is not None:\n    open('/tmp/noventix-cwd','w').write(json.dumps({'cwd':_noventix_dir}))\n";
                        $files[$entry]=['kind'=>'file','data'=>base64_encode($program)];
                        $limits=ws_limits($u); $files=ws_manifest($files,$limits['file'],$limits['project'])['files'];
                    }
                    if (!isset($files[$entry]) || $files[$entry]['kind']!=='file') throw new InvalidArgumentException('فایل ورودی موجود نیست.');
                    // Multi-file execution is a plan capability. The count only
                    // includes real files, so folders and read-only datasets
                    // never make a single-file project look multi-file.
                    if ($entry!=='noventix_terminal.py') {
                        $sources=0;
                        foreach ($files as $name=>$file) if ($file['kind']==='file' && str_ends_with($name,'.py')) $sources++;
                        $multi=entitlement_multi_file_detail($u,$sources);
                        if ($multi['blocked']) throw new InvalidArgumentException('اجرای پروژه چندفایلی در پلن شما مجاز نیست؛ سقف این پلن '.$multi['limit'].' فایل است.');
                    }
                    q('UPDATE project_workspaces SET entrypoint=? WHERE project_id=?',[$entry,$id]);
                    $limit=ws_limits($u);
                    if ((int)q('SELECT COUNT(*) FROM workspace_runs r JOIN projects p ON p.id=r.project_id WHERE p.user_id=?',[$userId])->fetchColumn()>=$limit['run_history']) throw new InvalidArgumentException('سقف تاریخچه اجرای پلن شما ('.$limit['run_history'].' اجرا) تکمیل است؛ اجراهای قبلی در آخرین خروجی هر پروژه باقی می‌مانند.');
                    $history=(int)q('SELECT COALESCE(SUM(LENGTH(r.snapshot_json)+COALESCE(LENGTH(r.result_json),0)),0) FROM workspace_runs r JOIN projects p ON p.id=r.project_id WHERE p.user_id=?',[$userId])->fetchColumn();
                    if ($history+16777216>$limit['run_history_bytes']) throw new InvalidArgumentException('سهمیه تاریخچه اجرا تکمیل است؛ فایل‌های پروژه محفوظ‌اند و سابقهٔ قدیمی‌تر حذف می‌شود.');
                    q('INSERT INTO workspace_runs(project_id,request_key,revision,entrypoint,snapshot_json,assessment_key,assessment_version,terminal_session) VALUES (?,?,?,?,?,?,?,?)',[$id,$key,$revision,$entry,json_encode((object)($files+hf_refs($id)),JSON_THROW_ON_ERROR),$assessment?$definition['key']:null,$assessment?lp_version():null,$sessionId!==''?$sessionId:null]);
                    $run=q('SELECT * FROM workspace_runs WHERE id=?',[(int)$pdo->lastInsertId()])->fetch();
                    // Processing time is reserved in the same transaction that takes
                    // the run slot, so a crash before the sandbox starts still leaves
                    // a row to settle instead of an unrecorded cost. The reservation
                    // is the same clamped ceiling the sandbox receives, so the
                    // recorded cost never exceeds what the run could consume.
                    $reserve=min(WS_EXEC_MAX_SECONDS,entitlement_quota(entitlement_effective_plan($u),'exec_seconds'));
                    ws_usage_operation($userId,'run',(string)$key,$reserve,entitlement_quota(entitlement_effective_plan($u),'ram_mb'));
                    $created=true;
                }
                $pdo->commit();
            } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
            // Counted only after the run row is committed, and only for the
            // attempt that created it: a command that was never recorded must
            // not consume a session slot, and a repeated request must not spend
            // a second one for a run that already exists.
            if ($created && $sessionId!=='') ws_terminal_record($userId,$id,$sessionId);
            if (!$run['remote_id']) {
                $plan=entitlement_effective_plan($u);
                $payload=['owner'=>$userId,'request_id'=>'p'.$id.'-'.$key,'entrypoint'=>$run['entrypoint'],'dataset_paths'=>array_keys(array_filter(json_decode($run['snapshot_json'],true,512,JSON_THROW_ON_ERROR),static fn($file)=>($file['kind'] ?? '')==='dataset')),'files'=>ws_manifest(hf_materialize($id,json_decode($run['snapshot_json'],true,512,JSON_THROW_ON_ERROR)))['files'],
                    // Resource ceilings are plan values; the sandbox applies them
                    // as the container's own limits rather than trusting the code.
                    // The time ceiling is additionally clamped to the host maximum
                    // the runner enforces, so the accepted policy is exactly the
                    // duration the sandbox is able to honour.
                    'limits'=>['memory_mb'=>entitlement_quota($plan,'ram_mb'),'cpu_millis'=>entitlement_quota($plan,'cpu_millis'),'seconds'=>min(WS_EXEC_MAX_SECONDS,entitlement_quota($plan,'exec_seconds')),'concurrent_runs'=>entitlement_quota($plan,'concurrent_runs')]];
                if ($run['assessment_key']!==null) $payload['assessment']=['key'=>$run['assessment_key'],'version'=>$run['assessment_version']];
                try { $remote=ws_runner('POST','/jobs',$payload); }
                catch (Throwable $e) {
                    // The job never reached the sandbox: whatever the runner
                    // refused with, the row, its reservation and its session
                    // slot are released before the refusal is answered.
                    ws_run_release($run,$userId,$sessionId);
                    throw $e;
                }
                if (!preg_match('/^[a-f0-9-]{36}$/D',(string)($remote['id'] ?? ''))) {
                    ws_run_release($run,$userId,$sessionId);
                    throw new RuntimeException('Invalid runner ID.');
                }
                q("UPDATE workspace_runs SET remote_id=?,state='queued' WHERE id=?",[$remote['id'],$run['id']]);
            }
            ws_reply(202,['local_id'=>(int)$run['id']]);
        }
        if ($path==='workspace/terminal-open' || $path==='workspace/terminal-state' || $path==='workspace/terminal-close' || $path==='workspace/terminal-sessions') {
            $session=trim((string)($_POST['session'] ?? ''));
            if ($path==='workspace/terminal-open') {
                $resume=trim((string)($_POST['session'] ?? ''));
                if ($resume!=='' && !preg_match('/^[a-f0-9-]{36}$/D',$resume)) throw new InvalidArgumentException('شناسه نشست ترمینال معتبر نیست.');
                ws_reply(201,ws_terminal_open($userId,$id,$revision,$resume));
            }
            if ($path==='workspace/terminal-sessions') ws_reply(200,ws_terminal_sessions($userId,$id));
            if (!preg_match('/^[a-f0-9-]{36}$/D',$session)) throw new InvalidArgumentException('شناسه نشست ترمینال معتبر نیست.');
            if ($path==='workspace/terminal-state') ws_reply(200,ws_terminal_state($userId,$id,$session));
            ws_reply(200,ws_terminal_close($userId,$id,$session));
        }
        if ($path==='workspace/cancel' || $path==='workspace/apply-output') {
            $run=ws_run_owned($userId,(int)($_POST['run_id'] ?? 0));
            if ((int)$run['project_id']!==$id) ws_fail('اجرا متعلق به پروژه نیست.',404);
            if ($path==='workspace/cancel') {
                if (!$run['remote_id']) ws_fail('ارسال اجرا هنوز کامل نشده است.',409);
                try { $cancelled=ws_runner('DELETE','/jobs/'.$run['remote_id'].'?owner='.$userId); }
                catch (WsRunnerMissing $e) { ws_reply(200,ws_run_abandon($run,$userId)); }
                // A queued job is cancelled outright; a running one returns
                // 'cancelling' and is settled later by ws_run_sync.
                if (($cancelled['state'] ?? '')==='cancelled') {
                    $reserved=ws_usage_row($userId,'run',(string)$run['request_key']);
                    $reserve=$reserved!==null?(int)$reserved['reserved_seconds']:0;
                    ws_usage_settle($userId,'run',(string)$run['request_key'],USAGE_STATE_FAILED,0,$reserve);
                }
                // A stop is asked for from inside a session, so the answer says
                // what that session is now: the panel shows the state the server
                // holds instead of assuming the stop landed.
                $stopSession=trim((string)($_POST['session'] ?? ''));
                if ($stopSession!=='' && preg_match('/^[a-f0-9-]{36}$/D',$stopSession) && (string)($run['terminal_session'] ?? '')===$stopSession) {
                    // A run can outlive its session row; that is not a reason to
                    // report the stop itself as failed.
                    try { $cancelled['session']=ws_terminal_state($userId,$id,$stopSession); } catch (InvalidArgumentException $e) { /* no session left to report */ }
                }
                ws_reply(200,$cancelled);
            }
            $result=json_decode($run['result_json'] ?? '{}',true,512,JSON_THROW_ON_ERROR);
            if (!in_array($run['state'],['succeeded','program_error'],true) || !isset($result['files'])) throw new InvalidArgumentException('خروجی قابل ذخیره موجود نیست.');
            if ($revision!==(int)$run['revision']) ws_fail('پس از اجرا فایل‌ها تغییر کرده‌اند؛ خروجی را روی نسخه جدید بازنویسی نمی‌کنیم.',409);
            $limits=ws_limits($u);
            ws_save($userId,$id,$revision,ws_manifest($result['files'],$limits['file'],$limits['project'])); ws_reply(200,['revision'=>$revision+1]);
        }
        ws_fail('مسیر میزکار پیدا نشد.',404);
    } catch (WsRestoreRefused $e) {
        // A refused restore names its own reason — an unavailable plan, a
        // missing commit, an unverifiable snapshot, a run in flight, a full
        // quota — so the panel can say what happened instead of "failed".
        ws_reply($e->status,['error'=>$e->getMessage(),'code'=>$e->reason]);
    } catch (WsHistoryRefused $e) {
        ws_fail($e->getMessage(),$e->status);
    } catch (EditorCapabilityRefused $e) {
        ws_reply(403,['error'=>$e->getMessage(),'code'=>'editor_capability']);
    } catch (WsProjectLimit $e) {
        // A plan limit is answered with its own code so the Library can offer
        // the upgrade instead of printing a generic error. The offer names the
        // next plan up the ladder, never the plan the account already has.
        $current=entitlement_effective_plan($u); $next=null;
        foreach (PLANS as $key=>$definition) {
            if (($definition['rank'] ?? 0)<=(PLANS[$current]['rank'] ?? 0)) continue;
            if ($next===null || $definition['rank']<PLANS[$next]['rank']) $next=$key;
        }
        ws_reply(403,['error'=>$e->getMessage(),'code'=>'project_limit','limit'=>$e->limit,'active'=>$e->active,'upgrade'=>$next===null?null:PLANS[$next]['name']]);
    } catch (WsRunnerRejected $e) {
        // Thrown by ws_runner so a caller can release its state first; here it
        // becomes the same status and stable code the panel already branches on.
        ws_fail($e->getMessage(),$e->httpStatus,$e->reason);
    } catch (InvalidArgumentException|JsonException $e) { ws_fail($e instanceof JsonException?'JSON فایل‌ها معتبر نیست.':$e->getMessage()); }
    catch (HfError $e) { ws_fail($e->getMessage(),503); }
    catch (Throwable $e) { ws_fail('ذخیره یا پردازش درخواست انجام نشد؛ داده قبلی حفظ شده است.',503); }
}
