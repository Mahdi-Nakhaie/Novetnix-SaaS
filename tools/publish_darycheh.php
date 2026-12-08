<?php
declare(strict_types=1);

/* Publishes the built-in Darecheh scenarios.
 *
 *   php tools/publish_darycheh.php            publish what is missing
 *   php tools/publish_darycheh.php --check    report only, write nothing
 *
 * Releases are immutable. This script never rewrites an existing
 * (scenario_key, content_version); a content edit reaches learners only after
 * its version is bumped. Existing attempts keep pointing at their own release.
 * The first engine-1 scenario is published from content/darycheh.php and its
 * older release is retired, so a new start gets the revised title and text
 * while the five stored attempts keep reading the version they started on. */

define('ROOT',getenv('APP_ROOT') ?: dirname(__DIR__));
require ROOT.'/src/app.php';

$check=in_array('--check',array_slice($argv,1),true);
$published=[];

foreach (dr2_builtin_all() as $scenarioKey=>$definition) {
    $existing=q('SELECT id FROM darycheh_releases WHERE scenario_key=? AND content_version=?',[$scenarioKey,$definition['content_version']])->fetch();
    if ($existing) continue;
    $published[]=$scenarioKey.' '.$definition['content_version'];
    if ($check) continue;
    q("INSERT INTO darycheh_releases(scenario_key,content_version,definition_schema_version,engine_version,assessment_version,definition_hash,definition_json,availability) VALUES (?,?,?,?,?,?,?,'available')",[
        $scenarioKey,$definition['content_version'],$definition['definition_schema_version'],$definition['engine_version'],$definition['assessment_version'],dr_hash($definition),dr_json($definition),
    ]);
}

$legacy=require ROOT.'/content/darycheh.php';
dr_validate_definition($legacy);
$legacyKey=$legacy['scenario_key'];
$legacyVersion=$legacy['content_version'];
$legacyExisting=q('SELECT id FROM darycheh_releases WHERE scenario_key=? AND content_version=?',[$legacyKey,$legacyVersion])->fetch();
if (!$legacyExisting) {
    $published[]=$legacyKey.' '.$legacyVersion;
    if (!$check) {
        q("INSERT INTO darycheh_releases(scenario_key,content_version,definition_schema_version,engine_version,assessment_version,definition_hash,definition_json,availability) VALUES (?,?,?,?,?,?,?,'available')",[
            $legacyKey,$legacyVersion,$legacy['definition_schema_version'],$legacy['engine_version'],$legacy['assessment_version'],dr_hash($legacy),dr_json($legacy),
        ]);
    }
}

/* Retire every available release that is no longer the current built-in: an
   older content version of a scenario, or a scenario the curriculum replaced.
   Attempts that reference a retired release are untouched and still resolve
   through their release_id; only a new start is blocked. The engine-1 release
   is left as it is, because the stored simulation attempts and its regression
   path depend on it and it is not part of the catalogue. */
$retired=[];
if (!$check) {
    $current=[];
    foreach (dr2_builtin_all() as $key=>$definition) $current[$key]=$definition['content_version'];
    foreach (q("SELECT id,scenario_key,content_version,engine_version FROM darycheh_releases WHERE availability='available'")->fetchAll() as $row) {
        if ($row['scenario_key']===$legacyKey) continue;
        $isCurrent=($row['engine_version']==='2' && isset($current[$row['scenario_key']]) && $current[$row['scenario_key']]===$row['content_version']);
        if ($isCurrent) continue;
        q("UPDATE darycheh_releases SET availability='retired' WHERE id=?",[$row['id']]);
        $retired[]=$row['scenario_key'].' '.$row['content_version'];
    }
}

$total=(int)q("SELECT COUNT(*) FROM darycheh_releases WHERE availability='available'")->fetchColumn();
echo $check ? "check only\n" : "published\n";
foreach ($published as $line) echo "  + $line\n";
foreach ($retired as $line) echo "  - retired $line\n";
echo "  available releases: $total\n";
exit(0);
