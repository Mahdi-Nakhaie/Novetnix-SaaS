<?php
declare(strict_types=1);

/* The All Courses catalogue.
 *
 * The discovery page shows a curated slice; this page owns the complete
 * catalogue. It reuses the same rows, the same card component and the same
 * filter functions as the discovery page, so a course can never look or behave
 * differently depending on where it is shown. Everything printed here is read
 * from the database; a facet the schema cannot answer is not offered.
 */

/* The toolbar: one search field, the price filter, and the six ordering and
 * criteria options as visible chips. Nothing hides behind a menu. Every control
 * is a link that carries the whole state, so it works without scripting and the
 * URL stays shareable. */
function courses_catalog_toolbar(array $all,array $state): void {
    $facets=courses_facets($all);
    echo '<section class="lp__section cct-section" aria-labelledby="catalog-tools-title"><div class="lp__container">';
    echo '<h2 class="sr-only" id="catalog-tools-title">جست‌وجو، فیلتر و مرتب‌سازی دوره‌ها</h2>';
    echo '<form class="cf cct" method="get" action="'.h(url('courses/all')).'" role="search" aria-label="جست‌وجو و فیلتر دوره‌ها" data-catalog-form>';

    echo courses_search_field($state,'courses/all',courses_url($state,['q'=>'','page'=>1]),false);

    echo '<div class="cct__bar">';
    echo '<div class="cf__seg" role="group" aria-label="نوع دسترسی">';
    foreach (COURSE_ACCESS_FILTERS as $key=>$label) {
        $active=$state['access']===$key;
        echo '<a href="'.h(courses_url($state,['access'=>$key,'page'=>1])).'" class="cf__seg-item'.($active?' is-active':'').'"'.($active?' aria-current="page"':'').' data-catalog-link data-facet="access" data-value="'.h($key).'">'.h($label).'</a>';
    }
    echo '</div>';

    // Real facets only: a control with no value in the catalogue is not shown.
    foreach ([['topic','حوزه و تخصص'],['instructor','مدرس'],['level','سطح']] as [$key,$label]) {
        if (!$facets[$key]) continue;
        echo '<label class="cf__select"><span>'.h($label).'</span><select name="'.h($key).'" data-catalog-filter>';
        echo '<option value="">همه</option>';
        foreach ($facets[$key] as $value) echo '<option value="'.h($value).'"'.(($state[$key] ?? '')===$value?' selected':'').'>'.h($value).'</option>';
        echo '</select></label>';
    }

    echo '<div class="cct__sort" role="group" aria-label="مرتب‌سازی و معیار دوره">';
    echo '<span class="cct__label" id="catalog-sort-label">مرتب‌سازی:</span>';
    foreach (COURSE_SORTS as $key=>$label) {
        $active=$state['sort']===$key;
        echo '<a href="'.h(courses_url($state,['sort'=>$key,'page'=>1])).'" class="cct__chip'.($active?' is-active':'').'"'.($active?' aria-current="page"':'').' data-catalog-link data-facet="sort" data-value="'.h($key).'">'.h($label).'</a>';
    }
    echo '</div>';
    echo '</div>';

    // A submit without script keeps the current filter and order.
    if ($state['access']!=='all') echo '<input type="hidden" name="access" value="'.h($state['access']).'">';
    if ($state['sort']!=='newest') echo '<input type="hidden" name="sort" value="'.h($state['sort']).'">';
    echo '<noscript><button class="lp__btn lp__btn--ghost lp__btn--sm" type="submit">اعمال فیلتر</button></noscript>';
    echo '</form>';
    echo '</div></section>';
}

function courses_catalog_header(array $all): void {
    echo '<section class="lp__section ccp__intro"><div class="lp__container">';
    echo '<nav class="course-breadcrumb" aria-label="مسیر صفحه"><a href="'.h(url('')).'">خانه</a><span aria-hidden="true">/</span><a href="'.h(url('courses')).'">دوره‌ها</a><span aria-hidden="true">/</span><span aria-current="page">همه دوره‌ها</span></nav>';
    echo '<h1 class="lp__title" id="catalog-title">همه دوره‌ها</h1>';
    echo '<p class="lp__lede">فهرست کامل دوره‌های منتشرشدهٔ Noventix. با جست‌وجو، فیلتر قیمت و مرتب‌سازی، دوره‌ای را پیدا کن که به مسیرت می‌خورد.</p>';
    echo '<p class="ccp__total">'.fa(count($all)).' دورهٔ منتشرشده</p>';
    echo '</div></section>';
}

function courses_catalog_results(array $all,array $state,?array $me): void {
    $page=courses_paginate(courses_filter($all,$state),(int)$state['page']);
    $enrolled=courses_enrollments($me);
    $title=$state['q']!=='' ? 'نتایج برای «'.$state['q'].'»' : 'همه دوره‌ها';
    echo '<section class="lp__section ccp" aria-labelledby="catalog-results-title"><div class="lp__container" data-catalog-results>';
    echo '<div class="ccp__head"><div>';
    echo '<h2 class="lp__title" id="catalog-results-title">'.h($title).'</h2>';
    // The count is announced as well as shown: it is the number of matching
    // courses, not the number on this page.
    echo '<p class="ccp__status" role="status" data-catalog-count>'.($page['total']>0 ? fa($page['total']).' دوره' : 'دوره‌ای پیدا نشد').'</p>';
    echo '</div>';
    echo '<p class="ccp__page" data-catalog-page-indicator'.($page['pages']>1?'':' hidden').'>'.($page['pages']>1?'صفحه '.fa($page['page']).' از '.fa($page['pages']):'').'</p>';
    echo '</div>';
    echo '<div class="cc-grid" data-course-grid>'.($page['rows'] ? courses_grid($page['rows'],$me,$enrolled) : courses_empty_state($state)).'</div>';
    echo '<div class="ccp__pager" data-catalog-pagination>'.courses_pager($state,$page['page'],$page['pages']).'</div>';
    echo '</div></section>';
}

function courses_catalog_error(): void {
    echo '<section class="lp__section ccp"><div class="lp__container">';
    echo '<div class="courses-empty" role="alert"><h2>فهرست دوره‌ها بارگذاری نشد</h2>'
        .'<p>ارتباط با سرور برقرار نشد. چند لحظه بعد دوباره تلاش کن؛ اگر تکرار شد با پشتیبانی تماس بگیر.</p>'
        .'<a class="lp__btn lp__btn--ghost" href="'.h(url('courses/all')).'">تلاش دوباره</a></div>';
    echo '</div></section>';
}

function page_courses_catalog(): void {
    global $me;
    $state=courses_query_state();
    head_page('همه دوره‌ها','فهرست کامل دوره‌های منتشرشدهٔ Noventix با جست‌وجو، فیلتر قیمت و مرتب‌سازی؛ دورهٔ مناسب مسیرت را پیدا کن.',false,true);
    echo '<main class="lp courses-page courses-catalog-page">';
    try {
        $all=courses_index_rows();
        courses_catalog_header($all);
        courses_catalog_toolbar($all,$state);
        courses_catalog_results($all,$state,$me);
    } catch (Throwable $e) {
        courses_catalog_error();
    }
    echo '<script src="/assets/courses.js?v=6" defer></script>';
    echo '</main>';
    foot_page();
}
