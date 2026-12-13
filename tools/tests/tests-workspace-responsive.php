<?php
declare(strict_types=1);

/* Responsive contract for the Workspace IDE shell.
 *
 * The brief asks for the workspace to be usable at 1920/1440/1366/1024/900/768/
 * 430/390/360, and for the layout to change shape rather than merely shrink.
 * A browser is not available here, so this suite resolves the shipped
 * stylesheet's cascade at each of those widths (media queries included) and
 * asserts the layout contract that decides whether the editor keeps its space,
 * whether the dock stays inside the editor column, and whether each panel keeps
 * its own scroller. It also checks that the markup the script drives is present
 * in the page the server renders.
 *
 *   APP_ROOT=/var/www/noventix php tools/tests/tests-workspace-responsive.php
 */

define('ROOT', getenv('APP_ROOT') ?: '/var/www/noventix');

$pass = 0; $fail = 0;
function ok(bool $condition, string $label): void {
    global $pass, $fail;
    if ($condition) { $pass++; echo "  ok  $label\n"; }
    else { $fail++; echo "  FAIL $label\n"; }
}

// The stylesheets only use @media and @keyframes, so a two-level scanner is
// enough: rules keep the media conditions around them and are resolved in source
// order, which is exactly how the browser decides between two matching rules of
// equal specificity.
// Split a selector list on the commas that separate selectors — not on the
// ones inside :is(...), :not(...) or an attribute value.
function css_split_selectors(string $prelude): array {
    $parts = [];
    $depth = 0;
    $current = '';
    $len = strlen($prelude);
    for ($i = 0; $i < $len; $i++) {
        $char = $prelude[$i];
        if ($char === '(' || $char === '[') $depth++;
        elseif ($char === ')' || $char === ']') $depth = max(0, $depth - 1);
        if ($char === ',' && $depth === 0) { $parts[] = $current; $current = ''; continue; }
        $current .= $char;
    }
    $parts[] = $current;
    return $parts;
}

function css_scan(string $css, array $at = []): array {
    $css = (string)preg_replace('~/\*.*?\*/~s', '', $css);
    $rules = [];
    $i = 0;
    $len = strlen($css);
    while ($i < $len) {
        $open = strpos($css, '{', $i);
        $semi = strpos($css, ';', $i);
        if ($open === false) break;
        if ($semi !== false && $semi < $open) { $i = $semi + 1; continue; }
        $prelude = trim(substr($css, $i, $open - $i));
        // Find this block's closing brace, counting nesting.
        $depth = 0;
        $bodyStart = $open + 1;
        $j = $open;
        for (; $j < $len; $j++) {
            if ($css[$j] === '{') $depth++;
            elseif ($css[$j] === '}') {
                $depth--;
                if ($depth === 0) break;
            }
        }
        $body = substr($css, $bodyStart, $j - $bodyStart);
        if (str_starts_with($prelude, '@media')) {
            $rules = array_merge($rules, css_scan($body, array_merge($at, [trim(substr($prelude, 6))])));
        } elseif ($prelude !== '' && $prelude[0] !== '@') {
            $selectors = [];
            foreach (css_split_selectors($prelude) as $selector) {
                $selectors[] = (string)preg_replace('~\s+~', ' ', trim($selector));
            }
            $decls = [];
            foreach (explode(';', $body) as $pair) {
                if (!str_contains($pair, ':')) continue;
                [$prop, $value] = explode(':', $pair, 2);
                $decls[strtolower(trim($prop))] = (string)preg_replace('~\s+~', ' ', trim($value));
            }
            $rules[] = ['selectors' => $selectors, 'decls' => $decls, 'at' => $at];
        }
        $i = $j + 1;
    }
    return $rules;
}

// Only width decides the layout rules this suite reads. Hover, print and motion
// blocks are excluded on purpose: they must never be the only source of a value.
function media_matches(array $at, int $width): bool {
    foreach ($at as $condition) {
        if (!preg_match_all('~\(([a-z-]+)\s*:\s*([^)]+)\)~', $condition, $m, PREG_SET_ORDER)) continue;
        foreach ($m as $pair) {
            $feature = $pair[1];
            $value = trim($pair[2]);
            if ($feature === 'max-width' && $width > (int)$value) return false;
            if ($feature === 'min-width' && $width < (int)$value) return false;
            if ($feature === 'hover' || str_starts_with($feature, 'prefers-')) return false;
        }
    }
    return true;
}

function effective(array $rules, string $selector, string $prop, int $width): ?string {
    $value = null;
    foreach ($rules as $rule) {
        if (!in_array($selector, $rule['selectors'], true)) continue;
        if (!media_matches($rule['at'], $width)) continue;
        if (array_key_exists($prop, $rule['decls'])) $value = $rule['decls'][$prop];
    }
    return $value;
}

// The base sheet targets the same element with a shorter selector, so a value
// may legitimately live there; the later stylesheet still wins.
function effective_any(array $rules, array $selectors, string $prop, int $width): ?string {
    $value = null;
    foreach ($rules as $rule) {
        $hit = false;
        foreach ($selectors as $selector) if (in_array($selector, $rule['selectors'], true)) $hit = true;
        if (!$hit || !media_matches($rule['at'], $width)) continue;
        if (array_key_exists($prop, $rule['decls'])) $value = $rule['decls'][$prop];
    }
    return $value;
}

// A declaration may name one of the panel's own scale tokens; the value that
// matters is the one the token resolves to on the same page, at the same width.
function resolve(array $rules, ?string $value, int $width): ?string {
    if ($value === null) return null;
    if (preg_match('~^var\((--[a-z0-9-]+)\)$~', trim($value), $m)) {
        return effective_any($rules, ['body.is-panel:not(.is-admin)'], $m[1], $width);
    }
    return $value;
}

// A size may be written as a fluid clamp; the value that matters is the one the
// browser computes at this width, so the preferred middle term is evaluated too.
function fluid(string $value, int $width): ?float {
    $value = trim($value);
    if (preg_match('~^(-?[0-9.]+)vw$~', $value, $m)) return (float)$m[1] * $width / 100.0;
    return px($value);
}

function size_of(array $rules, string $selector, int $width): float {
    $raw = (string)resolve($rules, effective($rules, $selector, 'font-size', $width), $width);
    if (preg_match('~^clamp\(([^,]+),\s*([^,]+),\s*([^)]+)\)$~', trim($raw), $m)) {
        $lo = fluid($m[1], $width);
        $pref = fluid($m[2], $width);
        $hi = fluid($m[3], $width);
        if ($lo !== null && $pref !== null && $hi !== null) {
            return max($lo, min($pref, $hi));
        }
        return $lo ?? 0.0;
    }
    return px($raw) ?? 0.0;
}

function px(string $value): ?float {
    if (preg_match('~^(-?[0-9.]+)px$~', trim($value), $m)) return (float)$m[1];
    if (preg_match('~^(-?[0-9.]+)rem$~', trim($value), $m)) return (float)$m[1] * 16;
    return null;
}

$css = (string)file_get_contents(ROOT.'/public/assets/workspace.css');
$rules = css_scan($css);
$html = (string)@file_get_contents(ROOT.'/tools/tests/editor-fixture.html');

$widths = [1920, 1440, 1366, 1280, 1024, 900, 768, 430, 390, 360];
$px = static function (?string $value): ?float {
    if ($value === null) return null;
    if (preg_match('~^(-?[0-9.]+)px$~', trim($value), $m)) return (float)$m[1];
    if (preg_match('~^(-?[0-9.]+)rem$~', trim($value), $m)) return (float)$m[1] * 16;
    return null;
};
$font = static function (array $rules, string $selector, int $width): float {
    $raw = (string)effective($rules, $selector, 'font-size', $width);
    if (preg_match('~^(-?[0-9.]+)rem$~', $raw, $m)) return (float)$m[1] * 16;
    return $px($raw) ?? 0.0;
};

// ── 1. The contract every width shares ──────────────────────────────────────
echo "\nthe workbench is sized by its parent at every width\n";
foreach ($widths as $w) {
    $min = effective($rules, '.ws-ide', 'min-height', $w);
    ok($min === '0', "{$w}px: the workbench has no pixel floor that could push the dock off screen ({$min})");
    $flex = (string)effective($rules, '.ws-ide', 'flex', $w);
    ok(str_contains($flex, '1 1 auto'), "{$w}px: it fills the height the shell leaves ({$flex})");
    $shellMax = effective($rules, '.ws-shell', 'max-width', $w);
    ok($shellMax === 'none', "{$w}px: nothing caps the workbench below the content width ({$shellMax})");
    $pad = effective($rules, '.ws-shell', 'padding-inline', $w);
    ok($pad === '0', "{$w}px: no side gutter is kept beside the content ({$pad})");
}

echo "\nevery panel keeps its own scroller\n";
foreach ($widths as $w) {
    $host = effective($rules, '.ws-editor-host', 'overflow', $w);
    ok($host === 'hidden', "{$w}px: the editor host clips its own content ({$host})");
    $scroll = effective($rules, '.ws-editor-scroll', 'overflow', $w);
    ok($scroll === 'auto', "{$w}px: the code scrolls in its own box, both axes ({$scroll})");
    $lib = effective($rules, '.ws-pane--library', 'overflow', $w);
    ok($lib === 'hidden', "{$w}px: the library pane frames its two bands instead of scrolling ({$lib})");
    $libBody = effective($rules, '.ws-library-body', 'overflow-y', $w);
    ok($libBody === 'auto', "{$w}px: the library body is the one scroller ({$libBody})");
    ok(effective($rules, '.ws-dataset-searchrow', 'position', $w) === 'static',
        "{$w}px: the search row is a fixed band, not a sticky layer over the cards");
    $diff = effective($rules, '.ws-diff-view', 'max-height', $w);
    ok($diff === 'none', "{$w}px: a long diff is not cut to a fixed height ({$diff})");
}

echo "\nthe toolbar never wraps into a second ragged row\n";
foreach ($widths as $w) {
    $wrap = effective($rules, '.ws-toolbar__group', 'flex-wrap', $w);
    ok($wrap === 'nowrap', "{$w}px: the toolbar groups stay on one row ({$wrap})");
}

echo "\ncontrols stay at a readable size and a touchable target\n";
foreach ($widths as $w) {
    $item = $px(effective($rules, '.ws-activity__item', 'min-height', $w)) ?? 0.0;
    ok($item >= 44, "{$w}px: a rail control is at least a 44px touch target ({$item}px)");
    $input = $px(effective($rules, '.ws-dataset-search input', 'min-height', $w)) ?? 0.0;
    ok($input >= 44, "{$w}px: the dataset search field is a touch target ({$input}px)");
    $problem = $font($rules, '.ws-problem__text', $w);
    ok($problem >= 14, "{$w}px: a problem line is at least 14px ({$problem}px)");
    $step = $font($rules, '.ws-step__detail', $w);
    ok($step >= 14, "{$w}px: an evaluation detail is at least 14px ({$step}px)");
    if ($w <= 900) {
        $evalName = $font($rules, '.ws-step__name', $w);
        ok($evalName >= 16, "{$w}px: a criterion's name is a heading, not a caption ({$evalName}px)");
    }
    $description = $font($rules, '.ws-dataset-description', $w);
    ok($description >= 14, "{$w}px: a dataset description is at least 14px ({$description}px)");
}

// ── 2. The layout changes shape at the documented widths ────────────────────
echo "\nthe desktop keeps four columns and the dock inside the editor column\n";
foreach ([1920, 1440, 1366] as $w) {
    $cols = (string)effective($rules, '.ws-ide', 'grid-template-columns', $w);
    ok(str_contains($cols, 'var(--ws-activity-w)'), "{$w}px: the rail has its own column ({$cols})");
    ok(str_contains($cols, 'minmax(var(--ws-editor-min),1fr)'), "{$w}px: the editor takes the rest of the width ({$cols})");
    $dock = (string)effective($rules, '.ws-bottom', 'grid-column', $w);
    ok($dock === '4/5', "{$w}px: the dock sits in the editor column, not under the rail or sidebar ({$dock})");
    // The dock is a layer over the editor: it must not take height from the
    // column, or every control under the code would move when it opens.
    $rows = (string)effective($rules, '.ws-ide', 'grid-template-rows', $w);
    ok($rows === 'minmax(0,1fr)',
        "{$w}px: the editor row owns the whole workbench, so the dock cannot push it ({$rows})");
    $cap = (string)effective($rules, '.ws-ide', '--ws-dock-now', $w);
    ok(str_contains($cap, 'max(180px,min(var(--ws-dock-h),58%))'),
        "{$w}px: the dock layer is capped as a share of the workbench ({$cap})");
    ok(effective($rules, '.ws-bottom', 'align-self', $w) === 'end'
        && str_contains((string)effective($rules, '.ws-bottom', 'height', $w), 'var(--ws-dock-now)'),
        "{$w}px: the dock is pinned to the bottom edge at that capped height");
    $side = effective($rules, '.ws-sidebar', 'position', $w);
    ok($side === null || $side === 'static', "{$w}px: the sidebar is a column, not a drawer ({$side})");
}

echo "\nthe laptop keeps two columns, and the sidebar becomes a drawer\n";
foreach ([1024] as $w) {
    $cols = (string)effective($rules, '.ws-ide', 'grid-template-columns', $w);
    ok($cols === 'var(--ws-activity-w) minmax(0,1fr)', "{$w}px: the workbench is rail + editor ({$cols})");
    $side = effective($rules, '.ws-sidebar', 'position', $w);
    ok($side === 'absolute', "{$w}px: the sidebar overlays the editor instead of shrinking it ({$side})");
    $dock = (string)effective($rules, '.ws-bottom', 'grid-column', $w);
    ok($dock === '2/3', "{$w}px: the dock follows the editor into column 2 ({$dock})");
    $cap = (string)effective($rules, '.ws-ide', '--ws-dock-now', $w);
    ok(str_contains($cap, '58%'), "{$w}px: the dock is still capped as a share of the workbench ({$cap})");
}

echo "\nthe phone turns the dock and the sidebar into full views\n";
foreach ([900, 768, 430, 390, 360] as $w) {
    $cols = (string)effective($rules, '.ws-ide', 'grid-template-columns', $w);
    ok($cols === 'minmax(0,1fr)', "{$w}px: the editor is the only column ({$cols})");
    $side = effective($rules, '.ws-sidebar', 'position', $w);
    ok($side === 'fixed', "{$w}px: the sidebar is a full-screen view, not a squeezed column ({$side})");
    $pos = effective($rules, '.ws-bottom', 'position', $w);
    ok($pos === 'fixed', "{$w}px: the dock is a full view, not a strip inside a panel ({$pos})");
    $inset = effective($rules, '.ws-bottom', 'inset', $w);
    ok($inset === '0', "{$w}px: the dock covers the workbench ({$inset})");
    $height = effective($rules, '.ws-bottom', 'height', $w);
    ok($height === '100%', "{$w}px: and uses the full height ({$height})");
    $dockVar = effective($rules, '.ws-ide', '--ws-dock-h', $w);
    ok($dockVar === '0px', "{$w}px: the sheet does not also claim a grid row ({$dockVar})");
}

// ── 3. The markup the script drives is on the page ──────────────────────────
echo "\nthe panels the redesign adds are rendered by the server\n";
ok($html !== '', 'the editor fixture was rendered');
foreach ([
    'data-ws-problem-counts' => 'the problems summary counts',
    'data-ws-problems-toggle' => 'the show-all control',
    'data-ws-problems' => 'the problem list',
    'data-ws-action="copy-output"' => 'the copy-output control',
    'data-ws-action="clear-output"' => 'the clear-output control',
    'data-hf-more' => 'the more-results control',
    'data-hf-clear' => 'the search clear control',
    'data-ws-bottom-size' => 'the dock size control',
    'data-ws-workbench' => 'the workbench hook',
    'ws-library-title' => 'the dataset library title',
] as $hook => $label) {
    ok(str_contains($html, $hook), "the page carries {$label} ({$hook})");
}
ok(!preg_match('~<details[^>]*class="[^"]*ws-dataset~', $html), 'the dataset library is not folded behind a <details> summary');
// The rail's tooltip may name the library; what must not repeat is a second
// visible heading above the section, which is what the brief reports.
ok(substr_count($html, 'ws-library-title') === 1, 'the library title is printed once, not twice');
ok(substr_count($html, '>کتابخانهٔ دیتاست<') === 1, 'and only one visible heading carries it');
$titleRule = (string)effective($rules, '.ws-library-title', 'text-align', 1440);
ok($titleRule === 'start', "the library title is right-aligned, above the search ({$titleRule})");
$titleSize = px(effective($rules, '.ws-library-title', 'font-size', 1440)) ?? 0.0;
ok($titleSize >= 21.0, "the library title is set a little larger than the panel type ({$titleSize}px)");
$headPad = (string)effective($rules, '.ws-library-head', 'padding', 1440);
ok(str_contains($headPad, 'var(--ws-space-4)'), "and the heading keeps space between itself and the search ({$headPad})");
ok(!str_contains($html, 'ws-library-lead') && !str_contains($html, 'ws-dataset-hints'),
    'no description and no source/format badges sit under the library title');
ok(str_contains((string)effective($rules, '.ws-dataset-search input', 'border', 1440), '1px solid'),
    'the search field draws its own border');
ok(effective($rules, '.ws-dataset-search input', 'text-align', 1440) === 'start',
    'and its placeholder reads from the right edge like the panel');
ok(str_contains((string)effective($rules, '.ws-dataset-search input:focus-visible', 'outline', 1440), '2px'),
    'and adds a ring while it is focused');
ok(effective($rules, '.ws-dataset-clear', 'position', 1440) === 'absolute',
    'the clear control sits inside the field');
ok(effective($rules, '.ws-dataset-clear', 'border', 1440) === '0',
    'as a borderless ×');
ok(str_contains((string)effective($rules, '.ws-dataset-clear', 'color', 1440), 'var(--ws-primary)'),
    'in the brand purple');
ok(str_contains((string)effective($rules, '.ws-runtime__packages', 'grid-template-columns', 1440), 'repeat(5'),
    'the runtime libraries sit five to a row');
ok(effective($rules, '.ws-runtime', 'direction', 1440) === 'ltr',
    'and read left to right');
ok(str_contains((string)effective($rules, '.ws-runtime__package', 'border-radius', 1440), '8px'),
    'each library is a rounded rectangle, not a pill');
ok(str_contains((string)effective($rules, '.ws-timeline-button', 'border-radius', 1440), '10px'),
    'each version is a rounded box');
ok(effective($rules, '.ws-timeline', 'gap', 1440) === '.5rem',
    'with space between the boxes');
ok(effective($rules, '.ws-guide', 'flex', 1440) === '0 0 auto',
    'the challenge guide keeps its own height when the dock opens or closes');
ok(str_contains((string)effective($rules, '.ws-guide', 'max-height', 1440), '32vh'),
    'its ceiling follows the screen, so a short window still leaves the editor room');
ok(effective($rules, '.ws-statusbar__sync', 'text-overflow', 1440) === 'clip',
    'the save badge shows its whole sentence instead of an ellipsis');
ok(effective($rules, '.ws-statusbar__sync', 'flex', 1440) === '0 0 auto',
    'and keeps its width when the file name beside it is long');

// The dock's three sizes are row contracts, and they are desktop-only: on a
// phone the sheet is already the full screen.
ok(str_contains($css, '@media (min-width:901px){') && str_contains($css, '[data-dock-size=maximized]'), 'the dock size states are a desktop contract');
ok(!str_contains($css, 'height:min(84vh'), 'the old fixed-height phone sheet is gone');


// ── 4. The height and scroll contract on a phone ────────────────────────────
// A browser is still not available, so these cases read the shipped rules the
// way a phone would apply them: which box is the scroller, which value bounds
// it, and whether the chrome above it can take the space it needs.
echo "\nthe frame ends where the visible screen ends\n";
{
    ok(preg_match('~body\.is-panel \.panel-body:has\(> \.ws-shell\)\{height:100vh;height:100dvh;height:var\(--ws-visible,100dvh\)~',$css)===1,
        'the panel body is one screen tall, with a fallback for browsers without dvh');
    ok(str_contains($css,'body.is-panel.ws-typing .panel-body:has(> .ws-shell){height:var(--ws-visible,100dvh)}'),
        'an open phone keyboard shortens the frame to the height the keys leave');
    ok(str_contains($css,'body.is-panel.ws-typing .ws-mobilebar{display:none}'),'and the bar steps aside while the reader types');
    // The base rule used to sit after the 900px block, so its display:none beat
    // the block's display:flex and the bar never appeared while the shell still
    // reserved its height. The order is the fix; this pins it.
    $baseAt = strpos($css, '.ws-mobilebar{display:none');
    $mobileAt = strpos($css, '@media(max-width:900px){' . "\n  /* One bar height");
    ok($baseAt !== false && $mobileAt !== false && $baseAt < $mobileAt,
        'the bar is declared before the phone block, so display:flex wins there');
    ok(str_contains($css, '.ws-mobilebar{display:flex}'), 'and the phone block does show it');
    ok(str_contains((string)effective($rules, '.ws-mobilebar', 'min-height', 390), 'var(--ws-bar'),
        'the bar is exactly as tall as the space the shell reserves for it');
    ok(str_contains($css,'overscroll-behavior:none'),'the frame never chains its scroll to the page behind it');
    ok(str_contains((string)@file_get_contents(ROOT.'/public/assets/workspace.js'),'visualViewport'),
        'the script publishes the visible height the keyboard leaves');
    ok(str_contains((string)@file_get_contents(ROOT.'/public/assets/workspace.js'),"classList.toggle('ws-typing'"),
        'and marks the page while a keyboard is open');
}

echo "\nthe explorer is one scroller, and its last file clears the bar\n";
{
    // The file list used to be its own scroller inside a scrolling view: two
    // bars for one list, and a touch gesture that stopped at the inner edge.
    ok(effective($rules,'.ws-side-view','overflow',390)==='auto','the sidebar view is the scroller');
    ok(effective($rules,'.ws-side-view','overscroll-behavior',390)==='contain','a finished gesture does not move the page behind it');
    ok(effective($rules,'.ws-tree','overflow',390)==='visible','the file list grows with its files instead of scrolling itself');
    ok(effective($rules,'.ws-tree','flex',390)==='0 0 auto','and is not squeezed to a fixed share of the column');
    ok(effective($rules,'.ws-tree','min-height',390)==='0','nothing floors it at a height a phone cannot give it');
    ok(effective($rules,'.ws-tree','overflow',1440)==='auto','the desktop column keeps its own tree scroll, with the upload panel beside it');
    ok(effective($rules,'.ws-side-view','overflow',1440)==='auto','and its view still scrolls for the rest of the panel');
    ok(effective($rules,'.ws-sidebar','padding-bottom',390)==='var(--ws-bar)','the explorer reserves the mobile bar under its last row');
    ok(str_contains((string)effective($rules,'.ws-shell','--ws-bar',390),'62px'),'the bar height is one token for the whole shell');
    ok(str_contains((string)effective($rules,'.ws-ide','margin-bottom',390),'var(--ws-bar)'),'the workbench clears the same bar');
    ok(str_contains((string)effective($rules,'.ws-bottom','padding-bottom',390),'var(--ws-bar)'),'and so does the dock');
    ok(effective($rules,'.ws-explorer__tools','position',390)==='sticky','the file tools ride the top of the scrolling list');
    ok(effective($rules,'.ws-explorer__tools','position',1440)===null,'the desktop column keeps its spacing; the sticky row is a phone rule');
}

echo "\nthe editor shrinks instead of hiding its controls\n";
foreach ([900,768,430,390,360] as $w) {
    ok(effective($rules,'.ws-editor-scroll','min-height',$w)==='0',"{$w}px: the code surface has no floor taller than the frame");
    ok(effective($rules,'.ws-editor-scroll','overflow',$w)==='auto',"{$w}px: it keeps its own scroller");
    ok(effective($rules,'.ws-editor-scroll','overscroll-behavior',$w)==='contain',"{$w}px: and stops the gesture at its edge");
    ok(effective($rules,'.ws-pane','overscroll-behavior',$w)==='contain',"{$w}px: a dock pane does the same");
}
ok(!str_contains($css,'min-height:240px'),'the 240px editor floor that pushed the run bar out of frame is gone');
ok(str_contains($css,'.ws-runbar{'),'the run bar is still on the page');
ok(effective($rules,'.ws-status-hint','display',390)==='none','a phone hides a keyboard-shortcut hint it cannot use');
// The run bar wraps on a phone: a sideways scroller hid «ارزیابی چالش» and
// «بازخوانی از سرور» behind a gesture, and the brief asks for both to stay on
// screen.
ok(str_contains((string)effective($rules,'.ws-runbar','grid-template-columns',390),'repeat(2'),
    'a phone lays the run bar out in two columns, so both actions are full size');
ok(effective($rules,'.ws-runbar','overflow-x',390)!=='auto','and no action hides behind a sideways scroll');
// The guide is a sheet on a phone: the closed row costs one line, and the open
// body takes its own screen instead of stacking a second scroller over the
// cells. The column therefore keeps its full height whatever the guide does.
ok(effective($rules,'.ws-guide','overflow',390)==='visible','the closed guide is a row, not a box of its own');
ok(effective($rules,'.ws-guide[open]','position',390)==='fixed','opening it raises a sheet instead of squeezing the cells');
ok(str_contains((string)effective($rules,'.ws-guide[open]','max-height',390),'72dvh'),'the sheet is bounded by the screen, with a vh fallback');
ok(effective($rules,'.ws-guide[open]','overflow',390)==='auto','its body scrolls to the end');
ok(effective($rules,'.ws-guide[open]','position',1440)===null,'the desktop guide stays in its own column');

// While the keyboard is open the run bar and the guide give their height to the
// code; the project row and the rail do too, so a phone still shows lines.
foreach (['.ws-runbar','.ws-guide','.ws-activity','.ws-project'] as $chrome) {
    ok(str_contains($css, 'body.is-panel.ws-typing '.$chrome),
        'a phone keyboard takes the '.$chrome.' out of the code pane');
}

// The two bands above the code are the editor's surface, not stacked grey
// strips, and the tab strip belongs to the same surface as the toolbar.
ok(str_contains((string)effective($rules,'.ws-activity','background',390),'--ws-surface'),
    'the rail is drawn on the editor surface instead of a grey band');
ok(str_contains((string)effective($rules,'.ws-tabstrip','background',390),'--ws-surface'),
    'and so is the tab strip');

echo "\nthe top bar keeps two rows and its controls fit the width\n";
{
    ok(effective($rules,'.ws-project','order',390)==='4','the project takes its own row under the bar');
    ok(effective($rules,'.ws-project','flex',390)==='1 1 100%','and spans it instead of sharing it with the actions');
    ok(str_contains((string)effective($rules,'.ws-project','justify-content',390),'center'),'the project identity is centred');
    ok(str_contains((string)effective($rules,'.ws-statusbar__sync','max-width',390),'vw'),'the save state sits in the one status row, at a bounded width');
    ok(effective($rules,'.ws-project__label','display',390)==='inline','the label sits beside the project name, as the reader asked');
    ok(effective($rules,'.ws-topbar__actions .ws-icon-btn__text','display',390)==='none','the action labels are dropped for their icons');
    ok(effective($rules,'.ws-topbar__actions .ws-icon-btn','width',390)==='42px','so every action can be a touch target');
    ok(effective($rules,'.ws-sidebar .ws-tree-search input','min-height',390)==='44px','the file search is a touch target too');
    ok(effective($rules,'.ws-main .ws-toolbar__lock','overflow',390)==='hidden','the plan note is clamped instead of taking four rows');
}


// ── 5. The editor is a real surface on every screen ─────────────────────────
echo "\nthe code area grows with the file, so every line is reachable\n";
{
    foreach ($widths as $w) {
        $align = effective($rules,'.ws-code-area','align-self',$w);
        ok($align==='flex-start',"{$w}px: the code area is as tall as the file, not as tall as the frame ({$align})");
        $min = effective($rules,'.ws-code-area','min-height',$w);
        ok($min==='100%',"{$w}px: a short file still fills the frame ({$min})");
    }
    $height = effective($rules,'.ws-code-area textarea','height',390);
    ok($height==='100%','the field that receives clicks is as tall as that area');
}

echo "\nthe phone keeps one scroller per region\n";
// The column used to be a scroller *and* hold the code surface and the
// notebook list, each a scroller of its own: a gesture moved the column first
// and only then the file, so reaching the end of a long file took two flicks.
// The column is now bounded and does not scroll; the surface inside it does.
foreach ([900,768,430,390,360] as $w) {
    ok(effective($rules,'.ws-main','overflow-y',$w)!=='auto',
        "{$w}px: the editor column is not a second scroller ({$w}px)");
    $floor = (string)effective($rules,'.ws-editor-host','min-height',$w);
    ok(!str_contains($floor,'clamp(240px'),
        "{$w}px: no floor forces the column to overflow ({$floor})");
    ok(effective($rules,'.ws-editor-scroll','overflow',$w)==='auto',
        "{$w}px: the code surface is the one scroller");
    ok(effective($rules,'.ws-nb-cells','overflow-y',$w)==='auto',
        "{$w}px: and the notebook's cell list scrolls in the same way");
}
ok(effective($rules,'.ws-editor-host','min-height',1440)==='0','the desktop column keeps the whole frame for the editor, with no floor');
ok(effective($rules,'.ws-main','overflow-y',1440)===null,'and does not scroll as a column');

echo "\nreading surfaces keep their own scroller\n";
{
    foreach ([1440,390] as $w) {
        ok(effective($rules,'.ws-editor-scroll','overflow',$w)==='auto',"{$w}px: the code scrolls inside its own box");
        ok(effective($rules,'.ws-nb-cells','overflow-y',$w)==='auto',"{$w}px: the notebook cell list scrolls");
        ok(effective($rules,'.ws-nb-cells','overflow-x',$w)==='auto',"{$w}px: and a wide output is reachable sideways");
    }
    ok(str_contains((string)effective($rules,'.ws-editor-scroll','-webkit-overflow-scrolling',390),'touch'),'a phone keeps its momentum scrolling');
    ok(str_contains($css,'.ws-main[data-ws-mode=notebook] .ws-notebook{min-height:0;flex:1 1 auto}'),
        'the notebook fills the column instead of claiming a floor taller than it');
    ok(str_contains((string)@file_get_contents(ROOT.'/public/assets/workspace.js'),"touchPan"),'a touch pan scrolls the code or a notebook instead of selecting text');
    ok(str_contains((string)@file_get_contents(ROOT.'/public/assets/workspace.js'),'Math.abs(dy) < Math.abs(dx) * 0.85'),'a clearly sideways drag is still left to the browser for selection');
    $js=(string)@file_get_contents(ROOT.'/public/assets/workspace.js');
    ok(str_contains($js,'function keepCaretInView()'),'typing keeps the caret row inside the frame');
    ok(str_contains($js,'keepCaretInView(); });'),'and the input handler calls it');
}

echo "\nthe workbench sits flush against both edges\n";
{
    foreach ([900,390,1440] as $w) {
        $gap = effective($rules,'.ws-shell','gap',$w);
        ok($gap==='0' || $gap===null, "{$w}px: no gap opens between the top bar and the workbench ({$gap})");
    }
    ok(effective($rules,'.ws-shell','padding-block',390)==='0','the shell keeps no vertical padding of its own');
}

// ── 6. the dock and its handle ──────────────────────────────────────────────
// A percentage in a block margin resolves against the container's *width*,
// while a percentage height resolves against its *height*. The handle used a
// margin and the panel a height, so on any workbench shorter than 58% of the
// window's width the handle floated above the panel — 21px at 1440x744, 104px
// at 1024x600. Both read the same denominator now, and the panel stays the
// layer it was: opening it does not resize the editor column.
echo "\nthe dock and its handle agree\n";
{
    foreach ([1440,1280,1024,390] as $w) {
        $offset = effective($rules,'.ws-resizer[data-ws-resize=bottom]','bottom',$w);
        ok($offset==='var(--ws-dock-now)', "{$w}px: the handle is offset by the panel's own height ({$offset})");
        $margin = effective($rules,'.ws-resizer[data-ws-resize=bottom]','margin-block-end',$w);
        ok($margin===null, "{$w}px: and no longer by a block margin, whose percentage is a width ({$margin})");
    }
    ok(!str_contains($css,'>.ws-main::after'),
        'the open dock is a layer again: nothing reserves its height inside the editor column');
    ok(!str_contains($css,'block-size:calc(var(--ws-dock-now) + 9px)'),
        'and no spacer recomputes the column height when the window is resized');
    $js = (string)@file_get_contents(ROOT.'/public/assets/workspace.js');
    ok(str_contains($js, 'const basis = measured > 0 ? measured : window.innerHeight - 56;'),
        'the drag ceiling is measured on the workbench, the element the stylesheet measures');
    ok(str_contains($js, 'return Math.max(180, Math.round(basis * 0.58));'),
        'and it is the same 58% the stylesheet caps the panel at');
    ok(!str_contains($js, 'window.innerHeight * 0.72'),
        'the old viewport ceiling that let the handle run ahead of the panel is gone');
    ok(str_contains($js, 'return Math.min(stored, dockCeiling());'),
        'a drag starts from the height that is actually painted');
}

// ── 7. the version changes panel stays a panel ──────────────────────────────
echo "\nthe version changes list grows, caps, and scrolls in place\n";
{
    foreach ([1440,768,390] as $w) {
        $height = (string)effective($rules,'.ws-version-files','height',$w);
        ok(str_contains($height,'clamp(3,var(--ws-version-rows,3),8)'),
            "{$w}px: three rows by default, one more per row, eight at most ({$height})");
        ok(str_contains($height,'34vh'),
            "{$w}px: the cap is a share of the screen, so a short dock keeps its actions in reach ({$height})");
        ok(effective($rules,'.ws-version-files','overflow',$w)==='auto',
            "{$w}px: past the cap the list scrolls inside itself");
    }
    ok(effective($rules,'.ws-version-files','flex-direction',1440)==='column',
        'the rows stack, so the count drives the height');
    ok(str_contains((string)effective($rules,'.ws-version-preview','max-height',1440),'34vh'),
        'the preview is bounded by the screen as well');
    ok(str_contains((string)effective($rules,'.ws-version-diff','max-height',1440),'40vh'),
        'and so is a long diff');
    ok(effective($rules,'.ws-version-file-name','text-overflow',1440)==='ellipsis',
        'a long path gives way instead of scrolling the list sideways');
}

echo "\nthe status row fits the narrowest phone\n";
{
    ok(effective($rules,'.ws-cursor','display',360)!=='none',
        '360px: the caret readout keeps its place on the row');
    ok(str_contains((string)effective($rules,'.ws-statusbar__sync','max-width',500),'48vw'),
        'the save state is capped as a share of the screen');
    ok(str_contains((string)effective($rules,'.ws-statusbar__sync','max-width',360),'44vw'),
        'and gives up more width on the narrowest phone');
    ok(str_contains((string)effective($rules,'.ws-statusbar__kernel','max-width',360),'26vw'),
        'so does the kernel state, so no readout has to be dropped');
    ok(effective($rules,'.ws-editor-status','flex-wrap',390)==='nowrap',
        'the row stays one line rather than growing a second');
    ok(str_contains($css,'@media (min-width:901px) and (max-height:560px)'),
        'a short desktop window lets the rail scroll instead of hiding its last entry');
}

echo "\n----------------------------------------\n";
echo ($pass + $fail) . " checks, {$pass} passed, {$fail} failed\n";
exit($fail === 0 ? 0 : 1);
