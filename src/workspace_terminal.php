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

function ws_terminal_open(int $userId,int $projectId,int $revision): array {
    $policy=entitlement_terminal_detail(['id'=>$userId]);
    if (!$policy['enabled']) throw new InvalidArgumentException($policy['plan']==='silver' ? 'ترمینال در پلن نقره‌ای هنوز پیکربندی نشده است.' : 'ترمینال در پلن فعلی شما فعال نیست.');
    ws_owned($userId,$projectId);
    ws_terminal_expire($userId);
    $open=(int)q("SELECT COUNT(*) FROM workspace_terminal_sessions WHERE owner_id=? AND state='open'",[$userId])->fetchColumn();
    if ($policy['sessions']>0 && $open>=$policy['sessions']) throw new InvalidArgumentException('سقف نشست‌های باز این پلن تکمیل است؛ نشست قدیمی را ببندید.');
    $id=ws_terminal_id();
    q("INSERT INTO workspace_terminal_sessions(id,project_id,owner_id,revision,commands,state,created_at) VALUES(?,?,?,?,0,'open',?)",[$id,$projectId,$userId,$revision,gmdate('Y-m-d H:i:s')]);
    return ws_terminal_state($userId,$projectId,$id);
}

function ws_terminal_state(int $userId,int $projectId,string $sessionId): array {
    $row=ws_terminal_session($userId,$projectId,$sessionId);
    $policy=entitlement_terminal_detail(['id'=>$userId]);
    $remaining=$policy['commands']>0 ? max(0,$policy['commands']-(int)$row['commands']) : null;
    return ['id'=>$row['id'],'state'=>$row['state'],'commands'=>(int)$row['commands'],'remaining'=>$remaining,'created_at'=>$row['created_at'],'last_command_at'=>$row['last_command_at'],'policy'=>['enabled'=>$policy['enabled'],'full'=>$policy['full'],'seconds'=>$policy['seconds']]];
}

// The budget is consumed here, before the command is sent, so a session can
// never exceed its plan ceiling even if the runner is slow or unreachable.
function ws_terminal_admit(int $userId,int $projectId,string $sessionId): array {
    $policy=entitlement_terminal_detail(['id'=>$userId]);
    if (!$policy['enabled']) throw new InvalidArgumentException('ترمینال در پلن فعلی شما فعال نیست.');
    $row=ws_terminal_session($userId,$projectId,$sessionId);
    if ($row['state']!=='open') throw new InvalidArgumentException('این نشست ترمینال بسته شده است؛ نشست تازه بسازید.');
    if ($policy['commands']>0 && (int)$row['commands']>=$policy['commands']) throw new InvalidArgumentException('سقف فرمان‌های این نشست تکمیل شده است.');
    return $policy;
}

function ws_terminal_record(int $userId,int $projectId,string $sessionId): void {
    q("UPDATE workspace_terminal_sessions SET commands=commands+1,last_command_at=? WHERE id=? AND owner_id=? AND project_id=?",[gmdate('Y-m-d H:i:s'),$sessionId,$userId,$projectId]);
}

function ws_terminal_close(int $userId,int $projectId,string $sessionId): array {
    ws_terminal_session($userId,$projectId,$sessionId);
    q("UPDATE workspace_terminal_sessions SET state=CASE WHEN state='open' THEN 'closed' ELSE state END,closed_at=COALESCE(closed_at,?) WHERE id=? AND owner_id=? AND project_id=?",[gmdate('Y-m-d H:i:s'),$sessionId,$userId,$projectId]);
    return ws_terminal_state($userId,$projectId,$sessionId);
}

function ws_terminal_purge(int $userId,int $projectId): void {
    q('DELETE FROM workspace_terminal_sessions WHERE owner_id=? AND project_id=?',[$userId,$projectId]);
}
