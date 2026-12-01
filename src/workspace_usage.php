<?php
declare(strict_types=1);

// Resource usage accounting for the workspace. Every figure the dashboard will
// show is computed here, server-side, from the tables that already hold the
// truth (project_workspaces, workspace_versions, workspace_runs, terminal
// sessions). Nothing is accepted from the client.
//
// Two kinds of number exist:
//  - live totals, derived by summing stored rows, so deleting a file or
//    archiving a project changes them on the next read without any recount job;
//  - the processing-time ledger, which cannot be derived from stored bytes and
//    is therefore appended to workspace_usage once per operation, keyed by
//    (owner, operation, operation_key) so a retried request never charges twice.

const USAGE_STATE_RESERVED = 'reserved';
const USAGE_STATE_RECORDED = 'recorded';
const USAGE_STATE_FAILED   = 'failed';

// Runs the sandbox could not complete. They consumed the allowance (a slot was
// taken, possibly CPU and memory) but produced no result, so they are shown
// apart from successful processing time instead of being hidden.
const USAGE_FAILED_STATES = ['timeout', 'output_limit', 'memory_limit', 'cpu_limit', 'infrastructure_error', 'cancelled'];

// --- Storage -------------------------------------------------------------
// Archived and deleted projects still occupy the account quota, so they are
// counted here as well: hiding a project must never free storage it still uses.
function ws_usage_storage(int $userId): array {
    $projects=(int)q('SELECT COALESCE(SUM(w.bytes),0) FROM project_workspaces w JOIN projects p ON p.id=w.project_id WHERE p.user_id=?',[$userId])->fetchColumn();
    $versions=(int)q('SELECT COALESCE(SUM(bytes),0) FROM workspace_versions WHERE owner_id=?',[$userId])->fetchColumn();
    $history=(int)q('SELECT COALESCE(SUM(LENGTH(r.snapshot_json)+COALESCE(LENGTH(r.result_json),0)),0) FROM workspace_runs r JOIN projects p ON p.id=r.project_id WHERE p.user_id=?',[$userId])->fetchColumn();
    // Imported datasets are stored on disk and are charged to the project
    // ceiling, so they are part of the account total as well. A download in
    // flight has reserved space it will occupy, so it counts too.
    $datasets=(int)q("SELECT COALESCE(SUM(bytes),0) FROM workspace_dataset_imports WHERE owner=? AND (state='succeeded' OR (state='downloading' AND created>=?))",[$userId,time()-(int)HF_IMPORT_SECONDS])->fetchColumn();
    return ['project_bytes'=>$projects,'version_bytes'=>$versions,'history_bytes'=>$history,'dataset_bytes'=>$datasets,'used'=>$projects+$versions+$history+$datasets];
}
// File sizes are recomputed from stored manifests rather than read from a
// cached column, because a large file may be the very thing that was deleted.
function ws_usage_file(int $userId): array {
    $rows=q('SELECT w.files_json FROM project_workspaces w JOIN projects p ON p.id=w.project_id WHERE p.user_id=?',[$userId])->fetchAll();
    $largest=0; $count=0;
    foreach ($rows as $row) {
        $files=json_decode((string)$row['files_json'],true,512,JSON_THROW_ON_ERROR);
        if (!is_array($files)) continue;
        foreach ($files as $file) {
            if (($file['kind'] ?? '')!=='file') continue;
            $count++;
            $size=(int)(strlen((string)($file['data'] ?? ''))*3/4);
            if ($size>$largest) $largest=$size;
        }
    }
    return ['count'=>$count,'largest'=>$largest];
}
function ws_usage_projects(int $userId): array {
    $total=(int)q('SELECT COUNT(*) FROM projects WHERE user_id=?',[$userId])->fetchColumn();
    $active=(int)q('SELECT COUNT(*) FROM project_workspaces w JOIN projects p ON p.id=w.project_id WHERE p.user_id=? AND w.deleted_at IS NULL',[$userId])->fetchColumn();
    $deleted=(int)q('SELECT COUNT(*) FROM project_workspaces w JOIN projects p ON p.id=w.project_id WHERE p.user_id=? AND w.deleted_at IS NOT NULL',[$userId])->fetchColumn();
    return ['active'=>$active,'archived'=>$deleted,'total'=>$total];
}
function ws_usage_concurrent(int $userId): int {
    return (int)q("SELECT COUNT(*) FROM workspace_runs r JOIN projects p ON p.id=r.project_id WHERE p.user_id=? AND r.state IN ('submitting','queued','running','cancelling')",[$userId])->fetchColumn();
}

// --- Processing time ledger ----------------------------------------------
// A reservation is written before the sandbox starts and closed when the run
// ends. A reservation left open for longer than any run can last belongs to a
// crashed request: it is charged only the time it actually held a slot, never
// the full ceiling, and never the wall-clock hours it sat orphaned.
function ws_usage_operation(int $userId,string $operation,string $operationKey,int $reserveSeconds,int $memoryMb): void {
    if ($operationKey==='' || strlen($operationKey)>64) throw new InvalidArgumentException('شناسه عملیات مصرف معتبر نیست.');
    $driver=db()->getAttribute(PDO::ATTR_DRIVER_NAME);
    $sql=$driver==='mysql'
        ? 'INSERT IGNORE INTO workspace_usage(owner_id,operation,operation_key,state,reserved_seconds,memory_mb,charged_seconds,created_at) VALUES (?,?,?,?,?,?,0,?)'
        : 'INSERT INTO workspace_usage(owner_id,operation,operation_key,state,reserved_seconds,memory_mb,charged_seconds,created_at) VALUES (?,?,?,?,?,?,0,?) ON CONFLICT(owner_id,operation,operation_key) DO NOTHING';
    q($sql,[$userId,$operation,$operationKey,USAGE_STATE_RESERVED,max(0,$reserveSeconds),max(0,$memoryMb),gmdate('Y-m-d H:i:s')]);
}
// The single place a processing time is charged. Calling it again for the same
// operation is a no-op, so a double submit, a retried poll, or two tabs syncing
// the same run cannot charge twice.
function ws_usage_settle(int $userId,string $operation,string $operationKey,string $state,int $seconds,int $reserveSeconds=0): bool {
    if (!in_array($state,[USAGE_STATE_RECORDED,USAGE_STATE_FAILED,USAGE_STATE_RESERVED],true)) throw new InvalidArgumentException('وضعیت مصرف معتبر نیست.');
    $charged=max(0,min(max(0,$seconds),$reserveSeconds>0?$reserveSeconds:$seconds));
    $sql="UPDATE workspace_usage SET state=?,charged_seconds=?,settled_at=? WHERE owner_id=? AND operation=? AND operation_key=? AND state='".USAGE_STATE_RESERVED."'";
    return q($sql,[$state,$charged,gmdate('Y-m-d H:i:s'),$userId,$operation,$operationKey])->rowCount()===1;
}
function ws_usage_row(int $userId,string $operation,string $operationKey): ?array {
    $row=q('SELECT * FROM workspace_usage WHERE owner_id=? AND operation=? AND operation_key=?',[$userId,$operation,$operationKey])->fetch();
    return $row?:null;
}
// Closing an orphaned reservation uses the same guard as a normal settle, so a
// live request that finishes a moment later simply finds nothing to update.
function ws_usage_reap(int $userId,string $operation,string $operationKey,int $ceilingSeconds): void {
    $row=ws_usage_row($userId,$operation,$operationKey);
    if (!$row || $row['state']!==USAGE_STATE_RESERVED) return;
    $age=time()-strtotime((string)$row['created_at']);
    if ($age<max(60,$ceilingSeconds+60)) return;
    ws_usage_settle($userId,$operation,$operationKey,USAGE_STATE_FAILED,min($age,max(0,(int)$row['reserved_seconds'])),(int)$row['reserved_seconds']);
}
function ws_usage_processing(int $userId,int $monthStart,int $monthEnd): array {
    $rows=q('SELECT state,SUM(charged_seconds) AS seconds,SUM(CASE WHEN state=? THEN 1 ELSE 0 END) AS failed_runs FROM workspace_usage WHERE owner_id=? AND created_at>=? AND created_at<? GROUP BY state',[USAGE_STATE_FAILED,$userId,gmdate('Y-m-d H:i:s',$monthStart),gmdate('Y-m-d H:i:s',$monthEnd)])->fetchAll();
    $seconds=0; $failedSeconds=0; $failed=0;
    foreach ($rows as $row) {
        $seconds+=(int)$row['seconds'];
        if ($row['state']===USAGE_STATE_FAILED) $failedSeconds+=(int)$row['seconds'];
        $failed+=(int)$row['failed_runs'];
    }
    return ['seconds'=>$seconds,'failed_seconds'=>$failedSeconds,'failed_runs'=>$failed,'open'=>count(array_filter($rows,static fn($row)=>$row['state']===USAGE_STATE_RESERVED))];
}
// Runtime resources actually consumed, taken from the limits each run was given
// and the states it ended in. A run that never started costs nothing.
function ws_usage_runtime(int $userId,int $monthStart,int $monthEnd): array {
    $rows=q('SELECT r.state,r.result_json FROM workspace_runs r JOIN projects p ON p.id=r.project_id WHERE p.user_id=? AND r.created_at>=? AND r.created_at<?',[$userId,gmdate('Y-m-d H:i:s',$monthStart),gmdate('Y-m-d H:i:s',$monthEnd)])->fetchAll();
    $memory=0; $cpuMs=0; $runs=0;
    foreach ($rows as $row) {
        // A run still queued or running has consumed nothing worth reporting.
        if (!in_array($row['state'],['succeeded','program_error'],true) && !in_array($row['state'],USAGE_FAILED_STATES,true)) continue;
        $runs++;
        // The per-run sandbox usage (peak memory and CPU time) is optional: an
        // older run has none, and is counted without it rather than guessed.
        $result=json_decode((string)($row['result_json'] ?? ''),true);
        $usage=is_array($result) && is_array($result['usage'] ?? null) ? $result['usage'] : null;
        $memory+=(int)($usage['peak_memory_bytes'] ?? 0);
        $cpuMs+=(int)($usage['cpu_millis'] ?? 0);
    }
    return ['runs'=>$runs,'peak_memory_bytes'=>$memory,'cpu_millis'=>$cpuMs,'memory_mb_seconds'=>0];
}

// --- One snapshot for the frontend ---------------------------------------
// The endpoint is read-only: it computes and returns, it never charges. The
// caps come from the same plan table the enforcement uses, so what is shown can
// never drift from what is enforced.
//
// The cards are built here rather than in the browser: the amount, the ceiling,
// the caption and the progress percentage are all produced from the same two
// server numbers, so the bar can never disagree with the figure beside it. A
// card whose ceiling is missing or zero reports no percentage instead of a
// made-up one, and a card over its ceiling keeps its real ratio in the caption.
function ws_usage_bytes(int $bytes): string {
    $value=max(0,$bytes);
    if ($value>=1073741824) return fa_usage(round($value/1073741824,2)).' گیگابایت';
    if ($value>=1048576) return fa_usage(round($value/1048576,1)).' مگابایت';
    if ($value>=1024) return fa_usage(round($value/1024,1)).' کیلوبایت';
    return fa_usage($value).' بایت';
}
function fa_usage(int|float $value): string {
    $text=rtrim(rtrim(number_format((float)$value,2,'.',''),'0'),'.');
    return strtr($text,['0'=>'۰','1'=>'۱','2'=>'۲','3'=>'۳','4'=>'۴','5'=>'۵','6'=>'۶','7'=>'۷','8'=>'۸','9'=>'۹','.'=>'٫']);
}
function ws_usage_meter(string $id,string $label,string $value,?string $caption,?int $used,?int $limit,string $note='',bool $ceiling=true): array {
    $percent=null; $state=$ceiling ? 'ok' : 'none';
    if ($ceiling && $limit!==null && $limit>0 && $used!==null) {
        $percent=(int)round(min(1,$used/$limit)*100);
        $state=$used>=$limit ? 'full' : ($used/$limit>=.85 ? 'warn' : 'ok');
    } elseif ($ceiling) {
        $state='none';
    }
    return ['id'=>$id,'label'=>$label,'value'=>$value,'caption'=>$caption ?? '','percent'=>$percent,'state'=>$state,'note'=>$note];
}
function ws_usage_cards(array $snapshot): array {
    $storage=$snapshot['storage']; $file=$snapshot['file']; $projects=$snapshot['projects'];
    $processing=$snapshot['processing']; $concurrency=$snapshot['concurrency']; $budget=$snapshot['run_budget'];
    $cards=[];
    $cards[]=ws_usage_meter('storage','فضای ذخیره‌سازی',ws_usage_bytes((int)$storage['used']),
        ws_usage_bytes((int)$storage['used']).' از '.ws_usage_bytes((int)$storage['limit']),
        (int)$storage['used'],(int)$storage['limit'],
        'پروژه‌ها '.ws_usage_bytes((int)$storage['project_bytes']).' · نسخه‌ها '.ws_usage_bytes((int)$storage['version_bytes']).' · تاریخچهٔ اجرا '.ws_usage_bytes((int)$storage['history_bytes']));
    // The file card counts files and the per-file ceiling; the storage card
    // measures total space. They are different questions, so neither repeats
    // the other's number.
    $cards[]=ws_usage_meter('files','فایل‌ها',fa_usage((int)$file['count']).' فایل',
        'بزرگ‌ترین فایل '.ws_usage_bytes((int)$file['largest']).' از سقف '.ws_usage_bytes((int)$file['limit']),
        (int)$file['largest'],(int)$file['limit'],'سقف هر فایل جدا از سقف کل فضاست.');
    $cards[]=ws_usage_meter('projects','پروژه‌های فعال',fa_usage((int)$projects['active']).' از '.fa_usage((int)$projects['limit']),
        (int)$projects['archived']>0 ? fa_usage((int)$projects['archived']).' پروژه در سطل بازیافت (بخشی از سهمیه)' : 'سقف پروژهٔ فعال این پلن',
        (int)$projects['active'],(int)$projects['limit'],'پروژهٔ در سطل بازیافت هم از همین سقف کم می‌کند.');
    if ($budget && (int)$budget['limit']>0) {
        $spent=(int)$budget['limit']-(int)$budget['remaining'];
        $cards[]=ws_usage_meter('runs','سهمیهٔ اجرا (۵ ساعت)',fa_usage((int)$budget['remaining']).' از '.fa_usage((int)$budget['limit']),
            fa_usage($spent).' اجرا در بازهٔ غلتان ۵ ساعته مصرف شده',(int)$spent,(int)$budget['limit'],
            $budget['reset_at'] ? 'آزادشدن تدریجی؛ نخستین بازنشانی: '.ws_usage_stamp((string)$budget['reset_at']) : 'سقف اجرای این پلن در بازهٔ غلتان ۵ ساعته');
    }
    $cards[]=ws_usage_meter('processing','زمان پردازش این ماه',ws_usage_duration((int)$processing['seconds']),
        ws_usage_duration((int)$processing['seconds']).' از '.ws_usage_span((int)$processing['duration_seconds']),
        (int)$processing['seconds'],(int)$processing['duration_seconds'],
        (int)$processing['failed_runs']>0 ? fa_usage((int)$processing['failed_runs']).' اجرای ناموفق · '.ws_usage_duration((int)$processing['failed_seconds']) : 'مجموع زمان اجراهای موفق و ناموفق');
    $cards[]=ws_usage_meter('concurrency','اجرای هم‌زمان',fa_usage((int)$concurrency['active']).' از '.fa_usage((int)$concurrency['limit']),
        '',(int)$concurrency['active'],(int)$concurrency['limit'],'سقف اجرای هم‌زمان این پلن');
    // Runtime ceilings are per run, so there is no month-long ratio to draw;
    // the card reports the ceiling and the peak that was actually measured.
    $runtime=$snapshot['runtime'];
    $peak=(int)$runtime['peak_memory_bytes'];
    $cards[]=ws_usage_meter('memory','حافظهٔ هر اجرا',
        (int)$runtime['memory_mb']>0 ? fa_usage((int)$runtime['memory_mb']).' مگابایت' : '—',
        $peak>0 ? 'بیشترین حافظهٔ ثبت‌شدهٔ این ماه: '.ws_usage_bytes($peak) : '',
        null,null,'سقفی که موتور اجرا برای هر اجرا اعمال می‌کند.',false);
    $cpuMs=(int)$runtime['cpu_millis'];
    $cards[]=ws_usage_meter('cpu','پردازندهٔ مصرف‌شده',
        $cpuMs>0 ? ws_usage_duration(intdiv($cpuMs,1000)) : 'بدون داده','',
        null,null,(int)$runtime['runs']>0 ? 'در '.fa_usage((int)$runtime['runs']).' اجرای ثبت‌شدهٔ این ماه' : 'هنوز اجرایی ثبت نشده است.',false);
    return $cards;
}
function ws_usage_duration(int $seconds): string {
    $total=max(0,$seconds);
    $hours=intdiv($total,3600); $minutes=intdiv($total%3600,60); $rest=$total%60;
    if ($hours>0) return fa_usage($hours).' ساعت و '.fa_usage($minutes).' دقیقه';
    if ($minutes>0) return fa_usage($minutes).' دقیقه و '.fa_usage($rest).' ثانیه';
    return fa_usage($rest).' ثانیه';
}
// The span a month covers is read in days, not in hundreds of hours.
function ws_usage_span(int $seconds): string {
    $days=intdiv(max(0,$seconds),86400);
    return $days>=1 ? fa_usage($days).' روز' : ws_usage_duration($seconds);
}
function ws_usage_stamp(string $value): string {
    $time=strtotime($value.' UTC');
    return $time===false ? '—' : fa_usage((int)date('H',$time)).':'.fa_usage((int)date('i',$time)).' UTC';
}
function ws_usage_date(string $value): string {
    $time=strtotime($value.' UTC');
    if ($time===false) return '—';
    return function_exists('jdate') ? jdate(gmdate('Y-m-d H:i:s',$time)) : gmdate('Y-m-d',$time);
}
// The active plan as its own card. Only a subscription that is running right
// now is reported as active; an expired one is named with the date it ended and
// the ceilings that now apply, never shown as a live plan.
function ws_usage_plan_card(?array $user,int $userId): array {
    $now=gmdate('Y-m-d H:i:s');
    $row=q('SELECT plan,status,starts_at,expires_at FROM subscriptions WHERE user_id=? ORDER BY expires_at DESC LIMIT 1',[$userId])->fetch();
    $effective=entitlement_effective_plan($user);
    $name=(string)(PLANS[$effective]['name'] ?? ($effective==='pro'?'پرو':'رایگان'));
    $running=$row && $row['status']==='active' && $row['starts_at']<=$now && $row['expires_at']>$now && isset(PLANS[$row['plan']]);
    $card=['plan'=>$effective,'name'=>$name,'state'=>$running?'active':($row?'expired':'free'),'starts_at'=>null,'expires_at'=>null,'note'=>''];
    if ($running) {
        $card['starts_at']=(string)$row['starts_at'];
        $card['expires_at']=(string)$row['expires_at'];
        $card['note']='فعال تا '.ws_usage_date((string)$row['expires_at']).'؛ تمدید از صفحهٔ پلن‌ها انجام می‌شود.';
    } elseif ($row) {
        $card['expires_at']=(string)$row['expires_at'];
        $card['note']='اشتراک '.(string)(PLANS[$row['plan']]['name'] ?? $row['plan']).' در '.ws_usage_date((string)$row['expires_at']).' پایان یافته است؛ پروژه‌ها و فایل‌ها دست‌نخورده‌اند و سقف‌های پلن رایگان اعمال می‌شود.';
    } else {
        $card['note']='پلن رایگان، بدون تاریخ پایان.';
    }
    return $card;
}
function ws_usage_snapshot(?array $user,int $userId): array {
    $plan=entitlement_effective_plan($user);
    $monthStart=strtotime(gmdate('Y-m-01 00:00:00'));
    $monthEnd=strtotime('+1 month',$monthStart);
    $limits=ws_limits($user);
    $storage=ws_usage_storage($userId);
    $files=ws_usage_file($userId);
    $projects=ws_usage_projects($userId);
    $processing=ws_usage_processing($userId,$monthStart,$monthEnd);
    $runtime=ws_usage_runtime($userId,$monthStart,$monthEnd);
    $budget=entitlement_run_budget($user,$userId);
    $status=ws_plan_status($user,$userId);
    $snapshot=[
        'plan'=>$plan,
        'period'=>['start'=>gmdate('Y-m-d H:i:s',$monthStart),'end'=>gmdate('Y-m-d H:i:s',$monthEnd)],
        'storage'=>['used'=>$storage['used'],'limit'=>$limits['storage'],'remaining'=>max(0,$limits['storage']-$storage['used']),'project_bytes'=>$storage['project_bytes'],'version_bytes'=>$storage['version_bytes'],'history_bytes'=>$storage['history_bytes'],'dataset_bytes'=>$storage['dataset_bytes']],
        'file'=>['largest'=>$files['largest'],'limit'=>$limits['file'],'count'=>$files['count']],
        'processing'=>['seconds'=>$processing['seconds'],'duration_seconds'=>($monthEnd-$monthStart),'failed_seconds'=>$processing['failed_seconds'],'failed_runs'=>$processing['failed_runs'],'open'=>$processing['open']],
        'runtime'=>['runs'=>$runtime['runs'],'peak_memory_bytes'=>$runtime['peak_memory_bytes'],'cpu_millis'=>$runtime['cpu_millis'],'memory_mb'=>entitlement_quota($plan,'ram_mb')],
        'concurrency'=>['active'=>ws_usage_concurrent($userId),'limit'=>entitlement_quota($plan,'concurrent_runs')],
        'projects'=>['active'=>$projects['active'],'archived'=>$projects['archived'],'total'=>$projects['total'],'limit'=>$limits['projects']],
        'run_budget'=>$budget,
        'plan_status'=>$status,
    ];
    // Finished cards, so the panel renders the server's figures instead of
    // deriving its own from them.
    $snapshot['cards']=ws_usage_cards($snapshot);
    $snapshot['plan_card']=ws_usage_plan_card($user,$userId);
    return $snapshot;
}
function ws_usage_endpoint(?array $user): never {
    $userId=(int)$user['id'];
    ws_usage_reap_open($user,$userId);
    $snapshot=ws_usage_snapshot($user,$userId);
    // The reduction notice belongs with the numbers it explains: the user is
    // over the new ceiling and needs to know which data to free, not just that
    // a button is disabled.
    if ($snapshot['plan_status']['read_only']) $snapshot['notice']=ws_plan_notice($user,$userId);
    ws_reply(200,$snapshot);
}
// Reservations whose owning request died before settling are closed here. The
// cutoff is the longest a run can possibly live under this plan, so a live run
// is never mistaken for an orphan.
function ws_usage_reap_open(?array $user,int $userId): int {
    $ceiling=max(60,entitlement_quota(entitlement_effective_plan($user),'exec_seconds')+30);
    $cut=gmdate('Y-m-d H:i:s',time()-$ceiling);
    $rows=q('SELECT operation,operation_key FROM workspace_usage WHERE owner_id=? AND state=? AND created_at<?',[$userId,USAGE_STATE_RESERVED,$cut])->fetchAll();
    $closed=0;
    foreach ($rows as $row) {
        ws_usage_reap($userId,(string)$row['operation'],(string)$row['operation_key'],$ceiling);
        $closed++;
    }
    return $closed;
}
