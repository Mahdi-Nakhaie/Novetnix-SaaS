<?php
declare(strict_types=1);

require_once __DIR__.'/entitlements.php';
// Loaded on its own by the terminal tests; the kernel-stop failure below is
// logged through the shared logger, so it has to exist.
require_once __DIR__.'/logger.php';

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

// A notebook document belongs to one file in the project. The empty path is the
// document a request without a path reaches; it is kept for the project-wide
// notebook that existed before the file became the unit, and for the API that
// already spoke in projects.
function nb_path(string $path): string {
    $path=trim($path);
    if ($path==='') return '';
    if (!ws_path($path) || !str_ends_with(strtolower($path),'.ipynb')) throw new InvalidArgumentException('مسیر نوتبوک معتبر نیست؛ باید به یک فایل ipynb در پروژه اشاره کند.');
    return $path;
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
    // A new notebook opens with the starter cell and one empty cell below it.
    // The second cell is a real code cell, saved with the document and
    // deletable like any other: it gives the surface something to scroll and
    // somewhere to type without making the reader add a cell first. It is
    // created only here, so opening an existing notebook never grows one.
    return [
        ['id'=>nb_uuid(),'type'=>'code','source'=>"x = 100\nname = \"Noventix\"\n"],
        ['id'=>nb_uuid(),'type'=>'code','source'=>''],
    ];
}

// A real .ipynb is the document's storage form. Reading it here, rather than in
// the browser, keeps one parser on the side that can also write it back and is
// what stops the JSON ever reaching the editor as text.
function nb_ipynb_cells(array $doc): array {
    if (!is_array($doc['cells'] ?? null)) throw new InvalidArgumentException('ساختار فایل ipynb معتبر نیست.');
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
    return $cells;
}

function nb_ipynb_parse(string $raw): array {
    $doc=json_decode($raw,true,512);
    if (!is_array($doc) || (int)($doc['nbformat'] ?? 0)<4) throw new InvalidArgumentException('ساختار فایل ipynb معتبر نیست.');
    return $doc;
}

// Jupyter stores a cell's text as a list of lines that keep their newline, and
// renders a string just as well. Writing the list form is what every Jupyter
// build expects to read back.
function nb_source_lines(string $source): array {
    if ($source==='') return [];
    $lines=preg_split('/(?<=\n)/',$source,-1,PREG_SPLIT_NO_EMPTY);
    return is_array($lines) ? array_values($lines) : [$source];
}

// The saved file carries the outputs the panel shows, in nbformat's own shape:
// a stream for stdout and stderr, an execute_result for the last expression, a
// display_data for each figure and an error for a failed cell.
function nb_ipynb_outputs(?array $output): array {
    if ($output===null) return [];
    $list=[];
    foreach ([['stdout','stdout'],['stderr','stderr']] as [$field,$name]) {
        $text=(string)($output[$field] ?? '');
        if ($text!=='') $list[]=['name'=>$name,'output_type'=>'stream','text'=>nb_source_lines($text)];
    }
    if (is_string($output['result'] ?? null) && $output['result']!=='') {
        $list[]=['data'=>['text/plain'=>nb_source_lines((string)$output['result'])],'execution_count'=>null,'metadata'=>[],'output_type'=>'execute_result'];
    }
    foreach (is_array($output['images'] ?? null) ? $output['images'] : [] as $image) {
        if (!is_array($image) || !is_string($image['data'] ?? null)) continue;
        $list[]=['data'=>['image/png'=>(string)$image['data']],'metadata'=>[],'output_type'=>'display_data'];
    }
    if ((string)($output['error'] ?? '')!=='') {
        $lines=nb_source_lines((string)$output['error']);
        $last=trim((string)end($lines));
        $list[]=['ename'=>'Error','evalue'=>mb_substr($last,0,400),'output_type'=>'error','traceback'=>array_values(array_map('rtrim',$lines))];
    }
    return $list;
}

function nb_ipynb(array $cells, array $outputs): string {
    $list=[];
    foreach ($cells as $cell) {
        $id=(string)($cell['id'] ?? '');
        $type=(string)($cell['type'] ?? '');
        if (!preg_match('/^[a-f0-9-]{36}$/D',$id) || !in_array($type,['code','markdown'],true)) continue;
        $source=nb_source_lines((string)($cell['source'] ?? ''));
        if ($type==='markdown') { $list[]=['cell_type'=>'markdown','id'=>$id,'metadata'=>[],'source'=>$source]; continue; }
        $list[]=['cell_type'=>'code','execution_count'=>null,'id'=>$id,'metadata'=>[],'outputs'=>nb_ipynb_outputs(is_array($outputs[$id] ?? null) ? $outputs[$id] : null),'source'=>$source];
    }
    $doc=[
        'cells'=>$list,
        'metadata'=>[
            'kernelspec'=>['display_name'=>'Python 3','language'=>'python','name'=>'python3'],
            'language_info'=>['name'=>'python'],
        ],
        'nbformat'=>4,
        'nbformat_minor'=>5,
    ];
    return json_encode($doc,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n";
}

function nb_decode(string $json): array {
    $value=json_decode($json=== '' ? '[]' : $json,true,64,JSON_THROW_ON_ERROR);
    return is_array($value) ? $value : [];
}

// The row is created on first use, under the account lock so two tabs opening
// the same notebook cannot end up with two kernel identities for one file. A
// file-backed notebook starts from the cells its .ipynb already holds, rather
// than from a starter cell the file never had.
function nb_seed_cells(int $userId,int $projectId,string $path): array {
    if ($path==='') return nb_default_cells();
    $files=nb_project_files($userId,$projectId);
    $item=$files[$path] ?? null;
    if (!is_array($item) || ($item['kind'] ?? '')!=='file') throw new InvalidArgumentException('این فایل در پروژه نیست.');
    $raw=base64_decode((string)($item['data'] ?? ''),true);
    if ($raw===false || strlen($raw)>NB_MAX_SOURCE_BYTES*2) throw new InvalidArgumentException('محتوای فایل نوتبوک قابل خواندن نیست.');
    $cells=nb_ipynb_cells(nb_ipynb_parse($raw));
    // An .ipynb that holds no cells is a new notebook: it opens with one empty
    // cell to type in and one below it, the same shape the default document
    // has. A file that already has cells is never added to.
    if (!$cells) return [['id'=>nb_uuid(),'type'=>'code','source'=>''],['id'=>nb_uuid(),'type'=>'code','source'=>'']];
    return nb_cells($cells);
}

function nb_row(int $userId,int $projectId,string $path='',bool $create=true): array {
    $row=q('SELECT * FROM workspace_notebooks WHERE project_id=? AND user_id=? AND path=?',[$projectId,$userId,$path])->fetch();
    if ($row) return $row;
    if (!$create) throw new InvalidArgumentException('این نوتبوک هنوز باز نشده است.');
    $pdo=db(); $owner=!$pdo->inTransaction();
    if ($owner) $pdo->beginTransaction();
    try {
        ws_lock_user($userId);
        $row=q('SELECT * FROM workspace_notebooks WHERE project_id=? AND user_id=? AND path=?',[$projectId,$userId,$path])->fetch();
        if (!$row) {
            $cells=nb_seed_cells($userId,$projectId,$path);
            // The kernel identity is the workspace's, so every notebook row of
            // a project names the same interpreter. The lock is already held
            // here, which is what keeps two tabs from creating two of them.
            $kernel=nb_kernel_row($userId,$projectId,true,true);
            q('INSERT INTO workspace_notebooks(project_id,user_id,path,kernel_id,cells_json,outputs_json,revision) VALUES (?,?,?,?,?,?,1)',[$projectId,$userId,$path,(string)$kernel['kernel_id'],json_encode($cells,JSON_THROW_ON_ERROR),'{}']);
            $row=q('SELECT * FROM workspace_notebooks WHERE project_id=? AND user_id=? AND path=?',[$projectId,$userId,$path])->fetch();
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

function nb_doc(int $userId,int $projectId,string $path=''): array {
    $row=nb_row($userId,$projectId,$path);
    $cells=nb_decode((string)$row['cells_json']);
    $outputs=nb_outputs($row);
    $kernel=nb_kernel_row($userId,$projectId);
    // The kernel is shared, so its pending cell may belong to a different
    // notebook of the same workspace. This document only reports a cell it
    // owns; the kernel's own state still says "busy" for the other one.
    $pending=nb_pending($kernel);
    if ($pending!==null && ($pending['path'] ?? '')!==(string)$row['path']) $pending=null;
    return [
        'project'=>$projectId,
        'path'=>(string)$row['path'],
        'revision'=>(int)$row['revision'],
        'kernel'=>nb_kernel_info($userId,$kernel),
        'cells'=>$cells,
        'outputs'=>(object)$outputs,
        'pending'=>$pending,
        'outputs_limited'=>NB_OUTPUT_CELLS,
        'max_cell_bytes'=>NB_MAX_CELL_BYTES,
        'updated_at'=>$row['updated_at'],
    ];
}

function nb_save(int $userId,array $u,int $projectId,string $path=''): array {
    $revision=(int)($_POST['revision'] ?? 0);
    $cells=nb_cells(json_decode((string)($_POST['cells'] ?? '[]'),true,512,JSON_THROW_ON_ERROR));
    $pdo=db(); $pdo->beginTransaction();
    try {
        ws_lock_user($userId);
        $row=nb_row($userId,$projectId,$path);
        if ((int)$row['revision']!==$revision) { $pdo->rollBack(); ws_fail('نوتبوک در جای دیگری تغییر کرده است؛ صفحه را تازه کنید.',409,'notebook_conflict'); }
        q('UPDATE workspace_notebooks SET cells_json=?,revision=revision+1,updated_at=CURRENT_TIMESTAMP WHERE project_id=? AND user_id=? AND path=? AND revision=?',[json_encode($cells,JSON_THROW_ON_ERROR),$projectId,$userId,$path,$revision]);
        $pdo->commit();
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
    return ['saved'=>true,'revision'=>$revision+1,'path'=>$path];
}

// Writing the .ipynb is an explicit save, not an autosave, and it goes through
// the project's own save path so the file is charged to the project quota and
// keeps a version like any other edited file.
function nb_file_save(int $userId,int $projectId,string $path): array {
    if ($path==='') throw new InvalidArgumentException('این سند به فایلی از پروژه متصل نیست.');
    $row=nb_row($userId,$projectId,$path);
    $cells=nb_decode((string)$row['cells_json']);
    $json=nb_ipynb(is_array($cells)?$cells:[],nb_outputs($row));
    $workspace=ws_owned($userId,$projectId);
    $files=json_decode((string)$workspace['files_json'],true,512,JSON_THROW_ON_ERROR);
    if (!isset($files[$path]) || ($files[$path]['kind'] ?? '')!=='file') throw new InvalidArgumentException('فایل نوتبوک در پروژه نیست.');
    $limits=ws_limits(ws_user_limits($userId));
    $files[$path]=['kind'=>'file','data'=>base64_encode($json)];
    $manifest=ws_manifest($files,$limits['file'],$limits['project']);
    ws_save($userId,$projectId,(int)$workspace['revision'],$manifest);
    return ['saved'=>true,'path'=>$path,'bytes'=>strlen($json),'data'=>base64_encode($json),'revision'=>$revision=(int)q('SELECT revision FROM project_workspaces WHERE project_id=?',[$projectId])->fetchColumn()];
}

// A real .ipynb file can seed the project notebook. The file is read, never
// written: its cells become the document, so what runs is what the file said,
// and the file itself stays exactly as the user saved it. An import while a
// cell is running is refused — the pending answer belongs to a cell that is
// about to disappear.
function nb_import(int $userId,int $projectId,string $path=''): array {
    $path=nb_path((string)($_POST['path'] ?? $path));
    if ($path==='') throw new InvalidArgumentException('فایل نوتبوک معتبر نیست؛ مسیر باید به یک فایل ipynb اشاره کند.');
    $pdo=db(); $pdo->beginTransaction();
    try {
        ws_lock_user($userId);
        $files=nb_project_files($userId,$projectId);
        $item=$files[$path] ?? null;
        if (!is_array($item) || ($item['kind'] ?? '')!=='file') throw new InvalidArgumentException('این فایل در پروژه نیست.');
        $raw=base64_decode((string)($item['data'] ?? ''),true);
        if ($raw===false || strlen($raw)>NB_MAX_SOURCE_BYTES*2) throw new InvalidArgumentException('محتوای فایل نوتبوک قابل خواندن نیست.');
        $cells=nb_ipynb_cells(nb_ipynb_parse($raw));
        if (!$cells) throw new InvalidArgumentException('این فایل هیچ سلول کد یا متنی ندارد.');
        $cells=nb_cells($cells);
        $row=nb_row($userId,$projectId,$path);
        $running=nb_pending(nb_kernel_row($userId,$projectId,true,true));
        if ($running!==null && ($running['path'] ?? '')===$path) throw new InvalidArgumentException('نوتبوک در حال اجراست؛ پیش از بارگذاری فایل، اجرا را متوقف یا تمام کن.');
        q('UPDATE workspace_notebooks SET cells_json=?,outputs_json=?,revision=revision+1,execution_count=0,updated_at=CURRENT_TIMESTAMP WHERE project_id=? AND user_id=? AND path=?',
            [json_encode($cells,JSON_THROW_ON_ERROR),'{}',$projectId,$userId,$path]);
        $pdo->commit();
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
    return ['imported'=>count($cells),'path'=>$path];
}

// Clearing is a document write, not a kernel action: an output that was saved
// stays cleared after a refresh, and a cell that is running keeps its pending
// answer until it finishes.
function nb_clear(int $userId,int $projectId,string $path=''): array {
    $cell=trim((string)($_POST['cell'] ?? ''));
    if ($cell!=='' && !preg_match('/^[a-f0-9-]{36}$/D',$cell)) throw new InvalidArgumentException('شناسهٔ سلول معتبر نیست.');
    $pdo=db(); $pdo->beginTransaction();
    try {
        ws_lock_user($userId);
        $row=nb_row($userId,$projectId,$path);
        $outputs=nb_outputs($row);
        if ($cell==='') $outputs=[];
        else unset($outputs[$cell]);
        q('UPDATE workspace_notebooks SET outputs_json=?,updated_at=CURRENT_TIMESTAMP WHERE project_id=? AND user_id=? AND path=?',[json_encode((object)$outputs,JSON_THROW_ON_ERROR),$projectId,$userId,$path]);
        $pdo->commit();
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
    return ['cleared'=>$cell===''?'all':$cell];
}

// --- Kernel ---------------------------------------------------------------
//
// One interpreter per workspace. Every notebook in a project runs on the same
// kernel, so a name bound in one cell is still there when the next notebook
// asks for it — which is what a notebook workspace means, and what stops the
// second file from starting a second sandbox against a host cap of two.
//
// The identity lives in workspace_kernels, keyed by (project, user). The row is
// created under the account lock, so two tabs, two notebooks and a reload all
// converge on one identity instead of racing to create their own.
//
// A kernel is requested from the runner only when something needs it. Opening
// a notebook costs no sandbox; the workspace asks for one on entry, and a cell
// pressed before it is up waits on the same kernel rather than adding another.

function nb_seconds(array $u): int {
    return max(1,min(WS_EXEC_MAX_SECONDS,(int)entitlement_quota(entitlement_effective_plan($u),'exec_seconds')));
}

function nb_project_files(int $userId,int $projectId): array {
    $row=ws_owned($userId,$projectId);
    $files=json_decode((string)$row['files_json'],true,512,JSON_THROW_ON_ERROR);
    if (!is_array($files)) throw new InvalidArgumentException('فایل‌های پروژه معتبر نیستند.');
    $limits=ws_limits(ws_user_limits($userId));
    return ws_manifest(hf_materialize($projectId,$files),$limits['file'],$limits['project'])['files'];
}

// The workspace's kernel row, created once. $locked says the caller already
// holds ws_lock_user, which is the normal path from nb_row and nb_execute;
// without it the read-create is wrapped in the same lock so a concurrent
// request cannot insert a second identity.
function nb_kernel_row(int $userId,int $projectId,bool $create=true,bool $locked=false): array {
    $read=static fn()=>q('SELECT * FROM workspace_kernels WHERE project_id=? AND user_id=?',[$projectId,$userId])->fetch();
    $row=$read();
    if ($row || !$create) {
        if ($row) return $row;
        // A caller that needs the row but has none yet still has to name the
        // kernel it would use, so the read-only path answers with the identity
        // the next write will create rather than an empty string.
        return ['project_id'=>$projectId,'user_id'=>$userId,'kernel_id'=>'','state'=>'stopped','pending_json'=>null,'execution_count'=>0];
    }
    $pdo=db(); $owner=!$pdo->inTransaction() && !$locked;
    if ($owner) $pdo->beginTransaction();
    try {
        if (!$locked) ws_lock_user($userId);
        $row=$read();
        if (!$row) {
            q('INSERT INTO workspace_kernels(project_id,user_id,kernel_id,state) VALUES (?,?,?,?)',[$projectId,$userId,nb_uuid(),'stopped']);
            // Every notebook of this workspace names the same interpreter. The
            // column is a mirror for readers that still look at the notebook.
            $row=$read();
            q('UPDATE workspace_notebooks SET kernel_id=? WHERE project_id=? AND user_id=?',[(string)$row['kernel_id'],$projectId,$userId]);
        }
        if ($owner) $pdo->commit();
    } catch (Throwable $e) { if ($owner && $pdo->inTransaction()) $pdo->rollBack(); throw $e; }
    if (!$row) throw new RuntimeException('Kernel row unavailable.');
    return $row;
}

function nb_kernel_store(int $userId,int $projectId,array $fields): void {
    if (!$fields) return;
    $sets=[]; $args=[];
    foreach ($fields as $column=>$value) { $sets[]=$column.'=?'; $args[]=$value; }
    $args[]=$projectId; $args[]=$userId;
    q('UPDATE workspace_kernels SET '.implode(',',$sets).',updated_at=CURRENT_TIMESTAMP WHERE project_id=? AND user_id=?',$args);
}

// Reading the kernel is a best-effort truth: the runner is the only place that
// knows whether an interpreter is alive, and an unreachable runner must not
// turn a saved notebook into a failed request.
function nb_kernel_info(int $userId,array $kernel,bool $refresh=true): array {
    $identifier=(string)($kernel['kernel_id'] ?? '');
    $info=['id'=>$identifier,'state'=>(string)($kernel['state'] ?? 'stopped'),'execution_count'=>(int)($kernel['execution_count'] ?? 0),'error'=>''];
    if ($identifier==='' || !$refresh || !ws_runner_ready()) return $info;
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
    if ($info['state']!==(string)($kernel['state'] ?? 'stopped')) {
        nb_kernel_store($userId,(int)$kernel['project_id'],['state'=>$info['state']]);
    }
    return $info;
}

function nb_kernel_ensure(int $userId,array $u,int $projectId): array {
    if (!ws_runner_ready()) throw new WsRunnerRejected('سرویس اجرای ایزوله راه‌اندازی نشده؛ تا آماده‌شدن آن فقط ویرایش نوتبوک در دسترس است.',503,'runner_unavailable');
    $kernel=nb_kernel_row($userId,$projectId);
    $identifier=(string)$kernel['kernel_id'];
    $info=nb_kernel_info($userId,$kernel);
    if (in_array($info['state'],['idle','busy','interrupted','starting'],true)) return $info;
    // A kernel that is gone or broken is replaced with a fresh one under the
    // same identity, which is what "start the workspace kernel" means after a
    // restart. The runner returns the kernel it already holds for this id, so
    // this call is idempotent even when two notebooks ask at the same moment.
    $seconds=nb_seconds($u);
    $info=ws_runner('POST','/kernels',['owner'=>$userId,'kernel'=>$identifier,'files'=>nb_project_files($userId,$projectId),'seconds'=>$seconds],KERNEL_START_TIMEOUT,'kernel');
    nb_kernel_store($userId,$projectId,['state'=>(string)($info['state'] ?? 'starting')]);
    return ['id'=>$identifier,'state'=>(string)($info['state'] ?? 'starting'),'execution_count'=>(int)($info['execution_count'] ?? 0),'error'=>''];
}

// Entering the workspace asks for the interpreter, not the first Run: the
// panel can show a starting kernel while the sandbox boots, and a cell pressed
// in the meantime waits on that same kernel instead of adding a second one.
// The call is idempotent by construction — nb_kernel_ensure returns a kernel
// that is already idle, busy or starting — and it never fails the page: a plan
// without execution, an unreachable runner or a full host comes back as a
// state the panel renders, each with its own message.
function nb_warm(int $userId,array $u,int $projectId,string $path=''): array {
    nb_row($userId,$projectId,$path);
    $kernel=nb_kernel_row($userId,$projectId);
    if (!entitlement_has($u,'execution')) {
        return ['kernel'=>['id'=>(string)$kernel['kernel_id'],'state'=>'disabled','execution_count'=>(int)$kernel['execution_count'],'error'=>''],'can_run'=>false,'runner_ready'=>ws_runner_ready()];
    }
    if (!ws_runner_ready()) {
        return ['kernel'=>['id'=>(string)$kernel['kernel_id'],'state'=>'unavailable','execution_count'=>(int)$kernel['execution_count'],'error'=>'سرویس اجرای ایزوله راه‌اندازی نشده است.'],'can_run'=>true,'runner_ready'=>false];
    }
    try {
        return ['kernel'=>nb_kernel_ensure($userId,$u,$projectId),'can_run'=>true,'runner_ready'=>true];
    } catch (Throwable $error) {
        // Warming is a convenience; the Run button still reports the same
        // failure when it is pressed, so this path only fills the indicator.
        $state=$error instanceof WsRunnerRejected && in_array($error->reason,['capacity','kernel_busy'],true) ? 'queued' : 'error';
        return ['kernel'=>['id'=>(string)$kernel['kernel_id'],'state'=>$state,'execution_count'=>(int)$kernel['execution_count'],'error'=>$error->getMessage()],'can_run'=>true,'runner_ready'=>true];
    }
}

function nb_execute(int $userId,array $u,int $projectId,string $path=''): array {
    if (!entitlement_has($u,'execution')) ws_fail('اجرای کد پایتون در پلن شما فعال نیست؛ با ارتقای پلن فعال می‌شود.',403);
    $cell=trim((string)($_POST['cell'] ?? ''));
    $code=(string)($_POST['code'] ?? '');
    if (!preg_match('/^[a-f0-9-]{36}$/D',$cell)) throw new InvalidArgumentException('شناسهٔ سلول معتبر نیست.');
    if (trim($code)==='') throw new InvalidArgumentException('سلول خالی است؛ ابتدا کد را وارد کنید.');
    if (strlen($code)>NB_MAX_CELL_BYTES) throw new InvalidArgumentException('متن سلول بیش از حد مجاز است.');
    $row=nb_row($userId,$projectId,$path);
    // The interpreter is shared by the workspace, so a cell that is still
    // running owns it for every notebook in the project. Starting a second one
    // would interleave two programs in one namespace, so it is refused with a
    // code the panel can act on rather than a generic error.
    $pending=nb_pending(nb_kernel_row($userId,$projectId));
    if ($pending!==null) {
        $state=nb_cell_state($userId,nb_kernel_row($userId,$projectId),$pending,(string)$pending['path']);
        if (($state['state'] ?? '')==='running') {
            $busyPath=(string)($pending['path'] ?? '');
            ws_fail($busyPath!=='' && $busyPath!==$path
                ? 'هستهٔ این میزکار مشترک است و هم‌اکنون سلولی از نوتبوک «'.$busyPath.'» در حال اجراست؛ تا پایان یا توقف آن صبر کنید.'
                : 'یک سلول در این نوتبوک هنوز در حال اجراست؛ تا پایان یا توقف آن صبر کنید.',429,'cell_running');
        }
        $row=nb_row($userId,$projectId,$path);
    }
    $budget=entitlement_run_budget($u,$userId);
    if ($budget['limit']>0 && $budget['used']>=$budget['limit']) throw new InvalidArgumentException('سهمیهٔ اجرای کد پلن شما (' .$budget['limit'].' اجرا) در پنج ساعت اخیر تکمیل شده است؛ پس از پایان این بازه دوباره می‌توانید اجرا کنید.');
    $kernel=nb_kernel_ensure($userId,$u,$projectId);
    $token=nb_uuid(); $seconds=nb_seconds($u);
    $pdo=db(); $pdo->beginTransaction();
    try {
        ws_lock_user($userId);
        $row=nb_row($userId,$projectId,$path);
        // Checked again under the lock: two cells pressed at the same instant
        // both reach here, and only the first may claim the interpreter.
        $claimed=nb_pending(nb_kernel_row($userId,$projectId));
        if ($claimed!==null) { $pdo->rollBack(); ws_fail('هستهٔ این میزکار هم‌اکنون مشغول اجرای یک سلول دیگر است؛ تا پایان آن صبر کنید.',429,'cell_running'); }
        // The ledger row is written in the same transaction as the pending
        // cell, so a refused submission never charges a cell and a retried one
        // finds the row it already made.
        ws_usage_operation($userId,'notebook',$token,$seconds,nb_memory_mb($u));
        nb_kernel_store($userId,$projectId,['pending_json'=>json_encode(['cell'=>$cell,'token'=>$token,'path'=>$path,'at'=>gmdate('Y-m-d H:i:s'),'seconds'=>$seconds],JSON_THROW_ON_ERROR),'state'=>'busy']);
        $pdo->commit();
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
    try {
        ws_runner('POST','/kernels/'.$kernel['id'].'/execute',['owner'=>$userId,'token'=>$token,'code'=>$code,'seconds'=>$seconds],KERNEL_CALL_TIMEOUT,'kernel');
    } catch (Throwable $e) {
        // The cell never reached the sandbox: the pending marker and its
        // reservation are released so the notebook is immediately usable.
        nb_kernel_store($userId,$projectId,['pending_json'=>null,'state'=>nb_state_after_failure($e)]);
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
function nb_cell_state(int $userId,array $kernel,array $pending,string $path): array {
    $projectId=(int)$kernel['project_id'];
    try {
        $answer=ws_runner('GET','/kernels/'.(string)$kernel['kernel_id'].'/cell?owner='.$userId.'&token='.$pending['token'],null,KERNEL_CALL_TIMEOUT,'kernel');
    } catch (WsRunnerMissing|WsRunnerRejected $e) {
        // The kernel is gone (idle reaped, crashed, runner restarted). The cell
        // can never answer now, so the marker is cleared and reported as an
        // error the learner can resolve by running the cell again.
        nb_kernel_store($userId,$projectId,['pending_json'=>null,'state'=>$e instanceof WsRunnerMissing?'stopped':'error']);
        ws_usage_settle($userId,'notebook',$pending['token'],USAGE_STATE_FAILED,0,(int)($pending['seconds'] ?? 0));
        return ['state'=>'done','cell'=>$pending['cell'],'output'=>[
            'status'=>'error','stdout'=>'','stderr'=>'','result'=>null,'images'=>[],'truncated'=>false,
            'error'=>'هستهٔ اجرای این میزکار از دسترس خارج شد؛ سلول را دوباره اجرا کنید تا هسته تازه ساخته شود.',
        ],'execution_count'=>(int)$kernel['execution_count']];
    }
    if (($answer['state'] ?? '')!=='done') return ['state'=>'running','cell'=>$pending['cell']];
    $result=is_array($answer['result'] ?? null) ? $answer['result'] : [];
    $output=nb_output($result);
    $count=(int)($result['execution_count'] ?? 0);
    // The answer belongs to the notebook that asked for it, which the pending
    // record named when it was written — not to whichever file is open now.
    $row=nb_row($userId,$projectId,$path);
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
        $fresh=nb_row($userId,(int)$row['project_id'],(string)$row['path']);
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
        $kernel=nb_kernel_row($userId,(int)$row['project_id'],true,true);
        $pending=nb_pending($kernel);
        $release=$pending!==null && $pending['token']===$token;
        q('UPDATE workspace_notebooks SET outputs_json=?,execution_count=?,updated_at=CURRENT_TIMESTAMP WHERE project_id=? AND user_id=? AND path=?',[$json,max((int)$fresh['execution_count'],$count),(int)$row['project_id'],$userId,(string)$row['path']]);
        nb_kernel_store($userId,(int)$row['project_id'],$release?['pending_json'=>null,'state'=>'idle']:['state'=>'idle']);
        $pdo->commit();
    } catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); throw $e; }
}

function nb_interrupt(int $userId,int $projectId): array {
    $kernel=nb_kernel_row($userId,$projectId);
    $info=ws_runner('POST','/kernels/'.(string)$kernel['kernel_id'].'/interrupt',['owner'=>$userId],KERNEL_CALL_TIMEOUT,'kernel');
    nb_kernel_store($userId,$projectId,['state'=>(string)($info['state'] ?? 'interrupted')]);
    return $info;
}

function nb_restart(int $userId,array $u,int $projectId): array {
    // Restart throws the namespace away: the runner starts a new interpreter
    // with the project files as they are saved now, and every notebook's saved
    // outputs stay, because they describe cells the learner already ran. The
    // count belongs to the interpreter that was thrown away, so it starts over.
    $kernel=nb_kernel_row($userId,$projectId);
    $info=ws_runner('POST','/kernels/'.(string)$kernel['kernel_id'].'/restart',['owner'=>$userId,'files'=>nb_project_files($userId,$projectId)],KERNEL_START_TIMEOUT,'kernel');
    nb_kernel_store($userId,$projectId,['state'=>(string)($info['state'] ?? 'starting'),'pending_json'=>null,'execution_count'=>0]);
    // The counter belongs to the interpreter, so every notebook of the
    // workspace starts counting from one again — not just the one that asked.
    q('UPDATE workspace_notebooks SET execution_count=0,updated_at=CURRENT_TIMESTAMP WHERE project_id=? AND user_id=?',[$projectId,$userId]);
    return $info;
}

function nb_shutdown(int $userId,int $projectId): array {
    $kernel=nb_kernel_row($userId,$projectId);
    try {
        ws_runner('DELETE','/kernels/'.(string)$kernel['kernel_id'].'?owner='.$userId,null,KERNEL_CALL_TIMEOUT,'kernel');
    } catch (WsRunnerMissing $e) {
        // Already gone on the runner's side; the row below says the same.
    }
    nb_kernel_store($userId,$projectId,['state'=>'stopped','pending_json'=>null,'execution_count'=>0]);
    // Nothing is running, so the next interpreter is a new one and its count
    // starts at one; the saved outputs keep the numbers they were produced at.
    q('UPDATE workspace_notebooks SET execution_count=0,updated_at=CURRENT_TIMESTAMP WHERE project_id=? AND user_id=?',[$projectId,$userId]);
    return ['id'=>(string)$kernel['kernel_id'],'state'=>'stopped'];
}

// Cleanup on project deletion, split in two because the two halves belong to
// different moments: the row goes with the project inside its transaction, and
// the sandbox is stopped after it commits. A runner that is unreachable must
// never hold up deleting a project, and the kernel it may still hold is reaped
// by its own idle policy.
function nb_purge_row(int $userId,int $projectId): array {
    $identifiers=q('SELECT kernel_id FROM workspace_kernels WHERE project_id=? AND user_id=?',[$projectId,$userId])->fetchAll(PDO::FETCH_COLUMN);
    q('DELETE FROM workspace_kernels WHERE project_id=? AND user_id=?',[$projectId,$userId]);
    q('DELETE FROM workspace_notebooks WHERE project_id=? AND user_id=?',[$projectId,$userId]);
    return is_array($identifiers) ? array_values(array_filter(array_map('strval',$identifiers))) : [];
}
function nb_kernel_stop(int $userId,?string $identifier): void {
    if ($identifier===null) return;
    try { ws_runner('DELETE','/kernels/'.$identifier.'?owner='.$userId,null,KERNEL_CALL_TIMEOUT,'kernel'); }
    catch (WsRunnerMissing $e) { /* already gone: the state the caller wanted */ }
    catch (Throwable $e) { app_error_log('notebook kernel stop failed',$e); }
}
function nb_kernels_stop(int $userId,array $identifiers): void {
    foreach ($identifiers as $identifier) nb_kernel_stop($userId,(string)$identifier);
}

// Archiving keeps the document but not the interpreter: an archived notebook
// is not being edited, and a sandbox held for it would be a resource a later
// action has to remember to free.
function nb_archive_stop(int $userId,int $projectId): void {
    $rows=q('SELECT kernel_id,state FROM workspace_kernels WHERE project_id=? AND user_id=?',[$projectId,$userId])->fetchAll();
    foreach ($rows as $row) {
        if ($row['state']==='stopped') continue;
        try { ws_runner('DELETE','/kernels/'.$row['kernel_id'].'?owner='.$userId,null,KERNEL_CALL_TIMEOUT,'kernel'); }
        catch (Throwable $e) { app_error_log('notebook kernel stop failed',$e); }
        q("UPDATE workspace_kernels SET state='stopped',pending_json=NULL,updated_at=CURRENT_TIMESTAMP WHERE project_id=? AND user_id=?",[$projectId,$userId]);
    }
}

// --- HTTP surface ---------------------------------------------------------

function nb_get(int $userId,array $u,int $projectId,string $path=''): array {
    // One poll happens inside the read, so a cell that finished while the page
    // was closed is stored on the next open instead of waiting for a click.
    // It runs before the document is built, so the answer is in it.
    $row=nb_row($userId,$projectId,$path);
    $kernel=nb_kernel_row($userId,$projectId);
    $pending=nb_pending($kernel);
    if ($pending!==null && ws_runner_ready()) nb_cell_state($userId,$kernel,$pending,(string)($pending['path'] ?? ''));
    $doc=nb_doc($userId,$projectId,$path);
    $doc['runner_ready']=ws_runner_ready();
    $doc['can_run']=entitlement_has($u,'execution');
    $doc['seconds']=nb_seconds($u);
    $doc['budget']=entitlement_run_budget($u,$userId);
    return $doc;
}

// A poll names the cell it is waiting for by the token it was given. A token
// that no longer matches the pending marker is answered as finished-without-
// result, so a stale tab cannot read another cell's answer.
function nb_cell_poll(int $userId,int $projectId,string $token,string $path=''): array {
    $row=nb_row($userId,$projectId,$path);
    $kernel=nb_kernel_row($userId,$projectId);
    $pending=nb_pending($kernel);
    if ($pending===null || $pending['token']!==$token) {
        return ['state'=>'done','cell'=>$pending['cell'] ?? null,'output'=>null,'execution_count'=>(int)$row['execution_count'],'stale'=>true];
    }
    $answer=nb_cell_state($userId,$kernel,$pending,(string)($pending['path'] ?? ''));
    if (($answer['state'] ?? '')==='done') {
        $fresh=nb_row($userId,$projectId,(string)($pending['path'] ?? $path));
        $answer['execution_count']=(int)$fresh['execution_count'];
    }
    return $answer;
}

function nb_post(string $path,int $userId,array $u): never {
    $projectId=(int)($_POST['id'] ?? 0);
    ws_owned($userId,$projectId);
    // The document is named by the .ipynb it belongs to; a request without a
    // path keeps reaching the project-wide notebook that existed before.
    $document=nb_path((string)($_POST['document'] ?? ''));
    $row=nb_row($userId,$projectId,$document);
    if ($path==='workspace/notebook-save') { ws_reply(200,nb_save($userId,$u,$projectId,$document)); }
    if ($path==='workspace/notebook-file-save') { ws_reply(200,nb_file_save($userId,$projectId,$document)); }
    if ($path==='workspace/notebook-import') { ws_reply(200,nb_import($userId,$projectId,$document)); }
    if ($path==='workspace/notebook-clear') { ws_reply(200,nb_clear($userId,$projectId,$document)); }
    if ($path==='workspace/notebook-warm') { ws_reply(200,nb_warm($userId,$u,$projectId,$document)); }
    if ($path==='workspace/notebook-execute') { ws_reply(202,nb_execute($userId,$u,$projectId,$document)); }
    if ($path==='workspace/notebook-interrupt') { ws_reply(200,['kernel'=>nb_interrupt($userId,$projectId)]); }
    if ($path==='workspace/notebook-restart') { ws_reply(200,['kernel'=>nb_restart($userId,$u,$projectId),'execution_count'=>0]); }
    if ($path==='workspace/notebook-shutdown') { ws_reply(200,['kernel'=>nb_shutdown($userId,$projectId)]); }
    ws_fail('درخواست نوتبوک ناشناخته است.',404);
}
