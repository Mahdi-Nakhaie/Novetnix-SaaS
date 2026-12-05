<?php
declare(strict_types=1);

/* Built-in scenario catalogue.
 *
 * Each scenario is one plain PHP file in content/darycheh/ that returns an
 * engine-2 definition. The directory is read in file-name order, which is the
 * intended learning order (difficulty rises from 1 to 3). A definition is
 * validated before it is ever shown or published, so a malformed file fails
 * loudly at the boundary instead of producing a half-broken attempt.
 */

function dr2_builtin_paths(): array {
    $paths=[];
    foreach (glob(dirname(__DIR__).'/content/darycheh/*.php') ?: [] as $path) {
        if (basename($path)[0]==='_') continue;
        $paths[]=$path;
    }
    sort($paths,SORT_STRING);
    return $paths;
}

function dr2_builtin_all(): array {
    static $cache=null;
    if ($cache!==null) return $cache;
    $cache=[];
    foreach (dr2_builtin_paths() as $path) {
        $definition=require $path;
        dr_require(is_array($definition),'تعریف سناریو ناقص است.',409);
        dr2_validate_definition($definition);
        dr_require(!isset($cache[$definition['scenario_key']]),'شناسهٔ سناریو تکراری است.',409);
        $cache[$definition['scenario_key']]=$definition;
    }
    return $cache;
}

function dr2_builtin(string $scenarioKey): ?array {
    return dr2_builtin_all()[$scenarioKey] ?? null;
}

/* Publishes every built-in scenario that has no release yet. A release is
   immutable: an existing (scenario_key, content_version) row is left exactly
   as it is, so an edit to a file only reaches learners after its content
   version is bumped. Returns the keys that were inserted. */
function dr2_publish_builtin(): array {
    $published=[];
    foreach (dr2_builtin_all() as $scenarioKey=>$definition) {
        $existing=q('SELECT id FROM darycheh_releases WHERE scenario_key=? AND content_version=?',[$scenarioKey,$definition['content_version']])->fetch();
        if ($existing) continue;
        q("INSERT INTO darycheh_releases(scenario_key,content_version,definition_schema_version,engine_version,assessment_version,definition_hash,definition_json,availability) VALUES (?,?,?,?,?,?,?,'available')",[
            $scenarioKey,$definition['content_version'],$definition['definition_schema_version'],$definition['engine_version'],$definition['assessment_version'],dr_hash($definition),dr_json($definition),
        ]);
        $published[]=$scenarioKey;
    }
    return $published;
}
