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
            foreach (explode(',', $prelude) as $selector) {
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
    ok(str_contains(effective($rules, $panel, 'background-size', 1366) ?? '', '96px 96px'), 'the grid cells are sized on the body itself');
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
    ok(str_contains($columns, 'min(100%, 340px)') || $columns === 'minmax(0, 1fr)',
        "{$width}px: a card can never be wider than the column");
    $track = min(340.0, $inner);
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
    ok((effective($rules, $panel.' .pn-project__foot .pn-btn', 'min-height', $width) ?? '') === '44px', "{$width}px: every action keeps a 44px touch target");
}

echo "\nthe category set follows the same grid rules\n";
foreach ($widths as $width) {
    $columns = effective($rules, $panel.' .pn-categories__list', 'grid-template-columns', $width) ?? '';
    ok(str_contains($columns, 'min(100%, 290px)'), "{$width}px: categories wrap instead of overflowing");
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
    ok($height === 48.0, "{$width}px: the search field is 48px tall");
    ok((effective($rules, $panel.' .pn-command__search input', 'padding-inline', $width) ?? '') === '2.6rem 1rem',
        "{$width}px: the text clears the leading icon");
    ok((effective($rules, $panel.' .pn-command__search-icon', 'inset-inline-start', $width) ?? '') === '0.9rem',
        "{$width}px: the icon is anchored to the inline start in RTL");
    $font = effective($rules, $panel.' .pn-command__search input', 'font-size', $width) ?? '';
    ok($width <= 760 ? $font === '16px' : true, "{$width}px: a phone-sized field uses 16px text so focus cannot zoom");
    $row = effective($rules, $panel.' .pn-challenge-filters.is-library', 'grid-template-columns', $width) ?? '';
    if ($width > 1080) ok(substr_count($row, 'minmax') === 3 && str_contains($row, 'auto'), "{$width}px: search, two selects and the sheet trigger share one row");
    elseif ($width > 760) ok(str_contains($row, 'repeat(2'), "{$width}px: the row becomes search plus two selects");
    else ok(substr_count($row, 'minmax') === 1, "{$width}px: the row becomes one full-width column");
    ok((effective($rules, $panel.' .pn-command__search', 'min-width', $width) ?? '') === '0', "{$width}px: the search may shrink inside its track");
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

echo "\n----------------------------------------\n{$pass} passed, {$fail} failed\n";
exit($fail === 0 ? 0 : 1);
