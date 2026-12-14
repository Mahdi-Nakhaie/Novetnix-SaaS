<?php
declare(strict_types=1);

// Registration, duplicate and processing latency for the gamification event
// engine, measured on the database it will actually use. This is a local
// measurement on one host, not a production capacity claim: see the report.

define('ROOT',getenv('APP_ROOT') ?: '/var/www/noventix');
putenv('DB_DSN=sqlite:'.(getenv('GMBENCH_DB') ?: '/tmp/gmbench/db.sqlite'));
require ROOT.'/src/app.php';

$rounds=(int)(getenv('GMBENCH_ROUNDS') ?: 300);
q('INSERT INTO users(name,phone) VALUES (?,?)',['bench','09121110000']);
$userId=(int)db()->lastInsertId();

function bench_ms(int $rounds,callable $work): array {
    $start=hrtime(true);
    for ($i=0;$i<$rounds;$i++) $work($i);
    $total=(hrtime(true)-$start)/1e6;
    return ['rounds'=>$rounds,'total_ms'=>round($total,1),'avg_ms'=>round($total/max(1,$rounds),3)];
}

$spec=static fn(int $i): array => [
    'event_type'=>'learning.lesson_completed',
    'user_id'=>$GLOBALS['userId'],
    'source_module'=>'learning',
    'source_entity_type'=>'lesson',
    'source_entity_id'=>$i+1,
    'source_event_id'=>'lesson:'.($i+1).':user:'.$GLOBALS['userId'],
    'payload'=>['course_id'=>12,'lesson_id'=>$i+1,'quiz_score'=>80],
];

$register=bench_ms($rounds,static function (int $i) use ($spec): void { gamification_event_record($spec($i)); });
$duplicate=bench_ms($rounds,static function (int $i) use ($spec): void { gamification_event_record($spec($i)); });
$process=bench_ms($rounds,static function (int $i): void {
    $row=q('SELECT id FROM gamification_events WHERE source_event_id=?',['lesson:'.($i+1).':user:'.$GLOBALS['userId']])->fetchColumn();
    gamification_event_process((int)$row);
});

$plan=q("EXPLAIN QUERY PLAN SELECT * FROM gamification_events WHERE idempotency_key=?")->fetchAll();
$planSource=q("EXPLAIN QUERY PLAN SELECT * FROM gamification_events WHERE source_module=? AND source_entity_type=? AND source_event_id=?")->fetchAll();

echo json_encode([
    'register'=>$register,
    'duplicate'=>$duplicate,
    'process'=>$process,
    'rows'=>(int)q('SELECT COUNT(*) FROM gamification_events')->fetchColumn(),
    'audit_rows'=>(int)q('SELECT COUNT(*) FROM gamification_audit_logs')->fetchColumn(),
    'plan_idempotency'=>array_column($plan,'detail'),
    'plan_source'=>array_column($planSource,'detail'),
],JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE).PHP_EOL;
