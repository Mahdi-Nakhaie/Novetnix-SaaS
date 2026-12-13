<?php
declare(strict_types=1);

require_once __DIR__.'/workspace_assets.php';

/**
 * The controlled mount point for the new workspace frontend.
 *
 * This page exists so the React stack can be proven on a real server — served by
 * PHP, styled by MUI under the page's CSP, laid out right-to-left, and talking to
 * the same API the legacy workspace uses — without moving a single feature. The
 * legacy workspace keeps its own page and its own scripts; nothing here replaces
 * or duplicates one of its surfaces.
 *
 * The page renders one element and the data that element needs. Everything else
 * is React's.
 */

/**
 * The project id when the account owns it, otherwise 0.
 *
 * The HTML route answers a foreign or unknown id with the site's own 404 page
 * instead of the API's JSON refusal: this is a page a reader navigates to, not a
 * request a script parses.
 */
function ws_foundation_owned_project(int $userId, int $projectId): int {
    if ($projectId < 1) return 0;
    $owned = q('SELECT w.project_id FROM project_workspaces w JOIN projects p ON p.id=w.project_id WHERE p.id=? AND p.user_id=? AND w.deleted_at IS NULL', [$projectId, $userId])->fetchColumn();
    return $owned === false ? 0 : (int)$owned;
}

/**
 * The project the shell opens on when its URL names none.
 *
 * The shell is a page a reader can link to, and a link that has to carry an id
 * would be a link only its author can write. So the surface resolves the
 * account's most recently changed active project itself. It is a read of a row
 * the account already owns, filtered by owner in the query — the same check
 * `ws_foundation_owned_project()` makes — and it decides nothing about access:
 * a project the account does not own is still the site's 404.
 */
function ws_foundation_default_project(int $userId): int {
    $row = q('SELECT w.project_id FROM project_workspaces w JOIN projects p ON p.id=w.project_id WHERE p.user_id=? AND w.deleted_at IS NULL ORDER BY w.updated_at DESC, w.project_id DESC LIMIT 1', [$userId])->fetchColumn();
    return $row === false ? 0 : (int)$row;
}

/**
 * The bootstrap the client reads from its mount node.
 *
 * Deliberately small. It carries what the first render needs and what a form post
 * cannot proceed without — the CSRF token is already delivered this way by the
 * legacy workspace — and nothing else: no session id, no secrets, no copy of the
 * project's files. Everything else is fetched through the API, where the server
 * can check ownership again.
 */
function ws_foundation_bootstrap(array $u, int $projectId, string $view = 'foundation'): array {
    $limits = ws_limits($u);
    $editor = editor_bundle($u);
    return [
        // Which surface the client mounts: the infrastructure check, the design
        // sheet, or the workspace shell itself. All three share this one payload
        // shape rather than each inventing its own.
        'view' => in_array($view, ['showcase', 'shell'], true) ? $view : 'foundation',
        'projectId' => $projectId > 0 ? $projectId : null,
        'csrf' => csrf(),
        'nonce' => (string)($GLOBALS['seoNonce'] ?? ''),
        'plan' => entitlement_effective_plan($u),
        'capabilities' => entitlement_workspace_capabilities($u),
        'editor' => [
            'plan' => (string)$editor['plan'],
            'tier' => (string)$editor['tier'],
            'features' => array_values($editor['features']),
            'unavailable' => array_values($editor['unavailable']),
            // The account's stored editor settings travel with the page so the
            // first paint already uses them. They are the same values
            // `workspace/editor-settings` returns, read through the same
            // sanitizer, so the panel never shows a value the server would not
            // have saved.
            'settings' => $editor['settings'],
        ],
        'limits' => [
            'file' => (int)$limits['file'],
            'project' => (int)$limits['project'],
            'projects' => (int)$limits['projects'],
        ],
        'assetBase' => WS_APP_PUBLIC_DIR.'/',
    ];
}

function ws_foundation_page(array $u, int $projectId, string $view = 'foundation'): void {
    $ready = ws_app_ready();
    $bootstrap = ws_foundation_bootstrap($u, $projectId, $view);
    // The attribute is JSON, and JSON inside an attribute is still HTML: every
    // quote and angle bracket is escaped before it reaches the parser, then
    // escaped again by h(). Neither layer is redundant.
    $payload = json_encode($bootstrap, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);

    echo '<main class="panel-content">';
    if (!$ready) {
        // The build is not deployable. Say so plainly, in the page, instead of
        // rendering an empty frame the reader would take for a broken product.
        echo '<div class="empty-state"><h1>نسخهٔ ساخته‌شدهٔ میزکار در دسترس نیست</h1><p>فایل‌های ساخته‌شدهٔ رابط جدید روی این سرور پیدا نشد. میزکار فعلی بدون تغییر در دسترس است.</p>';
        linkto('dashboard/workspace', 'بازگشت به میزکار', 'btn btn-primary');
        echo '</div></main>';
        return;
    }
    echo '<div id="ws-root" data-ws-bootstrap="'.h($payload).'"><p class="wsf-fallback">در حال آماده‌سازی رابط…</p></div>';
    echo '</main>';
}
