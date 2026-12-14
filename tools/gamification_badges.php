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
 *   php tools/gamification_badges.php tiers [<badge-key>]
 *       The six approved tier identities, and the tiers one badge uses.
 *
 *   php tools/gamification_badges.php tier-set <badge-key> <tier-key>
 *                                     --event=<type> --threshold=<n>
 *                                     [--approved] [--active]
 *       Configures one tier of one badge. Without --approved and --active the
 *       association exists but can award nothing.
 *
 *   php tools/gamification_badges.php history <user-id>
 *       The learner's earned badges and earned tiers, oldest order first.
 *
 * Every command is read-only except define, update, enable, disable and
 * tier-set, and each of those is idempotent.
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

function badge_tool_print(array $definition,int $awards=0,int $tiers=0): void {
    $state=!$definition['catalog_active'] ? 'not-catalog' : (!$definition['active'] ? 'inactive' : ($definition['rule_approved'] ? 'earnable' : 'unapproved'));
    printf("%-22s %-6s %-12s %-26s %-6s %d award(s) %d tier(s)\n",
        $definition['key'],
        $definition['kind'],
        $state,
        (string)($definition['criteria']['event_type'] ?? '-').' × '.($definition['criteria']['threshold'] ?? 0),
        'v'.(string)$definition['rules_version'],
        $awards,$tiers
    );
    printf("    %s%s\n",(string)$definition['title'],$definition['title_en']!=='' ? ' / '.$definition['title_en'] : '');
}

$command=$argv[1] ?? 'list';

switch ($command) {
    case 'list':
        $stats=[];
        foreach (badge_stats(100)['items'] as $item) $stats[$item['key']]=$item;
        $definitions=badge_definitions_all();
        if (!$definitions) {
            echo 'no badge definitions.'.PHP_EOL;
            echo 'A badge is a product decision: add one with `define` once it is approved,'.PHP_EOL;
            echo 'or seed the approved identities with tools/gamification_catalog.php seed.'.PHP_EOL;
            break;
        }
        foreach ($definitions as $definition) {
            $row=$stats[$definition['key']] ?? null;
            badge_tool_print($definition,$row['awards'] ?? 0,$row['tiers'] ?? 0);
        }
        break;

    case 'define':
        $key=trim((string)($argv[2] ?? ''));
        if ($key==='') badge_tool_fail('a badge key is required: define <key> --title=... --event=... --threshold=...');
        $result=badge_definition_create([
            'key'=>$key,
            'title'=>(string)(badge_tool_option($argv,'title','') ?? ''),
            'title_en'=>(string)(badge_tool_option($argv,'title-en','') ?? ''),
            'description'=>(string)(badge_tool_option($argv,'description','') ?? ''),
            'description_en'=>(string)(badge_tool_option($argv,'description-en','') ?? ''),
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
        // The bilingual pair is written with the dash spelling the other tools
        // already use for multi-word options.
        $titleEn=badge_tool_option($argv,'title-en');
        if ($titleEn!==null) $changes['title_en']=$titleEn;
        $descriptionEn=badge_tool_option($argv,'description-en');
        if ($descriptionEn!==null) $changes['description_en']=$descriptionEn;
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
            printf("user %d: %d of %d earned (badge %d, medal %d), progression policy %s\n",$userId,$summary['earned'],$summary['total'],$summary['by_kind']['badge'] ?? 0,$summary['by_kind']['medal'] ?? 0,$stats['progression_policy']);
        }
        break;

    case 'events':
        $handled=array_flip(gamification_handler_types());
        foreach (gamification_event_types() as $eventType) {
            printf("%-32s %s\n",$eventType,isset($handled[$eventType]) ? 'handled' : '-');
        }
        break;

    case 'tiers':
        $badgeKey=trim((string)($argv[2] ?? ''));
        if ($badgeKey==='') {
            echo 'tier catalog:'.PHP_EOL;
            foreach (badge_tier_catalog_all() as $tier) {
                printf("  %d %-12s %-10s %-12s %s\n",$tier['order'],$tier['key'],$tier['title_en'],$tier['title'],$tier['active'] ? 'active' : 'inactive');
            }
            break;
        }
        if (badge_definition_by_key($badgeKey)===null) badge_tool_fail('badge not found.');
        $tiers=badge_tiers_for($badgeKey);
        if (!$tiers) { echo 'no tiers configured for '.$badgeKey.'.'.PHP_EOL; break; }
        foreach ($tiers as $tier) {
            printf("  %d %-12s %-12s %-26s v%d %d award(s)\n",
                $tier['order'],$tier['key'],$tier['title_en'],
                (string)($tier['criteria']['event_type'] ?? '-').' × '.($tier['criteria']['threshold'] ?? 0),
                $tier['rules_version'],
                (int)q('SELECT COUNT(*) FROM user_badge_tiers WHERE badge_key=? AND tier_key=?',[$badgeKey,$tier['key']])->fetchColumn());
        }
        break;

    case 'tier-set':
        $badgeKey=trim((string)($argv[2] ?? ''));
        $tierKey=trim((string)($argv[3] ?? ''));
        if ($badgeKey==='' || $tierKey==='') badge_tool_fail('usage: tier-set <badge-key> <tier-key> --event=... --threshold=...');
        $result=badge_tier_save($badgeKey,$tierKey,[
            'criteria'=>[
                'event_type'=>(string)(badge_tool_option($argv,'event','') ?? ''),
                'metric'=>'count',
                'threshold'=>(int)(badge_tool_int($argv,'threshold') ?? 0),
            ],
            'rule_approved'=>badge_tool_option($argv,'approved')!==null,
            'active'=>badge_tool_option($argv,'active')!==null,
        ]);
        if (!$result['ok']) badge_tool_fail($result['message']);
        echo ($result['created'] ? 'created' : 'updated').' '.$badgeKey.' / '.$tierKey.'.'.PHP_EOL;
        break;

    case 'history':
        $userId=(int)($argv[2] ?? 0);
        if ($userId<=0) badge_tool_fail('a user id is required: history <user-id>');
        $earned=[];
        foreach (q('SELECT badge_key,awarded_at FROM user_badges WHERE user_id=? ORDER BY awarded_at ASC',[$userId])->fetchAll() as $row) $earned[(string)$row['badge_key']]=(string)$row['awarded_at'];
        if (!$earned) { echo 'no badges earned.'.PHP_EOL; break; }
        foreach ($earned as $badgeKey=>$awardedAt) {
            $current=badge_current_tier($userId,$badgeKey);
            printf("%-24s %s  current tier: %s\n",$badgeKey,$awardedAt,$current===null ? '-' : $current['key'].' (#'.$current['order'].')');
            foreach (badge_earned_tiers($userId,$badgeKey) as $tier) {
                printf("    %d %-12s %s\n",$tier['order'],$tier['key'],$tier['awarded_at']);
            }
        }
        break;

    default:
        badge_tool_fail('unknown command: '.$command);
}
