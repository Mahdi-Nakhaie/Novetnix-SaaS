<?php
declare(strict_types=1);

/*
 * Operator tool for the gamification event engine.
 *
 * The engine has no admin UI in this release, by design: the event pipeline is
 * infrastructure, and a page that shows it would be a gamification admin
 * surface nobody asked for. What an operator still needs is a way to see what
 * the engine recorded, why an event failed, and to retry one after fixing the
 * cause. This tool is that interface, and it runs only from a shell on the
 * server.
 *
 *   php tools/gamification_events.php summary
 *       Status counts, registered types, and the handlers currently attached.
 *
 *   php tools/gamification_events.php list [--status=failed] [--type=learning.lesson_completed]
 *                                     [--user=12] [--limit=50]
 *       Recent events, newest first.
 *
 *   php tools/gamification_events.php inspect <event-key>
 *       One event with its full audit trail.
 *
 *   php tools/gamification_events.php failures [--limit=50]
 *       Events that ended failed or skipped, with their reason.
 *
 *   php tools/gamification_events.php diagnose [--limit=20]
 *       Everything an operator checks first: counts by status, events that are
 *       due or scheduled, stale claims, types with no handler, repeated
 *       failures and XP-linked failures. Read-only.
 *
 *   php tools/gamification_events.php retry <event-id> --admin=<account-id>
 *       Resets a failed event to pending and records who asked. An existing,
 *       active administrator account is required, exactly as an admin page
 *       would require.
 *
 *   php tools/gamification_events.php process [--limit=50]
 *       Processes events that are eligible now. Safe to run repeatedly.
 *
 *   php tools/gamification_events.php recover [--seconds=300]
 *       Returns events abandoned by a dead process to the queue.
 *
 * Every command is read-only except retry, process and recover, and each of
 * those is idempotent.
 */

define('ROOT',getenv('APP_ROOT') ?: dirname(__DIR__));
require ROOT.'/src/app.php';

function gm_tool_fail(string $message): never {
    fwrite(STDERR,'error: '.$message.PHP_EOL);
    exit(1);
}

function gm_tool_option(array $argv,string $name,?string $default=null): ?string {
    foreach ($argv as $argument) {
        if ($argument==='--'.$name) return '1';
        if (str_starts_with($argument,'--'.$name.'=')) return substr($argument,strlen($name)+3);
    }
    return $default;
}

function gm_tool_int_option(array $argv,string $name,int $default,int $min,int $max): int {
    $raw=gm_tool_option($argv,$name);
    if ($raw===null) return $default;
    if (!preg_match('/^[0-9]{1,9}$/D',$raw)) gm_tool_fail('--'.$name.' expects a whole number.');
    return max($min,min($max,(int)$raw));
}

function gm_tool_print_event(array $row): void {
    printf("%-8s %-28s %-10s %-7s %-6s %s\n",
        (string)$row['id'],
        (string)$row['event_type'],
        (string)$row['status'],
        'try '.(string)$row['attempts'],
        (string)($row['failure_category'] ?? '-'),
        (string)$row['created_at']
    );
}

$command=$argv[1] ?? 'summary';

switch ($command) {
    case 'summary':
        $counts=gamification_event_status_counts();
        echo 'gamification event engine'.PHP_EOL;
        foreach ($counts as $status=>$total) printf("  %-12s %d\n",$status,$total);
        echo '  registered handlers: '.(gamification_handler_types() ? implode(', ',gamification_handler_types()) : '(none — events are recorded and skipped until a module attaches a handler)').PHP_EOL;
        echo '  declared types: '.count(gamification_event_types()).PHP_EOL;
        echo '  allowed sources: '.implode(', ',gamification_event_sources()).PHP_EOL;
        break;

    case 'list':
        $rows=gamification_events_inspect([
            'status'=>(string)(gm_tool_option($argv,'status','') ?? ''),
            'event_type'=>(string)(gm_tool_option($argv,'type','') ?? ''),
            'user_id'=>(string)(gm_tool_option($argv,'user','') ?? ''),
            'limit'=>gm_tool_int_option($argv,'limit',50,1,200),
        ]);
        if (!$rows) { echo 'no events match.'.PHP_EOL; break; }
        foreach ($rows as $row) gm_tool_print_event($row);
        break;

    case 'diagnose':
        $report=gamification_event_diagnostics(gm_tool_int_option($argv,'limit',20,1,100));
        echo 'gamification diagnostics at '.$report['generated_at'].PHP_EOL;
        echo ($report['healthy'] ? '  state: healthy' : '  state: needs attention').PHP_EOL;
        echo '  counts by status:'.PHP_EOL;
        foreach ($report['counts'] as $status=>$total) printf("    %-12s %d\n",$status,$total);
        printf("  pending due now      %d\n  pending scheduled    %d\n  stale processing     %d\n",$report['pending_due'],$report['pending_scheduled'],$report['stale_processing_count']);
        if ($report['oldest_pending_age_seconds']!==null) printf("  oldest pending       %d min\n",(int)floor($report['oldest_pending_age_seconds']/60));
        if ($report['without_handler']) {
            echo '  types with no handler and work waiting:'.PHP_EOL;
            foreach ($report['without_handler'] as $type=>$byStatus) {
                $parts=[];
                foreach ($byStatus as $status=>$total) $parts[]=$status.'='.$total;
                printf("    %-32s %s\n",$type,implode(' ',$parts));
            }
        }
        if ($report['stale_processing']) {
            echo '  stale claims:'.PHP_EOL;
            foreach ($report['stale_processing'] as $row) printf("    #%d %s locked %s by %s\n",(int)$row['id'],(string)$row['event_type'],(string)$row['locked_at'],(string)($row['locked_by'] ?? '-'));
        }
        if ($report['repeated_failures']) {
            echo '  repeated failures:'.PHP_EOL;
            foreach ($report['repeated_failures'] as $row) {
                printf("    #%d %-28s try=%d %s\n",(int)$row['id'],(string)$row['event_type'],(int)$row['attempts'],(string)($row['failure_category'] ?? '-'));
                if ((string)($row['last_error'] ?? '')!=='') echo '        '.mb_substr((string)$row['last_error'],0,140).PHP_EOL;
            }
        }
        if ($report['xp_failures']) {
            echo '  XP-linked failures:'.PHP_EOL;
            foreach ($report['xp_failures'] as $row) {
                printf("    #%d %-28s user=%d source=%s %s\n",(int)$row['id'],(string)$row['event_type'],(int)$row['user_id'],(string)$row['source_event_id'],(string)($row['failure_category'] ?? '-'));
            }
        }
        if (function_exists('badge_stats')) {
            $badges=badge_stats(20);
            printf("  badges               %d definition(s), %d active, %d award(s), %d earned tier(s), policy %s\n",
                $badges['definitions'],$badges['active'],$badges['awards'],$badges['earned_tiers'],$badges['progression_policy']);
            foreach ($badges['items'] as $item) {
                if (!$item['has_handler'] && $item['event_type']!=='') printf("    no handler for %-28s (badge %s)\n",$item['event_type'],$item['key']);
                if ($item['active'] && !$item['rule_approved']) printf("    active but unapproved %-20s (badge %s)\n",'',$item['key']);
            }
        }
        if (function_exists('medal_stats')) {
            $medals=medal_stats(20);
            printf("  medals               %d rank(s), %d active, %d assigned, automatic %s\n",$medals['ranks'],$medals['active'],$medals['assigned'],$medals['auto_enabled'] ? 'ON' : 'off');
        }
        if (!$report['recent_failures']) echo '  no failed or skipped events.'.PHP_EOL;
        break;

    case 'failures':
        $rows=gamification_event_recent_failures(gm_tool_int_option($argv,'limit',50,1,200));
        if (!$rows) { echo 'no failed or skipped events.'.PHP_EOL; break; }
        foreach ($rows as $row) {
            gm_tool_print_event($row);
            if ((string)($row['last_error'] ?? '')!=='') echo '    '.mb_substr((string)$row['last_error'],0,160).PHP_EOL;
        }
        break;

    case 'inspect':
        $key=trim((string)($argv[2] ?? ''));
        $event=gamification_event_by_key($key);
        if ($event===null) gm_tool_fail('event not found.');
        echo 'event '.$event['event_key'].PHP_EOL;
        printf("  type        %s\n  source      %s / %s / %s\n  user        %d\n  occurred    %s\n  status      %s (attempts %d)\n",
            (string)$event['event_type'],(string)$event['source_module'],(string)$event['source_entity_type'],
            (string)$event['source_event_id'],(int)$event['user_id'],(string)$event['occurred_at'],
            (string)$event['status'],(int)$event['attempts']);
        if ((string)($event['failure_category'] ?? '')!=='') echo '  failure     '.$event['failure_category'].PHP_EOL;
        if ((string)($event['last_error'] ?? '')!=='') echo '  error       '.$event['last_error'].PHP_EOL;
        echo '  payload     '.json_encode($event['payload'],JSON_UNESCAPED_UNICODE).PHP_EOL;
        echo '  audit trail:'.PHP_EOL;
        foreach (gamification_event_audit_trail((int)$event['id']) as $entry) {
            printf("    %-19s %-10s %-10s %s\n",(string)$entry['created_at'],(string)$entry['action'],(string)$entry['outcome'],(string)($entry['failure_category'] ?? ''));
        }
        break;

    case 'retry':
        $eventId=(int)($argv[2] ?? 0);
        $admin=gm_tool_option($argv,'admin');
        if ($eventId<=0) gm_tool_fail('retry needs an event id.');
        if ($admin===null || !preg_match('/^[0-9]{1,9}$/D',$admin)) gm_tool_fail('retry needs --admin=<account id>.');
        try {
            $result=gamification_event_retry($eventId,(int)$admin);
        } catch (InvalidArgumentException $error) {
            gm_tool_fail($error->getMessage());
        }
        echo $result['message'].PHP_EOL;
        break;

    case 'process':
        $results=gamification_events_process_pending(gm_tool_int_option($argv,'limit',50,1,500));
        if (!$results) { echo 'nothing to process.'.PHP_EOL; break; }
        foreach ($results as $result) printf("%-8s %-12s %s\n",(string)($result['event_id'] ?? '-'),(string)$result['reason'],(string)$result['message']);
        break;

    case 'recover':
        $seconds=gm_tool_int_option($argv,'seconds',GAMIFICATION_STALE_LOCK_SECONDS,60,86400);
        printf("recovered %d event(s)\n",gamification_events_recover_stale($seconds));
        break;

    default:
        gm_tool_fail('unknown command; see the header of this file.');
}
