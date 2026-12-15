<?php
declare(strict_types=1);

/*
 * Operator tool for the NEXA wallet.
 *
 * The ledger has no HTTP write route. Every balance change is an audited
 * operator adjustment that requires an existing, active administrator account,
 * exactly as tools/gamification_medals.php does for a medal rank:
 *
 *   php tools/gamification_nexa.php balance <user-id>
 *       Balance, lifetime credited/debited and number of movements.
 *
 *   php tools/gamification_nexa.php history <user-id> [--limit=50]
 *       The ledger, newest first.
 *
 *   php tools/gamification_nexa.php adjust <user-id> <amount>
 *                                       --admin=<account-id>
 *                                       --reason="..." [--source=manual] [--key=...]
 *       Posts one adjustment. <amount> is signed (+ credit, - debit) and the
 *       balance may never go below zero. Repeating the same --key is a no-op.
 *
 *   php tools/gamification_nexa.php stats
 *       Ledger totals and whether any negative balance exists (healthy = 0).
 */

define('ROOT',getenv('APP_ROOT') ?: dirname(__DIR__));
require ROOT.'/src/app.php';

function nexa_tool_fail(string $message): never {
    fwrite(STDERR,'error: '.$message.PHP_EOL);
    exit(1);
}

function nexa_tool_option(array $argv,string $name,?string $default=null): ?string {
    foreach ($argv as $argument) {
        if ($argument==='--'.$name) return '1';
        if (str_starts_with($argument,'--'.$name.'=')) return substr($argument,strlen($name)+3);
    }
    return $default;
}

function nexa_tool_int_option(array $argv,string $name,int $default,int $min,int $max): int {
    $raw=nexa_tool_option($argv,$name);
    if ($raw===null) return $default;
    if (!preg_match('/^-?[0-9]{1,12}$/D',$raw)) nexa_tool_fail('--'.$name.' expects a whole number.');
    return max($min,min($max,(int)$raw));
}

$command=$argv[1] ?? 'stats';

switch ($command) {
    case 'balance':
        $userId=(int)($argv[2] ?? 0);
        if ($userId<=0) nexa_tool_fail('usage: balance <user-id>');
        $summary=nexa_summary($userId);
        printf("balance %d NEXA · credited %d · debited %d\n",$summary['balance'],$summary['earned_total'],$summary['spent_total']);
        break;

    case 'history':
        $userId=(int)($argv[2] ?? 0);
        if ($userId<=0) nexa_tool_fail('usage: history <user-id> [--limit=50]');
        $limit=nexa_tool_int_option($argv,'limit',50,1,50);
        $page=nexa_history($userId,1,$limit);
        if (!$page['items']) { echo 'no transactions'.PHP_EOL; break; }
        foreach ($page['items'] as $entry) {
            printf("#%d %s %+d NEXA %-6s %s/%s  %s\n",$entry['id'],$entry['created_at'],$entry['amount'],$entry['kind'],$entry['source'],$entry['direction'],$entry['reason']);
        }
        break;

    case 'adjust':
        $userId=(int)($argv[2] ?? 0);
        $amountRaw=(string)($argv[3] ?? '');
        if ($userId<=0 || !preg_match('/^[+-]?[0-9]{1,10}$/D',$amountRaw)) nexa_tool_fail('usage: adjust <user-id> <signed-amount> --admin=<account-id> --reason="..."');
        $amount=(int)$amountRaw;
        $adminId=(int)(nexa_tool_option($argv,'admin','0') ?? '0');
        $reason=(string)(nexa_tool_option($argv,'reason','') ?? '');
        $source=(string)(nexa_tool_option($argv,'source','manual') ?? 'manual');
        $sourceKey=nexa_tool_option($argv,'key');
        if ($adminId<=0) nexa_tool_fail('an active administrator is required: --admin=<account-id>');
        if (trim($reason)==='') nexa_tool_fail('a reason is required: --reason="..."');
        try {
            $result=nexa_adjust_authorized($userId,$amount,$reason,$adminId,$source,$sourceKey);
        } catch (InvalidArgumentException $error) {
            nexa_tool_fail($error->getMessage());
        }
        echo $result['message'].PHP_EOL;
        if ($result['ok']) printf("entry #%s, balance %d NEXA%s\n",$result['entry_id'] ?? '-',$result['balance'],$result['duplicate'] ? ' (duplicate ignored)' : '');
        else exit(1);
        break;

    case 'stats':
        $stats=nexa_stats();
        printf("%d entry(ies), %d holder(s), credited %d, debited %d, negative balances %d\n",$stats['entries'],$stats['holders'],$stats['credited'],$stats['debited'],$stats['negative_balances']);
        break;

    default:
        nexa_tool_fail('unknown command: '.$command);
}
