<?php
declare(strict_types=1);

/*
 * Operator tool for the approved gamification catalog.
 *
 * The identities live in database/seeds/gamification/catalog.php and are
 * written by a seed that is separate from the migrations: a schema change and a
 * product decision are different things, and an operator should be able to see
 * exactly which identities a deploy seeded.
 *
 *   php tools/gamification_catalog.php seed [--dry-run]
 *       Writes the three catalogs. Idempotent: a second run reports every row
 *       as unchanged. `--dry-run` reports what would happen and writes nothing.
 *
 *   php tools/gamification_catalog.php status
 *       What is in the database now, per catalog, with the counts.
 *
 * Seeding never makes a badge earnable. A seeded badge is listed
 * (catalog_active) but inactive and unapproved (active = 0, rule_approved = 0),
 * and no badge-to-tier row is created.
 */

define('ROOT',getenv('APP_ROOT') ?: dirname(__DIR__));
require ROOT.'/src/app.php';

function catalog_tool_fail(string $message): never {
    fwrite(STDERR,'error: '.$message.PHP_EOL);
    exit(1);
}

$command=$argv[1] ?? 'status';

switch ($command) {
    case 'seed':
        $dry=in_array('--dry-run',$argv,true);
        try {
            $report=gamification_catalog_seed(!$dry);
        } catch (Throwable $error) {
            catalog_tool_fail($error->getMessage());
        }
        foreach (gamification_catalog_report_lines($report) as $line) echo $line.PHP_EOL;
        printf("%s: %d inserted, %d updated, %d unchanged, %d failed%s\n",
            $dry ? 'dry run' : 'seed',
            count($report['inserted']),count($report['updated']),count($report['unchanged']),count($report['failed']),
            $dry ? ' (nothing written)' : ''
        );
        exit($report['failed'] ? 1 : 0);

    case 'status':
        $badges=badge_definitions_all();
        printf("badges      %d (catalog %d, active %d)\n",count($badges),
            count(array_filter($badges,static fn(array $b): bool => $b['catalog_active'])),
            count(array_filter($badges,static fn(array $b): bool => $b['active'])));
        foreach ($badges as $badge) {
            printf("  %-22s %-22s %-10s %s\n",$badge['key'],$badge['title_en'] !== '' ? $badge['title_en'] : '-',
                $badge['catalog_active'] ? 'catalog' : '-',
                $badge['active'] ? ($badge['rule_approved'] ? 'earnable' : 'active/unapproved') : 'inactive');
        }
        $tiers=badge_tier_catalog_all();
        printf("tiers       %d\n",count($tiers));
        foreach ($tiers as $tier) printf("  %d %-12s %-10s %s\n",$tier['order'],$tier['key'],$tier['title_en'],$tier['title']);
        $ranks=medal_ranks_all();
        printf("medal ranks %d\n",count($ranks));
        foreach ($ranks as $rank) printf("  %d %-12s %-10s %s\n",$rank['order'],$rank['key'],$rank['title_en'],$rank['title']);
        $assigned=(int)q('SELECT COUNT(*) FROM badge_tiers')->fetchColumn();
        printf("badge-to-tier assignments %d\n",$assigned);
        printf("progression policy %s, medal auto %s\n",badge_progression_policy(),medal_auto_enabled() ? 'on' : 'off');
        break;

    default:
        catalog_tool_fail('unknown command: '.$command);
}
