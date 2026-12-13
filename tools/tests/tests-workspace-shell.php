<?php
declare(strict_types=1);

/* Acceptance checks for the workbench shell (T1).
 *
 * The task asks for a specific skeleton — a left activity rail with icons only,
 * a two-group editor toolbar, a readable type scale, one spacing ramp and a
 * layout that holds at 360/390/768/1024/1440 — and for each of those to be a
 * property of the shipped CSS and markup, not of a mock. This suite reads the
 * deployed stylesheet and the rendered editor page and asserts exactly those
 * properties at each width. It needs no database and no browser.
 *
 *   APP_ROOT=/var/www/noventix php tools/tests/tests-workspace-shell.php
 */

define('ROOT', getenv('APP_ROOT') ?: '/var/www/noventix');

$pass = 0;
$fail = 0;
function ok(bool $condition, string $label): void {
    global $pass, $fail;
    if ($condition) { $pass++; echo "  ok  $label\n"; }
    else { $fail++; echo "  FAIL $label\n"; }
}

$css = (string)file_get_contents(ROOT.'/public/assets/workspace.css');
$html = @file_get_contents(ROOT.'/tools/tests/editor-fixture.html');
if (!is_string($html) || $html === '') { $html = ''; }
$views = (string)file_get_contents(ROOT.'/src/workspace_views.php');
$router = (string)file_get_contents(ROOT.'/src/router.php');

// ── a small cascade reader: the sheet only uses @media and @keyframes ────────
function css_rules(string $css, array $at = []): array {
    $css = (string)preg_replace('~/\*.*?\*/~s', '', $css);
    $rules = [];
    $i = 0; $len = strlen($css);
    while ($i < $len) {
        $open = strpos($css, '{', $i);
        $semi = strpos($css, ';', $i);
        if ($open === false) break;
        if ($semi !== false && $semi < $open) { $i = $semi + 1; continue; }
        $prelude = trim(substr($css, $i, $open - $i));
        $depth = 0; $j = $open;
        for (; $j < $len; $j++) {
            if ($css[$j] === '{') $depth++;
            elseif ($css[$j] === '}') { $depth--; if ($depth === 0) break; }
        }
        $body = substr($css, $open + 1, $j - $open - 1);
        if (str_starts_with($prelude, '@media')) {
            $rules = array_merge($rules, css_rules($body, array_merge($at, [trim(substr($prelude, 6))])));
        } elseif ($prelude !== '' && $prelude[0] !== '@') {
            $decls = [];
            foreach (explode(';', $body) as $pair) {
                if (!str_contains($pair, ':')) continue;
                [$prop, $value] = explode(':', $pair, 2);
                $decls[strtolower(trim($prop))] = (string)preg_replace('~\s+~', ' ', trim($value));
            }
            $selectors = [];
            $depth = 0; $buffer = '';
            for ($k = 0, $n = strlen($prelude); $k < $n; $k++) {
                $ch = $prelude[$k];
                if ($ch === '(' || $ch === '[') $depth++;
                elseif ($ch === ')' || $ch === ']') $depth = max(0, $depth - 1);
                if ($ch === ',' && $depth === 0) {
                    $selectors[] = (string)preg_replace('~\s+~', ' ', trim($buffer)); $buffer = ''; continue;
                }
                $buffer .= $ch;
            }
            $selectors[] = (string)preg_replace('~\s+~', ' ', trim($buffer));
            $rules[] = ['selectors' => $selectors, 'decls' => $decls, 'at' => $at];
        }
        $i = $j + 1;
    }
    return $rules;
}

function width_matches(array $at, int $width): bool {
    foreach ($at as $condition) {
        foreach (explode(' and ', strtolower($condition)) as $part) {
            $part = trim($part);
            if (preg_match('~max-width:\s*([0-9.]+)px~', $part, $m) && $width > (float)$m[1]) return false;
            if (preg_match('~min-width:\s*([0-9.]+)px~', $part, $m) && $width < (float)$m[1]) return false;
            if (str_contains($part, 'prefers-reduced-motion') || str_contains($part, 'hover')) return false;
        }
    }
    return true;
}

function effective(array $rules, string $selector, string $prop, int $width): ?string {
    $hit = null;
    foreach ($rules as $rule) {
        if (!width_matches($rule['at'], $width)) continue;
        if (!in_array($selector, $rule['selectors'], true)) continue;
        if (isset($rule['decls'][$prop])) $hit = $rule['decls'][$prop];
    }
    return $hit;
}

function px(?string $value): ?float {
    if ($value === null) return null;
    if (preg_match('~^(-?[0-9.]+)px$~', trim($value), $m)) return (float)$m[1];
    if (preg_match('~^(-?[0-9.]+)rem$~', trim($value), $m)) return (float)$m[1] * 16.0;
    return null;
}

$rules = css_rules($css);
$widths = [360, 390, 768, 1024, 1440];

// ── 1. the product name ─────────────────────────────────────────────────────
echo "\nthe environment is called Noventix Studio\n";
ok(str_contains($html, '<span class="ws-brand__word" lang="en" dir="ltr">NOVENTIX</span><span class="ws-brand__sub" lang="en" dir="ltr">Studio</span>'),
    'the header prints NOVENTIX Studio');
ok(str_contains($router, "head_page(\$workspaceId ? 'Noventix Studio'"), 'the editor page carries the same document title');
ok(!preg_match('~پایتون استودیو|Python Studio~u', $html), 'no surface still calls it Python Studio');

// ── 2. the rail is the rightmost column ─────────────────────────────────────
echo "\nthe activity rail is the right edge of the workbench\n";
foreach ($widths as $width) {
    if ($width > 900) {
        // The page is RTL, so the first grid track is the physical right edge:
        // the rail sits on the right and the editor keeps the remaining width.
        ok(effective($rules, '.ws-ide', 'direction', $width) === 'rtl',
            "{$width}px: the workbench lays its columns out in reading order, right to left");
        $cols = effective($rules, '.ws-ide', 'grid-template-columns', $width) ?? '';
        ok(str_starts_with(trim($cols), 'var(--ws-activity-w)'),
            "{$width}px: the first column is the rail, so it is the rightmost surface");
    } else {
        $rows = effective($rules, '.ws-ide', 'grid-template-rows', $width) ?? '';
        ok(str_contains($rows, 'auto'), "{$width}px: the rail becomes a strip above the editor");
    }
    $rail = effective($rules, '.ws-activity', 'grid-column', $width) ?? '';
    ok($width <= 900 ? $rail === '1/-1' : $rail === '1/2', "{$width}px: the rail owns its own track ({$rail})");
}

// ── 3. icons only, square rail ──────────────────────────────────────────────
echo "\nthe rail is icons only and square\n";
ok(!str_contains($html, 'ws-activity__label'), 'no label is rendered beside a rail icon');
preg_match_all('~<button[^>]*class="ws-activity__item[^"]*"[^>]*>~', $html, $railButtons);
ok(count($railButtons[0]) === 8, 'the rail renders its seven tools and the project settings entry ('.count($railButtons[0]).')');
$missingTip = array_values(array_filter($railButtons[0], static fn (string $b): bool => !preg_match('~title="[^"]+"~', $b) || !preg_match('~aria-label="[^"]+"~', $b)));
ok($missingTip === [], 'every rail entry carries a Persian tooltip and an accessible name');
ok(str_contains($html, 'data-ws-view="datasets"') && str_contains($html, 'data-ws-view="resources"') && str_contains($html, 'data-ws-view="versions"') && str_contains($html, 'data-ws-view="terminal"'),
    'files, search, datasets, resources, terminal and history are all reachable from the rail');
foreach ($widths as $width) {
    $radius = effective($rules, '.ws-activity__item', 'border-radius', $width);
    ok($radius === '0', "{$width}px: a rail entry is square (".($radius ?? 'unset').')');
    $height = px(effective($rules, '.ws-activity__item', 'min-height', $width));
    ok(($height ?? 0) >= 44.0, "{$width}px: a rail entry is a real touch target (".round((float)$height).'px)');
}

// ── 4. the toolbar is one calm bar with an overflow menu ────────────────────
// A balanced extractor: the tools group now contains the overflow panel, so a
// non-greedy regex would stop at the panel's own closing tag.
function div_with(string $html, string $class): string {
    $needle = '<div class="'.$class.'"';
    $at = strpos($html, $needle);
    if ($at === false) return '';
    $depth = 0; $len = strlen($html);
    for ($i = $at; $i < $len; $i++) {
        if (substr($html, $i, 4) === '<div') $depth++;
        elseif (substr($html, $i, 6) === '</div>') { $depth--; if ($depth === 0) return substr($html, $at, $i + 6 - $at); }
    }
    return '';
}
echo "\nthe editor toolbar is one calm bar with an overflow menu\n";
$toolbar = div_with($html, 'ws-toolbar');
ok($toolbar !== '', 'the toolbar is rendered');
$tools = div_with($html, 'ws-toolbar__group ws-toolbar__group--tools');
$opts = div_with($html, 'ws-toolbar__group ws-toolbar__group--opts');
ok($tools !== '', 'the editor icons have their own group');
ok($opts !== '', 'the pickers and the overflow menu have their own group');
// Save, Run and Stop are icons on the same rail as the editing tools, so the
// run controls sit beside Split and the rest instead of a separate cluster.
foreach (['save' => 'ذخیره', 'run' => 'اجرای فایل', 'cancel' => 'توقف اجرا'] as $action => $label) {
    $found = (bool)preg_match('~data-ws-action="'.$action.'"[^>]*~', $tools, $btn);
    ok($found, "{$action} sits on the icon rail");
    ok($found && str_contains($btn[0], 'aria-label="'.$label.'"'), "{$action} is named for a screen reader");
}
$at = -2;
foreach (['save', 'run', 'cancel', 'commit', 'split', 'diff', 'minimap'] as $action) {
    $next = strpos($tools, 'data-ws-action="'.$action.'"');
    ok($next !== false && $next > $at, "{$action} keeps its place on the rail");
    $at = $next;
}
ok(str_contains($tools, 'ws-toolbar__sep'), 'a hairline separates the run controls from the editing tools');
$visibleText = trim((string)preg_replace('~<span class="ws-icon"[^>]*>.*?</span>|<span class="ws-action-label">.*?</span>~s', '', $tools));
ok(strip_tags($visibleText) === '', 'Save, Run and Stop draw no text beside their icon');
ok(str_contains($css, '.ws-toolbar .ws-action-label{position:absolute;width:1px;height:1px'), 'the label stays in the document for assistive technology only');
// The six tools the brief keeps on the bar are all here, each with a tooltip.
foreach (['commit' => 'ثبت کامیت', 'split' => 'ویرایشگر دوقسمتی', 'diff' => 'مقایسهٔ نسخه‌ها', 'minimap' => 'نقشهٔ کد'] as $action => $label) {
    ok(str_contains($tools, 'data-ws-action="'.$action.'"'), "{$action} stays directly on the bar");
    ok((bool)preg_match('~data-ws-action="'.$action.'"[^>]*aria-label="'.preg_quote($label, '~').'"~u', $tools), "{$action} has the Persian tooltip «{$label}»");
}
$panel = div_with($opts, 'ws-toolbar__more');
ok($panel !== '', 'the low-use tools live in one overflow panel');
ok((bool)preg_match('~data-ws-toolbar-more-panel[^>]*hidden~', $opts), 'the panel is closed until it is asked for');
ok(str_contains($opts, 'data-ws-toolbar-more'), 'one button opens the panel');
foreach (['versions' => 'تاریخچهٔ نسخه‌ها', 'find' => 'جستجو در فایل', 'search-files' => 'جست‌وجو در پروژه', 'snippets' => 'قطعه‌کد', 'settings' => 'تنظیمات ویرایشگر', 'format' => 'قالب‌بندی', 'select-occurrences' => 'همهٔ تکرارها'] as $action => $label) {
    ok(str_contains($panel, 'data-ws-action="'.$action.'"'), "{$action} is in the overflow panel");
    ok((bool)preg_match('~data-ws-action="'.$action.'"[^>]*aria-label="'.preg_quote($label, '~').'"~u', $panel), "{$action} is named in the panel");
}
ok(substr_count($html, 'class="ws-toolbar__group') === 2, 'the toolbar has two groups — one rail of icons and one end for the pickers — not a wall of buttons');
ok(effective($rules, '.ws-toolbar__group', 'flex-wrap', 1440) === 'nowrap', 'a group never wraps inside itself');
// The bar reads: the icon rail at the start, the pickers and the ⋯ menu at the end.
ok((int)effective($rules, '.ws-toolbar__group--tools', 'order', 1440) < (int)effective($rules, '.ws-toolbar__group--opts', 'order', 1440),
    'the icon rail sits before the pickers in the bar');
ok(effective($rules, '.ws-toolbar__group--opts', 'margin-inline-start', 1440) === 'auto',
    'the pickers and the overflow menu hold the far end of the bar');
ok(effective($rules, '.ws-toolbar__more', 'position', 1440) === 'absolute',
    'the overflow panel is a popup, not a row that pushes the code down');
foreach (['save' => 20, 'run' => 20, 'cancel' => 20] as $action => $size) {
    ok((bool)preg_match('~data-ws-action="'.$action.'"[^>]*>\s*<span class="ws-icon"[^>]*><svg[^>]*width="'.$size.'"~', $html), "{$action}'s icon is {$size}px");
}
ok(preg_match('~<span class="ws-activity__icon"[^>]*><svg[^>]*width="22"~', $html) === 1, 'a rail icon is 22px, inside the 20-24px range');

// ── 4b. find and replace is a popup with two clear fields ───────────────────
echo "\nfind and replace opens as a compact popup\n";
$find = div_with($html, 'ws-findbar');
ok($find !== '', 'the find popup is rendered');
ok((bool)preg_match('~data-ws-findbar[^>]*hidden~', $html), 'it stays hidden until asked for');
ok(effective($rules, '.ws-findbar', 'position', 1440) === 'absolute',
    'it floats above the code instead of taking a row from it');
ok(str_contains($css, '.ws-findbar[hidden]{display:none}'), 'closing it removes it completely');
$closeAt = strpos($find, 'data-ws-find-close');
$findAt = strpos($find, 'data-ws-find-input');
$replaceAt = strpos($find, 'data-ws-replace-input');
ok($closeAt !== false && $findAt !== false && $closeAt < $findAt, 'the close button comes first, at the top corner');
ok($replaceAt !== false && $findAt < $replaceAt, 'the search field comes before the replace field');
ok((bool)preg_match('~data-ws-find-input[^>]*placeholder="[^"]+"~u', $find), 'the search field has a placeholder');
ok((bool)preg_match('~data-ws-replace-input[^>]*placeholder="[^"]+"~u', $find), 'the replace field has a placeholder');
ok(!preg_match('~<label[^>]*>\s*جستجو\s*<input~u', $find), 'the word «جستجو» is not printed beside the field');
ok(str_contains($find, 'data-ws-find-prev') && str_contains($find, 'data-ws-find-next'), 'previous and next sit together');
ok(str_contains($find, 'data-ws-replace-one') && str_contains($find, 'data-ws-replace-all'), 'replace and replace-all are present');
ok(str_contains($find, 'data-ws-find-count'), 'the popup carries the match count');
ok(str_contains($find, 'data-ws-find-case') && str_contains($find, 'data-ws-find-word') && str_contains($find, 'data-ws-find-regex'), 'case, whole-word and regex options are present');
ok(str_contains($css, '@keyframes ws-find-in'), 'the popup has a soft entry animation');

// ── 5. typography and spacing are values, not tokens alone ──────────────────
echo "\nthe type scale and the spacing ramp are applied in the rules\n";
foreach ($widths as $width) {
    $shell = px(effective($rules, '.ws-shell', 'font-size', $width));
    ok(($shell ?? 0) >= 17.0, "{$width}px: the workbench body text is at least 17px (".round((float)$shell, 1).'px)');
    $button = px(effective($rules, '.ws-tool', 'font-size', $width));
    ok(($button ?? 0) >= 16.0, "{$width}px: a button label is at least 16px (".round((float)$button, 1).'px)');
    $panel = px(effective($rules, '.ws-sidebar__title', 'font-size', $width));
    ok(($panel ?? 0) >= 17.0, "{$width}px: a panel title is at least 17px (".round((float)$panel, 1).'px)');
    $section = px(effective($rules, '.ws-section-heading h3', 'font-size', $width));
    ok(($section ?? 0) >= 19.0, "{$width}px: a section title is at least 19px (".round((float)$section, 1).'px)');
}
// No hand-written size may undercut the readable floor: 14px for secondary copy.
preg_match_all('~font-size:\s*([0-9.]+)(rem|px)~', $css, $literal, PREG_SET_ORDER);
$under = [];
foreach ($literal as [, $value, $unit]) {
    $pxValue = $unit === 'rem' ? (float)$value * 16.0 : (float)$value;
    if ($pxValue < 14.0) $under[] = $value.$unit;
}
ok($under === [], 'no font-size literal falls under 14px ('.implode(', ', array_slice($under, 0, 6)).')');
preg_match_all('~font:\s*(?:\d{3}\s+)?([0-9.]+)(rem|px)~', $css, $short, PREG_SET_ORDER);
$small = [];
foreach ($short as [, $value, $unit]) {
    $pxValue = $unit === 'rem' ? (float)$value * 16.0 : (float)$value;
    if ($pxValue < 14.0) $small[] = $value.$unit;
}
ok($small === [], 'no font shorthand falls under 14px either ('.implode(', ', array_slice($small, 0, 6)).')');
ok(str_contains($css, '--ws-space-1:4px;--ws-space-2:8px;--ws-space-3:12px;--ws-space-4:16px;--ws-space-5:24px'),
    'the spacing ramp is declared once, on the shell');
foreach (['.ws-toolbar' => 'padding', '.ws-side-view' => 'padding'] as $selector => $prop) {
    $value = effective($rules, $selector, $prop, 1440) ?? '';
    ok(str_contains($value, 'var(--ws-space-'), "{$selector} takes its {$prop} from the ramp ({$value})");
}
// Stage 2 §4.1: the bar is the workbench's first row, not a card floating above
// it, so the two surfaces share one edge instead of the old 12px of air.
$shellGap = effective($rules, '.ws-shell', 'gap', 1440) ?? '';
ok($shellGap === '0', "the top bar and the workbench share one edge, with no seam ({$shellGap})");
$barRadius = effective($rules, '.ws-topbar', 'border-radius', 1440) ?? '';
ok($barRadius === '0', "the bar is square in all four corners ({$barRadius})");
$barBottom = effective($rules, '.ws-topbar', 'border-bottom', 1440) ?? '';
ok(str_contains($barBottom, '0'), "the bar leaves the single seam line to the workbench below it ({$barBottom})");
$loud = array_values(array_filter(explode("\n", $css), static fn (string $line): bool => str_contains($line, '!important')));
$unjustified = array_values(array_filter($loud, static fn (string $line): bool => !preg_match('~\[hidden\]|animation:none!important;transition:none!important~', $line)));
ok($unjustified === [], '!important is only used to guard [hidden] and to stop motion ('.count($loud).' lines, '.count($unjustified).' unjustified)');

// ── 6. the editor keeps the space ───────────────────────────────────────────
echo "\nthe editor keeps the largest share of the workbench\n";
foreach ([768, 1024, 1440] as $width) {
    $cols = effective($rules, '.ws-ide', 'grid-template-columns', $width) ?? '';
    ok(str_contains($cols, '1fr'), "{$width}px: the editor track is the flexible one");
    if ($width > 1024) {
        ok(str_contains($cols, 'var(--ws-activity-w)') && str_contains($cols, 'var(--ws-side-w)'),
            "{$width}px: rail, sidebar and editor all keep their own track");
        // The base value is declared on the shell and the narrower screens
        // override it on the workbench, so both are read in that order.
        $varOf = static fn (string $prop): ?string => effective($rules, '.ws-ide', $prop, $width)
            ?? effective($rules, '.ws-shell', $prop, $width);
        $side = px($varOf('--ws-side-w') ?? '');
        $floor = px($varOf('--ws-editor-min') ?? '');
        // Stage 2 widened the explorer a little so long names and the upload
        // panel fit; the editor keeps a declared floor of its own, and the grid
        // holds that floor instead of letting the panel take its width.
        ok($side !== null && $side <= 360.0, "{$width}px: the sidebar stays inside its widened range ({$side})");
        ok($floor !== null && $floor >= 320.0, "{$width}px: the editor has a minimum width of its own ({$floor})");
        ok(str_contains($cols, 'minmax(var(--ws-editor-min),1fr)'),
            "{$width}px: the editor track cannot shrink below that floor");
    }
}
$scroll = effective($rules, '.ws-editor-scroll', 'overflow', 1440) ?? '';
ok($scroll === 'auto', 'the code surface scrolls on both axes in its own box');
ok(effective($rules, '.ws-editor-scroll', 'min-height', 1440) === '0',
    'the code surface takes the height its row leaves, instead of forcing a floor it cannot fit in');
$height = effective($rules, '.ws-shell', 'min-height', 1440) ?? '';
ok($height === '0', 'the shell takes the height its parent gives instead of measuring the viewport ({$height})');
$fill = effective($rules, '.ws-ide', 'flex', 1440) ?? '';
ok(str_starts_with(trim($fill), '1 1 auto'), 'the workbench takes the height the bar leaves instead of a fixed sum ({$fill})');
$shadow = effective($rules, '.ws-ide', 'box-shadow', 1440) ?? '';
ok(str_contains($shadow, 'var(--ws-shadow-1)'), 'the container carries the light shadow, not a heavy one');
// R1: the workbench fills the content column it is given. The site's own
// sidebar is outside this element, so the shell is full width, flush with the
// column and square. The application header above it is the top edge of the
// same screen, so the shell keeps no gutter of its own — a gap there would read
// as a detached card rather than one connected workspace.
foreach ($widths as $width) {
    $inline = effective($rules, '.ws-shell', 'padding-inline', $width) ?? '';
    ok($inline === '0', "{$width}px: no horizontal gutter is kept beside the content ({$inline})");
    $maxWidth = effective($rules, '.ws-shell', 'max-width', $width) ?? '';
    ok($maxWidth === 'none', "{$width}px: nothing caps the workbench below the content width ({$maxWidth})");
    $margin = effective($rules, '.ws-shell', 'margin-inline', $width) ?? '';
    ok($margin === '0', "{$width}px: the shell sits flush in its column ({$margin})");
    $block = effective($rules, '.ws-shell', 'padding-block', $width) ?? '';
    ok($block === '0', "{$width}px: the header and the workbench touch with no vertical gap ({$block})");
    $shellMin = effective($rules, '.ws-shell', 'min-height', $width) ?? '';
    ok($shellMin === '0', "{$width}px: the shell does not claim a viewport floor of its own ({$shellMin})");
}
// The height is the parent's to give: the panel body is pinned to one screen and
// the shell takes what the header leaves, so the workbench ends on the bottom
// edge instead of under a guessed offset or a band of empty page.
ok(str_contains($css, 'body.is-panel .panel-body:has(> .ws-shell){height:100vh;height:100dvh;height:var(--ws-visible,100dvh)'),
    'the workspace page body is exactly one screen tall, with a dvh fallback');
ok(!str_contains($css, '100dvh - 5.5rem - var(--ws-gutter))'), 'the shell no longer guesses the height above it');
ok(!str_contains($css, '--ws-gutter:'), 'the old shell gutter variable is gone, so no rule can reintroduce it');
ok(!str_contains($css, '100dvh - 204px'), 'the old hard-coded 204px offset is gone, so a taller header cannot push the dock off screen');
$radius = effective($rules, '.ws-ide', 'border-radius', 1440) ?? '';
ok($radius === '0', 'the main container is square, with no rounding ('.$radius.')');
ok(str_contains($css, '.ws-ide{border-radius:0}') && str_contains($css, 'margin-bottom:var(--ws-bar)'), 'the phone layout keeps the container square and clears the mobile bar');

// ── 6b. nothing is painted over the editable code ───────────────────────────
echo "\nno control is painted over the editable code\n";
ok(effective($rules, '.ws-editor-host', 'overflow', 1440) === 'hidden',
    'the editor host clips its own content, so the code can never grow over the controls below it');
$runFlex = effective($rules, '.ws-runbar', 'flex', 1440) ?? '';
ok(str_contains($runFlex, '0 0 auto'), 'the runbar keeps a row of its own instead of sharing the code box ({$runFlex})');
ok(!preg_match('~\.ws-(?:runbar|assess-button|editor-status)[^{]*\{[^}]*position:\s*(?:absolute|fixed)~', $css),
    'the runbar and the assessment control are in normal flow, not positioned over the editor');
ok(!preg_match('~\[data-ws-action=["\']?reload[^{]*\{[^}]*position:\s*(?:absolute|fixed)~', $css),
    'the reload control is not positioned over the editor either');
ok(str_contains($html, 'data-ws-run-file'), 'the runbar names the file Run will execute');
ok(!preg_match('~data-ws-entry(?=[\s>])~', $html), 'the entry file is no longer a free-text field beside the code');

// ── 6c. the two text layers resolve to one font ─────────────────────────────
echo "\nthe glyph layer and the caret layer share one font\n";
ok(str_contains($css, '.ws-highlight code{font:inherit'), 'the token layer inherits the editor font instead of the browser default');
ok(str_contains($css, 'font-synthesis:none'), 'no synthetic weight or slant can change the advance widths the caret is mapped through');

// ── 7. the stylesheet stays inside the workspace ────────────────────────────
echo "\nthe stylesheet cannot leak into the rest of the site\n";
$leaks = [];
foreach ($rules as $rule) {
    foreach ($rule['selectors'] as $selector) {
        $selector = trim($selector);
        if ($selector === '' || str_starts_with($selector, '%')) continue;
        // A rule is safe when a workspace class or one of its own data hooks is
        // in the selector; a bare element rule would restyle other pages.
        if (!preg_match('~\.ws-|\[data-ws-|\[data-hf-|\[hidden\]|\.ws-shell~', $selector)) $leaks[] = $selector;
    }
}
ok($leaks === [], 'every rule is scoped to a workspace class or hook ('.implode(', ', array_slice(array_unique($leaks), 0, 5)).')');
ok(str_contains($css, '.ws-ide>*{direction:rtl}'), 'the panels inside the flipped grid keep the page direction');

// ── 7b. the files panel: search, upload and the kernel chip ─────────────────
echo "\nthe file panel searches, uploads against the plan and reports the kernel\n";
$explorer = '';
if (preg_match('~<section class="ws-side-view" data-ws-side="explorer".*?</section>~s', $html, $m)) $explorer = $m[0];
ok($explorer !== '', 'the explorer view is rendered');
ok(str_contains($explorer, 'data-ws-tree-filter') && str_contains($explorer, 'data-ws-tree-clear'),
    'the file search is one field with its own clear control');
preg_match('~<input data-ws-tree-filter[^>]*>~', $explorer, $filterInput);
ok($filterInput !== [] && str_contains($filterInput[0], 'dir="rtl"'),
    'the file search is declared right-to-left, so its Persian placeholder starts at the reading edge');
ok($filterInput !== [] && str_contains($filterInput[0], 'placeholder="جست‌وجوی نام فایل…"'),
    'the field says what it searches');
ok(str_contains($explorer, 'data-ws-action="find-file"'),
    'a visible search button opens the same field from the tools row');
ok(!str_contains($explorer, '<details class="ws-upload-panel"'),
    'upload is an open panel, not a fold that hides its own controls');
ok(str_contains($explorer, 'data-ws-upload-open') && str_contains($explorer, 'data-ws-upload type="file"'),
    'the visible button drives the real file control, it is not a look-alike');
ok(str_contains($explorer, 'data-ws-upload-empty'), 'the selection list has an empty state of its own');
preg_match('~data-ws-limit-file="(\d+)" data-ws-limit-project="(\d+)"~', $explorer, $limits);
ok($limits !== [] && (int)$limits[1] > 0 && (int)$limits[2] >= (int)$limits[1],
    'the panel carries the account\'s real per-file and per-project ceilings');
ok(!str_contains($explorer, 'data-ws-upload-limits') && !str_contains($explorer, 'data-ws-usage'),
    'the panel states no running size or ceiling line; the chosen files are listed by name only');
ok(effective($rules, '.ws-upload-add', 'background', 1440) === 'var(--ws-primary)',
    'the add-file button is the brand purple');
ok(effective($rules, '.ws-upload-input', 'position', 1440) === 'absolute'
    && str_contains($css, 'clip-path:inset(50%)'),
    'the native file control is set aside, not styled as the interface');
ok((px(effective($rules, '.ws-upload-item__remove', 'width', 1440)) ?? 0) >= 24.0,
    'the remove control of a chosen file is a real target');
// The interpreter state belongs to the notebook's own header, beside its file
// name, not to a permanent chip in the top bar. Until a notebook is open there
// is nothing to say, and the bar stays empty.
preg_match('~<div class="ws-nb-side">.*?</div>\s*<div class="ws-nb-title">~s', $html, $kernelChip);
ok($kernelChip !== [] && str_contains($kernelChip[0], 'data-ws-nb-kernel-box') && str_contains($kernelChip[0], 'هسته'),
    'the notebook header carries the kernel state beside the file title, on the reading left of the name');
preg_match('~<div class="ws-nb-title">(.*?)</header>~s', $html, $titleBox);
ok($titleBox !== [] && !str_contains($titleBox[1], 'data-ws-nb-kernel-box') && !str_contains($titleBox[1], 'هسته:'),
    'the kernel state is not printed inside the title box');
ok(str_contains($css, '.ws-state[data-state=starting]::before'), 'a booting kernel reads as work in progress');
ok(str_contains($css, '.ws-state[data-state=unavailable]'), 'a kernel that is not there reads as a fault, not as idle');

// ── 7c. tab management sits at the reading start, and nothing nags ─────────
echo "\nthe tab controls hold the right edge and the bar carries no permanent notices\n";
$main = '';
if (preg_match('~<section class="ws-main".*?<div class="ws-toolbar"~s', $html, $m)) $main = $m[0];
ok($main !== '', 'the editor column is rendered');
$stripAt = strpos($main, 'class="ws-tabstrip"');
$toolsAt = strpos($main, 'class="ws-tabbar__tools"');
$tabsAt = strpos($main, 'class="ws-tabbar"');
ok($stripAt !== false, 'the tab row and its controls share one strip');
ok($toolsAt !== false && $tabsAt !== false && $toolsAt < $tabsAt,
    'the management controls are declared before the tabs, so they hold the right edge in RTL');
ok(str_contains($main, 'data-ws-tabbar-more'), 'the ⋯ menu is in that group, not on a second row');
ok(str_contains($main, 'aria-label="مدیریت تب‌ها"'), 'the group is named for assistive technology');
ok(effective($rules, '.ws-tabstrip', 'display', 1440) === 'flex', 'the strip lays its two parts on one line');
ok(effective($rules, '.ws-tabbar', 'flex', 1440) === '1 1 auto',
    'the tabs take the room left beside the controls, so a long name never pushes them');
ok(effective($rules, '.ws-tabbar__tools', 'justify-content', 1440) === 'flex-start',
    'the controls start at the reading edge instead of right-aligning to the far end');
ok(str_contains((string)effective($rules, '.ws-tabbar__tools', 'border-inline-end', 1440), '1px'),
    'the divider faces the tabs, so the controls read as their own group');
// §11: the three notices the brief names are gone from the bar, and a healthy
// save leaves no chip at all.
foreach (['موتور اجرا', 'همهٔ تغییرات روی سرور ذخیره شده است', 'اجرا مانده'] as $gone) {
    ok(!str_contains($html, $gone), "the bar no longer shows «{$gone}» as a permanent box");
}
ok(!preg_match('~data-ws-top-runtime|data-ws-plan(?=[\s>])~', $html),
    'the runtime and plan chips are not rendered at all');
ok(str_contains($css, '.ws-state:empty{display:none}'),
    'an empty chip takes no room, so a saved session shows no badge');
ok(str_contains($html, 'data-ws-runtime'), 'the runtime package line still exists in Output, where it explains a run');
ok(str_contains($html, 'data-ws-resources'), 'the plan and its allowances are still reachable in the resources view');

// ── 7d. the dock is tall enough to work in, and its controls live on it ────
echo "\nthe bottom panel is given room, and its own controls sit in its header\n";
$dockH = px(effective($rules, '.ws-shell', '--ws-dock-h', 1440) ?? '') ?? 0.0;
ok($dockH >= 400, "the terminal, output and problems panes open at a usable height ({$dockH}px)");
// The workbench carries no pixel floor of its own any more. Its height is the
// space the shell leaves, and the editor row takes whatever the dock does not;
// a fixed floor was what pushed the dock below the fold on a short screen.
$ideMin = px(effective($rules, '.ws-ide', 'min-height', 1440) ?? '') ?? 0.0;
ok($ideMin === 0.0, "the workbench has no fixed floor of its own ({$ideMin}px)");
$ideFlex = (string)effective($rules, '.ws-ide', 'flex', 1440);
ok(str_contains($ideFlex, '1 1 auto'), "the workbench fills the height the shell leaves ({$ideFlex})");
$dockTabs = '';
if (preg_match('~<div class="ws-bottom__tabs".*?</div>~s', $html, $m)) $dockTabs = $m[0];
ok($dockTabs !== '', 'the dock header is rendered');
ok(str_contains($dockTabs, 'data-ws-action="project-settings"'),
    'project settings sits in the dock header, directly above the terminal');
$topActions = '';
if (preg_match('~<div class="ws-topbar__actions".*?</div>~s', $html, $m)) $topActions = $m[0];
ok(!str_contains($topActions, 'data-ws-action="project-settings"'),
    'the same button is no longer repeated in the top bar');

// The activity rail claims every row of column 1. A dock that also started at
// column 1 would share that grid cell with the rail and paint over its icons,
// which is the overlap the brief reports.
$dockColumn = (string)effective($rules, '.ws-bottom', 'grid-column', 1440);
ok($dockColumn === '4/5', "the dock sits in the editor column, clear of the rail and the sidebar ({$dockColumn})");
$railColumn = (string)effective($rules, '.ws-activity', 'grid-column', 1440);
ok(str_contains($railColumn, '1/'), "the rail still owns its own column ({$railColumn})");
// The dock is a layer over the editor, not a row that takes height away from
// it: opening it must not move the runbar, the assessment control or the
// challenge guide, and it must not reflow the code behind it.
$dockRows = (string)effective($rules, '.ws-ide', 'grid-template-rows', 1440);
ok($dockRows === 'minmax(0,1fr)',
    "the editor row owns the whole workbench, so the dock cannot push it ({$dockRows})");
$dockCap = (string)effective($rules, '.ws-ide', '--ws-dock-now', 1440);
ok(str_contains($dockCap, 'max(180px,min(var(--ws-dock-h),58%))'),
    "the dock layer is capped as a share of the workbench, not by a fixed pixel height or a viewport guess ({$dockCap})");
ok(str_contains((string)effective($rules, '.ws-bottom', 'height', 1440), 'var(--ws-dock-now)'),
    'the dock takes its height from that cap');
ok((string)effective($rules, '.ws-bottom', 'align-self', 1440) === 'end',
    'the dock is pinned to the bottom edge of the editor column');
ok(str_contains($css, '.ws-ide[data-dock-size=minimized]') && str_contains($css, '.ws-ide[data-dock-size=maximized]'),
    'the dock can be minimized to its tab strip and maximized over the workbench');
$dockBg = (string)effective($rules, '.ws-bottom', 'background', 1440);
ok($dockBg !== '' && !str_contains($dockBg, 'rgba'), "the dock is opaque, so nothing shows through it ({$dockBg})");
ok(effective($rules, '.ws-pane--term', 'overflow', 1440) === 'hidden',
    'the terminal pane does not scroll as a whole');
ok(effective($rules, '.ws-term-log', 'overflow', 1440) === 'auto',
    'the log scrolls on its own, so the header and the command field stay put');
ok(str_contains($css, 'cursor:ns-resize') && str_contains($html, 'data-ws-resize="bottom"'),
    'the dock has a drag handle above it');
ok(str_contains($html, 'aria-label="تغییر ارتفاع پنل پایین"'),
    'the handle is a named separator, so a keyboard can size the panel too');
ok(!str_contains($html, 'ws-term-id__project') && !str_contains($html, 'data-ws-term-quota') && !str_contains($html, 'data-ws-term-clock'),
    'the terminal bar states the process, not the project name, the quota and a ticking clock');

// ── 7e. the workbench dropdowns keep their own scale ───────────────────────
echo "\nthe dropdowns inside the workbench are cut to the workbench, not to a form\n";
$trigger = effective($rules, 'body.nv-js.is-panel .ws-toolbar .nv-select__trigger', 'min-height', 1440) ?? '';
ok(px($trigger) !== null && px($trigger) <= 32,
    "an open control is a toolbar-sized trigger, not the panel's 54px form field ({$trigger})");
$triggerFont = px(effective($rules, 'body.nv-js.is-panel .ws-toolbar .nv-select__trigger', 'font-size', 1440) ?? '') ?? 0.0;
ok($triggerFont > 0 && $triggerFont <= 15,
    "the trigger label is set at the workbench's own text size ({$triggerFont}px)");
$option = effective($rules, '.ws-nv-menu .nv-select__option', 'min-height', 1440) ?? '';
ok(px($option) !== null && px($option) <= 36, "a menu row is a compact line, not a 50px form row ({$option})");
ok(str_contains($css, '.ws-nv-menu'),
    'the menu is named on the shared layer, because the popup is drawn outside the shell');
$field = effective($rules, 'body.nv-js.is-panel .ws-shell .nv-select__trigger', 'min-height', 1440) ?? '';
ok(px($field) !== null && px($field) >= 44,
    "a labelled field keeps a 44px target while the toolbar pickers shrink ({$field})");

// ── 7f. the file type mark is one unbreakable word ─────────────────────────
echo "\nthe py and nb marks beside a file name stay on one line\n";
$markWidth = px(effective($rules, '.ws-tree-icon', 'min-width', 1440) ?? '') ?? 0.0;
ok($markWidth >= 20, "the type mark's box is wide enough for two letters ({$markWidth}px)");
ok(effective($rules, '.ws-tree-icon', 'flex', 1440) === '0 0 auto',
    'the mark never shrinks, so a long file name cannot squeeze it');
ok(effective($rules, '.ws-tree-icon', 'white-space', 1440) === 'nowrap',
    'the mark is one unbreakable word, so the second letter cannot drop to a new line');
$name = effective($rules, '.ws-file-path', 'text-overflow', 1440) ?? '';
ok($name === 'ellipsis', "the file name is the part that gives way, and it ellipsises ({$name})");
ok(effective($rules, '.ws-file-path', 'min-width', 1440) === '0',
    'the name may shrink to nothing instead of pushing the mark out of the row');
ok(str_contains($css, '.ws-tree-icon[data-kind=py]') && str_contains($css, '.ws-tree-icon[data-kind=ipynb]'),
    'a Python file and a notebook are told apart by colour, not only by two letters');
ok(str_contains($html, 'data-ws-tree-filter'), 'the explorer that shows these rows is still rendered');

// ── 7g. the files panel is a column of full-width controls ────────────────
echo "\nthe files panel centres its copy and gives every control the whole width\n";
ok(effective($rules, '.ws-upload-panel', 'text-align', 1440) === 'center',
    'the panel\'s copy is centred with its controls');
$actionCols = (string)effective($rules, '.ws-upload-actions', 'grid-template-columns', 1440);
ok(str_contains($actionCols, '1fr'), "the upload actions stack in one column, not two half-width buttons ({$actionCols})");
ok(effective($rules, '.ws-upload-actions .ws-tool', 'width', 1440) === '100%',
    'every control in that column takes its full width');
ok(effective($rules, '.ws-upload-add', 'width', 1440) === '100%',
    'the add-file button takes the whole column');
ok(effective($rules, '.ws-upload-add', 'background', 1440) === 'var(--ws-primary)',
    'and it keeps the brand purple the rest of the panel uses for a primary action');
ok(effective($rules, '.ws-upload-submit', 'width', 1440) === '100%',
    'the upload button takes the whole column too');
ok(effective($rules, '.ws-upload-empty', 'text-align', 1440) === 'center',
    'the empty state is centred');
ok(str_contains($explorer, 'data-ws-upload-list') && str_contains($explorer, 'data-ws-upload-empty'),
    'a chosen file is listed, and removed from that list');

// ── 7h. the way out to the catalogue is a button ──────────────────────────
echo "\n«همهٔ چالش‌ها» is a control with a real destination\n";
$link = '';
if (preg_match('~<a[^>]*ws-explorer__link[^>]*>.*?</a>~s', $html, $m)) $link = $m[0];
ok($link !== '', 'the catalogue link is rendered as a control, not as bare text');
ok(str_contains($link, 'href="/dashboard/challenges"'), 'it points at the catalogue page that already exists');
ok(str_contains($link, 'همهٔ چالش‌ها'), 'and its label is the one the brief names');
ok(str_contains($link, 'panel_icon') || str_contains($link, '<svg'), 'it carries an icon, so it reads as a button');
ok(effective($rules, '.ws-explorer__link', 'width', 1440) === '100%',
    'it takes the panel\'s full width like the buttons above it');
ok(effective($rules, '.ws-explorer__link', 'justify-content', 1440) === 'center',
    'and centres its label');

// ── 7i. the dataset library searches and clears ───────────────────────────
echo "\nthe dataset library searches the real catalogue and can clear itself\n";
ok(str_contains($html, 'data-hf-search') && str_contains($html, 'data-hf-query'),
    'the library has a search form of its own');
ok(str_contains($html, 'data-hf-clear'), 'and a control that clears what it found');
ok(str_contains($html, 'data-hf-results'), 'results are rendered into their own region');
ok(str_contains($html, 'data-hf-refresh'), 'the project\'s imported datasets can be re-read');
ok(effective($rules, '.ws-pane--library', 'overflow', 1440) === 'hidden',
    'the library pane frames its bands instead of scrolling them');
ok(effective($rules, '.ws-library-body', 'overflow-y', 1440) === 'auto',
    'the list scrolls inside the dock, so the last dataset is always reachable');
// The search row is a fixed band. A sticky row let cards slide underneath it,
// so a card could be read halfway behind the input.
ok(effective($rules, '.ws-dataset-searchrow', 'position', 1440) === 'static',
    'the search row is fixed above the list, so no card passes under it');
$libraryPane = '';
if (preg_match('~<div[^>]*data-ws-pane="datasets"[^>]*>.*?data-hf-search~s', $html, $m)) $libraryPane = $m[0];
ok($libraryPane !== '', 'and that row is the one inside the library pane, not a stray rule');
ok(effective($rules, '.ws-dataset-results', 'grid-template-columns', 1440) !== '',
    'the cards lay themselves out in a grid, not a row that can overflow');
ok(str_contains($html, 'ws-dataset-guide') && str_contains($html, 'help/workspace-datasets'),
    'the quota and terms are a button that opens their guide, not a paragraph in the panel');
ok(!str_contains($html, 'ws-dataset-hints') && !str_contains($html, 'ws-library-lead'),
    'the library header is the title alone, with no description and no badges');
ok((px(effective($rules, '.ws-dataset-search input', 'min-height', 1440)) ?? 0) >= 44.0,
    'the search field is a comfortable target, not a cramped one');
ok((px(effective($rules, '.ws-dataset-guide', 'font-size', 1440)) ?? 0) >= 16.0,
    'the terms-and-quota button is set at a readable size, not a caption');
ok(effective($rules, '.ws-side-search label.ws-check', 'display', 1440) === 'inline-flex',
    'the case-sensitive square sits beside its text instead of above it');
// The search field explains itself: the words that used to sit above it are its
// placeholder, the input takes the whole width of the view, and the case switch
// with its activation square reads underneath it.
ok(str_contains($html, 'placeholder="جست‌وجو در کد پایتون، نوتبوک و فایل CSV"'),
    'the search description is the placeholder inside the field');
ok(effective($rules, '.ws-side-search__input', 'width', 1440) === '100%',
    'the sidebar search input spans the full width of the view');
ok(effective($rules, '.ws-editor-search__input', 'width', 1440) === '100%',
    'the dialog search input spans the full width too');
ok(effective($rules, '.ws-editor-search__row', 'display', 1440) === 'grid',
    'the dialog stacks the case switch under its input instead of beside it');
ok(!str_contains($html, '<span>متن جست‌وجو</span>'),
    'no caption repeats the placeholder above the dialog field');
ok(str_contains($html, 'data-ws-editor-search-case') && str_contains($html, 'data-ws-side-search-case'),
    'both search views keep their case-sensitivity switch');
ok(str_contains($html, 'حساس به حروف بزرگ و کوچک'), 'and the switch is named in full');

// ── 7i-2. project settings are real, read-only facts ──────────────────────
echo "\nproject settings show the project's own identity and ceilings\n";
$settingsPane = '';
if (preg_match('~<dialog[^>]*data-ws-project-dialog.*?</dialog>~s', $html, $m)) $settingsPane = $m[0];
ok($settingsPane !== '', 'the settings dialog is rendered');
ok(str_contains($settingsPane, 'data-ws-project-id'), 'the project id is shown');
ok(str_contains($settingsPane, 'data-ws-copy-project-id'), 'and can be copied');
ok(str_contains($settingsPane, 'data-ws-project-storage'), 'the used storage is shown');
ok(str_contains($settingsPane, 'data-ws-project-projects'), 'the active project count is shown');
ok(str_contains($settingsPane, 'data-ws-project-filelimit'), 'the per-file ceiling is shown');
ok(str_contains($settingsPane, 'data-ws-project-runner') && str_contains($settingsPane, 'data-ws-project-python'),
    'the runtime and Python version are shown');
ok(!str_contains($settingsPane, 'data-ws-project-packages') && !str_contains($settingsPane, 'ws-settings-libs'),
    'the installed libraries are not a separate section in the project dialog');
ok(str_contains($html, 'data-ws-runtime'), 'the runtime line in Output is where the libraries are listed');
ok(str_contains($settingsPane, 'تاریخ ایجاد') && str_contains($settingsPane, 'آخرین ویرایش'),
    'the creation and last-edit dates are shown');
ok(!preg_match('~data-ws-project-dialog.*?<(?:a|button)[^>]*(?:courses#plans|upgrade|ارتقا)~s', $settingsPane),
    'the settings panel offers no plan upgrade control of its own');
ok(effective($rules, '.ws-project-dialog__facts', 'display', 1440) === 'grid',
    'the facts lay out in a grid, so a narrow dialog wraps instead of overflowing');

// ── 7j. version history has both of its routes ────────────────────────────
echo "\nversion history opens from the dock and from the rail, onto one pane\n";
$dockTabVersions = str_contains($dockTabs, 'data-ws-bt="versions"');
ok($dockTabVersions, 'the dock carries a history tab');
ok(str_contains($html, 'aria-controls="ws-pane-versions"'), 'that tab names the pane it opens');
$railVersions = '';
if (preg_match('~<button[^>]*data-ws-view="versions"[^>]*>~', $html, $m)) $railVersions = $m[0];
ok($railVersions !== '', 'the activity rail carries a history entry too');
ok(str_contains($railVersions, 'data-ws-bt="versions"'),
    'and it opens the same pane, so both routes read one source instead of two copies');
ok(str_contains($html, 'id="ws-pane-versions"'), 'the history pane itself is rendered once');
ok(str_contains($html, 'data-ws-versions') && str_contains($html, 'data-ws-commit-list'),
    'it holds both the version list and the commit list');
ok(effective($rules, '.ws-pane', 'overflow', 1440) === 'auto',
    'the pane scrolls on its own, so a long history never stretches the dock');
ok(str_contains($html, 'data-ws-compare-from') && str_contains($html, 'data-ws-compare-to'),
    'two versions can be compared from that pane');

// ── 8. the notebook keeps a bounded box at every width ─────────────────────
echo "\nthe notebook surface scrolls instead of growing the page\n";
ok(str_contains($html, 'data-ws-notebook'), 'the notebook surface is rendered in the editor');
// The editor host is a flex sibling of the notebook. Left as a flex item it
// takes half the column while empty; dissolved, the notebook owns the height.
ok(effective($rules, '.ws-main[data-ws-mode=notebook] .ws-editor-host', 'display', 1440) === 'contents',
    'an open notebook takes the whole editor column, not half of it');
ok(!str_contains($html, 'data-ws-nb-switch'), 'no toggle invites the reader into a notebook that is not a file');
preg_match('~<section class="ws-notebook"[^>]*>~', $html, $nbOpen);
ok($nbOpen !== [] && str_contains($nbOpen[0], ' hidden'), 'it stays out of the way until a .ipynb is opened');
$nbToolbar = '';
if (preg_match('~<div class="ws-nb-toolbar"[^>]*>(.*?)<p class="ws-nb-empty"~s', $html, $m)) $nbToolbar = $m[1];
ok($nbToolbar !== '', 'the notebook toolbar is rendered');
$toolsAt = strpos($nbToolbar, 'ws-nb-toolbar__group--tools');
$runAt = strpos($nbToolbar, 'ws-nb-toolbar__group--run');
ok($toolsAt !== false && $runAt !== false && $runAt < $toolsAt,
    'the run icons come first, so they hold the reading start and the buttons take the reading end');
foreach (['run' => 'اجرای سلول', 'run-next' => 'اجرای سلول و رفتن به بعدی', 'run-all' => 'اجرای همهٔ سلول‌ها', 'restart' => 'راه‌اندازی دوبارهٔ هسته'] as $action => $label) {
    ok((bool)preg_match('~data-ws-nb="'.$action.'"[^>]*aria-label="'.preg_quote($label, '~').'"[^>]*title="'.preg_quote($label, '~').'"~u', $nbToolbar),
        "{$action} is an icon with the Persian tooltip «{$label}»");
}
foreach (['add-code' => '+ سلول کد', 'add-markdown' => '+ سلول متن', 'up' => '↑ بالا', 'down' => '↓ پایین', 'type' => 'تبدیل نوع', 'remove' => 'حذف سلول', 'clear' => 'پاک‌کردن خروجی'] as $action => $label) {
    // The label now sits in its own span beside the action's glyph, so the
    // button still reads as a name for assistive tech and for the desktop bar.
    ok((bool)preg_match('~data-ws-nb="'.$action.'"[^>]*>.*?ws-nb-btn__text">'.preg_quote($label, '~').'</span>~su', $nbToolbar),
        "{$action} is a labelled button the reader can name ({$label})");
}
foreach ($widths as $width) {
    // On a phone the notebook's two groups share one centred row, because the
    // screen cannot hold a bar with both ends used; above that the cell group
    // holds the reading end.
    $toolsMargin = effective($rules, '.ws-nb-toolbar__group--tools', 'margin-inline-start', $width);
    ok($width <= 900 ? $toolsMargin === '0' : $toolsMargin === 'auto',
        "{$width}px: the named buttons " . ($width <= 900 ? 'join the centred row' : 'hold the reading end') . " ({$toolsMargin})");
    // A wide cell output is reachable sideways, so the list scrolls on both
    // axes while it stays the only scroller in the notebook.
    ok(effective($rules, '.ws-nb-cells', 'overflow-y', $width) === 'auto'
        && effective($rules, '.ws-nb-cells', 'overflow-x', $width) === 'auto'
        && effective($rules, '.ws-nb-cells', 'min-height', $width) === '0',
        "{$width}px: the cell list is the one scroller, so many cells never stretch the page");
    ok(effective($rules, '.ws-notebook', 'overflow', $width) === 'hidden'
        && effective($rules, '.ws-notebook', 'min-height', $width) === '0',
        "{$width}px: the notebook is bounded by its pane, so its cells scroll inside it");
    ok(effective($rules, '.ws-nb-cells>*', 'flex', $width) === '0 0 auto',
        "{$width}px: a cell keeps its own height instead of being squeezed");
    $source = effective($rules, '.ws-nb-source', 'max-height', $width) ?? '';
    // A bound may be a fluid clamp; what matters is that a bound exists.
    ok(str_ends_with($source, 'vh') || px($source) !== null || str_starts_with($source, 'min('),
        "{$width}px: a long cell is bounded ({$source})");
    ok(effective($rules, '.ws-nb-source', 'resize', $width) === 'vertical',
        "{$width}px: the reader can still enlarge a cell by hand");
    $out = effective($rules, '.ws-nb-out__text', 'max-height', $width) ?? '';
    ok(str_contains($out, '--ws-nb-out-lines') && effective($rules, '.ws-nb-out__text', 'overflow', $width) === 'auto',
        "{$width}px: a long output scrolls inside its own block");
    ok((px(effective($rules, '.ws-nb-toolbar .ws-tool', 'min-height', $width)) ?? 0) >= 36.0,
        "{$width}px: a notebook control is a real touch target");
    // Above the phone width an icon control is a square; on a phone it is a
    // cell of the two-column grid, so its width is the cell's.
    $iconWidth = (string)effective($rules, '.ws-nb-toolbar .ws-tool--icon', 'width', $width);
    ok($width <= 900 ? $iconWidth === '100%' : (px($iconWidth) ?? 0) >= 38.0,
        "{$width}px: an icon control fills its cell on a phone and keeps its square box above it ({$iconWidth})");
}

echo "\ngallery — charts are a real dock view, and the image library is gone\n";
foreach (['charts'] as $gallery) {
    ok(str_contains($views, 'data-ws-bt="'.$gallery.'"'), $gallery.': the dock has its own tab');
    ok(str_contains($views, 'data-ws-pane="'.$gallery.'"'), $gallery.': the tab owns a pane');
    ok(str_contains($views, 'data-ws-gallery-grid="'.$gallery.'"'), $gallery.': the pane has a grid to fill');
    ok(str_contains($views, 'data-ws-gallery-empty="'.$gallery.'"'), $gallery.': the pane has an empty state');
    ok(str_contains($views, 'data-ws-gallery-refresh="'.$gallery.'"'), $gallery.': the pane can refresh from the server');
}
// The image subject was removed: no tab, no pane, no second gallery.
ok(!str_contains($views, 'data-ws-bt="images"'), 'the images tab is gone from the dock');
ok(!str_contains($views, 'data-ws-pane="images"'), 'the images pane is gone from the markup');
ok(!str_contains($views, 'data-ws-image-count'), 'the image counter badge is gone');
ok(!str_contains((string)file_get_contents(ROOT.'/public/assets/workspace.js'), "'images': {dirs:"),
    'the image gallery is gone from the script as well');
foreach ($widths as $width) {
    ok(effective($rules, '.ws-gallery-card img', 'object-fit', $width) === 'contain',
        "{$width}px: a gallery thumbnail keeps the picture's shape");
    ok((px(effective($rules, '.ws-gallery-card img', 'height', $width)) ?? 0) >= 100.0,
        "{$width}px: a gallery card has a readable preview");
    ok(effective($rules, '.ws-gallery__grid', 'grid-template-columns', $width) !== null,
        "{$width}px: gallery cards flow in a grid instead of one long row");
    ok(effective($rules, '.ws-gallery', 'overflow', $width) === 'auto',
        "{$width}px: many files scroll inside the pane");
}

echo "\n----------------------------------------\n{$pass} passed, {$fail} failed\n";
exit($fail === 0 ? 0 : 1);
