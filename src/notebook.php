<?php
declare(strict_types=1);

require_once __DIR__.'/entitlements.php';

// A notebook is one document per project: an ordered list of code and markdown
// cells, plus the outputs those cells produced. The document is durable; the
// interpreter is not. A cell runs inside a kernel the runner holds for this
// notebook alone, and that kernel is what keeps the namespace alive between
// cells — the runner's own one-shot job path cannot, because it starts a fresh
// sandbox per request.
//
// Everything the browser says about a kernel is a suggestion: the row here owns
// the kernel identity, the runner proves ownership on every request, and the
// plan decides the time ceiling. The only state the client contributes is the
// document revision and the cells themselves.

const NB_MAX_CELLS = 200;
const NB_MAX_CELL_BYTES = 32768;
const NB_MAX_SOURCE_BYTES = 400000;
// Outputs are kept for the most recent cells only. A notebook is a document,
// not an archive: older answers are dropped rather than letting one project
// hold unbounded output in its row, and the panel says so.
const NB_OUTPUT_CELLS = 60;
const NB_MAX_OUTPUT_BYTES = 4194304;
const NB_MAX_IMAGE_BYTES = 700000;
// The runner can take a while to pull up a sandbox and unpack the project, so
// the request that starts one gets its own ceiling instead of the runner's
// short default for the job API.
const KERNEL_START_TIMEOUT = 60;
const KERNEL_CALL_TIMEOUT = 10;

function nb_uuid(): string {
    $bytes=random_bytes(16);
    $bytes[6]=chr((ord($bytes[6]) & 0x0f) | 0x40);
    $bytes[8]=chr((ord($bytes[8]) & 0x3f) | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s',str_split(bin2hex($bytes),4));
}

// --- Document -------------------------------------------------------------

// Cells are validated here rather than trusted from the editor: the ids are
// what outputs are keyed by, so a malformed or repeated id would silently
// attach one cell's answer to another.
function nb_cells(mixed $raw): array {
    if (!is_array($raw) || !array_is_list($raw)) throw new InvalidArgumentException('ساختار سلول‌های نوتبوک معتبر نیست.');
    if (count($raw)>NB_MAX_CELLS) throw new InvalidArgumentException('حداکثر '.NB_MAX_CELLS.' سلول در یک نوتبوک مجاز است.');
    $cells=[]; $seen=[]; $bytes=0;
    foreach ($raw as $cell) {
        if (!is_array($cell)) throw new InvalidArgumentException('ساختار سلول نوتبوک معتبر نیست.');
        $id=(string)($cell['id'] ?? ''); $type=(string)($cell['type'] ?? ''); $source=$cell['source'] ?? '';
        if (!preg_match('/^[a-f0-9-]{36}$/D',$id) || isset($seen[$id])) throw new InvalidArgumentException('شناسهٔ سلول نوتبوک معتبر نیست.');
        if (!in_array($type,['code','markdown'],true)) throw new InvalidArgumentException('نوع سلول نوتبوک معتبر نیست.');
        if (!is_string($source)) throw new InvalidArgumentException('متن سلول نوتبوک معتبر نیست.');
        $size=strlen($source);
        if ($size>NB_MAX_CELL_BYTES) throw new InvalidArgumentException('متن یک سلول بیش از حد مجاز است؛ هر سلول حداکثر '.number_format(NB_MAX_CELL_BYTES/1024).' کیلوبایت است.');
        $bytes+=$size;
        if ($bytes>NB_MAX_SOURCE_BYTES) throw new InvalidArgumentException('حجم کل متن نوتبوک بیش از حد مجاز است.');
        $seen[$id]=true;
        $cells[]=['id'=>$id,'type'=>$type,'source'=>$source];
    }
    return $cells;
}

function nb_default_cells(): array {
    return [['id'=>nb_uuid(),'type'=>'code','source'=>"x = 100\nname = \"Noventix\"\n"]];
}

function nb_decode(string $json): array {
    $value=json_decode($json=== '' ? '[]' : $json,true,64,JSON_THROW_ON_ERROR);
    return is_array($value) ? $value : [];
}

// The row is created on first use, under the account lock so two tabs opening
// a fresh notebook cannot end up with two kernel identities for one project.
function nb_row(int $userId,int $projectId,bool $create=true): array {
    $row=q('SELECT * FROM workspace_notebooks WHERE project_id=? AND user_id=?',[$projectId,$userId])->fetch();
    if ($row) return $row;
    if (!$create) throw new InvalidArgumentException('این پروژه هنوز نوتبوک ندارد.');
    $pdo=db(); $owner=!$pdo->inTransaction();
    if ($owner) $pdo->beginTransaction();
    try {
        ws_lock_user($userId);
        $row=q('SELECT * FROM workspace_notebooks WHERE project_id=? AND user_id=?',[$projectId,$userId])->fetch();
        if (!$row) {
            $cells=nb_default_cells();
            q('INSERT INTO workspace_notebooks(project_id,user_id,kernel_id,cells_json,outputs_json,revision) VALUES (?,?,?,?,?,1)',[$projectId,$userId,nb_uuid(),json_encode($cells,JSON_THROW_ON_ERROR),'{}']);
            $row=q('SELECT * FROM workspace_notebooks WHERE project_id=? AND user_id=?',[$projectId,$userId])->fetch();
        }
        if ($owner) $pdo->commit();
    } catch (Throwable $e) { if ($owner && $pdo->inTransaction()) $pdo->rollBack(); throw $e; }
    if (!$row) throw new RuntimeException('Notebook row unavailable.');
    return $row;
}

function nb_outputs(array $row): array {
    $outputs=nb_decode((string)$row['outputs_json']);
    return is_array($outputs) ? $outputs : [];
}

function nb_pending(array $row): ?array {
    $pending=$row['pending_json']===null ? null : json_decode((string)$row['pending_json'],true);
    if (!is_array($pending) || !is_string($pending['cell'] ?? null) || !is_string($pending['token'] ?? null)) return null;
    return $pending;
}

function nb_doc(int $userId,int $projectId): array {
    $row=nb_row($userId,$projectId);
    $cells=nb_decode((string)$row['cells_json']);
    $outputs=nb_outputs($row);
    return [
        'project'=>$projectId,
        'revision'=>(int)$row['revision'],
        'kernel'=>nb_kernel_info($userId,$row,false),
        'cells'=>$cells,
        'outputs'=>(object)$outputs,
        'pending'=>nb_pending($row),
        'outputs_limited'=>NB_OUTPUT_CELLS,
        'max_cell_bytes'=>NB_MAX_CELL_BYTES,
        'updated_at'=>$row['updated_at'],
    ];
}

function nb_save(int $userId,array $u,int $projectId): array {
    $revision=(int)($_POST['revision'] ?? 0);
    $cells=nb_cells(json_decode((string)($_POST['cells'] ?? '[]'),true,512,JSON_THROW_ON_ERROR));
    $pdo=db(); $pdo->beginTransaction();
    try {
        ws_lock_user($userId);
        $row=nb_row($userId,$projectId);
        if ((int)$row['revision']!==$revision) { $pdo->rollBack(); ws_fail('نوتبوک در جای دیگری تغییر کرده است؛ صفحه را تازه کنید.',409,'notebook_conflict'); }
        q('UPDATE workspace_notebooks SET cells_json=?,revision=revision+1,updated_at=CURRENT_TIMESTAMP WHERE project_id=? AND user_id=? AND revision=?',[json_encode($cells,JSON_THROW_ON_ERROR),$projectId,$userId,$revision]);
        $pdo->commit();
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
    return ['saved'=>true,'revision'=>$revision+1];
}

// A real .ipynb file can seed the project notebook. The file is read, never
// written: its cells become the document, so what runs is what the file said,
// and the file itself stays exactly as the user saved it. An import while a
// cell is running is refused — the pending answer belongs to a cell that is
// about to disappear.
function nb_import(int $userId,int $projectId): array {
    $path=trim((string)($_POST['path'] ?? ''));
    if ($path==='' || !ws_path($path) || !str_ends_with(strtolower($path),'.ipynb')) throw new InvalidArgumentException('فایل نوتبوک معتبر نیست؛ مسیر باید به یک فایل ipynb اشاره کند.');
    $pdo=db(); $pdo->beginTransaction();
    try {
        ws_lock_user($userId);
        $workspace=ws_owned($userId,$projectId);
        $files=json_decode((string)$workspace['files_json'],true,512,JSON_THROW_ON_ERROR);
        $item=$files[$path] ?? null;
        if (!is_array($item) || ($item['kind'] ?? '')!=='file') throw new InvalidArgumentException('این فایل در پروژه نیست.');
        $raw=base64_decode((string)($item['data'] ?? ''),true);
        if ($raw===false || strlen($raw)>NB_MAX_SOURCE_BYTES*2) throw new InvalidArgumentException('محتوای فایل نوتبوک قابل خواندن نیست.');
        $doc=json_decode($raw,true,512);
        if (!is_array($doc) || (int)($doc['nbformat'] ?? 0)<4 || !is_array($doc['cells'] ?? null)) throw new InvalidArgumentException('ساختار فایل ipynb معتبر نیست.');
        $cells=[];
        foreach ($doc['cells'] as $cell) {
            if (!is_array($cell)) continue;
            $type=(string)($cell['cell_type'] ?? '');
            if (!in_array($type,['code','markdown'],true)) continue;
            $source=$cell['source'] ?? '';
            if (is_array($source)) $source=implode('',$source);
            if (!is_string($source)) continue;
            $cells[]=['id'=>nb_uuid(),'type'=>$type,'source'=>$source];
        }
        if (!$cells) throw new InvalidArgumentException('این فایل هیچ سلول کد یا متنی ندارد.');
        $cells=nb_cells($cells);
        $row=nb_row($userId,$projectId);
        if (nb_pending($row)!==null) throw new InvalidArgumentException('نوتبوک در حال اجراست؛ پیش از بارگذاری فایل، اجرا را متوقف یا تمام کن.');
        q('UPDATE workspace_notebooks SET cells_json=?,outputs_json=?,pending_json=NULL,revision=revision+1,execution_count=0,updated_at=CURRENT_TIMESTAMP WHERE project_id=? AND user_id=?',
            [json_encode($cells,JSON_THROW_ON_ERROR),'{}',$projectId,$userId]);
        $pdo->commit();
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
    return ['imported'=>count($cells),'path'=>$path];
}

// Clearing is a document write, not a kernel action: an output that was saved
// stays cleared after a refresh, and a cell that is running keeps its pending
// answer until it finishes.
function nb_clear(int $userId,int $projectId): array {
    $cell=trim((string)($_POST['cell'] ?? ''));
    if ($cell!=='' && !preg_match('/^[a-f0-9-]{36}$/D',$cell)) throw new InvalidArgumentException('شناسهٔ سلول معتبر نیست.');
    $pdo=db(); $pdo->beginTransaction();
    try {
        ws_lock_user($userId);
        $row=nb_row($userId,$projectId);
        $outputs=nb_outputs($row);
        if ($cell==='') $outputs=[];
        else unset($outputs[$cell]);
        q('UPDATE workspace_notebooks SET outputs_json=?,updated_at=CURRENT_TIMESTAMP WHERE project_id=? AND user_id=?',[json_encode((object)$outputs,JSON_THROW_ON_ERROR),$projectId,$userId]);
        $pdo->commit();
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
    return ['cleared'=>$cell===''?'all':$cell];
}

// --- Kernel ---------------------------------------------------------------
//
// A kernel is requested from the runner only when a cell is about to run. Until
// then the notebook is just a document, so opening a notebook never costs a
// sandbox, and one that is closed has nothing to clean up.

function nb_seconds(array $u): int {
    return max(1,min(WS_EXEC_MAX_SECONDS,(int)entitlement_quota(entitlement_effective_plan($u),'exec_seconds')));
}

function nb_files(int $userId,int $projectId): array {
    $row=ws_owned($userId,$projectId);
    $files=json_decode((string)$row['files_json'],true,512,JSON_THROW_ON_ERROR);
    if (!is_array($files)) throw new InvalidArgumentException('فایل‌های پروژه معتبر نیستند.');
    $limits=ws_limits(ws_user_limits($userId));
    return ws_manifest(hf_materialize($projectId,$files),$limits['file'],$limits['project'])['files'];
}

// Reading the kernel is a best-effort truth: the runner is the only place that
// knows whether an interpreter is alive, and an unreachable runner must not
// turn a saved notebook into a failed request.
function nb_kernel_info(int $userId,array $row,bool $refresh=true): array {
    $identifier=(string)$row['kernel_id'];
    $info=['id'=>$identifier,'state'=>(string)$row['kernel_state'],'execution_count'=>(int)$row['execution_count'],'error'=>''];
    if (!$refresh || !ws_runner_ready()) return $info;
    try {
        $live=ws_runner('GET','/kernels/'.$identifier.'?owner='.$userId,null,8,'kernel');
        $info['state']=(string)($live['state'] ?? 'stopped');
        $info['execution_count']=(int)($live['execution_count'] ?? $info['execution_count']);
        $info['error']=(string)($live['error'] ?? '');
    } catch (WsRunnerMissing $e) {
        $info['state']='stopped';
    } catch (WsRunnerRejected $e) {
        $info['state']='unavailable'; $info['error']=$e->getMessage();
    }
    if ($info['state']!==(string)$row['kernel_state']) {
        q('UPDATE workspace_notebooks SET kernel_state=?,updated_at=CURRENT_TIMESTAMP WHERE project_id=?',[$info['state'],(int)$row['project_id']]);
    }
    return $info;
}

function nb_kernel_ensure(int $userId,array $u,array $row): array {
    if (!ws_runner_ready()) throw new WsRunnerRejected('سرویس اجرای ایزوله راه‌اندازی نشده؛ تا آماده‌شدن آن فقط ویرایش نوتبوک در دسترس است.',503,'runner_unavailable');
    $identifier=(string)$row['kernel_id'];
    $info=nb_kernel_info($userId,$row);
    if (in_array($info['state'],['idle','busy','interrupted','starting'],true)) return $info;
    // A kernel that is gone or broken is replaced with a fresh one under the
    // same identity, which is what "start the notebook" means after a restart.
    $seconds=nb_seconds($u);
    $info=ws_runner('POST','/kernels',['owner'=>$userId,'kernel'=>$identifier,'files'=>nb_files($userId,(int)$row['project_id']),'seconds'=>$seconds],KERNEL_START_TIMEOUT,'kernel');
    q('UPDATE workspace_notebooks SET kernel_state=?,updated_at=CURRENT_TIMESTAMP WHERE project_id=?',[(string)($info['state'] ?? 'starting'),(int)$row['project_id']]);
    return ['id'=>$identifier,'state'=>(string)($info['state'] ?? 'starting'),'execution_count'=>(int)($info['execution_count'] ?? 0),'error'=>''];
}

function nb_execute(int $userId,array $u,int $projectId): array {
    if (!entitlement_has($u,'execution')) ws_fail('اجرای کد پایتون در پلن شما فعال نیست؛ با ارتقای پلن فعال می‌شود.',403);
    $cell=trim((string)($_POST['cell'] ?? ''));
    $code=(string)($_POST['code'] ?? '');
    if (!preg_match('/^[a-f0-9-]{36}$/D',$cell)) throw new InvalidArgumentException('شناسهٔ سلول معتبر نیست.');
    if (trim($code)==='') throw new InvalidArgumentException('سلول خالی است؛ ابتدا کد را وارد کنید.');
    if (strlen($code)>NB_MAX_CELL_BYTES) throw new InvalidArgumentException('متن سلول بیش از حد مجاز است.');
    $row=nb_row($userId,$projectId);
    // A cell that is still running owns the kernel. Starting a second one
    // would interleave two programs in one namespace, so it is refused with a
    // code the panel can act on rather than a generic error.
    $pending=nb_pending($row);
    if ($pending!==null) {
        $state=nb_cell_state($userId,$row,$pending);
        if (($state['state'] ?? '')==='running') ws_fail('یک سلول در این نوتبوک هنوز در حال اجراست؛ تا پایان یا توقف آن صبر کنید.',429,'cell_running');
        $row=nb_row($userId,$projectId);
    }
    $budget=entitlement_run_budget($u,$userId);
    if ($budget['limit']>0 && $budget['used']>=$budget['limit']) throw new InvalidArgumentException('سهمیهٔ اجرای کد پلن شما (' .$budget['limit'].' اجرا) در پنج ساعت اخیر تکمیل شده است؛ پس از پایان این بازه دوباره می‌توانید اجرا کنید.');
    $kernel=nb_kernel_ensure($userId,$u,$row);
    $token=nb_uuid(); $seconds=nb_seconds($u);
    $pdo=db(); $pdo->beginTransaction();
    try {
        ws_lock_user($userId);
        $row=nb_row($userId,$projectId);
        // The ledger row is written in the same transaction as the pending
        // cell, so a refused submission never charges a cell and a retried one
        // finds the row it already made.
        ws_usage_operation($userId,'notebook',$token,$seconds,nb_memory_mb($u));
        q('UPDATE workspace_notebooks SET pending_json=?,kernel_state=?,updated_at=CURRENT_TIMESTAMP WHERE project_id=? AND user_id=?',[json_encode(['cell'=>$cell,'token'=>$token,'at'=>gmdate('Y-m-d H:i:s'),'seconds'=>$seconds],JSON_THROW_ON_ERROR),'busy',$projectId,$userId]);
        $pdo->commit();
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
    try {
        ws_runner('POST','/kernels/'.$kernel['id'].'/execute',['owner'=>$userId,'token'=>$token,'code'=>$code,'seconds'=>$seconds],KERNEL_CALL_TIMEOUT,'kernel');
    } catch (Throwable $e) {
        // The cell never reached the sandbox: the pending marker and its
        // reservation are released so the notebook is immediately usable.
        q('UPDATE workspace_notebooks SET pending_json=NULL,kernel_state=? WHERE project_id=? AND user_id=?',[nb_state_after_failure($e),$projectId,$userId]);
        ws_usage_settle($userId,'notebook',$token,USAGE_STATE_FAILED,0,$seconds);
        throw $e;
    }
    return ['cell'=>$cell,'token'=>$token,'kernel'=>$kernel,'seconds'=>$seconds];
}

function nb_memory_mb(array $u): int {
    return (int)entitlement_quota(entitlement_effective_plan($u),'ram_mb');
}

function nb_state_after_failure(Throwable $error): string {
    if ($error instanceof WsRunnerRejected && $error->reason==='kernel_busy') return 'busy';
    return 'error';
}

// One poll. The runner answers with either "still running" or the cell's own
// result; the result is stored here, once, so a second tab reading the notebook
// afterwards sees the same answer without asking the runner for it again.
function nb_cell_state(int $userId,array $row,array $pending): array {
    try {
        $answer=ws_runner('GET','/kernels/'.(string)$row['kernel_id'].'/cell?owner='.$userId.'&token='.$pending['token'],null,KERNEL_CALL_TIMEOUT,'kernel');
    } catch (WsRunnerMissing|WsRunnerRejected $e) {
        // The kernel is gone (idle reaped, crashed, runner restarted). The cell
        // can never answer now, so the marker is cleared and reported as an
        // error the learner can resolve by running the cell again.
        q('UPDATE workspace_notebooks SET pending_json=NULL,kernel_state=? WHERE project_id=?',[$e instanceof WsRunnerMissing?'stopped':'error',(int)$row['project_id']]);
        ws_usage_settle($userId,'notebook',$pending['token'],USAGE_STATE_FAILED,0,(int)($pending['seconds'] ?? 0));
        return ['state'=>'done','cell'=>$pending['cell'],'output'=>[
            'status'=>'error','stdout'=>'','stderr'=>'','result'=>null,'images'=>[],'truncated'=>false,
            'error'=>'هستهٔ اجرای این نوتبوک از دسترس خارج شد؛ سلول را دوباره اجرا کنید تا هسته تازه ساخته شود.',
        ],'execution_count'=>(int)$row['execution_count']];
    }
    if (($answer['state'] ?? '')!=='done') return ['state'=>'running','cell'=>$pending['cell']];
    $result=is_array($answer['result'] ?? null) ? $answer['result'] : [];
    $output=nb_output($result);
    $count=(int)($result['execution_count'] ?? 0);
    nb_store_output($userId,$row,$pending['token'],$pending['cell'],$output,$count);
    $started=strtotime((string)($pending['at'] ?? 'now')) ?: time();
    ws_usage_settle($userId,'notebook',$pending['token'],in_array($output['status'],['ok','error'],true)?USAGE_STATE_RECORDED:USAGE_STATE_FAILED,max(0,time()-$started),(int)($pending['seconds'] ?? 0));
    return ['state'=>'done','cell'=>$pending['cell'],'output'=>$output,'execution_count'=>$count];
}

// Only the fields the panel renders are kept, and each one is capped again
// here: the kernel caps what it sends, but a stored document must not depend on
// another service having done so.
function nb_output(array $result): array {
    $images=[];
    foreach (is_array($result['images'] ?? null) ? $result['images'] : [] as $image) {
        if (count($images)>=3) break;
        if (!is_array($image) || !is_string($image['data'] ?? null) || strlen($image['data'])>NB_MAX_IMAGE_BYTES) continue;
        $name=preg_replace('/[^A-Za-z0-9_.-]/','',(string)($image['name'] ?? 'figure.png'));
        $images[]=['name'=>$name===''?'figure.png':$name,'data'=>$image['data']];
    }
    $status=(string)($result['status'] ?? 'error');
    return [
        'status'=>in_array($status,['ok','error','timeout','interrupted'],true)?$status:'error',
        'stdout'=>substr((string)($result['stdout'] ?? ''),0,65536),
        'stderr'=>substr((string)($result['stderr'] ?? ''),0,65536),
        'error'=>substr((string)($result['error'] ?? ''),0,65536),
        'result'=>is_string($result['result'] ?? null)?substr($result['result'],0,65536):null,
        'images'=>$images,
        'truncated'=>(bool)($result['truncated'] ?? false),
        'at'=>gmdate('Y-m-d H:i:s'),
    ];
}

function nb_store_output(int $userId,array $row,string $token,string $cell,array $output,int $count): void {
    $pdo=db(); $pdo->beginTransaction();
    try {
        ws_lock_user($userId);
        $fresh=nb_row($userId,(int)$row['project_id']);
        $outputs=nb_outputs($fresh);
        $outputs[$cell]=$output;
        // Oldest first, by the time the runner finished them. A cell's own
        // position is the document's business; trimming by time keeps the
        // answers that were produced last.
        $sorted=$outputs; uasort($sorted,static fn($a,$b)=>strcmp((string)($a['at'] ?? ''),(string)($b['at'] ?? '')));
        while (count($outputs)>NB_OUTPUT_CELLS && $sorted) { $oldest=array_key_first($sorted); unset($outputs[$oldest],$sorted[$oldest]); }
        $json=json_encode((object)$outputs,JSON_THROW_ON_ERROR);
        while (strlen($json)>NB_MAX_OUTPUT_BYTES && count($outputs)>1) {
            $oldest=array_key_first($sorted); unset($outputs[$oldest],$sorted[$oldest]);
            $json=json_encode((object)$outputs,JSON_THROW_ON_ERROR);
        }
        // The pending marker is cleared only when it names the cell that just
        // answered: a poll for an older token must not release a newer cell.
        $pending=nb_pending($fresh);
        $release=$pending!==null && $pending['token']===$token;
        q('UPDATE workspace_notebooks SET outputs_json=?,execution_count=?,kernel_state=?,pending_json=?,updated_at=CURRENT_TIMESTAMP WHERE project_id=? AND user_id=?',[$json,max((int)$fresh['execution_count'],$count),'idle',$release?null:(string)$fresh['pending_json'],(int)$row['project_id'],$userId]);
        $pdo->commit();
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
}

function nb_interrupt(int $userId,array $row): array {
    $info=ws_runner('POST','/kernels/'.(string)$row['kernel_id'].'/interrupt',['owner'=>$userId],KERNEL_CALL_TIMEOUT,'kernel');
    q('UPDATE workspace_notebooks SET kernel_state=?,updated_at=CURRENT_TIMESTAMP WHERE project_id=?',[(string)($info['state'] ?? 'interrupted'),(int)$row['project_id']]);
    return $info;
}

function nb_restart(int $userId,array $u,array $row): array {
    // Restart throws the namespace away: the runner starts a new interpreter
    // with the project files as they are saved now, and the notebook's saved
    // outputs stay, because they describe cells the learner already ran.
    $info=ws_runner('POST','/kernels/'.(string)$row['kernel_id'].'/restart',['owner'=>$userId,'files'=>nb_files($userId,(int)$row['project_id'])],KERNEL_START_TIMEOUT,'kernel');
    q('UPDATE workspace_notebooks SET kernel_state=?,pending_json=NULL,execution_count=0,updated_at=CURRENT_TIMESTAMP WHERE project_id=?',[(string)($info['state'] ?? 'starting'),(int)$row['project_id']]);
    return $info;
}

function nb_shutdown(int $userId,array $row): array {
    try {
        ws_runner('DELETE','/kernels/'.(string)$row['kernel_id'].'?owner='.$userId,null,KERNEL_CALL_TIMEOUT,'kernel');
    } catch (WsRunnerMissing $e) {
        // Already gone on the runner's side; the row below says the same.
    }
    q('UPDATE workspace_notebooks SET kernel_state=?,pending_json=NULL,updated_at=CURRENT_TIMESTAMP WHERE project_id=?',['stopped',(int)$row['project_id']]);
    return ['id'=>(string)$row['kernel_id'],'state'=>'stopped'];
}

// Cleanup on project deletion, split in two because the two halves belong to
// different moments: the row goes with the project inside its transaction, and
// the sandbox is stopped after it commits. A runner that is unreachable must
// never hold up deleting a project, and the kernel it may still hold is reaped
// by its own idle policy.
function nb_purge_row(int $userId,int $projectId): ?string {
    $identifier=(string)q('SELECT kernel_id FROM workspace_notebooks WHERE project_id=? AND user_id=?',[$projectId,$userId])->fetchColumn();
    q('DELETE FROM workspace_notebooks WHERE project_id=? AND user_id=?',[$projectId,$userId]);
    return $identifier===''?null:$identifier;
}
function nb_kernel_stop(int $userId,?string $identifier): void {
    if ($identifier===null) return;
    try { ws_runner('DELETE','/kernels/'.$identifier.'?owner='.$userId,null,KERNEL_CALL_TIMEOUT,'kernel'); }
    catch (Throwable $e) { error_log('notebook kernel stop failed: '.$e->getMessage()); }
}

// Archiving keeps the document but not the interpreter: an archived notebook
// is not being edited, and a sandbox held for it would be a resource a later
// action has to remember to free.
function nb_archive_stop(int $userId,int $projectId): void {
    $row=q('SELECT kernel_id,kernel_state FROM workspace_notebooks WHERE project_id=? AND user_id=?',[$projectId,$userId])->fetch();
    if (!$row || $row['kernel_state']==='stopped') return;
    try { ws_runner('DELETE','/kernels/'.$row['kernel_id'].'?owner='.$userId,null,KERNEL_CALL_TIMEOUT,'kernel'); }
    catch (Throwable $e) { error_log('notebook kernel stop failed: '.$e->getMessage()); }
    q("UPDATE workspace_notebooks SET kernel_state='stopped',pending_json=NULL,updated_at=CURRENT_TIMESTAMP WHERE project_id=? AND user_id=?",[$projectId,$userId]);
}

// --- HTTP surface ---------------------------------------------------------

function nb_get(int $userId,array $u,int $projectId): array {
    // One poll happens inside the read, so a cell that finished while the page
    // was closed is stored on the next open instead of waiting for a click.
    // It runs before the document is built, so the answer is in it.
    $row=nb_row($userId,$projectId);
    $pending=nb_pending($row);
    if ($pending!==null && ws_runner_ready()) nb_cell_state($userId,$row,$pending);
    $doc=nb_doc($userId,$projectId);
    $doc['runner_ready']=ws_runner_ready();
    $doc['can_run']=entitlement_has($u,'execution');
    $doc['seconds']=nb_seconds($u);
    $doc['budget']=entitlement_run_budget($u,$userId);
    return $doc;
}

// A poll names the cell it is waiting for by the token it was given. A token
// that no longer matches the pending marker is answered as finished-without-
// result, so a stale tab cannot read another cell's answer.
function nb_cell_poll(int $userId,int $projectId,string $token): array {
    $row=nb_row($userId,$projectId);
    $pending=nb_pending($row);
    if ($pending===null || $pending['token']!==$token) {
        return ['state'=>'done','cell'=>$pending['cell'] ?? null,'output'=>null,'execution_count'=>(int)$row['execution_count'],'stale'=>true];
    }
    $answer=nb_cell_state($userId,$row,$pending);
    if (($answer['state'] ?? '')==='done') {
        $fresh=nb_row($userId,$projectId);
        $answer['execution_count']=(int)$fresh['execution_count'];
    }
    return $answer;
}

function nb_post(string $path,int $userId,array $u): never {
    $projectId=(int)($_POST['id'] ?? 0);
    ws_owned($userId,$projectId);
    $row=nb_row($userId,$projectId);
    if ($path==='workspace/notebook-save') { ws_reply(200,nb_save($userId,$u,$projectId)); }
    if ($path==='workspace/notebook-import') { ws_reply(200,nb_import($userId,$projectId)); }
    if ($path==='workspace/notebook-clear') { ws_reply(200,nb_clear($userId,$projectId)); }
    if ($path==='workspace/notebook-execute') { ws_reply(202,nb_execute($userId,$u,$projectId)); }
    if ($path==='workspace/notebook-interrupt') { ws_reply(200,['kernel'=>nb_interrupt($userId,$row)]); }
    if ($path==='workspace/notebook-restart') { ws_reply(200,['kernel'=>nb_restart($userId,$u,$row),'execution_count'=>0]); }
    if ($path==='workspace/notebook-shutdown') { ws_reply(200,['kernel'=>nb_shutdown($userId,$row)]); }
    ws_fail('درخواست نوتبوک ناشناخته است.',404);
}
