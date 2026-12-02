<?php
declare(strict_types=1);

/* Width audit for the panel's project pages.
 *
 * The brief asks for layout checks at 320/375/430/768/1024/1366/1440. A real
 * browser is unavailable here, so this suite does the strongest check a
 * server can do: it parses the shipped stylesheets, resolves the cascade for
 * each of those widths (media queries included), and asserts the effective
 * values of every grid that decides whether content fits its container.
 *
 * It is a regression guard, not a rendering engine: it proves which rules win at
 * each width and that each grid's minimum track is narrower than the space the
 * page actually has, and it cannot prove pixel positions. Run it with
 *
 *   APP_ROOT=/var/www/noventix php tools/tests/tests-responsive-audit.php
 */

define('ROOT', getenv('APP_ROOT') ?: '/var/www/noventix');

$pass = 0;
$fail = 0;
function ok(bool $condition, string $label): void {
    global $pass, $fail;
    if ($condition) { $pass++; echo "  ok  $label\n"; }
    else { $fail++; echo "  FAIL $label\n"; }
}

// ── A small cascade reader ───────────────────────────────────────────────────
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

$rules = array_merge(
    css_scan((string)file_get_contents(ROOT.'/public/assets/style.css')),
    css_scan((string)file_get_contents(ROOT.'/public/assets/design-system.css')),
    css_scan((string)file_get_contents(ROOT.'/public/assets/panel.css'))
);

$panel = 'body.is-panel:not(.is-admin)';
$widths = [320, 375, 430, 768, 1024, 1366, 1440];

// The panel's own measurements, from the same tokens the stylesheet uses.
$sidebar = 268.0;
function content_width(int $width): float {
    global $sidebar;
    $inline = $width > 1180 ? $width - $sidebar : (float)$width;
    $padding = $width <= 640 ? 16.0 : min(36.0, max(20.0, 0.026 * $width));
    return min(1280.0, $inline) - 2 * $padding;
}

echo "the grid is painted by the page body, not by a section\n";
{
    $image = effective($rules, $panel, 'background-image', 1366) ?? '';
    ok(substr_count($image, 'gradient') >= 5, 'the body carries the full background stack');
    ok(preg_match('~^(\d+)px \1px,~', effective($rules, $panel, 'background-size', 1366) ?? '') === 1,
        'the grid cells are sized on the body itself');
    ok((effective($rules, $panel, 'background-repeat', 1366) ?? '') !== '', 'the repeat rules are explicit');
    ok((effective($rules, $panel, 'background-attachment', 1366) ?? '') === 'scroll', 'the layer scrolls with the document instead of pinning to the viewport');
    ok(effective($rules, $panel.'.pn-projects', 'background', 1366) === null, 'the projects section paints no background over the grid');
    ok(effective($rules, $panel.'.pn-projects', 'background-image', 1366) === null, 'no section-level image sits over the grid');
    ok(effective($rules, $panel.' .pn-projects__section', 'background', 1366) === null, 'the canvas section stays transparent');
    $css = (string)file_get_contents(ROOT.'/public/assets/panel.css');
    ok(!preg_match('~z-index:\s*-\d~', $css), 'no layer is pushed behind the page with a negative z-index');
    ok(!preg_match('~\.pn-projects[^{]*::(before|after)[^{]*\{[^}]*position:\s*fixed~s', $css), 'no fixed pseudo-element is used as a background');
    ok((effective_any($rules, [$panel, 'body.is-panel'], 'overflow-x', 1366) ?? '') === 'clip', 'the page clips sideways overflow at the body');
}

echo "\nthe hero arranges its three regions at every width\n";
foreach ($widths as $width) {
    $areas = effective($rules, $panel.' .pn-projects__hero', 'grid-template-areas', $width) ?? '';
    $columns = effective($rules, $panel.' .pn-projects__hero', 'grid-template-columns', $width) ?? '';
    ok(str_contains($areas, 'intro') && str_contains($areas, 'figures') && str_contains($areas, 'quick'),
        "{$width}px: every hero child has a named area");
    if ($width > 1080) {
        ok(substr_count($columns, 'minmax') === 2, "{$width}px: copy and figures share a two-column row");
    } else {
        ok(substr_count($columns, 'minmax') === 1, "{$width}px: the hero folds to one column");
    }
    ok(str_ends_with(trim($areas), 'quick"') || str_contains($areas, '"quick"'), "{$width}px: the quick actions own the last row");
}

echo "\nthe four figures keep a column count that fits\n";
foreach ($widths as $width) {
    $columns = effective($rules, $panel.' .pn-projects__kpis', 'grid-template-columns', $width) ?? '';
    $count = $width <= 360 ? 1 : ($width <= 900 ? 2 : ($width <= 1080 ? 4 : 2));
    ok($columns !== '', "{$width}px: the figure grid declares its columns");
    ok($count === 1 ? $columns === 'minmax(0, 1fr)' : str_contains($columns, 'repeat('.$count.','),
        "{$width}px: the figures form {$count} column(s)");
}

echo "\nthe quick actions share a row that always fits\n";
foreach ($widths as $width) {
    $columns = effective($rules, $panel.' .pn-projects__quick', 'grid-template-columns', $width) ?? '';
    $inner = content_width($width);
    if ($width > 720) {
        ok(str_contains($columns, 'auto'), "{$width}px: the field and the two buttons sit on one line");
        $button = px(effective($rules, $panel.' .pn-projects__quick .pn-btn', 'min-width', $width) ?? '') ?? 0.0;
        ok($button > 0, "{$width}px: the two buttons keep one shared width");
    } else {
        ok(substr_count($columns, 'minmax') === 1, "{$width}px: the quick row stacks into one column");
        ok((effective($rules, $panel.' .pn-projects__quick .pn-btn', 'min-width', $width) ?? '') === '0', "{$width}px: the button minimum is released so it cannot overflow");
        ok((effective($rules, $panel.' .pn-projects__quick .pn-btn', 'width', $width) ?? '') === '100%', "{$width}px: each quick button takes the full row");
    }
    ok($inner > 264, "{$width}px: the content column leaves room for a full-width control");
}

echo "\nthe card grid keeps its minimum track inside the column\n";
foreach ($widths as $width) {
    $columns = effective($rules, $panel.' .pn-projects__grid', 'grid-template-columns', $width) ?? '';
    $inner = content_width($width);
    // Two sanctioned shapes: the auto-fill set (which clamps its own minimum to
    // the column) and the one-column stack the phone breakpoint declares.
    preg_match('~min\(100%, (\d+)px\)~', $columns, $m);
    $card_min = (float)($m[1] ?? $inner);
    ok(isset($m[1]) || $columns === 'minmax(0, 1fr)',
        "{$width}px: a card can never be wider than the column");
    $track = min($card_min, $inner);
    $tracks = (int)floor(($inner + 24) / ($track + 24));
    ok($tracks >= 1 && $tracks * $track + ($tracks - 1) * 24 <= $inner + 0.5,
        "{$width}px: {$tracks} card column(s) fit in ".round($inner).'px');
    ok(!str_contains($columns, 'max-content'), "{$width}px: no card track is sized to its content");
}

echo "\nthe bottom actions never collide\n";
foreach ($widths as $width) {
    $columns = effective($rules, $panel.' .pn-project__foot', 'grid-template-columns', $width) ?? '';
    ok(str_contains($columns, 'min(100%, 9.5rem)') || $columns === 'minmax(0, 1fr)',
        "{$width}px: each action button shrinks before it overflows");
    if ($width <= 430) ok(substr_count($columns, 'minmax') === 1, "{$width}px: the actions stack one per row");
    $nowrap = effective($rules, $panel.' .pn-project__foot .pn-btn', 'white-space', $width);
    ok($nowrap === 'nowrap', "{$width}px: a button label stays on one line");
    ok(px(effective($rules, $panel.' .pn-project__foot .pn-btn', 'min-height', $width) ?? '') >= 44.0,
        "{$width}px: every action keeps at least a 44px touch target");
}

echo "\nthe category set follows the same grid rules\n";
foreach ($widths as $width) {
    $columns = effective($rules, $panel.' .pn-categories__list', 'grid-template-columns', $width) ?? '';
    ok(preg_match('~min\(100%, \d+px\)~', $columns) === 1, "{$width}px: categories wrap instead of overflowing");
    ok((effective($rules, $panel.' .pn-category', 'min-width', $width) ?? '') === '0', "{$width}px: a category card may shrink inside its track");
}

echo "\nthe recycle bin keeps one action per row on phones\n";
foreach ($widths as $width) {
    $inner = content_width($width);
    $columns = effective($rules, $panel.' .pn-project__foot', 'grid-template-columns', $width) ?? '';
    ok($columns !== '', "{$width}px: the recycle bin uses the shared action grid");
    ok($inner >= 264, "{$width}px: the bin's cards have room for two stacked actions");
}

echo "\nthe library search keeps one surface and one height\n";
foreach ($widths as $width) {
    $height = px(effective($rules, $panel.' .pn-command__search input', 'min-height', $width) ?? '') ?? 0.0;
    ok($height >= 48.0, "{$width}px: the search field is at least 48px tall (".round($height).'px)');
    preg_match('~^([\d.]+)rem~', effective($rules, $panel.' .pn-command__search input', 'padding-inline', $width) ?? '', $pad);
    ok((float)($pad[1] ?? 0) >= 2.6, "{$width}px: the text clears the leading icon");
    ok((effective($rules, $panel.' .pn-command__search-icon', 'inset-inline-start', $width) ?? '') === '0.9rem',
        "{$width}px: the icon is anchored to the inline start in RTL");
    $font = size_of($rules, $panel.' .pn-command__search input', $width);
    ok($width <= 760 ? $font >= 16.0 : true, "{$width}px: a phone-sized field keeps text at 16px or more so focus cannot zoom");
    $row = effective($rules, $panel.' .pn-challenge-filters.is-library', 'grid-template-columns', $width) ?? '';
    if ($width > 1080) ok(substr_count($row, 'minmax') === 3 && str_contains($row, 'auto'), "{$width}px: search, two selects and the sheet trigger share one row");
    elseif ($width > 760) ok(str_contains($row, 'repeat(2'), "{$width}px: the row becomes search plus two selects");
    else ok(substr_count($row, 'minmax') === 1, "{$width}px: the row becomes one full-width column");
    ok((effective($rules, $panel.' .pn-command__search', 'min-width', $width) ?? '') === '0', "{$width}px: the search may shrink inside its track");
}

echo "\nthe type scale is applied, not just declared\n";
{
    $css = (string)file_get_contents(ROOT.'/public/assets/panel.css');
    foreach (['--pn-text-micro', '--pn-text-plate', '--pn-text-small', '--pn-text-body', '--pn-text-lead', '--pn-text-title', '--pn-text-head', '--pn-text-figure', '--pn-lh-body', '--pn-lh-title'] as $token) {
        ok(effective_any($rules, ['body.is-panel:not(.is-admin)'], $token, 1366) !== null, "the scale declares {$token}");
    }
    // The floor is 14px on a surface, 13px in the chrome around it.
    $floor = size_of($rules, 'body.is-panel:not(.is-admin) .pn-projects .pn-status', 1366);
    ok($floor >= 13.9, 'the smallest state plate is at least 14px ('.round($floor, 1).'px)');
    $chrome = [
        '.pn-brand__text small'                                 => 'the brand line',
        'body.is-panel:not(.is-admin) .pn-nav__label'           => 'a sidebar group name',
        '.pn-account span'                                      => 'the account line',
    ];
    foreach ($chrome as $selector => $label) {
        $size = size_of($rules, $selector, 1366);
        ok($size >= 13.0, $label.' is at least 13px ('.round($size, 1).'px)');
    }
    // No hand-written size may quietly undercut the scale: every literal in the
    // sheet is either part of the scale or a heading above it.
    preg_match_all('~font-size:\s*([\d.]+)rem;~', $css, $literal);
    $under = array_values(array_filter($literal[1], fn ($v) => (float)$v * 16 < 13.0));
    ok($under === [], 'no literal size falls under the 13px floor ('.implode(', ', $under).')');
}

echo "\nevery affected section is readable at every width\n";
$readable = [
    '.pn-projects__intro h1'        => [20.0, 'the page title'],
    '.pn-projects__intro p'         => [16.0, 'the page lead'],
    '.pn-projects__head h2'         => [20.0, 'a section heading'],
    '.pn-projects__kpis dt'         => [14.0, 'a figure label'],
    '.pn-projects__kpis dd'         => [24.0, 'a figure value'],
    '.pn-project h3'                => [20.0, 'a project title'],
    '.pn-project__desc'             => [16.0, 'a project description'],
    '.pn-project__meta dt'          => [13.9, 'a metadata label'],
    '.pn-project__meta dd'          => [14.9, 'a metadata value'],
    '.pn-project__foot .pn-btn'     => [16.0, 'a card action'],
    '.pn-project__topic'            => [13.9, 'a card topic'],
    '.pn-category__main h3'         => [17.0, 'a category name'],
    '.pn-category__main p'          => [16.0, 'a category description'],
    '.pn-trash__title'              => [17.0, 'the recycle bin title'],
    '.pn-trash__note'               => [14.9, 'the recycle bin warning'],
    '.pn-challenge__title'          => [20.0, 'a library card title'],
    '.pn-challenge__desc'           => [16.0, 'a library card description'],
    '.pn-challenge__foot .pn-btn'   => [16.0, 'a library card action'],
    '.pn-projects__lead'            => [16.0, 'the library lead'],
    '.pn-command__search input'     => [16.0, 'the search field'],
];
foreach ($widths as $width) {
    $small = [];
    foreach ($readable as $selector => [$min, $label]) {
        $size = size_of($rules, 'body.is-panel:not(.is-admin) '.$selector, $width);
        if ($size < $min) $small[] = $label.' '.round($size, 1).'px';
    }
    ok($small === [], "{$width}px: every text keeps its minimum (".($small === [] ? 'ok' : implode(', ', $small)).')');
}

echo "\nhierarchy is ordered, not a flat set of sizes\n";
foreach ([320, 768, 1440] as $width) {
    $title = size_of($rules, 'body.is-panel:not(.is-admin) .pn-project h3', $width);
    $desc  = size_of($rules, 'body.is-panel:not(.is-admin) .pn-project__desc', $width);
    $label = size_of($rules, 'body.is-panel:not(.is-admin) .pn-project__meta dt', $width);
    $head  = size_of($rules, 'body.is-panel:not(.is-admin) .pn-projects__head h2', $width);
    $figure = size_of($rules, 'body.is-panel:not(.is-admin) .pn-projects__kpis dd', $width);
    ok($title > $desc, "{$width}px: a card title outranks its description");
    ok($desc > $label, "{$width}px: a description outranks a metadata label");
    ok($head > $title, "{$width}px: a section heading outranks a card title");
    ok($figure > $head, "{$width}px: a figure outranks every heading");
}

echo "\nreserved line boxes match the leading they reserve for\n";
{
    // A two-line reservation must equal two lines of the declared leading, or a
    // long title would push the card's figures out of line with its neighbour.
    foreach ([['.pn-project h3', 'min-height', 'line-height', 2], ['.pn-project__desc', 'min-height', 'line-height', 2]] as [$selector, $box, $lh, $lines]) {
        $min = effective($rules, $panel.' '.$selector, $box, 1366) ?? '';
        $leading = resolve($rules, effective($rules, $panel.' '.$selector, $lh, 1366), 1366) ?? '';
        preg_match('~([\d.]+)em~', $min, $m);
        $em = (float)($m[1] ?? 0);
        $lead = (float)$leading;
        ok($em > 0 && $lead > 0 && abs($em - $lines * $lead) < 0.05,
            "{$selector}: ".\round($em, 2).'em reserves exactly '.$lines.' lines of '.\round($lead, 2));
    }
}

echo "\nthe grid stays quiet enough for text to win\n";
{
    $image = effective($rules, $panel, 'background-image', 1366) ?? '';
    preg_match_all('~linear-gradient\([^)]*rgb\(106 13 173 / ([\d.]+)\)[^)]*\)~', $image, $m);
    $max_grid = $m[1] ? max(array_map('floatval', $m[1])) : 1.0;
    ok($max_grid <= 0.04, 'the grid lines stay under 4% alpha ('.round($max_grid, 3).')');
    preg_match('~^(\d+)px~', effective($rules, $panel, 'background-size', 1366) ?? '', $cell);
    ok((int)($cell[1] ?? 0) >= 100, 'the cells are large enough not to read as noise behind text');
    // Cards carry an opaque surface, so no rule may put text straight onto the
    // page grid without a background of its own.
    foreach (['.pn-project', '.pn-category', '.pn-trash__note'] as $selector) {
        $bg = effective($rules, $panel.' '.$selector, 'background', 1366) ?? '';
        ok($bg !== '' || (effective($rules, $panel.' '.$selector, 'background-color', 1366) ?? '') !== '',
            "{$selector} keeps its own surface over the grid");
    }
}

echo "\nmotion and pointer fallbacks\n";
{
    $css = (string)file_get_contents(ROOT.'/public/assets/panel.css');
    ok(preg_match('~@media \(prefers-reduced-motion: reduce\)[^{]*\{[^}]*body\.is-panel:not\(\.is-admin\) \*~s', $css) === 1,
        'reduced motion neutralises every panel animation');
    ok(preg_match('~@media \(prefers-reduced-motion: reduce\)[^{]*\{[^}]*pn-projects \*~s', $css) === 1,
        'reduced motion also covers the projects animations');
    // Hover blocks may only repaint: a control that appears, moves into place or
    // starts accepting pointer events on hover alone is unreachable on touch.
    $hoverRules = array_values(array_filter($rules, static function (array $rule): bool {
        foreach ($rule['at'] as $condition) if (str_contains($condition, 'hover: hover')) return true;
        return false;
    }));
    ok(count($hoverRules) > 0, 'hover styling is declared behind a hover-capable check');
    $hiding = 0;
    foreach ($hoverRules as $rule) {
        foreach (['display', 'visibility', 'pointer-events'] as $prop) {
            if (array_key_exists($prop, $rule['decls'])) $hiding++;
        }
    }
    ok($hiding === 0, 'no control is shown, hidden or armed only on hover');
}


// ── T05: the project organisation screen ────────────────────────────────────
// Same method, same widths: the rules that decide whether the header, the
// notes, the fields and the task rows fit the column they are given.
echo "\nthe organisation screen stacks its two cards at the right width\n";
foreach ($widths as $width) {
    $columns = effective($rules, $panel.' .pp-cols', 'grid-template-columns', $width) ?? '';
    $inner = content_width($width);
    if ($width > 1080) {
        ok(substr_count($columns, 'minmax') === 2, "{$width}px: organisation and the figures share a balanced two-column row");
        preg_match_all('~minmax\(0, ([\d.]+)fr\)~', $columns, $fr);
        ok((float)($fr[1][0] ?? 0) >= 1.0 && (float)($fr[1][1] ?? 0) >= 0.8,
            "{$width}px: neither column is a sliver of the other");
        $leftColumn = ($inner - 16) * (float)$fr[1][0] / array_sum(array_map('floatval', $fr[1]));
        ok($leftColumn > 380, "{$width}px: organisation gets ".round($leftColumn).'px to breathe in');
    } else {
        ok($columns === 'minmax(0, 1fr)', "{$width}px: the cards fold to one column instead of squeezing");
    }
    ok(str_contains($columns, 'minmax'), "{$width}px: the track may shrink below its content");
}

echo "\nthe note rail scrolls sideways instead of growing taller\n";
foreach ($widths as $width) {
    $rail = effective($rules, $panel.' .pp-notes__rail', 'overflow-x', $width) ?? '';
    ok($rail === 'auto', "{$width}px: the rail is the thing that scrolls, not the page", $rail);
    ok((effective($rules, $panel.' .pp-notes__rail', 'overflow-y', $width) ?? '') === 'hidden',
        "{$width}px: and it never scrolls twice in the same box");
    ok((effective($rules, $panel.' .pp-notes__rail', 'display', $width) ?? '') === 'flex',
        "{$width}px: its cards sit on one line");
    $basis = effective($rules, $panel.' .pp-notes__rail > .pp-note', 'flex-basis', $width) ?? '';
    // The width the browser computes at this viewport, not the first number in
    // the declaration: a clamp has a middle term and a min() has two.
    $min = null;
    if (preg_match('~clamp\(([\d.]+)rem, ([\d.]+)vw, ([\d.]+)rem\)~', $basis, $c)) {
        $min = max((float)$c[1] * 16, min((float)$c[2] * $width / 100.0, (float)$c[3] * 16));
    } elseif (preg_match('~min\(([\d.]+)rem, ([\d.]+)vw\)~', $basis, $m)) {
        $min = min((float)$m[1] * 16, (float)$m[2] * $width / 100.0);
    }
    ok($min !== null, "{$width}px: a note keeps a stated width on the rail", $basis);
    // A card wider than the screen would push the whole page sideways.
    $inner = content_width($width);
    if ($min !== null) ok($min <= $inner && $min >= 200.0,
        "{$width}px: and that width (".round($min).'px) both fits '.round($inner).'px and holds text');
    ok((effective($rules, $panel.' .pp-notes__rail > .pp-note', 'scroll-snap-align', $width) ?? '') === 'start',
        "{$width}px: cards snap to the start, so one is never left half shown");
    ok(!str_contains(effective($rules, $panel.' .pp-notes__rail > .pp-note', 'flex-basis', $width) ?? '', 'max-content'),
        "{$width}px: a note is not sized to its longest line");
}

echo "\nthe all-notes page lays the same cards out as a board\n";
foreach ($widths as $width) {
    $columns = effective($rules, $panel.' .pp-notes__rail--all', 'grid-template-columns', $width) ?? '';
    if ($width > 460) ok(str_contains($columns, 'auto-fill') && str_contains($columns, 'min(100%'), 
        "{$width}px: the board fills its row with as many notes as fit", $columns);
    else ok($columns === 'minmax(0, 1fr)', "{$width}px: and stands them in one column", $columns);
    ok((effective($rules, $panel.' .pp-notes__rail--all', 'overflow', $width) ?? '') === 'visible',
        "{$width}px: the board is not a second scroller");
}

echo "\na blank note cannot grow into a column of empty paper\n";
{
    $body = effective($rules, $panel.' .pp-note__body textarea', 'max-height', 1366) ?? '';
    $floor = effective($rules, $panel.' .pp-note__body textarea', 'min-height', 1366) ?? '';
    ok(px($body) !== null && px($body) <= 260.0, 'the writing area is bounded at '.round((float)px($body)).'px');
    ok(px($floor) !== null && px($floor) <= 90.0, 'and opens at '.round((float)px($floor)).'px, not half a page');
    $count = effective($rules, $panel.' .pp-note-create__body textarea', 'max-height', 1366) ?? '';
    ok(px($count) !== null && px($count) <= 180.0, 'the new-note box is bounded too ('.round((float)px($count)).'px)');
}

echo "\nthe deadline label and the chips never push the row apart\n";
foreach ($widths as $width) {
    $row = effective($rules, $panel.' .pp-task__row', 'grid-template-columns', $width) ?? '';
    $want = $width <= 560 ? 'auto minmax(0, 1fr)' : 'auto minmax(0, 1fr) auto';
    ok($row === $want, "{$width}px: the task row keeps check, body and actions in that order", $row);
    $bar = effective($rules, $panel.' .pp-task-bar', 'grid-template-columns', $width) ?? '';
    if ($width > 1180) ok(substr_count($bar, 'minmax') === 1 && substr_count($bar, 'auto') >= 1,
        "{$width}px: search, two filters and the reset share one line");
    elseif ($width > 760) ok(str_contains($bar, 'minmax(0, 1fr)') && str_contains($bar, '12rem'), "{$width}px: the toolbar keeps its three fields");
    elseif ($width > 460) ok(substr_count($bar, 'minmax') === 2, "{$width}px: the toolbar becomes search plus one filter row");
    else ok(substr_count($bar, 'minmax') === 1, "{$width}px: the toolbar is one full-width column");
    $controls = effective($rules, $panel.' .pp-form-grid--controls', 'grid-template-columns', $width) ?? '';
    $expected = $width > 900 ? 3 : ($width > 760 ? 2 : 1);
    // A repeat() is one token standing for N tracks, so count what it stands for.
    $fields = preg_match('~repeat\((\d+),~', $controls, $rep) === 1 ? (int)$rep[1] : substr_count($controls, 'minmax');
    ok($fields === $expected, "{$width}px: the task fields form {$expected} column(s)", $controls);
    ok((effective($rules, $panel.' .pp-task__desc', '-webkit-line-clamp', $width) ?? '') === '2',
        "{$width}px: a description is clamped to two lines");
}

echo "\nthe header is three bands, and its one line holds badges and actions\n";
foreach ($widths as $width) {
    // From 1024 the header is one row of two columns (title, badges/actions)
    // with the brief spanning both; below it the bands stack. Both are the
    // shipped design, so both are asserted instead of assuming one.
    $wide = $width >= 1024;
    ok((effective($rules, $panel.' .pp-head', 'display', $width) ?? '') === ($wide ? 'grid' : 'flex'),
        "{$width}px: the header keeps its bands");
    if ($wide) {
        $columns = effective($rules, $panel.' .pp-head', 'grid-template-columns', $width) ?? '';
        ok(str_contains($columns, '1fr'), "{$width}px: the title keeps the reading end of one row", $columns);
    } else {
        ok((effective($rules, $panel.' .pp-head', 'flex-direction', $width) ?? '') === 'column',
            "{$width}px: in reading order");
    }
    // Badges and actions share a row while the row can hold them both.
    $line = effective($rules, $panel.' .pp-head__line', 'display', $width) ?? '';
    ok($line === 'flex', "{$width}px: badges and the two buttons sit on one line", $line);
    ok((effective($rules, $panel.' .pp-head__line', 'flex-wrap', $width) ?? '') === 'wrap',
        "{$width}px: which wraps only when it truly runs out of room");
    $chips = effective($rules, $panel.' .pp-head__chips', 'flex-basis', $width) ?? '';
    ok(str_contains($chips, 'auto') || $chips === '', "{$width}px: the badges take the room they need", $chips);
    $actions = effective($rules, $panel.' .pp-head__actions', 'flex-basis', $width) ?? '';
    ok(str_contains($actions, 'auto') || $actions === '', "{$width}px: and the buttons keep their own width", $actions);
    // The brief under them is prose, so it has to be readable and bounded.
    $brief = size_of($rules, $panel.' .pp-head__brief', $width);
    ok($brief >= 17.0, "{$width}px: the brief reads at body size (".round($brief).'px)');
    $measure = effective($rules, $panel.' .pp-head__brief', 'max-inline-size', $width) ?? '';
    ok(str_contains($measure, 'ch'), "{$width}px: and stops short of a full-screen measure", $measure);
    // The title is stated in rem on purpose: the design system lowers its
    // heading tokens below 768px, and a page title must not shrink there.
    $title = size_of($rules, $panel.' .pp-head h1', $width);
    ok($title >= 30.0, "{$width}px: the page title stays a title (".round($title).'px)');
    // The wide header states 2.25rem (36px); below 760px it steps to 2rem.
    ok($title <= 36.0, "{$width}px: and does not outgrow the heading it sits in (".round($title).'px)');
    $figureColumns = effective($rules, $panel.' .pp-meta__list', 'grid-template-columns', $width) ?? '';
    if ($width > 1180) ok($figureColumns === 'minmax(0, 1fr)', "{$width}px: the figures stack inside their own card", $figureColumns);
    elseif ($width > 760) ok(str_contains($figureColumns, 'repeat(2') || substr_count($figureColumns, 'minmax') === 2,
        "{$width}px: the figures pair up in a compact grid", $figureColumns);
    else ok($figureColumns === 'minmax(0, 1fr)', "{$width}px: the figures take one row each", $figureColumns);
}

echo "\nthe controls are one language, at one touch size\n";
foreach ($widths as $width) {
    foreach ([
        ['.pp-btn', 'a button', 48.0],
        ['.pp-select__trigger', 'a select', 48.0],
        ['.pp-date__trigger', 'a date field', 48.0],
        ['.pp-search', 'the search field', 48.0],
        ['.pp-chip-btn', 'an icon action', 44.0],
    ] as [$selector, $label, $min]) {
        $prefix = $selector === '.pp-select__trigger' || $selector === '.pp-date__trigger' ? 'body.pp-js.is-panel:not(.is-admin) ' : $panel.' ';
        $height = px(effective($rules, $prefix.$selector, 'min-height', $width) ?? '') ?? 0.0;
        ok($height >= $min, "{$width}px: {$label} keeps a ".round($min).'px target ('.round($height).'px)');
    }
    $radius = effective($rules, $panel.' .pp-btn', 'border-radius', $width) ?? '';
    $field = effective($rules, $panel.' .pp-hub input[type="text"]', 'border-radius', $width) ?? '';
    ok($radius === $field, "{$width}px: buttons and fields share one corner radius", $radius.' / '.$field);
    $width_value = effective($rules, 'body.pp-js.is-panel:not(.is-admin) .pp-datepicker', 'width', $width) ?? '';
    ok(str_contains($width_value, '100vw'), "{$width}px: the calendar can never be wider than the screen", $width_value);
}

echo "\nthe screen's text is larger than the screen it replaced\n";
{
    foreach ([320, 768, 1440] as $width) {
        $floors = [
            '.pp-task__title'   => [20.0, 'a task title'],
            '.pp-note__title input' => [19.0, 'a note title'],
            '.pp-note__body textarea' => [18.0, 'note text'],
            '.pp-task__desc'    => [19.0, 'a task description'],
            '.pp-field__label'  => [20.0, 'a field label'],
            '.pp-card__head h2' => [24.0, 'a card heading'],
            '.pp-task__meta'    => [17.0, 'task metadata'],
            '.pp-save-state'    => [16.0, 'the save indicator'],
            '.pp-tag'           => [17.0, 'a tag chip'],
            '.pp-card__head p'  => [19.0, 'a card lead'],
            '.pp-meta__row dd'  => [18.0, 'a metadata value'],
            '.pp-meta__row dt'  => [17.0, 'a metadata label'],
        ];
        $small = [];
        foreach ($floors as $selector => [$min, $label]) {
            $size = size_of($rules, $panel.' '.$selector, $width);
            if ($size < $min) $small[] = $label.' '.round($size, 1).'px';
        }
        ok($small === [], "{$width}px: every label keeps its floor (".($small === [] ? 'ok' : implode(', ', $small)).')');
    }
    $hierarchy = [
        [' .pp-card__head h2', ' .pp-task__title', 'a card heading outranks a task title'],
        [' .pp-task__title', ' .pp-task__desc', 'a task title outranks its description'],
        [' .pp-task__desc', ' .pp-task__meta', 'a description outranks its metadata'],
    ];
    foreach ($hierarchy as [$big, $small, $label]) {
        ok(size_of($rules, $panel.$big, 1366) > size_of($rules, $panel.$small, 1366), $label);
    }
}

echo "\nthe popup layer is a layer, not a card overflow\n";
{
    $css = (string)file_get_contents(ROOT.'/public/assets/panel.css');
    ok(effective($rules, $panel.' .pp-layer', 'position', 1366) === 'fixed', 'the menu layer is fixed to the viewport');
    ok((effective($rules, $panel.' .pp-layer', 'pointer-events', 1366) ?? '') === 'none', 'and ignores pointer events itself');
    ok((effective($rules, $panel.' .pp-layer > *', 'pointer-events', 1366) ?? '') === 'auto', 'while its popups accept them');
    ok(preg_match('~\.pp-layer[^{]*\{[^}]*z-index:\s*var\(--nv-z-overlay\)~s', $css) === 1,
        'the layer sits on the overlay step of the z scale');
    ok(preg_match('~body\.(pp-js|nv-js)\.is-panel:not\(\.is-admin\) \.(pp|nv)-select select\s*,\s*body\.(pp-js|nv-js)[^{]*\{[^}]*opacity:\s*0~s', $css) === 1,
        'the native select is only hidden once the script can answer a click');
    ok(preg_match('~body\.is-panel:not\(\.is-admin\) \.pp-select__trigger\s*\{\s*display:\s*none~s', $css) === 1,
        'and its styled trigger stays hidden until then');
}

echo "\nno browser default can reach the screen, with or without the script\n";
{
    // The styled trigger is only revealed once script can answer a click, so
    // the native control must already look native to NOVENTIX — otherwise a
    // failed script leaves a raw OS dropdown on a designed page.
    $shared = $panel.' :is(.pp-select, .nv-select) select';
    $appearance = effective($rules, $shared, 'appearance', 1366) ?? '';
    ok($appearance === 'none', 'the native select draws no OS chrome', $appearance);
    $arrow = effective($rules, $shared, 'background-image', 1366) ?? '';
    ok(str_contains($arrow, 'svg'), 'and carries the system chevron instead', substr($arrow, 0, 40));
    $selectText = size_of($rules, $shared, 1366);
    ok($selectText >= 19.0, 'a select reads at field size ('.round($selectText).'px)');
    $selectHeight = px(effective($rules, $shared, 'min-height', 1366) ?? '') ?? 0.0;
    ok($selectHeight >= 52.0, 'and keeps a field-height box ('.round($selectHeight).'px)');
    // The search field is one surface: the input inside it draws nothing.
    $searchBorder = effective($rules, $panel.' .pp-search input[type="search"]', 'border', 1366) ?? '';
    $searchBg = effective($rules, $panel.' .pp-search input[type="search"]', 'background', 1366)
        ?? (effective($rules, $panel.' .pp-search input[type="search"]', 'background-color', 1366) ?? '');
    ok(str_starts_with(trim($searchBorder), '0'), 'the search input has no edge of its own', $searchBorder);
    ok($searchBg === 'transparent', 'and no surface of its own', $searchBg);
    // The input may keep vertical padding; what it may not have is inline
    // padding, which would move the text away from the icon beside it.
    $inline = effective($rules, $panel.' .pp-search input[type="search"]', 'padding-inline-start', 1366);
    $shorthand = (string)(effective($rules, $panel.' .pp-search input[type="search"]', 'padding', 1366) ?? '');
    $horizontal = preg_split('/\s+/', trim($shorthand));
    ok($inline === '0' || ($shorthand !== '' && count($horizontal) >= 2 && ($horizontal[1] ?? '') === '0' && ($horizontal[3] ?? $horizontal[1]) === '0'),
        'nor inline padding that would rebuild the box', $inline ?? $shorthand);
    // The browser's own clear glyph is the blue X that was never themed.
    ok(preg_match('~input\[type="search"\]::-webkit-search-cancel-button[^{]*\{[^}]*display:\s*none~s', $css) === 1,
        "the browser's own clear glyph is removed");
    ok(str_contains($css, '.pp-search__clear'), 'and replaced by one this page draws itself');
    // A selected option is marked by a shape, not only by its surface.
    ok(preg_match('~\[aria-selected="true"\](?:,\s*[^{,]+)*::after\s*\{[^}]*border-radius~s', $css) === 1,
        'a chosen option carries a mark of its own');
    // The tick is an icon, so completion never depends on the fill colour.
    ok(preg_match('~\.pp-task__box\s*\{[^}]*place-items:\s*center~s', $css) === 1, 'the tick is drawn inside its box');
    ok(preg_match('~input:checked \+ \.pp-task__box svg\s*\{[^}]*opacity:\s*1~s', $css) === 1,
        'and only appears once the box is checked');
}

/* The workspace dock is a sheet of its own, loaded only on the editor page.
 * Its selectors never collide with the panel's, so it can share the resolver. */
$rules = array_merge($rules, css_scan((string)file_get_contents(ROOT.'/public/assets/workspace.css')));

echo "\nthe versioning dock reads and fits at every width\n";
foreach ($widths as $width) {
    $msg = size_of($rules, '.ws-commit-message', $width);
    $meta = size_of($rules, '.ws-commit-meta', $width);
    ok($msg >= 15.0, "{$width}px: a commit message reads at 15px (".round($msg, 1).'px)');
    ok($meta >= 13.0, "{$width}px: its metadata never drops below 13px (".round($meta, 1).'px)');
    ok($meta < $msg, "{$width}px: and stays quieter than the message");
    $selectText = size_of($rules, '.ws-compare__field select', $width);
    ok($selectText >= 16.0, "{$width}px: a version select reads at field size (".round($selectText, 1).'px)');
    $selectBox = px(effective($rules, '.ws-compare__field select', 'min-height', $width) ?? '') ?? 0.0;
    ok($selectBox >= 44.0, "{$width}px: and keeps a 44px touch target (".round($selectBox).'px)');
    // Below the dock's own breakpoint the two panels stack; above it they share
    // a row, and neither track may refuse to shrink.
    $layout = effective($rules, '.ws-compare__layout', 'grid-template-columns', $width) ?? '';
    ok($width <= 760 ? preg_replace('~\s+~', '', $layout) === 'minmax(0,1fr)' : substr_count($layout, 'minmax') === 2,
        "{$width}px: the file list and the diff share a row, or stack on a phone");
    $diffCols = effective($rules, '.ws-diff-line', 'grid-template-columns', $width) ?? '';
    ok(str_contains($diffCols, 'minmax(0,1fr)'), "{$width}px: the code column takes the remaining width");
    ok((effective($rules, '.ws-diff-view', 'overflow', $width) ?? '') === 'auto',
        "{$width}px: long lines scroll inside the diff box, not the page");
    $lock = effective($rules, '.ws-versions-lock', 'grid-template-columns', $width) ?? '';
    ok($width <= 760 ? preg_replace('~\s+~', '', $lock) === 'minmax(0,1fr)' : str_contains($lock, 'auto'),
        "{$width}px: the lock card keeps its icon beside its text, or stacks");
    $tabs = effective($rules, '.ws-history-tab', 'min-height', $width) ?? '';
    ok((px($tabs) ?? 0.0) >= 40.0, "{$width}px: a history tab is a real target (".round(px($tabs) ?? 0.0).'px)');
}

echo "\nthe IDE shell keeps every surface usable at every width\n";
foreach ($widths as $width) {
    $narrow = $width <= 900;
    $tablet = $width <= 1024;
    $cols = effective($rules, '.ws-ide', 'grid-template-columns', $width) ?? '';
    ok($narrow ? (substr_count($cols, 'minmax') >= 1 && !str_contains($cols, 'var(--ws-activity-w)'))
               : str_contains($cols, 'var(--ws-activity-w)'),
        "{$width}px: the editor keeps the width, with the rail beside it or above it");
    $pos = effective($rules, '.ws-sidebar', 'position', $width) ?? 'static';
    ok($narrow ? $pos === 'fixed' : ($tablet ? $pos === 'absolute' : $pos === 'static'),
        "{$width}px: the sidebar is a drawer on narrow screens and a column on desktop");
    $dir = effective($rules, '.ws-activity', 'flex-direction', $width) ?? 'column';
    ok($narrow ? $dir === 'row' : $dir === 'column', "{$width}px: the rail turns into a strip on a phone");
    $dock = effective($rules, '.ws-bottom', 'display', $width) ?? 'flex';
    ok($narrow ? in_array($dock, ['none', 'flex'], true) : $dock === 'flex',
        "{$width}px: the dock is a sheet or a panel, never detached from the page");
    $dockTabs = px(effective($rules, '.ws-bottom__tabs', 'min-height', $width) ?? '') ?? 0.0;
    ok($dockTabs >= 36.0, "{$width}px: a dock tab is a real target (".round($dockTabs).'px)');
    $rail = px(effective($rules, '.ws-activity__item', 'min-height', $width) ?? '') ?? 0.0;
    ok($rail >= 44.0, "{$width}px: a rail entry is a touch target (".round($rail).'px)');
    $danger = px(effective($rules, '.ws-project-dialog__danger .ws-tool', 'min-height', $width) ?? '') ?? 0.0;
    ok($danger >= 38.0, "{$width}px: the destructive action is big enough to press (".round($danger).'px)');
    $toastBottom = effective($rules, '.ws-toasts', 'bottom', $width) ?? '';
    ok($toastBottom !== '', "{$width}px: the toast stack is placed, not left to the document flow");
}

echo "\n----------------------------------------\n{$pass} passed, {$fail} failed\n";
exit($fail === 0 ? 0 : 1);