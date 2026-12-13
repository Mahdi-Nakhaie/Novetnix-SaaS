<?php
declare(strict_types=1);

/* The workspace app's asset loader.
 *
 * Two halves. The first reads the manifest that was actually deployed and checks
 * that every file it names is on disk — a build that half-arrived must not be
 * linked into a page. The second builds throwaway roots with deliberately broken
 * manifests and checks that each one is refused rather than rendered, because
 * the loader's whole job in a bad deploy is to fail quietly and leave the page
 * usable.
 *
 *   APP_ROOT=/var/www/noventix php tools/tests/tests-workspace-assets.php
 */

define('ROOT', rtrim(getenv('APP_ROOT') ?: '/var/www/noventix', '/'));
define('LOADER', ROOT.'/src/workspace_assets.php');

$pass = 0; $fail = 0;
function ok(bool $condition, string $label): void {
    global $pass, $fail;
    if ($condition) { $pass++; echo "  ok  $label\n"; }
    else { $fail++; echo "  FAIL $label\n"; }
}

if (!is_file(LOADER)) {
    fwrite(STDERR, "loader not found at ".LOADER."\n");
    exit(1);
}

// --- The deployed build ---------------------------------------------------
// The loader escapes with the application's own h(); the suite defines the same
// signature so it can run without booting the whole app and its database.
if (!function_exists('h')) {
    function h(mixed $value): string { return htmlspecialchars((string)$value, ENT_QUOTES|ENT_SUBSTITUTE, 'UTF-8'); }
}
require LOADER;

$manifest = ws_app_manifest();
ok(is_array($manifest), 'the deployed manifest is readable and is a JSON object');
$entry = is_array($manifest) ? ($manifest[WS_APP_ENTRY_KEY] ?? null) : null;
ok(is_array($entry), 'the manifest describes the configured entry');
ok(is_array($entry) && ($entry['isEntry'] ?? false) === true, 'the entry is marked as an entry');

$files = ws_app_entry_files();
ok($files !== null, 'the entry resolves to files that exist on disk');
ok(ws_app_ready(), 'the loader reports the app as servable');

if (is_array($files)) {
    $styles = array_values(array_filter($files, static fn(array $f): bool => $f['type'] === 'style'));
    $scripts = array_values(array_filter($files, static fn(array $f): bool => $f['type'] === 'script'));
    ok(count($scripts) === 1, 'exactly one script is loaded');
    ok(count($styles) <= 1, 'at most one stylesheet is attached to the entry');
    foreach ($files as $file) {
        $path = ROOT.'/public'.$file['url'];
        ok(is_file($path), 'every file the manifest names exists: '.$file['url']);
        ok(str_starts_with($file['url'], '/assets/ws/'), 'every URL stays inside the app directory: '.$file['url']);
    }
    $tags = ws_app_head_tags();
    ok($tags !== '', 'the head tags are produced');
    ok(!str_contains($tags, '<script src='), 'the script is a module, not a classic script');
    ok(str_contains($tags, '<script type="module" src="/assets/ws/'), 'the script tag carries the built URL');
    ok(str_contains($tags, 'rel="stylesheet"'), 'the stylesheet tag is present');
    if (count($styles) === 1 && count($scripts) === 1) {
        ok(strpos($tags, 'rel="stylesheet"') < strpos($tags, '<script type="module"'),
            'the stylesheet is printed before the script');
    }
    // A content hash in the filename is what makes the immutable cache header
    // correct; a build without one would be cached forever under a fixed name.
    foreach ($files as $file) {
        ok((bool)preg_match('~^/assets/ws/[a-z]+-[A-Za-z0-9_-]{6,}\.(js|css)$~', $file['url']),
            'the filename is content-hashed: '.basename($file['url']));
    }
}

// --- The lazily loaded chunk --------------------------------------------
// The explorer is its own chunk, and a chunk brings its own stylesheet. The
// runtime helper that fetches that stylesheet resolves the name against the
// build's base — with the default base of `/` it would ask for `/ws-….css`, a
// 404 that renders a working tree with none of its own layout. So the base and
// the files it names are checked on the artefact that is actually deployed.
$manifestAll = is_array($manifest) ? $manifest : [];
$entryName = is_array($entry) ? ($entry['file'] ?? null) : null;
$entryScript = is_string($entryName) && is_file(ROOT.'/public/assets/ws/'.$entryName)
    ? (string)file_get_contents(ROOT.'/public/assets/ws/'.$entryName)
    : '';
ok($entryScript !== '', 'the deployed entry script is readable');
ok(str_contains($entryScript, 'return"'.WS_APP_PUBLIC_DIR.'/"'), 'the preload helper resolves against the app directory, not the document root');
foreach ($manifestAll as $name => $info) {
    if (!is_array($info)) continue;
    foreach (($info['css'] ?? []) as $css) {
        if (!is_string($css)) continue;
        ok(is_file(ROOT.'/public/assets/ws/'.$css), 'a stylesheet named by the manifest exists: '.$css.' ('.$name.')');
    }
    $chunk = $info['file'] ?? null;
    if (is_string($chunk)) ok(is_file(ROOT.'/public/assets/ws/'.$chunk), 'a chunk named by the manifest exists: '.$chunk);
}
// A dynamic entry is what the browser fetches after the page has loaded; it has
// to be named in the manifest, or the deploy has no way to know it is needed.
$dynamic = array_filter($manifestAll, static fn($info): bool => is_array($info) && ($info['isDynamicEntry'] ?? false) === true);
ok(count($dynamic) >= 1, 'the build declares at least one lazily loaded entry');

// --- Refusal paths --------------------------------------------------------
// Each case gets its own process: the loader caches the manifest per request,
// which is the behaviour a deploy depends on and therefore the behaviour that
// has to be tested from a cold start.
function probe(string $root, string $snippet): string {
    $code = 'function h($v){return htmlspecialchars((string)$v,ENT_QUOTES,"UTF-8");}'
        .'require '.var_export($root.'/src/workspace_assets.php', true).';'
        .$snippet;
    // Only stdout is compared. A refused manifest is logged to stderr on purpose,
    // so mixing the streams would make every refusal look like a served build.
    $output = shell_exec(escapeshellarg(PHP_BINARY).' -d display_errors=1 -r '.escapeshellarg($code).' 2>/dev/null');
    return trim((string)$output);
}

$tmp = sys_get_temp_dir().'/nv-ws-assets-'.getmypid();
$cleanup = static function (string $dir): void {
    if (!is_dir($dir)) return;
    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($items as $item) {
        $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
    }
    @rmdir($dir);
};
$cleanup($tmp);
@mkdir($tmp.'/src', 0777, true);
@mkdir($tmp.'/public/assets/ws', 0777, true);
copy(LOADER, $tmp.'/src/workspace_assets.php');

$writeBuild = static function (array $manifest, array $files) use ($tmp): void {
    foreach (glob($tmp.'/public/assets/ws/*') ?: [] as $stale) @unlink($stale);
    file_put_contents($tmp.'/public/assets/ws/manifest.json', json_encode($manifest, JSON_THROW_ON_ERROR));
    foreach ($files as $name) file_put_contents($tmp.'/public/assets/ws/'.$name, 'x');
};
$validManifest = [
    'src/main.tsx' => ['file' => 'ws-abc123.js', 'name' => 'main', 'src' => 'src/main.tsx', 'isEntry' => true, 'css' => ['ws-def456.css']],
];

$writeBuild($validManifest, ['ws-abc123.js', 'ws-def456.css']);
ok(probe($tmp, 'echo ws_app_ready()?"1":"0";') === '1', 'a complete build is served');

$writeBuild($validManifest, ['ws-abc123.js']);
ok(probe($tmp, 'echo ws_app_ready()?"1":"0";') === '0', 'a build missing its stylesheet is refused');

$writeBuild($validManifest, ['ws-def456.css']);
ok(probe($tmp, 'echo ws_app_ready()?"1":"0";') === '0', 'a build missing its script is refused');

$writeBuild($validManifest, ['ws-abc123.js', 'ws-def456.css']);
file_put_contents($tmp.'/public/assets/ws/manifest.json', '{not json');
ok(probe($tmp, 'echo ws_app_ready()?"1":"0";') === '0', 'an unparseable manifest is refused');
ok(probe($tmp, 'echo ws_app_head_tags();') === '', 'and produces no tags');

@unlink($tmp.'/public/assets/ws/manifest.json');
ok(probe($tmp, 'echo ws_app_ready()?"1":"0";') === '0', 'a missing manifest is refused');
ok(probe($tmp, 'echo ws_app_head_tags();') === '', 'and produces no tags');

$writeBuild(['src/main.tsx' => ['file' => 'ws-abc123.js', 'css' => []]], ['ws-abc123.js']);
ok(probe($tmp, 'echo ws_app_ready()?"1":"0";') === '0', 'an entry that is not marked as one is refused');

$writeBuild(['some/other.tsx' => ['file' => 'ws-abc123.js', 'isEntry' => true]], ['ws-abc123.js']);
ok(probe($tmp, 'echo ws_app_ready()?"1":"0";') === '0', 'a manifest without the configured entry is refused');

$writeBuild(['src/main.tsx' => ['file' => '../etc/passwd', 'isEntry' => true]], ['ws-abc123.js']);
ok(probe($tmp, 'echo ws_app_ready()?"1":"0";') === '0', 'a filename that climbs out of the directory is refused');

$writeBuild(['src/main.tsx' => ['file' => 'ws-abc123.js', 'isEntry' => true, 'css' => ['/etc/passwd']]], ['ws-abc123.js']);
ok(probe($tmp, 'echo ws_app_ready()?"1":"0";') === '0', 'an absolute stylesheet path is refused');

$writeBuild(['src/main.tsx' => ['file' => 'ws-abc123.js', 'isEntry' => true, 'css' => ['ws-def456.css', 'ws-def456.css']]], ['ws-abc123.js', 'ws-def456.css']);
ok(probe($tmp, 'echo ws_app_ready()?"1":"0";') === '1', 'a repeated stylesheet entry is still servable');

$cleanup($tmp);

echo "\n".($fail === 0 ? 'workspace-assets: '.$pass." passed, 0 failed\n" : 'workspace-assets: '.$pass." passed, ".$fail." failed\n");
exit($fail === 0 ? 0 : 1);
