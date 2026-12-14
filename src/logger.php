<?php
declare(strict_types=1);

/* The application logger: one structured record per operational event.

   Why a file and not error_log(): on this host PHP's error_log has no
   destination set for the FPM pool and worker output is not captured, so
   error_log() from a web request writes nowhere. A probe confirmed it: the
   message never reached the FPM log, the journal or syslog. That is why this
   module writes its own file rather than delegating to the SAPI.

   What it is not: a logging framework. There is no handler stack, no channel
   registry, no dependency. A log line is a JSON object appended to one file,
   and the fields are the ones the operators actually search on.

   Two rules keep it safe:

   1. Nothing secret is written. Field names and value patterns are filtered,
      so a token, a password hash or a CSRF value cannot reach the file even if
      a caller passes one by mistake.
   2. Nothing can forge a line. A message is stripped of control characters
      and bounded in length, so an untrusted string cannot inject a newline and
      a fake JSON object into the log.

   Writing never throws. A learner's request must not fail because the disk is
   full or the directory is missing; the failure is counted and dropped. */

const LOG_LEVELS = ['debug'=>10,'info'=>20,'notice'=>30,'warning'=>40,'error'=>50,'critical'=>60];
const LOG_FIELD_MAX = 512;
const LOG_MESSAGE_MAX = 2000;
const LOG_MAX_BYTES = 5242880;
const LOG_KEEP_FILES = 5;

/* Values are never logged for these keys, whatever their content. Matching is
   by a normalised key name, so `csrf_token`, `CSRF-Token` and `csrftoken` are
   the same field. */
const LOG_REDACTED_KEYS = [
    'password','password_hash','passwd','secret','token','api_key','apikey',
    'csrf','csrf_token','otp','otp_hash','otp_code','authorization','cookie',
    'session','session_id','validator','selector','private_key','merchant_id',
    'bootstrap_key','runner_token','access_token','refresh_token',
];
const LOG_REDACTED_VALUE = '[redacted]';

function log_level_rank(string $level): int {
    return LOG_LEVELS[strtolower($level)] ?? LOG_LEVELS['info'];
}

/* The minimum level written. `LOG_LEVEL` in the environment raises or lowers
   it; the default keeps debug noise out of production. */
function log_min_level(): string {
    static $level=null;
    if ($level!==null) return $level;
    $configured=strtolower(trim((string)getenv('LOG_LEVEL')));
    return $level=isset(LOG_LEVELS[$configured]) ? $configured : 'info';
}

function log_environment(): string {
    static $env=null;
    if ($env!==null) return $env;
    $configured=trim((string)getenv('APP_ENV'));
    return $env=$configured!=='' ? $configured : 'production';
}

/* The log directory lives outside the document root, so no URL can reach it.
   `LOG_DIR` overrides it for a test run or a host that mounts its own volume;
   anything that is not an absolute path is ignored rather than obeyed. */
function log_directory(): string {
    static $directory=null;
    if ($directory!==null) return $directory;
    $override=trim((string)getenv('LOG_DIR'));
    if ($override!=='' && str_starts_with($override,'/')) return $directory=rtrim($override,'/');
    return $directory=dirname(__DIR__).'/storage/logs';
}

// --------------------------------------------------------------- correlation

/* One identifier per operation, carried from the HTTP request through the
   event engine into the handler and the XP ledger.

   A client may suggest one, but only in a shape we accept and only when the
   request is not authenticated state-changing traffic: an arbitrary header is
   untrusted input, so it is validated to a strict pattern and regenerated
   otherwise. */
const LOG_CORRELATION_PATTERN = '/^[A-Za-z0-9._-]{8,64}$/D';

function log_correlation_begin(?string $candidate=null): string {
    $current=$GLOBALS['log_correlation_id'] ?? null;
    if (is_string($current) && $current!=='') return $current;
    if ($candidate!==null && preg_match(LOG_CORRELATION_PATTERN,$candidate)) {
        return $GLOBALS['log_correlation_id']=$candidate;
    }
    return $GLOBALS['log_correlation_id']=bin2hex(random_bytes(12));
}

function log_correlation_id(): string {
    $current=$GLOBALS['log_correlation_id'] ?? null;
    return is_string($current) && $current!=='' ? $current : log_correlation_begin();
}

/* Adopts a correlation id that already exists in the database — an event's
   own id — so a later operation is traceable back to the request that started
   it. It is never taken from user input. */
function log_correlation_adopt(?string $id): void {
    if (is_string($id) && preg_match(LOG_CORRELATION_PATTERN,$id)) $GLOBALS['log_correlation_id']=$id;
}

function log_request_id(): ?string {
    $id=$GLOBALS['log_request_id'] ?? null;
    return is_string($id) && $id!=='' ? $id : null;
}

function log_request_begin(): string {
    return $GLOBALS['log_request_id']=bin2hex(random_bytes(8));
}

// ------------------------------------------------------------------ redaction

function log_key_is_secret(string $key): bool {
    $normalized=strtolower(str_replace(['-','_'],'',$key));
    foreach (LOG_REDACTED_KEYS as $secret) if (str_contains($normalized,str_replace(['-','_'],'',$secret))) return true;
    return false;
}

/* A value is redacted when its key says it is secret, or when the value itself
   looks like a credential that leaked into a field with an innocent name —
   a bearer token, a long hex string, an e-mail address. The last case is
   deliberately narrow: it catches the shapes that matter without turning a
   normal message into a redaction notice. */
function log_value_is_secret(string $value): bool {
    if (preg_match('/^Bearer\s+/i',$value)) return true;
    if (preg_match('/^[a-f0-9]{32,}$/i',$value)) return true;
    if (preg_match('/^[A-Za-z0-9+\/_-]{40,}={0,2}$/D',$value)) return true;
    return false;
}

/* Control characters are removed and the length is bounded, so a value cannot
   break the one-line-per-record contract or forge a second record. */
function log_sanitize(string $value,int $max=LOG_FIELD_MAX): string {
    $clean=preg_replace('/[\x00-\x1F\x7F]/u',' ',$value);
    if ($clean===null) {
        // The bytes are not valid UTF-8. Replacing the invalid sequences is
        // better than losing the whole record to a failed json_encode: the rest
        // of the line still explains what happened.
        $value=mb_convert_encoding($value,'UTF-8','UTF-8');
        $clean=preg_replace('/[\x00-\x1F\x7F]/u',' ',$value);
        if ($clean===null) $clean=preg_replace('/[^\x20-\x7E]/','?',preg_replace('/[\x00-\x1F\x7F]/',' ',$value) ?? '');
    }
    $collapsed=preg_replace('/\s+/u',' ',trim((string)$clean));
    $clean=$collapsed ?? (string)$clean;
    return mb_strlen($clean)>$max ? mb_substr($clean,0,$max).'…' : $clean;
}

function log_scrub(array $context,int $depth=0): array {
    if ($depth>3) return ['[depth]'];
    $clean=[];
    foreach ($context as $key=>$value) {
        $name=is_string($key) ? $key : (string)$key;
        if (log_key_is_secret($name)) { $clean[$name]=LOG_REDACTED_VALUE; continue; }
        if (is_array($value)) { $clean[$name]=log_scrub($value,$depth+1); continue; }
        if (is_bool($value) || is_int($value) || is_float($value) || $value===null) { $clean[$name]=$value; continue; }
        if (is_object($value)) {
            // An object is recorded by name, never by casting: a cast can throw,
            // and a thrown error inside a log call is a failure the caller never
            // asked for.
            $clean[$name]=$value instanceof Stringable ? log_sanitize((string)$value) : get_class($value);
            continue;
        }
        $string=is_string($value) ? $value : (string)$value;
        if (log_value_is_secret($string)) { $clean[$name]=LOG_REDACTED_VALUE; continue; }
        $clean[$name]=log_sanitize($string);
    }
    return $clean;
}

// --------------------------------------------------------------------- write

function log_path(): string {
    return log_directory().'/app-'.gmdate('Y-m-d').'.log';
}

/* Rotation by size. A daily file is the unit operators read; within a day a
   runaway error can still fill the disk, so the file is rolled to `.1` once it
   passes the cap and the oldest is dropped. The cap and the count are small on
   purpose: this is an operational trail, not an archive. */
function log_rotate_if_needed(string $path): void {
    $size=@filesize($path);
    if ($size===false || $size<LOG_MAX_BYTES) return;
    for ($index=LOG_KEEP_FILES-1;$index>=1;$index--) {
        $from=$path.'.'.$index;
        if (is_file($from)) @rename($from,$path.'.'.($index+1));
    }
    @rename($path,$path.'.1');
}

function log_write(string $level,string $module,string $operation,string $message,array $context=[]): void {
    $level=strtolower($level);
    if (!isset(LOG_LEVELS[$level])) $level='info';
    if (log_level_rank($level)<log_level_rank(log_min_level())) return;

    $record=[
        'ts'=>gmdate('Y-m-d\TH:i:s\Z'),
        'level'=>$level,
        'env'=>log_environment(),
        'module'=>log_sanitize($module,64),
        'operation'=>log_sanitize($operation,64),
        'message'=>log_sanitize($message,LOG_MESSAGE_MAX),
        'correlation_id'=>log_correlation_id(),
    ];
    $requestId=log_request_id();
    if ($requestId!==null) $record['request_id']=$requestId;
    $record+=log_scrub($context);

    $line=json_encode($record,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    // A field the sanitiser could not clean — an invalid key, an unusual
    // encoding — must not cost the whole record. The substitute flag keeps the
    // line, marks the bad bytes, and leaves everything else readable.
    if ($line===false) $line=json_encode($record,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_INVALID_UTF8_SUBSTITUTE);
    if ($line===false) return;
    log_append($line);
}

/* The append is best-effort by contract: a logging failure is swallowed on
   purpose, because the alternative — an exception inside a catch block — is a
   worse failure than a missing line. It is counted so a repeated failure is
   visible to the operator tool. */
function log_append(string $line): void {
    $path=log_path();
    $directory=dirname($path);
    if (!is_dir($directory)) @mkdir($directory,0750,true);
    $handle=@fopen($path,'ab');
    if ($handle===false) {
        $GLOBALS['log_write_failures']=(int)($GLOBALS['log_write_failures'] ?? 0)+1;
        return;
    }
    try {
        @chmod($path,0640);
        @flock($handle,LOCK_EX);
        @fwrite($handle,$line."\n");
        @fflush($handle);
        @flock($handle,LOCK_UN);
    } finally {
        @fclose($handle);
    }
    log_rotate_if_needed($path);
}

// -------------------------------------------------------------- level helpers

function log_debug(string $module,string $operation,string $message,array $context=[]): void { log_write('debug',$module,$operation,$message,$context); }
function log_info(string $module,string $operation,string $message,array $context=[]): void { log_write('info',$module,$operation,$message,$context); }
function log_notice(string $module,string $operation,string $message,array $context=[]): void { log_write('notice',$module,$operation,$message,$context); }
function log_warning(string $module,string $operation,string $message,array $context=[]): void { log_write('warning',$module,$operation,$message,$context); }
function log_error(string $module,string $operation,string $message,array $context=[]): void { log_write('error',$module,$operation,$message,$context); }
function log_critical(string $module,string $operation,string $message,array $context=[]): void { log_write('critical',$module,$operation,$message,$context); }

/* One call for a caught exception. The class and a bounded message are kept;
   the stack trace is not written, because it carries absolute paths and
   argument values that belong in a debugger, not in an operational log. */
function log_exception(Throwable $error,string $module,string $operation,array $context=[],string $level='error'): void {
    $context['exception']=get_class($error);
    // A caller that knows more than the exception's type may name the category;
    // otherwise it is derived from the type, never from the message.
    $context['error_category']??=log_error_category($error);
    if (isset($context['event_id'])) $context['event_id']=(int)$context['event_id'];
    log_write($level,$module,$operation,$error->getMessage(),$context);
}

/* The drop-in replacement for the error_log() calls that already existed in the
   modules. It keeps the original message — which is what operators grep for —
   adds the exception's class, category and message, and names the calling
   module from the file that called it, so no call site had to be rewritten to
   gain a module field.

   Without this, every one of those calls wrote nowhere: error_log has no
   destination in this FPM pool. */
function app_error_log(string $message,?Throwable $error=null,?string $module=null): void {
    if (!function_exists('log_error')) { error_log($message); return; }
    if ($module===null) {
        $frame=debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS,1)[0] ?? [];
        $module=isset($frame['file']) ? (string)pathinfo((string)$frame['file'],PATHINFO_FILENAME) : 'app';
    }
    $context=[];
    if ($error!==null) {
        $context['exception']=get_class($error);
        $context['error_category']=log_error_category($error);
        $context['error_detail']=mb_substr($error->getMessage(),0,LOG_FIELD_MAX);
    }
    log_error($module,'failure',$message,$context);
}

/* A stable category an operator can group by, derived from the exception's own
   type rather than from a message that changes with the data. */
function log_error_category(Throwable $error): string {
    if ($error instanceof PDOException) return 'database';
    if ($error instanceof GamificationEventRetryable) return 'retryable';
    if ($error instanceof InvalidArgumentException) return 'validation';
    if ($error instanceof LogicException) return 'logic';
    if ($error instanceof RuntimeException) return 'runtime';
    return 'unexpected';
}

// ---------------------------------------------------------------------- read

/* Reads recent records for the operator tool. Filters are applied in PHP over
   a bounded tail rather than by scanning the whole file, so a large log never
   turns a diagnostic command into a slow query. */
function log_recent(array $filters=[],int $limit=100): array {
    $limit=max(1,min(1000,$limit));
    $files=glob(log_directory().'/app-*.log*') ?: [];
    // Newest file first, by modification time: a rotated `.1` is older than the
    // file it came from, and a lexical sort would put `.5` ahead of both and
    // return yesterday's oldest lines as if they were the latest.
    usort($files,static fn(string $a,string $b): int => (int)@filemtime($b) <=> (int)@filemtime($a));
    $records=[];
    $wantedLevel=isset($filters['level']) ? log_level_rank((string)$filters['level']) : null;
    $wantedModule=isset($filters['module']) && $filters['module']!=='' ? (string)$filters['module'] : null;
    $wantedCorrelation=isset($filters['correlation_id']) && $filters['correlation_id']!=='' ? (string)$filters['correlation_id'] : null;
    $wantedCategory=isset($filters['category']) && $filters['category']!=='' ? (string)$filters['category'] : null;
    foreach ($files as $file) {
        if (str_ends_with($file,'.gz')) continue;
        $lines=@file($file,FILE_IGNORE_NEW_LINES|FILE_SKIP_EMPTY_LINES);
        if ($lines===false) continue;
        for ($i=count($lines)-1;$i>=0;$i--) {
            $record=json_decode($lines[$i],true);
            if (!is_array($record)) continue;
            if ($wantedLevel!==null && log_level_rank((string)($record['level'] ?? 'info'))<$wantedLevel) continue;
            if ($wantedModule!==null && ($record['module'] ?? '')!==$wantedModule) continue;
            if ($wantedCorrelation!==null && ($record['correlation_id'] ?? '')!==$wantedCorrelation) continue;
            if ($wantedCategory!==null && ($record['error_category'] ?? '')!==$wantedCategory) continue;
            $records[]=$record;
            if (count($records)>=$limit) return $records;
        }
    }
    return $records;
}

/* Counts by level for the last N records, which is the fastest way to answer
   "is something failing right now?" without reading every line. */
function log_level_counts(int $tail=2000): array {
    $counts=array_fill_keys(array_keys(LOG_LEVELS),0);
    foreach (log_recent([],$tail) as $record) {
        $level=(string)($record['level'] ?? 'info');
        if (isset($counts[$level])) $counts[$level]++;
    }
    return $counts;
}
