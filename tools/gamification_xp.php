<?php
declare(strict_types=1);

/*
 * Operator tool for the XP domain.
 *
 *   php tools/gamification_xp.php summary <user-id>
 *       The learner's total, level, distance to the next level and the last
 *       level transitions.
 *
 *   php tools/gamification_xp.php history <user-id> [--limit=20]
 *       The ledger, newest first. Every row names its source and its event.
 *
 *   php tools/gamification_xp.php levels [--count=20]
 *       The active curve: the XP at which each level begins.
 *
 *   php tools/gamification_xp.php rules
 *       Every reward rule, active or not. All ship inactive.
 *
 *   php tools/gamification_xp.php rule-set <event-type> --amount=<n>
 *       [--cap=<n>] [--activate] [--note="…"]
 *       Writes a new rule version. Without --activate the rule is stored but
 *       pays nothing; activating a value that no product owner approved is a
 *       decision this tool cannot make for you.
 *
 *   php tools/gamification_xp.php switch on|off
 *       The master switch. Off means the pipeline runs and nothing pays.
 *
 *   php tools/gamification_xp.php grant <user-id> --amount=<n>
 *       --reason="…" --admin=<account-id> --key=<request-key>
 *       A reasoned administrative grant. It writes its own ledger row and an
 *       audit row; it never edits an earlier award.
 *
 *   php tools/gamification_xp.php consistency
 *       Ledger rows that cannot be explained. Must be empty.
 *
 * Every command is read-only except rule-set, switch and grant.
 */

define('ROOT',getenv('APP_ROOT') ?: dirname(__DIR__));
require ROOT.'/src/app.php';

function xp_tool_fail(string $message): never {
    fwrite(STDERR,'error: '.$message.PHP_EOL);
    exit(1);
}

function xp_tool_option(array $argv,string $name,?string $default=null): ?string {
    foreach ($argv as $argument) {
        if ($argument==='--'.$name) return '1';
        if (str_starts_with($argument,'--'.$name.'=')) return substr($argument,strlen($name)+3);
    }
    return $default;
}

function xp_tool_int(array $argv,string $name,int $default,int $min,int $max): int {
    $raw=xp_tool_option($argv,$name);
    if ($raw===null) return $default;
    if (!preg_match('/^[0-9]{1,9}$/D',$raw)) xp_tool_fail('--'.$name.' expects a whole number.');
    return max($min,min($max,(int)$raw));
}

function xp_tool_user(string $raw): int {
    if (!preg_match('/^[0-9]{1,9}$/D',$raw)) xp_tool_fail('expected a user id.');
    $id=(int)$raw;
    if (!q('SELECT 1 FROM users WHERE id=?',[$id])->fetchColumn()) xp_tool_fail('user not found.');
    return $id;
}

$command=$argv[1] ?? 'summary';

switch ($command) {
    case 'summary':
        $userId=xp_tool_user((string)($argv[2] ?? ''));
        $summary=xp_summary($userId);
        printf("user %d\n  xp %d\n  level %d (from %d, next at %d, %d remaining)\n  progress %d%%\n  formula version %d\n  reward rules %s\n",
            $userId,$summary['xp'],$summary['level'],$summary['floor'],$summary['next'],$summary['remaining'],$summary['progress'],$summary['formula_version'],$summary['rules_enabled'] ? 'ENABLED' : 'disabled');
        foreach (xp_level_history($userId,10) as $row) printf("  reached level %d at %s (formula v%d)\n",(int)$row['level'],(string)$row['created_at'],(int)$row['formula_version']);
        break;

    case 'history':
        $userId=xp_tool_user((string)($argv[2] ?? ''));
        $limit=xp_tool_int($argv,'limit',20,1,200);
        $page=xp_history($userId,1,$limit);
        if (!$page['items']) { echo 'no awards.'.PHP_EOL; break; }
        foreach ($page['items'] as $row) {
            printf("%-19s %-12s %+5d  %-24s event=%s rule=%s v%s\n",(string)$row['created_at'],(string)$row['source'],(int)$row['amount'],mb_substr((string)$row['source_key'],0,24),(string)($row['event_id'] ?? '-'),(string)($row['rule_id'] ?? '-'),(string)($row['rule_version'] ?? '-'));
        }
        printf("total %d XP in %d rows\n",$page['total'],$page['total']);
        break;

    case 'levels':
        $count=xp_tool_int($argv,'count',20,2,60);
        $model=xp_level_model();
        printf("model %s v%d\n",$model['model'],$model['version']);
        for ($level=1;$level<=$count;$level++) printf("  level %-4d starts at %d\n",$level,xp_level_threshold($level));
        break;

    case 'rules':
        $rows=xp_rules_all();
        if (!$rows) { echo 'no rules; every XP handler answers "skip".'.PHP_EOL; break; }
        foreach ($rows as $row) printf("%-30s %-10s %5d XP  v%d  %s%s\n",(string)$row['event_type'],(string)$row['variant_key'],(int)$row['xp_amount'],(int)$row['rule_version'],(int)$row['active']===1 ? 'ACTIVE' : 'inactive',(string)($row['daily_cap'] ?? '')!=='' ? '  cap '.$row['daily_cap'] : '');
        break;

    case 'rule-set':
        $eventType=trim((string)($argv[2] ?? ''));
        if (gamification_event_definition($eventType)===null) xp_tool_fail('unknown event type.');
        $amount=xp_tool_int($argv,'amount',-1,0,100000);
        if ($amount<0) xp_tool_fail('rule-set needs --amount=<n>.');
        $cap=xp_tool_option($argv,'cap');
        $note=mb_substr((string)xp_tool_option($argv,'note',''),0,255);
        $activate=xp_tool_option($argv,'activate')==='1';
        $version=(int)q('SELECT COALESCE(MAX(rule_version),0)+1 FROM reward_rules WHERE event_type=? AND variant_key=?',[$eventType,''])->fetchColumn();
        $pdo=db();
        $pdo->beginTransaction();
        try {
            if ($activate) q("UPDATE reward_rules SET active=0 WHERE event_type=? AND variant_key=''",[$eventType]);
            q('INSERT INTO reward_rules(event_type,variant_key,xp_amount,active,rule_version,daily_cap,note) VALUES (?,?,?,?,?,?,?)',[
                $eventType,'',$amount,$activate?1:0,$version,$cap!==null && preg_match('/^[0-9]{1,9}$/D',$cap) ? (int)$cap : null,$note,
            ]);
            gamification_audit_log([
                'subject_type'=>'reward_rule','subject_id'=>(int)db()->lastInsertId(),
                'action'=>'accepted','outcome'=>'success','actor_type'=>'admin',
                'detail_json'=>['event_type'=>$eventType,'amount'=>$amount,'rule_version'=>$version,'active'=>$activate,'note'=>$note],
            ]);
            $pdo->commit();
        } catch (Throwable $error) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            xp_tool_fail($error->getMessage());
        }
        printf("rule %s v%d = %d XP, %s\n",$eventType,$version,$amount,$activate?'ACTIVE':'inactive');
        break;

    case 'switch':
        $value=trim((string)($argv[2] ?? ''));
        if (!in_array($value,['on','off'],true)) xp_tool_fail('switch needs on or off.');
        $flag=$value==='on' ? '1' : '0';
        $now=gmdate('Y-m-d H:i:s');
        $upsert=db()->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'
            ? "INSERT INTO gamification_config(skey,svalue,updated_at) VALUES ('xp_rules_enabled',?,?) ON DUPLICATE KEY UPDATE svalue=VALUES(svalue),updated_at=VALUES(updated_at)"
            : "INSERT INTO gamification_config(skey,svalue,updated_at) VALUES ('xp_rules_enabled',?,?) ON CONFLICT(skey) DO UPDATE SET svalue=excluded.svalue,updated_at=excluded.updated_at";
        q($upsert,[$flag,$now]);
        gamification_audit_log(['subject_type'=>'gamification_config','subject_id'=>null,'action'=>'accepted','outcome'=>'success','actor_type'=>'admin','detail_json'=>['xp_rules_enabled'=>$flag]]);
        echo 'xp rules '.($value==='on' ? 'ENABLED' : 'disabled').PHP_EOL;
        break;

    case 'grant':
        $userId=xp_tool_user((string)($argv[2] ?? ''));
        $amount=xp_tool_int($argv,'amount',-1,1,100000);
        if ($amount<0) xp_tool_fail('grant needs --amount=<n>.');
        $reason=(string)xp_tool_option($argv,'reason','');
        $admin=(string)xp_tool_option($argv,'admin','');
        $key=(string)xp_tool_option($argv,'key','');
        if ($admin==='' || !preg_match('/^[0-9]{1,9}$/D',$admin)) xp_tool_fail('grant needs --admin=<account id>.');
        if ($key==='') xp_tool_fail('grant needs --key=<request key>.');
        try {
            $result=xp_admin_grant($userId,$amount,$reason,(int)$admin,$key);
        } catch (InvalidArgumentException $error) {
            xp_tool_fail($error->getMessage());
        }
        printf("granted %s; total %d, level %d\n",$result['already'] ? 'already (no change)' : 'yes',$result['total'],$result['level']['level']);
        break;

    case 'consistency':
        $rows=xp_consistency_report();
        if (!$rows) { echo 'ledger is consistent.'.PHP_EOL; break; }
        foreach ($rows as $row) printf("user %d: total %d over %d rows\n",(int)$row['user_id'],(int)$row['ledger_total'],(int)$row['rows']);
        break;

    default:
        xp_tool_fail('unknown command; see the header of this file.');
}
