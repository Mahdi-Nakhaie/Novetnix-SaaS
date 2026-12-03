<?php
declare(strict_types=1);

require_once __DIR__.'/entitlements.php';

// A terminal session groups consecutive commands for one account and one
// project. The session itself never runs anything: every command still goes to
// the isolated runner through ws_run(), so the resource ceilings stay where
// they are already enforced. What the session adds is attribution (whose
// command was it), a per-session command budget, and a state the caller can
// close or that expires when it goes quiet.
//
// A session is addressed by an opaque id, and every lookup is scoped by both
// the owner id and the project id, so a guessed id from another account or
// another project resolves to nothing.

const WS_TERMINAL_IDLE_MINUTES = 30;
// Closed and expired sessions are kept this long so a user who reconnects the
// same day still sees the record, then they are removed. Cleanup runs on the
// same lazy path as expiry and is a plain DELETE, so a retry is harmless.
const WS_TERMINAL_RETENTION_DAYS = 7;

function ws_terminal_id(): string {
    $bytes=random_bytes(16);
    $bytes[6]=chr((ord($bytes[6]) & 0x0f) | 0x40);
    $bytes[8]=chr((ord($bytes[8]) & 0x3f) | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s',str_split(bin2hex($bytes),4));
}

// Expiry is lazy: a session past its idle window is marked expired the next
// time anyone looks at it, so no background job is needed to keep the table
// clean and a stale session never accepts a command.
function ws_terminal_expire(int $userId): void {
    q("UPDATE workspace_terminal_sessions SET state='expired',closed_at=? WHERE owner_id=? AND state='open' AND COALESCE(last_command_at,created_at)<?",[gmdate('Y-m-d H:i:s'),$userId,gmdate('Y-m-d H:i:s',time()-WS_TERMINAL_IDLE_MINUTES*60)]);
    // Sessions that can never accept a command again are removed once they are
    // past retention. Open sessions are never touched, so an active one cannot
    // disappear while its user is typing.
    q("DELETE FROM workspace_terminal_sessions WHERE owner_id=? AND state<>'open' AND COALESCE(closed_at,last_command_at,created_at)<?",[$userId,gmdate('Y-m-d H:i:s',time()-WS_TERMINAL_RETENTION_DAYS*86400)]);
}

function ws_terminal_session(int $userId,int $projectId,string $sessionId): array {
    $row=q('SELECT * FROM workspace_terminal_sessions WHERE id=? AND owner_id=? AND project_id=?',[$sessionId,$userId,$projectId])->fetch();
    if (!$row) throw new InvalidArgumentException('نشست ترمینال پیدا نشد.');
    if ($row['state']==='open' && strtotime((string)($row['last_command_at'] ?? $row['created_at']).' UTC')<time()-WS_TERMINAL_IDLE_MINUTES*60) {
        q("UPDATE workspace_terminal_sessions SET state='expired',closed_at=? WHERE id=? AND owner_id=?",[gmdate('Y-m-d H:i:s'),$sessionId,$userId]);
        $row['state']='expired';
    }
    return $row;
}

// Opening a terminal is also the way back to one. A reload, a reconnect or two
// reconnects racing each other pass the id they remember, and while that session
// is still open the same row comes back instead of a second one being inserted.
// Without this, every page load spent one slot of the plan's session ceiling and
// a user who reloaded twice could be locked out of their own terminal.
function ws_terminal_open(int $userId,int $projectId,int $revision,string $resume=''): array {
    $policy=entitlement_terminal_detail(['id'=>$userId]);
    if (!$policy['enabled']) throw new InvalidArgumentException('ترمینال در پلن فعلی شما فعال نیست.');
    ws_owned($userId,$projectId);
    ws_terminal_expire($userId);
    if ($resume!=='') {
        $row=q('SELECT * FROM workspace_terminal_sessions WHERE id=? AND owner_id=? AND project_id=?',[$resume,$userId,$projectId])->fetch();
        if ($row && $row['state']==='open') return ws_terminal_state($userId,$projectId,(string)$row['id'])+['resumed'=>true];
    }
    $open=(int)q("SELECT COUNT(*) FROM workspace_terminal_sessions WHERE owner_id=? AND state='open'",[$userId])->fetchColumn();
    if ($policy['sessions']>0 && $open>=$policy['sessions']) throw new InvalidArgumentException('سقف نشست‌های باز این پلن تکمیل است؛ یکی از نشست‌های باز را ببندید.');
    $id=ws_terminal_id();
    q("INSERT INTO workspace_terminal_sessions(id,project_id,owner_id,revision,commands,state,created_at) VALUES(?,?,?,?,0,'open',?)",[$id,$projectId,$userId,$revision,gmdate('Y-m-d H:i:s')]);
    return ws_terminal_state($userId,$projectId,$id)+['resumed'=>false];
}

function ws_terminal_state(int $userId,int $projectId,string $sessionId): array {
    // Every terminal request (open, state, close) passes through here, so this
    // is the account's natural heartbeat: idle sessions are expired and old
    // closed ones are removed without a background job. Both steps are plain
    // conditional writes, so running them again is harmless.
    ws_terminal_expire($userId);
    $row=ws_terminal_session($userId,$projectId,$sessionId);
    $policy=entitlement_terminal_detail(['id'=>$userId]);
    $remaining=$policy['commands']>0 ? max(0,$policy['commands']-(int)$row['commands']) : null;
    // The seconds reported here are the ones the sandbox will actually enforce:
    // the plan's execution ceiling, clamped by the same host maximum the runner
    // applies. A value the sandbox does not honour is never shown to the user.
    $seconds=min(WS_EXEC_MAX_SECONDS,max(1,entitlement_quota(entitlement_effective_plan(['id'=>$userId]),'exec_seconds')));
    return ['id'=>$row['id'],'state'=>$row['state'],'commands'=>(int)$row['commands'],'remaining'=>$remaining,'created_at'=>$row['created_at'],'last_command_at'=>$row['last_command_at'],'cwd'=>(string)($row['cwd'] ?? ''),'policy'=>['enabled'=>$policy['enabled'],'full'=>$policy['full'],'seconds'=>$seconds]];
}

// The budget is consumed here, before the command is sent, so a session can
// never exceed its plan ceiling even if the runner is slow or unreachable. The
// session row is returned with the policy so the caller can start the command
// in the directory the session is already in.
function ws_terminal_admit(int $userId,int $projectId,string $sessionId): array {
    $policy=entitlement_terminal_detail(['id'=>$userId]);
    if (!$policy['enabled']) throw new InvalidArgumentException('ترمینال در پلن فعلی شما فعال نیست.');
    $row=ws_terminal_session($userId,$projectId,$sessionId);
    if ($row['state']!=='open') throw new InvalidArgumentException('این نشست ترمینال بسته شده است؛ نشست تازه بسازید.');
    if ($policy['commands']>0 && (int)$row['commands']>=$policy['commands']) throw new InvalidArgumentException('سقف فرمان‌های این نشست تکمیل شده است.');
    return ['policy'=>$policy,'session'=>$row];
}

function ws_terminal_record(int $userId,int $projectId,string $sessionId): void {
    q("UPDATE workspace_terminal_sessions SET commands=commands+1,last_command_at=? WHERE id=? AND owner_id=? AND project_id=?",[gmdate('Y-m-d H:i:s'),$sessionId,$userId,$projectId]);
}

function ws_terminal_close(int $userId,int $projectId,string $sessionId): array {
    ws_terminal_session($userId,$projectId,$sessionId);
    q("UPDATE workspace_terminal_sessions SET state=CASE WHEN state='open' THEN 'closed' ELSE state END,closed_at=COALESCE(closed_at,?) WHERE id=? AND owner_id=? AND project_id=?",[gmdate('Y-m-d H:i:s'),$sessionId,$userId,$projectId]);
    return ws_terminal_state($userId,$projectId,$sessionId);
}

// The sessions this project already has, so a panel that was reloaded can take
// one back instead of starting another. Only the owner's own rows are listed,
// and only for the project in the request: a session id from anywhere else is
// never hinted at.
function ws_terminal_sessions(int $userId,int $projectId): array {
    ws_owned($userId,$projectId);
    ws_terminal_expire($userId);
    $rows=q("SELECT * FROM workspace_terminal_sessions WHERE owner_id=? AND project_id=? ORDER BY state='open' DESC,COALESCE(last_command_at,closed_at,created_at) DESC LIMIT 20",[$userId,$projectId])->fetchAll();
    $sessions=[];
    foreach ($rows as $row) $sessions[]=['id'=>$row['id'],'state'=>$row['state'],'commands'=>(int)$row['commands'],'cwd'=>(string)($row['cwd'] ?? ''),'created_at'=>$row['created_at'],'last_command_at'=>$row['last_command_at']];
    return ['sessions'=>$sessions,'policy'=>entitlement_terminal_detail(['id'=>$userId])];
}

function ws_terminal_purge(int $userId,int $projectId): void {
    q('DELETE FROM workspace_terminal_sessions WHERE owner_id=? AND project_id=?',[$userId,$projectId]);
}

// A directory is real when the project stores it explicitly or when the
// project holds anything inside it: folders created by an upload or by a script
// are not stored as their own manifest rows, and a `cd` into one must still be
// honoured. The project root is always valid.
function ws_terminal_directory(array $files,string $path): bool {
    if ($path==='') return true;
    if (($files[$path]['kind'] ?? '')==='directory') return true;
    foreach ($files as $name=>$file) if (str_starts_with((string)$name,$path.'/')) return true;
    return false;
}

// A settled terminal run carries the directory its `cd` left behind. The value
// is accepted only for a session that belongs to this owner and project, only
// when it is the project root or a directory that exists in the project's own
// file manifest right now, and only when it comes from a run newer than the one
// that last moved the session. A late poll of an older run therefore can never
// move the session backwards, and a crafted value can never point outside the
// project.
function ws_terminal_cwd_apply(int $userId,int $projectId,string $sessionId,string $cwd,int $runId): void {
    $owned=(int)q('SELECT COUNT(*) FROM workspace_terminal_sessions WHERE id=? AND owner_id=? AND project_id=?',[$sessionId,$userId,$projectId])->fetchColumn();
    if ($owned!==1) return;
    $cwd=trim($cwd);
    if ($cwd!=='') {
        $row=q('SELECT files_json FROM project_workspaces WHERE project_id=?',[$projectId])->fetch();
        // A manifest that cannot be read is treated as "no directory": the
        // command still succeeds and the session simply stays at the root.
        $files=$row ? json_decode((string)$row['files_json'],true,512) : null;
        if (!is_array($files) || !ws_terminal_directory($files+hf_refs($projectId),$cwd)) $cwd='';
    }
    q('UPDATE workspace_terminal_sessions SET cwd=?,cwd_run=? WHERE id=? AND owner_id=? AND project_id=? AND (cwd_run IS NULL OR cwd_run<?)',[$cwd,$runId,$sessionId,$userId,$projectId,$runId]);
}
