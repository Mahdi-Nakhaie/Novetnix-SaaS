<?php
declare(strict_types=1);

// Server-side editor services that cannot be trusted to the browser: searching
// across a project's own files and formatting Python. Both read only the
// caller's own project, both are gated by the editor capability catalogue, and
// neither writes project data — a formatted result returns to the editor as an
// unsaved change, so the usual save path and its revision check still apply.

const EDITOR_SEARCH_MAX_QUERY = 80;
const EDITOR_SEARCH_MAX_RESULTS = 200;
const EDITOR_SEARCH_MAX_SCAN_KB = 1024;
const EDITOR_FORMAT_MAX_BYTES = 204800;
const EDITOR_FORMAT_TIMEOUT = 10;

// --- Search across the project's source and data files ---------------------
// The search reads the project's own manifest through the same materializer the
// editor uses, so the files searched are exactly the files the account can open.
// Nothing outside the manifest is reachable: there is no path parameter at all.
// Python modules and notebooks are searched as code; a CSV is searched by its
// rows, so a column header or a value is found like a line of code. Text that
// is neither of those (Markdown notes, plain TXT) is left out on purpose.
function ws_editor_search(int $userId, array $user): never {
    // The plan is checked before the project is read, so a Free account learns
    // nothing about which project ids exist from this endpoint.
    editor_require($user,'editor.search_across_files');
    $query=(string)($_GET['q'] ?? '');
    if (trim($query)==='') throw new InvalidArgumentException('متن جست‌وجو خالی است.');
    if (mb_strlen($query)>EDITOR_SEARCH_MAX_QUERY) throw new InvalidArgumentException('متن جست‌وجو حداکثر '.EDITOR_SEARCH_MAX_QUERY.' نویسه باشد.');
    $case=filter_var($_GET['case'] ?? '0',FILTER_VALIDATE_BOOLEAN);
    $row=ws_owned($userId,(int)($_GET['id'] ?? 0));
    $files=hf_materialize((int)$row['project_id'],json_decode($row['files_json'],true,512,JSON_THROW_ON_ERROR)+hf_refs((int)$row['project_id']));
    $needle=$case ? $query : mb_strtolower($query);
    $results=[]; $scanned=0; $truncated=false;
    // A notebook's cells are the text a reader wrote, so the search reads the
    // cell sources of an .ipynb instead of its JSON envelope: a hit names the
    // file, the cell and the line inside that cell.
    $hit=static function(string $line) use ($query,$needle,$case): bool {
        return $case ? str_contains($line,$query) : str_contains(mb_strtolower($line),$needle);
    };
    $snippet=static function(string $line): string {
        $text=trim($line);
        return mb_strlen($text)>200 ? mb_substr($text,0,200).'…' : $text;
    };
    foreach ($files as $name=>$file) {
        if (count($results)>=EDITOR_SEARCH_MAX_RESULTS) { $truncated=true; break; }
        // The files a reader actually works on: Python modules, notebooks and
        // the CSV data a plot or a model is built from. Everything else in the
        // project stays out, so a hit always points at something to edit.
        $extension=strtolower(pathinfo($name,PATHINFO_EXTENSION));
        $notebook=$extension==='ipynb';
        if (($file['kind'] ?? '')!=='file' || !in_array($extension,['py','ipynb','csv'],true)) continue;
        // The encoded length is known before decoding, so a file that cannot fit
        // in what is left of the scan budget is skipped without being expanded
        // into memory first.
        if ($scanned+(int)(strlen((string)$file['data'])*3/4)>EDITOR_SEARCH_MAX_SCAN_KB*1024) { $truncated=true; break; }
        $bytes=base64_decode((string)$file['data'],true);
        if ($bytes===false) continue;
        if ($scanned+strlen($bytes)>EDITOR_SEARCH_MAX_SCAN_KB*1024) { $truncated=true; break; }
        $scanned+=strlen($bytes);
        $text=str_replace(["\r\n","\r"],"\n",$bytes);
        if (!mb_check_encoding($text,'UTF-8')) continue;
        if ($notebook) {
            $document=json_decode($text,true,64);
            $cells=is_array($document) && is_array($document['cells'] ?? null) ? $document['cells'] : [];
            foreach ($cells as $cellIndex=>$cell) {
                if (count($results)>=EDITOR_SEARCH_MAX_RESULTS) { $truncated=true; break 2; }
                $source=$cell['source'] ?? '';
                if (is_array($source)) $source=implode('',$source);
                if (!is_string($source)) continue;
                foreach (explode("\n",$source) as $index=>$line) {
                    if (!$hit($line)) continue;
                    $results[]=['file'=>$name,'kind'=>'ipynb','line'=>$index+1,'cell'=>(int)$cellIndex,'text'=>$snippet($line)];
                    if (count($results)>=EDITOR_SEARCH_MAX_RESULTS) { $truncated=true; break 3; }
                }
            }
            continue;
        }
        // A CSV is read the same way a module is: one row per line, so the
        // header that names a column and the row that fills it are both found.
        foreach (explode("\n",$text) as $index=>$line) {
            if (!$hit($line)) continue;
            $results[]=['file'=>$name,'kind'=>$extension,'line'=>$index+1,'text'=>$snippet($line)];
            if (count($results)>=EDITOR_SEARCH_MAX_RESULTS) { $truncated=true; break; }
        }
    }
    ws_reply(200,['query'=>$query,'results'=>$results,'truncated'=>$truncated,'scanned_kb'=>(int)round($scanned/1024)]);
}

// --- Python formatting -----------------------------------------------------
// A real formatter, never a home-made one: the configured binary is Black from
// a pinned virtual environment, invoked with an argument vector (no shell) and
// a hard timeout. Black parses the source; it never executes it. When the
// binary is not installed the service says so and the editor keeps the feature
// switched off instead of pretending to format.
function editor_formatter_bin(): ?string {
    $configured=getenv('NOVENTIX_EDITOR_FORMATTER');
    $candidates=array_filter([
        is_string($configured) && $configured!=='' ? $configured : null,
        '/opt/noventix-format/bin/black',
    ]);
    foreach ($candidates as $path) if (is_file($path) && is_executable($path)) return $path;
    return null;
}
function editor_formatter_ready(): bool { return editor_formatter_bin()!==null; }
// Returns ['ok'=>bool, 'content'=>string, 'message'=>string].
function editor_format_python(string $source, string $filename): array {
    $bin=editor_formatter_bin();
    if ($bin===null) return ['ok'=>false,'content'=>'','message'=>'قالب‌بند پایتون روی این سرور نصب نشده است.'];
    $descriptors=[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']];
    $process=proc_open([$bin,'--quiet','--stdin-filename',$filename,'-'],$descriptors,$pipes);
    if (!is_resource($process)) return ['ok'=>false,'content'=>'','message'=>'اجرای قالب‌بند ممکن نشد.'];
    $started=microtime(true);
    $stdout=''; $stderr=''; $failure='';
    try {
        fwrite($pipes[0],$source); fclose($pipes[0]);
        stream_set_blocking($pipes[1],false);
        stream_set_blocking($pipes[2],false);
        $open=[1=>$pipes[1],2=>$pipes[2]];
        while ($open) {
            if (microtime(true)-$started>EDITOR_FORMAT_TIMEOUT) { proc_terminate($process,9); $failure='قالب‌بندی بیش از حد طول کشید و متوقف شد.'; break; }
            $read=array_values($open); $write=null; $except=null;
            if (@stream_select($read,$write,$except,0,100000)===false) break;
            foreach ($read as $stream) {
                $chunk=fread($stream,65536);
                if ($chunk===false || ($chunk==='' && feof($stream))) { $key=array_search($stream,$open,true); if ($key!==false) { fclose($stream); unset($open[$key]); } continue; }
                if ($stream===$pipes[1]) $stdout.=$chunk; else $stderr.=$chunk;
                if (strlen($stdout)>EDITOR_FORMAT_MAX_BYTES*2) { proc_terminate($process,9); $failure='خروجی قالب‌بند بیش از حد مجاز است.'; break; }
            }
        }
    } finally {
        foreach ($pipes as $pipe) if (is_resource($pipe)) fclose($pipe);
    }
    // proc_close() reaps the child even when the loop above killed it, so a
    // timed-out or runaway formatter never leaves a zombie behind this request.
    $status=proc_close($process);
    if ($failure!=='') return ['ok'=>false,'content'=>'','message'=>$failure];
    if ($status!==0) {
        // Black writes the first syntax error on its own line; only that line is
        // shown, so an internal path or traceback is never exposed.
        $first=trim(strtok($stderr,"\n") ?: '');
        if (mb_strlen($first)>240) $first=mb_substr($first,0,240).'…';
        return ['ok'=>false,'content'=>'','message'=>$first!=='' ? 'کد قابل قالب‌بندی نیست: '.$first : 'کد قابل قالب‌بندی نیست؛ ابتدا خطای نحوی را برطرف کنید.'];
    }
    return ['ok'=>true,'content'=>$stdout,'message'=>''];
}
function ws_editor_format(int $userId, array $user): never {
    if (array_diff(array_keys($_POST),['csrf','id','path','content'])) throw new InvalidArgumentException('فیلد ناشناخته در درخواست وجود دارد.');
    editor_require($user,'editor.python_formatting');
    $row=ws_owned($userId,(int)($_POST['id'] ?? 0));
    $path=(string)($_POST['path'] ?? '');
    $content=(string)($_POST['content'] ?? '');
    if (!ws_path($path) || !str_ends_with($path,'.py')) throw new InvalidArgumentException('فقط فایل پایتون قابل قالب‌بندی است.');
    if (strlen($content)>EDITOR_FORMAT_MAX_BYTES) throw new InvalidArgumentException('حجم فایل برای قالب‌بندی بیش از حد مجاز است.');
    if (str_contains($content,"\0") || !mb_check_encoding($content,'UTF-8')) throw new InvalidArgumentException('محتوای فایل معتبر نیست.');
    $files=hf_materialize((int)$row['project_id'],json_decode($row['files_json'],true,512,JSON_THROW_ON_ERROR)+hf_refs((int)$row['project_id']));
    if (!isset($files[$path]) || ($files[$path]['kind'] ?? '')!=='file') throw new InvalidArgumentException('این فایل در پروژه وجود ندارد.');
    $result=editor_format_python($content,basename($path));
    if (!$result['ok']) {
        $code=editor_formatter_ready() ? 'format_failed' : 'formatter_unavailable';
        ws_reply($code==='formatter_unavailable'?503:422,['error'=>$result['message'],'code'=>$code]);
    }
    ws_reply(200,['content'=>$result['content'],'changed'=>$result['content']!==$content]);
}

// --- Professional editor settings -----------------------------------------
function ws_editor_settings_post(int $userId, array $user): never {
    $allowed=['csrf','font_size','tab_size','minimap','word_wrap','line_highlight','bracket_colors','whitespace','sticky_scroll','breadcrumbs'];
    if (array_diff(array_keys($_POST),$allowed)) throw new InvalidArgumentException('فیلد ناشناخته در درخواست وجود دارد.');
    editor_require($user,'editor.advanced_settings');
    $input=$_POST; unset($input['csrf']);
    ws_reply(200,['settings'=>editor_settings_save($userId,$input)]);
}
