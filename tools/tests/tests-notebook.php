<?php
declare(strict_types=1);

/* T10.0 — Jupyter-style notebooks with a persistent Python kernel.
 *
 * Two layers, deliberately separate:
 *
 *   · the document and its access rules — creation, ordering, autosave with a
 *     revision, plan gates, ownership — proved against a fresh database;
 *   · the kernel — the whole reason the feature exists. These cases run real
 *     cells through the real runner and assert what came back: that a variable,
 *     a function and an import survive between cells, that two notebooks never
 *     see each other's namespace, that a restart forgets everything, that an
 *     interrupt ends a cell but not the kernel, and that a shutdown leaves
 *     nothing running. They are skipped, loudly, when the runner is not
 *     configured — a notebook that only pretends to persist is not this task.
 *
 * Every endpoint answers with ws_reply() and exits, so each request runs in a
 * child (fixtures/notebook-endpoint.php) through ws_get()/ws_post(), the same
 * dispatch the browser uses.
 *
 * Run through tools/tests/run.sh, which supplies a fresh SQLite database and
 * the runner endpoint when the host has one.
 */

define('ROOT', getenv('APP_ROOT') ?: '/var/www/noventix');
putenv('DB_DSN=sqlite:'.(getenv('NOTEBOOK_DB') ?: '/tmp/nv-notebook/db.sqlite'));
require ROOT.'/src/app.php';

$pass = 0; $fail = 0; $skip = 0;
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
function skipped(string $label): void {
    global $skip; $skip++; echo "  SKIP $label\n";
}

// ---- Fixtures -------------------------------------------------------------
function account(string $phone, string $plan = 'free'): int {
    q('INSERT INTO users(name,phone) VALUES (?,?)', ['نوتبوک', $phone]);
    $id = (int)db()->lastInsertId();
    q("INSERT INTO subscriptions(user_id,plan,status,starts_at,expires_at) VALUES (?,?,'active',?,?)",
      [$id, $plan, gmdate('Y-m-d H:i:s', time() - 3600), gmdate('Y-m-d H:i:s', time() + 86400)]);
    return $id;
}
function project(int $uid, array $files = ['main.py' => "x = 500\n"]): int {
    $pid = ws_create($uid, 0, 'notebook-project');
    $clean = [];
    foreach ($files as $path => $text) $clean[$path] = ['kind' => 'file', 'data' => base64_encode($text)];
    $manifest = ws_manifest($clean);
    q('UPDATE project_workspaces SET files_json=?,bytes=?,revision=revision+1 WHERE project_id=?',
      [$manifest['json'], $manifest['bytes'], $pid]);
    return $pid;
}
function request(array $spec): array {
    $script = __DIR__.'/fixtures/notebook-endpoint.php';
    $command = escapeshellarg(getenv('PHP_BIN') ?: PHP_BINARY).' -d display_errors=0 '.escapeshellarg($script).' '
        .escapeshellarg(base64_encode(json_encode($spec, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)));
    $lines = [];
    exec($command.' 2>/dev/null', $lines, $status);
    $raw = implode("\n", $lines);
    // The child hands back the status it set next to the body it wrote, because
    // ws_reply() exits before either can be read here.
    $envelope = json_decode($raw, true);
    if (is_array($envelope) && array_key_exists('status', $envelope) && array_key_exists('body', $envelope)) {
        $status = (int)$envelope['status'];
        $raw = (string)$envelope['body'];
    }
    return ['status' => $status, 'raw' => $raw, 'json' => json_decode($raw, true)];
}
function post(int $uid, string $path, array $body): array {
    // Every write the page makes carries the token from its own markup; the
    // fixture session holds the same value, so a request built here reaches
    // the handler exactly as the browser's does.
    return request(['uid' => $uid, 'method' => 'POST', 'path' => $path,
        'post' => $body + ['csrf' => 'test-token']]);
}
function get(int $uid, string $path, array $query): array {
    return request(['uid' => $uid, 'method' => 'GET', 'path' => $path, 'get' => $query]);
}
function notebook(int $uid, int $pid, string $path = ''): array {
    $query = ['id' => $pid];
    if ($path !== '') $query['document'] = $path;
    $answer = get($uid, 'workspace/notebook', $query);
    return is_array($answer['json']) ? $answer['json'] : [];
}
function code_cell(array $doc): ?string {
    foreach ($doc['cells'] ?? [] as $cell) if (($cell['type'] ?? '') === 'code') return $cell['id'];
    return null;
}
// Runs one cell and waits for the answer the backend stored for it. A start
// the server refused is reported here: without it, the only symptom downstream
// is a missing output and the reason the cell never ran is lost.
function run_cell(int $uid, int $pid, string $cell, string $code, int $wait = 45, string $path = ''): array {
    $body = ['id' => $pid, 'cell' => $cell, 'code' => $code];
    if ($path !== '') $body['document'] = $path;
    $start = post($uid, 'workspace/notebook-execute', $body);
    if ($start['status'] !== 202 || (string)($start['json']['token'] ?? '') === '') {
        echo '  the cell was not accepted: '.$start['status'].' '.json_encode($start['json'], JSON_UNESCAPED_UNICODE)."\n";
        return ['transport' => $start];
    }
    $token = (string)$start['json']['token'];
    $deadline = microtime(true) + $wait;
    while (microtime(true) < $deadline) {
        $query = ['id' => $pid, 'token' => $token];
        if ($path !== '') $query['document'] = $path;
        $poll = get($uid, 'workspace/notebook-cell', $query);
        if (($poll['json']['state'] ?? '') === 'done') return $poll['json'];
        usleep(400000);
    }
    return ['state' => 'timeout'];
}
function runner_configured(): bool { return ws_runner_ready(); }

// ==== Document and access ==================================================

echo "\n-- document\n";
$alice = account('09120000101');
$bob = account('09120000102');
$pid = project($alice);

$doc = notebook($alice, $pid);
same($doc['revision'] ?? null, 1, 'a notebook is created on first open at revision 1');
same(count($doc['cells'] ?? []), 2, 'a new notebook starts with a starter cell and one empty cell below it');
same($doc['cells'][1]['source'] ?? null, '', 'the second cell is empty and ready to type in');
same($doc['cells'][0]['type'] ?? null, 'code', 'the first cell is a code cell');
same($doc['kernel']['state'] ?? null, 'stopped', 'a new notebook has no kernel running');
same($doc['can_run'] ?? null, true, 'the free plan may run cells');

$cell = $doc['cells'][0]['id'];
$saved = post($alice, 'workspace/notebook-save', ['id' => $pid, 'revision' => 1, 'cells' => json_encode([
    ['id' => $cell, 'type' => 'markdown', 'source' => "# عنوان\nمتن توضیح"],
    ['id' => nb_uuid(), 'type' => 'code', 'source' => 'print(1)'],
])]);
same($saved['status'], 200, 'saving a notebook is accepted');
$fresh = notebook($alice, $pid);
same($fresh['revision'] ?? null, 2, 'a save advances the revision');
same(array_column($fresh['cells'], 'type'), ['markdown', 'code'], 'cell order and type survive a reload');
same($fresh['cells'][0]['source'] ?? null, "# عنوان\nمتن توضیح", 'cell text survives a reload');

$stale = post($alice, 'workspace/notebook-save', ['id' => $pid, 'revision' => 1, 'cells' => json_encode([
    ['id' => $cell, 'type' => 'code', 'source' => 'x = 1'],
])]);
same($stale['status'], 409, 'an outdated revision is refused');
same($stale['json']['code'] ?? null, 'notebook_conflict', 'the conflict carries a code the panel can act on');
same(count(notebook($alice, $pid)['cells']), 2, 'a refused save changes nothing');

$badType = post($alice, 'workspace/notebook-save', ['id' => $pid, 'revision' => 2, 'cells' => json_encode([
    ['id' => $cell, 'type' => 'shell', 'source' => 'ls'],
])]);
same($badType['status'], 422, 'an unknown cell type is refused');
$duplicate = post($alice, 'workspace/notebook-save', ['id' => $pid, 'revision' => 2, 'cells' => json_encode([
    ['id' => $cell, 'type' => 'code', 'source' => '1'],
    ['id' => $cell, 'type' => 'code', 'source' => '2'],
])]);
same($duplicate['status'], 422, 'a repeated cell id is refused');
$huge = post($alice, 'workspace/notebook-save', ['id' => $pid, 'revision' => 2, 'cells' => json_encode([
    ['id' => $cell, 'type' => 'code', 'source' => str_repeat('x', NB_MAX_CELL_BYTES + 1)],
])]);
same($huge['status'], 422, 'an oversized cell is refused');

echo "\n-- ownership\n";
same(get($bob, 'workspace/notebook', ['id' => $pid])['status'], 404, 'another account cannot open the notebook');
same(post($bob, 'workspace/notebook-save', ['id' => $pid, 'revision' => 2, 'cells' => '[]'])['status'], 404,
     'another account cannot save into it');
same(post($bob, 'workspace/notebook-execute', ['id' => $pid, 'cell' => $cell, 'code' => '1'])['status'], 404,
     'another account cannot run a cell in it');
same((int)q('SELECT COUNT(*) FROM workspace_notebooks WHERE project_id=?', [$pid])->fetchColumn(), 1,
     'refused requests created no extra notebook');

echo "\n-- cleared outputs\n";
// Seeded directly: this checks the write path, not the kernel.
q('UPDATE workspace_notebooks SET outputs_json=? WHERE project_id=?',
  [json_encode([$cell => ['status' => 'ok', 'stdout' => "1\n", 'stderr' => '', 'error' => '', 'result' => null, 'images' => [], 'truncated' => false, 'at' => gmdate('Y-m-d H:i:s')]]), $pid]);
same(array_key_exists($cell, notebook($alice, $pid)['outputs']), true, 'a saved output is returned with the document');
post($alice, 'workspace/notebook-clear', ['id' => $pid, 'cell' => $cell]);
same(count(notebook($alice, $pid)['outputs']), 0, 'clearing one cell removes its output');

echo "\n-- rendered surface\n";
$render = request(['uid' => $alice, 'method' => 'RENDER', 'id' => $pid]);
foreach ([
    'data-ws-notebook' => 'the notebook surface is rendered',
    'data-ws-nb="run"' => 'Run Cell is a real control',
    'data-ws-nb="run-next"' => 'Run Cell and Next is a real control',
    'data-ws-nb="run-all"' => 'Run All Cells is a real control',
    'data-ws-nb="restart"' => 'Restart Kernel is a real control',
    'data-ws-nb="add-code"' => 'Add Code Cell is a real control',
    'data-ws-nb="add-markdown"' => 'Add Markdown Cell is a real control',
    'data-ws-nb="up"' => 'Move Cell Up is a real control',
    'data-ws-nb="down"' => 'Move Cell Down is a real control',
    'data-ws-nb="type"' => 'Change Cell Type is a real control',
    'data-ws-nb="remove"' => 'Delete Cell is a real control',
    'data-ws-nb="clear"' => 'Clear Output is a real control',
    'data-ws-nb-state' => 'Kernel Status is shown',
    'data-ws-nb-save' => 'the save state of the file is shown',
    'data-ws-nb-interrupt' => 'Interrupt is offered while a cell runs',
    '/assets/notebook.js' => 'the notebook script is loaded',
    'data-ws-nb-kernel-box' => 'the kernel has its own status chip',
    'ws-nb-toolbar__group--run' => 'the run controls are grouped apart from the document controls',
] as $needle => $label) ok(str_contains($render['raw'], $needle), $label);
ok(!str_contains($render['raw'], 'data-ws-nb-switch'), 'the notebook is not a mode the reader has to switch into');
ok(!str_contains($render['raw'], 'data-ws-ipynb-bar'), 'the raw JSON is never offered as an editor view');

// ==== One document per .ipynb ==============================================

// The notebook is opened by clicking a file, so a project may hold several
// notebooks at once. These cases prove the document follows the path: the
// cells come from that file, saving one file leaves the other alone, and the
// write produces a real nbformat document rather than the editor's JSON.
echo "\n-- one document per file\n";
$nb = ['cells' => [
    ['cell_type' => 'code', 'id' => 'aaaaaaaa-1111-4111-8111-111111111111', 'metadata' => ['tags' => ['demo']],
     'source' => ["x = 10\n", 'print(x)'], 'execution_count' => null, 'outputs' => []],
    ['cell_type' => 'markdown', 'id' => 'bbbbbbbb-2222-4222-8222-222222222222', 'metadata' => [],
     'source' => ['# عنوان']],
], 'metadata' => ['kernelspec' => ['name' => 'python3', 'display_name' => 'Python 3']], 'nbformat' => 4, 'nbformat_minor' => 5];
$filesPid = project($alice, [
    'analysis.ipynb' => json_encode($nb, JSON_UNESCAPED_UNICODE),
    'other.ipynb' => json_encode(['cells' => [['cell_type' => 'code', 'id' => 'cccccccc-3333-4333-8333-333333333333',
        'metadata' => [], 'source' => ['print("other")'], 'execution_count' => null, 'outputs' => []]],
        'metadata' => [], 'nbformat' => 4, 'nbformat_minor' => 5], JSON_UNESCAPED_UNICODE),
    'notes.txt' => 'not a notebook',
]);
$fileDoc = get($alice, 'workspace/notebook', ['id' => $filesPid, 'document' => 'analysis.ipynb'])['json'] ?? [];
same($fileDoc['path'] ?? null, 'analysis.ipynb', 'the document is read for the file that was clicked');
same(array_column($fileDoc['cells'] ?? [], 'type'), ['code', 'markdown'], 'the cells come from the .ipynb, not from a starter template');
same($fileDoc['cells'][0]['source'] ?? null, "x = 10\nprint(x)", 'cell source is joined from its lines exactly');
same($fileDoc['revision'] ?? null, 1, 'a file-backed notebook starts at revision 1');

$edited = post($alice, 'workspace/notebook-save', ['id' => $filesPid, 'document' => 'analysis.ipynb', 'revision' => 1,
    'cells' => json_encode([
        ['id' => $fileDoc['cells'][0]['id'], 'type' => 'code', 'source' => "x = 10\ny = 20\nprint(x + y)"],
        ['id' => $fileDoc['cells'][1]['id'], 'type' => 'markdown', 'source' => '# عنوان'],
        ['id' => nb_uuid(), 'type' => 'code', 'source' => 'print("added")'],
    ])]);
same($edited['status'], 200, 'the file document accepts a save');

$written = post($alice, 'workspace/notebook-file-save', ['id' => $filesPid, 'document' => 'analysis.ipynb']);
same($written['status'], 200, 'the .ipynb can be written');
$ipynb = json_decode((string)base64_decode((string)($written['json']['data'] ?? ''), true), true);
ok(is_array($ipynb), 'the written file is JSON');
same($ipynb['nbformat'] ?? null, 4, 'the written file is nbformat 4');
same(count($ipynb['cells'] ?? []), 3, 'every cell is written');
same($ipynb['cells'][0]['cell_type'] ?? null, 'code', 'cell types are written');
same(implode('', $ipynb['cells'][0]['source'] ?? []), "x = 10\ny = 20\nprint(x + y)", 'cell source is written in nbformat line form');
ok(isset($ipynb['cells'][0]['id']) && strlen((string)$ipynb['cells'][0]['id']) === 36, 'every cell keeps an id');
same($ipynb['metadata']['kernelspec']['name'] ?? null, 'python3', 'the kernelspec names the interpreter that runs it');
$stored = json_decode((string)base64_decode((string)(nb_project_files($alice, $filesPid)['analysis.ipynb']['data'] ?? ''), true), true);
same(count($stored['cells'] ?? []), 3, 'the project file now holds the saved notebook');

$otherDoc = get($alice, 'workspace/notebook', ['id' => $filesPid, 'document' => 'other.ipynb'])['json'] ?? [];
same($otherDoc['path'] ?? null, 'other.ipynb', 'the second file opens its own document');
same(count($otherDoc['cells'] ?? []), 1, 'the second file is not given the first file\'s cells');
same($otherDoc['cells'][0]['source'] ?? null, 'print("other")', 'the second file keeps its own source');
same((int)$otherDoc['revision'], 1, 'the second file has its own revision');
same((int)(get($alice, 'workspace/notebook', ['id' => $filesPid, 'document' => 'analysis.ipynb'])['json']['revision'] ?? 0), 2,
     'saving one file does not touch the other');

same(post($alice, 'workspace/notebook-file-save', ['id' => $filesPid, 'document' => 'notes.txt'])['status'], 422,
     'a path that is not an .ipynb is refused');
same(post($alice, 'workspace/notebook-file-save', ['id' => $filesPid, 'document' => 'missing.ipynb'])['status'], 422,
     'a path that is not in the project is refused');
same(post($alice, 'workspace/notebook-file-save', ['id' => $filesPid])['status'], 422,
     'a write without a document is refused instead of writing the project-wide notebook');
same(get($bob, 'workspace/notebook', ['id' => $filesPid, 'document' => 'analysis.ipynb'])['status'], 404,
     'another account cannot read the document by its path');

// ==== Real kernel ==========================================================

if (!runner_configured()) {
    skipped('the kernel cases need PYTHON_RUNNER_URL/PYTHON_RUNNER_TOKEN; set NV_RUNNER_ENV and re-run');
} else {
    // The runner is shared with the live site, so the baseline is what this
    // suite found, not zero: the last case compares against it.
    $baseline = (int)(ws_runner('GET', '/health')['kernels'] ?? 0);

    echo "\n-- the kernel is ready before the first cell\n";
    // An existing project is warmed rather than a fourth one: the suite's own
    // plan ceiling is a feature checked elsewhere, and the point here is the
    // kernel, not another project.
    $warmPid = $filesPid;
    $warm = post($alice, 'workspace/notebook-warm', ['id' => $warmPid]);
    same($warm['status'], 200, 'entering the workspace can ask for a kernel');
    same($warm['json']['can_run'] ?? null, true, 'the answer says whether this plan may run');
    same($warm['json']['kernel']['state'] ?? null, 'idle', 'the kernel is ready before any cell is run');
    $warmKernel = $warm['json']['kernel']['id'] ?? '';
    $warmCount = (int)(ws_runner('GET', '/health')['kernels'] ?? 0);
    same(post($alice, 'workspace/notebook-warm', ['id' => $warmPid])['json']['kernel']['id'] ?? null, $warmKernel,
         'a second entry keeps the same kernel');
    same((int)(ws_runner('GET', '/health')['kernels'] ?? 0), $warmCount, 'and starts no second sandbox');
    $warmDoc = notebook($alice, $warmPid);
    same($warmDoc['kernel']['id'] ?? null, $warmKernel, 'the document reports the warmed kernel');
    // The first Run joins the kernel the workspace already has instead of
    // replacing it: same sandbox, one more cell in it.
    $warmRun = run_cell($alice, $warmPid, $warmDoc['cells'][0]['id'], 'print("warm")');
    same($warmRun['output']['stdout'] ?? null, "warm\n", 'the first cell runs on the warmed kernel');
    same((int)(ws_runner('GET', '/health')['kernels'] ?? 0), $warmCount, 'running the first cell starts nothing new');
    same(post($alice, 'workspace/notebook-shutdown', ['id' => $warmPid])['status'], 200, 'the warmed kernel shuts down');

    echo "\n-- the brief's own example\n";
    $pid = project($alice);
    $doc = notebook($alice, $pid);
    $c1 = $doc['cells'][0]['id'];
    post($alice, 'workspace/notebook-save', ['id' => $pid, 'revision' => 1, 'cells' => json_encode([
        ['id' => $c1, 'type' => 'code', 'source' => ''],
    ])]);
    $doc = notebook($alice, $pid);

    $a = run_cell($alice, $pid, $doc['cells'][0]['id'], "x = 100\nname = \"Noventix\"");
    same($a['output']['status'] ?? null, 'ok', 'cell 1 runs');
    $b = run_cell($alice, $pid, $doc['cells'][0]['id'], "y = 200\nprint(x + y)\nprint(name)");
    same($b['output']['stdout'] ?? null, "300\nNoventix\n", 'cell 2 sees cell 1\'s variables');
    $c = run_cell($alice, $pid, $doc['cells'][0]['id'], "def calculate(a, b):\n    return a * b\n\ncalculate(x, y)");
    same($c['output']['result'] ?? null, '20000', 'cell 3 defines a function and shows the final expression');
    same($c['output']['status'] ?? null, 'ok', 'cell 3 ends without an error');
    same($c['execution_count'] ?? null, 3, 'the kernel counts the cells it has run');
    same(notebook($alice, $pid)['kernel']['execution_count'] ?? null, 3, 'the stored document reports the same count');

    echo "\n-- acceptance tests 2 and 3\n";
    $greet = run_cell($alice, $pid, $doc['cells'][0]['id'], "def greet():\n    return \"Hello Noventix\"");
    same($greet['output']['status'] ?? null, 'ok', 'a function can be defined');
    same(run_cell($alice, $pid, $doc['cells'][0]['id'], 'greet()')['output']['result'] ?? null, "'Hello Noventix'",
         'the function returns its value in the next cell');
    run_cell($alice, $pid, $doc['cells'][0]['id'], 'import math');
    same(run_cell($alice, $pid, $doc['cells'][0]['id'], 'math.sqrt(144)')['output']['result'] ?? null, '12.0',
         'an import survives into the next cell');

    echo "\n-- a cell error does not end the kernel\n";
    $failure = run_cell($alice, $pid, $doc['cells'][0]['id'], "open('does-not-exist.txt')");
    same($failure['output']['status'] ?? null, 'error', 'a failing cell is reported as an error');
    ok(str_contains((string)($failure['output']['error'] ?? ''), 'FileNotFoundError'), 'the traceback names the exception');
    ok(!str_contains((string)($failure['output']['error'] ?? ''), 'kernel.py'), 'the traceback hides the runner\'s own frames');
    same(notebook($alice, $pid)['kernel']['state'] ?? null, 'idle', 'the kernel is idle and usable after an error');
    same(run_cell($alice, $pid, $doc['cells'][0]['id'], 'x')['output']['result'] ?? null, '100',
         'the namespace is intact after the error');

    echo "\n-- charts in a notebook\n";
    // A notebook chart is not a saved file: the kernel hands back the figure
    // the cell left open, and the panel shows it in the same answer.
    $chart = run_cell($alice, $pid, $doc['cells'][0]['id'],
        "import matplotlib\nmatplotlib.use('Agg')\nimport matplotlib.pyplot as plt\n"
        ."plt.plot([1, 2, 3], [1, 4, 9])\nplt.title('line')\n"
        ."plt.figure()\nplt.bar(['a', 'b'], [2, 3])\nplt.title('bar')\n", 60);
    same($chart['output']['status'] ?? null, 'ok', 'a cell that draws two figures succeeds');
    $images = is_array($chart['output']['images'] ?? null) ? $chart['output']['images'] : [];
    same(count($images), 2, 'both open figures come back with the cell answer');
    foreach ($images as $image) {
        $raw = base64_decode((string)($image['data'] ?? ''), true);
        ok(is_string($raw) && substr($raw, 0, 8) === "\x89PNG\r\n\x1a\n", 'the cell image is a PNG, not a path');
        ok(strlen((string)$raw) > 1000, 'the image has real content');
    }
    same(run_cell($alice, $pid, $doc['cells'][0]['id'], 'plt.get_fignums()')['output']['result'] ?? null, '[]',
         'the figures are closed after the cell, so a later cell does not repeat them');
    $one = run_cell($alice, $pid, $doc['cells'][0]['id'], "plt.plot([2, 1])\nplt.title('second cell')\n", 60);
    same(count($one['output']['images'] ?? []), 1, 'the next chart cell returns its own single figure');
    same(notebook($alice, $pid)['kernel']['state'] ?? null, 'idle', 'the kernel is idle after drawing charts');

    echo "\n-- test 4: notebooks are isolated\n";
    $second = project($bob);
    $doc2 = notebook($bob, $second);
    $leak = run_cell($bob, $second, $doc2['cells'][0]['id'], 'print(secret_value if False else name)');
    same($leak['output']['status'] ?? null, 'error', 'a second notebook cannot see the first notebook\'s names');
    ok(str_contains((string)($leak['output']['error'] ?? ''), 'NameError'), 'the failure is a NameError, not a stale value');
    $kernelOne = (string)q('SELECT kernel_id FROM workspace_notebooks WHERE project_id=?', [$pid])->fetchColumn();
    $kernelTwo = (string)q('SELECT kernel_id FROM workspace_notebooks WHERE project_id=?', [$second])->fetchColumn();
    ok($kernelOne !== '' && $kernelTwo !== '' && $kernelOne !== $kernelTwo, 'each workspace has its own kernel identity, never a shared one');
    same(run_cell($alice, $pid, $doc['cells'][0]['id'], 'name')['output']['result'] ?? null, "'Noventix'",
         'the first notebook still has its own namespace');

    echo "\n-- test 5: restart forgets\n";
    $restart = post($alice, 'workspace/notebook-restart', ['id' => $pid]);
    same($restart['status'], 200, 'restart is accepted');
    same($restart['json']['execution_count'] ?? null, 0, 'restart resets the execution counter');
    $after = run_cell($alice, $pid, $doc['cells'][0]['id'], 'name');
    same($after['output']['status'] ?? null, 'error', 'the old variable is gone after a restart');
    ok(str_contains((string)($after['output']['error'] ?? ''), 'NameError'), 'and the error says why');
    same($after['execution_count'] ?? null, 1, 'the fresh kernel counts from one');

    echo "\n-- test 7: interrupt\n";
    run_cell($alice, $pid, $doc['cells'][0]['id'], 'kept = 42');
    $loop = post($alice, 'workspace/notebook-execute', [
        'id' => $pid, 'cell' => $doc['cells'][0]['id'], 'code' => "import time\nwhile True: time.sleep(0.05)",
    ]);
    same($loop['status'], 202, 'a long cell starts');
    usleep(1200000);
    $busy = post($alice, 'workspace/notebook-execute', ['id' => $pid, 'cell' => $doc['cells'][0]['id'], 'code' => '1']);
    same($busy['status'], 429, 'a second cell is refused while one runs');
    same($busy['json']['code'] ?? null, 'cell_running', 'the refusal says the cell is running');
    $interrupted = post($alice, 'workspace/notebook-interrupt', ['id' => $pid]);
    same($interrupted['status'], 200, 'interrupt is accepted');
    $deadline = microtime(true) + 20;
    $answer = null;
    while (microtime(true) < $deadline) {
        $poll = get($alice, 'workspace/notebook-cell', ['id' => $pid, 'token' => $loop['json']['token']]);
        if (($poll['json']['state'] ?? '') === 'done') { $answer = $poll['json']; break; }
        usleep(300000);
    }
    same($answer['output']['status'] ?? null, 'interrupted', 'the interrupted cell reports it was stopped');
    same(notebook($alice, $pid)['kernel']['state'] ?? null, 'idle', 'the kernel survives an interrupt');
    same(run_cell($alice, $pid, $doc['cells'][0]['id'], 'kept')['output']['result'] ?? null, '42',
         'the namespace survives an interrupt');

    echo "\n-- test 8: the cell deadline\n";
    $slow = run_cell($alice, $pid, $doc['cells'][0]['id'], "while True:\n    pass", 90);
    same($slow['output']['status'] ?? null, 'timeout', 'a cell past the plan ceiling is stopped');
    same(notebook($alice, $pid)['kernel']['state'] ?? null, 'idle', 'the kernel is usable after a timeout');

    echo "\n-- test 11: the sandbox still holds\n";
    // /etc/passwd belongs to the image itself, so reading it proves nothing.
    // What the sandbox must not expose is the host's own tree and the runner's
    // credentials, and the interpreter must not run as a privileged user.
    $host = run_cell($alice, $pid, $doc['cells'][0]['id'], "open('/var/www/noventix/src/app.php').read(10)");
    same($host['output']['status'] ?? null, 'error', 'the host application tree is not readable from a kernel');
    $secrets = run_cell($alice, $pid, $doc['cells'][0]['id'], "open('/etc/noventix-runner.env').read(10)");
    same($secrets['output']['status'] ?? null, 'error', 'the runner credentials are not readable from a kernel');
    $writes = run_cell($alice, $pid, $doc['cells'][0]['id'], "open('/opt/runner/probe.txt', 'w').write('x')");
    same($writes['output']['status'] ?? null, 'error', 'the image is read-only inside a kernel');
    same(run_cell($alice, $pid, $doc['cells'][0]['id'], "import os\nos.getuid()")['output']['result'] ?? null,
         '65532', 'the interpreter runs as the unprivileged sandbox user');
    $network = run_cell($alice, $pid, $doc['cells'][0]['id'], "import socket\nsocket.create_connection(('1.1.1.1', 53), 2)");
    same($network['output']['status'] ?? null, 'error', 'a kernel cannot open a network connection');
    same(run_cell($alice, $pid, $doc['cells'][0]['id'], "open('main.py').read().strip()")['output']['result'] ?? null,
         "'x = 500'", 'the project files are present in the sandbox');
    $kernelOne = (string)q('SELECT kernel_id FROM workspace_notebooks WHERE project_id=?', [$pid])->fetchColumn();
    $refused = false;
    try { ws_runner('GET', '/kernels/'.$kernelOne.'?owner='.$bob); }
    catch (WsRunnerMissing $e) { $refused = true; }
    ok($refused, 'the runner refuses another account\'s kernel identity');

    echo "\n-- test 12: shutdown leaves nothing running\n";
    $before = (int)(ws_runner('GET', '/health')['kernels'] ?? 0);
    $off = post($alice, 'workspace/notebook-shutdown', ['id' => $pid]);
    same($off['status'], 200, 'shutdown is accepted');
    same($off['json']['kernel']['state'] ?? null, 'stopped', 'the document records the kernel as stopped');
    $gone = false;
    try { ws_runner('GET', '/kernels/'.$kernelOne.'?owner='.$alice); }
    catch (WsRunnerMissing $e) { $gone = true; }
    ok($gone, 'the kernel is gone from the runner after shutdown');
    $after = (int)(ws_runner('GET', '/health')['kernels'] ?? 0);
    ok($after < $before, 'the runner holds one fewer kernel');
    $revived = run_cell($alice, $pid, $doc['cells'][0]['id'], "x = 7\nx");
    // A failure here has to name the reply, or "null" is all the log can say.
    if (($revived['output']['result'] ?? null) !== '7') echo '  revived reply: '.json_encode($revived, JSON_UNESCAPED_UNICODE)."\n";
    same($revived['output']['result'] ?? null, '7', 'the next cell starts a fresh kernel on demand');

    echo "\n-- one workspace, three notebooks\n";
    // The kernel belongs to the workspace, so a second and third .ipynb share
    // the interpreter the first one started. These cases are the product's own
    // acceptance list: a value set in the first notebook is readable in the
    // second, opening a third starts nothing, a reload finds the same
    // namespace, and a restart clears it for all of them at once.
    $multi = account('09120000103');
    // The runner fits two kernels at once and the cases above still hold
    // theirs, so the slots are released before this block asks for one. That
    // the whole three-notebook workspace needs only one is the point of it.
    post($alice, 'workspace/notebook-shutdown', ['id' => $pid]);
    post($bob, 'workspace/notebook-shutdown', ['id' => $second]);
    $ipynb = static function (string $source): string {
        return json_encode([
            'cells' => [['cell_type' => 'code', 'id' => 'dddddddd-5555-4555-8555-555555555555',
                'metadata' => [], 'execution_count' => null, 'outputs' => [], 'source' => [$source]]],
            'metadata' => ['kernelspec' => ['name' => 'python3', 'display_name' => 'Python 3', 'language' => 'python']],
            'nbformat' => 4, 'nbformat_minor' => 5,
        ], JSON_UNESCAPED_UNICODE);
    };
    $three = project($multi, [
        'a.ipynb' => $ipynb('print("a")'),
        'b.ipynb' => $ipynb('print("b")'),
        'c.ipynb' => $ipynb('print("c")'),
    ]);
    $docA = notebook($multi, $three, 'a.ipynb');
    $cellA = code_cell($docA);
    $docB = notebook($multi, $three, 'b.ipynb');
    $cellB = code_cell($docB);
    $docC = notebook($multi, $three, 'c.ipynb');
    $cellC = code_cell($docC);
    ok($cellA !== null && $cellB !== null && $cellC !== null, 'three notebooks open in one workspace');

    // A — the first notebook
    $a = run_cell($multi, $three, (string)$cellA, "first_notebook_value = 100\nprint(first_notebook_value)", 45, 'a.ipynb');
    same(trim((string)($a['output']['stdout'] ?? '')), '100', 'A: the first notebook runs and prints 100');

    // B — a second notebook, without restarting anything
    $b = run_cell($multi, $three, (string)$cellB, 'print("SECOND_NOTEBOOK_WORKS")', 45, 'b.ipynb');
    same(trim((string)($b['output']['stdout'] ?? '')), 'SECOND_NOTEBOOK_WORKS', 'B: the second notebook runs without touching the first');

    // C — the namespace is shared, because the kernel is the workspace's
    $c = run_cell($multi, $three, (string)$cellB, 'print(first_notebook_value)', 45, 'b.ipynb');
    same(trim((string)($c['output']['stdout'] ?? '')), '100', 'C: the second notebook sees the first notebook\'s variable');

    // D — back to the first notebook, still the same interpreter
    $d = run_cell($multi, $three, (string)$cellA, 'print(first_notebook_value * 2)', 45, 'a.ipynb');
    same(trim((string)($d['output']['stdout'] ?? '')), '200', 'D: the first notebook still runs after the second used the kernel');

    // E — a third notebook adds no session
    $e = run_cell($multi, $three, (string)$cellC, 'print("THIRD_NOTEBOOK_WORKS")', 45, 'c.ipynb');
    same(trim((string)($e['output']['stdout'] ?? '')), 'THIRD_NOTEBOOK_WORKS', 'E: a third notebook runs on the same kernel');
    $identities = q('SELECT DISTINCT kernel_id FROM workspace_notebooks WHERE project_id=? AND user_id=?', [$three, $multi])->fetchAll(PDO::FETCH_COLUMN);
    same(count($identities), 1, 'E: the three notebooks name exactly one kernel identity');
    same((int)q('SELECT COUNT(*) FROM workspace_kernels WHERE project_id=? AND user_id=?', [$three, $multi])->fetchColumn(), 1,
         'E: the workspace owns exactly one kernel row');
    ok((int)(ws_runner('GET', '/health')['kernels'] ?? 0) >= 1, 'E: the runner is holding a kernel for it');

    // F — a reload finds the same namespace, not a new interpreter
    $reloaded = notebook($multi, $three, 'b.ipynb');
    same((string)($reloaded['kernel']['id'] ?? ''), (string)($docA['kernel']['id'] ?? ''), 'F: a reload reports the same kernel identity');
    $f = run_cell($multi, $three, (string)$cellB, 'print(first_notebook_value)', 45, 'b.ipynb');
    same(trim((string)($f['output']['stdout'] ?? '')), '100', 'F: the namespace survives a reload');

    // G — restart really restarts, for every notebook at once
    $restarted = post($multi, 'workspace/notebook-restart', ['id' => $three, 'document' => 'a.ipynb']);
    same($restarted['status'], 200, 'G: restart is accepted');
    $g = run_cell($multi, $three, (string)$cellA, 'print(first_notebook_value)', 45, 'a.ipynb');
    same($g['output']['status'] ?? null, 'error', 'G: the old variable is gone after the restart');
    ok(str_contains((string)($g['output']['error'] ?? ''), 'NameError'), 'G: the failure is a NameError, not a stale value');
    $gB = run_cell($multi, $three, (string)$cellB, 'print("AFTER_RESTART_B")', 45, 'b.ipynb');
    same(trim((string)($gB['output']['stdout'] ?? '')), 'AFTER_RESTART_B', 'G: the second notebook still runs after the restart');
    $gA = run_cell($multi, $three, (string)$cellA, 'print("AFTER_RESTART_A")', 45, 'a.ipynb');
    same(trim((string)($gA['output']['stdout'] ?? '')), 'AFTER_RESTART_A', 'G: and so does the first');

    // H — sequential cells: the counter advances and each answer lands on its
    // own cell in its own notebook
    $h1 = run_cell($multi, $three, (string)$cellA, 'h = 1', 45, 'a.ipynb');
    $h2 = run_cell($multi, $three, (string)$cellB, 'h = h + 1', 45, 'b.ipynb');
    $h3 = run_cell($multi, $three, (string)$cellA, 'print(h)', 45, 'a.ipynb');
    same(trim((string)($h3['output']['stdout'] ?? '')), '2', 'H: three sequential cells across two notebooks keep one namespace');
    ok((int)($h2['execution_count'] ?? 0) > (int)($h1['execution_count'] ?? 0), 'H: the counter advances between cells');
    $storedA = notebook($multi, $three, 'a.ipynb');
    $storedB = notebook($multi, $three, 'b.ipynb');
    same(trim((string)($storedA['outputs'][$cellA]['stdout'] ?? '')), '2', 'H: the answer is stored on the cell that asked, in its own notebook');
    same(($storedB['outputs'][$cellB]['status'] ?? null), 'ok', 'H: the second notebook keeps its own cell\'s answer, not the first notebook\'s');
    same(trim((string)($storedB['outputs'][$cellB]['stdout'] ?? '')), '', 'H: and that answer is the one its last run produced');
    same($storedA['kernel']['state'] ?? null, 'idle', 'H: the shared kernel reports idle once the cells are done');

    // The interpreter is busy for the whole workspace, so a second notebook
    // cannot interleave a program into it. The refusal names the notebook that
    // owns it, which is what the panel shows the learner.
    $busy = post($multi, 'workspace/notebook-execute', ['id' => $three, 'document' => 'a.ipynb',
        'cell' => $cellA, 'code' => 'import time; time.sleep(3); print("LONG_DONE")']);
    same($busy['status'], 202, 'a long cell is accepted in the first notebook');
    $busyToken = (string)($busy['json']['token'] ?? '');
    $blocked = post($multi, 'workspace/notebook-execute', ['id' => $three, 'document' => 'b.ipynb',
        'cell' => $cellB, 'code' => 'print("SHOULD_NOT_RUN")']);
    same($blocked['status'], 429, 'a cell pressed in another notebook while the kernel is busy is refused');
    same($blocked['json']['code'] ?? null, 'cell_running', 'and the refusal carries the code the panel acts on');
    ok(str_contains((string)($blocked['json']['error'] ?? ''), 'a.ipynb'), 'and names the notebook that holds the interpreter');
    $deadline = microtime(true) + 45;
    while ($busyToken !== '' && microtime(true) < $deadline) {
        $poll = get($multi, 'workspace/notebook-cell', ['id' => $three, 'token' => $busyToken, 'document' => 'a.ipynb']);
        if (($poll['json']['state'] ?? '') === 'done') break;
        usleep(400000);
    }
    same(trim((string)($poll['json']['output']['stdout'] ?? '')), 'LONG_DONE', 'the long cell still finishes with its own answer');
    $afterBusy = notebook($multi, $three, 'b.ipynb');
    ok(!isset($afterBusy['outputs'][$cellB]['stdout']) || trim((string)$afterBusy['outputs'][$cellB]['stdout']) !== 'SHOULD_NOT_RUN',
       'the refused cell left no output behind in the other notebook');

    post($multi, 'workspace/notebook-shutdown', ['id' => $three]);

    echo "\n-- tearing a project down releases its kernel\n";
    $kernelLive = (string)q('SELECT kernel_id FROM workspace_notebooks WHERE project_id=?', [$pid])->fetchColumn();
    $pdo = db(); $pdo->beginTransaction();
    $erased = nb_purge_row($alice, $pid);
    $pdo->commit();
    // A project holds one document per .ipynb it has opened, so the purge
    // yields every kernel it owned, not just the first.
    ok(is_array($erased) && in_array($kernelLive, $erased, true), 'the notebook rows yield the kernels they owned');
    same((int)q('SELECT COUNT(*) FROM workspace_notebooks WHERE project_id=?', [$pid])->fetchColumn(), 0,
         'the notebook rows are removed with the project');
    nb_kernels_stop($alice, $erased);
    $stopped = false;
    try { ws_runner('GET', '/kernels/'.$kernelLive.'?owner='.$alice); }
    catch (WsRunnerMissing $e) { $stopped = true; }
    ok($stopped, 'the kernel named by the deleted row is stopped');

    echo "\n-- a project that holds a notebook still runs\n";
    // The runner stages the project's files for both a kernel and a job, and
    // its allow-list used to name every workspace extension except .ipynb.
    // One saved notebook therefore refused the whole payload, so Python runs
    // and Notebook cells both failed with an invalid-request answer even
    // though the code was fine.
    //
    // The project this suite already owns is reused instead of a fourth one:
    // the account is on the free plan, whose ceiling is three, and the point is
    // the payload's shape, not how many projects exist.
    $withNb = $pid;
    // The revival above still holds this project's earlier kernel, and bob's
    // kernel is live too: the runner fits two, so the slot has to be free
    // before this case asks for its own.
    post($alice, 'workspace/notebook-shutdown', ['id' => $pid]);
    $nbFiles = ws_manifest([
        'main.py' => ['kind' => 'file', 'data' => base64_encode("x = 500\n")],
        'notebook.ipynb' => ['kind' => 'file', 'data' => base64_encode(json_encode([
            'cells' => [['cell_type' => 'code', 'id' => 'dddddddd-4444-4444-8444-444444444444',
                'metadata' => [], 'execution_count' => null, 'outputs' => [], 'source' => ['value = 21']]],
            'metadata' => [], 'nbformat' => 4, 'nbformat_minor' => 5,
        ], JSON_UNESCAPED_UNICODE))],
    ]);
    q('UPDATE project_workspaces SET files_json=?, bytes=?, revision=revision+1 WHERE project_id=?',
      [$nbFiles['json'], $nbFiles['bytes'], $withNb]);
    $nbFile = get($alice, 'workspace/notebook', ['id' => $withNb, 'document' => 'notebook.ipynb'])['json'] ?? [];
    $nbCell = code_cell($nbFile);
    ok($nbCell !== null, 'the .ipynb beside the code opens as its own notebook');
    // The cell's own source assigns the variable; the next request reads it, so
    // the assertion also proves the namespace survived between the two calls.
    run_cell($alice, $withNb, (string)$nbCell, 'value = 21');
    same(run_cell($alice, $withNb, (string)$nbCell, 'value * 2')['output']['result'] ?? null, '42',
         'a kernel starts in a project that contains a notebook');
    same(run_cell($alice, $withNb, (string)$nbCell, "open('notebook.ipynb').read(1)")['output']['result'] ?? null,
         "'{'", 'the notebook file is staged in the sandbox, not dropped');
    same(post($alice, 'workspace/notebook-shutdown', ['id' => $withNb])['status'], 200,
         'the notebook used for this check shuts down');

    echo "\n-- the suite leaves nothing behind\n";
    // The second notebook was left running on purpose: it is what proved the two
    // namespaces are separate. Closing it here is the difference between a run
    // that can be repeated and one that fills the runner's capacity.
    $closed = post($bob, 'workspace/notebook-shutdown', ['id' => $second]);
    same($closed['status'], 200, 'the second notebook shuts down');
    $left = (int)(ws_runner('GET', '/health')['kernels'] ?? 0);
    same($left, $baseline, 'no kernel outlives the suite');
}
echo "\n";
printf("notebook: %d passed, %d failed, %d skipped\n", $pass, $fail, $skip);
exit($fail === 0 ? 0 : 1);
