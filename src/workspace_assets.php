<?php
declare(strict_types=1);

/**
 * Loads the built workspace app the way the rest of this project loads assets:
 * from a file that describes them, not from a path someone has to keep in sync.
 *
 * The bundle is produced by Vite (src/workspace-app) into public/assets/ws with
 * content-hashed filenames and a manifest.json beside them. Two things follow
 * from that, and both are the reason this loader exists:
 *
 *  - the URL of the current build is the hash in the manifest, so nothing here
 *    takes a hand-bumped `?v=` — nginx serves these files as immutable, and a
 *    new build is a new URL;
 *  - a manifest that is missing, unreadable, or points at a file the build did
 *    not produce is a controlled failure. The caller renders without the app
 *    instead of emitting a <script> that can only answer 404.
 *
 * Nothing in this file touches the legacy workspace assets (workspace.css,
 * workspace.js, notebook.js) or any other page's stylesheet.
 */

const WS_APP_PUBLIC_DIR = '/assets/ws';
const WS_APP_MANIFEST_FILE = 'manifest.json';
/** The key Vite writes for the configured input (vite.config.ts). */
const WS_APP_ENTRY_KEY = 'src/main.tsx';

/**
 * The parsed manifest, or null when it cannot be trusted.
 *
 * Cached for the life of the request only: a deploy replaces the file, and a
 * long-lived PHP-FPM worker must not keep serving yesterday's manifest.
 */
function ws_app_manifest(): ?array {
    static $manifest = null;
    static $resolved = false;
    if ($resolved) return $manifest;
    $resolved = true;
    $path = dirname(__DIR__).'/public'.WS_APP_PUBLIC_DIR.'/'.WS_APP_MANIFEST_FILE;
    if (!is_file($path) || !is_readable($path)) return null;
    $raw = @file_get_contents($path);
    if ($raw === false || $raw === '') return null;
    try {
        $decoded = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
    } catch (JsonException $e) {
        // A broken manifest is a deployment problem, not a visitor's; it is
        // logged once and reported to the caller as "not available".
        // The loader is also loaded on its own by its test, so the logger is
        // used only when the application has loaded it.
        if (function_exists('log_exception')) log_exception($e,'workspace_assets','manifest_parse',['manifest'=>basename($path)],'warning');
        return null;
    }
    if (!is_array($decoded)) return null;
    return $manifest = $decoded;
}

/**
 * Resolves one manifest filename to a public URL, or null when the file is not
 * where the manifest claims. The name is checked before it is joined to a path:
 * build output is still input read from disk, and a manifest is not a licence to
 * read outside the asset directory.
 */
function ws_app_file_url(string $name): ?string {
    if ($name === '' || str_contains($name, '/') || str_contains($name, '\\') || str_contains($name, '..')) return null;
    if (preg_match('~^[A-Za-z0-9][A-Za-z0-9._-]*$~D', $name) !== 1) return null;
    $path = dirname(__DIR__).'/public'.WS_APP_PUBLIC_DIR.'/'.$name;
    if (!is_file($path) || !is_readable($path)) return null;
    return WS_APP_PUBLIC_DIR.'/'.rawurlencode($name);
}

/**
 * The entry's files, stylesheet first, or null when the entry cannot be served
 * whole. A partial answer is refused on purpose: half a bundle renders a page
 * that looks broken in a way nobody can diagnose.
 *
 * @return list<array{type: 'style'|'script', url: string}>|null
 */
function ws_app_entry_files(): ?array {
    $manifest = ws_app_manifest();
    if ($manifest === null) return null;
    $entry = $manifest[WS_APP_ENTRY_KEY] ?? null;
    if (!is_array($entry) || ($entry['isEntry'] ?? false) !== true) return null;
    $file = $entry['file'] ?? null;
    if (!is_string($file)) return null;
    $scriptUrl = ws_app_file_url($file);
    if ($scriptUrl === null) return null;

    $files = [];
    $styles = $entry['css'] ?? [];
    if (!is_array($styles)) return null;
    foreach ($styles as $style) {
        if (!is_string($style)) return null;
        $styleUrl = ws_app_file_url($style);
        if ($styleUrl === null) return null;
        $files[] = ['type' => 'style', 'url' => $styleUrl];
    }
    // The script is last so the stylesheet is already applied when it runs.
    $files[] = ['type' => 'script', 'url' => $scriptUrl];
    return $files;
}

/** True when the built app can be served in full. */
function ws_app_ready(): bool {
    return ws_app_entry_files() !== null;
}

/**
 * The tags for the page head, or '' when the build is not deployable. Returning
 * an empty string rather than throwing is what keeps a missing build from taking
 * the page down with it.
 */
function ws_app_head_tags(): string {
    $files = ws_app_entry_files();
    if ($files === null) return '';
    $html = '';
    foreach ($files as $file) {
        $url = h($file['url']);
        $html .= $file['type'] === 'style'
            ? '<link rel="stylesheet" href="'.$url.'">'
            : '<script type="module" src="'.$url.'"></script>';
    }
    return $html;
}
