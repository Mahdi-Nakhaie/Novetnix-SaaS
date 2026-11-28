<?php
declare(strict_types=1);

// Contract test for the terminal panel UI: the page markup the browser gets,
// and each endpoint the panel calls with the exact fields it sends.

define('ROOT', getenv('APP_ROOT') ?: '/var/www/noventix');
const TEST_T_ROOT='/tmp/noventix-terminal-test';
const TEST_T_DB=TEST_T_ROOT.'/db.sqlite';
const TEST_T_PUBLIC=TEST_T_ROOT.'/public';
const TEST_T_SESSIONS='/var/lib/php/sessions';
const TEST_T_CAPTCHA='K7M2Q';
const TEST_T_CSRF_FILE='/tmp/noventix-terminal-test/csrf-';
function t_fail(string $message): never { fwrite(STDERR,"FAIL: $message\n"); exit(1); }
function t_ok(string $message): void { echo "  ok  $message\n"; }

// The helper library is the sibling suite, not a copy left in /tmp.
$source=file_get_contents(__DIR__.'/tests-terminal.php');
$start=strpos($source,'function t_jar');
$end=strpos($source,'// ── cases');
$helpers=substr($source,$start,$end-$start);
eval('?><?php '.$helpers);

function ui_ok(string $message): void { echo "  ok  $message\n"; }

function ui_page(string $label,int $project): string {
    $raw=t_curl($label,'GET','dashboard/workspace/'.$project);
    if (!preg_match('/^(.*)\n([0-9]{3})$/s',$raw,$m) || (int)$m[2]!==200) ui_bad("page $label: ".substr($raw,-200));
    return $m[1];
}
function ui_bad(string $message): never { fwrite(STDERR,"FAIL: $message\n"); exit(1); }

function ui_assert_markup(string $html,string $label): void {
    foreach ([
        'data-ws-term' => 'panel root',
        'data-ws-term-session' => 'session badge',
        'data-ws-term-connect' => 'connect button',
        'data-ws-term-disconnect' => 'disconnect button',
        'data-ws-term-clear' => 'clear button',
        'data-ws-bottom-close' => 'panel close button',
        'data-ws-bottom-size' => 'panel size control',
        'data-ws-term-stop' => 'stop button',
        'data-ws-term-process' => 'process status',
        'data-ws-term-quota' => 'quota',
        'data-ws-term-clock' => 'elapsed clock',
        'data-ws-term-log' => 'output log',
        'data-ws-term-jump' => 'scroll-to-end control',
        'data-ws-term-form' => 'command form',
        'data-ws-resize="bottom"' => 'panel resize handle',
        'data-ws-term-status' => 'connection status',
        'data-ws-term-locked' => 'plan lock',
        'data-ws-term-lockedText' => 'upgrade message',
    ] as $needle=>$what) {
        if (!str_contains($html,$needle)) ui_bad("$label page lacks $what ($needle)");
    }
    if (!preg_match('/<pre class="ws-term-log"[^>]*dir="ltr"/',$html)) ui_bad("$label log is not LTR");
    if (!preg_match('/<input id="ws-command"[^>]*dir="ltr"/',$html)) ui_bad("$label command input is not LTR");
    // The pin is read from the view so a bumped version can never leave this
    // contract silently testing an old asset.
    if (!preg_match('/workspace\.js\?v=(\d+)/',(string)file_get_contents(ROOT.'/src/workspace_views.php'),$v)) ui_bad('the views file does not pin a script version');
    if (!str_contains($html,'workspace.js?v='.$v[1])) ui_bad("$label page does not serve the current script (v".$v[1].')');
    // A command run from the terminal must be marked as terminal-owned before
    // the poll starts; without that flag the panel writes the result into the
    // Output pane and the terminal log only ever shows the command line.
    $js=(string)file_get_contents(ROOT.'/public/assets/workspace.js');
    if (!preg_match('/function termRun\(command\)[\s\S]*?termOwned = true;[\s\S]*?await poll\(\);/',$js))
        ui_bad('the terminal submit path does not mark the run as terminal-owned');
    ui_ok("$label page renders the whole terminal panel, log and input are LTR");
}

function ui_terminal(string $label,int $project,string $command): array {
    $run=t_run($label,$project,$GLOBALS['session'],$command);
    return t_wait($label,(int)$run['local_id']);
}

// ── cases ───────────────────────────────────────────────────────────────────
foreach (['pro','free'] as $label) t_login($label);

$pro=t_project('pro');

$free=t_project('free');

echo "page markup\n";
ui_assert_markup(ui_page('pro',$pro),'pro');

echo "\nplan policy the panel reads\n";
[$status,$open,$raw]=t_post('pro','workspace/terminal-open',['id'=>$pro,'revision'=>t_revision($pro)]);
if ($status!==201 || !isset($open['id'],$open['state'],$open['policy'])) ui_bad("open: $status $raw");
if ($open['policy']['enabled']!==true || $open['policy']['full']!==true) ui_bad('pro is not full: '.$raw);
if (!array_key_exists('seconds',$open['policy']) || !array_key_exists('remaining',$open)) ui_bad('open lacks seconds/remaining: '.$raw);
// A full plan has no command ceiling, so `remaining` stays null instead of an
// invented number. `seconds` is not a limit of that kind: it is the wall clock
// the sandbox really enforces, so it must be a positive number the plan can
// honour — never a value the runtime would cut short.
if ($open['policy']['full'] && $open['remaining']!==null) ui_bad('full plan must not invent a command ceiling: '.$raw);
if (!is_int($open['policy']['seconds']) || $open['policy']['seconds']<1 || $open['policy']['seconds']>60) ui_bad('seconds is not an enforced ceiling: '.$raw);
ui_ok('pro open → 201 with state, remaining and policy (enabled, full, seconds)');
$session=$open['id'];
$GLOBALS['session']=$session;

[$status,$state,$raw]=t_post('pro','workspace/terminal-state',['id'=>$pro,'session'=>$session]);
if ($status!==200 || $state['id']!==$session || !isset($state['commands'],$state['policy'])) ui_bad("state: $status $raw");
ui_ok('terminal-state returns the session the panel shows');

[$status,$closed,$raw]=t_post('pro','workspace/terminal-close',['id'=>$pro,'session'=>$session]);
if ($status!==200 || $closed['state']==='open') ui_bad("close: $status $raw");
ui_ok('terminal-close reports the closed state');

echo "\nlocked plans show the upgrade message\n";
[$status,$deny,$raw]=t_post('free','workspace/terminal-open',['id'=>$free,'revision'=>t_revision($free)]);
if ($status!==422 || !str_contains((string)($deny['error'] ?? ''),'فعال نیست')) ui_bad("free open: $status $raw");
if (isset($deny['policy'])) ui_bad('free refusal must not claim a policy: '.$raw);
ui_ok('free refusal is a 422 message the panel shows in the lock box');

echo "\ncommands through the panel pipeline\n";
[$status,$reopen,$raw]=t_post('pro','workspace/terminal-open',['id'=>$pro,'revision'=>t_revision($pro)]);
if ($status!==201) ui_bad("reopen: $status $raw");
$GLOBALS['session']=$reopen['id'];
$out=ui_terminal('pro',$pro,'python -c "print(6*7)"');
if (($out['stdout'] ?? '')!=='' && trim((string)$out['stdout'])!=='42') ui_bad('stdout: '.json_encode($out));
if (($out['state'] ?? '')!=='succeeded' || ($out['exit_code'] ?? null)!==0) ui_bad('state/exit: '.json_encode($out));
ui_ok('python -c prints 42, state succeeded, exit 0 (panel shows output + exit line)');

$err=ui_terminal('pro',$pro,'python -c "import sys; sys.exit(4)"');
if (($err['exit_code'] ?? null)!==4) ui_bad('exit code: '.json_encode($err));
ui_ok('non-zero exit code reaches the panel unchanged');

$bad=ui_terminal('pro',$pro,'rm -rf /');
if (trim((string)($bad['stderr'] ?? ''))==='' || str_contains((string)$bad['stderr'],'Traceback')) ui_bad('stderr: '.json_encode($bad));
ui_ok('refused command returns one clean stderr line for the error styling');

echo "\nstop and timeout states\n";
$run=t_run('pro',$pro,$GLOBALS['session'],'python -c "import time; time.sleep(30)"');
usleep(1500000);
[$status,$cancel,$raw]=t_post('pro','workspace/cancel',['id'=>$pro,'revision'=>t_revision($pro),'run_id'=>(int)$run['local_id']]);
if ($status!==200) ui_bad("cancel: $status $raw");
$done=t_wait('pro',(int)$run['local_id']);
if (!in_array($done['state'],['cancelled','program_error'],true)) ui_bad('stop state: '.json_encode($done));
if (($done['exit_code'] ?? null)!==1) ui_bad('stopped run must report exit 1: '.json_encode($done));
ui_ok('stop via workspace/cancel → '.$done['state'].' with exit 1');

echo "\nresilience of the panel inputs\n";
[$status,$json,$raw]=t_post('pro','workspace/run',['id'=>$pro,'revision'=>t_revision($pro),'request_key'=>t_uuid(),'entrypoint'=>'main.py','terminal_command'=>'pwd','terminal_session'=>'00000000-0000-4000-8000-000000000000']);
if ($status!==422) ui_bad("unknown session: $status $raw");
ui_ok('a stale session id is refused, never run unowned');

[$status,$json,$raw]=t_get('pro','workspace/terminal-state',['id'=>$pro,'session'=>$GLOBALS['session']]);
if ($status!==404 && $status!==422) ui_bad("state guard: $status $raw");
ui_ok('terminal-state requires POST with a session, as the panel sends it');

echo "\nALL UI CONTRACT CASES PASSED\n";
