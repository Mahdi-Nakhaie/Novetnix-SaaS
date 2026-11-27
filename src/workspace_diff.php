<?php
declare(strict_types=1);

// T06.4 — comparing two commit snapshots.
//
// The comparison is manifest-first: two commits of the same project are read as
// manifests (path, kind, size, content hash) and classified without touching a
// single byte of content. Content is read only when the reader asks for the
// diff of one file, and then only for that file, under explicit limits. No blob
// id, storage path or URL leaves this file.

const WS_COMPARE_FILE_MAX = 500;   // entries listed per comparison
const WS_DIFF_MAX_BYTES = 262144;  // per side; larger files are described, not diffed
const WS_DIFF_MAX_LINES = 2000;    // per side
const WS_DIFF_MAX_EDITS = 256;     // Myers edit distance before the middle is coarsened
const WS_DIFF_MAX_ROWS = 600;      // rows emitted per file
const WS_DIFF_CONTEXT = 3;         // unchanged lines kept around a change

// A file is text when it decodes as UTF-8 and carries no control characters
// other than tab and the line terminators. Anything else is binary and is
// never compared line by line.
function ws_diff_is_text(string $raw): bool {
    return mb_check_encoding($raw,'UTF-8') && !preg_match('/[\x00-\x08\x0E-\x1F]/',$raw);
}

// Lines keep their terminators, so "a\r\n" and "a\n" are different lines and a
// change in line endings is a real change rather than an invisible one.
function ws_diff_split(string $text): array {
    if ($text==='') return [];
    preg_match_all('/[^\r\n]*(?:\r\n|\r|\n)|[^\r\n]+$/',$text,$matches);
    return $matches[0];
}

function ws_diff_plain(string $line): string {
    return rtrim($line,"\r\n");
}

// Myers' greedy shortest-edit-script walk. It is bounded: when the edit
// distance passes the cap the caller is told, and it falls back to a coarser
// but still correct script instead of spending unbounded time or memory.
// Returns a list of [type, oldIndex|null, newIndex|null].
function ws_diff_ops(array $a,array $b,int $maxEdits): ?array {
    $n=count($a); $m=count($b);
    $v=[1=>0]; $trace=[]; $found=false;
    $limit=min($maxEdits,$n+$m);
    for ($d=0;$d<=$limit;$d++) {
        // Arrays are values in PHP, so this is the snapshot step d started from.
        $trace[]=$v;
        for ($k=-$d;$k<=$d;$k+=2) {
            if ($k===-$d || ($k!==$d && ($v[$k-1] ?? -1) < ($v[$k+1] ?? -1))) $x=$v[$k+1] ?? 0;
            else $x=($v[$k-1] ?? 0)+1;
            $y=$x-$k;
            while ($x<$n && $y<$m && $a[$x]===$b[$y]) { $x++; $y++; }
            $v[$k]=$x;
            if ($x>=$n && $y>=$m) { $found=true; break 2; }
        }
    }
    if (!$found) return null;
    $ops=[]; $x=$n; $y=$m;
    for ($d=count($trace)-1;$d>=0;$d--) {
        $step=$trace[$d]; $k=$x-$y;
        if ($k===-$d || ($k!==$d && ($step[$k-1] ?? -1) < ($step[$k+1] ?? -1))) $prevK=$k+1;
        else $prevK=$k-1;
        $prevX=$step[$prevK] ?? 0; $prevY=$prevX-$prevK;
        while ($x>$prevX && $y>$prevY) { $ops[]=['equal',$x-1,$y-1]; $x--; $y--; }
        if ($d>0) {
            if ($x===$prevX) $ops[]=['insert',$x,$y-1];
            else $ops[]=['delete',$x-1,$y];
            $x=$prevX; $y=$prevY;
        }
    }
    return array_reverse($ops);
}

// Turns an edit script into the rows the panel draws: every change with its
// surrounding context, and the line number it has on each side.
function ws_diff_rows(array $ops,array $a,array $b): array {
    $count=count($ops);
    $keep=array_fill(0,$count,false);
    for ($i=0;$i<$count;$i++) {
        if ($ops[$i][0]==='equal') continue;
        $from=max(0,$i-WS_DIFF_CONTEXT); $to=min($count-1,$i+WS_DIFF_CONTEXT);
        for ($j=$from;$j<=$to;$j++) $keep[$j]=true;
    }
    $lines=[]; $truncated=false;
    foreach ($ops as $i=>$op) {
        if (!$keep[$i]) continue;
        if (count($lines)>=WS_DIFF_MAX_ROWS) { $truncated=true; break; }
        [$type,$oldIndex,$newIndex]=$op;
        if ($type==='equal') $lines[]=['type'=>'context','a'=>$oldIndex+1,'b'=>$newIndex+1,'text'=>ws_diff_plain($a[$oldIndex])];
        elseif ($type==='delete') $lines[]=['type'=>'remove','a'=>$oldIndex+1,'b'=>null,'text'=>ws_diff_plain($a[$oldIndex])];
        else $lines[]=['type'=>'add','a'=>null,'b'=>$newIndex+1,'text'=>ws_diff_plain($b[$newIndex])];
    }
    return ['lines'=>$lines,'truncated'=>$truncated];
}

// The line diff of two already-read texts. The common head and tail are kept
// out of the expensive middle, and the middle falls back to "everything here
// changed" when the edit distance is past the cap — a correct script, just not
// a minimal one, and always bounded.
function ws_diff_compute(string $oldRaw,string $newRaw): array {
    $a=ws_diff_split($oldRaw); $b=ws_diff_split($newRaw);
    // "Whitespace only" means every line is the same once trailing blanks and
    // the terminator are ignored: a reindented line, a CRLF file or a final
    // newline is still a change, but it is a change of whitespace alone.
    $bare=static fn(array $lines): array => array_map(static fn(string $line): string => rtrim($line," \t\r\n"),$lines);
    $whitespaceOnly=$bare($a)===$bare($b);
    if (count($a)>WS_DIFF_MAX_LINES || count($b)>WS_DIFF_MAX_LINES) {
        return ['available'=>false,'reason'=>'too_large','lines'=>[],'truncated'=>false,'whitespace_only'=>$whitespaceOnly,'approximate'=>false];
    }
    $na=count($a); $nb=count($b);
    $pre=0;
    while ($pre<$na && $pre<$nb && $a[$pre]===$b[$pre]) $pre++;
    $suf=0;
    while ($suf<$na-$pre && $suf<$nb-$pre && $a[$na-1-$suf]===$b[$nb-1-$suf]) $suf++;
    $middleA=array_slice($a,$pre,$na-$pre-$suf);
    $middleB=array_slice($b,$pre,$nb-$pre-$suf);
    $ops=[];
    for ($i=0;$i<$pre;$i++) $ops[]=['equal',$i,$i];
    $approximate=false;
    $middle=$middleA || $middleB ? ws_diff_ops($middleA,$middleB,WS_DIFF_MAX_EDITS) : [];
    if ($middle===null) {
        $approximate=true; $middle=[];
        foreach ($middleA as $i=>$_) $middle[]=['delete',$i,null];
        foreach ($middleB as $j=>$_) $middle[]=['insert',null,$j];
    }
    foreach ($middle as $op) $ops[]=[$op[0],$op[1]===null?null:$op[1]+$pre,$op[2]===null?null:$op[2]+$pre];
    for ($i=0;$i<$suf;$i++) $ops[]=['equal',$na-$suf+$i,$nb-$suf+$i];
    $rows=ws_diff_rows($ops,$a,$b);
    return ['available'=>true,'reason'=>null,'lines'=>$rows['lines'],'truncated'=>$rows['truncated'],'whitespace_only'=>$whitespaceOnly,'approximate'=>$approximate];
}

// --- Classification --------------------------------------------------------
// One entry of the change list. `diff` says, from the manifest alone, whether a
// line diff is worth asking for: 'none' when the content is the same, and
// 'too_large' when a side is past the byte cap, so the panel can say so before
// a request is made. 'pending' means the answer depends on the content, which
// is read only when that file is selected.
function ws_compare_entry(string $path,string $status,?array $before,?array $after): array {
    $fromBytes=$before===null?null:(int)($before['bytes'] ?? 0);
    $toBytes=$after===null?null:(int)($after['bytes'] ?? 0);
    $diff='none';
    if (in_array($status,['added','deleted','modified'],true)) {
        $diff=max((int)($fromBytes ?? 0),(int)($toBytes ?? 0))>WS_DIFF_MAX_BYTES ? 'too_large' : 'pending';
    }
    return ['path'=>$path,'status'=>$status,'kind'=>'file','from_path'=>null,'from_bytes'=>$fromBytes,'to_bytes'=>$toBytes,'diff'=>$diff];
}

// Compares two manifests. A rename is reported only when content identity
// proves it: exactly one deleted and one added file share the same content
// hash. Any ambiguity — two candidates on either side — is reported as a
// deletion plus an addition, never guessed from a similar name or size.
function ws_compare_classify(array $old,array $new): array {
    $oldFiles=[]; $newFiles=[]; $oldDirs=[]; $newDirs=[];
    foreach ($old as $path=>$entry) {
        if (($entry['kind'] ?? '')==='directory') $oldDirs[(string)$path]=true;
        else $oldFiles[(string)$path]=$entry;
    }
    foreach ($new as $path=>$entry) {
        if (($entry['kind'] ?? '')==='directory') $newDirs[(string)$path]=true;
        else $newFiles[(string)$path]=$entry;
    }
    $files=[]; $refs=[]; $deleted=[]; $added=[];
    foreach ($oldFiles as $path=>$before) {
        if (!isset($newFiles[$path])) { $deleted[$path]=$before; continue; }
        $after=$newFiles[$path];
        $status=(string)($before['sha256'] ?? '')===(string)($after['sha256'] ?? '') ? 'unchanged' : 'modified';
        $files[$path]=ws_compare_entry($path,$status,$before,$after);
        $refs[$path]=[(string)($before['sha256'] ?? ''),(string)($after['sha256'] ?? '')];
    }
    foreach ($newFiles as $path=>$after) if (!isset($oldFiles[$path])) $added[$path]=$after;
    $byHashOld=[]; $byHashNew=[];
    // An empty file has the same hash as every other empty file, so pairing two
    // of them would be a guess about identity rather than proof of it.
    foreach ($deleted as $path=>$entry) if ((int)($entry['bytes'] ?? 0)>0) $byHashOld[(string)($entry['sha256'] ?? '')][]=$path;
    foreach ($added as $path=>$entry) if ((int)($entry['bytes'] ?? 0)>0) $byHashNew[(string)($entry['sha256'] ?? '')][]=$path;
    foreach ($byHashOld as $sha=>$fromPaths) {
        if (count($fromPaths)!==1 || count($byHashNew[$sha] ?? [])!==1) continue;
        $fromPath=$fromPaths[0]; $toPath=$byHashNew[$sha][0];
        $files[$toPath]=ws_compare_entry($toPath,'renamed',$deleted[$fromPath],$added[$toPath]);
        $files[$toPath]['from_path']=$fromPath;
        $refs[$toPath]=[$sha,$sha];
        unset($deleted[$fromPath],$added[$toPath]);
    }
    foreach ($deleted as $path=>$entry) {
        $files[$path]=ws_compare_entry($path,'deleted',$entry,null);
        $refs[$path]=[(string)($entry['sha256'] ?? ''),''];
    }
    foreach ($added as $path=>$entry) {
        $files[$path]=ws_compare_entry($path,'added',null,$entry);
        $refs[$path]=['',(string)($entry['sha256'] ?? '')];
    }
    // Changed files come first so a capped list never hides a change behind
    // unchanged files; within each group the order is by path.
    $changed=[]; $same=[];
    foreach ($files as $path=>$entry) {
        if ($entry['status']==='unchanged') $same[$path]=$entry;
        else $changed[$path]=$entry;
    }
    ksort($changed); ksort($same);
    $ordered=array_merge($changed,$same);
    $summary=['added'=>0,'modified'=>0,'deleted'=>0,'renamed'=>0,'unchanged'=>0,'total'=>count($ordered)];
    foreach ($ordered as $entry) $summary[$entry['status']]++;
    $directories=['added'=>0,'deleted'=>0,'unchanged'=>0];
    foreach ($oldDirs as $path=>$_) $directories[isset($newDirs[$path])?'unchanged':'deleted']++;
    foreach ($newDirs as $path=>$_) if (!isset($oldDirs[$path])) $directories['added']++;
    return ['files'=>array_values($ordered),'refs'=>$refs,'summary'=>$summary,'directories'=>$directories];
}

// --- Resolving two commits -------------------------------------------------
// Both sides must be commits of this project and this account, and both
// manifests must still hash to the digest stored with them. Content is not
// read here: a blob that has gone missing makes one file's diff unavailable,
// not the whole comparison.
function ws_compare_manifest(array $row): array {
    $manifest=ws_version_manifest_of_row($row);
    if ((string)($row['digest'] ?? '')!=='' && !hash_equals((string)$row['digest'],ws_version_manifest_digest($manifest))) {
        throw new InvalidArgumentException('Snapshot یکی از کامیت‌ها تأیید نشد؛ مقایسه انجام نشد.');
    }
    return $manifest;
}

function ws_compare_resolve(int $userId,int $projectId,int $fromId,int $toId): array {
    // Comparison is part of Version History, so the same plan service decides it.
    ws_version_history_gate($userId);
    if ($fromId<1 || $toId<1) throw new InvalidArgumentException('شناسهٔ کامیت‌های مقایسه معتبر نیست.');
    if ($fromId===$toId) throw new InvalidArgumentException('برای مقایسه دو کامیت متفاوت را انتخاب کنید.');
    $rows=[];
    foreach ([$fromId,$toId] as $id) {
        $row=q("SELECT * FROM workspace_versions WHERE id=? AND owner_id=? AND project_id=? AND source='commit'",[$id,$userId,$projectId])->fetch();
        // A version that is not a commit, another project's commit and a commit
        // that does not exist all answer the same way.
        if (!$row) throw new WsHistoryRefused('کامیت پیدا نشد.',404);
        $rows[]=$row;
    }
    try { $old=ws_compare_manifest($rows[0]); $new=ws_compare_manifest($rows[1]); }
    catch (JsonException|RuntimeException $e) { throw new InvalidArgumentException('فهرست فایل‌های یکی از کامیت‌ها خوانده نشد؛ مقایسه انجام نشد.'); }
    return ['from'=>$rows[0],'to'=>$rows[1],'old'=>$old,'new'=>$new];
}

function ws_compare_side(array $row): array {
    return [
        'id'=>(int)$row['id'],'seq'=>(int)$row['seq'],'revision'=>(int)$row['revision'],
        'reference'=>ws_version_reference($row),'message'=>(string)$row['message'],
        'created_at'=>$row['created_at'],
    ];
}

// The comparison itself: what changed between two commits, with the content
// references kept internal. The route replies with ws_compare_public().
function ws_compare_commits(int $userId,int $projectId,int $fromId,int $toId): array {
    $resolved=ws_compare_resolve($userId,$projectId,$fromId,$toId);
    $class=ws_compare_classify($resolved['old'],$resolved['new']);
    $total=count($class['files']);
    return [
        'from'=>ws_compare_side($resolved['from']),
        'to'=>ws_compare_side($resolved['to']),
        'identical'=>hash_equals((string)$resolved['from']['digest'],(string)$resolved['to']['digest']),
        'summary'=>$class['summary'],
        'directories'=>$class['directories'],
        'files'=>array_slice($class['files'],0,WS_COMPARE_FILE_MAX),
        'total'=>$total,
        'truncated'=>$total>WS_COMPARE_FILE_MAX,
        'refs'=>$class['refs'],
        'policy'=>entitlement_versions_detail(['id'=>$userId]),
    ];
}

// The same result without the internal content references: the client never
// receives a blob id, a hash or a storage location.
function ws_compare_public(array $result): array {
    unset($result['refs']);
    return $result;
}

// Reads one file's content for comparison. A missing or altered blob is
// reported to the caller instead of raised, so a damaged snapshot degrades to
// "this file's diff is unavailable" and the rest of the comparison stands.
function ws_compare_read(int $userId,array $row,string $path,array $entry): array {
    try {
        if ((string)($row['manifest_json'] ?? '')==='') {
            $files=ws_version_files_of_row($userId,$row);
            if (!isset($files[$path])) return ['ok'=>false,'raw'=>''];
            return ['ok'=>true,'raw'=>ws_version_raw($files[$path])];
        }
        $sha=(string)($entry['sha256'] ?? '');
        $blobs=ws_version_blobs($userId,[$sha]);
        return ['ok'=>true,'raw'=>$blobs[$sha] ?? ''];
    } catch (Throwable $e) {
        return ['ok'=>false,'raw'=>''];
    }
}

// The bounded line diff of one file of the comparison. The path must belong to
// the comparison result on one of its sides; a path from anywhere else, a
// traversal attempt or a directory is refused before any content is read.
function ws_compare_file_diff(int $userId,int $projectId,int $fromId,int $toId,string $path): array {
    $resolved=ws_compare_resolve($userId,$projectId,$fromId,$toId);
    if (!ws_path($path)) throw new InvalidArgumentException('مسیر فایل معتبر نیست.');
    $class=ws_compare_classify($resolved['old'],$resolved['new']);
    $entry=null;
    foreach ($class['files'] as $file) {
        if ($file['path']===$path || ($file['from_path'] ?? null)===$path) { $entry=$file; break; }
    }
    if ($entry===null) {
        foreach ([$resolved['old'],$resolved['new']] as $manifest) {
            if (isset($manifest[$path]) && ($manifest[$path]['kind'] ?? '')==='directory') {
                throw new InvalidArgumentException('برای پوشه، تفاوت خط‌به‌خط نمایش داده نمی‌شود.');
            }
        }
        throw new InvalidArgumentException('این مسیر در مقایسهٔ این دو کامیت وجود ندارد.');
    }
    $result=[
        'path'=>$entry['path'],'status'=>$entry['status'],'from_path'=>$entry['from_path'] ?? null,
        'from_bytes'=>$entry['from_bytes'],'to_bytes'=>$entry['to_bytes'],
        'available'=>false,'reason'=>null,'lines'=>[],'truncated'=>false,
        'whitespace_only'=>false,'approximate'=>false,
    ];
    if ($entry['status']==='unchanged' || $entry['status']==='renamed') {
        $result['available']=true; $result['reason']='unchanged';
        return $result;
    }
    if (($entry['diff'] ?? '')==='too_large') { $result['reason']='too_large'; return $result; }
    $oldPath=$entry['from_path'] ?? ($entry['status']==='added' ? null : $entry['path']);
    $newPath=$entry['status']==='deleted' ? null : $entry['path'];
    $oldEntry=$oldPath===null?null:($resolved['old'][$oldPath] ?? null);
    $newEntry=$newPath===null?null:($resolved['new'][$newPath] ?? null);
    $oldRead=$oldEntry===null?['ok'=>true,'raw'=>'']:ws_compare_read($userId,$resolved['from'],$oldPath,$oldEntry);
    $newRead=$newEntry===null?['ok'=>true,'raw'=>'']:ws_compare_read($userId,$resolved['to'],$newPath,$newEntry);
    if (!$oldRead['ok'] || !$newRead['ok']) { $result['reason']='unavailable'; return $result; }
    if (!ws_diff_is_text($oldRead['raw']) || !ws_diff_is_text($newRead['raw'])) { $result['reason']='binary'; return $result; }
    if (strlen($oldRead['raw'])>WS_DIFF_MAX_BYTES || strlen($newRead['raw'])>WS_DIFF_MAX_BYTES) {
        $result['reason']='too_large'; return $result;
    }
    return array_replace($result,ws_diff_compute($oldRead['raw'],$newRead['raw']),['available'=>true]);
}
