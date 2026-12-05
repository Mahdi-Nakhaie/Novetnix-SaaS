<?php
declare(strict_types=1);

// Chart rendering, proved against the real runner.
//
// The workspace's promise is not that matplotlib can compute a figure; it is
// that the figure the reader draws comes back as a PNG file the panel can show.
// This suite runs real code through the configured sandbox and reads what it
// returns: one chart of each common kind, several figures in one run, a
// multi-series figure, a seaborn figure, a figure with title and labels, a
// large figure, and a run that mixes text with pictures. It also checks the
// negative cases the panel relies on: a run with no figure produces no chart,
// and every returned picture is a real PNG rather than a path or a name.
//
//   APP_ROOT=... php tools/tests/tests-charts.php
//
// Without PYTHON_RUNNER_URL/PYTHON_RUNNER_TOKEN the suite says why it skipped.

define('ROOT', getenv('APP_ROOT') ?: '/var/www/noventix');
putenv('DB_DSN=sqlite:'.(getenv('CHARTS_DB') ?: '/tmp/nt-charts/db.sqlite'));
@mkdir(dirname(getenv('CHARTS_DB') ?: '/tmp/nt-charts/db.sqlite'), 0770, true);
$chartDb = getenv('CHARTS_DB') ?: '/tmp/nt-charts/db.sqlite';
if (!is_file($chartDb)) {
    $pdo = new PDO('sqlite:'.$chartDb);
    $pdo->exec((string)file_get_contents(ROOT.'/database/schema.sqlite.sql'));
    foreach (glob(ROOT.'/database/migrations/*.sqlite.sql') ?: [] as $migration) {
        try { $pdo->exec((string)file_get_contents($migration)); } catch (Throwable $e) { }
    }
    $pdo = null;
}
require ROOT.'/src/app.php';

$pass = 0; $fail = 0; $skip = 0;
function ok(bool $condition, string $label, string $detail = ''): void {
    global $pass, $fail;
    if ($condition) { $pass++; echo "  ok  $label\n"; }
    else { $fail++; echo "  FAIL $label".($detail !== '' ? ' — '.$detail : '')."\n"; }
}
function same(mixed $got, mixed $want, string $label): void {
    ok($got === $want, $label, 'got '.var_export($got, true).' want '.var_export($want, true));
}
function finish(): never {
    global $pass, $fail, $skip;
    echo "\n$pass passed, $fail failed, $skip skipped\n";
    exit($fail === 0 ? 0 : 1);
}

if (!ws_runner_ready()) {
    $skip++;
    echo "  SKIP the runner is not configured on this host (PYTHON_RUNNER_URL/PYTHON_RUNNER_TOKEN).\n";
    finish();
}

// One job, through the same client the workspace uses. The manifest is the
// project the editor would send: a single entry file and nothing else.
function chart_run(string $code, int $seconds = 45): array {
    $owner = 970000 + random_int(0, 999);
    // The runner names a job by the project and a UUID, exactly as the
    // workspace does; any other request id is refused before the sandbox.
    $uuid = sprintf('%08x-%04x-%04x-%04x-%012x', random_int(0, 0xffffffff), random_int(0, 0xffff), random_int(0, 0xffff), random_int(0, 0xffff), random_int(0, 0xffffffffffff));
    $payload = [
        'owner' => $owner,
        'request_id' => 'p1-'.$uuid,
        'entrypoint' => 'main.py',
        'dataset_paths' => [],
        'files' => ['main.py' => ['kind' => 'file', 'data' => base64_encode($code)]],
        'limits' => ['memory_mb' => 1024, 'cpu_millis' => 2000, 'seconds' => $seconds, 'concurrent_runs' => 2],
    ];
    $job = ws_runner('POST', '/jobs', $payload, 20);
    $id = (string)($job['id'] ?? '');
    if (!preg_match('/^[a-f0-9-]{36}$/D', $id)) throw new RuntimeException('runner did not accept the job');
    $deadline = microtime(true) + $seconds + 30;
    while (microtime(true) < $deadline) {
        $state = ws_runner('GET', '/jobs/'.$id.'?owner='.$owner, null, 20);
        if (in_array($state['state'] ?? '', ['succeeded', 'program_error', 'timeout', 'output_limit', 'memory_limit', 'cpu_limit', 'artifact_limit', 'infrastructure_error'], true)) return $state;
        usleep(250000);
    }
    throw new RuntimeException('the chart run did not finish in time');
}
// A PNG, not a file that merely has the extension: signature, IHDR, and a real
// width and height. The panel decodes the same bytes before showing them.
function png_info(string $base64): ?array {
    $raw = base64_decode($base64, true);
    if ($raw === false || strlen($raw) < 33) return null;
    if (substr($raw, 0, 8) !== "\x89PNG\r\n\x1a\n") return null;
    if (substr($raw, 12, 4) !== 'IHDR') return null;
    $width = unpack('N', substr($raw, 16, 4))[1];
    $height = unpack('N', substr($raw, 20, 4))[1];
    return ['width' => $width, 'height' => $height, 'bytes' => strlen($raw)];
}
function charts(array $files): array {
    $out = [];
    foreach ($files as $name => $file) {
        if (($file['kind'] ?? '') === 'file' && str_starts_with((string)$name, 'outputs/charts/')) $out[$name] = $file;
    }
    ksort($out);
    return $out;
}

echo "one run, every common chart kind\n";
$code = <<<'PY'
import matplotlib
matplotlib.use('Agg')
import matplotlib.pyplot as plt
import numpy as np
import seaborn as sns

x = np.arange(10)
fig, ax = plt.subplots()
ax.plot(x, x ** 2, label='line')
ax.set_title('Line chart')
ax.set_xlabel('x')
ax.set_ylabel('y')
ax.legend()

fig, ax = plt.subplots()
ax.bar(['a', 'b', 'c'], [3, 5, 2])

fig, ax = plt.subplots()
ax.scatter(x, np.sin(x))

fig, ax = plt.subplots()
ax.hist(np.random.default_rng(1).normal(size=500), bins=20)

fig, ax = plt.subplots()
ax.pie([30, 20, 50], labels=['a', 'b', 'c'])

fig, ax = plt.subplots()
ax.plot(x, x, label='first')
ax.plot(x, x * 2, label='second')
ax.plot(x, x * 3, label='third')
ax.legend()

# The sandbox has no network, so the frame is built here instead of fetched:
# the chart under test is seaborn's rendering, not a download.
import pandas as pd
tips = pd.DataFrame({'day': ['Thur', 'Fri', 'Sat', 'Sun'], 'total_bill': [10.5, 20.0, 15.5, 25.0]})
fig, ax = plt.subplots()
sns.barplot(data=tips, x='day', y='total_bill', ax=ax)

fig, ax = plt.subplots(figsize=(12, 8), dpi=120)
ax.plot(x, x)

print('figures drawn')
PY;
$state = chart_run($code, 60);
same($state['state'] ?? null, 'succeeded', 'the chart run succeeds: '.substr((string)($state['stderr'] ?? ''), 0, 120));
same(trim((string)($state['stdout'] ?? '')), 'figures drawn', 'the text output is kept beside the charts');
$files = charts($state['files'] ?? []);
ok(count($files) >= 8, 'every open figure is saved as a chart file', count($files).' files');
$names = array_keys($files);
$numbered = array_values(array_filter($names, static fn(string $name): bool => preg_match('~^outputs/charts/figure-\d+\.png$~', $name) === 1));
same(count($numbered), count($names), 'each saved figure has its own numbered PNG');
$unique = array_unique($names);
same(count($unique), count($names), 'no chart is returned twice');
$sizes = [];
foreach ($files as $name => $file) {
    $info = png_info((string)($file['data'] ?? ''));
    ok($info !== null, $name.' is a real PNG');
    if ($info !== null) $sizes[$name] = $info;
}
ok((bool)array_filter($sizes, static fn(array $info): bool => $info['width'] >= 1000 && $info['height'] >= 700),
    'the large figure keeps its large pixel size');
ok((bool)array_filter($sizes, static fn(array $info): bool => $info['bytes'] > 20000),
    'a full chart is not an empty canvas');
$order = array_map(static fn(string $name): int => (int)preg_replace('~\D~', '', basename($name, '.png')), $names);
$sorted = $order; sort($sorted);
same($order, $sorted, 'the chart order follows the order the figures were drawn');

echo "\nseveral runs stay apart\n";
$second = chart_run("import matplotlib\nmatplotlib.use('Agg')\nimport matplotlib.pyplot as plt\nplt.plot([1,2,3],[3,2,1])\nplt.title('second run')\n", 45);
same($second['state'] ?? null, 'succeeded', 'a second chart run succeeds');
$secondFiles = charts($second['files'] ?? []);
same(count($secondFiles), 1, 'the second run returns its own single chart');
foreach ($secondFiles as $name => $file) ok(png_info((string)$file['data']) !== null, $name.' from the second run is a PNG');

echo "\nno figure, no chart\n";
$plain = chart_run("print('no picture here')\n", 30);
same($plain['state'] ?? null, 'succeeded', 'a run without a figure succeeds');
same(charts($plain['files'] ?? []), [], 'a run that draws nothing returns no chart');
same(trim((string)($plain['stdout'] ?? '')), 'no picture here', 'and still returns its text');

echo "\nan error keeps what was drawn before it\n";
$partial = chart_run("import matplotlib\nmatplotlib.use('Agg')\nimport matplotlib.pyplot as plt\nplt.plot([1,2],[2,1])\nraise RuntimeError('stopped after the figure')\n", 45);
same($partial['state'] ?? null, 'program_error', 'the failing run is reported as a program error');
same(count(charts($partial['files'] ?? [])), 1, 'the figure drawn before the error is still returned');
ok(str_contains((string)($partial['stderr'] ?? ''), 'stopped after the figure'), 'the error text reaches the reader');

finish();
