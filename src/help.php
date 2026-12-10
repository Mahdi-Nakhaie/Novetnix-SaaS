<?php
declare(strict_types=1);

// The Help Center's content layer. A guide is one Markdown file in
// docs/guides/ with a small front matter block; the categories are declared
// here because their order and wording are product decisions, not content.
// Adding a guide means adding a file — no view, route or search code changes.
//
// The renderer covers the subset these guides actually use (headings, lists,
// fenced code, tables, notes and inline code/bold/links). Every piece of text
// is escaped before any markup is applied, so a guide file can never inject
// HTML into the page.

const HELP_CATEGORIES = [
    'workspace' => ['title' => 'میزکار و فایل‌ها', 'icon' => 'grid', 'description' => 'بخش‌های میزکار، ساخت و مدیریت فایل‌ها و جابه‌جایی بین آن‌ها.'],
    'editor' => ['title' => 'ویرایشگر کد', 'icon' => 'note', 'description' => 'نوشتن کد، تب‌ها، نوار ابزار، ویرایشگر دوقسمتی و جستجو و جایگزینی.'],
    'python' => ['title' => 'اجرای پایتون و هسته', 'icon' => 'play', 'description' => 'اجرای فایل، خروجی و خطا، هستهٔ پایدار و حفظ متغیرها.'],
    'notebook' => ['title' => 'نوتبوک Jupyter', 'icon' => 'notebook', 'description' => 'بازکردن فایل ipynb، مدیریت سلول‌ها، اجرای سلول و ذخیرهٔ سند.'],
    'terminal' => ['title' => 'ترمینال پایتون', 'icon' => 'terminal', 'description' => 'اجرای کد داخل پروژه، فرمان‌های کمکی، پوشهٔ کاری و خواندن خروجی و خطا.'],
    'shortcuts' => ['title' => 'میان‌برهای صفحه‌کلید', 'icon' => 'snippets', 'description' => 'فهرست کامل میان‌برهای واقعی میزکار و شرط اجرای هر کدام.'],
    'troubleshooting' => ['title' => 'رفع خطاهای رایج', 'icon' => 'lifebuoy', 'description' => 'معنی پیام‌های رایج و کاری که در هر حالت باید کرد.'],
    'project-management' => ['title' => 'مدیریت پروژه', 'icon' => 'folder', 'description' => 'ساخت، نام‌گذاری، سازمان‌دهی و حذف پروژه‌های میزکار.'],
    'project-library' => ['title' => 'کتابخانهٔ پروژه', 'icon' => 'grid', 'description' => 'پروژه‌های آماده، دیتاست‌ها و شروع از یک نقطهٔ مشخص.'],
    'version-history' => ['title' => 'تاریخچهٔ نسخه‌ها', 'icon' => 'version', 'description' => 'نسخه‌های ذخیره‌شده، مقایسه با وضعیت فعلی و بازگردانی.'],
    'commits' => ['title' => 'کامیت و مقایسه', 'icon' => 'chain', 'description' => 'ثبت کامیت، جزئیات هر تغییر و مقایسهٔ دو نسخه.'],
    'datasets' => ['title' => 'کتابخانهٔ دیتاست', 'icon' => 'database', 'description' => 'جست‌وجوی دیتاست عمومی، محدودیت دریافت و استفاده در کد.'],
    'image' => ['title' => 'نمودارها و تصاویر', 'icon' => 'image', 'description' => 'نمایش تصویر در نوتبوک، گالری نمودارها و تصاویر پروژه.'],
    'ml' => ['title' => 'یادگیری ماشین', 'icon' => 'spark', 'description' => 'کتابخانه‌های نصب‌شده، مرز واقعی محیط و مسیر آموزشی شبکهٔ عصبی با NumPy.'],
    'data' => ['title' => 'تحلیل داده', 'icon' => 'chart', 'description' => 'خواندن داده، پاک‌سازی با pandas و نمودار و ذخیرهٔ نتیجه.'],
    // The panel itself. These categories answer "where do I go in the product",
    // so every section a learner can reach has a guide under one of them.
    'panel' => ['title' => 'پنل و حساب', 'icon' => 'user', 'description' => 'نمای کلی پنل، جابه‌جایی بین بخش‌ها، پروفایل و تنظیمات حساب.'],
    'learning-path' => ['title' => 'مسیر یادگیری و دوره‌ها', 'icon' => 'route', 'description' => 'دوره‌های انتخاب‌شده، فضای یادگیری هر جلسه و آزمون پایان جلسه.'],
    'challenges' => ['title' => 'چالش‌ها و دریچه', 'icon' => 'flag', 'description' => 'چالش‌های ارزیابی‌شده، چالش هفتگی و تمرین تصمیم‌گیری دریچه.'],
    'community' => ['title' => 'انجمن و پیام‌ها', 'icon' => 'users', 'description' => 'گفت‌وگوهای جامعه، پست‌های خودت و پیام‌های مستقیم.'],
    'progress' => ['title' => 'دستاوردها و پیشرفت', 'icon' => 'award', 'description' => 'دستاوردها، پیشرفت ثبت‌شده، فعالیت و Streak و پروفایل مهارتی.'],
    'billing' => ['title' => 'اشتراک و پشتیبانی', 'icon' => 'card', 'description' => 'پلن‌ها، تاریخچهٔ پرداخت و ثبت و پیگیری درخواست پشتیبانی.'],
    'site' => ['title' => 'سایت و منابع', 'icon' => 'spark', 'description' => 'دوره‌ها و خرید، پروژه‌های عمومی، لغت‌نامه، جامعه و وضعیت Nova AI.'],
    'account' => ['title' => 'حساب و تنظیمات میزکار', 'icon' => 'gear', 'description' => 'پلن، سهمیهٔ اجرا و تنظیمات مربوط به حساب.'],
];

/* The order the landing page groups the categories in. A group is a heading and
   the categories under it; the workspace keeps its own block so a reader who
   only uses the editor is not made to scroll past billing to find it. */
const HELP_GROUPS = [
    'شروع و پنل' => ['panel', 'learning-path', 'challenges', 'progress'],
    'جامعه و پشتیبانی' => ['community', 'billing', 'site'],
    'میزکار' => ['workspace', 'editor', 'python', 'notebook', 'terminal', 'shortcuts'],
    'فایل، نسخه و داده' => ['project-management', 'project-library', 'version-history', 'commits', 'datasets'],
    'کد، داده و مدل' => ['ml', 'data', 'image', 'troubleshooting', 'account'],
];

// A guide whose category is not declared above is still published, under this
// neutral heading, instead of disappearing from the Help Center.
const HELP_FALLBACK_CATEGORY = ['title' => 'راهنمای عمومی', 'icon' => 'note', 'description' => 'راهنماهای عمومی میزکار.'];

function help_category(string $key): array {
    return HELP_CATEGORIES[$key] ?? HELP_FALLBACK_CATEGORY;
}

// --- Content loading ------------------------------------------------------

function help_guides(): array {
    static $guides = null;
    if ($guides !== null) return $guides;
    $guides = [];
    $files = glob(dirname(__DIR__) . '/docs/guides/*.md') ?: [];
    sort($files);
    foreach ($files as $file) {
        $raw = @file_get_contents($file);
        if ($raw === false) continue;
        $guide = help_parse_guide($raw, basename($file, '.md'));
        if ($guide !== null) $guides[$guide['id']] = $guide;
    }
    uasort($guides, static fn(array $a, array $b): int => [$a['order'], $a['title']] <=> [$b['order'], $b['title']]);
    return $guides;
}

function help_guide(?string $id): ?array {
    if ($id === null) return null;
    return help_guides()[$id] ?? null;
}

function help_parse_guide(string $raw, string $fallbackId): ?array {
    $meta = [];
    $body = $raw;
    // Line breaks are matched explicitly rather than with \R: in 8-bit mode \R
    // also matches the byte 0x85, which occurs inside Persian UTF-8 letters and
    // would split a word in half.
    if (preg_match('/^---\r?\n(.*?)\r?\n---\r?\n/s', $raw, $match)) {
        $body = substr($raw, strlen($match[0]));
        foreach (preg_split('/\r\n|\r|\n/', $match[1]) as $line) {
            if (!preg_match('/^([a-z_]+)\s*:\s*(.*)$/', $line, $pair)) continue;
            $meta[$pair[1]] = trim($pair[2]);
        }
    }
    $title = $meta['title'] ?? '';
    if ($title === '') return null;
    $id = $meta['id'] ?? $fallbackId;
    if (!preg_match('/^[a-z0-9-]{2,64}$/D', $id)) return null;
    $rendered = help_markdown($body);
    return [
        'id' => $id,
        'title' => $title,
        'category' => $meta['category'] ?? '',
        'order' => (int)($meta['order'] ?? 100),
        'description' => $meta['description'] ?? '',
        'audience' => $meta['audience'] ?? '',
        'updated' => $meta['updated'] ?? '',
        'verified' => $meta['verified_against'] ?? '',
        'related' => array_values(array_filter(array_map('trim', explode(',', $meta['related'] ?? '')))),
        'html' => $rendered['html'],
        'toc' => $rendered['toc'],
        'plain' => $rendered['plain'],
    ];
}

// --- Markdown -------------------------------------------------------------

function help_markdown(string $markdown): array {
    $lines = preg_split('/\r\n|\r|\n/', str_replace("\t", '    ', $markdown));
    $count = count($lines);
    $html = [];
    $toc = [];
    $plain = [];
    $heading = 0;
    $i = 0;
    $blockStart = '/^(#{1,4}\s|[-*]\s|\d+\.\s|\||>|```|-{3,}\s*$)/';

    while ($i < $count) {
        $line = $lines[$i];
        if (trim($line) === '') { $i++; continue; }

        // Fenced code. The fence language is shown in the block's bar, and the
        // code itself is escaped, never interpreted.
        if (str_starts_with($line, '```')) {
            $language = trim(substr($line, 3));
            $code = [];
            $i++;
            while ($i < $count && !str_starts_with($lines[$i], '```')) { $code[] = $lines[$i]; $i++; }
            $i++;
            $text = implode("\n", $code);
            $html[] = help_code_block($text, $language);
            $plain[] = $text;
            continue;
        }

        if (preg_match('/^(#{1,4})\s+(.+)$/u', $line, $match)) {
            $level = strlen($match[1]);
            $text = trim($match[2]);
            // The file's own H1 repeats the title the page already prints, so
            // it feeds the search text but is not rendered twice.
            if ($level === 1) { $plain[] = $text; $i++; continue; }
            $id = 'sec-' . (++$heading);
            if ($level <= 3) $toc[] = ['level' => $level, 'id' => $id, 'title' => $text];
            $html[] = '<h' . $level . ' id="' . $id . '">' . help_inline($text) . '</h' . $level . '>';
            $plain[] = $text;
            $i++;
            continue;
        }

        // A table needs its separator row directly underneath; anything else
        // starting with a pipe is ordinary text.
        if (str_starts_with($line, '|') && $i + 1 < $count && preg_match('/^\|[\s:|-]+\|?\s*$/', $lines[$i + 1])) {
            $head = help_cells($line);
            $i += 2;
            $rows = [];
            while ($i < $count && str_starts_with($lines[$i], '|')) {
                $cells = help_cells($lines[$i]);
                $rows[] = $cells;
                $plain[] = implode(' ', $cells);
                $i++;
            }
            $plain[] = implode(' ', $head);
            $html[] = help_table($head, $rows);
            continue;
        }

        if (preg_match('/^[-*]\s+/', $line)) {
            $items = [];
            while ($i < $count && preg_match('/^[-*]\s+(.*)$/u', $lines[$i], $match)) {
                $item = $match[1];
                $i++;
                while ($i < $count && trim($lines[$i]) !== '' && !preg_match($blockStart, $lines[$i])) {
                    $item .= ' ' . trim($lines[$i]);
                    $i++;
                }
                $items[] = $item;
                $plain[] = $item;
            }
            $html[] = '<ul class="hlp-list">' . implode('', array_map(static fn(string $item): string => '<li>' . help_inline($item) . '</li>', $items)) . '</ul>';
            continue;
        }

        if (preg_match('/^\d+\.\s+/', $line)) {
            $items = [];
            while ($i < $count && preg_match('/^\d+\.\s+(.*)$/u', $lines[$i], $match)) {
                $item = $match[1];
                $i++;
                while ($i < $count && trim($lines[$i]) !== '' && !preg_match($blockStart, $lines[$i])) {
                    $item .= ' ' . trim($lines[$i]);
                    $i++;
                }
                $items[] = $item;
                $plain[] = $item;
            }
            $html[] = '<ol class="hlp-list hlp-list--ordered">' . implode('', array_map(static fn(string $item): string => '<li>' . help_inline($item) . '</li>', $items)) . '</ol>';
            continue;
        }

        if (str_starts_with($line, '>')) {
            $quoted = [];
            while ($i < $count && str_starts_with($lines[$i], '>')) {
                $quoted[] = trim(ltrim($lines[$i], '>'));
                $i++;
            }
            $text = implode(' ', array_filter($quoted, static fn(string $part): bool => $part !== ''));
            $plain[] = $text;
            $html[] = '<aside class="hlp-note">' . help_inline($text) . '</aside>';
            continue;
        }

        if (preg_match('/^-{3,}\s*$/', $line)) {
            $html[] = '<hr class="hlp-rule">';
            $i++;
            continue;
        }

        $paragraph = [];
        while ($i < $count && trim($lines[$i]) !== '' && !preg_match($blockStart, $lines[$i])) {
            $paragraph[] = trim($lines[$i]);
            $i++;
        }
        // A line that starts a block but reached this point (a lone pipe, for
        // example) still advances, so the loop can never stall.
        if ($paragraph === []) { $paragraph[] = trim($line); $i++; }
        $text = implode(' ', $paragraph);
        $plain[] = $text;
        $html[] = '<p>' . help_inline($text) . '</p>';
    }

    return ['html' => implode("\n", $html), 'toc' => $toc, 'plain' => implode("\n", $plain)];
}

function help_cells(string $line): array {
    $cells = explode('|', trim($line));
    if ($cells !== [] && trim($cells[0]) === '') array_shift($cells);
    if ($cells !== [] && trim((string)end($cells)) === '') array_pop($cells);
    return array_map('trim', $cells);
}

function help_table(array $head, array $rows): string {
    $html = '<div class="hlp-table-wrap"><table class="hlp-table"><thead><tr>';
    foreach ($head as $cell) $html .= '<th scope="col">' . help_inline($cell) . '</th>';
    $html .= '</tr></thead><tbody>';
    foreach ($rows as $row) {
        $html .= '<tr>';
        foreach ($row as $index => $cell) {
            $html .= $index === 0 ? '<th scope="row">' . help_inline($cell) . '</th>' : '<td>' . help_inline($cell) . '</td>';
        }
        $html .= '</tr>';
    }
    return $html . '</tbody></table></div>';
}

// A code block carries its own copy control. The button is wired by help.js;
// without scripting the block is still fully readable and selectable.
function help_code_block(string $code, string $language): string {
    $label = $language !== '' ? $language : 'code';
    return '<div class="hlp-code"><div class="hlp-code__bar"><span class="hlp-code__lang" dir="ltr">' . h($label) . '</span>'
        . '<button type="button" class="hlp-code__copy" data-hlp-copy>کپی</button></div>'
        . '<pre dir="ltr"><code>' . h($code) . '</code></pre></div>';
}

function help_inline(string $text): string {
    $parts = preg_split('/`([^`]+)`/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE);
    if ($parts === false) return h($text);
    $html = '';
    foreach ($parts as $index => $part) {
        if ($index % 2 === 1) {
            $html .= '<code class="hlp-inline" dir="auto">' . h($part) . '</code>';
            continue;
        }
        $html .= help_inline_text($part);
    }
    return $html;
}

function help_inline_text(string $text): string {
    $html = h($text);
    $html = (string)preg_replace('/\*\*(.+?)\*\*/su', '<strong>$1</strong>', $html);
    return (string)preg_replace_callback('/\[([^\]]+)\]\(([^)\s]+)\)/u', static function (array $match): string {
        $href = $match[2];
        // Only a site-relative path, an anchor or an http(s) URL becomes a
        // link; anything else stays as plain text.
        if (!preg_match('~^(https://|http://|/|#)~', $href)) return $match[1];
        return '<a href="' . h($href) . '">' . $match[1] . '</a>';
    }, $html);
}

// --- Search ---------------------------------------------------------------

// Persian matching ignores the two Arabic letter forms and the zero-width
// non-joiner, so a query typed on any keyboard finds the same words.
function help_norm(string $text): string {
    $text = str_replace(['ي', 'ك', "\u{200c}", "\u{200f}", "\u{200e}"], ['ی', 'ک', ' ', '', ''], $text);
    $text = (string)preg_replace('/\s+/u', ' ', $text);
    return mb_strtolower(trim($text), 'UTF-8');
}

// A guide matches when every word of the query appears somewhere in its title,
// description or body. Ranking puts the title first, then the description, so
// the list reads as "most relevant" rather than "file order".
function help_matches(string $query): array {
    $terms = array_values(array_filter(explode(' ', help_norm($query)), static fn(string $term): bool => $term !== ''));
    if ($terms === []) return [];
    $matches = [];
    foreach (help_guides() as $guide) {
        $title = help_norm($guide['title']);
        $description = help_norm($guide['description']);
        $body = help_norm($guide['plain']);
        $score = 0;
        $found = true;
        foreach ($terms as $term) {
            $inTitle = str_contains($title, $term);
            $inDescription = str_contains($description, $term);
            $inBody = str_contains($body, $term);
            if (!$inTitle && !$inDescription && !$inBody) { $found = false; break; }
            $score += ($inTitle ? 6 : 0) + ($inDescription ? 3 : 0) + ($inBody ? 1 : 0);
        }
        if (!$found) continue;
        $matches[] = ['guide' => $guide, 'score' => $score, 'snippet' => help_snippet($guide, $terms)];
    }
    usort($matches, static fn(array $a, array $b): int => $b['score'] <=> $a['score'] ?: strcmp($a['guide']['title'], $b['guide']['title']));
    return $matches;
}

// The snippet is taken from the guide's own text around the first term it
// contains; when only the title matches, the description is shown instead.
function help_snippet(array $guide, array $terms): string {
    $text = $guide['plain'];
    $normalized = help_norm($text);
    foreach ($terms as $term) {
        $position = mb_strpos($normalized, $term, 0, 'UTF-8');
        if ($position === false) continue;
        $start = max(0, $position - 50);
        $snippet = mb_substr($text, $start, 170, 'UTF-8');
        return ($start > 0 ? '…' : '') . trim($snippet) . '…';
    }
    return $guide['description'];
}

function help_search_index(): array {
    $rows = [];
    foreach (help_guides() as $guide) {
        $rows[] = [
            'id' => $guide['id'],
            'title' => $guide['title'],
            'category' => help_category($guide['category'])['title'],
            'description' => $guide['description'],
            'text' => $guide['plain'],
            'updated' => $guide['updated'],
        ];
    }
    return $rows;
}

// --- Navigation -----------------------------------------------------------

function help_category_counts(): array {
    $counts = [];
    foreach (help_guides() as $guide) {
        $key = isset(HELP_CATEGORIES[$guide['category']]) ? $guide['category'] : 'general';
        $counts[$key] = ($counts[$key] ?? 0) + 1;
    }
    return $counts;
}

// Categories in the declared order, then any undeclared one that has content.
function help_category_order(): array {
    $order = array_keys(HELP_CATEGORIES);
    foreach (array_keys(help_category_counts()) as $key) if (!in_array($key, $order, true)) $order[] = $key;
    return $order;
}

function help_related(array $guide, int $limit = 3): array {
    $related = [];
    foreach ($guide['related'] as $id) {
        $other = help_guide($id);
        if ($other !== null && $other['id'] !== $guide['id']) $related[] = $other;
    }
    if (count($related) < $limit) {
        foreach (help_guides() as $other) {
            if ($other['id'] === $guide['id'] || $other['category'] !== $guide['category']) continue;
            if (in_array($other['id'], array_column($related, 'id'), true)) continue;
            $related[] = $other;
            if (count($related) >= $limit) break;
        }
    }
    return array_slice($related, 0, $limit);
}
