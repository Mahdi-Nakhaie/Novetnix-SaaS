<?php
declare(strict_types=1);

/* Validates every built-in scenario without touching the database.
 *
 *   php tools/validate_darycheh.php
 *
 * Exit status is 0 only when every definition passes the same contract the
 * publisher and the runtime enforce. Used before a deploy so a malformed
 * content file can never reach production. */

define('ROOT',getenv('APP_ROOT') ?: dirname(__DIR__));
require ROOT.'/src/darycheh_engine.php';
require ROOT.'/src/darycheh_engine2.php';
require ROOT.'/src/darycheh_content.php';

$failures=0; $keys=[]; $difficulties=[];
foreach (dr2_builtin_paths() as $path) {
    $name=basename($path);
    try {
        $definition=require $path;
        if (!is_array($definition)) throw new DarychehError('definition is not an array');
        dr2_validate_definition($definition);
        if (isset($keys[$definition['scenario_key']])) throw new DarychehError('duplicate scenario_key '.$definition['scenario_key']);
        $keys[$definition['scenario_key']]=true;
        $difficulties[]=(int)$definition['difficulty'];
        printf("  ok  %-34s v%s  d%d  %s\n",$definition['scenario_key'],$definition['content_version'],$definition['difficulty'],$definition['title']);
    } catch (Throwable $e) {
        $failures++;
        fwrite(STDERR,"FAIL  $name: ".$e->getMessage()."\n");
    }
}
$legacy=ROOT.'/content/darycheh.php';
if (is_file($legacy)) {
    try {
        $definition=require $legacy;
        dr_validate_definition($definition);
        printf("  ok  %-34s v%s  (engine 1)\n",$definition['scenario_key'],$definition['content_version']);
    } catch (Throwable $e) { $failures++; fwrite(STDERR,'FAIL  content/darycheh.php: '.$e->getMessage()."\n"); }
}
printf("\n%d engine-2 scenario(s), %d failure(s)\n",count($keys),$failures);
if (count($keys)!==14) { fwrite(STDERR,"Expected 14 engine-2 scenarios, found ".count($keys)."\n"); $failures++; }
if ($difficulties!==array_values($difficulties)) { /* no-op, order is reported above */ }
$sorted=$difficulties; sort($sorted);
if ($difficulties!==$sorted) { fwrite(STDERR,"Scenario difficulty does not rise monotonically in file order\n"); $failures++; }
exit($failures===0?0:1);
