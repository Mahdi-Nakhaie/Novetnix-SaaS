<?php
declare(strict_types=1);

// Educational Project Library. curriculum/catalog.json is the only source of
// library projects: its `topic` is the category and its `level` is the
// difficulty. The user-owned `project_categories` table is a personal filing
// system for saved projects and is never used as this taxonomy. A saved
// library project is an ordinary personal project (projects + project_workspaces
// with catalog_index = 100 + index), so there is no parallel project model.

// Which library projects the account already holds. A project in the trash is
// reported as saved-but-archived: its files still exist, so the card offers to
// bring it back rather than creating a second copy.
function library_state(int $userId): array {
    $rows=q('SELECT p.catalog_index,w.project_id,w.deleted_at FROM projects p JOIN project_workspaces w ON w.project_id=p.id WHERE p.user_id=? AND p.catalog_index>=100',[$userId])->fetchAll();
    $out=[];
    foreach ($rows as $row) {
        $index=(int)$row['catalog_index']-100;
        if ($index>=0 && isset(PROJECTS[$index])) $out[$index]=['id'=>(int)$row['project_id'],'active'=>$row['deleted_at']===null];
    }
    return $out;
}
function ws_library(array $u): void {
    $userId=(int)$u['id'];
    $state=library_state($userId);
    $topics=[]; $levels=[];
    foreach (PROJECTS as $p) { $topics[$p['topic']]=(int)($topics[$p['topic']] ?? 0)+1; $levels[$p['level']]=true; }
    echo '<section class="pn-projects__section ws-library" id="library" data-library>';
    echo '<div class="pn-projects__head"><span class="pn-projects__head-icon" aria-hidden="true">'.panel_icon('window',18).'</span><h2>کتابخانهٔ پروژه‌ها</h2><span class="pn-projects__count" data-library-count>'.fa(count(PROJECTS)).' پروژه</span><button type="button" class="pn-challenge__guide is-library-reset" data-library-reset hidden>پاک‌کردن فیلترها</button></div>';
    echo '<p class="pn-projects__lead">پروژه‌های آموزشی Noventix با هدف، دیتاست و معیار موفقیت. هر پروژه را به فهرست شخصی خود اضافه کن تا فایل‌های اولیه‌اش در میزکار پایتون باز شود؛ کاتالوگ آموزشی و پروژه‌های شخصی تو دو چیز جدا می‌مانند.</p>';
    echo '<nav class="pn-projects__scope" aria-label="دستهٔ پروژه‌ها" data-library-topics><a href="#library" data-library-topic="" aria-current="page">همهٔ دسته‌ها <span>'.fa(count(PROJECTS)).'</span></a>';
    foreach ($topics as $topic=>$count) echo '<a href="#library" data-library-topic="'.h($topic).'">'.h($topic).' <span>'.fa($count).'</span></a>';
    echo '</nav>';
    echo '<div class="pn-challenge-filters is-library" role="group" aria-label="فیلتر پروژه‌ها"><input type="search" placeholder="جست‌وجوی نام، موضوع یا مهارت پروژه…" aria-label="جست‌وجوی پروژه" autocomplete="off" maxlength="80" data-library-search><select data-library-filter="category" aria-label="دسته"><option value="">همهٔ دسته‌ها</option>';
    foreach (array_keys($topics) as $topic) echo '<option value="'.h($topic).'">'.h($topic).'</option>';
    echo '</select><select data-library-filter="level" aria-label="سطح دشواری"><option value="">همهٔ سطح‌ها</option>';
    foreach (array_keys($levels) as $level) echo '<option value="'.h($level).'">'.h($level).'</option>';
    echo '</select></div>';
    echo '<p class="pn-challenges__note" role="status" aria-live="polite" data-library-message></p>';
    echo '<div class="pn-challenges__grid" data-library-grid>';
    foreach (PROJECTS as $index=>$p) {
        $index=(int)$index; $held=$state[$index] ?? null; $active=$held!==null && $held['active'];
        $mode=$active ? 'saved' : ($held!==null ? 'archived' : 'new');
        $badge=$active ? ['pn-status--done','در فهرست من'] : ($held!==null ? ['pn-status--idle','در سطل بازیافت'] : ['pn-status--idle','ذخیره‌نشده']);
        $search=mb_strtolower(implode(' ',[$p['title'],$p['description'],$p['goal'],$p['skills'],$p['topic'],$p['level']]),'UTF-8');
        echo '<article class="pn-challenge is-'.$mode.'" id="library-'.$index.'" data-library-card data-category="'.h($p['topic']).'" data-level="'.h($p['level']).'" data-search="'.h($search).'"><div class="pn-challenge__top"><span class="pn-challenge__index" aria-hidden="true">'.fa($index+1).'</span><span class="pn-challenge__topic">'.h($p['topic']).'</span><span class="pn-challenge__level">'.h($p['level']).'</span><span class="pn-status '.$badge[0].'" data-library-badge>'.$badge[1].'</span></div>';
        echo '<h3 class="pn-challenge__title"><a href="/project/'.$index.'">'.h($p['title']).'</a></h3><p class="pn-challenge__desc">'.h($p['description']).'</p><dl class="pn-challenge__meta"><div><dt>زمان</dt><dd>'.fa((int)$p['minutes']).' دقیقه</dd></div><div><dt>جایزه</dt><dd>'.fa((int)$p['xp']).' XP</dd></div></dl><div class="pn-challenge__foot">';
        if ($active) {
            linkto('dashboard/workspace/'.(int)$held['id'],'بازکردن میزکار','pn-btn pn-btn--primary');
            echo '<form class="stack-form" action="/workspace/library/remove" method="post" data-library-action="remove"><input type="hidden" name="csrf" value="'.h(csrf()).'"><input type="hidden" name="index" value="'.$index.'"><button class="pn-btn pn-btn--ghost">حذف از فهرست من</button></form>';
        } else {
            echo '<form class="stack-form" action="/workspace/library/save" method="post" data-library-action="save"><input type="hidden" name="csrf" value="'.h(csrf()).'"><input type="hidden" name="index" value="'.$index.'"><button class="pn-btn pn-btn--primary">'.($held!==null?'بازگرداندن به فهرست من':'افزودن به پروژه‌های من').'</button></form>';
        }
        echo '<a class="pn-challenge__guide" href="/project/'.$index.'">راهنما</a></div></article>';
    }
    echo '</div>';
    echo '<p class="pn-challenges__empty" data-library-empty hidden>پروژه‌ای با این فیلتر پیدا نشد. عبارت جست‌وجو یا دسته و سطح را تغییر بده، یا فیلترها را پاک کن.</p>';
    echo '</section>';
}
