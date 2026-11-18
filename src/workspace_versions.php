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
    return q('SELECT id,project_id,owner_id,seq,revision,bytes,source,created_at FROM workspace_versions WHERE owner_id=? AND project_id=? ORDER BY seq DESC LIMIT 200',[$userId,$projectId])->fetchAll();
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
    return ['id'=>(int)$row['id'],'seq'=>(int)$row['seq'],'revision'=>(int)$row['revision'],'source'=>$row['source'],'created_at'=>$row['created_at'],'bytes'=>(int)$row['bytes'],'current'=>$isCurrent,'files'=>$view,'policy'=>$policy];
}
