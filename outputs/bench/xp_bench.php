<?php
declare(strict_types=1);

// Latency of the XP domain and the level curve, measured on the database it
// will actually use. A local measurement on one host, not a production
// capacity claim: the report says so.

define('ROOT',getenv('APP_ROOT') ?: '/var/www/noventix');
putenv('DB_DSN=sqlite:'.(getenv('XPBENCH_DB') ?: '/tmp/xpbench/db.sqlite'));
require ROOT.'/src/app.php';

$rounds=(int)(getenv('XPBENCH_ROUNDS') ?: 200);
q('INSERT INTO users(name,phone) VALUES (?,?)',['bench','09131110000']);
$userId=(int)db()->lastInsertId();

function bench(int $rounds,callable $work): array {
    $start=hrtime(true);
    for ($i=0;$i<$rounds;$i++) $work($i);
    $total=(hrtime(true)-$start)/1e6;
    return ['rounds'=>$rounds,'total_ms'=>round($total,1),'avg_ms'=>round($total/max(1,$rounds),3)];
}

$levelBench=bench(20000,static function (int $i): void { xp_level_for($i*997); });
$highLevelBench=bench(20000,static function (int $i): void { xp_level_for(100000000+$i*1000); });
$thresholdBench=bench(20000,static function (int $i): void { xp_level_threshold(900000+$i); });

$awardBench=bench($rounds,static function (int $i) use ($userId): void {
    xp_ledger_award($userId,'backfill','bench:'.$i,10,['label'=>'bench']);
});
$totalBench=bench(2000,static function () use ($userId): void { xp_total($userId); });
$historyBench=bench(500,static function () use ($userId): void { xp_history($userId,1,20); });

$plan=q('EXPLAIN QUERY PLAN SELECT id,source,amount FROM xp_transactions WHERE user_id=? ORDER BY created_at DESC,id DESC LIMIT 20')->fetchAll();

echo json_encode([
    'level_lookup_low'=>['avg_ms'=>$levelBench['avg_ms'],'per_call_us'=>round($levelBench['avg_ms']*1000,2)],
    'level_lookup_high'=>['avg_ms'=>$highLevelBench['avg_ms'],'per_call_us'=>round($highLevelBench['avg_ms']*1000,2)],
    'threshold_closed_form'=>['avg_ms'=>$thresholdBench['avg_ms'],'per_call_us'=>round($thresholdBench['avg_ms']*1000,2)],
    'ledger_award'=>$awardBench,
    'total_sum'=>$totalBench,
    'history_page'=>$historyBench,
    'rows'=>(int)q('SELECT COUNT(*) FROM xp_transactions')->fetchColumn(),
    'plan_history'=>array_column($plan,'detail'),
],JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE).PHP_EOL;
