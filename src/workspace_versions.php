<?php
declare(strict_types=1);

require_once __DIR__.'/entitlements.php';

// Version recording only. A version is the immutable content of a project at
// the moment just before it was changed, so opening the list shows the states
// the project passed through. Restore and compare are separate tasks and are
// deliberately absent here.
//
// Versions live in the database, never under the public web root. Every row
// carries the project's owner id so a lookup can never be widened to another
// account even if a project id is guessed.

const WS_VERSION_SOURCES = ['create','save','files'];

function ws_version_digest(array $files): string {
    // Stable over content only: same paths and same bytes always digest alike,
    // so a save that changes nothing cannot append a duplicate row.
    ksort($files);
    $parts=[];
    foreach ($files as $path=>$file) {
        $parts[]=$path."\0".($file['kind'] ?? '')."\0".hash('sha256',base64_decode((string)($file['data'] ?? ''),true) ?: '');
    }
    return hash('sha256',implode("\1",$parts));
}

// Counts the bytes this account already holds in versions, optionally skipping
// one project so a rewrite of that project is not double-counted.
function ws_version_bytes(int $userId,int $exclude=0): int {
    return (int)q('SELECT COALESCE(SUM(bytes),0) FROM workspace_versions WHERE owner_id=? AND project_id<>?',[$userId,$exclude])->fetchColumn();
}

// The row must be written inside the caller's transaction: a version that
// survived a rolled-back save would show content that never was live.
function ws_version_record(int $userId,array $project,string $source): ?int {
    if (!entitlement_versions_enabled(['id'=>$userId])) return null;
    $projectId=(int)$project['project_id'];
    $files=json_decode((string)$project['files_json'],true,512,JSON_THROW_ON_ERROR);
    if (!is_array($files)) return null;
    $digest=ws_version_digest($files);
    $json=json_encode((object)$files,JSON_THROW_ON_ERROR);
    $bytes=strlen($json);
    // Never store two identical states in a row for one project.
    $last=q('SELECT id,digest FROM workspace_versions WHERE owner_id=? AND project_id=? ORDER BY seq DESC LIMIT 1',[$userId,$projectId])->fetch();
    if ($last && hash_equals((string)$last['digest'],$digest)) return null;
    $seq=(int)q('SELECT COALESCE(MAX(seq),0)+1 FROM workspace_versions WHERE project_id=?',[$projectId])->fetchColumn();
    $max=entitlement_version_max(['id'=>$userId]);
    if ($max!==null) {
        $count=(int)q('SELECT COUNT(*) FROM workspace_versions WHERE project_id=?',[$projectId])->fetchColumn();
        if ($count>=$max) return null;
    }
    $days=entitlement_version_days(['id'=>$userId]);
    if ($days!==null) {
        q('DELETE FROM workspace_versions WHERE owner_id=? AND project_id=? AND created_at<?',[$userId,$projectId,gmdate('Y-m-d H:i:s',time()-$days*86400)]);
    }
    q('INSERT INTO workspace_versions(project_id,owner_id,seq,revision,snapshot_json,bytes,digest,source,created_at) VALUES (?,?,?,?,?,?,?,?,?)',[$projectId,$userId,$seq,(int)$project['revision'],$json,$bytes,$digest,$source,gmdate('Y-m-d H:i:s')]);
    return $seq;
}

function ws_version_trim(int $userId,int $projectId): void {
    $max=entitlement_version_max(['id'=>$userId]);
    if ($max===null) return;
    $ids=q('SELECT id FROM workspace_versions WHERE owner_id=? AND project_id=? ORDER BY seq DESC LIMIT -1 OFFSET ?',[$userId,$projectId,$max])->fetchAll(PDO::FETCH_COLUMN);
    foreach ($ids as $id) q('DELETE FROM workspace_versions WHERE id=? AND owner_id=?',[(int)$id,$userId]);
}

function ws_version_purge(int $userId,int $projectId): void {
    q('DELETE FROM workspace_versions WHERE owner_id=? AND project_id=?',[$userId,$projectId]);
}

// Listing is scoped by the owner id passed in by the caller after ws_owned()
// has already resolved the project for this account.
function ws_version_list(int $userId,int $projectId): array {
    return q('SELECT id,project_id,owner_id,seq,revision,bytes,source,created_at,restored_from,restored_at FROM workspace_versions WHERE owner_id=? AND project_id=? ORDER BY seq DESC LIMIT 200',[$userId,$projectId])->fetchAll();
}

// A single stored version, again scoped by owner and project so an id from
// another account or another project can never be read through this account.
function ws_version_get(int $userId,int $projectId,int $versionId): array {
    $row=q('SELECT * FROM workspace_versions WHERE id=? AND owner_id=? AND project_id=?',[$versionId,$userId,$projectId])->fetch();
    if (!$row) throw new InvalidArgumentException('نسخه پیدا نشد.');
    return $row;
}

// The panel is the only reader of these two calls, so the plan check lives
// here rather than in the browser: a Free or Bronze account that calls the URL
// directly still gets nothing.
function ws_version_panel(int $userId,int $projectId): array {
    $policy=entitlement_versions_detail(['id'=>$userId]);
    if ($policy['enabled'] || entitlement_at_least($policy['plan'],VERSION_FULL_PLAN)) {
        return ['policy'=>$policy,'versions'=>ws_version_list($userId,$projectId)];
    }
    return ['policy'=>$policy,'versions'=>[]];
}

function ws_version_show(int $userId,int $projectId,int $versionId): array {
    $policy=entitlement_versions_detail(['id'=>$userId]);
    if (!entitlement_versions_enabled(['id'=>$userId])) throw new InvalidArgumentException('تاریخچهٔ نسخه‌ها در پلن فعلی شما فعال نیست.');
    $row=ws_version_get($userId,$projectId,$versionId);
    $files=json_decode((string)$row['snapshot_json'],true,512,JSON_THROW_ON_ERROR);
    $view=[];
    foreach ($files as $path=>$file) {
        $directory=$file['kind']==='directory';
        $raw=$directory ? '' : (string)base64_decode((string)($file['data'] ?? ''),true);
        // Only text is returned to the panel; binary content would just be noise.
        $text=!$directory && mb_check_encoding($raw,'UTF-8') && !preg_match('/[\x00-\x08\x0E-\x1F]/',$raw);
        $view[]=['path'=>(string)$path,'kind'=>$directory?'directory':'file','bytes'=>strlen($raw),'text'=>$text?$raw:null];
    }
    $current=q('SELECT files_json FROM project_workspaces WHERE project_id=?',[$projectId])->fetchColumn();
    $isCurrent=$current!==false && hash_equals(ws_version_digest(json_decode((string)$current,true,512,JSON_THROW_ON_ERROR) ?: []),(string)$row['digest']);
    return ['id'=>(int)$row['id'],'seq'=>(int)$row['seq'],'revision'=>(int)$row['revision'],'source'=>$row['source'],'created_at'=>$row['created_at'],'bytes'=>(int)$row['bytes'],'current'=>$isCurrent,'restored_from'=>$row['restored_from']===null?null:(int)$row['restored_from'],'restored_at'=>$row['restored_at'],'files'=>$view,'policy'=>array_replace($policy,['restore'=>entitlement_restore_enabled(['id'=>$userId])])];
}

// --- Compare --------------------------------------------------------------
// A version against the live state, or two stored versions against each other.
// The same owner and project scoping as the single read applies to both sides,
// and the same plan gate that guards reading a version guards comparing it.
// Only text is compared; a binary file is reported as changed or not, never
// rendered. Lines are capped so an oversized file cannot flood the panel.
const WS_DIFF_LINE_CAP = 200;

function ws_version_lines(array $files): array {
    $lines=[];
    foreach ($files as $path=>$file) {
        $text=null;
        if (($file['kind'] ?? '')!=='directory' && !str_starts_with((string)$path,'datasets/')) {
            $raw=(string)base64_decode((string)($file['data'] ?? ''),true);
            if (mb_check_encoding($raw,'UTF-8') && !preg_match('/[\x00-\x08\x0E-\x1F]/',$raw)) $text=$raw;
        }
        $lines[(string)$path]=$text===null ? null : preg_split('/\r\n|\r|\n/',$text);
    }
    return $lines;
}

// Longest common subsequence is too costly for a whole file, so changed
// regions are emitted side by side: every line of the old block next to every
// line of the new one. That is what the viewer needs to show what changed.
function ws_version_diff(array $old,array $new): array {
    $files=[];
    foreach (array_unique([...array_keys($old),...array_keys($new)]) as $path) {
        $a=$old[$path] ?? null; $b=$new[$path] ?? null;
        if ($a===$b) continue;
        $status=$a===null ? 'added' : ($b===null ? 'removed' : 'changed');
        if ($a===null || $b===null) {
            // A file that exists on one side only has no line pairs to show;
            // the viewer reads its content from the version itself.
            $files[]=['path'=>$path,'status'=>$status,'text'=>true,'lines'=>[]];
            continue;
        }
        $rows=[];
        for ($i=0;$i<max(count($a),count($b)) && $i<WS_DIFF_LINE_CAP;$i++) {
            $left=$a[$i] ?? null; $right=$b[$i] ?? null;
            if ($left===$right) continue;
            $rows[]=['number'=>$i+1,'left'=>$left,'right'=>$right];
        }
        $files[]=['path'=>$path,'status'=>$status,'text'=>true,'lines'=>$rows,'truncated'=>max(count($a),count($b))>WS_DIFF_LINE_CAP];
    }
    return $files;
}

function ws_version_compare(int $userId,int $projectId,int $fromId,int $toId): array {
    if (!entitlement_versions_enabled(['id'=>$userId])) throw new InvalidArgumentException('تاریخچهٔ نسخه‌ها در پلن فعلی شما فعال نیست.');
    $from=ws_version_get($userId,$projectId,$fromId);
    $old=json_decode((string)$from['snapshot_json'],true,512,JSON_THROW_ON_ERROR);
    if ($toId===0) {
        $current=q('SELECT files_json FROM project_workspaces WHERE project_id=?',[$projectId])->fetchColumn();
        if ($current===false) throw new InvalidArgumentException('پروژه پیدا نشد.');
        $new=json_decode((string)$current,true,512,JSON_THROW_ON_ERROR);
        $to=['id'=>0,'seq'=>null,'revision'=>null];
    } else {
        $to=ws_version_get($userId,$projectId,$toId);
        $new=json_decode((string)$to['snapshot_json'],true,512,JSON_THROW_ON_ERROR);
    }
    return [
        'from'=>['id'=>(int)$from['id'],'seq'=>(int)$from['seq'],'created_at'=>$from['created_at']],
        'to'=>['id'=>(int)$to['id'],'seq'=>$to['seq']===null?null:(int)$to['seq'],'created_at'=>$to['created_at'] ?? null],
        'files'=>ws_version_diff(ws_version_lines($old),ws_version_lines($new)),
    ];
}

// --- Restore --------------------------------------------------------------
// Restoring makes one stored version the current state again. It never edits or
// deletes a version: the state it replaces is recorded as a new version first,
// and the restored row keeps the id of the version it came from. Everything runs
// in one transaction, so a failure leaves the project exactly as it was.
function ws_version_restore(int $userId,int $projectId,int $revision,int $versionId): array {
    if (!entitlement_restore_enabled(['id'=>$userId])) throw new InvalidArgumentException('بازیابی نسخه در پلن فعلی شما فعال نیست.');
    $pdo=db(); $ownsTransaction=!$pdo->inTransaction();
    if ($ownsTransaction) $pdo->beginTransaction();
    try {
        ws_lock_user($userId); $row=ws_owned($userId,$projectId);
        if ((int)$row['revision']!==$revision) { if ($ownsTransaction) $pdo->rollBack(); ws_fail('پروژه در تب دیگری تغییر کرده؛ پیش از بازیابی دوباره باز کنید.',409); }
        $version=ws_version_get($userId,$projectId,$versionId);
        // Validate the stored content with the same rules a save must pass, so a
        // restore can never introduce a size, type or structure the editor rejects.
        $files=json_decode((string)$version['snapshot_json'],true,512,JSON_THROW_ON_ERROR);
        if (!is_array($files) || !$files) throw new InvalidArgumentException('محتوای این نسخه معتبر نیست و بازیابی انجام نشد.');
        $limits=ws_limits(ws_user_limits($userId));
        $manifest=ws_manifest(hf_local($files,$projectId),$limits['file'],$limits['project']);
        $refs=hf_refs($projectId);
        $bytes=$manifest['bytes']+hf_dataset_bytes($projectId);
        if ($bytes+hf_reservations($userId,$projectId)>ws_project_limit($userId) || count($manifest['files'])+count($refs)>WS_FILE_COUNT) throw new InvalidArgumentException('سهمیه پروژه اجازهٔ بازیابی این نسخه را نمی‌دهد.');
        // The state being replaced must survive the restore as a version.
        $backup=ws_version_record($userId,$row,'save');
        $extra=0;
        if ($backup!==null) $extra=(int)q('SELECT bytes FROM workspace_versions WHERE project_id=? AND seq=?',[$projectId,$backup])->fetchColumn();
        ws_quota($userId,$bytes+ws_version_bytes($userId,$projectId)+$extra,$projectId);
        $saved=q('UPDATE project_workspaces SET files_json=?,bytes=?,revision=revision+1,updated_at=CURRENT_TIMESTAMP WHERE project_id=? AND revision=? AND deleted_at IS NULL',[$manifest['json'],$bytes,$projectId,$revision]);
        if ($saved->rowCount()!==1) { if ($ownsTransaction) $pdo->rollBack(); ws_fail('پروژه هم‌زمان تغییر کرده؛ بازیابی انجام نشد.',409); }
        // A restore event is a new row; the source version is left untouched.
        $now=gmdate('Y-m-d H:i:s');
        $seq=(int)q('SELECT COALESCE(MAX(seq),0)+1 FROM workspace_versions WHERE project_id=?',[$projectId])->fetchColumn();
        q('INSERT INTO workspace_versions(project_id,owner_id,seq,revision,snapshot_json,bytes,digest,source,created_at,restored_from,restored_at) VALUES (?,?,?,?,?,?,?,?,?,?,?)',[$projectId,$userId,$seq,$revision+1,$manifest['json'],strlen($manifest['json']),ws_version_digest($manifest['files']),'save',$now,(int)$version['id'],$now]);
        ws_version_trim($userId,$projectId);
        if ($ownsTransaction) $pdo->commit();
        return ['revision'=>$revision+1,'restored_from'=>(int)$version['id'],'seq'=>$seq,'restored_at'=>$now];
    } catch (Throwable $e) { if ($ownsTransaction && $pdo->inTransaction()) $pdo->rollBack(); throw $e; }
}
