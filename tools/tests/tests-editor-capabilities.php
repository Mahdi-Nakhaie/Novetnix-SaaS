<?php
declare(strict_types=1);

/* T09 — Python editor capabilities, Free/Pro entitlements and enforcement.
 *
 * The suite checks the contract the editor rests on, not the buttons that
 * happen to render:
 *
 *   · one catalogue defines every capability and its tier, and a plan's tier
 *     comes from PLANS — there is no second list to drift from;
 *   · Standard capabilities are open on Free, Professional ones only on Pro;
 *   · an expired subscription falls back to Standard on the next request, and
 *     a temporary grant raises access without a subscription;
 *   · every Pro request is refused by the real dispatch (ws_get/ws_post) with
 *     its editor_capability answer — DOM edits and direct calls included;
 *   · the refusal comes before the project row is read, so a Free caller
 *     cannot probe which project ids exist;
 *   · a Pro caller only ever reads their own project, and only its .py/.ipynb/.csv
 *     files — Markdown and plain text are never searched;
 *   · saved Professional settings survive a downgrade and are read back;
 *   · the formatter is a real formatter: valid code changes, invalid code is
 *     refused with a short reason, and no project row is written;
 *   · the editor page and the plans page never name a capability the backend
 *     does not gate, and never advertise one the editor cannot provide.
 *
 * Run through tools/tests/run.sh, which supplies a fresh SQLite database.
 */

define('ROOT', getenv('APP_ROOT') ?: '/var/www/noventix');
putenv('DB_DSN=sqlite:'.(getenv('EDITOR_DB') ?: '/tmp/nv-editor/db.sqlite'));
require ROOT.'/src/app.php';

$pass = 0; $fail = 0;
function ok(bool $condition, string $label): void {
    global $pass, $fail;
    if ($condition) { $pass++; echo "  ok  $label\n"; }
    else { $fail++; echo "  FAIL $label\n"; }
}
function same(mixed $got, mixed $want, string $label): void {
    global $pass, $fail;
    if ($got === $want) { $pass++; echo "  ok  $label\n"; }
    else { $fail++; echo "  FAIL $label (got ".var_export($got, true).', expected '.var_export($want, true).")\n"; }
}

// ---- Fixtures -------------------------------------------------------------
function account(string $phone, ?string $plan = 'pro', ?string $expires = null): int {
    q('INSERT INTO users(name,phone) VALUES (?,?)', ['ویرایشگر', $phone]);
    $id = (int)db()->lastInsertId();
    if ($plan !== null) {
        q("INSERT INTO subscriptions(user_id,plan,status,starts_at,expires_at) VALUES (?,?,'active',?,?)",
          [$id, $plan, gmdate('Y-m-d H:i:s', time() - 3600), $expires ?: gmdate('Y-m-d H:i:s', time() + 86400)]);
    }
    return $id;
}
function user_row(int $id): array { return q('SELECT * FROM users WHERE id=?', [$id])->fetch(); }
function set_plan(int $id, string $plan, string $expires): void {
    q('DELETE FROM subscriptions WHERE user_id=?', [$id]);
    q("INSERT INTO subscriptions(user_id,plan,status,starts_at,expires_at) VALUES (?,?,'active',?,?)",
      [$id, $plan, gmdate('Y-m-d H:i:s', time() - 86400), $expires]);
}
function project(int $uid, array $files): int {
    $pid = ws_create($uid, 0, 'editor-project');
    $clean = [];
    foreach ($files as $path => $text) $clean[$path] = ['kind' => 'file', 'data' => base64_encode($text)];
    $manifest = ws_manifest($clean);
    q('UPDATE project_workspaces SET files_json=?,bytes=?,revision=revision+1 WHERE project_id=?',
      [$manifest['json'], $manifest['bytes'], $pid]);
    return $pid;
}
// Every endpoint ends in ws_reply()→exit, so a request is observed from a child
// process (fixtures/editor-endpoint.php). The child signs the fixture account
// in $_SESSION and goes through ws_get/ws_post — the same dispatch the web
// request uses, including the error mapping — not a handler called directly.
function request(array $spec): array {
    $script = __DIR__.'/fixtures/editor-endpoint.php';
    $command = escapeshellarg(PHP_BINARY).' -d display_errors=0 '.escapeshellarg($script).' '
        .escapeshellarg(base64_encode(json_encode($spec, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)));
    $lines = [];
    exec($command.' 2>/dev/null', $lines, $status);
    $raw = implode("\n", $lines);
    return ['status' => $status, 'raw' => $raw, 'json' => json_decode($raw, true)];
}
// A refused capability answers 403 with the stable machine code; the feature
// name is not echoed back, so the panel branches on the code.
function refused(array $result): bool {
    return ($result['json']['code'] ?? '') === 'editor_capability';
}

echo "the capability catalogue is the only list\n";
$names = array_keys(EDITOR_CAPABILITIES);
ok(count($names) > 0, 'the catalogue is not empty');
same(count($names), count(array_unique($names)), 'no capability name is listed twice');
$badNames = array_values(array_filter($names, static fn(string $name): bool => !preg_match('~^editor\.[a-z][a-z0-9_]*$~D', $name)));
same($badNames, [], 'every name follows the editor.<snake_case> form');
$tiers = array_values(array_unique(array_map(static fn(array $c): string => $c['tier'], EDITOR_CAPABILITIES)));
sort($tiers);
same($tiers, [EDITOR_TIER_PROFESSIONAL, EDITOR_TIER_STANDARD], 'only the two known tiers exist');
$unavailable = array_keys(EDITOR_UNAVAILABLE);
same(array_values(array_intersect($unavailable, $names)), [], 'a capability the editor cannot provide is not granted');
foreach (['editor.code_folding', 'editor.multi_cursor'] as $name) {
    ok(in_array($name, $unavailable, true), "$name is recorded as unavailable, not sold");
}
foreach (['editor.minimap','editor.advanced_find_replace','editor.split_view','editor.sticky_scroll','editor.breadcrumbs','editor.bracket_pair_colorization','editor.advanced_whitespace','editor.advanced_settings','editor.close_other_tabs','editor.reopen_closed_tab','editor.select_all_occurrences','editor.code_snippets','editor.search_across_files','editor.diff_view','editor.python_formatting'] as $required) {
    if (!isset(EDITOR_CAPABILITIES[$required])) { ok(false, "the brief's Professional capability $required is defined"); continue; }
    same(EDITOR_CAPABILITIES[$required]['tier'], EDITOR_TIER_PROFESSIONAL, "$required is a Professional capability");
}
foreach (['editor.syntax_highlighting','editor.file_type','editor.line_numbers','editor.auto_indent','editor.bracket_matching','editor.auto_close_brackets','editor.tabs','editor.unsaved_state','editor.save','editor.find','editor.text_editing','editor.comment_toggle','editor.duplicate_line','editor.move_line','editor.go_to_line','editor.word_wrap','editor.shortcuts','editor.clipboard','editor.python_errors','editor.run'] as $required) {
    if (!isset(EDITOR_CAPABILITIES[$required])) { ok(false, "the brief's Standard capability $required is defined"); continue; }
    same(EDITOR_CAPABILITIES[$required]['tier'], EDITOR_TIER_STANDARD, "$required is a Standard capability");
}
same(editor_plan_tier('free'), EDITOR_TIER_STANDARD, 'the Free plan maps to the Standard tier');
same(editor_plan_tier('pro'), EDITOR_TIER_PROFESSIONAL, 'the Pro plan maps to the Professional tier');
foreach (PLANS as $plan => $definition) {
    same(editor_plan_tier((string)$plan), $definition['workspace']['editor'], "the tier of $plan comes from PLANS, not from this file");
}

echo "\na plan's grants follow the catalogue and the real subscription\n";
$free = account('0935'.str_pad((string)random_int(0, 9999999), 7, '0', STR_PAD_LEFT), null);
$freeUser = user_row($free);
$freeMismatch = [];
foreach ($names as $name) {
    $expected = EDITOR_CAPABILITIES[$name]['tier'] === EDITOR_TIER_STANDARD;
    if (editor_can($freeUser, $name) !== $expected) $freeMismatch[] = $name;
}
same($freeMismatch, [], 'a Free account gets every Standard capability and no Professional one');
$pro = account('0936'.str_pad((string)random_int(0, 9999999), 7, '0', STR_PAD_LEFT), 'pro');
$proUser = user_row($pro);
$proMissing = array_values(array_filter($names, static fn(string $name): bool => !editor_can($proUser, $name)));
same($proMissing, [], 'a Pro account gets every capability in the catalogue');
ok(!editor_can($freeUser, 'editor.not_a_capability'), 'an unknown capability name is refused for Free');
ok(!editor_can($proUser, 'editor.not_a_capability'), 'an unknown capability name is refused for Pro too');
$refusedFeature = null;
try { editor_require($freeUser, 'editor.split_view'); } catch (EditorCapabilityRefused $e) { $refusedFeature = $e->feature; }
same($refusedFeature, 'editor.split_view', 'editor_require names the capability it refused');

// Expiry is decided from the subscription row, never from a client value.
set_plan($pro, 'pro', gmdate('Y-m-d H:i:s', time() - 60));
$expired = user_row($pro);
same((int)$expired['id'], $pro, 'the same account is read back after expiry');
same(entitlement_effective_plan($expired), 'free', 'an expired Pro subscription is a Free plan');
same(editor_plan_tier(entitlement_effective_plan($expired)), EDITOR_TIER_STANDARD, 'an expired Pro account is on the Standard tier immediately');
ok(!editor_can($expired, 'editor.split_view'), 'an expired account loses split view at once');
ok(!editor_can($expired, 'editor.python_formatting'), 'an expired account loses formatting at once');
ok(editor_can($expired, 'editor.tabs'), 'an expired account keeps multiple tabs');
ok(editor_can($expired, 'editor.run'), 'an expired account keeps running Python');
set_plan($pro, 'pro', gmdate('Y-m-d H:i:s', time() + 86400));

// A temporary grant raises the effective plan even without a subscription.
q('DELETE FROM subscriptions WHERE user_id=?', [$free]);
entitlement_grant_set($free, 'pro', gmdate('Y-m-d H:i:s', time() + 3600));
ok(editor_can(user_row($free), 'editor.python_formatting'), 'a temporary Pro grant opens the Professional tier');
entitlement_grant_clear($free);
ok(!editor_can(user_row($free), 'editor.python_formatting'), 'clearing the grant closes it again');

echo "\nthe bundle the editor page receives matches the gate\n";
$freeBundle = editor_bundle(user_row($free));
same($freeBundle['tier'], EDITOR_TIER_STANDARD, 'the Free bundle reports the Standard tier');
same($freeBundle['features'], editor_plan_capabilities('free'), 'the Free bundle lists exactly the free plan capabilities');
$leaked = array_values(array_filter($freeBundle['features'], static fn(string $f): bool => EDITOR_CAPABILITIES[$f]['tier'] !== EDITOR_TIER_STANDARD));
same($leaked, [], 'the Free bundle grants no Professional capability');
$proBundle = editor_bundle(user_row($pro));
same($proBundle['tier'], EDITOR_TIER_PROFESSIONAL, 'the Pro bundle reports the Professional tier');
same(count($proBundle['features']), count(EDITOR_CAPABILITIES), 'the Pro bundle lists every capability');
same($proBundle['unavailable'], array_keys(EDITOR_UNAVAILABLE), 'the bundle reports what the editor cannot do');

echo "\nProfessional settings are validated, saved and kept on downgrade\n";
same(editor_settings_sanitize(['font_size' => 99]), EDITOR_SETTINGS_DEFAULTS, 'an out-of-range font size falls back to the default');
same(editor_settings_sanitize(['font_size' => 'big']), EDITOR_SETTINGS_DEFAULTS, 'a non-numeric font size falls back to the default');
same(editor_settings_sanitize(['tab_size' => 3])['tab_size'], 4, 'a tab size outside 2/4/8 is not stored');
same(editor_settings_sanitize(['minimap' => '0'])['minimap'], false, 'a flag is stored as a boolean');
same(editor_settings_sanitize(['unknown_key' => 'x']), EDITOR_SETTINGS_DEFAULTS, 'an unknown key is dropped, not stored');
same(editor_settings_sanitize('not-an-array'), EDITOR_SETTINGS_DEFAULTS, 'a non-array payload is not stored');
$saved = editor_settings_save($pro, ['font_size' => 18, 'tab_size' => 2, 'minimap' => '0', 'whitespace' => '1']);
same($saved['font_size'], 18, 'the saved font size is returned');
same($saved['tab_size'], 2, 'the saved tab size is returned');
same($saved['minimap'], false, 'the saved minimap flag is returned');
same(editor_settings_load($pro), $saved, 'the saved settings read back unchanged');
set_plan($pro, 'pro', gmdate('Y-m-d H:i:s', time() - 60));
same(editor_settings_load($pro), $saved, 'a downgraded account keeps its saved settings');
$downgradedBundle = editor_bundle(user_row($pro));
same($downgradedBundle['tier'], EDITOR_TIER_STANDARD, 'the expired account is served the Standard tier');
same($downgradedBundle['settings'], $saved, 'the expired account still receives its settings, so renewal restores them');
set_plan($pro, 'pro', gmdate('Y-m-d H:i:s', time() + 86400));

echo "\nevery Professional request is refused for Free at the dispatch\n";
$freeProject = project($free, ['main.py' => "print('free')\n", 'helper.py' => "print('helper')\n", 'notes.md' => "# print\n"]);
$proProject = project($pro, ['main.py' => "print('pro')\nvalue = 1\n", 'lib/run.py' => "print('lib')\n", 'notes.md' => "print in markdown\n"]);
$result = request(['method' => 'GET', 'path' => 'workspace/search', 'uid' => $free, 'get' => ['id' => (string)$freeProject, 'q' => 'print']]);
ok(refused($result), 'search across files is refused for Free with the editor_capability code');
ok(!isset($result['json']['results']), 'the refused search returns no results');
$result = request(['method' => 'POST', 'path' => 'workspace/format', 'uid' => $free, 'post' => ['csrf' => 'test', 'id' => (string)$freeProject, 'path' => 'main.py', 'content' => "x=1\n"]]);
ok(refused($result), 'formatting is refused for Free with the editor_capability code');
ok(!isset($result['json']['content']), 'the refused format returns no content');
$result = request(['method' => 'POST', 'path' => 'workspace/editor-settings', 'uid' => $free, 'post' => ['csrf' => 'test', 'font_size' => '20']]);
ok(refused($result), 'saving settings is refused for Free with the editor_capability code');
same(editor_settings_load($free), EDITOR_SETTINGS_DEFAULTS, 'a refused settings write leaves nothing behind');

// The refusal comes before the project read, so a Free caller cannot probe ids.
$result = request(['method' => 'GET', 'path' => 'workspace/search', 'uid' => $free, 'get' => ['id' => '999999', 'q' => 'print']]);
ok(refused($result), 'a Free caller is refused before the project id is even looked up');
$result = request(['method' => 'GET', 'path' => 'workspace/search', 'uid' => $free, 'get' => ['id' => (string)$proProject, 'q' => 'print']]);
ok(refused($result), 'a Free caller cannot search another account\'s project');

// The existing version-comparison endpoints are the diff editor's backend.
$result = request(['method' => 'GET', 'path' => 'workspace/version-compare', 'uid' => $free, 'get' => ['id' => (string)$freeProject, 'version' => '0', 'to' => '0']]);
ok(refused($result), 'version comparison is refused for Free with the editor_capability code');

echo "\nPro callers are served their own project only\n";
$result = request(['method' => 'GET', 'path' => 'workspace/search', 'uid' => $pro, 'get' => ['id' => (string)$proProject, 'q' => 'print']]);
$hits = $result['json']['results'] ?? null;
ok(is_array($hits), 'the Pro search request completes');
same(count($hits ?? []), 2, 'the Pro search finds every .py hit and nothing else');
$filesHit = array_values(array_unique(array_map(static fn(array $hit): string => (string)$hit['file'], $hits ?? [])));
sort($filesHit);
same($filesHit, ['lib/run.py', 'main.py'], 'only code files are searched; the .md file is never matched');
same($hits[0]['line'] ?? null, 1, 'a hit carries its line number');
ok(isset($hits[1]['text']) && str_contains((string)$hits[1]['text'], 'print'), 'a hit carries the matching line text');
same($result['json']['truncated'] ?? null, false, 'a small project is not reported as truncated');
$result = request(['method' => 'GET', 'path' => 'workspace/search', 'uid' => $pro, 'get' => ['id' => (string)$freeProject, 'q' => 'print']]);
ok(!refused($result) && isset($result['json']['error']), 'another account\'s project is reported as not found');
ok(!str_contains($result['raw'], 'free'), 'the refusal leaks none of the other account\'s file content');
$result = request(['method' => 'GET', 'path' => 'workspace/search', 'uid' => $pro, 'get' => ['id' => (string)$proProject, 'q' => str_repeat('a', 81)]]);
ok(($result['json']['error'] ?? '') !== '' && !isset($result['json']['results']), 'an over-long search query is rejected');
$result = request(['method' => 'GET', 'path' => 'workspace/search', 'uid' => $pro, 'get' => ['id' => (string)$proProject, 'q' => 'PRINT', 'case' => '1']]);
same($result['json']['results'] ?? [], [], 'a case-sensitive search does not match lower-case text');
$result = request(['method' => 'GET', 'path' => 'workspace/search', 'uid' => $pro, 'get' => ['id' => (string)$proProject, 'q' => 'PRINT', 'case' => '0']]);
same(count($result['json']['results'] ?? []), 2, 'a case-insensitive search matches regardless of case');
// The data a project is built on is searched as well: a CSV row answers like a
// line of code, and notes that are neither code nor data stay out of the answer.
echo "\nCSV data is searched beside Python and notebooks\n";
$dataProject = project($pro, [
    'main.py' => "print('code')\n",
    'data/sales.csv' => "city,revenue\nTehran,120\nShiraz,90\n",
    'analysis.ipynb' => json_encode(['nbformat' => 4, 'metadata' => [], 'cells' => [
        ['cell_type' => 'code', 'metadata' => [], 'source' => ["revenue_by_city = data\n"]],
    ]], JSON_UNESCAPED_UNICODE),
    'notes.md' => "revenue in markdown\n",
    'notes.txt' => "revenue in plain text\n",
]);
$result = request(['method' => 'GET', 'path' => 'workspace/search', 'uid' => $pro, 'get' => ['id' => (string)$dataProject, 'q' => 'revenue']]);
$dataHits = $result['json']['results'] ?? [];
$dataFiles = array_values(array_unique(array_map(static fn(array $hit): string => (string)$hit['file'], $dataHits)));
sort($dataFiles);
same($dataFiles, ['analysis.ipynb', 'data/sales.csv'], 'a CSV row in a project with a notebook is found, and Markdown or TXT never is');
$csvHit = null;
foreach ($dataHits as $hit) if ($hit['file'] === 'data/sales.csv') { $csvHit = $hit; break; }
same($csvHit['kind'] ?? null, 'csv', 'the hit says it came from a CSV, so the panel needs no guessing');
same($csvHit['line'] ?? null, 1, 'a CSV hit carries the row it was found on');
ok(str_contains((string)($csvHit['text'] ?? ''), 'city,revenue'), 'a CSV hit carries the matching row');
$notebookHit = null;
foreach ($dataHits as $hit) if ($hit['file'] === 'analysis.ipynb') { $notebookHit = $hit; break; }
same($notebookHit['cell'] ?? null, 0, 'a notebook hit keeps naming the cell it is in');
$result = request(['method' => 'GET', 'path' => 'workspace/search', 'uid' => $pro, 'get' => ['id' => (string)$dataProject, 'q' => 'tehran', 'case' => '0']]);
same(count($result['json']['results'] ?? []), 1, 'a case-insensitive search finds a CSV value');
$result = request(['method' => 'GET', 'path' => 'workspace/search', 'uid' => $pro, 'get' => ['id' => (string)$dataProject, 'q' => 'tehran', 'case' => '1']]);
same($result['json']['results'] ?? [], [], 'a case-sensitive search respects the CSV text as written');

// The scan budget is a real ceiling: a project that cannot fit it is reported as
// truncated, and the file that would not fit is never expanded into memory. The
// small file is named so it is reached first, which makes the assertion hold
// whatever order the manifest is read in.
$bigProject = project($pro, ['a_small.py' => "print('small')\n", 'z_big.py' => str_repeat("print('big')\n", 90000)]);
$result = request(['method' => 'GET', 'path' => 'workspace/search', 'uid' => $pro, 'get' => ['id' => (string)$bigProject, 'q' => 'print']]);
$bigHits = array_values(array_unique(array_map(static fn(array $hit): string => (string)$hit['file'], $result['json']['results'] ?? [])));
same($bigHits, ['a_small.py'], 'a file beyond the scan budget is not searched');
same($result['json']['truncated'] ?? null, true, 'the search says it stopped before scanning the whole project');

echo "\nthe formatter is a real formatter\n";
if (!editor_formatter_ready()) {
    echo "  SKIP the formatter is not installed on this host (".(editor_formatter_bin() ?? 'none').")\n";
} else {
    $messy = "x=1\n\n\ndef  f( a,b ):\n  return a+b\n";
    $formatted = editor_format_python($messy, 'main.py');
    ok($formatted['ok'], 'valid but untidy code formats');
    ok(str_contains($formatted['content'], 'def f(a, b):'), 'the output is Black-formatted code');
    ok($formatted['content'] !== $messy, 'the output differs from the input');
    $broken = editor_format_python("def f(:\n  pass\n", 'main.py');
    ok(!$broken['ok'], 'code with a syntax error is refused');
    ok(trim($broken['message']) !== '' && mb_strlen($broken['message']) <= 260, 'the refusal carries a short, readable reason');
    ok($broken['content'] === '', 'a refused format returns no half-written content');
    $before = q('SELECT revision,files_json FROM project_workspaces WHERE project_id=?', [$proProject])->fetch();
    $result = request(['method' => 'POST', 'path' => 'workspace/format', 'uid' => $pro, 'post' => ['csrf' => 'test', 'id' => (string)$proProject, 'path' => 'main.py', 'content' => $messy]]);
    ok(isset($result['json']['content']) && ($result['json']['changed'] ?? false) === true, 'the Pro format request answers with formatted content');
    $after = q('SELECT revision,files_json FROM project_workspaces WHERE project_id=?', [$proProject])->fetch();
    same((int)$after['revision'], (int)$before['revision'], 'formatting never writes the project; the editor keeps it unsaved');
    same($after['files_json'], $before['files_json'], 'the stored files are unchanged by formatting');
    $result = request(['method' => 'POST', 'path' => 'workspace/format', 'uid' => $pro, 'post' => ['csrf' => 'test', 'id' => (string)$proProject, 'path' => 'main.py', 'content' => "def f(:\n  pass\n"]]);
    same($result['json']['code'] ?? '', 'format_failed', 'invalid code is answered with format_failed, not silently rewritten');
    ok(!isset($result['json']['content']), 'the failed format returns no content');
    $result = request(['method' => 'POST', 'path' => 'workspace/format', 'uid' => $pro, 'post' => ['csrf' => 'test', 'id' => (string)$proProject, 'path' => 'notes.md', 'content' => "# x\n"]]);
    ok(isset($result['json']['error']) && !isset($result['json']['content']), 'only a .py file can be formatted');
    $result = request(['method' => 'POST', 'path' => 'workspace/format', 'uid' => $pro, 'post' => ['csrf' => 'test', 'id' => (string)$proProject, 'path' => '../main.py', 'content' => "x=1\n"]]);
    ok(isset($result['json']['error']), 'a path outside the project is refused');
    $result = request(['method' => 'POST', 'path' => 'workspace/format', 'uid' => $pro, 'post' => ['csrf' => 'test', 'id' => (string)$proProject, 'path' => 'missing.py', 'content' => "x=1\n"]]);
    ok(isset($result['json']['error']), 'a file the project does not hold is refused');
    $result = request(['method' => 'POST', 'path' => 'workspace/format', 'uid' => $pro, 'post' => ['csrf' => 'test', 'id' => (string)$proProject, 'path' => 'main.py', 'content' => "x=1\n", 'plan' => 'pro']]);
    ok(isset($result['json']['error']), 'an unknown field in the format request is refused');
}

echo "\nsaving settings on the server round-trips for Pro\n";
$result = request(['method' => 'POST', 'path' => 'workspace/editor-settings', 'uid' => $pro, 'post' => ['csrf' => 'test', 'font_size' => '16', 'tab_size' => '8', 'minimap' => '0', 'breadcrumbs' => '1']]);
same($result['json']['settings']['font_size'] ?? null, 16, 'the Pro settings request saves the font size');
same($result['json']['settings']['tab_size'] ?? null, 8, 'the Pro settings request saves the tab size');
same($result['json']['settings']['minimap'] ?? null, false, 'the Pro settings request saves the flags');
same(editor_settings_load($pro)['font_size'], 16, 'the saved setting is what the next page load reads');
$result = request(['method' => 'POST', 'path' => 'workspace/editor-settings', 'uid' => $pro, 'post' => ['csrf' => 'test', 'font_size' => '20', 'admin' => '1']]);
ok(isset($result['json']['error']), 'an unknown field in the settings request is refused');
same(editor_settings_load($pro)['font_size'], 16, 'the refused settings request changed nothing');
// A write that carries only some keys changes only those keys.
$partial = editor_settings_save($pro, ['font_size' => 13]);
same($partial['tab_size'], 8, 'a partial settings write keeps the tab size already chosen');
same($partial['breadcrumbs'], true, 'a partial settings write keeps the flags already chosen');
same($partial['whitespace'], true, 'a partial settings write leaves the untouched keys at their stored value');
same((int)q('SELECT COUNT(*) FROM '.EDITOR_SETTINGS_TABLE.' WHERE user_id=?', [$pro])->fetchColumn(), 1, 'one account holds exactly one settings row');

echo "\nthe editor, the client and the plans page name only gated capabilities\n";
$views = (string)file_get_contents(ROOT.'/src/workspace_views.php');
$client = (string)file_get_contents(ROOT.'/public/assets/workspace.js');
$tools = (string)file_get_contents(ROOT.'/src/editor_tools.php');
$dispatch = (string)file_get_contents(ROOT.'/src/workspace.php');
$used = [];
foreach ([$views, $client, $tools, $dispatch] as $source) {
    if (preg_match_all('~editor\.[a-z][a-z0-9_]*~', $source, $m)) $used = array_merge($used, $m[0]);
}
$used = array_values(array_unique($used));
$unknown = array_values(array_filter($used, static fn(string $name): bool => !isset(EDITOR_CAPABILITIES[$name])));
same($unknown, [], 'no page, script or endpoint names a capability outside the catalogue');
$advertised = array_values(array_intersect($used, $unavailable));
same($advertised, [], 'a capability the editor cannot provide is never named in a page or script');
$proInSource = array_filter(array_keys(editor_capability_labels(EDITOR_TIER_PROFESSIONAL)), static fn(string $n): bool => in_array($n, $used, true));
same(count($proInSource), count(editor_capability_labels(EDITOR_TIER_PROFESSIONAL)), 'every Professional capability appears in the editor page or its script');

$table = comparison_table();
same($table['ویرایشگر کد'], [PLAN_EDITOR_LABELS['standard'], PLAN_EDITOR_LABELS['professional']], 'the plan table states the editor tier as PLANS defines it');
$courses = (string)file_get_contents(ROOT.'/src/courses_views.php');
ok(str_contains($courses, 'editor_capability_labels(EDITOR_TIER_STANDARD)'), 'the plans page renders the Standard list from the catalogue');
ok(str_contains($courses, 'editor_capability_labels(EDITOR_TIER_PROFESSIONAL)'), 'the plans page renders the Professional list from the catalogue');
foreach ([
    "editor_require(\$user,'editor.search_across_files')",
    "editor_require(\$user,'editor.python_formatting')",
    "editor_require(\$user,'editor.advanced_settings')",
] as $gate) {
    if (!str_contains($tools, $gate)) { ok(false, "the server gates: $gate"); continue; }
    ok(true, "the server gates: $gate");
}
ok(substr_count($dispatch, "editor_require(\$u,'editor.diff_view')") >= 2, 'every version-comparison endpoint is gated by editor.diff_view');
ok(str_contains($dispatch, 'catch (EditorCapabilityRefused'), 'a refused capability is caught by the dispatch');
ok(str_contains($dispatch, "'code'=>'editor_capability'"), 'a refused capability is answered with the editor_capability code');
ok(str_contains($dispatch, "'editor'=>editor_bundle(\$u)"), 'the workspace payload carries the editor bundle');
ok(preg_match("~can\('editor\.[a-z_]+'\)~", $client) === 1, 'the client enables Professional controls only through the capability list');
// A subscription that lapses while the page is open: the server answers 403
// editor_capability, and the page drops to the Standard editor in place.
ok(str_contains($client, "result.code === 'editor_capability' && editorGate.revoke"), 'the client reacts to a capability refusal from the server');
ok(str_contains($client, 'const can = feature => !editorGate.revoked && editorFeatureSet.has(feature);'), 'a refused capability stays closed for the rest of the page');
ok(str_contains($client, 'editorGate.revoke = () =>'), 'the client can move to the Standard editor without reloading');
ok((bool)preg_match('~editorGate\.revoke = \(\) => \{[^}]*splitNode\.hidden = true[^}]*minimapNode\.hidden = true~s', $client), 'the in-place downgrade closes the split pane and the minimap');
ok((bool)preg_match('~editorGate\.revoke = \(\) => \{[^}]*node\.dataset\.locked = \'1\'~s', $client), 'the in-place downgrade locks the Professional controls');
// The settings form and the endpoint must agree on the field list: the server
// rejects a key it does not know, so a field the client sends by habit would
// make every save fail.
$settingsFn = (string)strstr((string)strstr($client, 'async function saveEditorSettings'), 'function openSettings');
preg_match_all("~payload\\.append\\('([a-z_]+)'~", $settingsFn, $sentFields);
$knownSettings = ['csrf', 'font_size', 'tab_size', 'minimap', 'word_wrap', 'line_highlight', 'bracket_colors', 'whitespace', 'sticky_scroll', 'breadcrumbs'];
$unknownSent = array_values(array_diff($sentFields[1], $knownSettings, ['key']));
same($unknownSent, [], 'every field the settings form sends is one the endpoint accepts');
ok(str_contains($tools, "'csrf','font_size','tab_size'"), 'the endpoint states the same field list');
// The bar keeps its six most-used controls as icons and moves the rest into
// an overflow panel; both are built by the same lock helper pattern, so the
// check counts both and refuses a control written by hand.
$lockCalls = substr_count($views, '$proControl(') + substr_count($views, '$menuControl(');
ok($lockCalls >= 9, 'the Pro controls in the toolbar are rendered through the lock helpers');
ok(!preg_match('~data-ws-editor-feature="editor\\.~', $views), 'no Pro control is hand-written outside the lock helpers');

echo "\nthe page each plan is actually served matches its entitlements\n";
$freePage = request(['method' => 'RENDER', 'uid' => $free, 'id' => $freeProject])['raw'];
$proPage = request(['method' => 'RENDER', 'uid' => $pro, 'id' => $proProject])['raw'];
function page_features(string $html): array {
    if (!preg_match('~data-ws-editor-features="([^"]*)"~', $html, $m)) return ['<no-features-attribute>'];
    return array_values(array_filter(explode(',', $m[1])));
}
same(page_features($freePage), editor_plan_capabilities('free'), 'the Free page is served exactly the Standard capability list');
same(page_features($proPage), editor_plan_capabilities('pro'), 'the Pro page is served the full capability list');
same(substr_count($freePage, 'data-ws-editor-tier="standard"'), 1, 'the Free page reports the standard tier');
same(substr_count($proPage, 'data-ws-editor-tier="professional"'), 1, 'the Pro page reports the professional tier');
ok(str_contains($freePage, 'data-ws-editor-formatter="'.(editor_formatter_ready() ? '1' : '0').'"'), 'the page states whether the formatter is installed');
ok(str_contains($freePage, 'data-ws-file-tabs'), 'the Free page still has the multi-tab bar');
preg_match_all('~data-ws-editor-feature="(editor\.[a-z_]+)"([^>]*)~', $freePage, $freeControls, PREG_SET_ORDER);
ok(count($freeControls) > 0, 'the page renders the Professional controls');
$unlockedOnFree = array_values(array_filter($freeControls, static fn(array $m): bool => !str_contains($m[2], 'data-locked="1"')));
same($unlockedOnFree, [], 'every Professional control is locked on the Free page');
preg_match_all('~data-ws-editor-feature="(editor\.[a-z_]+)"([^>]*)~', $proPage, $proControls, PREG_SET_ORDER);
$lockedOnPro = array_values(array_filter($proControls, static fn(array $m): bool => str_contains($m[2], 'data-locked="1"')));
same($lockedOnPro, [], 'no Professional control is locked on the Pro page');
$named = array_values(array_unique(array_map(static fn(array $m): string => $m[1], $proControls)));
$notProfessional = array_values(array_filter($named, static fn(string $n): bool => (EDITOR_CAPABILITIES[$n]['tier'] ?? '') !== EDITOR_TIER_PROFESSIONAL));
same($notProfessional, [], 'a control is only ever wired to a Professional capability');
ok(str_contains($freePage, 'data-ws-find-modes role="group" aria-label="حالت‌های جستجوی پیشرفته" hidden'), 'the Free find bar hides the advanced modes');
ok(preg_match('~data-ws-find-modes role="group" aria-label="حالت‌های جستجوی پیشرفته"(?! hidden)~', $proPage) === 1, 'the Pro find bar offers the advanced modes');
ok(str_contains($freePage, 'این قابلیت ویژهٔ پلن پرو است'), 'the Free page says why a control is locked');
// The split pane is inert markup on both tiers: it starts empty and hidden and
// is only filled by the script after the capability check, so deleting the
// locked attribute on the Free toolbar button cannot open a working pane.
ok(preg_match('~<div class="ws-split" data-ws-split hidden></div>~', $freePage) === 1, 'the Free split pane starts empty and hidden');
ok(preg_match('~<div class="ws-split" data-ws-split hidden></div>~', $proPage) === 1, 'the Pro split pane starts empty and hidden');
ok(str_contains($freePage, 'data-ws-editor-lock'), 'the Free page explains the locked toolbar group');
ok(!str_contains($proPage, 'data-ws-editor-lock'), 'the Pro page shows no lock notice');
ok(str_contains($freePage, '/courses#plans'), 'the Free lock notice links to the existing upgrade page');

echo "\nresult: $pass passed, $fail failed\n";
if ($fail > 0) { echo "SOME SUITES FAILED\n"; exit(1); }
exit(0);
