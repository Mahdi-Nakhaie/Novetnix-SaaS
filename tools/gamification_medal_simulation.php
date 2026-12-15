<?php
declare(strict_types=1);

/*
 * Read-only simulation of the PROPOSED automatic medal evaluation.
 *
 * This tool never changes a medal: it reads each learner's stored evidence,
 * applies the proposal in database/seeds/gamification/medal-evaluation-proposal.php
 * and prints the suggested rank next to the rank currently held.
 *
 *   php tools/gamification_medal_simulation.php
 *       Proposal summary and the simulated result for every learner.
 *
 *   php tools/gamification_medal_simulation.php proposal
 *       Criteria, weights and thresholds only.
 *
 *   php tools/gamification_medal_simulation.php --user=<id>
 *       One learner's evidence, score breakdown and suggested rank.
 *
 *   php tools/gamification_medal_simulation.php --json
 *       The same result as JSON for a report.
 */

define('ROOT',getenv('APP_ROOT') ?: dirname(__DIR__));
require ROOT.'/src/app.php';

function medal_sim_option(array $argv,string $name): ?string {
    foreach ($argv as $argument) {
        if ($argument==='--'.$name) return '1';
        if (str_starts_with($argument,'--'.$name.'=')) return substr($argument,strlen($name)+3);
    }
    return null;
}

$argvList=$argv;
$asJson=medal_sim_option($argvList,'json')!==null;
$userIdRaw=medal_sim_option($argvList,'user');
$showProposal=in_array('proposal',array_slice($argvList,1),true);
$proposal=medal_evaluation_proposal();

if ($showProposal) {
    $payload=['proposal'=>$proposal,'active'=>medal_evaluation_is_active()];
    if ($asJson) { echo json_encode($payload,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE).PHP_EOL; exit(0); }
    printf("proposal %s v%d — status %s, approved %s, active %s\n",
        (string)$proposal['proposal_id'],(int)$proposal['version'],(string)$proposal['status'],
        !empty($proposal['approved']) ? 'yes' : 'no',medal_evaluation_is_active() ? 'yes' : 'no');
    echo "criteria:\n";
    foreach ($proposal['criteria'] ?? [] as $criterion) {
        printf("  %-20s weight %3d  target %4d %-8s  metric=%s\n",
            (string)$criterion['key'],(int)$criterion['weight'],(int)$criterion['target'],
            (string)($criterion['unit'] ?? ''),(string)$criterion['metric']);
    }
    echo "thresholds:\n";
    foreach ($proposal['thresholds'] ?? [] as $threshold) {
        printf("  %-10s >= %d\n",(string)$threshold['rank'],(int)$threshold['min_score']);
    }
    exit(0);
}

$results=$userIdRaw!==null
    ? [medal_evaluation_suggest((int)$userIdRaw,$proposal)]
    : medal_evaluation_simulate(null,$proposal);

if ($asJson) {
    echo json_encode(['proposal_id'=>$proposal['proposal_id'],'version'=>$proposal['version'],'active'=>medal_evaluation_is_active(),'results'=>$results],JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE).PHP_EOL;
    exit(0);
}

printf("proposal %s v%d — PROPOSED ONLY (active %s)\n",(string)$proposal['proposal_id'],(int)$proposal['version'],medal_evaluation_is_active() ? 'yes' : 'no');
$names=[];
foreach (q('SELECT id,name FROM users')->fetchAll() as $row) $names[(int)$row['id']]=(string)$row['name'];
foreach ($results as $result) {
    $userId=(int)$result['user_id'];
    printf("\nuser %d (%s)  score %d/100  suggested %s  current %s\n",
        $userId,(string)($names[$userId] ?? '?'),(int)$result['score'],
        $result['suggested_rank'] !== null ? (string)$result['suggested_rank'] : 'none',
        $result['current_rank'] !== null ? (string)$result['current_rank'] : 'none');
    foreach ($result['breakdown'] as $row) {
        printf("  %-20s %5d / %-5d  weight %2d  points %5.1f\n",(string)$row['key'],(int)$row['value'],(int)$row['target'],(int)$row['weight'],(float)$row['points']);
    }
}
