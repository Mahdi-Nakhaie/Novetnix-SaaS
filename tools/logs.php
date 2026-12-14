<?php
declare(strict_types=1);

/*
 * Operator tool for the application log.
 *
 * The log is a file of JSON lines. This tool is the only supported way to read
 * it from a shell: it applies the same filters the diagnostics page would, and
 * it never prints a field the logger would have redacted.
 *
 *   php tools/logs.php counts
 *       How many records of each level are in the recent tail, plus any write
 *       failures since the process started.
 *
 *   php tools/logs.php recent [--level=error] [--module=xp] [--limit=50]
 *   php tools/logs.php recent --correlation=<id>
 *       Newest first. `--level` is a minimum: --level=warning shows warnings,
 *       errors and criticals.
 *
 *   php tools/logs.php errors [--limit=50]
 *       Shortcut for --level=error.
 *
 *   php tools/logs.php trace <correlation-id>
 *       Everything one operation produced: the log lines, the event rows, the
 *       audit trail and the XP rows. This is the command that answers "why did
 *       this learner not get the points?".
 *
 *   php tools/logs.php where
 *       The directory and the current file, which is what a backup or a
 *       rotation check needs.
 *
 * Every command is read-only.
 */

define('ROOT',getenv('APP_ROOT') ?: dirname(__DIR__));
require ROOT.'/src/app.php';

function log_tool_fail(string $message): never {
    fwrite(STDERR,'error: '.$message.PHP_EOL);
    exit(1);
}

function log_tool_option(array $argv,string $name,?string $default=null): ?string {
    foreach ($argv as $argument) {
        if ($argument==='--'.$name) return '1';
        if (str_starts_with($argument,'--'.$name.'=')) return substr($argument,strlen($name)+3);
    }
    return $default;
}

function log_tool_int_option(array $argv,string $name,int $default,int $min,int $max): int {
    $raw=log_tool_option($argv,$name);
    if ($raw===null) return $default;
    if (!preg_match('/^[0-9]{1,5}$/D',$raw)) log_tool_fail('--'.$name.' expects a whole number.');
    return max($min,min($max,(int)$raw));
}

function log_tool_print(array $record): void {
    $context=$record;
    foreach (['ts','level','env','module','operation','message','correlation_id','request_id'] as $key) unset($context[$key]);
    printf("%s %-8s %-18s %-22s %s\n",
        (string)($record['ts'] ?? '-'),
        strtoupper((string)($record['level'] ?? '-')),
        (string)($record['module'] ?? '-'),
        (string)($record['operation'] ?? '-'),
        (string)($record['message'] ?? '')
    );
    if ($context) echo '    '.json_encode($context,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES).PHP_EOL;
}

$command=$argv[1] ?? 'counts';

switch ($command) {
    case 'counts':
        $counts=log_level_counts(2000);
        echo 'recent records by level (last 2000 lines)'.PHP_EOL;
        foreach ($counts as $level=>$total) printf("  %-10s %d\n",$level,$total);
        printf("  write failures this process  %d\n",(int)($GLOBALS['log_write_failures'] ?? 0));
        echo '  minimum level written        '.log_min_level().PHP_EOL;
        echo '  environment                  '.log_environment().PHP_EOL;
        break;

    case 'recent':
    case 'errors':
        $filters=[
            'level'=>(string)(log_tool_option($argv,'level',$command==='errors' ? 'error' : 'debug') ?? 'debug'),
            'module'=>(string)(log_tool_option($argv,'module','') ?? ''),
            'correlation_id'=>(string)(log_tool_option($argv,'correlation','') ?? ''),
            'category'=>(string)(log_tool_option($argv,'category','') ?? ''),
        ];
        $records=log_recent($filters,log_tool_int_option($argv,'limit',50,1,1000));
        if (!$records) { echo 'no records match.'.PHP_EOL; break; }
        foreach ($records as $record) log_tool_print($record);
        break;

    case 'trace':
        $correlation=trim((string)($argv[2] ?? ''));
        if (!preg_match('/^[A-Za-z0-9._-]{8,64}$/D',$correlation)) log_tool_fail('a correlation id is required.');
        echo 'trace '.$correlation.PHP_EOL;
        echo PHP_EOL.'log lines:'.PHP_EOL;
        $records=log_recent(['correlation_id'=>$correlation],200);
        if (!$records) echo '  (none)'.PHP_EOL;
        foreach ($records as $record) log_tool_print($record);

        echo PHP_EOL.'events:'.PHP_EOL;
        $events=q('SELECT id,event_type,source_module,source_entity_type,source_entity_id,source_event_id,user_id,status,attempts,failure_category,last_error,created_at FROM gamification_events WHERE correlation_id=? ORDER BY id ASC',[$correlation])->fetchAll();
        if (!$events) echo '  (none)'.PHP_EOL;
        $eventIds=[];
        foreach ($events as $event) {
            $eventIds[]=(int)$event['id'];
            printf("  #%d %-28s %-12s user=%d source=%s/%s\n",
                (int)$event['id'],(string)$event['event_type'],(string)$event['status'],
                (int)$event['user_id'],(string)$event['source_module'],(string)$event['source_event_id']);
            if ((string)($event['failure_category'] ?? '')!=='') echo '      category '.(string)$event['failure_category'].PHP_EOL;
            if ((string)($event['last_error'] ?? '')!=='') echo '      error    '.mb_substr((string)$event['last_error'],0,160).PHP_EOL;
        }

        echo PHP_EOL.'audit trail:'.PHP_EOL;
        $audit=q('SELECT subject_type,subject_id,action,outcome,actor_type,actor_id,failure_category,detail_json,created_at FROM gamification_audit_logs WHERE correlation_id=? ORDER BY id ASC',[$correlation])->fetchAll();
        if (!$audit) echo '  (none)'.PHP_EOL;
        foreach ($audit as $row) {
            printf("  %s %-10s %-10s %s/%s %s\n",
                (string)$row['created_at'],(string)$row['action'],(string)$row['outcome'],
                (string)$row['subject_type'],(string)($row['subject_id'] ?? '-'),
                (string)($row['failure_category'] ?? ''));
            // The detail is identifiers and reason codes; it is what names a
            // badge or a rule in a row whose subject has no numeric id.
            $detail=json_decode((string)($row['detail_json'] ?? ''),true);
            if (is_array($detail) && $detail) echo '      '.json_encode($detail,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES).PHP_EOL;
        }

        echo PHP_EOL.'xp rows:'.PHP_EOL;
        if (!$eventIds) {
            echo '  (no events in this trace, so no award can reference one)'.PHP_EOL;
            break;
        }
        $placeholders=implode(',',array_fill(0,count($eventIds),'?'));
        $xp=q('SELECT id,user_id,source,source_key,amount,label,event_id,rule_id,created_at FROM xp_transactions WHERE event_id IN ('.$placeholders.') ORDER BY id ASC',$eventIds)->fetchAll();
        if (!$xp) echo '  (none)'.PHP_EOL;
        foreach ($xp as $row) {
            printf("  #%d user=%d %+d %s rule=%s event=%s %s\n",
                (int)$row['id'],(int)$row['user_id'],(int)$row['amount'],(string)$row['source'],
                (string)($row['rule_id'] ?? '-'),(string)($row['event_id'] ?? '-'),(string)$row['created_at']);
        }
        break;

    case 'where':
        echo 'directory '.log_directory().PHP_EOL;
        echo 'file      '.log_path().PHP_EOL;
        // The owner matters: a tool run as root creates a root-owned file that
        // the FPM user can no longer append to. Run the operator tools as the
        // FPM user — see docs/observability/operations-guide.md.
        $owner=@fileowner(log_path());
        $group=@filegroup(log_path());
        if ($owner!==false && $group!==false) {
            echo 'owner     '.(function_exists('posix_getpwuid') ? (posix_getpwuid($owner)['name'] ?? (string)$owner) : (string)$owner)
                .':'.(function_exists('posix_getgrgid') ? (posix_getgrgid($group)['name'] ?? (string)$group) : (string)$group).PHP_EOL;
            echo 'this user '.trim((string)@shell_exec('id -un')).PHP_EOL;
        }
        foreach (glob(log_directory().'/app-*.log*') ?: [] as $file) {
            printf("  %-40s %s bytes  %s\n",basename($file),(string)@filesize($file),gmdate('Y-m-d\TH:i:s\Z',(int)@filemtime($file)));
        }
        break;

    default:
        log_tool_fail('unknown command: '.$command);
}
