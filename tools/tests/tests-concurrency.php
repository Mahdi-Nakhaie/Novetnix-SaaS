<?php
declare(strict_types=1);

// Runtime capacity suite: it measures what the host really does with more than
// one request in flight instead of trusting the admission code's intent.
//  - two pro accounts start a long command at the same moment; the measured
//    completion times must not overlap, because one pro job already takes the
//    whole host memory budget;
//  - a free account's second simultaneous run is refused with its own code;
//  - a pro account's second run is accepted, because its plan allows four.
// The per-owner refusal happens in PHP before dispatch; the runner repeats the
// same rule, which the runner unit tests cover.

define('ROOT', getenv('APP_ROOT') ?: '/var/www/noventix');
const TEST_T_ROOT='/tmp/noventix-terminal-test';
const TEST_T_DB=TEST_T_ROOT.'/db.sqlite';
const TEST_T_PUBLIC=TEST_T_ROOT.'/public';
const TEST_T_SESSIONS='/var/lib/php/sessions';
const TEST_T_CAPTCHA='K7M2Q';
const TEST_T_CSRF_FILE='/tmp/noventix-terminal-test/csrf-';

// The helper library is the terminal suite, not a copy left in /tmp.
function t_fail(string $message): never { fwrite(STDERR,"FAIL: $message\n"); exit(1); }
function t_ok(string $message): void { echo "  ok  $message\n"; }
$source=file_get_contents(__DIR__.'/tests-terminal.php');
$start=strpos($source,'function t_seed');
$end=strpos($source,'// ── cases');
eval('?><?php '.substr($source,$start,$end-$start));

$pass=0; $fail=0;
function ok(bool $condition,string $label): void {
    global $pass,$fail;
    if ($condition) { $pass++; echo "  ok  $label\n"; }
    else { $fail++; echo "  FAIL $label\n"; }
}

t_seed();
foreach (['pro','pro2','free'] as $label) t_login($label);
$p1=t_project('pro');
$p2=t_project('pro2');
$s1=t_open('pro',$p1);
$s2=t_open('pro2',$p2);

$sleep=(int)(getenv('CONCURRENCY_SLEEP') ?: 6);
$command='python -c "import time; time.sleep('.$sleep.'); print(\'done\')"';

echo "two accounts, one long command each, started together\n";
$t0=microtime(true);
$a=t_run('pro',$p1,$s1,$command);
$b=t_run('pro2',$p2,$s2,$command);
$finished=[];
$deadline=microtime(true)+120;
while (count($finished)<2 && microtime(true)<$deadline) {
    foreach (['pro'=>$a,'pro2'=>$b] as $label=>$run) {
        if (isset($finished[$label])) continue;
        [$status,$json]=t_get($label,'workspace/run-state',['id'=>(int)$run['local_id']]);
        if ($status===200 && !in_array($json['state'],['queued','running','cancelling'],true)) {
            $finished[$label]=['state'=>$json['state'],'at'=>microtime(true)];
        }
    }
    usleep(200000);
}
ok(count($finished)===2,'both runs settle');
if (count($finished)===2) {
    $spread=abs($finished['pro']['at']-$finished['pro2']['at']);
    $total=max($finished['pro']['at'],$finished['pro2']['at'])-$t0;
    printf("     pro=%.1fs pro2=%.1fs spread=%.1fs total=%.1fs (sleep=%ds)\n",
        $finished['pro']['at']-$t0,$finished['pro2']['at']-$t0,$spread,$total,$sleep);
    ok($finished['pro']['state']==='succeeded' && $finished['pro2']['state']==='succeeded','both runs succeed');
    // Non-overlap is the claim: the second completion cannot be closer than one
    // full command to the first if the sandboxes ran one after the other.
    ok($spread>=$sleep,sprintf('the two sandboxes did not overlap (%.1fs apart for a %ds command)',$spread,$sleep));
    ok($total>=2*$sleep-1,sprintf('total wall time covers both commands (%.1fs)',$total));
}

echo "\nper-owner ceiling\n";
// A free-catalogue project, because a pro-catalogue project redirects a free
// account before any run row exists.
$freeUser=(int)q('SELECT user_id FROM projects WHERE id=?',[t_project('free')])->fetchColumn();
$pf=ws_create($freeUser,0,'p-free-run',12,['main.py'=>['kind'=>'file','data'=>base64_encode("import time\ntime.sleep(4)\nprint(1)\n")]]);
$post=['id'=>$pf,'revision'=>t_revision($pf),'request_key'=>t_uuid(),'entrypoint'=>'main.py','terminal_command'=>'','terminal_session'=>'','assess'=>'0'];
[$status,$json,$raw]=t_post('free','workspace/run',$post);
ok($status===202 && isset($json['local_id']),'the free account starts its first run: '.$status);
if ($status===202 && isset($json['local_id'])) {
    $firstId=(int)$json['local_id'];
    $post['request_key']=t_uuid();
    [$status,$json,$raw]=t_post('free','workspace/run',$post);
    ok($status===429 && ($json['code'] ?? '')==='owner_capacity','the second free run is refused as owner_capacity: '.$status);
    ok(!str_contains($raw,'/var/www') && !str_contains($raw,'Traceback') && !str_contains($raw,'docker'),'the refusal carries no infrastructure detail');
    ok(t_wait('free',$firstId)['state']==='succeeded','the accepted free run still finishes');
}

$slow='python -c "import time; time.sleep(3); print(1)"';
$pp=t_run('pro',$p1,$s1,$slow);
[$status,$json,$raw]=t_post('pro','workspace/run',['id'=>$p1,'revision'=>t_revision($p1),'request_key'=>t_uuid(),'entrypoint'=>'main.py','terminal_command'=>$slow,'terminal_session'=>$s1,'assess'=>'0']);
ok($status===202,'a pro account may hold a second run while the first is active: '.$status);
t_wait('pro',(int)$pp['local_id']);

echo "\n".($fail===0?'ALL CONCURRENCY CASES PASSED':"SOME SUITES FAILED ($fail failed)")."\n";
exit($fail===0?0:1);
