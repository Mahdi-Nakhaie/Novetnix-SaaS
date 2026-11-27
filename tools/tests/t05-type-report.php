<?php
declare(strict_types=1);

/* Reads one stylesheet and prints the font size the cascade gives each T05
 * element at three widths. Nothing is rendered here: the value printed is the
 * declaration a browser would apply at that width, after media queries and
 * token resolution — the same reader the responsive audit uses.
 *
 *   php tools/tests/t05-type-report.php public/assets/panel.css
 *
 * Point it at an older revision of the stylesheet to compare before and after:
 *
 *   git show HEAD:public/assets/panel.css > /tmp/before.css
 *   php tools/tests/t05-type-report.php /tmp/before.css
 */

$file = $argv[1] ?? 'public/assets/panel.css';
$css = (string)file_get_contents($file);
// The design system is the base sheet: its :root tokens resolve values such as
// --nv-h2, which the panel sheet may still name.
$base = $argv[2] ?? (dirname($file).'/design-system.css');
$baseCss = is_file($base) ? (string)file_get_contents($base) : '';

function css_split_selectors(string $prelude): array {
    $parts = []; $depth = 0; $current = ''; $len = strlen($prelude);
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
    $i = 0; $len = strlen($css);
    while ($i < $len) {
        $open = strpos($css, '{', $i);
        $semi = strpos($css, ';', $i);
        if ($open === false) break;
        if ($semi !== false && $semi < $open) { $i = $semi + 1; continue; }
        $prelude = trim(substr($css, $i, $open - $i));
        $depth = 0; $bodyStart = $open + 1; $j = $open;
        for (; $j < $len; $j++) {
            if ($css[$j] === '{') $depth++;
            elseif ($css[$j] === '}') { $depth--; if ($depth === 0) break; }
        }
        $body = substr($css, $bodyStart, $j - $bodyStart);
        if (str_starts_with($prelude, '@media')) {
            $rules = array_merge($rules, css_scan($body, array_merge($at, [trim(substr($prelude, 6))])));
        } elseif ($prelude !== '' && $prelude[0] !== '@') {
            $selectors = [];
            foreach (css_split_selectors($prelude) as $selector) $selectors[] = (string)preg_replace('~\s+~', ' ', trim($selector));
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

function media_matches(array $at, int $width): bool {
    foreach ($at as $condition) {
        if (!preg_match_all('~\(([a-z-]+)\s*:\s*([^)]+)\)~', $condition, $m, PREG_SET_ORDER)) continue;
        foreach ($m as $pair) {
            $feature = $pair[1]; $value = trim($pair[2]);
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
        if (!in_array($selector, $rule['selectors'], true) || !media_matches($rule['at'], $width)) continue;
        if (array_key_exists($prop, $rule['decls'])) $value = $rule['decls'][$prop];
    }
    return $value;
}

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

function resolve(array $rules, ?string $value, int $width): ?string {
    if ($value === null) return null;
    if (preg_match('~^var\((--[a-z0-9-]+)\)$~', trim($value), $m)) {
        $value = effective_any($rules, ['body.is-panel:not(.is-admin)'], $m[1], $width);
        if ($value === null) $value = effective_any($rules, [':root'], $m[1], $width);
        return $value;
    }
    return $value;
}

function px(?string $value): ?float {
    if ($value === null) return null;
    // A shorthand states its first value as the size that matters here.
    $first = trim(explode(' ', trim($value))[0]);
    if (preg_match('~^(-?[0-9.]+)px$~', $first, $m)) return (float)$m[1];
    if (preg_match('~^(-?[0-9.]+)rem$~', $first, $m)) return (float)$m[1] * 16;
    return null;
}

$rules = array_merge(css_scan($baseCss), css_scan($css));
$panel = 'body.is-panel:not(.is-admin)';
$js = 'body.pp-js.is-panel:not(.is-admin)';
$widths = [320, 768, 1366];

// Each row is what a reader actually meets on the screen, not a token name.
$rows = [
    ['Page title',            $panel.' .pp-head h1',              'font-size'],
    ['Card heading',          $panel.' .pp-card__head h2',        'font-size'],
    ['Card lead',             $panel.' .pp-card__head p',         'font-size'],
    ['Ordinary body text',    $panel.' .pp-task__desc',           'font-size'],
    ['Task title',            $panel.' .pp-task__title',          'font-size'],
    ['Note title',            $panel.' .pp-note__title input',    'font-size'],
    ['Note body',             $panel.' .pp-note__body textarea',  'font-size'],
    ['Form label',            $panel.' .pp-field__label',         'font-size'],
    ['Input text',            $panel.' .pp-hub input[type="text"]', 'font-size'],
    ['Button text',           $panel.' .pp-btn',                  'font-size'],
    ['Metadata value',        $panel.' .pp-meta__row dd',         'font-size'],
    ['Header brief',          $panel.' .pp-head__brief',          'font-size'],
    ['Metadata label',        $panel.' .pp-meta__row dt',         'font-size'],
    ['Rail card text',        $panel.' .pp-note__body textarea',  'font-size'],
    ['Chip text',             $panel.' .pp-chip',                 'font-size'],
    ['Dropdown item',         $js.' .pp-select__option',          'font-size'],
    ['Dropdown item (prev)',  $js.' .pp-select__option',          'min-height'],
    ['Calendar day',          $js.' .pp-datepicker__day',         'font-size'],
    ['Save indicator',        $panel.' .pp-save-state',           'font-size'],
    ['Input height',          $panel.' .pp-hub input[type="text"]', 'min-height'],
    ['Button height',         $panel.' .pp-btn',                  'min-height'],
    ['Select (native)',       $panel.' :is(.pp-select, .nv-select) select', 'font-size'],
    ['Select height (native)', $panel.' :is(.pp-select, .nv-select) select', 'min-height'],
    ['Select trigger height', $js.' .pp-select__trigger',         'min-height'],
    ['Card padding',          $panel.' .pp-card',                 'padding'],
];

echo str_pad('Element', 24).str_pad('Property', 12);
foreach ($widths as $width) echo str_pad($width.'px', 10);
echo "\n".str_repeat('-', 24 + 12 + 10 * count($widths))."\n";
foreach ($rows as [$label, $selector, $prop]) {
    echo str_pad($label, 24).str_pad($prop, 12);
    foreach ($widths as $width) {
        $size = px(resolve($rules, effective($rules, $selector, $prop, $width), $width));
        echo str_pad($size === null ? '—' : rtrim(rtrim(number_format($size, 1, '.', ''), '0'), '.').'px', 10);
    }
    echo "\n";
}
