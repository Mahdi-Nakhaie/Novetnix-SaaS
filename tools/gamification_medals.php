<?php
declare(strict_types=1);

/*
 * Operator tool for the global Skill Medal.
 *
 * A medal rank is a trusted assignment, so the only write command here demands
 * an active administrator account — exactly as `gamification_events.php retry`
 * does — and every change is written to the audit trail. There is no HTTP route
 * that can do this.
 *
 *   php tools/gamification_medals.php ranks
 *       The seven approved ranks with their order and current holder count.
 *
 *   php tools/gamification_medals.php user <user-id>
 *       One learner's current rank, whether they have none, and the history.
 *
 *   php tools/gamification_medals.php history <user-id> [--limit=50]
 *       The rank history only.
 *
 *   php tools/gamification_medals.php assign <user-id> <rank-key>
 *                                           --admin=<account-id>
 *                                           --reason="..." [--source=manual]
 *       Assigns a rank. Requires an existing, active administrator account.
 *       Assigning the rank the learner already holds is a no-op, not an error.
 *
 *   php tools/gamification_medals.php summary
 *       Rank counts and holders, and whether automatic calculation is on.
 */

define('ROOT',getenv('APP_ROOT') ?: dirname(__DIR__));
require ROOT.'/src/app.php';

function medal_tool_fail(string $message): never {
    fwrite(STDERR,'error: '.$message.PHP_EOL);
    exit(1);
}

function medal_tool_option(array $argv,string $name,?string $default=null): ?string {
    foreach ($argv as $argument) {
        if ($argument==='--'.$name) return '1';
        if (str_starts_with($argument,'--'.$name.'=')) return substr($argument,strlen($name)+3);
    }
    return $default;
}

function medal_tool_int_option(array $argv,string $name,int $default,int $min,int $max): int {
    $raw=medal_tool_option($argv,$name);
    if ($raw===null) return $default;
    if (!preg_match('/^[0-9]{1,9}$/D',$raw)) medal_tool_fail('--'.$name.' expects a whole number.');
    return max($min,min($max,(int)$raw));
}

$command=$argv[1] ?? 'ranks';

switch ($command) {
    case 'ranks':
        foreach (medal_ranks_all() as $rank) {
            $holders=(int)q('SELECT COUNT(*) FROM user_medals WHERE rank_key=?',[$rank['key']])->fetchColumn();
            printf("%d %-12s %-10s %-12s %s (%d holder(s))\n",$rank['order'],$rank['key'],$rank['title_en'],$rank['title'],$rank['active'] ? 'active' : 'inactive',$holders);
        }
        break;

    case 'user':
        $userId=medal_tool_int_option($argv,'user',(int)($argv[2] ?? 0),0,2147483647);
        if ($userId<=0) medal_tool_fail('a user id is required: user <user-id>');
        $current=medal_current($userId);
        if ($current===null) {
            echo 'no earned rank'.PHP_EOL;
        } else {
            printf("current %s (%s / %s) assigned %s, rule v%d\n",$current['key'],$current['title_en'],$current['title'],$current['assigned_at'],$current['rule_version']);
            printf("  reason: %s\n  source: %s (%s)\n",$current['reason'],$current['source'],$current['assigned_by']);
        }
        $history=medal_history($userId,50);
        if (!$history) { echo 'no history'.PHP_EOL; break; }
        echo 'history:'.PHP_EOL;
        foreach ($history as $entry) {
            printf("  %s %s → %s  %s\n",$entry['created_at'],$entry['previous_rank'] ?? '-',$entry['new_rank'],$entry['reason']);
        }
        break;

    case 'history':
        $userId=(int)($argv[2] ?? 0);
        if ($userId<=0) medal_tool_fail('a user id is required: history <user-id>');
        $history=medal_history($userId,medal_tool_int_option($argv,'limit',50,1,200));
        if (!$history) { echo 'no history'.PHP_EOL; break; }
        foreach ($history as $entry) {
            printf("%s %-12s → %-12s v%d %s/%s  %s\n",$entry['created_at'],$entry['previous_rank'] ?? '-',$entry['new_rank'],$entry['rule_version'],$entry['assigned_by'],$entry['source'],$entry['reason']);
        }
        break;

    case 'assign':
        $userId=(int)($argv[2] ?? 0);
        $rankKey=trim((string)($argv[3] ?? ''));
        if ($userId<=0 || $rankKey==='') medal_tool_fail('usage: assign <user-id> <rank-key> --admin=<account-id> --reason="..."');
        $adminId=(int)(medal_tool_option($argv,'admin','0') ?? '0');
        $reason=(string)(medal_tool_option($argv,'reason','') ?? '');
        $source=(string)(medal_tool_option($argv,'source','manual') ?? 'manual');
        if ($adminId<=0) medal_tool_fail('an active administrator is required: --admin=<account-id>');
        if (trim($reason)==='') medal_tool_fail('a reason is required: --reason="..."');
        try {
            $result=medal_assign_authorized($userId,$rankKey,$reason,$source,$adminId);
        } catch (InvalidArgumentException $error) {
            medal_tool_fail($error->getMessage());
        }
        echo $result['message'].PHP_EOL;
        if ($result['ok']) printf("previous %s, now %s\n",$result['previous'] ?? '-',$result['rank']);
        else exit(1);
        break;

    case 'summary':
        $stats=medal_stats(20);
        printf("%d rank(s), %d active, %d assignment(s), automatic calculation %s\n",$stats['ranks'],$stats['active'],$stats['assigned'],$stats['auto_enabled'] ? 'ON' : 'off');
        foreach ($stats['items'] as $item) {
            printf("  %d %-12s %-10s %-12s %d holder(s)\n",$item['order'],$item['key'],$item['title_en'],$item['title'],$item['holders']);
        }
        break;

    default:
        medal_tool_fail('unknown command: '.$command);
}
