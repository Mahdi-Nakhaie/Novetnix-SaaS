<?php
declare(strict_types=1);

// The Help Center's presentation layer. Everything here is driven by the guide
// registry in help.php, so a new guide file appears on the landing page, in
// search and in its category without any change to this file.
//
// $projectId is the project the learner came from, when the link carried one.
// It is used only to keep the way back to the terminal meaningful: a project
// the viewer does not own is dropped silently rather than trusted.

// The one place the guide URL is built, so every entry point keeps the same
// project context and a missing id can never produce a dead link.
function help_url(string $id = '', ?int $projectId = null): string {
    $url = '/dashboard/help' . ($id !== '' ? '/' . $id : '');
    if ($projectId !== null && $projectId > 0) $url .= '?project=' . $projectId;
    return $url;
}

function help_context_project(int $userId, ?int $projectId): ?int {
    if ($projectId === null || $projectId <= 0) return null;
    $owned = q('SELECT p.id FROM projects p JOIN project_workspaces w ON w.project_id=p.id WHERE p.id=? AND p.user_id=? AND w.deleted_at IS NULL', [$projectId, $userId])->fetchColumn();
    return $owned === false ? null : (int)$owned;
}

function help_date(string $date): string {
    return $date === '' ? '' : jdate($date);
}

function help_count(int $count): string {
    return fa($count) . ' راهنما';
}

function help_search_form(string $query, string $id = 'hlp-search'): void {
    echo '<form class="hlp-search" role="search" action="' . h(url('dashboard/help')) . '" method="get" data-hlp-search>';
    echo '<label class="hlp-search__field" for="' . h($id) . '"><span class="hlp-search__icon" aria-hidden="true">' . panel_icon('search', 20) . '</span>';
    echo '<span class="sr-only">جست‌وجو در راهنماها</span>';
    echo '<input id="' . h($id) . '" type="search" name="q" value="' . h($query) . '" placeholder="چه چیزی می‌خواهی یاد بگیری؟ مثلاً اجرای کد پایتون" autocomplete="off" maxlength="80" data-hlp-input>';
    echo '</label>';
    echo '<button type="submit" class="hlp-search__submit">جست‌وجو</button>';
    echo '</form>';
}

function help_page(int $userId, string $query = '', ?int $projectId = null): void {
    $guides = help_guides();
    $counts = help_category_counts();
    $published = count($guides);
    $project = help_context_project($userId, $projectId);
    $query = trim($query);
    $results = $query !== '' ? help_matches($query) : null;

    echo '<main class="panel-content hlp" data-hlp-page data-hlp-root>';
    echo '<header class="hlp-hero">';
    echo '<span class="hlp-eyebrow">مرکز راهنما</span>';
    echo '<h1 class="hlp-title">راهنمای NOVENTIX</h1>';
    echo '<p class="hlp-lede">هر بخش از میزکار یک راهنمای کوتاه و بررسی‌شده دارد: از اجرای اولین فرمان پایتون تا تاریخچهٔ نسخه‌ها. موضوع را جست‌وجو کن یا از دسته‌بندی‌ها شروع کن.</p>';
    echo '<div class="hlp-hero__search">';
    help_search_form($query);
    echo '<p class="hlp-hero__meta">' . fa($published) . ' راهنمای منتشرشده در ' . fa(count(HELP_CATEGORIES)) . ' دسته‌بندی</p>';
    echo '</div></header>';

    if ($project !== null) {
        echo '<aside class="hlp-context" aria-label="زمینهٔ فعلی">';
        echo '<span class="hlp-context__text">از ترمینال پروژهٔ فعال آمده‌ای؛ راهنمای ترمینال را بخوان یا به همان پروژه برگرد.</span>';
        echo '<a class="hlp-context__link" href="/dashboard/workspace/' . $project . '">بازگشت به پروژه ' . panel_icon('chevron', 16) . '</a>';
        echo '</aside>';
    }

    // A search result view replaces the category grid rather than sitting on
    // top of it: two lists of the same guides would only compete.
    if ($results !== null) {
        help_results_view($query, $results, $project);
        echo '</main>';
        return;
    }

    echo '<nav class="hlp-cats" aria-label="دسته‌بندی راهنماها">';
    echo '<a class="hlp-cat hlp-cat--all is-active" href="' . h(url('dashboard/help')) . '" aria-current="page"><span class="hlp-cat__icon">' . panel_icon('grid', 20) . '</span><span class="hlp-cat__body"><strong>همهٔ راهنماها</strong><small>' . help_count($published) . '</small></span></a>';
    foreach (help_category_order() as $key) {
        $category = help_category($key);
        $available = $counts[$key] ?? 0;
        $class = 'hlp-cat' . ($available === 0 ? ' is-soon' : '');
        echo '<a class="' . $class . '" href="#hlp-cat-' . h($key) . '"><span class="hlp-cat__icon">' . panel_icon($category['icon'], 20) . '</span><span class="hlp-cat__body"><strong>' . h($category['title']) . '</strong><small>' . ($available === 0 ? 'به‌زودی' : help_count($available)) . '</small></span></a>';
    }
    echo '</nav>';

    echo '<div class="hlp-sections">';
    foreach (help_category_order() as $key) {
        $category = help_category($key);
        $list = array_values(array_filter($guides, static fn(array $guide): bool => $guide['category'] === $key));
        echo '<section class="hlp-section" id="hlp-cat-' . h($key) . '" aria-labelledby="hlp-cat-title-' . h($key) . '">';
        echo '<header class="hlp-section__head"><h2 id="hlp-cat-title-' . h($key) . '">' . h($category['title']) . '</h2><p>' . h($category['description']) . '</p></header>';
        if ($list === []) {
            echo '<div class="hlp-soon"><span class="hlp-soon__icon" aria-hidden="true">' . panel_icon($category['icon'], 22) . '</span><div><strong>این راهنما در حال آماده‌سازی است</strong><p>تا انتشار نسخهٔ بررسی‌شده، هیچ دستورالعمل آزمایش‌نشده‌ای اینجا قرار نمی‌گیرد.</p></div></div>';
        } else {
            echo '<ul class="hlp-grid">';
            foreach ($list as $guide) echo help_card($guide, $project);
            echo '</ul>';
        }
        echo '</section>';
    }
    echo '</div>';

    echo '<footer class="hlp-foot"><p>پاسخ سؤالت اینجا نبود؟ درخواست پشتیبانی ثبت کن یا در انجمن بپرس.</p><div class="hlp-foot__actions"><a class="hlp-btn hlp-btn--primary" href="' . h(url('dashboard/support')) . '">مرکز پشتیبانی</a><a class="hlp-btn" href="' . h(url('community')) . '">انجمن</a></div></footer>';
    echo '</main>';
}

function help_card(array $guide, ?int $project): string {
    $category = help_category($guide['category']);
    $date = help_date($guide['updated']);
    $html = '<li class="hlp-card"><a class="hlp-card__link" href="' . h(help_url($guide['id'], $project)) . '">';
    $html .= '<span class="hlp-card__icon" aria-hidden="true">' . panel_icon($category['icon'], 22) . '</span>';
    $html .= '<span class="hlp-card__body"><span class="hlp-card__kicker">' . h($category['title']) . '</span>';
    $html .= '<strong class="hlp-card__title">' . h($guide['title']) . '</strong>';
    $html .= '<span class="hlp-card__desc">' . h($guide['description']) . '</span>';
    $meta = [];
    if ($guide['toc'] !== []) $meta[] = fa(count($guide['toc'])) . ' بخش';
    if ($date !== '') $meta[] = 'به‌روزرسانی ' . $date;
    if ($meta !== []) $html .= '<span class="hlp-card__meta">' . h(implode(' · ', $meta)) . '</span>';
    $html .= '</span><span class="hlp-card__go" aria-hidden="true">' . panel_icon('chevron', 18) . '</span></a></li>';
    return $html;
}

// --- Search ---------------------------------------------------------------

function help_results_view(string $query, array $results, ?int $project): void {
    echo '<section class="hlp-results" aria-labelledby="hlp-results-title" data-hlp-results>';
    echo '<header class="hlp-results__head"><h2 id="hlp-results-title">نتایج جست‌وجو برای «' . h($query) . '»</h2><p role="status" aria-live="polite">' . ($results === [] ? 'راهنمایی پیدا نشد.' : fa(count($results)) . ' راهنما پیدا شد.') . '</p></header>';
    if ($results === []) {
        echo '<div class="hlp-empty"><span class="hlp-empty__icon" aria-hidden="true">' . panel_icon('search', 26) . '</span><h3>برای این عبارت راهنمایی نداریم</h3><p>واژهٔ کوتاه‌تری امتحان کن، یا از دسته‌بندی‌ها شروع کن. فقط راهنماهای منتشرشده در جست‌وجو می‌آیند.</p><a class="hlp-btn hlp-btn--primary" href="' . h(url('dashboard/help')) . '">دیدن همهٔ راهنماها</a></div>';
        echo '</section>';
        return;
    }
    echo '<ul class="hlp-grid hlp-grid--results">';
    foreach ($results as $result) {
        $guide = $result['guide'];
        $category = help_category($guide['category']);
        echo '<li class="hlp-card hlp-card--result"><a class="hlp-card__link" href="' . h(help_url($guide['id'], $project)) . '"><span class="hlp-card__icon" aria-hidden="true">' . panel_icon($category['icon'], 22) . '</span><span class="hlp-card__body"><span class="hlp-card__kicker">' . h($category['title']) . '</span><strong class="hlp-card__title">' . h($guide['title']) . '</strong><span class="hlp-card__desc">' . h($result['snippet']) . '</span></span><span class="hlp-card__go" aria-hidden="true">' . panel_icon('chevron', 18) . '</span></a></li>';
    }
    echo '</ul></section>';
}

// --- Guide page -----------------------------------------------------------

function help_guide_page(array $guide, int $userId, ?int $projectId = null): void {
    $category = help_category($guide['category']);
    $project = help_context_project($userId, $projectId);
    $date = help_date($guide['updated']);
    $related = help_related($guide);

    echo '<main class="panel-content hlp hlp--guide" data-hlp-root>';
    echo '<nav class="hlp-crumbs" aria-label="مسیر صفحه"><a href="' . h(help_url('', $project)) . '">مرکز راهنما</a><span aria-hidden="true">/</span><a href="' . h(help_url('', $project)) . '#hlp-cat-' . h($guide['category']) . '">' . h($category['title']) . '</a><span aria-hidden="true">/</span><span aria-current="page">' . h($guide['title']) . '</span></nav>';

    echo '<header class="hlp-guide-head">';
    echo '<span class="hlp-guide-head__icon" aria-hidden="true">' . panel_icon($category['icon'], 26) . '</span>';
    echo '<div class="hlp-guide-head__body"><span class="hlp-eyebrow">' . h($category['title']) . '</span><h1 class="hlp-title hlp-title--guide">' . h($guide['title']) . '</h1>';
    if ($guide['description'] !== '') echo '<p class="hlp-lede">' . h($guide['description']) . '</p>';
    $meta = [];
    if ($date !== '') $meta[] = 'آخرین به‌روزرسانی: ' . $date;
    if ($guide['audience'] !== '') $meta[] = 'برای: ' . $guide['audience'];
    if ($guide['verified'] !== '') $meta[] = 'بررسی‌شده با: ' . $guide['verified'];
    if ($meta !== []) echo '<p class="hlp-guide-meta">' . h(implode(' · ', $meta)) . '</p>';
    echo '</div>';
    if ($project !== null) echo '<a class="hlp-btn hlp-btn--primary hlp-guide-head__back" href="/dashboard/workspace/' . $project . '">' . panel_icon('chevron', 16) . ' بازگشت به ترمینال پروژه</a>';
    echo '</header>';

    echo '<div class="hlp-guide">';
    if ($guide['toc'] !== []) {
        echo '<aside class="hlp-toc" aria-labelledby="hlp-toc-title"><div class="hlp-toc__inner"><h2 class="hlp-toc__title" id="hlp-toc-title">در این راهنما</h2><ol class="hlp-toc__list" data-hlp-toc>';
        foreach ($guide['toc'] as $item) {
            echo '<li class="hlp-toc__item hlp-toc__item--h' . $item['level'] . '"><a href="#' . h($item['id']) . '">' . h($item['title']) . '</a></li>';
        }
        echo '</ol></div></aside>';
    }
    echo '<article class="hlp-prose" data-hlp-prose>' . $guide['html'] . '</article>';
    echo '</div>';

    if ($related !== []) {
        echo '<section class="hlp-related" aria-labelledby="hlp-related-title"><h2 id="hlp-related-title">راهنماهای مرتبط</h2><ul class="hlp-grid">';
        foreach ($related as $other) echo help_card($other, $project);
        echo '</ul></section>';
    }

    echo '<footer class="hlp-guide-foot"><a class="hlp-btn" href="' . h(help_url('', $project)) . '">' . panel_icon('chevron', 16) . ' همهٔ راهنماها</a>';
    if ($project !== null) echo '<a class="hlp-btn" href="/dashboard/workspace/' . $project . '">بازگشت به پروژه</a>';
    echo '</footer>';
    echo '</main>';
}
