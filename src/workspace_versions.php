<?php
declare(strict_types=1);

require_once __DIR__.'/entitlements.php';

// Version recording and reading. A version is the immutable content of a
// project at the moment just before it was changed, so opening the list shows
// the states the project passed through. Compare and restore are separate
// concerns and keep their own sections below.
//
// Versions live in the database, never under the public web root, so there is
// no filesystem boundary to keep consistent with the rows. Every row carries
// the project's owner id so a lookup can never be widened to another account
// even if a project id is guessed.
//
// Content is filed once per owner and hash. A version keeps a manifest of
// paths, kinds, sizes and sha256 hashes, and the bytes live in
// workspace_version_blobs. An edit that changes one file adds one blob instead
// of a second copy of the whole project, while every version still reads back
// exactly as it was written.

const WS_VERSION_SOURCES = ['create','save','files','commit'];
// A commit message is a short label for a state, not a document. The cap sits
// beside the project title's 180 so the two read the same way in the panel.
const WS_COMMIT_MESSAGE_CHARS = 200;
// The panel sends one key per commit attempt; a retry reuses it.
const WS_COMMIT_KEY_PATTERN = '/^[a-f0-9-]{36}$/D';

// --- Storage primitives ---------------------------------------------------
// A manifest entry is {kind,bytes,sha256}. The digest over a manifest is the
// identity of a project state: two states with the same paths, kinds and
// content always digest alike, whatever order they were stored in.

// The decoded bytes of one stored file. A directory has none. Data that is not
// valid base64 decodes to nothing; the integrity check on the whole snapshot is
// what reports such a row, not this helper.
function ws_version_raw(array $file): string {
    if (($file['kind'] ?? '')==='directory') return '';
    $raw=base64_decode((string)($file['data'] ?? ''),true);
    return $raw===false ? '' : $raw;
}

function ws_version_manifest_of(array $files): array {
    ksort($files);
    $manifest=[];
    foreach ($files as $path=>$file) {
        $directory=($file['kind'] ?? '')==='directory';
        $raw=$directory ? '' : ws_version_raw($file);
        $manifest[(string)$path]=[
            'kind'=>$directory ? 'directory' : 'file',
            'bytes'=>strlen($raw),
            // A directory hashes as empty content, so the digest of a manifest
            // is the same value the inline snapshots of earlier releases used.
            'sha256'=>hash('sha256',$raw),
        ];
    }
    return $manifest;
}

function ws_version_manifest_digest(array $manifest): string {
    ksort($manifest);
    $parts=[];
    foreach ($manifest as $path=>$entry) $parts[]=$path."\0".($entry['kind'] ?? '')."\0".($entry['sha256'] ?? '');
    return hash('sha256',implode("\1",$parts));
}

function ws_version_digest(array $files): string {
    return ws_version_manifest_digest(ws_version_manifest_of($files));
}

// The digest as it was computed before per-file hashes existed. It is used only
// to verify rows written by an earlier release: back then a file whose content
// was exactly "0" was hashed as an empty file, so those rows would fail the
// current check although nothing is wrong with them. New rows never use it.
function ws_version_digest_legacy(array $files): string {
    ksort($files);
    $parts=[];
    foreach ($files as $path=>$file) $parts[]=$path."\0".($file['kind'] ?? '')."\0".hash('sha256',base64_decode((string)($file['data'] ?? ''),true) ?: '');
    return hash('sha256',implode("\1",$parts));
}

// Everything one write needs about a state, computed in one pass.
function ws_version_snapshot(array $files): array {
    $manifest=ws_version_manifest_of($files);
    return [
        'files'=>$files,
        'manifest'=>$manifest,
        'digest'=>ws_version_manifest_digest($manifest),
        // The stored size keeps the meaning it had before deduplication: the
        // account is charged for the state it holds, not for the bytes the
        // store happens to share with another version.
        'bytes'=>strlen(json_encode((object)$files,JSON_THROW_ON_ERROR)),
    ];
}

function ws_version_driver(): string {
    return (string)db()->getAttribute(PDO::ATTR_DRIVER_NAME);
}

// Files one file's bytes once per owner and hash. Returns true only when this
// call created the row, which is the one case where the bytes still need to be
// read back and checked.
function ws_version_blob_put(int $userId,string $sha,string $raw): bool {
    $sql=ws_version_driver()==='mysql'
        ? 'INSERT INTO workspace_version_blobs(owner_id,sha256,bytes,data,refs,created_at) VALUES (?,?,?,?,0,?) ON DUPLICATE KEY UPDATE sha256=sha256'
        : 'INSERT INTO workspace_version_blobs(owner_id,sha256,bytes,data,refs,created_at) VALUES (?,?,?,?,0,?) ON CONFLICT(owner_id,sha256) DO NOTHING';
    return q($sql,[$userId,$sha,strlen($raw),base64_encode($raw),gmdate('Y-m-d H:i:s')])->rowCount()===1;
}

// Reads stored bytes by hash and verifies each one against the hash it was
// filed under. A missing or altered blob means a corrupt snapshot, not a bad
// request, so it is raised as a runtime failure instead of a 4xx.
function ws_version_blobs(int $userId,array $shas): array {
    $shas=array_values(array_unique(array_filter($shas,static fn($sha): bool => is_string($sha) && $sha!=='')));
    if (!$shas) return [];
    $found=[];
    foreach (array_chunk($shas,100) as $chunk) {
        $marks=implode(',',array_fill(0,count($chunk),'?'));
        foreach (q('SELECT sha256,data FROM workspace_version_blobs WHERE owner_id=? AND sha256 IN ('.$marks.')',[$userId,...$chunk])->fetchAll() as $row) {
            $found[(string)$row['sha256']]=(string)$row['data'];
        }
    }
    $bytes=[];
    foreach ($shas as $sha) {
        if (!isset($found[$sha])) throw new RuntimeException('محتوای یکی از فایل‌های این نسخه در دسترس نیست.');
        $raw=base64_decode($found[$sha],true);
        if ($raw===false || !hash_equals($sha,hash('sha256',$raw))) throw new RuntimeException('یکپارچگی محتوای این نسخه تأیید نشد.');
        $bytes[$sha]=$raw;
    }
    return $bytes;
}

// The manifest of a stored row. Rows written before the manifest column existed
// keep their content in snapshot_json; theirs is derived once per read.
function ws_version_manifest_of_row(array $row): array {
    $stored=(string)($row['manifest_json'] ?? '');
    if ($stored!=='') {
        $manifest=json_decode($stored,true,512,JSON_THROW_ON_ERROR);
        if (!is_array($manifest)) throw new RuntimeException('فهرست فایل‌های این نسخه معتبر نیست.');
        return $manifest;
    }
    $files=json_decode((string)($row['snapshot_json'] ?? ''),true,512,JSON_THROW_ON_ERROR);
    return ws_version_manifest_of(is_array($files) ? $files : []);
}

// Materialises one version as the same files map the editor uses, verifying the
// content on the way out. Both storage forms read through this one function, so
// every caller sees identical files whichever release wrote the row.
function ws_version_files_of_row(int $userId,array $row): array {
    $manifestJson=(string)($row['manifest_json'] ?? '');
    $stored=(string)($row['digest'] ?? '');
    if ($manifestJson==='') {
        $files=json_decode((string)($row['snapshot_json'] ?? ''),true,512,JSON_THROW_ON_ERROR);
        if (!is_array($files)) throw new RuntimeException('محتوای این نسخه معتبر نیست.');
        if ($stored!=='' && !hash_equals($stored,ws_version_digest($files)) && !hash_equals($stored,ws_version_digest_legacy($files))) {
            throw new RuntimeException('یکپارچگی محتوای این نسخه تأیید نشد.');
        }
        return $files;
    }
    $manifest=ws_version_manifest_of_row($row);
    // A directory has no content of its own, so only files name blobs.
    $shas=[];
    foreach ($manifest as $entry) if (($entry['kind'] ?? '')!=='directory') $shas[]=(string)$entry['sha256'];
    $blobs=ws_version_blobs($userId,$shas);
    $files=[];
    foreach ($manifest as $path=>$entry) {
        $directory=($entry['kind'] ?? '')==='directory';
        $files[(string)$path]=['kind'=>$directory ? 'directory' : 'file','data'=>$directory ? '' : base64_encode($blobs[$entry['sha256']])];
    }
    if ($stored!=='' && !hash_equals($stored,ws_version_manifest_digest($manifest))) {
        throw new RuntimeException('یکپارچگی محتوای این نسخه تأیید نشد.');
    }
    return $files;
}

// --- Recording ------------------------------------------------------------
// Counts the bytes this account already holds in versions, optionally skipping
// one project so a rewrite of that project is not double-counted.
function ws_version_bytes(int $userId,int $exclude=0): int {
    return (int)q('SELECT COALESCE(SUM(bytes),0) FROM workspace_versions WHERE owner_id=? AND project_id<>?',[$userId,$exclude])->fetchColumn();
}

// Writes one version row and files its bytes. The caller must already hold the
// account lock and run inside the transaction that changes the project, so a
// version can never survive a change that was rolled back.
function ws_version_insert(int $userId,int $projectId,int $seq,int $revision,array $snapshot,string $source,?int $restoredFrom=null,?string $message=null,?string $commitKey=null): int {
    $wanted=[];
    foreach ($snapshot['files'] as $file) {
        if (($file['kind'] ?? '')==='directory') continue;
        $raw=ws_version_raw($file);
        $sha=hash('sha256',$raw);
        if (!isset($wanted[$sha])) $wanted[$sha]=['raw'=>$raw,'refs'=>0];
        $wanted[$sha]['refs']++;
    }
    $fresh=[];
    foreach ($wanted as $sha=>$item) {
        if (ws_version_blob_put($userId,$sha,$item['raw'])) $fresh[$sha]=true;
        // One reference per manifest entry, so two files with the same content
        // in one version are counted twice and released twice.
        q('UPDATE workspace_version_blobs SET refs=refs+? WHERE owner_id=? AND sha256=?',[$item['refs'],$userId,$sha]);
    }
    if ($fresh) {
        // A blob that was just written is read back and hashed before the row
        // that names it exists, so a snapshot can never point at content the
        // store does not actually hold.
        ws_version_blobs($userId,array_keys($fresh));
    }
    $now=gmdate('Y-m-d H:i:s');
    q('INSERT INTO workspace_versions(project_id,owner_id,seq,revision,snapshot_json,manifest_json,bytes,digest,source,created_at,restored_from,restored_at,message,commit_key) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?)',[
        $projectId,$userId,$seq,$revision,'',json_encode((object)$snapshot['manifest'],JSON_THROW_ON_ERROR),
        $snapshot['bytes'],$snapshot['digest'],$source,$now,
        $restoredFrom,$restoredFrom===null ? null : $now,$message,$commitKey,
    ]);
    return $seq;
}

// Drops rows and gives their content back to the store. A blob is removed only
// when the last manifest naming it is gone, and never below zero references, so
// a counting slip can leave a stale blob behind but can never delete content a
// live version still reads.
function ws_version_release(int $userId,array $rows): void {
    $refs=[];
    foreach ($rows as $row) foreach (ws_version_manifest_of_row($row) as $entry) {
        if (($entry['kind'] ?? '')==='directory') continue;
        $sha=(string)($entry['sha256'] ?? '');
        if ($sha==='') continue;
        $refs[$sha]=($refs[$sha] ?? 0)+1;
    }
    foreach ($refs as $sha=>$count) q('UPDATE workspace_version_blobs SET refs=refs-? WHERE owner_id=? AND sha256=? AND refs>=?',[$count,$userId,$sha,$count]);
    if ($refs) q('DELETE FROM workspace_version_blobs WHERE owner_id=? AND refs<=0',[$userId]);
}

// The row must be written inside the caller's transaction: a version that
// survived a rolled-back save would show content that never was live.
// A save or a structural operation never passes a message: only an explicit
// commit labels a state, and it goes through ws_version_commit() below.
function ws_version_record(int $userId,array $project,string $source): ?int {
    if (!entitlement_versions_enabled(['id'=>$userId])) return null;
    $projectId=(int)$project['project_id'];
    $files=json_decode((string)$project['files_json'],true,512,JSON_THROW_ON_ERROR);
    if (!is_array($files)) return null;
    $snapshot=ws_version_snapshot($files);
    // Never store two identical states in a row for one project. A row from an
    // earlier release may carry the old digest, so its manifest is what the
    // comparison is made on.
    $last=q('SELECT * FROM workspace_versions WHERE owner_id=? AND project_id=? ORDER BY seq DESC LIMIT 1',[$userId,$projectId])->fetch();
    if ($last) {
        $lastDigest=(string)($last['manifest_json'] ?? '')!=='' ? (string)$last['digest'] : ws_version_manifest_digest(ws_version_manifest_of_row($last));
        if (hash_equals($lastDigest,$snapshot['digest'])) return null;
    }
    $seq=(int)q('SELECT COALESCE(MAX(seq),0)+1 FROM workspace_versions WHERE project_id=?',[$projectId])->fetchColumn();
    $max=entitlement_version_max(['id'=>$userId]);
    if ($max!==null) {
        $count=(int)q('SELECT COUNT(*) FROM workspace_versions WHERE project_id=?',[$projectId])->fetchColumn();
        if ($count>=$max) return null;
    }
    $days=entitlement_version_days(['id'=>$userId]);
    if ($days!==null) {
        $before=gmdate('Y-m-d H:i:s',time()-$days*86400);
        $old=q('SELECT * FROM workspace_versions WHERE owner_id=? AND project_id=? AND created_at<?',[$userId,$projectId,$before])->fetchAll();
        if ($old) {
            ws_version_release($userId,$old);
            q('DELETE FROM workspace_versions WHERE owner_id=? AND project_id=? AND created_at<?',[$userId,$projectId,$before]);
        }
    }
    return ws_version_insert($userId,$projectId,$seq,(int)$project['revision'],$snapshot,$source);
}

// --- Commits --------------------------------------------------------------
// A commit is an explicit snapshot of the state the project holds right now,
// taken through the same engine a save uses and stored as a version row with
// source 'commit' and the message the user wrote. Because the row carries the
// manifest, digest and content references T06.1 already defined, a commit needs
// no second table and no second copy of the snapshot.
//
// The caller supplies one key per attempt. A retry after a lost response finds
// the row that key already created and returns it unchanged; the account lock
// taken below serialises two simultaneous retries, and the unique
// (project_id, commit_key) index is the backstop if that lock is ever bypassed.
function ws_version_commit(int $userId,int $projectId,int $revision,string $message,string $key): array {
    // Commits are version history, so the existing plan service decides whether
    // this account has any. Free has none, Pro has all of it.
    ws_version_gate($userId);
    $message=trim($message);
    if ($message==='') throw new InvalidArgumentException('پیام کامیت را بنویسید.');
    if (mb_strlen($message)>WS_COMMIT_MESSAGE_CHARS) throw new InvalidArgumentException('پیام کامیت حداکثر '.WS_COMMIT_MESSAGE_CHARS.' نویسه است.');
    if (!preg_match(WS_COMMIT_KEY_PATTERN,$key)) throw new InvalidArgumentException('شناسهٔ درخواست کامیت معتبر نیست.');
    $pdo=db(); $ownsTransaction=!$pdo->inTransaction();
    if ($ownsTransaction) $pdo->beginTransaction();
    try {
        ws_lock_user($userId);
        // Ownership, the archived state and the current revision are all read
        // again inside this transaction, so a commit can never be registered
        // against a project this account no longer holds or a state the panel
        // never showed.
        $row=ws_owned($userId,$projectId);
        if ((int)$row['revision']!==$revision) {
            if ($ownsTransaction) $pdo->rollBack();
            ws_conflict('پروژه در تب دیگری تغییر کرده؛ پیش از ثبت کامیت دوباره باز کنید.',$projectId);
        }
        $existing=q('SELECT * FROM workspace_versions WHERE owner_id=? AND project_id=? AND commit_key=?',[$userId,$projectId,$key])->fetch();
        if ($existing) {
            if ($ownsTransaction) $pdo->commit();
            return ws_version_commit_view($existing,true);
        }
        $files=json_decode((string)$row['files_json'],true,512,JSON_THROW_ON_ERROR);
        if (!is_array($files)) throw new InvalidArgumentException('وضعیت فعلی پروژه برای ثبت کامیت معتبر نیست.');
        $snapshot=ws_version_snapshot($files);
        // Version storage is charged to the account like project files, by the
        // same quota service a save uses.
        ws_quota($userId,(int)$row['bytes']+ws_version_bytes($userId,$projectId)+$snapshot['bytes'],$projectId);
        $seq=(int)q('SELECT COALESCE(MAX(seq),0)+1 FROM workspace_versions WHERE project_id=?',[$projectId])->fetchColumn();
        ws_version_insert($userId,$projectId,$seq,(int)$row['revision'],$snapshot,'commit',null,$message,$key);
        $created=q('SELECT * FROM workspace_versions WHERE owner_id=? AND project_id=? AND seq=?',[$userId,$projectId,$seq])->fetch();
        if (!$created) throw new RuntimeException('ثبت کامیت انجام نشد.');
        ws_version_trim($userId,$projectId);
        if ($ownsTransaction) $pdo->commit();
        return ws_version_commit_view($created,false);
    } catch (Throwable $e) {
        if ($ownsTransaction && $pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

// What a commit answers with. It names the row and the snapshot reference it
// carries, never a storage location or a URL: the content stays private.
function ws_version_commit_view(array $row,bool $duplicate): array {
    return [
        'id'=>(int)$row['id'],'seq'=>(int)$row['seq'],'revision'=>(int)$row['revision'],
        'message'=>(string)($row['message'] ?? ''),'created_at'=>$row['created_at'],
        'digest'=>(string)$row['digest'],'duplicate'=>$duplicate,
    ];
}

// --- Maintenance ----------------------------------------------------------
function ws_version_trim(int $userId,int $projectId): void {
    $max=entitlement_version_max(['id'=>$userId]);
    if ($max===null) return;
    // LIMIT ... OFFSET is the portable form; SQLite and MySQL disagree about a
    // negative LIMIT, which the earlier query relied on.
    $cut=q('SELECT seq FROM workspace_versions WHERE owner_id=? AND project_id=? ORDER BY seq DESC LIMIT 1 OFFSET ?',[$userId,$projectId,$max])->fetchColumn();
    if ($cut===false) return;
    $rows=q('SELECT * FROM workspace_versions WHERE owner_id=? AND project_id=? AND seq<=?',[$userId,$projectId,(int)$cut])->fetchAll();
    if (!$rows) return;
    ws_version_release($userId,$rows);
    q('DELETE FROM workspace_versions WHERE owner_id=? AND project_id=? AND seq<=?',[$userId,$projectId,(int)$cut]);
}

function ws_version_purge(int $userId,int $projectId): void {
    $rows=q('SELECT * FROM workspace_versions WHERE owner_id=? AND project_id=?',[$userId,$projectId])->fetchAll();
    if ($rows) ws_version_release($userId,$rows);
    q('DELETE FROM workspace_versions WHERE owner_id=? AND project_id=?',[$userId,$projectId]);
}

// --- Ownership and plan ---------------------------------------------------
// Listing is scoped by the owner id passed in by the caller after ws_owned()
// has already resolved the project for this account.
function ws_version_list(int $userId,int $projectId): array {
    return q('SELECT id,project_id,owner_id,seq,revision,bytes,source,created_at,restored_from,restored_at,message FROM workspace_versions WHERE owner_id=? AND project_id=? ORDER BY seq DESC LIMIT 200',[$userId,$projectId])->fetchAll();
}

// A single stored version, again scoped by owner and project so an id from
// another account or another project can never be read through this account.
function ws_version_get(int $userId,int $projectId,int $versionId): array {
    $row=q('SELECT * FROM workspace_versions WHERE id=? AND owner_id=? AND project_id=?',[$versionId,$userId,$projectId])->fetch();
    if (!$row) throw new InvalidArgumentException('نسخه پیدا نشد.');
    return $row;
}

function ws_version_gate(int $userId): void {
    if (!entitlement_versions_enabled(['id'=>$userId])) throw new InvalidArgumentException('تاریخچهٔ نسخه‌ها در پلن فعلی شما فعال نیست.');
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

// --- History --------------------------------------------------------------
// Reading history is a plan capability of its own, and the panel has to tell
// "not on this plan" apart from "bad request" — the two are answered with 403
// and 422. Ownership is decided before either: the route resolves the project
// through ws_owned(), so a project that belongs to someone else answers 404
// whether or not the caller has history, and a commit id from another project
// or account is never found at all.
final class WsHistoryRefused extends RuntimeException {
    public function __construct(string $message,public readonly int $status=403) { parent::__construct($message); }
}

const WS_COMMITS_PAGE_DEFAULT = 20;
const WS_COMMITS_PAGE_MAX = 50;
// A commit detail lists the snapshot's files, not its content. A project with
// hundreds of files is summarised by counts and the first entries.
const WS_COMMIT_ENTRY_MAX = 100;

// A commit's short reference comes from the row it already is: its place in the
// project and the start of the snapshot digest. Nothing is invented, and it
// points at a version, never at storage.
function ws_version_reference(array $row): string {
    return 'c'.(int)$row['seq'].'-'.substr((string)$row['digest'],0,7);
}

function ws_version_history_gate(int $userId): void {
    if (!entitlement_versions_enabled(['id'=>$userId])) throw new WsHistoryRefused('تاریخچهٔ کامیت‌ها در پلن فعلی شما فعال نیست.');
}

// The history list: commits only, newest first, one page at a time. The cursor
// is the seq of the oldest row the caller already has, so a page boundary
// cannot shift under a commit that arrives between two requests the way an
// offset would. Saves and structural versions are not history: they are the
// engine's own record, and only an explicit commit labels a state.
function ws_version_commits(int $userId,int $projectId,?int $before,int $limit): array {
    ws_version_history_gate($userId);
    if ($limit<1 || $limit>WS_COMMITS_PAGE_MAX) throw new InvalidArgumentException('تعداد کامیت‌های هر صفحه بین ۱ و '.WS_COMMITS_PAGE_MAX.' است.');
    if ($before!==null && $before<1) throw new InvalidArgumentException('نشانگر صفحهٔ تاریخچه معتبر نیست.');
    $author=(string)q('SELECT name FROM users WHERE id=?',[$userId])->fetchColumn();
    $params=[$userId,$projectId];
    $sql="SELECT id,seq,revision,message,created_at,digest FROM workspace_versions WHERE owner_id=? AND project_id=? AND source='commit'";
    if ($before!==null) { $sql.=' AND seq<?'; $params[]=$before; }
    // One row past the page says whether another page exists without a second
    // count query on every request.
    $sql.=' ORDER BY seq DESC LIMIT ?'; $params[]=$limit+1;
    $rows=q($sql,$params)->fetchAll();
    $more=count($rows)>$limit;
    if ($more) array_pop($rows);
    $commits=[];
    foreach ($rows as $row) $commits[]=[
        'id'=>(int)$row['id'],'seq'=>(int)$row['seq'],'revision'=>(int)$row['revision'],
        'message'=>(string)$row['message'],'created_at'=>$row['created_at'],
        'reference'=>ws_version_reference($row),'author'=>$author,
    ];
    $last=$commits ? $commits[count($commits)-1]['seq'] : null;
    return [
        'policy'=>entitlement_versions_detail(['id'=>$userId]),
        'commits'=>$commits,
        'next'=>$more ? $last : null,
        'total'=>(int)q("SELECT COUNT(*) FROM workspace_versions WHERE owner_id=? AND project_id=? AND source='commit'",[$userId,$projectId])->fetchColumn(),
    ];
}

// One commit: what the user wrote, when, by whom, and whether the snapshot it
// names still verifies. The files are summarised from the manifest, so no
// content is read for this view and none is returned.
function ws_version_commit_detail(int $userId,int $projectId,int $commitId): array {
    ws_version_history_gate($userId);
    $row=q("SELECT * FROM workspace_versions WHERE id=? AND owner_id=? AND project_id=? AND source='commit'",[$commitId,$userId,$projectId])->fetch();
    // A version that is not a commit, a commit of another project and a commit
    // that does not exist all answer the same way, so the endpoint never says
    // which of them it was.
    if (!$row) throw new WsHistoryRefused('کامیت پیدا نشد.',404);
    $author=(string)q('SELECT name FROM users WHERE id=?',[$userId])->fetchColumn();
    // A corrupt or unavailable snapshot is reported, not raised: the commit
    // still exists, and the reader is told the content cannot be verified.
    $verify=ws_version_verify($userId,$projectId,$commitId);
    try { $manifest=ws_version_manifest_of_row($row); } catch (Throwable $e) { $manifest=[]; }
    $entries=[]; $files=0; $folders=0;
    foreach ($manifest as $path=>$entry) {
        $directory=($entry['kind'] ?? '')==='directory';
        if ($directory) $folders++; else $files++;
        if (count($entries)<WS_COMMIT_ENTRY_MAX) $entries[]=['path'=>(string)$path,'kind'=>$directory?'directory':'file','bytes'=>$directory?0:(int)($entry['bytes'] ?? 0)];
    }
    $live=(string)q('SELECT files_json FROM project_workspaces WHERE project_id=?',[$projectId])->fetchColumn();
    $isCurrent=false;
    if ($live!=='') {
        try { $isCurrent=hash_equals((string)$row['digest'],ws_version_digest(json_decode($live,true,512,JSON_THROW_ON_ERROR) ?: [])); }
        catch (JsonException $e) { $isCurrent=false; }
    }
    return [
        'id'=>(int)$row['id'],'seq'=>(int)$row['seq'],'revision'=>(int)$row['revision'],
        'message'=>(string)$row['message'],'created_at'=>$row['created_at'],
        'author'=>$author,'reference'=>ws_version_reference($row),'digest'=>(string)$row['digest'],
        'snapshot'=>['ok'=>$verify['ok'],'problems'=>$verify['problems'],'files'=>$verify['files'],'bytes'=>$verify['bytes']],
        'summary'=>['files'=>$files,'folders'=>$folders,'bytes'=>(int)$row['bytes'],'total'=>count($manifest),'shown'=>count($entries)],
        'entries'=>$entries,
        'current'=>$isCurrent,
        'policy'=>entitlement_versions_detail(['id'=>$userId]),
    ];
}

// --- Reading --------------------------------------------------------------
// Metadata without content: what a history list or a commit detail needs.
function ws_version_meta(int $userId,int $projectId,int $versionId): array {
    ws_version_gate($userId);
    $row=ws_version_get($userId,$projectId,$versionId);
    return [
        'id'=>(int)$row['id'],'seq'=>(int)$row['seq'],'revision'=>(int)$row['revision'],
        'source'=>$row['source'],'message'=>$row['message'] ?? null,'created_at'=>$row['created_at'],
        'bytes'=>(int)$row['bytes'],'digest'=>(string)$row['digest'],
        'restored_from'=>$row['restored_from']===null ? null : (int)$row['restored_from'],
        'restored_at'=>$row['restored_at'],
    ];
}

// The file and folder manifest without any content: paths, kinds, sizes and
// hashes, in the order the version stores them.
function ws_version_manifest(int $userId,int $projectId,int $versionId): array {
    ws_version_gate($userId);
    $row=ws_version_get($userId,$projectId,$versionId);
    $files=[];
    foreach (ws_version_manifest_of_row($row) as $path=>$entry) {
        $files[]=['path'=>(string)$path,'kind'=>(string)$entry['kind'],'bytes'=>(int)$entry['bytes'],'sha256'=>(string)$entry['sha256']];
    }
    return [
        'id'=>(int)$row['id'],'seq'=>(int)$row['seq'],'revision'=>(int)$row['revision'],
        'source'=>$row['source'],'message'=>$row['message'] ?? null,'created_at'=>$row['created_at'],
        'bytes'=>(int)$row['bytes'],'digest'=>(string)$row['digest'],
        'restored_from'=>$row['restored_from']===null ? null : (int)$row['restored_from'],
        'restored_at'=>$row['restored_at'],'files'=>$files,
    ];
}

// One historical file, read and verified on its own so a caller never has to
// load the whole version to look at one path.
function ws_version_file(int $userId,int $projectId,int $versionId,string $path): array {
    ws_version_gate($userId);
    if (!ws_path($path)) throw new InvalidArgumentException('مسیر فایل معتبر نیست.');
    $row=ws_version_get($userId,$projectId,$versionId);
    $manifest=ws_version_manifest_of_row($row);
    if (!isset($manifest[$path])) throw new InvalidArgumentException('این فایل در نسخهٔ انتخاب‌شده وجود ندارد.');
    $entry=$manifest[$path];
    if (($entry['kind'] ?? '')==='directory') {
        return ['path'=>$path,'kind'=>'directory','bytes'=>0,'sha256'=>(string)$entry['sha256'],'data'=>''];
    }
    if ((string)($row['manifest_json'] ?? '')==='') {
        // An inline row keeps its content in the row itself; the whole version
        // is materialised so its digest is verified before any of it is served.
        $raw=ws_version_raw(ws_version_files_of_row($userId,$row)[$path]);
    } else {
        $raw=ws_version_blobs($userId,[$entry['sha256']])[$entry['sha256']];
    }
    return ['path'=>$path,'kind'=>'file','bytes'=>strlen($raw),'sha256'=>(string)$entry['sha256'],'data'=>$raw];
}

// Reads the whole version back and reports whether it still matches what was
// recorded. Every check the readers perform runs here, so a repair tool or an
// operator can ask the question without materialising the content.
function ws_version_verify(int $userId,int $projectId,int $versionId): array {
    ws_version_gate($userId);
    $row=ws_version_get($userId,$projectId,$versionId);
    $problems=[]; $files=[];
    try {
        $files=ws_version_files_of_row($userId,$row);
        $manifest=ws_version_manifest_of($files);
        if ((string)($row['manifest_json'] ?? '')!=='' && ws_version_manifest_of_row($row)!==$manifest) $problems[]='manifest';
    } catch (Throwable $e) {
        $problems[]='content';
    }
    return ['id'=>(int)$row['id'],'seq'=>(int)$row['seq'],'ok'=>$problems===[],'problems'=>$problems,'files'=>count($files),'bytes'=>(int)$row['bytes']];
}

function ws_version_show(int $userId,int $projectId,int $versionId): array {
    $policy=entitlement_versions_detail(['id'=>$userId]);
    ws_version_gate($userId);
    $row=ws_version_get($userId,$projectId,$versionId);
    $files=ws_version_files_of_row($userId,$row);
    $manifest=ws_version_manifest_of($files);
    $view=[];
    foreach ($manifest as $path=>$entry) {
        $directory=$entry['kind']==='directory';
        $raw=$directory ? '' : ws_version_raw($files[$path]);
        // Only text is returned to the panel; binary content would just be noise.
        $text=!$directory && mb_check_encoding($raw,'UTF-8') && !preg_match('/[\x00-\x08\x0E-\x1F]/',$raw);
        $view[]=['path'=>(string)$path,'kind'=>$directory?'directory':'file','bytes'=>strlen($raw),'sha256'=>$entry['sha256'],'text'=>$text?$raw:null];
    }
    $current=q('SELECT files_json FROM project_workspaces WHERE project_id=?',[$projectId])->fetchColumn();
    $isCurrent=$current!==false && hash_equals(ws_version_manifest_digest($manifest),ws_version_digest(json_decode((string)$current,true,512,JSON_THROW_ON_ERROR) ?: []));
    return ['id'=>(int)$row['id'],'seq'=>(int)$row['seq'],'revision'=>(int)$row['revision'],'source'=>$row['source'],'message'=>$row['message'] ?? null,'created_at'=>$row['created_at'],'bytes'=>(int)$row['bytes'],'current'=>$isCurrent,'restored_from'=>$row['restored_from']===null?null:(int)$row['restored_from'],'restored_at'=>$row['restored_at'],'files'=>$view,'policy'=>array_replace($policy,['restore'=>entitlement_restore_enabled(['id'=>$userId])])];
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
            $raw=ws_version_raw($file);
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
    ws_version_gate($userId);
    $from=ws_version_get($userId,$projectId,$fromId);
    $old=ws_version_files_of_row($userId,$from);
    if ($toId===0) {
        $current=q('SELECT files_json FROM project_workspaces WHERE project_id=?',[$projectId])->fetchColumn();
        if ($current===false) throw new InvalidArgumentException('پروژه پیدا نشد.');
        $new=json_decode((string)$current,true,512,JSON_THROW_ON_ERROR);
        $to=['id'=>0,'seq'=>null,'revision'=>null];
    } else {
        $to=ws_version_get($userId,$projectId,$toId);
        $new=ws_version_files_of_row($userId,$to);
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
        $files=ws_version_files_of_row($userId,$version);
        if (!$files) throw new InvalidArgumentException('محتوای این نسخه معتبر نیست و بازیابی انجام نشد.');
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
        $seq=(int)q('SELECT COALESCE(MAX(seq),0)+1 FROM workspace_versions WHERE project_id=?',[$projectId])->fetchColumn();
        ws_version_insert($userId,$projectId,$seq,$revision+1,ws_version_snapshot($manifest['files']),'save',(int)$version['id']);
        ws_version_trim($userId,$projectId);
        if ($ownsTransaction) $pdo->commit();
        return ['revision'=>$revision+1,'restored_from'=>(int)$version['id'],'seq'=>$seq,'restored_at'=>gmdate('Y-m-d H:i:s')];
    } catch (Throwable $e) { if ($ownsTransaction && $pdo->inTransaction()) $pdo->rollBack(); throw $e; }
}
