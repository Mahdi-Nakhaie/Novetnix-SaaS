<?php
declare(strict_types=1);

/*
 * Operator tool for badges and medals.
 *
 * A badge is a product decision, so no definition ships with the code. This is
 * how an operator adds one once it is approved. It is a shell tool, not a page:
 * the admin surface for badges is a separate, later decision (B-05), and this
 * task does not build frontend.
 *
 *   php tools/gamification_badges.php list [--all]
 *       Every definition with its condition, state and award count. `--all`
 *       includes the inactive ones (the default already shows them; the flag is
 *       accepted for symmetry with the other tools).
 *
 *   php tools/gamification_badges.php define <key> --title="..." --event=<type>
 *                                     --threshold=<n> [--kind=badge|medal]
 *                                     [--category=learning] [--description="..."]
 *                                     [--order=<n>] [--active]
 *       Creates an inactive definition. `--active` enables it immediately, which
 *       is the only way a new definition starts awarding.
 *
 *   php tools/gamification_badges.php update <key> [--title=...] [--event=...]
 *                                     [--threshold=...] [--description=...]
 *                                     [--category=...] [--order=...]
 *       Edits a definition. A changed condition bumps rules_version, so an
 *       award always names the rule it was granted under.
 *
 *   php tools/gamification_badges.php enable <key>
 *   php tools/gamification_badges.php disable <key>
 *
 *   php tools/gamification_badges.php summary [--user=<id>]
 *       Definition counts and awards; with --user, that learner's own summary.
 *
 *   php tools/gamification_badges.php events
 *       The event types a definition may target, with the ones that already
 *       have a handler.
 *
 * Every command is read-only except define, update, enable and disable, and
 * each of those is idempotent.
 */

define('ROOT',getenv('APP_ROOT') ?: dirname(__DIR__));
require ROOT.'/src/app.php';

function badge_tool_fail(string $message): never {
    fwrite(STDERR,'error: '.$message.PHP_EOL);
    exit(1);
}

function badge_tool_option(array $argv,string $name,?string $default=null): ?string {
    foreach ($argv as $argument) {
        if ($argument==='--'.$name) return '1';
        if (str_starts_with($argument,'--'.$name.'=')) return substr($argument,strlen($name)+3);
    }
    return $default;
}

function badge_tool_int(array $argv,string $name,?int $default=null): ?int {
    $raw=badge_tool_option($argv,$name);
    if ($raw===null) return $default;
    if (!preg_match('/^-?[0-9]{1,6}$/D',$raw)) badge_tool_fail('--'.$name.' expects a whole number.');
    return (int)$raw;
}

function badge_tool_print(array $definition,int $awards=0): void {
    printf("%-24s %-6s %-9s %-30s %-6s %s\n",
        $definition['key'],
        $definition['kind'],
        $definition['active'] ? 'active' : 'inactive',
        (string)($definition['criteria']['event_type'] ?? '-').' × '.($definition['criteria']['threshold'] ?? 0),
        'v'.(string)$definition['rules_version'],
        $awards.' award(s)'
    );
    printf("    %s\n",(string)$definition['title']);
}

$command=$argv[1] ?? 'list';

switch ($command) {
    case 'list':
        $stats=[];
        foreach (badge_stats(100)['items'] as $item) $stats[$item['key']]=$item['awards'];
        $definitions=badge_definitions_all();
        if (!$definitions) {
            echo 'no badge definitions.'.PHP_EOL;
            echo 'A badge is a product decision: add one with `define` once it is approved.'.PHP_EOL;
            break;
        }
        foreach ($definitions as $definition) badge_tool_print($definition,$stats[$definition['key']] ?? 0);
        break;

    case 'define':
        $key=trim((string)($argv[2] ?? ''));
        if ($key==='') badge_tool_fail('a badge key is required: define <key> --title=... --event=... --threshold=...');
        $result=badge_definition_create([
            'key'=>$key,
            'title'=>(string)(badge_tool_option($argv,'title','') ?? ''),
            'description'=>(string)(badge_tool_option($argv,'description','') ?? ''),
            'kind'=>(string)(badge_tool_option($argv,'kind','badge') ?? 'badge'),
            'category'=>(string)(badge_tool_option($argv,'category','general') ?? 'general'),
            'criteria'=>[
                'event_type'=>(string)(badge_tool_option($argv,'event','') ?? ''),
                'metric'=>'count',
                'threshold'=>(int)(badge_tool_int($argv,'threshold') ?? 0),
            ],
            'active'=>badge_tool_option($argv,'active')!==null,
            'sort_order'=>(int)(badge_tool_int($argv,'order',0) ?? 0),
        ]);
        if (!$result['ok']) badge_tool_fail($result['message']);
        echo 'created '.$result['definition']['key'].' ('.($result['definition']['active'] ? 'active' : 'inactive').').'.PHP_EOL;
        break;

    case 'update':
        $key=trim((string)($argv[2] ?? ''));
        if ($key==='') badge_tool_fail('a badge key is required: update <key> [--title=...]');
        $changes=[];
        foreach (['title','description','kind','category'] as $field) {
            $value=badge_tool_option($argv,$field);
            if ($value!==null) $changes[$field]=$value;
        }
        $order=badge_tool_int($argv,'order');
        if ($order!==null) $changes['sort_order']=$order;
        $eventType=badge_tool_option($argv,'event');
        $threshold=badge_tool_int($argv,'threshold');
        if ($eventType!==null || $threshold!==null) {
            $existing=badge_definition_by_key($key);
            if ($existing===null) badge_tool_fail('badge not found.');
            $changes['criteria']=[
                'event_type'=>$eventType ?? (string)($existing['criteria']['event_type'] ?? ''),
                'metric'=>'count',
                'threshold'=>$threshold ?? (int)($existing['criteria']['threshold'] ?? 0),
            ];
        }
        if (!$changes) badge_tool_fail('nothing to change.');
        $result=badge_definition_update($key,$changes);
        if (!$result['ok']) badge_tool_fail($result['message']);
        echo 'updated '.$key.' (rules version '.$result['definition']['rules_version'].')'.($result['criteria_changed'] ? ', condition changed' : '').'.'.PHP_EOL;
        break;

    case 'enable':
    case 'disable':
        $key=trim((string)($argv[2] ?? ''));
        if ($key==='') badge_tool_fail('a badge key is required.');
        $result=badge_definition_set_active($key,$command==='enable');
        if (!$result['ok']) badge_tool_fail($result['message']);
        echo $key.' is now '.($command==='enable' ? 'active' : 'inactive').($result['changed'] ? '.' : ' (unchanged).').PHP_EOL;
        break;

    case 'summary':
        $stats=badge_stats(100);
        printf("definitions %d (%d active), awards %d\n",$stats['definitions'],$stats['active'],$stats['awards']);
        foreach ($stats['items'] as $item) {
            printf("  %-24s %-6s %-9s %-30s %d award(s)%s\n",
                $item['key'],$item['kind'],$item['active'] ? 'active' : 'inactive',
                $item['event_type'].' × '.$item['threshold'],$item['awards'],
                $item['has_handler'] ? '' : '  (no handler for this event type)');
        }
        $userId=badge_tool_int($argv,'user');
        if ($userId!==null) {
            $summary=badge_summary($userId);
            printf("user %d: %d of %d earned (badge %d, medal %d)\n",$userId,$summary['earned'],$summary['total'],$summary['by_kind']['badge'] ?? 0,$summary['by_kind']['medal'] ?? 0);
        }
        break;

    case 'events':
        $handled=array_flip(gamification_handler_types());
        foreach (gamification_event_types() as $eventType) {
            printf("%-32s %s\n",$eventType,isset($handled[$eventType]) ? 'handled' : '-');
        }
        break;

    default:
        badge_tool_fail('unknown command: '.$command);
}
